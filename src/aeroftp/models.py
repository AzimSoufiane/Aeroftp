"""Modèles de données partagés entre les couches."""

from __future__ import annotations

import enum
import uuid
from dataclasses import dataclass, field
from datetime import UTC, datetime
from urllib.parse import unquote, urlsplit


class Protocol(enum.StrEnum):
    FTP = "ftp"
    FTPS = "ftps"  # TLS explicite (AUTH TLS) sur le port 21
    FTPS_IMPLICIT = "ftps-implicit"  # TLS implicite sur le port 990
    SFTP = "sftp"

    @property
    def default_port(self) -> int:
        return {
            Protocol.FTP: 21,
            Protocol.FTPS: 21,
            Protocol.FTPS_IMPLICIT: 990,
            Protocol.SFTP: 22,
        }[self]


class ConflictPolicy(enum.StrEnum):
    OVERWRITE = "overwrite"  # Écraser
    SKIP = "skip"  # Ignorer
    RENAME = "rename"  # Renommer
    OVERWRITE_IF_NEWER = "newer"  # Écraser si plus récent


class Direction(enum.StrEnum):
    DOWNLOAD = "download"
    UPLOAD = "upload"


class TransferState(enum.StrEnum):
    QUEUED = "queued"
    RUNNING = "running"
    RETRYING = "retrying"
    DONE = "done"
    SKIPPED = "skipped"
    FAILED = "failed"
    CANCELLED = "cancelled"

    @property
    def finished(self) -> bool:
        return self in (
            TransferState.DONE,
            TransferState.SKIPPED,
            TransferState.FAILED,
            TransferState.CANCELLED,
        )


@dataclass(slots=True, frozen=True)
class RemoteEntry:
    """Entrée de répertoire normalisée, quel que soit le protocole."""

    name: str
    path: str
    is_dir: bool
    size: int = 0
    mtime: datetime | None = None  # toujours en UTC
    permissions: int | None = None  # bits POSIX (ex. 0o644)
    is_link: bool = False

    @property
    def permissions_str(self) -> str:
        if self.permissions is None:
            return ""
        flags = "rwxrwxrwx"
        bits = "".join(
            flags[i] if self.permissions & (1 << (8 - i)) else "-" for i in range(9)
        )
        return ("d" if self.is_dir else "-") + bits


@dataclass(slots=True)
class SiteProfile:
    """Profil de connexion. Le mot de passe n'est jamais persisté en clair."""

    name: str
    host: str
    protocol: Protocol = Protocol.SFTP
    port: int | None = None
    username: str = "anonymous"
    password: str | None = field(default=None, repr=False)
    key_path: str | None = None  # clé privée SSH (Ed25519 / RSA)
    remote_dir: str = "/"
    verify_tls: bool = True
    known_hosts: str | None = None  # chemin ; None = ~/.ssh/known_hosts
    id: str = field(default_factory=lambda: uuid.uuid4().hex)

    @property
    def effective_port(self) -> int:
        return self.port or self.protocol.default_port

    @property
    def url(self) -> str:
        scheme = "ftps" if self.protocol == Protocol.FTPS_IMPLICIT else self.protocol.value
        return f"{scheme}://{self.username}@{self.host}:{self.effective_port}{self.remote_dir}"

    @classmethod
    def from_url(cls, url: str, name: str | None = None) -> SiteProfile:
        """Construit un profil depuis `sftp://user:mdp@hote:22/chemin`."""
        parts = urlsplit(url)
        scheme = parts.scheme.lower()
        if scheme == "ftps" and parts.port == 990:
            protocol = Protocol.FTPS_IMPLICIT
        else:
            try:
                protocol = Protocol(scheme)
            except ValueError as exc:
                raise ValueError(f"Protocole non supporté : {parts.scheme!r}") from exc
        if not parts.hostname:
            raise ValueError(f"Hôte manquant dans l'URL : {url!r}")
        return cls(
            name=name or parts.hostname,
            host=parts.hostname,
            protocol=protocol,
            port=parts.port,
            username=unquote(parts.username) if parts.username else "anonymous",
            password=unquote(parts.password) if parts.password else None,
            remote_dir=parts.path or "/",
        )

    def to_dict(self) -> dict:
        return {
            "id": self.id,
            "name": self.name,
            "host": self.host,
            "protocol": self.protocol.value,
            "port": self.port,
            "username": self.username,
            "key_path": self.key_path,
            "remote_dir": self.remote_dir,
            "verify_tls": self.verify_tls,
            "known_hosts": self.known_hosts,
        }

    @classmethod
    def from_dict(cls, data: dict) -> SiteProfile:
        data = dict(data)
        data["protocol"] = Protocol(data.get("protocol", "sftp"))
        data.pop("password", None)
        allowed = {f for f in cls.__dataclass_fields__}
        return cls(**{k: v for k, v in data.items() if k in allowed})


@dataclass(slots=True)
class TransferTask:
    """Tâche atomique de la file : un fichier à transférer."""

    direction: Direction
    local_path: str
    remote_path: str
    size: int = 0
    remote_mtime: datetime | None = None
    state: TransferState = TransferState.QUEUED
    transferred: int = 0
    resumed_from: int = 0
    rate: float = 0.0  # octets/s (EMA)
    eta: float | None = None  # secondes
    attempts: int = 0
    error: str | None = None
    sha256: str | None = None
    id: str = field(default_factory=lambda: uuid.uuid4().hex)
    created: datetime = field(default_factory=lambda: datetime.now(UTC))

    @property
    def progress(self) -> float:
        if self.size <= 0:
            return 1.0 if self.state == TransferState.DONE else 0.0
        return min(1.0, self.transferred / self.size)
