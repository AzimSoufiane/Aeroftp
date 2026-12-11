import argparse
import json
import os

import pytest

from aeroftp import cli
from aeroftp.models import SiteProfile
from aeroftp.sites import SiteStore


def test_parse_size():
    assert cli.parse_size("500K") == 500 * 1024
    assert cli.parse_size("2M") == 2 * 1024**2
    assert cli.parse_size("1.5Mio") == 1.5 * 1024**2
    assert cli.parse_size(None) is None
    with pytest.raises(argparse.ArgumentTypeError):
        cli.parse_size("vite")


def test_site_store_never_writes_password(tmp_path):
    path = tmp_path / "sites.json"
    store = SiteStore(path)
    p = SiteProfile.from_url("sftp://bob:topsecret@example.org/srv", name="prod")
    stored = store.put(p, save_password=True)
    assert stored is False  # trousseau « null » dans les tests : refus, jamais en clair
    raw = path.read_text()
    assert "topsecret" not in raw
    assert json.loads(raw)["sites"][0]["name"] == "prod"
    again = SiteStore(path)
    assert again.get("prod").host == "example.org"
    assert again.get("prod").password is None
    again.remove(again.get("prod"))
    assert len(SiteStore(path)) == 0


def test_cli_sites_add_list_remove(capsys):
    assert cli.main(["sites", "add", "web", "ftps://alice@files.example.org/www"]) == 0
    assert cli.main(["sites", "list"]) == 0
    out = capsys.readouterr().out
    assert "web" in out and "ftps://alice@files.example.org:21/www" in out
    assert cli.main(["sites", "remove", "web"]) == 0
    assert cli.main(["sites", "list"]) == 0
    assert "Aucun site" in capsys.readouterr().out


def test_cli_ls_get_put(ftp_server, remote_root, local_dir, capsys):
    (remote_root / "data").mkdir()
    (remote_root / "data" / "a.txt").write_bytes(b"alpha")
    url = f"ftp://aero:s3cret!@127.0.0.1:{ftp_server.port}"
    assert cli.main(["ls", url, "/data"]) == 0
    assert "a.txt" in capsys.readouterr().out

    assert cli.main(["get", url, "/data", str(local_dir)]) == 0
    assert (local_dir / "data" / "a.txt").read_bytes() == b"alpha"
    assert "1 transféré(s)" in capsys.readouterr().out

    src = local_dir / "up.txt"
    src.write_bytes(b"beta")
    assert cli.main(["put", url, str(src), "/data"]) == 0
    assert (remote_root / "data" / "up.txt").read_bytes() == b"beta"

    # Deuxième envoi : la version distante est à jour → ignoré
    os.utime(src, (0, 0))
    assert cli.main(["put", url, str(src), "/data"]) == 0
    assert "1 ignoré(s)" in capsys.readouterr().out


def test_cli_reports_auth_failure(ftp_server, capsys):
    url = f"ftp://aero:bad@127.0.0.1:{ftp_server.port}"
    assert cli.main(["ls", url]) == 2
    assert "Authentification refusée" in capsys.readouterr().err
