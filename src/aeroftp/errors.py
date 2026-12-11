"""Exceptions d'AeroFTP."""

from __future__ import annotations


class AeroFTPError(Exception):
    """Erreur de base."""


class ConnectionLost(AeroFTPError):
    """Erreur réseau transitoire : la tâche peut être reprise après reconnexion."""


class AuthenticationError(AeroFTPError):
    """Identifiants refusés : inutile de réessayer."""


class HostKeyUnknown(AeroFTPError):
    """La clé d'hôte SSH n'est pas dans known_hosts : l'utilisateur doit la valider."""

    def __init__(self, host: str, port: int, fingerprint: str, key: object | None = None):
        super().__init__(
            f"Clé d'hôte inconnue pour {host}:{port} ({fingerprint}). "
            "Vérifiez l'empreinte puis approuvez-la."
        )
        self.host = host
        self.port = port
        self.fingerprint = fingerprint
        self.key = key


class HostKeyMismatch(AeroFTPError):
    """La clé d'hôte SSH a changé : possible attaque de l'homme du milieu."""


class CertificateError(AeroFTPError):
    """Certificat TLS invalide ou non approuvé."""


class RemoteError(AeroFTPError):
    """Le serveur a refusé une opération (fichier introuvable, permission, …)."""


class IntegrityError(AeroFTPError):
    """La taille ou l'empreinte SHA-256 finale ne correspond pas."""


class TransferCancelled(AeroFTPError):
    """Transfert annulé par l'utilisateur."""
