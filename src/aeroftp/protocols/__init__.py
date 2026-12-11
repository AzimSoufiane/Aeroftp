"""Pilotes protocolaires."""

from __future__ import annotations

from ..models import Protocol, SiteProfile
from .base import ProtocolDriver


def create_driver(profile: SiteProfile) -> ProtocolDriver:
    if profile.protocol == Protocol.SFTP:
        from .sftp import SFTPDriver

        return SFTPDriver(profile)
    from .ftp import FTPDriver

    return FTPDriver(profile)


__all__ = ["ProtocolDriver", "create_driver"]
