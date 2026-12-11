"""Serveurs FTP/FTPS (pyftpdlib) et SFTP (asyncssh) locaux pour les tests d'intégration."""

from __future__ import annotations

import datetime as dt
import socket
import threading
from pathlib import Path

import asyncssh
import pytest
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import NameOID

from aeroftp.models import Protocol, SiteProfile

USER, PASSWORD = "aero", "s3cret!"


@pytest.fixture(autouse=True)
def _isolated_home(tmp_path, monkeypatch):
    monkeypatch.setenv("AEROFTP_HOME", str(tmp_path / "home"))
    monkeypatch.setenv("PYTHON_KEYRING_BACKEND", "keyring.backends.null.Keyring")


def _free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def _self_signed(directory: Path) -> tuple[Path, Path]:
    key = ec.generate_private_key(ec.SECP256R1())
    name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, "localhost")])
    now = dt.datetime.now(dt.UTC)
    cert = (
        x509.CertificateBuilder()
        .subject_name(name)
        .issuer_name(name)
        .public_key(key.public_key())
        .serial_number(x509.random_serial_number())
        .not_valid_before(now - dt.timedelta(days=1))
        .not_valid_after(now + dt.timedelta(days=1))
        .add_extension(x509.SubjectAlternativeName([x509.DNSName("localhost")]), False)
        .sign(key, hashes.SHA256())
    )
    cert_path, key_path = directory / "cert.pem", directory / "key.pem"
    cert_path.write_bytes(cert.public_bytes(serialization.Encoding.PEM))
    key_path.write_bytes(
        key.private_bytes(
            serialization.Encoding.PEM,
            serialization.PrivateFormat.PKCS8,
            serialization.NoEncryption(),
        )
    )
    return cert_path, key_path


class FTPServerThread:
    def __init__(self, root: Path, tls: bool, cert_dir: Path) -> None:
        from pyftpdlib.authorizers import DummyAuthorizer
        from pyftpdlib.handlers import FTPHandler, TLS_FTPHandler
        from pyftpdlib.servers import FTPServer

        authorizer = DummyAuthorizer()
        authorizer.add_user(USER, PASSWORD, str(root), perm="elradfmwMT")
        if tls:
            cert, key = _self_signed(cert_dir)

            class Handler(TLS_FTPHandler):
                pass

            Handler.certfile = str(cert)
            Handler.keyfile = str(key)
            Handler.tls_control_required = True
            Handler.tls_data_required = True
        else:

            class Handler(FTPHandler):
                pass

        Handler.authorizer = authorizer
        Handler.passive_ports = None
        Handler.banner = "AeroFTP test server"
        self.port = _free_port()
        self.server = FTPServer(("127.0.0.1", self.port), Handler)
        self.server.max_cons = 64
        self._running = True
        self._thread = threading.Thread(target=self._loop, daemon=True)

    def _loop(self) -> None:
        while self._running:
            self.server.serve_forever(timeout=0.05, blocking=False)
        self.server.close_all()

    def __enter__(self):
        self._thread.start()
        return self

    def __exit__(self, *exc):
        self._running = False
        self._thread.join(5)


@pytest.fixture
def remote_root(tmp_path) -> Path:
    root = tmp_path / "remote"
    root.mkdir()
    return root


@pytest.fixture
def local_dir(tmp_path) -> Path:
    d = tmp_path / "local"
    d.mkdir()
    return d


@pytest.fixture
def ftp_server(remote_root, tmp_path):
    with FTPServerThread(remote_root, tls=False, cert_dir=tmp_path) as srv:
        yield SiteProfile(
            name="ftp-test", host="127.0.0.1", protocol=Protocol.FTP, port=srv.port,
            username=USER, password=PASSWORD,
        )


@pytest.fixture
def ftps_server(remote_root, tmp_path):
    with FTPServerThread(remote_root, tls=True, cert_dir=tmp_path) as srv:
        yield SiteProfile(
            name="ftps-test", host="127.0.0.1", protocol=Protocol.FTPS, port=srv.port,
            username=USER, password=PASSWORD, verify_tls=False,
        )


class _SSHServer(asyncssh.SSHServer):
    def begin_auth(self, username: str) -> bool:
        return True

    def password_auth_supported(self) -> bool:
        return True

    def validate_password(self, username: str, password: str) -> bool:
        return username == USER and password == PASSWORD


@pytest.fixture
async def sftp_host(remote_root, tmp_path):
    """Serveur SFTP ; retourne (profil, clé d'hôte). known_hosts vide au départ."""
    host_key = asyncssh.generate_private_key("ssh-ed25519")
    port = _free_port()

    def sftp_factory(chan):
        return asyncssh.SFTPServer(chan, chroot=str(remote_root).encode())

    server = await asyncssh.listen(
        "127.0.0.1", port, server_host_keys=[host_key], server_factory=_SSHServer,
        sftp_factory=sftp_factory, allow_scp=False,
    )
    profile = SiteProfile(
        name="sftp-test", host="127.0.0.1", protocol=Protocol.SFTP, port=port,
        username=USER, password=PASSWORD, known_hosts=str(tmp_path / "known_hosts"),
    )
    try:
        yield profile, host_key
    finally:
        server.close()
        await server.wait_closed()


@pytest.fixture
async def sftp_server(sftp_host):
    """Serveur SFTP dont la clé est déjà approuvée."""
    from aeroftp.protocols.sftp import trust_host_key

    profile, key = sftp_host
    trust_host_key(profile, key)
    return profile


@pytest.fixture(params=["ftp", "ftps", "sftp"])
def any_server(request):
    return request.getfixturevalue(f"{request.param}_server")
