"""Préférences de l'application (JSON)."""

from __future__ import annotations

import contextlib
import json
from dataclasses import asdict, dataclass, fields
from pathlib import Path

from .models import ConflictPolicy
from .paths import settings_file


@dataclass
class AppSettings:
    workers: int = 4
    conflict_policy: str = ConflictPolicy.OVERWRITE_IF_NEWER.value
    bandwidth_limit_kib: int = 0  # 0 = illimité
    verify_hash: bool = True
    cache_ttl: float = 30.0
    last_local_dir: str = ""
    last_site: str = ""

    @classmethod
    def load(cls, path: Path | None = None) -> AppSettings:
        path = path or settings_file()
        data: dict = {}
        if path.is_file():
            with contextlib.suppress(ValueError, OSError):
                data = json.loads(path.read_text(encoding="utf-8"))
        known = {f.name for f in fields(cls)}
        return cls(**{k: v for k, v in data.items() if k in known})

    def save(self, path: Path | None = None) -> None:
        path = path or settings_file()
        path.write_text(json.dumps(asdict(self), indent=2), encoding="utf-8")
