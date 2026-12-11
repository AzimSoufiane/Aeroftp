"""Couche 2 — gestionnaire de file d'attente et pool de workers.

* Exploration récursive en largeur pour construire une file atomique de tâches.
* Pool borné de N workers (N ∈ [2, 8]), chacun avec sa propre connexion ; la
  navigation interactive utilise un canal séparé (voir `session.BrowseSession`).
* Reconnexion avec backoff exponentiel, limitation de bande passante globale,
  points de contrôle persistants et vérification d'intégrité SHA-256.
"""

from __future__ import annotations

import asyncio
import contextlib
import logging
import os
import posixpath
from collections import deque
from collections.abc import Callable
from dataclasses import dataclass, field
from datetime import UTC, datetime

from .backoff import Backoff
from .checkpoint import Checkpoint, CheckpointStore, checkpoint_key
from .errors import (
    AeroFTPError,
    ConnectionLost,
    IntegrityError,
    RemoteError,
    TransferCancelled,
)
from .models import (
    ConflictPolicy,
    Direction,
    RemoteEntry,
    SiteProfile,
    TransferState,
    TransferTask,
)
from .protocols import ProtocolDriver, create_driver
from .ratelimit import TokenBucket
from .session import DriverFactory, connect_with_backoff
from .telemetry import RateMeter
from .transport import (
    DEFAULT_BLOCK,
    PART_SUFFIX,
    StreamOptions,
    download,
    upload,
)

log = logging.getLogger(__name__)

MIN_WORKERS, MAX_WORKERS = 2, 8


@dataclass
class QueueSettings:
    workers: int = 4
    block_size: int = DEFAULT_BLOCK
    conflict_policy: ConflictPolicy = ConflictPolicy.OVERWRITE_IF_NEWER
    bandwidth_limit: float | None = None  # octets/s, None = illimité
    verify_hash: bool = True
    max_retries: int = 6
    backoff: Backoff = field(default_factory=Backoff)

    def __post_init__(self) -> None:
        self.workers = max(MIN_WORKERS, min(MAX_WORKERS, int(self.workers)))
        self.backoff.max_attempts = self.max_retries


def _free_local_name(path: str) -> str:
    base, ext = os.path.splitext(path)
    i = 1
    while os.path.exists(candidate := f"{base} ({i}){ext}"):
        i += 1
    return candidate


async def _free_remote_name(driver: ProtocolDriver, path: str) -> str:
    base, ext = posixpath.splitext(path)
    i = 1
    while await driver.stat(candidate := f"{base} ({i}){ext}") is not None:
        i += 1
    return candidate


TaskListener = Callable[[TransferTask], None]


class TransferQueue:
    def __init__(
        self,
        profile: SiteProfile,
        settings: QueueSettings | None = None,
        checkpoints: CheckpointStore | None = None,
        *,
        driver_factory: DriverFactory = create_driver,
    ) -> None:
        self.profile = profile
        self.settings = settings or QueueSettings()
        self.checkpoints = checkpoints or CheckpointStore()
        self._factory = driver_factory
        self.limiter = TokenBucket(self.settings.bandwidth_limit)
        self.tasks: dict[str, TransferTask] = {}
        self._pending: deque[str] = deque()
        self._wakeup = asyncio.Condition()
        self._cancel_events: dict[str, asyncio.Event] = {}
        self._resolved: set[str] = set()
        self._workers: list[asyncio.Task] = []
        self._paused = False
        self._closing = False
        self._listeners: list[TaskListener] = []
        self._idle = asyncio.Event()
        self._idle.set()
        self._active = 0
        self._known_remote_dirs: set[str] = set()
        self.meter = RateMeter()  # débit global

    # ------------------------------------------------------------------ API
    def subscribe(self, listener: TaskListener) -> None:
        self._listeners.append(listener)

    def _notify(self, task: TransferTask) -> None:
        for listener in list(self._listeners):
            try:
                listener(task)
            except Exception:  # un écouteur défaillant ne doit pas casser la file
                log.exception("Écouteur de file en erreur")

    def set_bandwidth_limit(self, rate: float | None) -> None:
        self.settings.bandwidth_limit = rate
        self.limiter.set_rate(rate)

    @property
    def paused(self) -> bool:
        return self._paused

    async def start(self) -> None:
        if self._workers:
            return
        self._closing = False
        for i in range(self.settings.workers):
            self._workers.append(asyncio.create_task(self._worker(i), name=f"aeroftp-worker-{i}"))

    async def stop(self) -> None:
        """Arrête les workers ; les transferts en cours gardent leur checkpoint."""
        self._closing = True
        for ev in self._cancel_events.values():
            ev.set()
        async with self._wakeup:
            self._wakeup.notify_all()
        for w in self._workers:
            w.cancel()
        for w in self._workers:
            with contextlib.suppress(asyncio.CancelledError, Exception):
                await w
        self._workers.clear()

    async def join(self) -> None:
        """Attend que la file soit vide et qu'aucun transfert ne soit actif."""
        while True:
            await self._idle.wait()
            if not self._pending and self._active == 0:
                return
            await asyncio.sleep(0.05)

    def pause(self) -> None:
        self._paused = True
        for tid, ev in self._cancel_events.items():
            if self.tasks[tid].state in (TransferState.RUNNING, TransferState.RETRYING):
                ev.set()

    async def resume(self) -> None:
        self._paused = False
        async with self._wakeup:
            self._wakeup.notify_all()

    def cancel(self, task_id: str) -> None:
        task = self.tasks.get(task_id)
        if task is None or task.state.finished:
            return
        if task.state == TransferState.QUEUED:
            with contextlib.suppress(ValueError):
                self._pending.remove(task_id)
            task.state = TransferState.CANCELLED
            self._discard_progress(task)
            self._notify(task)
            self._update_idle()
        else:
            task.error = "cancel"
            if ev := self._cancel_events.get(task_id):
                ev.set()

    def cancel_all(self) -> None:
        for tid in list(self.tasks):
            self.cancel(tid)

    def clear_finished(self) -> None:
        for tid, t in list(self.tasks.items()):
            if t.state.finished:
                del self.tasks[tid]

    async def retry(self, task_id: str) -> None:
        task = self.tasks.get(task_id)
        if task is None or task.state not in (TransferState.FAILED, TransferState.CANCELLED):
            return
        task.state, task.error, task.attempts = TransferState.QUEUED, None, 0
        await self._submit([task])

    # -------------------------------------------------------- construction
    async def _submit(self, tasks: list[TransferTask]) -> None:
        async with self._wakeup:
            for t in tasks:
                self.tasks[t.id] = t
                self._pending.append(t.id)
            self._idle.clear()
            self._wakeup.notify_all()
        for t in tasks:
            self._notify(t)

    async def enqueue_download(
        self, remote: RemoteEntry | str, local_dir: str, driver: ProtocolDriver | None = None
    ) -> list[TransferTask]:
        """Ajoute un fichier ou un dossier distant (exploré en largeur)."""
        if isinstance(remote, RemoteEntry) and not remote.is_dir:
            # Entrée déjà connue (ex. sélection dans l'explorateur) : pas de connexion.
            tasks = [self._dl_task(remote, os.path.join(local_dir, remote.name))]
            await self._submit(tasks)
            return tasks
        own = driver is None
        drv = driver or self._factory(self.profile)
        try:
            if own:
                await connect_with_backoff(drv, self.settings.backoff)
            if isinstance(remote, str):
                entry = await drv.stat(remote)
                if entry is None:
                    raise RemoteError(f"Introuvable : {remote}")
                remote = entry
            tasks: list[TransferTask] = []
            if not remote.is_dir:
                tasks.append(self._dl_task(remote, os.path.join(local_dir, remote.name)))
            else:
                root_local = os.path.join(local_dir, remote.name)
                os.makedirs(root_local, exist_ok=True)
                async for current, entries in drv.walk(remote.path):
                    rel = posixpath.relpath(current, remote.path)
                    target = os.path.normpath(os.path.join(root_local, rel))
                    os.makedirs(target, exist_ok=True)
                    for e in entries:
                        if not e.is_dir:
                            tasks.append(self._dl_task(e, os.path.join(target, e.name)))
        finally:
            if own:
                await drv.close()
        await self._submit(tasks)
        return tasks

    def _dl_task(self, e: RemoteEntry, local: str) -> TransferTask:
        return TransferTask(
            Direction.DOWNLOAD, local, e.path, size=e.size, remote_mtime=e.mtime
        )

    async def enqueue_upload(self, local_path: str, remote_dir: str) -> list[TransferTask]:
        """Ajoute un fichier ou un dossier local (exploré en largeur)."""
        local_path = os.path.abspath(local_path)
        tasks: list[TransferTask] = []
        name = os.path.basename(local_path.rstrip(os.sep))
        if os.path.isfile(local_path):
            tasks.append(
                TransferTask(
                    Direction.UPLOAD,
                    local_path,
                    posixpath.join(remote_dir, name),
                    size=os.path.getsize(local_path),
                )
            )
        elif os.path.isdir(local_path):
            pending = deque([(local_path, posixpath.join(remote_dir, name))])
            while pending:
                ldir, rdir = pending.popleft()
                with os.scandir(ldir) as it:
                    for de in sorted(it, key=lambda d: d.name):
                        rpath = posixpath.join(rdir, de.name)
                        if de.is_dir(follow_symlinks=False):
                            pending.append((de.path, rpath))
                        elif de.is_file():
                            tasks.append(
                                TransferTask(
                                    Direction.UPLOAD,
                                    de.path,
                                    rpath,
                                    size=de.stat().st_size,
                                )
                            )
        else:
            raise FileNotFoundError(local_path)
        await self._submit(tasks)
        return tasks

    # -------------------------------------------------------------- workers
    def _update_idle(self) -> None:
        if not self._pending and self._active == 0:
            self._idle.set()

    async def _next(self) -> TransferTask | None:
        async with self._wakeup:
            while True:
                if self._closing:
                    return None
                if not self._paused and self._pending:
                    tid = self._pending.popleft()
                    task = self.tasks.get(tid)
                    if task is None or task.state != TransferState.QUEUED:
                        continue
                    self._active += 1
                    return task
                await self._wakeup.wait()

    async def _worker(self, index: int) -> None:
        driver = self._factory(self.profile)
        try:
            while (task := await self._next()) is not None:
                try:
                    driver = await self._run(task, driver)
                finally:
                    self._active -= 1
                    self._update_idle()
        finally:
            with contextlib.suppress(Exception):
                await driver.close()

    async def _run(self, task: TransferTask, driver: ProtocolDriver) -> ProtocolDriver:
        cancel = asyncio.Event()
        self._cancel_events[task.id] = cancel
        backoff = self.settings.backoff
        integrity_retry = True
        try:
            while True:
                task.attempts += 1
                task.state = TransferState.RUNNING
                task.error = None
                self._notify(task)
                try:
                    if not driver.connected:
                        await driver.connect()
                    await self._transfer(task, driver, cancel)
                    return driver
                except TransferCancelled:
                    if task.error == "cancel" or self._closing:
                        task.state = TransferState.CANCELLED
                        if task.error == "cancel":
                            self._discard_progress(task)
                        task.error = None if task.error == "cancel" else "Arrêté"
                    else:  # pause : on remet la tâche en tête de file
                        task.state = TransferState.QUEUED
                        task.attempts = 0
                        async with self._wakeup:
                            self._pending.appendleft(task.id)
                    task.rate, task.eta = 0.0, None
                    self._notify(task)
                    return driver
                except ConnectionLost as exc:
                    with contextlib.suppress(Exception):
                        await driver.close()
                    if task.attempts >= backoff.max_attempts:
                        self._fail(task, f"Connexion perdue : {exc}")
                        return driver
                    task.state = TransferState.RETRYING
                    task.error = f"Reconnexion ({task.attempts}/{backoff.max_attempts}) : {exc}"
                    task.rate, task.eta = 0.0, None
                    self._notify(task)
                    try:
                        await asyncio.wait_for(cancel.wait(), backoff.delay(task.attempts))
                    except TimeoutError:
                        pass
                    continue
                except IntegrityError as exc:
                    # Une seule nouvelle tentative, depuis zéro.
                    self._discard_progress(task)
                    if integrity_retry:
                        integrity_retry = False
                        task.error = str(exc)
                        continue
                    self._fail(task, str(exc))
                    return driver
                except (AeroFTPError, OSError) as exc:
                    self._fail(task, str(exc) or type(exc).__name__)
                    return driver
                except Exception as exc:  # pragma: no cover - filet de sécurité
                    log.exception("Erreur inattendue")
                    self._fail(task, f"{type(exc).__name__}: {exc}")
                    return driver
        finally:
            self._cancel_events.pop(task.id, None)

    def _fail(self, task: TransferTask, message: str) -> None:
        task.state = TransferState.FAILED
        task.error = message
        task.rate, task.eta = 0.0, None
        self._notify(task)

    def _key(self, task: TransferTask) -> str:
        return checkpoint_key(self.profile.id, task.direction, task.remote_path, task.local_path)

    def _discard_progress(self, task: TransferTask) -> None:
        self.checkpoints.remove(self._key(task))
        if task.direction == Direction.DOWNLOAD:
            with contextlib.suppress(OSError):
                os.unlink(task.local_path + PART_SUFFIX)

    def _stream_options(self, task: TransferTask, cancel: asyncio.Event, cp: Checkpoint):
        meter = RateMeter()
        store = self.checkpoints

        def on_progress(n: int) -> None:
            task.transferred += n
            self.meter.add(n)
            if meter.add(n):
                task.rate = meter.rate
                task.eta = meter.eta(task.size - task.transferred)
                self._notify(task)

        def on_checkpoint(offset: int) -> None:
            cp.offset = offset
            store.save(cp)

        return StreamOptions(
            block_size=self.settings.block_size,
            limiter=self.limiter,
            cancel=cancel,
            on_progress=on_progress,
            on_checkpoint=on_checkpoint,
        )

    async def _transfer(
        self, task: TransferTask, driver: ProtocolDriver, cancel: asyncio.Event
    ) -> None:
        if task.direction == Direction.DOWNLOAD:
            await self._download(task, driver, cancel)
        else:
            await self._upload(task, driver, cancel)

    def _finish(self, task: TransferTask, state: TransferState, msg: str | None = None) -> None:
        task.state = state
        task.error = msg
        task.rate, task.eta = 0.0, None
        if state == TransferState.DONE:
            task.transferred = task.size
        self._notify(task)

    # ---------------------------------------------------------- download
    async def _download(
        self, task: TransferTask, driver: ProtocolDriver, cancel: asyncio.Event
    ) -> None:
        entry = await driver.stat(task.remote_path)
        if entry is None:
            raise RemoteError(f"Fichier distant introuvable : {task.remote_path}")
        task.size, task.remote_mtime = entry.size, entry.mtime
        remote_ts = entry.mtime.timestamp() if entry.mtime else None

        if task.id not in self._resolved:
            self._resolved.add(task.id)
            if os.path.exists(task.local_path):
                policy = self.settings.conflict_policy
                if policy == ConflictPolicy.SKIP:
                    return self._finish(task, TransferState.SKIPPED, "Existe déjà")
                if policy == ConflictPolicy.OVERWRITE_IF_NEWER:
                    local_ts = os.path.getmtime(task.local_path)
                    if remote_ts is None or remote_ts <= local_ts + 1:
                        return self._finish(task, TransferState.SKIPPED, "Version locale à jour")
                if policy == ConflictPolicy.RENAME:
                    task.local_path = _free_local_name(task.local_path)

        part = task.local_path + PART_SUFFIX
        key = self._key(task)
        cp = self.checkpoints.get(key)
        offset = 0
        if cp and cp.matches_source(entry.size, remote_ts) and os.path.exists(part):
            offset = min(os.path.getsize(part), cp.offset, entry.size)
        cp = Checkpoint(
            key, self.profile.id, task.direction, task.local_path, task.remote_path,
            offset, entry.size, remote_ts,
        )
        self.checkpoints.save(cp)
        task.resumed_from = offset
        task.transferred = offset

        size, digest = await download(
            driver, task.remote_path, part, offset=offset,
            opts=self._stream_options(task, cancel, cp),
        )
        if size != entry.size:
            raise ConnectionLost(f"Transfert incomplet : {size}/{entry.size} octets")
        if self.settings.verify_hash:
            remote_digest = await driver.remote_sha256(task.remote_path)
            if remote_digest and remote_digest != digest:
                raise IntegrityError(
                    f"Empreinte SHA-256 différente pour {task.remote_path}"
                )
        task.sha256 = digest
        os.replace(part, task.local_path)
        if remote_ts is not None:
            with contextlib.suppress(OSError):
                os.utime(task.local_path, (remote_ts, remote_ts))
        self.checkpoints.remove(key)
        self._finish(task, TransferState.DONE)

    # ------------------------------------------------------------ upload
    async def _ensure_remote_dir(self, driver: ProtocolDriver, path: str) -> None:
        if path in self._known_remote_dirs or path in ("", "/"):
            return
        await driver.makedirs(path)
        self._known_remote_dirs.add(path)

    async def _upload(
        self, task: TransferTask, driver: ProtocolDriver, cancel: asyncio.Event
    ) -> None:
        st = os.stat(task.local_path)
        task.size = st.st_size
        await self._ensure_remote_dir(driver, posixpath.dirname(task.remote_path))

        if task.id not in self._resolved:
            self._resolved.add(task.id)
            existing = await driver.stat(task.remote_path)
            if existing is not None:
                policy = self.settings.conflict_policy
                if policy == ConflictPolicy.SKIP:
                    return self._finish(task, TransferState.SKIPPED, "Existe déjà")
                if policy == ConflictPolicy.OVERWRITE_IF_NEWER:
                    remote_ts = existing.mtime.timestamp() if existing.mtime else None
                    if remote_ts is not None and st.st_mtime <= remote_ts + 1:
                        return self._finish(task, TransferState.SKIPPED, "Version distante à jour")
                if policy == ConflictPolicy.RENAME:
                    task.remote_path = await _free_remote_name(driver, task.remote_path)

        part = task.remote_path + PART_SUFFIX
        key = self._key(task)
        cp = self.checkpoints.get(key)
        offset = 0
        if cp and cp.matches_source(st.st_size, st.st_mtime):
            remote_part = await driver.stat(part)
            if remote_part is not None and not remote_part.is_dir:
                offset = min(remote_part.size, st.st_size)
        cp = Checkpoint(
            key, self.profile.id, task.direction, task.local_path, task.remote_path,
            offset, st.st_size, st.st_mtime,
        )
        self.checkpoints.save(cp)
        task.resumed_from = offset
        task.transferred = offset

        _sent, digest = await upload(
            driver, task.local_path, part, offset=offset,
            opts=self._stream_options(task, cancel, cp),
        )
        remote_part = await driver.stat(part)
        if remote_part is None or remote_part.size != st.st_size:
            got = remote_part.size if remote_part else 0
            raise ConnectionLost(f"Taille distante incorrecte : {got}/{st.st_size} octets")
        if self.settings.verify_hash:
            remote_digest = await driver.remote_sha256(part)
            if remote_digest and remote_digest != digest:
                with contextlib.suppress(AeroFTPError):
                    await driver.remove(part)
                raise IntegrityError(f"Empreinte SHA-256 différente pour {task.remote_path}")
        await driver.rename(part, task.remote_path)
        task.sha256 = digest
        self.checkpoints.remove(key)
        self._finish(task, TransferState.DONE)


def utc_now() -> datetime:
    return datetime.now(UTC)
