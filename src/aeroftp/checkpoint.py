"""Points de contrôle persistants pour la reprise déterministe des transferts.

Un checkpoint mémorise, pour un transfert donné, le dernier octet validé (B_ack)
et l'identité de la source (taille + date de modification). À la reprise, le
fichier partiel n'est réutilisé que si la source n'a pas changé.
"""

from __future__ import annotations

import contextlib
import hashlib
import json
import os
import tempfile
import threading
import time
from dataclasses import asdict, dataclass, field
from pathlib import Path


def checkpoint_key(site_id: str, direction: str, remote_path: str, local_path: str) -> str:
    raw = "\x1f".join((site_id, direction, remote_path, os.path.abspath(local_path)))
    return hashlib.sha1(raw.encode()).hexdigest()


@dataclass(slots=True)
class Checkpoint:
    key: str
    site_id: str
    direction: str
    local_path: str
    remote_path: str
    offset: int  # B_ack : octets validés côté destination
    source_size: int
    source_mtime: float | None  # horodatage POSIX de la source
    updated: float = field(default_factory=time.time)

    def matches_source(self, size: int, mtime: float | None) -> bool:
        if size != self.source_size:
            return False
        if self.source_mtime is None or mtime is None:
            return True
        return abs(self.source_mtime - mtime) < 2.0  # tolérance FTP (secondes)


class CheckpointStore:
    """Stockage JSON atomique. `path=None` : en mémoire uniquement."""

    def __init__(self, path: Path | None = None) -> None:
        self.path = path
        self._lock = threading.Lock()
        self._items: dict[str, Checkpoint] = {}
        if path is not None and path.is_file():
            with contextlib.suppress(ValueError, OSError, TypeError):
                data = json.loads(path.read_text(encoding="utf-8"))
                for raw in data.get("checkpoints", []):
                    cp = Checkpoint(**raw)
                    self._items[cp.key] = cp

    def get(self, key: str) -> Checkpoint | None:
        with self._lock:
            return self._items.get(key)

    def all(self) -> list[Checkpoint]:
        with self._lock:
            return list(self._items.values())

    def save(self, cp: Checkpoint) -> None:
        cp.updated = time.time()
        with self._lock:
            self._items[cp.key] = cp
            self._flush()

    def remove(self, key: str) -> None:
        with self._lock:
            if self._items.pop(key, None) is not None:
                self._flush()

    def _flush(self) -> None:
        if self.path is None:
            return
        self.path.parent.mkdir(parents=True, exist_ok=True)
        payload = {"version": 1, "checkpoints": [asdict(c) for c in self._items.values()]}
        fd, tmp = tempfile.mkstemp(dir=self.path.parent, prefix=".checkpoints-")
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                json.dump(payload, fh, indent=1)
                fh.flush()
                os.fsync(fh.fileno())
            os.replace(tmp, self.path)
        except BaseException:
            with contextlib.suppress(OSError):
                os.unlink(tmp)
            raise
