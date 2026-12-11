"""Interface en ligne de commande : `aeroftp ls|get|put|sites|trust|gui`."""

from __future__ import annotations

import argparse
import asyncio
import getpass
import re
import sys
from dataclasses import replace

from . import __version__
from .checkpoint import CheckpointStore
from .errors import AeroFTPError, AuthenticationError, HostKeyUnknown
from .models import ConflictPolicy, Protocol, SiteProfile, TransferState
from .paths import checkpoints_file
from .protocols import create_driver
from .queue import QueueSettings, TransferQueue
from .sites import SiteStore
from .telemetry import format_bytes, format_eta

_SIZE_RE = re.compile(r"^\s*(\d+(?:\.\d+)?)\s*([kKmMgG]?)i?[oObB]?\s*$")


def parse_size(text: str | None) -> float | None:
    if not text:
        return None
    m = _SIZE_RE.match(text)
    if not m:
        raise argparse.ArgumentTypeError(f"Taille invalide : {text!r} (ex. 500K, 2M)")
    mult = {"": 1, "k": 1024, "m": 1024**2, "g": 1024**3}[m.group(2).lower()]
    return float(m.group(1)) * mult


def resolve_site(target: str, store: SiteStore) -> SiteProfile:
    if "://" in target:
        return SiteProfile.from_url(target)
    profile = store.get(target)
    if profile is None:
        raise SystemExit(f"Site inconnu : {target!r} (voir `aeroftp sites list`)")
    return store.with_secret(profile)


def _confirm(question: str) -> bool:
    if not sys.stdin.isatty():
        return False
    return input(f"{question} [o/N] ").strip().lower() in ("o", "oui", "y", "yes")


async def open_checked(profile: SiteProfile):
    """Connecte un pilote en gérant la clé d'hôte inconnue et le mot de passe manquant."""
    from .protocols.sftp import trust_host_key

    for _ in range(3):
        driver = create_driver(profile)
        try:
            await driver.connect()
            return driver, profile
        except HostKeyUnknown as exc:
            print(f"Clé d'hôte inconnue pour {exc.host}:{exc.port}\n  {exc.fingerprint}")
            if not _confirm("Faire confiance à cette clé ?"):
                raise
            path = trust_host_key(profile, exc.key)
            print(f"Clé ajoutée à {path}")
        except AuthenticationError:
            if profile.password or not sys.stdin.isatty():
                raise
            prompt = f"Mot de passe pour {profile.username}@{profile.host} : "
            profile = replace(profile, password=getpass.getpass(prompt))
    raise AuthenticationError("Échec de la connexion")


async def cmd_ls(args, store: SiteStore) -> int:
    profile = resolve_site(args.site, store)
    driver, profile = await open_checked(profile)
    try:
        path = args.path or profile.remote_dir or await driver.pwd()
        for e in await driver.list(path):
            when = e.mtime.strftime("%Y-%m-%d %H:%M") if e.mtime else " " * 16
            size = "" if e.is_dir else format_bytes(e.size)
            name = e.name + ("/" if e.is_dir else "")
            print(f"{e.permissions_str or '':10}  {size:>10}  {when}  {name}")
    finally:
        await driver.close()
    return 0


class _Progress:
    def __init__(self, queue: TransferQueue) -> None:
        self.queue = queue
        self.tty = sys.stdout.isatty()

    def line(self) -> str:
        tasks = list(self.queue.tasks.values())
        done = sum(t.state.finished for t in tasks)
        total = sum(t.size for t in tasks)
        moved = sum(t.transferred for t in tasks)
        rate = sum(t.rate for t in tasks)
        eta = (total - moved) / rate if rate > 0 else None
        return (
            f"{done}/{len(tasks)} fichiers  {format_bytes(moved)}/{format_bytes(total)}  "
            f"{format_bytes(rate)}/s  ETA {format_eta(eta)}"
        )

    async def run(self) -> None:
        while True:
            if self.tty:
                print("\r\033[K" + self.line(), end="", flush=True)
            await asyncio.sleep(0.5)


async def _transfer(args, store: SiteStore, upload: bool) -> int:
    profile = resolve_site(args.site, store)
    driver, profile = await open_checked(profile)  # vérifie clé d'hôte + identifiants
    settings = QueueSettings(
        workers=args.workers,
        conflict_policy=ConflictPolicy(args.conflict),
        bandwidth_limit=args.limit,
        verify_hash=not args.no_verify,
    )
    queue = TransferQueue(profile, settings, CheckpointStore(checkpoints_file()))
    try:
        if upload:
            remote_dir = args.remote_dir or profile.remote_dir or await driver.pwd()
            await queue.enqueue_upload(args.local, remote_dir)
        else:
            await queue.enqueue_download(args.remote, args.local_dir or ".", driver)
    finally:
        await driver.close()
    progress = _Progress(queue)
    ticker = asyncio.create_task(progress.run())
    await queue.start()
    try:
        await queue.join()
    finally:
        ticker.cancel()
        await queue.stop()
    if progress.tty:
        print("\r\033[K" + progress.line())
    failed = [t for t in queue.tasks.values() if t.state == TransferState.FAILED]
    for t in failed:
        print(f"ÉCHEC  {t.remote_path}: {t.error}", file=sys.stderr)
    skipped = sum(t.state == TransferState.SKIPPED for t in queue.tasks.values())
    ok = sum(t.state == TransferState.DONE for t in queue.tasks.values())
    print(f"{ok} transféré(s), {skipped} ignoré(s), {len(failed)} échec(s)")
    return 1 if failed else 0


async def cmd_get(args, store):
    return await _transfer(args, store, upload=False)


async def cmd_put(args, store):
    return await _transfer(args, store, upload=True)


async def cmd_trust(args, store: SiteStore) -> int:
    from .protocols.sftp import fetch_host_key, trust_host_key

    profile = resolve_site(args.site, store)
    if profile.protocol != Protocol.SFTP:
        print("Seuls les sites SFTP utilisent des clés d'hôte.")
        return 1
    key = await fetch_host_key(profile)
    fingerprint = key.get_fingerprint("sha256")
    print(f"{profile.host}:{profile.effective_port}  {key.get_algorithm()}  {fingerprint}")
    if args.yes or _confirm("Faire confiance à cette clé ?"):
        print(f"Clé ajoutée à {trust_host_key(profile, key)}")
        return 0
    return 1


def cmd_sites(args, store: SiteStore) -> int:
    if args.action == "list":
        if not len(store):
            print("Aucun site enregistré.")
        for p in store:
            print(f"{p.name:20}  {p.url}")
        return 0
    if args.action == "add":
        profile = SiteProfile.from_url(args.url, name=args.name)
        profile.key_path = args.key
        if args.insecure_tls:
            profile.verify_tls = False
        if args.ask_password:
            profile.password = getpass.getpass("Mot de passe : ")
        existing = store.get(args.name)
        if existing:
            profile.id = existing.id
        stored = store.put(profile, save_password=bool(profile.password))
        if profile.password and not stored:
            print("Attention : aucun trousseau système disponible, mot de passe NON enregistré.")
        print(f"Site « {profile.name} » enregistré : {profile.url}")
        return 0
    if args.action == "remove":
        p = store.get(args.name)
        if not p:
            print(f"Site inconnu : {args.name}")
            return 1
        store.remove(p)
        print(f"Site « {args.name} » supprimé.")
        return 0
    return 1


def build_parser() -> argparse.ArgumentParser:
    ap = argparse.ArgumentParser(prog="aeroftp", description="Client FTP / FTPS / SFTP résilient.")
    ap.add_argument("--version", action="version", version=f"AeroFTP {__version__}")
    sub = ap.add_subparsers(dest="command")

    sub.add_parser("gui", help="Lancer l'interface graphique (par défaut)")

    p = sub.add_parser("ls", help="Lister un répertoire distant")
    p.add_argument("site", help="Nom de site enregistré ou URL (sftp://user@hote/chemin)")
    p.add_argument("path", nargs="?")

    def transfer_opts(p):
        p.add_argument("-w", "--workers", type=int, default=4, help="Workers parallèles (2-8)")
        p.add_argument(
            "-c", "--conflict", choices=[c.value for c in ConflictPolicy],
            default=ConflictPolicy.OVERWRITE_IF_NEWER.value,
            help="overwrite, skip, rename ou newer (écraser si plus récent)",
        )
        p.add_argument("-l", "--limit", type=parse_size, help="Limite de débit, ex. 2M")
        p.add_argument("--no-verify", action="store_true", help="Ne pas vérifier le SHA-256")

    p = sub.add_parser("get", help="Télécharger un fichier ou un dossier")
    p.add_argument("site")
    p.add_argument("remote")
    p.add_argument("local_dir", nargs="?")
    transfer_opts(p)

    p = sub.add_parser("put", help="Téléverser un fichier ou un dossier")
    p.add_argument("site")
    p.add_argument("local")
    p.add_argument("remote_dir", nargs="?")
    transfer_opts(p)

    p = sub.add_parser("trust", help="Afficher et approuver la clé d'hôte SSH")
    p.add_argument("site")
    p.add_argument("-y", "--yes", action="store_true")

    p = sub.add_parser("sites", help="Gérer les sites enregistrés")
    s = p.add_subparsers(dest="action", required=True)
    s.add_parser("list")
    a = s.add_parser("add")
    a.add_argument("name")
    a.add_argument("url", help="ex. sftp://alice@exemple.fr:22/var/www")
    a.add_argument("--key", help="Clé privée SSH")
    a.add_argument("-p", "--ask-password", action="store_true",
                   help="Demander le mot de passe et le stocker dans le trousseau")
    a.add_argument("--insecure-tls", action="store_true",
                   help="Ne pas vérifier le certificat TLS (déconseillé)")
    r = s.add_parser("remove")
    r.add_argument("name")
    return ap


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    if args.command in (None, "gui"):
        from .ui.app import run

        return run()
    store = SiteStore()
    try:
        if args.command == "sites":
            return cmd_sites(args, store)
        handler = {"ls": cmd_ls, "get": cmd_get, "put": cmd_put, "trust": cmd_trust}[args.command]
        return asyncio.run(handler(args, store))
    except KeyboardInterrupt:
        print("\nInterrompu — les transferts reprendront au dernier point de contrôle.")
        return 130
    except AeroFTPError as exc:
        print(f"Erreur : {exc}", file=sys.stderr)
        return 2
