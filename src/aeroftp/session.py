"""Couche 2 — connexions et session de navigation interactive."""

from __future__ import annotations

import asyncio
import posixpath
from collections.abc import Callable

from .backoff import Backoff
from .cache import ListingCache
from .errors import ConnectionLost
from .models import RemoteEntry, SiteProfile
from .protocols import ProtocolDriver, create_driver

DriverFactory = Callable[[SiteProfile], ProtocolDriver]


async def connect_with_backoff(
    driver: ProtocolDriver,
    backoff: Backoff,
    on_retry: Callable[[int, float, Exception], None] | None = None,
) -> None:
    """Connecte le pilote ; réessaie seulement les erreurs réseau transitoires."""
    attempt = 0
    while True:
        attempt += 1
        try:
            await driver.connect()
            return
        except ConnectionLost as exc:
            if attempt >= backoff.max_attempts:
                raise
            delay = backoff.delay(attempt)
            if on_retry:
                on_retry(attempt, delay, exc)
            await asyncio.sleep(delay)


class BrowseSession:
    """Canal dédié à la navigation : jamais bloqué par les transferts en cours."""

    def __init__(
        self,
        profile: SiteProfile,
        *,
        cache_ttl: float = 30.0,
        backoff: Backoff | None = None,
        driver_factory: DriverFactory = create_driver,
    ) -> None:
        self.profile = profile
        self.cache = ListingCache(cache_ttl)
        self.backoff = backoff or Backoff(max_attempts=3)
        self._factory = driver_factory
        self.driver: ProtocolDriver = driver_factory(profile)
        self._lock = asyncio.Lock()
        self.home: str = profile.remote_dir or "/"

    @property
    def features(self) -> set[str]:
        return self.driver.features

    async def connect(self) -> None:
        async with self._lock:
            await connect_with_backoff(self.driver, self.backoff)
            if not self.profile.remote_dir or self.profile.remote_dir == "/":
                try:
                    self.home = await self.driver.pwd()
                except Exception:
                    self.home = "/"

    async def close(self) -> None:
        async with self._lock:
            await self.driver.close()

    async def _call(self, fn):
        async with self._lock:
            for attempt in (1, 2):
                if not self.driver.connected:
                    await connect_with_backoff(self.driver, self.backoff)
                try:
                    return await fn(self.driver)
                except ConnectionLost:
                    if attempt == 2:
                        raise
                    await self.driver.close()

    async def list(self, path: str, *, refresh: bool = False) -> list[RemoteEntry]:
        if not refresh and (cached := self.cache.get(path)) is not None:
            return cached
        entries = await self._call(lambda d: d.list(path))
        self.cache.put(path, entries)
        return entries

    async def stat(self, path: str) -> RemoteEntry | None:
        return await self._call(lambda d: d.stat(path))

    async def mkdir(self, path: str) -> None:
        await self._call(lambda d: d.mkdir(path))
        self.cache.invalidate(posixpath.dirname(path))

    async def rename(self, src: str, dst: str) -> None:
        await self._call(lambda d: d.rename(src, dst))
        self.cache.invalidate(posixpath.dirname(src))
        self.cache.invalidate(posixpath.dirname(dst))

    async def delete(self, entry: RemoteEntry) -> None:
        """Supprime un fichier ou un dossier (récursivement)."""

        async def _rm(d: ProtocolDriver, e: RemoteEntry) -> None:
            if e.is_dir and not e.is_link:
                for child in await d.list(e.path):
                    await _rm(d, child)
                await d.rmdir(e.path)
                self.cache.invalidate(e.path)
            else:
                await d.remove(e.path)

        await self._call(lambda d: _rm(d, entry))
        self.cache.invalidate(posixpath.dirname(entry.path))
