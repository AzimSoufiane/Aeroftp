"""Reconnexion avec backoff exponentiel plafonné et gigue."""

from __future__ import annotations

import random
from dataclasses import dataclass


@dataclass(slots=True)
class Backoff:
    base: float = 0.5
    factor: float = 2.0
    maximum: float = 30.0
    jitter: float = 0.2  # ± 20 %
    max_attempts: int = 6

    def delay(self, attempt: int) -> float:
        """Délai avant la tentative `attempt` (1-indexée)."""
        raw = min(self.maximum, self.base * self.factor ** max(0, attempt - 1))
        if self.jitter:
            raw *= 1 + random.uniform(-self.jitter, self.jitter)
        return max(0.0, raw)
