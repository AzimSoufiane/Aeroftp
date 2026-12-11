"""Télémétrie de débit : lissage EMA du débit instantané et calcul de l'ETA.

R_ema(t) = α · ΔB/Δt + (1 − α) · R_ema(t − 1),  α = 0.25, échantillonné toutes les 500 ms.
"""

from __future__ import annotations

import time
from collections.abc import Callable

DEFAULT_ALPHA = 0.25
DEFAULT_INTERVAL = 0.5


class RateMeter:
    def __init__(
        self,
        alpha: float = DEFAULT_ALPHA,
        interval: float = DEFAULT_INTERVAL,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        if not 0 < alpha <= 1:
            raise ValueError("alpha doit être dans ]0, 1]")
        self.alpha = alpha
        self.interval = interval
        self._clock = clock
        self._last_t = clock()
        self._last_bytes = 0
        self._total = 0
        self.rate: float = 0.0
        self._primed = False

    @property
    def total(self) -> int:
        return self._total

    def add(self, nbytes: int) -> bool:
        """Comptabilise `nbytes`. Retourne True si un nouvel échantillon a été calculé."""
        self._total += nbytes
        return self.sample()

    def sample(self, force: bool = False) -> bool:
        now = self._clock()
        dt = now - self._last_t
        if dt <= 0 or (dt < self.interval and not force):
            return False
        instant = (self._total - self._last_bytes) / dt
        if self._primed:
            self.rate = self.alpha * instant + (1 - self.alpha) * self.rate
        else:
            self.rate = instant
            self._primed = True
        self._last_t = now
        self._last_bytes = self._total
        return True

    def eta(self, remaining: int) -> float | None:
        if remaining <= 0:
            return 0.0
        if self.rate <= 0:
            return None
        return remaining / self.rate


def format_bytes(n: float) -> str:
    for unit in ("o", "Kio", "Mio", "Gio", "Tio"):
        if abs(n) < 1024 or unit == "Tio":
            return f"{n:.0f} {unit}" if unit == "o" else f"{n:.1f} {unit}"
        n /= 1024
    return f"{n:.1f} Tio"


def format_eta(seconds: float | None) -> str:
    if seconds is None:
        return "—"
    s = int(round(seconds))
    h, rem = divmod(s, 3600)
    m, s = divmod(rem, 60)
    return f"{h}:{m:02d}:{s:02d}" if h else f"{m}:{s:02d}"
