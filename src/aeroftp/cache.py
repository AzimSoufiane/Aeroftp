"""Cache mémoire des listings de répertoires avec TTL configurable."""

from __future__ import annotations

import time
from collections.abc import Callable

from .models import RemoteEntry


class ListingCache:
    def __init__(self, ttl: float = 30.0, clock: Callable[[], float] = time.monotonic) -> None:
        self.ttl = ttl
        self._clock = clock
        self._data: dict[str, tuple[float, list[RemoteEntry]]] = {}

    @staticmethod
    def _key(path: str) -> str:
        return path.rstrip("/") or "/"

    def get(self, path: str) -> list[RemoteEntry] | None:
        item = self._data.get(self._key(path))
        if item is None:
            return None
        stamp, entries = item
        if self.ttl <= 0 or self._clock() - stamp > self.ttl:
            self._data.pop(self._key(path), None)
            return None
        return entries

    def put(self, path: str, entries: list[RemoteEntry]) -> None:
        self._data[self._key(path)] = (self._clock(), list(entries))

    def invalidate(self, path: str | None = None) -> None:
        if path is None:
            self._data.clear()
        else:
            self._data.pop(self._key(path), None)

    def __len__(self) -> int:
        return len(self._data)
