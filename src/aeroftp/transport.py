"""Couche 4 — transport et stockage I/O.

Streaming par blocs (64 Kio à 256 Kio) à travers un tampon circulaire pré-alloué :
un producteur (réseau ou disque) remplit les emplacements pendant qu'un consommateur
les vide, ce qui recouvre les I/O réseau et disque avec une mémoire bornée.
Chaque octet validé met à jour l'empreinte SHA-256 et l'offset de reprise.
"""

from __future__ import annotations

import asyncio
import contextlib
import hashlib
import os
from collections.abc import Callable
from dataclasses import dataclass, field

from .errors import IntegrityError, TransferCancelled
from .protocols.base import ProtocolDriver
from .ratelimit import TokenBucket

MIN_BLOCK = 64 * 1024
MAX_BLOCK = 256 * 1024
DEFAULT_BLOCK = 128 * 1024
PART_SUFFIX = ".aeropart"


def clamp_block_size(size: int) -> int:
    return max(MIN_BLOCK, min(MAX_BLOCK, size))


class RingBuffer:
    """Tampon circulaire à `slots` emplacements pré-alloués de `block_size` octets."""

    def __init__(self, slots: int = 4, block_size: int = DEFAULT_BLOCK) -> None:
        self.block_size = block_size
        self._bufs = [bytearray(block_size) for _ in range(slots)]
        self._lens = [0] * slots
        self._free: asyncio.Queue[int] = asyncio.Queue()
        self._filled: asyncio.Queue[int | None] = asyncio.Queue()
        for i in range(slots):
            self._free.put_nowait(i)

    async def acquire(self) -> tuple[int, memoryview]:
        """Réserve un emplacement libre pour écriture (attend si le tampon est plein)."""
        i = await self._free.get()
        return i, memoryview(self._bufs[i])

    def commit(self, slot: int, length: int) -> None:
        self._lens[slot] = length
        self._filled.put_nowait(slot)

    async def put(self, data: bytes) -> None:
        for start in range(0, len(data), self.block_size):
            chunk = data[start : start + self.block_size]
            slot, view = await self.acquire()
            view[: len(chunk)] = chunk
            self.commit(slot, len(chunk))

    def close(self) -> None:
        self._filled.put_nowait(None)

    async def get(self) -> tuple[int, memoryview] | None:
        slot = await self._filled.get()
        if slot is None:
            return None
        return slot, memoryview(self._bufs[slot])[: self._lens[slot]]

    def release(self, slot: int) -> None:
        self._free.put_nowait(slot)


@dataclass
class StreamOptions:
    block_size: int = DEFAULT_BLOCK
    slots: int = 4
    limiter: TokenBucket | None = None
    cancel: asyncio.Event | None = None
    on_progress: Callable[[int], None] | None = None  # octets ajoutés
    on_checkpoint: Callable[[int], None] | None = None  # offset validé
    checkpoint_every: int = 4 * 1024 * 1024
    extra: dict = field(default_factory=dict)

    def check_cancel(self) -> None:
        if self.cancel is not None and self.cancel.is_set():
            raise TransferCancelled("Transfert annulé")


def hash_prefix(path: str, length: int, block: int = 1024 * 1024) -> hashlib._Hash:
    """SHA-256 des `length` premiers octets d'un fichier (pour reprendre l'empreinte)."""
    h = hashlib.sha256()
    remaining = length
    with open(path, "rb") as fh:
        while remaining > 0:
            data = fh.read(min(block, remaining))
            if not data:
                raise IntegrityError(f"{path} est plus court que l'offset de reprise")
            h.update(data)
            remaining -= len(data)
    return h


def sha256_file(path: str) -> str:
    return hash_prefix(path, os.path.getsize(path)).hexdigest()


async def _run_pipeline(producer, consumer) -> None:
    async with asyncio.TaskGroup() as tg:
        tg.create_task(producer())
        tg.create_task(consumer())


async def download(
    driver: ProtocolDriver,
    remote_path: str,
    part_path: str,
    *,
    offset: int,
    opts: StreamOptions,
) -> tuple[int, str]:
    """Télécharge `remote_path` dans `part_path` à partir de `offset`.

    Retourne (taille finale, SHA-256 hex du fichier complet).
    """
    block = clamp_block_size(opts.block_size)
    if offset > 0:
        hasher = await asyncio.to_thread(hash_prefix, part_path, offset)
    else:
        hasher = hashlib.sha256()
    ring = RingBuffer(opts.slots, block)
    position = offset

    os.makedirs(os.path.dirname(os.path.abspath(part_path)), exist_ok=True)
    mode = "r+b" if offset > 0 else "wb"
    fh = open(part_path, mode)
    try:
        if offset > 0:
            fh.truncate(offset)
            fh.seek(offset)

        async def producer() -> None:
            try:
                async with driver.open_read(remote_path, offset) as stream:
                    while True:
                        opts.check_cancel()
                        if opts.limiter:
                            await opts.limiter.acquire(block)
                        data = await stream.read(block)
                        if not data:
                            break
                        await ring.put(data)
            finally:
                ring.close()

        def write_block(view: memoryview) -> None:
            fh.write(view)
            hasher.update(view)

        async def consumer() -> None:
            nonlocal position
            since_cp = 0
            while (item := await ring.get()) is not None:
                slot, view = item
                n = len(view)
                await asyncio.to_thread(write_block, view)
                ring.release(slot)
                position += n
                since_cp += n
                if opts.on_progress:
                    opts.on_progress(n)
                if opts.on_checkpoint and since_cp >= opts.checkpoint_every:
                    await asyncio.to_thread(fh.flush)
                    opts.on_checkpoint(position)
                    since_cp = 0

        try:
            await _run_pipeline(producer, consumer)
        except* TransferCancelled as eg:
            raise eg.exceptions[0] from None
        except* Exception as eg:
            raise eg.exceptions[0] from None
    finally:
        with contextlib.suppress(OSError):
            fh.flush()
            os.fsync(fh.fileno())
        fh.close()
        if opts.on_checkpoint and position > offset:
            opts.on_checkpoint(position)
    return position, hasher.hexdigest()


async def upload(
    driver: ProtocolDriver,
    local_path: str,
    remote_part: str,
    *,
    offset: int,
    opts: StreamOptions,
) -> tuple[int, str]:
    """Téléverse `local_path` vers `remote_part` à partir de `offset`.

    Retourne (taille envoyée au total, SHA-256 hex du fichier local).
    """
    block = clamp_block_size(opts.block_size)
    hasher = (
        await asyncio.to_thread(hash_prefix, local_path, offset) if offset else hashlib.sha256()
    )
    ring = RingBuffer(opts.slots, block)
    position = offset
    fh = open(local_path, "rb")
    fh.seek(offset)

    def read_block(view: memoryview) -> int:
        n = fh.readinto(view)
        if n:
            hasher.update(view[:n])
        return n or 0

    async def producer() -> None:
        try:
            while True:
                opts.check_cancel()
                slot, view = await ring.acquire()
                n = await asyncio.to_thread(read_block, view)
                if n == 0:
                    ring.release(slot)
                    break
                ring.commit(slot, n)
        finally:
            ring.close()

    async def consumer() -> None:
        nonlocal position
        since_cp = 0
        async with driver.open_write(remote_part, offset) as stream:
            while (item := await ring.get()) is not None:
                slot, view = item
                n = len(view)
                data = bytes(view)
                ring.release(slot)
                if opts.limiter:
                    await opts.limiter.acquire(n)
                await stream.write(data)
                position += n
                since_cp += n
                if opts.on_progress:
                    opts.on_progress(n)
                if opts.on_checkpoint and since_cp >= opts.checkpoint_every:
                    opts.on_checkpoint(position)
                    since_cp = 0

    try:
        await _run_pipeline(producer, consumer)
    except* TransferCancelled as eg:
        raise eg.exceptions[0] from None
    except* Exception as eg:
        raise eg.exceptions[0] from None
    finally:
        fh.close()
    if opts.on_checkpoint:
        opts.on_checkpoint(position)
    return position, hasher.hexdigest()
