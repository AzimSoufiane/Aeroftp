"""Pilote FTP / FTPS (TLS explicite via AUTH TLS, ou implicite sur le port 990)."""

from __future__ import annotations

import asyncio
import contextlib
import posixpath
import re
import ssl
from collections.abc import AsyncIterator
from datetime import UTC, datetime

import aioftp

from ..errors import (
    AuthenticationError,
    CertificateError,
    ConnectionLost,
    RemoteError,
)
from ..models import Protocol, RemoteEntry, SiteProfile
from .base import ProtocolDriver, RemoteReader, RemoteWriter

_SHA_RE = re.compile(r"\b([0-9a-fA-F]{64})\b")


def make_tls_context(verify: bool) -> ssl.SSLContext:
    ctx = ssl.create_default_context()
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    if not verify:
        ctx.check_hostname = False
        ctx.verify_mode = ssl.CERT_NONE
    return ctx


def _parse_modify(value: str | None) -> datetime | None:
    if not value:
        return None
    value = value.split(".")[0]
    try:
        return datetime.strptime(value, "%Y%m%d%H%M%S").replace(tzinfo=UTC)
    except ValueError:
        return None


def _parse_mode(info: dict) -> int | None:
    mode = info.get("unix.mode")
    if mode is None:
        return None
    if isinstance(mode, int):
        return mode & 0o777
    try:
        return int(str(mode), 8) & 0o777
    except ValueError:
        return None


def _translate(exc: BaseException) -> BaseException:
    if isinstance(exc, aioftp.StatusCodeError):
        codes = [str(c) for c in exc.received_codes]
        if any(c in ("530", "331", "332") for c in codes):
            return AuthenticationError(f"Authentification refusée : {exc.info}")
        if any(c.startswith("4") for c in codes):
            return ConnectionLost(f"Erreur transitoire du serveur : {codes} {exc.info}")
        return RemoteError(f"Le serveur a refusé l'opération : {codes} {exc.info}")
    if isinstance(exc, ssl.SSLCertVerificationError):
        return CertificateError(str(exc))
    if isinstance(exc, (OSError, asyncio.TimeoutError, ConnectionError, EOFError)):
        return ConnectionLost(str(exc) or type(exc).__name__)
    return exc


class FTPDriver(ProtocolDriver):
    """FTP en clair, FTPS explicite (AUTH TLS) ou implicite selon le profil."""

    def __init__(
        self,
        profile: SiteProfile,
        *,
        socket_timeout: float = 30.0,
        connection_timeout: float = 15.0,
    ) -> None:
        super().__init__(profile)
        self._socket_timeout = socket_timeout
        self._connection_timeout = connection_timeout
        self._client: aioftp.Client | None = None
        self._lock = asyncio.Lock()

    @property
    def tls(self) -> bool:
        return self.profile.protocol in (Protocol.FTPS, Protocol.FTPS_IMPLICIT)

    @property
    def connected(self) -> bool:
        return self._client is not None

    @contextlib.asynccontextmanager
    async def _op(self) -> AsyncIterator[aioftp.Client]:
        async with self._lock:
            if self._client is None:
                raise ConnectionLost("Non connecté")
            try:
                yield self._client
            except (TimeoutError, aioftp.StatusCodeError, OSError, ssl.SSLError) as exc:
                err = _translate(exc)
                if isinstance(err, ConnectionLost):
                    self._drop()
                raise err from exc

    def _drop(self) -> None:
        if self._client is not None:
            with contextlib.suppress(Exception):
                self._client.close()
        self._client = None

    async def connect(self) -> None:
        p = self.profile
        implicit = p.protocol == Protocol.FTPS_IMPLICIT
        ctx = make_tls_context(p.verify_tls) if self.tls else None
        client = aioftp.Client(
            ssl=ctx if implicit else None,
            socket_timeout=self._socket_timeout,
            connection_timeout=self._connection_timeout,
            encoding="utf-8",
        )
        try:
            await client.connect(p.host, p.effective_port)
            if p.protocol == Protocol.FTPS:
                await client.upgrade_to_tls(ctx)  # AUTH TLS + PBSZ 0 + PROT P
            await client.login(p.username, p.password or "")
            if implicit:
                await client.command("PBSZ 0", "200")
                await client.command("PROT P", "200")
            self._client = client
            await self._detect_features()
            if "UTF8" in self.features:
                with contextlib.suppress(aioftp.StatusCodeError):
                    await client.command("OPTS UTF8 ON", "2xx")
            with contextlib.suppress(aioftp.StatusCodeError):
                await client.command("TYPE I", "200")
        except BaseException as exc:
            with contextlib.suppress(Exception):
                client.close()
            self._client = None
            if isinstance(exc, asyncio.CancelledError):
                raise
            raise _translate(exc) from exc

    async def _detect_features(self) -> None:
        assert self._client is not None
        try:
            _code, lines = await self._client.command("FEAT", "211")
        except aioftp.StatusCodeError:
            self.features = set()
            return
        feats: set[str] = set()
        for line in lines[1:]:
            token = line.strip().split(" ")[0].upper()
            if token and not token.startswith("211") and token != "END":
                feats.add(token)
        self.features = feats

    async def close(self) -> None:
        client, self._client = self._client, None
        if client is None:
            return
        try:
            await asyncio.wait_for(client.quit(), 3)
        except Exception:
            pass
        finally:
            with contextlib.suppress(Exception):
                client.close()

    async def pwd(self) -> str:
        async with self._op() as c:
            return str(await c.get_current_directory())

    def _entry(self, path: str, info: dict) -> RemoteEntry:
        kind = info.get("type", "file")
        size = info.get("size")
        return RemoteEntry(
            name=posixpath.basename(path.rstrip("/")) or path,
            path=path,
            is_dir=kind in ("dir", "cdir", "pdir"),
            size=int(size) if size and str(size).isdigit() else 0,
            mtime=_parse_modify(info.get("modify")),
            permissions=_parse_mode(info),
            is_link="link_dst" in info,
        )

    async def list(self, path: str) -> list[RemoteEntry]:
        async with self._op() as c:
            raw = await c.list(path)
        out = []
        for p, info in raw:
            if info.get("type") in ("cdir", "pdir"):
                continue
            full = posixpath.join(path, p.name) if not str(p).startswith("/") else str(p)
            out.append(self._entry(full, info))
        out.sort(key=lambda e: (not e.is_dir, e.name.lower()))
        return out

    async def stat(self, path: str) -> RemoteEntry | None:
        try:
            async with self._op() as c:
                info = await c.stat(path)
        except RemoteError:
            return None
        return self._entry(path, info)

    async def mkdir(self, path: str) -> None:
        async with self._op() as c:
            await c.make_directory(path, parents=False)

    async def remove(self, path: str) -> None:
        async with self._op() as c:
            await c.remove_file(path)

    async def rmdir(self, path: str) -> None:
        async with self._op() as c:
            await c.remove_directory(path)

    async def rename(self, src: str, dst: str) -> None:
        try:
            async with self._op() as c:
                await c.rename(src, dst)
        except RemoteError:
            # Certains serveurs refusent RNTO sur un fichier existant.
            if await self.stat(dst) is None:
                raise
            await self.remove(dst)
            async with self._op() as c:
                await c.rename(src, dst)

    @contextlib.asynccontextmanager
    async def open_read(self, path: str, offset: int = 0) -> AsyncIterator[RemoteReader]:
        async with self._op() as c:
            try:
                async with c.download_stream(path, offset=offset) as stream:
                    yield stream
            except BaseException:
                # Un transfert interrompu désynchronise le canal de contrôle :
                # on abandonne la connexion, le gestionnaire se reconnectera.
                self._drop()
                raise

    @contextlib.asynccontextmanager
    async def open_write(self, path: str, offset: int = 0) -> AsyncIterator[RemoteWriter]:
        async with self._op() as c:
            try:
                async with c.upload_stream(path, offset=offset) as stream:
                    yield stream
            except BaseException:
                # Un transfert interrompu désynchronise le canal de contrôle :
                # on abandonne la connexion, le gestionnaire se reconnectera.
                self._drop()
                raise

    async def remote_sha256(self, path: str) -> str | None:
        async with self._op() as c:
            if "XSHA256" in self.features:
                with contextlib.suppress(aioftp.StatusCodeError):
                    _code, info = await c.command(f"XSHA256 {path}", "2xx")
                    if m := _SHA_RE.search(" ".join(info)):
                        return m.group(1).lower()
            if "HASH" in self.features:
                with contextlib.suppress(aioftp.StatusCodeError):
                    await c.command("OPTS HASH SHA-256", "200")
                    _code, info = await c.command(f"HASH {path}", "213")
                    if m := _SHA_RE.search(" ".join(info)):
                        return m.group(1).lower()
        return None
