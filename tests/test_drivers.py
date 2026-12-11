import pytest

from aeroftp.errors import AuthenticationError, HostKeyMismatch, HostKeyUnknown
from aeroftp.protocols import create_driver
from aeroftp.protocols.sftp import trust_host_key


async def _read_all(driver, path, offset=0):
    out = b""
    async with driver.open_read(path, offset) as r:
        while chunk := await r.read(65536):
            out += chunk
    return out


async def test_roundtrip_operations(any_server, remote_root):
    (remote_root / "docs").mkdir()
    (remote_root / "docs" / "a.txt").write_bytes(b"hello world")
    (remote_root / "z.bin").write_bytes(b"\x00" * 10)

    async with create_driver(any_server) as d:
        assert d.connected
        root = await d.pwd()
        entries = await d.list(root)
        names = [e.name for e in entries]
        assert names == ["docs", "z.bin"]  # dossiers d'abord
        assert entries[0].is_dir and not entries[1].is_dir
        assert entries[1].size == 10 and entries[1].mtime is not None

        a = await d.stat(f"{root.rstrip('/')}/docs/a.txt")
        assert a is not None and a.size == 11 and not a.is_dir
        assert await d.stat(f"{root.rstrip('/')}/nope") is None

        base = root.rstrip("/")
        assert await _read_all(d, f"{base}/docs/a.txt") == b"hello world"
        assert await _read_all(d, f"{base}/docs/a.txt", offset=6) == b"world"

        async with d.open_write(f"{base}/up.txt") as w:
            await w.write(b"abc")
        async with d.open_write(f"{base}/up.txt", offset=3) as w:  # reprise
            await w.write(b"def")
        assert (remote_root / "up.txt").read_bytes() == b"abcdef"

        await d.makedirs(f"{base}/x/y/z")
        assert (remote_root / "x" / "y" / "z").is_dir()
        await d.rename(f"{base}/up.txt", f"{base}/x/moved.txt")
        assert (remote_root / "x" / "moved.txt").exists()
        # rename vers une destination existante : écrase
        (remote_root / "other.txt").write_bytes(b"1")
        await d.rename(f"{base}/other.txt", f"{base}/x/moved.txt")
        assert (remote_root / "x" / "moved.txt").read_bytes() == b"1"
        await d.remove(f"{base}/x/moved.txt")
        await d.rmdir(f"{base}/x/y/z")
        assert not (remote_root / "x" / "y" / "z").exists()

        dirs = [cur async for cur, _ in d.walk(base)]
        assert dirs[0] == base and len(dirs) == 4  # BFS : racine, docs, x, x/y
    assert not d.connected


async def test_ftp_features(ftp_server):
    async with create_driver(ftp_server) as d:
        assert {"MLST", "REST", "UTF8"} <= d.features


async def test_bad_password(any_server):
    any_server.password = "wrong"
    with pytest.raises(AuthenticationError):
        async with create_driver(any_server):
            pass


async def test_sftp_unknown_host_then_trust_then_mismatch(sftp_host, tmp_path):
    import asyncssh

    profile, key = sftp_host
    with pytest.raises(HostKeyUnknown) as info:
        async with create_driver(profile):
            pass
    assert info.value.fingerprint == key.get_fingerprint("sha256")
    trust_host_key(profile, info.value.key)
    async with create_driver(profile) as d:
        assert d.connected
    # Un autre serveur sur le même hôte:port avec une autre clé → refus.
    other = asyncssh.generate_private_key("ssh-ed25519")
    with open(profile.known_hosts, "w") as fh:
        pub = other.export_public_key("openssh").decode().split(" ")
        fh.write(f"[127.0.0.1]:{profile.port} {pub[0]} {pub[1]}\n")
    with pytest.raises(HostKeyMismatch):
        async with create_driver(profile):
            pass
