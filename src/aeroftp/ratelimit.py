"""Limiteur de bande passante global (seau à jetons) partagé entre workers."""

from __future__ import annotations

import asyncio
import time


class TokenBucket:
    def __init__(self, rate: float | None = None, burst: float | None = None) -> None:
        self._rate: float | None = None
        self._capacity = 0.0
        self._tokens = 0.0
        self._last = time.monotonic()
        self._lock = asyncio.Lock()
        self.set_rate(rate, burst)

    @property
    def rate(self) -> float | None:
        return self._rate

    def set_rate(self, rate: float | None, burst: float | None = None) -> None:
        """`rate` en octets/s ; None ou 0 désactive la limite."""
        self._rate = rate if rate and rate > 0 else None
        if self._rate:
            self._capacity = burst or max(self._rate / 4, 64 * 1024)
            self._tokens = min(self._tokens, self._capacity)

    async def acquire(self, n: int) -> None:
        if not self._rate:
            return
        async with self._lock:
            while True:
                now = time.monotonic()
                self._tokens = min(
                    self._capacity, self._tokens + (now - self._last) * self._rate
                )
                self._last = now
                # Autorise un bloc plus gros que la capacité en s'endettant.
                need = min(n, self._capacity)
                if self._tokens >= need:
                    self._tokens -= n
                    return
                await asyncio.sleep((need - self._tokens) / self._rate)
                if not self._rate:
                    return
