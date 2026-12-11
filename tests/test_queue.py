import asyncio
import contextlib
import hashlib
import os
import time

import pytest

from aeroftp.backoff import Backoff
from aeroftp.checkpoint import CheckpointStore
from aeroftp.errors import ConnectionLost
from aeroftp.models import ConflictPolicy, TransferState
from aeroftp.protocols import create_driver
from aeroftp.queue import QueueSettings, TransferQueue
from aeroftp.transport import PART_SUFFIX


def fast_settings(**kw) -> QueueSettings:
    kw.setdefault("backoff", Backoff(base=0.01, maximum=0.05, jitter=0))
    return QueueSettings(**kw)


async def remote_root_path(profile) -> str:
    async with create_driver(profile) as d:
        return (await d.pwd()).rstrip("/")


def make_tree(root):
    (root / "proj" / "src" / "deep").mkdir(parents=True)
    (root / "proj" / "README").write_bytes(b"lisez-moi")
    (root / "proj" / "src" / "main.py").write_bytes(b"print('hi')\n" * 1000)
    (root / "proj" / "src" / "deep" / "blob.bin").write_bytes(os.urandom(700_000))
    (root / "proj" / "empty.txt").write_bytes(b"")


def assert_same_tree(a, b):
    files_a = sorted(p.relative_to(a) for p in a.rglob("*") if p.is_file())
    files_b = sorted(p.relative_to(b) for p in b.rglob("*") if p.is_file())
    assert files_a == files_b
    for rel in files_a:
        assert (a / rel).read_bytes() == (b / rel).read_bytes(), rel


async def test_download_directory(any_server, remote_root, local_dir):
    make_tree(remote_root)
    base = await remote_root_path(any_server)
    q = TransferQueue(any_server, fast_settings(workers=3))
    await q.start()
    try:
        tasks = await q.enqueue_download(f"{base}/proj", str(local_dir))
        assert len(tasks) == 4
        await asyncio.wait_for(q.join(), 60)
    finally:
        await q.stop()
    assert all(t.state == TransferState.DONE for t in tasks), [(t.state, t.error) for t in tasks]
    assert_same_tree(remote_root / "proj", local_dir / "proj")
    blob = next(t for t in tasks if t.remote_path.endswith("blob.bin"))
    assert blob.sha256 == hashlib.sha256((remote_root / "proj/src/deep/blob.bin").read_bytes()).hexdigest()
    assert not list(local_dir.rglob(f"*{PART_SUFFIX}"))
    assert q.checkpoints.all() == []


async def test_upload_directory(any_server, remote_root, local_dir):
    make_tree(local_dir)
    base = await remote_root_path(any_server)
    q = TransferQueue(any_server, fast_settings(workers=2))
    await q.start()
    try:
        tasks = await q.enqueue_upload(str(local_dir / "proj"), base + "/incoming")
        await asyncio.wait_for(q.join(), 60)
    finally:
        await q.stop()
    assert all(t.state == TransferState.DONE for t in tasks), [(t.state, t.error) for t in tasks]
    assert_same_tree(local_dir / "proj", remote_root / "incoming" / "proj")
    assert not list(remote_root.rglob(f"*{PART_SUFFIX}"))


@pytest.mark.parametrize(
    "policy,expected_state,expected_content,extra_file",
    [
        (ConflictPolicy.SKIP, TransferState.SKIPPED, b"local", False),
        (ConflictPolicy.OVERWRITE, TransferState.DONE, b"remote", False),
        (ConflictPolicy.RENAME, TransferState.DONE, b"local", True),
        (ConflictPolicy.OVERWRITE_IF_NEWER, TransferState.SKIPPED, b"local", False),
    ],
)
async def test_download_conflicts(
    ftp_server, remote_root, local_dir, policy, expected_state, expected_content, extra_file
):
    (remote_root / "f.txt").write_bytes(b"remote")
    old = time.time() - 3600
    os.utime(remote_root / "f.txt", (old, old))  # distant plus ancien
    (local_dir / "f.txt").write_bytes(b"local")
    q = TransferQueue(ftp_server, fast_settings(conflict_policy=policy))
    await q.start()
    try:
        [t] = await q.enqueue_download("/f.txt", str(local_dir))
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    assert t.state == expected_state, t.error
    assert (local_dir / "f.txt").read_bytes() == expected_content
    if extra_file:
        assert (local_dir / "f (1).txt").read_bytes() == b"remote"


async def test_overwrite_if_newer_downloads_when_remote_newer(ftp_server, remote_root, local_dir):
    (remote_root / "f.txt").write_bytes(b"remote")
    (local_dir / "f.txt").write_bytes(b"local")
    old = time.time() - 3600
    os.utime(local_dir / "f.txt", (old, old))
    q = TransferQueue(ftp_server, fast_settings())
    await q.start()
    try:
        [t] = await q.enqueue_download("/f.txt", str(local_dir))
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    assert t.state == TransferState.DONE
    assert (local_dir / "f.txt").read_bytes() == b"remote"


async def test_upload_rename_conflict(sftp_server, remote_root, local_dir):
    (remote_root / "f.txt").write_bytes(b"remote")
    (local_dir / "f.txt").write_bytes(b"local")
    q = TransferQueue(sftp_server, fast_settings(conflict_policy=ConflictPolicy.RENAME))
    await q.start()
    try:
        [t] = await q.enqueue_upload(str(local_dir / "f.txt"), "/")
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    assert t.state == TransferState.DONE and t.remote_path == "/f (1).txt"
    assert (remote_root / "f.txt").read_bytes() == b"remote"
    assert (remote_root / "f (1).txt").read_bytes() == b"local"


# --------------------------------------------------------------- reprise
class FlakyFactory:
    """Pilotes qui coupent la connexion après `cut_after` octets, `cuts` fois au total."""

    def __init__(self, cut_after: int, cuts: int = 1):
        self.cut_after = cut_after
        self.cuts = cuts
        self.offsets: list[int] = []

    def __call__(self, profile):
        driver = create_driver(profile)
        factory = self
        orig_read, orig_write = driver.open_read, driver.open_write

        @contextlib.asynccontextmanager
        async def open_read(path, offset=0):
            factory.offsets.append(offset)
            async with orig_read(path, offset) as r:
                yield _Cutter(r, factory, driver, "read")

        @contextlib.asynccontextmanager
        async def open_write(path, offset=0):
            factory.offsets.append(offset)
            async with orig_write(path, offset) as w:
                yield _Cutter(w, factory, driver, "write")

        driver.open_read, driver.open_write = open_read, open_write
        return driver


class _Cutter:
    def __init__(self, inner, factory, driver, mode):
        self.inner, self.factory, self.driver, self.count = inner, factory, driver, 0

    def _maybe_cut(self, n):
        self.count += n
        if self.factory.cuts > 0 and self.count >= self.factory.cut_after:
            self.factory.cuts -= 1
            raise ConnectionLost("coupure réseau simulée")

    async def read(self, n):
        data = await self.inner.read(n)
        self._maybe_cut(len(data))
        return data

    async def write(self, data):
        await self.inner.write(data)
        self._maybe_cut(len(data))


async def test_download_resumes_after_connection_loss(any_server, remote_root, local_dir):
    payload = os.urandom(3 * 1024 * 1024 + 123)
    (remote_root / "big.bin").write_bytes(payload)
    base = await remote_root_path(any_server)
    factory = FlakyFactory(cut_after=1024 * 1024, cuts=2)
    q = TransferQueue(any_server, fast_settings(workers=2), driver_factory=factory)
    await q.start()
    try:
        [t] = await q.enqueue_download(f"{base}/big.bin", str(local_dir))
        await asyncio.wait_for(q.join(), 60)
    finally:
        await q.stop()
    assert t.state == TransferState.DONE, t.error
    assert (local_dir / "big.bin").read_bytes() == payload
    assert t.sha256 == hashlib.sha256(payload).hexdigest()
    # 3 tentatives : 0, puis reprises à des offsets strictement croissants
    assert len(factory.offsets) == 3
    assert factory.offsets[0] == 0 and 0 < factory.offsets[1] < factory.offsets[2]
    assert t.attempts == 3


async def test_upload_resumes_after_connection_loss(any_server, remote_root, local_dir):
    payload = os.urandom(2 * 1024 * 1024 + 7)
    (local_dir / "big.bin").write_bytes(payload)
    base = await remote_root_path(any_server)
    factory = FlakyFactory(cut_after=700 * 1024, cuts=1)
    q = TransferQueue(any_server, fast_settings(), driver_factory=factory)
    await q.start()
    try:
        [t] = await q.enqueue_upload(str(local_dir / "big.bin"), base)
        await asyncio.wait_for(q.join(), 60)
    finally:
        await q.stop()
    assert t.state == TransferState.DONE, t.error
    assert (remote_root / "big.bin").read_bytes() == payload
    assert factory.offsets[0] == 0 and factory.offsets[1] > 0


async def test_resume_across_restart_uses_checkpoint(sftp_server, remote_root, local_dir, tmp_path):
    """Un arrêt de l'application en plein transfert reprend au dernier octet validé."""
    payload = os.urandom(4 * 1024 * 1024)
    (remote_root / "big.bin").write_bytes(payload)
    store_path = tmp_path / "cp.json"
    settings = fast_settings(bandwidth_limit=2 * 1024 * 1024)
    q = TransferQueue(sftp_server, settings, CheckpointStore(store_path))
    await q.start()
    [t] = await q.enqueue_download("/big.bin", str(local_dir))
    while t.transferred < 1024 * 1024:
        await asyncio.sleep(0.02)
    await q.stop()  # « fermeture de l'application »
    part = local_dir / ("big.bin" + PART_SUFFIX)
    assert part.exists() and 0 < part.stat().st_size < len(payload)
    saved = CheckpointStore(store_path).all()
    assert len(saved) == 1 and saved[0].offset == part.stat().st_size

    factory = FlakyFactory(cut_after=10**12, cuts=0)
    q2 = TransferQueue(sftp_server, fast_settings(), CheckpointStore(store_path),
                       driver_factory=factory)
    await q2.start()
    try:
        [t2] = await q2.enqueue_download("/big.bin", str(local_dir))
        await asyncio.wait_for(q2.join(), 60)
    finally:
        await q2.stop()
    assert t2.state == TransferState.DONE, t2.error
    assert factory.offsets == [saved[0].offset]
    assert (local_dir / "big.bin").read_bytes() == payload


async def test_changed_source_restarts_from_zero(sftp_server, remote_root, local_dir, tmp_path):
    store_path = tmp_path / "cp.json"
    (remote_root / "f.bin").write_bytes(os.urandom(3 * 1024 * 1024))
    q = TransferQueue(sftp_server, fast_settings(bandwidth_limit=2 * 1024 * 1024),
                      CheckpointStore(store_path))
    await q.start()
    [t] = await q.enqueue_download("/f.bin", str(local_dir))
    while t.transferred < 512 * 1024:
        await asyncio.sleep(0.02)
    await q.stop()
    new_payload = os.urandom(3 * 1024 * 1024 + 1)  # la source a changé
    (remote_root / "f.bin").write_bytes(new_payload)
    factory = FlakyFactory(cut_after=10**12, cuts=0)
    q2 = TransferQueue(sftp_server, fast_settings(), CheckpointStore(store_path),
                       driver_factory=factory)
    await q2.start()
    try:
        await q2.enqueue_download("/f.bin", str(local_dir))
        await asyncio.wait_for(q2.join(), 60)
    finally:
        await q2.stop()
    assert factory.offsets == [0]
    assert (local_dir / "f.bin").read_bytes() == new_payload


# -------------------------------------------------- contrôle de la file
async def test_cancel_running_task(sftp_server, remote_root, local_dir):
    (remote_root / "big.bin").write_bytes(os.urandom(2 * 1024 * 1024))
    q = TransferQueue(sftp_server, fast_settings(bandwidth_limit=512 * 1024))
    await q.start()
    try:
        [t] = await q.enqueue_download("/big.bin", str(local_dir))
        while t.state != TransferState.RUNNING or t.transferred == 0:
            await asyncio.sleep(0.02)
        q.cancel(t.id)
        await asyncio.wait_for(q.join(), 10)
    finally:
        await q.stop()
    assert t.state == TransferState.CANCELLED
    assert not list(local_dir.iterdir())
    assert q.checkpoints.all() == []


async def test_pause_and_resume(sftp_server, remote_root, local_dir):
    payload = os.urandom(2 * 1024 * 1024)
    (remote_root / "big.bin").write_bytes(payload)
    q = TransferQueue(sftp_server, fast_settings(bandwidth_limit=1024 * 1024))
    await q.start()
    try:
        [t] = await q.enqueue_download("/big.bin", str(local_dir))
        while t.transferred < 256 * 1024:
            await asyncio.sleep(0.02)
        q.pause()
        await asyncio.sleep(0.3)
        assert t.state == TransferState.QUEUED
        paused_at = t.transferred
        q.set_bandwidth_limit(None)
        await q.resume()
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    assert t.state == TransferState.DONE
    assert t.resumed_from == paused_at > 0
    assert (local_dir / "big.bin").read_bytes() == payload


async def test_listener_receives_rate_and_eta(ftp_server, remote_root, local_dir):
    (remote_root / "f.bin").write_bytes(os.urandom(3 * 1024 * 1024))
    seen = []
    q = TransferQueue(ftp_server, fast_settings(bandwidth_limit=3 * 1024 * 1024))
    q.subscribe(lambda t: seen.append((t.state, t.rate, t.eta)))
    await q.start()
    try:
        await q.enqueue_download("/f.bin", str(local_dir))
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    rates = [r for s, r, _ in seen if s == TransferState.RUNNING and r > 0]
    assert rates, seen
    assert max(rates) < 6 * 1024 * 1024  # limite de bande passante respectée (avec rafale)
    assert seen[-1][0] == TransferState.DONE


async def test_integrity_mismatch_fails(sftp_server, remote_root, local_dir):
    (remote_root / "f.bin").write_bytes(b"x" * 1000)

    def factory(profile):
        d = create_driver(profile)

        async def bad_hash(path):
            return "0" * 64

        d.remote_sha256 = bad_hash
        return d

    q = TransferQueue(sftp_server, fast_settings(), driver_factory=factory)
    await q.start()
    try:
        [t] = await q.enqueue_download("/f.bin", str(local_dir))
        await asyncio.wait_for(q.join(), 30)
    finally:
        await q.stop()
    assert t.state == TransferState.FAILED and "SHA-256" in t.error
    assert not (local_dir / "f.bin").exists()


async def test_missing_remote_file_fails(ftp_server, local_dir):
    from aeroftp.errors import RemoteError

    q = TransferQueue(ftp_server, fast_settings())
    with pytest.raises(RemoteError):
        await q.enqueue_download("/does-not-exist", str(local_dir))


async def test_workers_bounded():
    from aeroftp.models import SiteProfile

    assert QueueSettings(workers=1).workers == 2
    assert QueueSettings(workers=50).workers == 8
    q = TransferQueue(SiteProfile("x", "localhost"), QueueSettings(workers=3))
    assert q.settings.workers == 3
