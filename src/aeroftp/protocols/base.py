"""Couche 3 — abstraction protocolaire.

Interface unifiée qui traduit les opérations abstraites (LIST, GET, PUT, STAT, REST)
vers FTP, FTPS ou SFTP. Une instance de pilote = une connexion au serveur.
"""

from __future__ import annotations

import abc
import posixpath
from collections.abc import AsyncIterator
from contextlib import AbstractAsyncContextManager
from typing import Protocol as TypingProtocol

from ..errors import RemoteError
from ..models import RemoteEntry, SiteProfile


class RemoteReader(TypingProtocol):
    async def read(self, n: int) -> bytes: ...


class RemoteWriter(TypingProtocol):
    async def write(self, data: bytes) -> None: ...


class ProtocolDriver(abc.ABC):
    """Pilote d'un protocole. Les méthodes ne sont pas réentrantes : une connexion
    ne sert qu'à une opération à la fois (le gestionnaire de sessions s'en charge)."""

    def __init__(self, profile: SiteProfile) -> None:
        self.profile = profile
        self.features: set[str] = set()

    # --- cycle de vie -----------------------------------------------------
    @abc.abstractmethod
    async def connect(self) -> None: ...

    @abc.abstractmethod
    async def close(self) -> None: ...

    @property
    @abc.abstractmethod
    def connected(self) -> bool: ...

    async def __aenter__(self) -> ProtocolDriver:
        await self.connect()
        return self

    async def __aexit__(self, *exc: object) -> None:
        await self.close()

    # --- navigation -------------------------------------------------------
    @abc.abstractmethod
    async def pwd(self) -> str: ...

    @abc.abstractmethod
    async def list(self, path: str) -> list[RemoteEntry]: ...

    @abc.abstractmethod
    async def stat(self, path: str) -> RemoteEntry | None:
        """Retourne None si le chemin n'existe pas."""

    # --- modifications ----------------------------------------------------
    @abc.abstractmethod
    async def mkdir(self, path: str) -> None: ...

    async def makedirs(self, path: str) -> None:
        parts = [p for p in path.split("/") if p]
        current = "/" if path.startswith("/") else ""
        for part in parts:
            current = posixpath.join(current, part) if current else part
            entry = await self.stat(current)
            if entry is None:
                try:
                    await self.mkdir(current)
                except RemoteError:
                    # Un autre worker a pu créer le dossier entre-temps.
                    entry = await self.stat(current)
                    if entry is None or not entry.is_dir:
                        raise
            elif not entry.is_dir:
                raise NotADirectoryError(current)

    @abc.abstractmethod
    async def remove(self, path: str) -> None: ...

    @abc.abstractmethod
    async def rmdir(self, path: str) -> None: ...

    @abc.abstractmethod
    async def rename(self, src: str, dst: str) -> None: ...

    # --- flux de données --------------------------------------------------
    @abc.abstractmethod
    def open_read(self, path: str, offset: int = 0) -> AbstractAsyncContextManager[RemoteReader]:
        """Flux de lecture positionné à `offset` (REST en FTP, offset natif en SFTP)."""

    @abc.abstractmethod
    def open_write(
        self, path: str, offset: int = 0
    ) -> AbstractAsyncContextManager[RemoteWriter]:
        """Flux d'écriture ; si offset > 0, reprend un fichier partiel à cet octet."""

    # --- intégrité --------------------------------------------------------
    async def remote_sha256(self, path: str) -> str | None:
        """Empreinte SHA-256 calculée côté serveur, ou None si non supporté."""
        return None

    async def walk(self, path: str) -> AsyncIterator[tuple[str, list[RemoteEntry]]]:
        """Parcours récursif en largeur."""
        pending = [path]
        while pending:
            current = pending.pop(0)
            entries = await self.list(current)
            yield current, entries
            pending.extend(e.path for e in entries if e.is_dir and not e.is_link)


def join(parent: str, name: str) -> str:
    return posixpath.join(parent or "/", name)
