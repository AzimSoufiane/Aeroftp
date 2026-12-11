"""Emplacements des fichiers de configuration et d'état."""

from __future__ import annotations

import os
import sys
from pathlib import Path


def config_dir() -> Path:
    """Dossier de configuration (surchargé par AEROFTP_HOME, utile pour les tests)."""
    if env := os.environ.get("AEROFTP_HOME"):
        path = Path(env)
    elif sys.platform == "win32":
        path = Path(os.environ.get("APPDATA", Path.home())) / "AeroFTP"
    elif sys.platform == "darwin":
        path = Path.home() / "Library" / "Application Support" / "AeroFTP"
    else:
        path = Path(os.environ.get("XDG_CONFIG_HOME", Path.home() / ".config")) / "aeroftp"
    path.mkdir(parents=True, exist_ok=True)
    return path


def sites_file() -> Path:
    return config_dir() / "sites.json"


def checkpoints_file() -> Path:
    return config_dir() / "checkpoints.json"


def known_hosts_file() -> Path:
    return config_dir() / "known_hosts"


def settings_file() -> Path:
    return config_dir() / "settings.json"
