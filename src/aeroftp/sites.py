"""Gestionnaire de sites : profils en JSON, secrets dans le trousseau du système."""

from __future__ import annotations

import contextlib
import json
import logging
import os
import tempfile
from pathlib import Path

import keyring
from keyring.errors import KeyringError, PasswordDeleteError

from .models import SiteProfile
from .paths import sites_file

log = logging.getLogger(__name__)
KEYRING_SERVICE = "AeroFTP"


def keyring_available() -> bool:
    try:
        backend = keyring.get_keyring()
    except Exception:
        return False
    name = type(backend).__module__ + "." + type(backend).__name__
    return "fail" not in name.lower() and "null" not in name.lower()


class SiteStore:
    def __init__(self, path: Path | None = None) -> None:
        self.path = path or sites_file()
        self._sites: dict[str, SiteProfile] = {}
        self.load()

    def load(self) -> None:
        self._sites.clear()
        if not self.path.is_file():
            return
        try:
            data = json.loads(self.path.read_text(encoding="utf-8"))
        except (ValueError, OSError) as exc:
            log.warning("Fichier de sites illisible (%s) : %s", self.path, exc)
            return
        for raw in data.get("sites", []):
            with contextlib.suppress(TypeError, ValueError, KeyError):
                p = SiteProfile.from_dict(raw)
                self._sites[p.id] = p

    def save(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        payload = {"version": 1, "sites": [p.to_dict() for p in self._sites.values()]}
        fd, tmp = tempfile.mkstemp(dir=self.path.parent, prefix=".sites-")
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(payload, fh, indent=2, ensure_ascii=False)
        os.replace(tmp, self.path)

    def __iter__(self):
        return iter(sorted(self._sites.values(), key=lambda p: p.name.lower()))

    def __len__(self) -> int:
        return len(self._sites)

    def get(self, id_or_name: str) -> SiteProfile | None:
        if id_or_name in self._sites:
            return self._sites[id_or_name]
        for p in self._sites.values():
            if p.name == id_or_name:
                return p
        return None

    def put(self, profile: SiteProfile, *, save_password: bool = False) -> bool:
        """Enregistre le profil. Retourne False si le mot de passe n'a pas pu être stocké
        de façon sécurisée (il n'est alors jamais écrit sur disque)."""
        self._sites[profile.id] = profile
        self.save()
        if save_password and profile.password:
            return self.set_password(profile, profile.password)
        return True

    def remove(self, profile: SiteProfile) -> None:
        self._sites.pop(profile.id, None)
        self.save()
        self.delete_password(profile)

    # --- secrets -----------------------------------------------------------
    @staticmethod
    def set_password(profile: SiteProfile, password: str) -> bool:
        if not keyring_available():
            return False
        try:
            keyring.set_password(KEYRING_SERVICE, profile.id, password)
            return True
        except KeyringError as exc:
            log.warning("Trousseau indisponible : %s", exc)
            return False

    @staticmethod
    def get_password(profile: SiteProfile) -> str | None:
        try:
            return keyring.get_password(KEYRING_SERVICE, profile.id)
        except KeyringError:
            return None

    @staticmethod
    def delete_password(profile: SiteProfile) -> None:
        with contextlib.suppress(KeyringError, PasswordDeleteError):
            keyring.delete_password(KEYRING_SERVICE, profile.id)

    def with_secret(self, profile: SiteProfile) -> SiteProfile:
        """Copie du profil complétée par le mot de passe du trousseau, s'il existe."""
        from dataclasses import replace

        if profile.password:
            return profile
        return replace(profile, password=self.get_password(profile))
