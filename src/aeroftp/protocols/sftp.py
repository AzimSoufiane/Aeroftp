"""Pilote SFTP (SSHv2) basé sur asyncssh."""

from __future__ import annotations

import asyncio
import contextlib
import posixpath
import shlex
import stat as statmod
from collections.abc import AsyncIterator
from datetime import UTC, datetime
from pathlib import Path

import asyncssh

from ..errors import (
    AuthenticationError,
    ConnectionLost,
    HostKeyMismatch,
    HostKeyUnknown,
    RemoteError,
)
from ..models import RemoteEntry, SiteProfile
from ..paths import known_hosts_file
from .base import ProtocolDriver, RemoteReader, RemoteWriter


def _host_pattern(host: str, port: int) -> str:
    return host if port == 22 else f"[{host}]:{port}"


def _known_hosts_sources(profile: SiteProfile) -> list[Path]:
    if profile.known_hosts:
        return [Path(profile.known_hosts).expanduser()]
    return [Path.home() / ".ssh" / "known_hosts", known_hosts_file()]


def load_known_hosts(profile: SiteProfile) -> asyncssh.SSHKnownHosts:
    text = ""
    for path in _known_hosts_sources(profile):
        if path.is_file():
            text += path.read_text(encoding="utf-8", errors="replace") + "\n"
    return asyncssh.import_known_hosts(text)


def host_is_known(profile: SiteProfile) -> bool:
    """Vrai si known_hosts contient déjà au moins une clé pour cet hôte."""
    known = load_known_hosts(profile)
    keys = known.match(profile.host, "", profile.effective_port)
    return any(keys[:3])


async def fetch_host_key(profile: SiteProfile) -> asyncssh.SSHKey:
    return await asyncssh.get_server_host_key(profile.host, profile.effective_port)


def trust_host_key(profile: SiteProfile, key: asyncssh.SSHKey) -> Path:
    """Ajoute la clé approuvée par l'utilisateur au known_hosts d'AeroFTP."""
    target = (
        Path(profile.known_hosts).expanduser() if profile.known_hosts else known_hosts_file()
    )
    target.parent.mkdir(parents=True, exist_ok=True)
    line = key.export_public_key("openssh").decode().strip().split(" ")
    entry = f"{_host_pattern(profile.host, profile.effective_port)} {line[0]} {line[1]}\n"
    with target.open("a", encoding="utf-8") as fh:
        fh.write(entry)
    return target


def _translate(exc: BaseException) -> BaseException:
    if isinstance(exc, asyncssh.PermissionDenied):
        return AuthenticationError(f"Authentification refusée : {exc.reason}")
    if isinstance(exc, asyncssh.SFTPError):
        if exc.code in (asyncssh.FX_CONNECTION_LOST, asyncssh.FX_NO_CONNECTION):
            return ConnectionLost(exc.reason)
        return RemoteError(exc.reason)
    if isinstance(exc, (asyncssh.DisconnectError, asyncssh.ConnectionLost)):
        return ConnectionLost(str(exc))
    if isinstance(exc, (OSError, asyncio.TimeoutError, ConnectionError, EOFError)):
        return ConnectionLost(str(exc) or type(exc).__name__)
    return exc


class _Reader:
    def __init__(self, fh: asyncssh.SFTPClientFile, offset: int) -> None:
        self._fh = fh
        self._pos = offset

    async def read(self, n: int) -> bytes:
        data = await self._fh.read(n, self._pos)
        self._pos += len(data)
        return data


class _Writer:
    def __init__(self, fh: asyncssh.SFTPClientFile, offset: int) -> None:
        self._fh = fh
        self._pos = offset

    async def write(self, data: bytes) -> None:
        await self._fh.write(data, self._pos)
        self._pos += len(data)


class SFTPDriver(ProtocolDriver):
    def __init__(self, profile: SiteProfile, *, connect_timeout: float = 15.0) -> None:
        super().__init__(profile)
        self._timeout = connect_timeout
        self._conn: asyncssh.SSHClientConnection | None = None
        self._sftp: asyncssh.SFTPClient | None = None
        self._exec_ok: bool | None = None

    @property
    def connected(self) -> bool:
        return self._sftp is not None

    async def connect(self) -> None:
        p = self.profile
        kwargs: dict = {
            "host": p.host,
            "port": p.effective_port,
            "username": p.username,
            "known_hosts": load_known_hosts(p),
            "connect_timeout": self._timeout,
            "keepalive_interval": 15,
        }
        if p.password:
            kwargs["password"] = p.password
        if p.key_path:
            kwargs["client_keys"] = [str(Path(p.key_path).expanduser())]
        # Sinon : clés par défaut (~/.ssh/id_*) et agent SSH.
        try:
            self._conn = await asyncssh.connect(**kwargs)
            self._sftp = await self._conn.start_sftp_client()
        except asyncssh.HostKeyNotVerifiable as exc:
            await self.close()
            if host_is_known(p):
                raise HostKeyMismatch(
                    f"La clé d'hôte de {p.host}:{p.effective_port} a CHANGÉ. "
                    "Connexion refusée (possible attaque de l'homme du milieu)."
                ) from exc
            key = await fetch_host_key(p)
            raise HostKeyUnknown(
                p.host, p.effective_port, key.get_fingerprint("sha256"), key
            ) from exc
        except BaseException as exc:
            await self.close()
            if isinstance(exc, asyncio.CancelledError):
                raise
            raise _translate(exc) from exc
        self.features = {"REST", "SFTP"}

    async def close(self) -> None:
        sftp, self._sftp = self._sftp, None
        conn, self._conn = self._conn, None
        if sftp is not None:
            with contextlib.suppress(Exception):
                sftp.exit()
        if conn is not None:
            conn.close()
            with contextlib.suppress(Exception):
                await asyncio.wait_for(conn.wait_closed(), 3)

    @contextlib.asynccontextmanager
    async def _op(self) -> AsyncIterator[asyncssh.SFTPClient]:
        if self._sftp is None:
            raise ConnectionLost("Non connecté")
        try:
            yield self._sftp
        except (TimeoutError, asyncssh.Error, OSError) as exc:
            err = _translate(exc)
            if isinstance(err, ConnectionLost):
                await self.close()
            raise err from exc

    @staticmethod
    def _entry(path: str, attrs: asyncssh.SFTPAttrs, is_link: bool = False) -> RemoteEntry:
        perms = attrs.permissions
        is_dir = attrs.type == asyncssh.FILEXFER_TYPE_DIRECTORY or (
            perms is not None and statmod.S_ISDIR(perms)
        )
        mtime = (
            datetime.fromtimestamp(attrs.mtime, tz=UTC) if attrs.mtime is not None else None
        )
        return RemoteEntry(
            name=posixpath.basename(path.rstrip("/")) or path,
            path=path,
            is_dir=is_dir,
            size=attrs.size or 0,
            mtime=mtime,
            permissions=(perms & 0o777) if perms is not None else None,
            is_link=is_link,
        )

    async def pwd(self) -> str:
        async with self._op() as s:
            return await s.realpath(".")

    async def list(self, path: str) -> list[RemoteEntry]:
        async with self._op() as s:
            names = await s.readdir(path)
            out: list[RemoteEntry] = []
            for n in names:
                name = n.filename if isinstance(n.filename, str) else n.filename.decode()
                if name in (".", ".."):
                    continue
                full = posixpath.join(path, name)
                attrs = n.attrs
                is_link = attrs.type == asyncssh.FILEXFER_TYPE_SYMLINK
                if is_link:
                    with contextlib.suppress(asyncssh.SFTPError):
                        attrs = await s.stat(full)
                out.append(self._entry(full, attrs, is_link))
        out.sort(key=lambda e: (not e.is_dir, e.name.lower()))
        return out

    async def stat(self, path: str) -> RemoteEntry | None:
        try:
            async with self._op() as s:
                attrs = await s.stat(path)
        except RemoteError:
            return None
        return self._entry(path, attrs)

    async def mkdir(self, path: str) -> None:
        async with self._op() as s:
            await s.mkdir(path)

    async def remove(self, path: str) -> None:
        async with self._op() as s:
            await s.remove(path)

    async def rmdir(self, path: str) -> None:
        async with self._op() as s:
            await s.rmdir(path)

    async def rename(self, src: str, dst: str) -> None:
        async with self._op() as s:
            try:
                await s.posix_rename(src, dst)  # écrase la destination
            except (asyncssh.SFTPOpUnsupported, asyncssh.SFTPError):
                if await s.exists(dst):
                    await s.remove(dst)
                await s.rename(src, dst)

    @contextlib.asynccontextmanager
    async def open_read(self, path: str, offset: int = 0) -> AsyncIterator[RemoteReader]:
        async with self._op() as s, s.open(path, "rb") as fh:
            yield _Reader(fh, offset)

    @contextlib.asynccontextmanager
    async def open_write(self, path: str, offset: int = 0) -> AsyncIterator[RemoteWriter]:
        mode = "r+b" if offset > 0 else "wb"
        async with self._op() as s, s.open(path, mode) as fh:
            yield _Writer(fh, offset)

    async def remote_sha256(self, path: str) -> str | None:
        if self._conn is None or self._exec_ok is False:
            return None
        try:
            result = await asyncio.wait_for(
                self._conn.run(f"sha256sum -- {shlex.quote(path)}", check=False), 120
            )
        except (TimeoutError, asyncssh.Error, OSError):
            self._exec_ok = False
            return None
        out = result.stdout if isinstance(result.stdout, str) else ""
        token = out.strip().split(" ")[0] if out else ""
        if result.exit_status == 0 and len(token) == 64:
            self._exec_ok = True
            return token.lower()
        self._exec_ok = False
        return None
