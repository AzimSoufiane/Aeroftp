"""Fenêtre principale : explorateur double panneau, file de transferts, télémétrie."""

from __future__ import annotations

import asyncio
import contextlib
import logging
import os
import posixpath
from dataclasses import replace

from PySide6.QtCore import QDir, QModelIndex, QRect, Qt, QTimer
from PySide6.QtGui import QAction, QKeySequence
from PySide6.QtWidgets import (
    QAbstractItemView,
    QApplication,
    QComboBox,
    QFileSystemModel,
    QHBoxLayout,
    QHeaderView,
    QInputDialog,
    QLabel,
    QLineEdit,
    QMainWindow,
    QMenu,
    QMessageBox,
    QPushButton,
    QSpinBox,
    QSplitter,
    QStyle,
    QStyledItemDelegate,
    QStyleOptionProgressBar,
    QTableView,
    QToolBar,
    QTreeView,
    QVBoxLayout,
    QWidget,
)

from ..checkpoint import CheckpointStore
from ..errors import AeroFTPError, AuthenticationError, HostKeyMismatch, HostKeyUnknown
from ..models import ConflictPolicy, Direction, Protocol, RemoteEntry, SiteProfile, TransferState
from ..paths import checkpoints_file
from ..queue import QueueSettings, TransferQueue
from ..session import BrowseSession
from ..settings import AppSettings
from ..sites import SiteStore
from ..telemetry import format_bytes, format_eta
from .models import ENTRY_ROLE, PROGRESS_ROLE, DirsFirstProxy, QueueModel, RemoteModel
from .site_manager import PROTOCOL_LABELS, SiteManagerDialog

log = logging.getLogger(__name__)

CONFLICT_LABELS = {
    ConflictPolicy.OVERWRITE_IF_NEWER: "Écraser si plus récent",
    ConflictPolicy.OVERWRITE: "Écraser",
    ConflictPolicy.SKIP: "Ignorer",
    ConflictPolicy.RENAME: "Renommer",
}


class ProgressDelegate(QStyledItemDelegate):
    def paint(self, painter, option, index) -> None:
        value = index.data(PROGRESS_ROLE)
        if value is None:
            return super().paint(painter, option, index)
        bar = QStyleOptionProgressBar()
        bar.rect = QRect(option.rect.adjusted(2, 3, -2, -3))
        bar.minimum, bar.maximum = 0, 1000
        bar.progress = int(value * 1000)
        bar.text = f"{value * 100:.0f} %"
        bar.textVisible = True
        QApplication.style().drawControl(QStyle.ControlElement.CE_ProgressBar, bar, painter)


class PathBar(QWidget):
    """Barre de chemin avec boutons Parent / Actualiser."""

    def __init__(self, title: str, parent=None) -> None:
        super().__init__(parent)
        style = self.style()
        layout = QHBoxLayout(self)
        layout.setContentsMargins(0, 0, 0, 0)
        layout.addWidget(QLabel(f"<b>{title}</b>"))
        self.edit = QLineEdit()
        self.up = QPushButton(style.standardIcon(QStyle.StandardPixmap.SP_FileDialogToParent), "")
        self.up.setToolTip("Dossier parent")
        self.refresh = QPushButton(style.standardIcon(QStyle.StandardPixmap.SP_BrowserReload), "")
        self.refresh.setToolTip("Actualiser")
        layout.addWidget(self.edit, 1)
        layout.addWidget(self.up)
        layout.addWidget(self.refresh)


class LocalPane(QWidget):
    def __init__(self, start: str, parent=None) -> None:
        super().__init__(parent)
        self.bar = PathBar("Local")
        self.model = QFileSystemModel(self)
        self.model.setRootPath(QDir.rootPath())
        self.model.setFilter(
            QDir.Filter.AllEntries | QDir.Filter.NoDotAndDotDot | QDir.Filter.Hidden
        )
        self.view = QTreeView()
        self.view.setModel(self.model)
        self.view.setRootIsDecorated(False)
        self.view.setItemsExpandable(False)
        self.view.setSortingEnabled(True)
        self.view.sortByColumn(0, Qt.SortOrder.AscendingOrder)
        self.view.setSelectionMode(QAbstractItemView.SelectionMode.ExtendedSelection)
        self.view.setContextMenuPolicy(Qt.ContextMenuPolicy.CustomContextMenu)
        self.view.header().setSectionResizeMode(0, QHeaderView.ResizeMode.Stretch)
        layout = QVBoxLayout(self)
        layout.setContentsMargins(0, 0, 0, 0)
        layout.addWidget(self.bar)
        layout.addWidget(self.view)
        self.bar.up.clicked.connect(lambda: self.navigate(os.path.dirname(self.path)))
        self.bar.edit.returnPressed.connect(lambda: self.navigate(self.bar.edit.text()))
        self.view.doubleClicked.connect(self._open)
        self.path = ""
        self.navigate(start if os.path.isdir(start) else os.path.expanduser("~"))

    def navigate(self, path: str) -> None:
        path = os.path.abspath(os.path.expanduser(path))
        if not os.path.isdir(path):
            self.bar.edit.setText(self.path)
            return
        self.path = path
        self.view.setRootIndex(self.model.index(path))
        self.bar.edit.setText(path)

    def _open(self, index: QModelIndex) -> None:
        if self.model.isDir(index):
            self.navigate(self.model.filePath(index))

    def selected_paths(self) -> list[str]:
        rows = {i.row(): i for i in self.view.selectionModel().selectedRows(0)}
        return [self.model.filePath(i) for i in rows.values()]


class RemotePane(QWidget):
    def __init__(self, parent=None) -> None:
        super().__init__(parent)
        self.bar = PathBar("Distant")
        self.model = RemoteModel(self)
        self.proxy = DirsFirstProxy(self)
        self.proxy.setSourceModel(self.model)
        self.view = QTreeView()
        self.view.setModel(self.proxy)
        self.view.setRootIsDecorated(False)
        self.view.setSortingEnabled(True)
        self.view.sortByColumn(0, Qt.SortOrder.AscendingOrder)
        self.view.setSelectionMode(QAbstractItemView.SelectionMode.ExtendedSelection)
        self.view.setContextMenuPolicy(Qt.ContextMenuPolicy.CustomContextMenu)
        self.view.header().setSectionResizeMode(0, QHeaderView.ResizeMode.Stretch)
        self.placeholder = QLabel(
            "Non connecté.\nOuvrez le gestionnaire de sites ou utilisez la connexion rapide."
        )
        self.placeholder.setAlignment(Qt.AlignmentFlag.AlignCenter)
        self.placeholder.setStyleSheet("color: gray")
        layout = QVBoxLayout(self)
        layout.setContentsMargins(0, 0, 0, 0)
        layout.addWidget(self.bar)
        layout.addWidget(self.view)
        layout.addWidget(self.placeholder)
        self.path = "/"
        self.set_connected(False)

    def set_connected(self, connected: bool) -> None:
        self.view.setVisible(connected)
        self.placeholder.setVisible(not connected)
        self.bar.setEnabled(connected)
        if not connected:
            self.model.set_entries([])
            self.bar.edit.clear()

    def entry_at(self, index: QModelIndex) -> RemoteEntry:
        return index.data(ENTRY_ROLE)

    def selected_entries(self) -> list[RemoteEntry]:
        return [self.entry_at(i) for i in self.view.selectionModel().selectedRows(0)]


class MainWindow(QMainWindow):
    def __init__(self) -> None:
        super().__init__()
        self.setWindowTitle("AeroFTP")
        self.resize(1200, 780)
        self.settings = AppSettings.load()
        self.sites = SiteStore()
        self.checkpoints = CheckpointStore(checkpoints_file())
        self.session: BrowseSession | None = None
        self.queue: TransferQueue | None = None
        self.profile: SiteProfile | None = None
        self._dirty: dict[str, object] = {}
        self._refresh_remote_pending = False
        self._background: set[asyncio.Task] = set()
        self._closing = False

        self._build_toolbar()
        self._build_body()
        self._build_status()

        self._ui_timer = QTimer(self)
        self._ui_timer.setInterval(250)
        self._ui_timer.timeout.connect(self._flush_updates)
        self._ui_timer.start()
        self._set_connected(False)

    # ------------------------------------------------------------ build UI
    def _build_toolbar(self) -> None:
        tb = QToolBar("Connexion")
        tb.setMovable(False)
        self.addToolBar(tb)
        style = self.style()
        sites_action = QAction(
            style.standardIcon(QStyle.StandardPixmap.SP_DirHomeIcon), "Sites…", self
        )
        sites_action.setShortcut(QKeySequence("Ctrl+S"))
        sites_action.triggered.connect(self._open_site_manager)
        tb.addAction(sites_action)
        tb.addSeparator()

        self.q_proto = QComboBox()
        for proto, label in PROTOCOL_LABELS.items():
            self.q_proto.addItem(label.split(" (")[0], proto.value)
        self.q_host = QLineEdit()
        self.q_host.setPlaceholderText("Hôte")
        self.q_port = QSpinBox()
        self.q_port.setRange(0, 65535)
        self.q_port.setSpecialValueText("Port")
        self.q_user = QLineEdit()
        self.q_user.setPlaceholderText("Utilisateur")
        self.q_pass = QLineEdit()
        self.q_pass.setPlaceholderText("Mot de passe")
        self.q_pass.setEchoMode(QLineEdit.EchoMode.Password)
        for w in (self.q_host, self.q_user, self.q_pass):
            w.returnPressed.connect(self._quick_connect)
        self.q_host.setMinimumWidth(180)
        for w in (self.q_proto, self.q_host, self.q_port, self.q_user, self.q_pass):
            tb.addWidget(w)
        self.connect_btn = QPushButton("Connexion rapide")
        self.connect_btn.clicked.connect(self._quick_connect)
        self.disconnect_btn = QPushButton("Déconnexion")
        self.disconnect_btn.clicked.connect(lambda: self._spawn(self.disconnect()))
        tb.addWidget(self.connect_btn)
        tb.addWidget(self.disconnect_btn)

    def _build_body(self) -> None:
        self.local = LocalPane(self.settings.last_local_dir or os.path.expanduser("~"))
        self.remote = RemotePane()

        style = self.style()
        mid = QWidget()
        mid_layout = QVBoxLayout(mid)
        mid_layout.addStretch()
        self.upload_btn = QPushButton(style.standardIcon(QStyle.StandardPixmap.SP_ArrowRight), "")
        self.upload_btn.setToolTip("Téléverser la sélection locale")
        self.download_btn = QPushButton(style.standardIcon(QStyle.StandardPixmap.SP_ArrowLeft), "")
        self.download_btn.setToolTip("Télécharger la sélection distante")
        self.upload_btn.clicked.connect(self._upload_selected)
        self.download_btn.clicked.connect(self._download_selected)
        mid_layout.addWidget(self.upload_btn)
        mid_layout.addWidget(self.download_btn)
        mid_layout.addStretch()

        panes = QSplitter(Qt.Orientation.Horizontal)
        panes.addWidget(self.local)
        panes.addWidget(mid)
        panes.addWidget(self.remote)
        panes.setStretchFactor(0, 1)
        panes.setStretchFactor(2, 1)
        panes.setCollapsible(1, False)

        # File de transferts
        self.queue_model = QueueModel(self)
        self.queue_view = QTableView()
        self.queue_view.setModel(self.queue_model)
        self.queue_view.setItemDelegateForColumn(3, ProgressDelegate(self.queue_view))
        self.queue_view.setSelectionBehavior(QAbstractItemView.SelectionBehavior.SelectRows)
        self.queue_view.verticalHeader().hide()
        header = self.queue_view.horizontalHeader()
        header.setSectionResizeMode(0, QHeaderView.ResizeMode.Stretch)
        header.setSectionResizeMode(6, QHeaderView.ResizeMode.ResizeToContents)
        self.queue_view.setContextMenuPolicy(Qt.ContextMenuPolicy.CustomContextMenu)
        self.queue_view.customContextMenuRequested.connect(self._queue_menu)

        qbar = QHBoxLayout()
        self.pause_btn = QPushButton("Pause")
        self.pause_btn.clicked.connect(self._toggle_pause)
        cancel_btn = QPushButton("Annuler la sélection")
        cancel_btn.clicked.connect(self._cancel_selected)
        retry_btn = QPushButton("Réessayer")
        retry_btn.clicked.connect(self._retry_selected)
        clear_btn = QPushButton("Vider les terminés")
        clear_btn.clicked.connect(self._clear_finished)
        self.workers_spin = QSpinBox()
        self.workers_spin.setRange(2, 8)
        self.workers_spin.setValue(self.settings.workers)
        self.workers_spin.setToolTip("Workers parallèles (appliqué à la prochaine connexion)")
        self.workers_spin.valueChanged.connect(self._settings_changed)
        self.conflict_combo = QComboBox()
        for pol, label in CONFLICT_LABELS.items():
            self.conflict_combo.addItem(label, pol.value)
        self.conflict_combo.setCurrentIndex(
            max(0, self.conflict_combo.findData(self.settings.conflict_policy))
        )
        self.conflict_combo.currentIndexChanged.connect(self._settings_changed)
        self.limit_spin = QSpinBox()
        self.limit_spin.setRange(0, 10_000_000)
        self.limit_spin.setSingleStep(256)
        self.limit_spin.setSuffix(" Kio/s")
        self.limit_spin.setSpecialValueText("Illimité")
        self.limit_spin.setValue(self.settings.bandwidth_limit_kib)
        self.limit_spin.valueChanged.connect(self._settings_changed)
        for w in (self.pause_btn, cancel_btn, retry_btn, clear_btn):
            qbar.addWidget(w)
        qbar.addStretch()
        qbar.addWidget(QLabel("Workers"))
        qbar.addWidget(self.workers_spin)
        qbar.addWidget(QLabel("Conflits"))
        qbar.addWidget(self.conflict_combo)
        qbar.addWidget(QLabel("Limite"))
        qbar.addWidget(self.limit_spin)

        bottom = QWidget()
        bl = QVBoxLayout(bottom)
        bl.setContentsMargins(0, 0, 0, 0)
        bl.addLayout(qbar)
        bl.addWidget(self.queue_view)

        vsplit = QSplitter(Qt.Orientation.Vertical)
        vsplit.addWidget(panes)
        vsplit.addWidget(bottom)
        vsplit.setStretchFactor(0, 3)
        vsplit.setStretchFactor(1, 2)
        self.setCentralWidget(vsplit)

        # Interactions des panneaux
        self.remote.view.doubleClicked.connect(self._remote_double_click)
        self.remote.bar.up.clicked.connect(
            lambda: self._spawn(self.browse(posixpath.dirname(self.remote.path.rstrip("/")) or "/"))
        )
        self.remote.bar.refresh.clicked.connect(
            lambda: self._spawn(self.browse(self.remote.path, refresh=True))
        )
        self.remote.bar.edit.returnPressed.connect(
            lambda: self._spawn(self.browse(self.remote.bar.edit.text().strip() or "/"))
        )
        self.remote.view.customContextMenuRequested.connect(self._remote_menu)
        self.local.view.customContextMenuRequested.connect(self._local_menu)
        self.local.bar.refresh.clicked.connect(lambda: self.local.navigate(self.local.path))

    def _build_status(self) -> None:
        self.status_conn = QLabel("Déconnecté")
        self.status_rate = QLabel("")
        self.statusBar().addWidget(self.status_conn, 1)
        self.statusBar().addPermanentWidget(self.status_rate)

    # --------------------------------------------------------- utilitaires
    def _spawn(self, coro) -> asyncio.Task:
        task = asyncio.ensure_future(coro)
        self._background.add(task)

        def done(t: asyncio.Task) -> None:
            self._background.discard(t)
            if t.cancelled():
                return
            exc = t.exception()
            if exc is not None and not self._closing:
                log.error("Erreur", exc_info=exc)
                self._error(exc)

        task.add_done_callback(done)
        return task

    def _error(self, exc: BaseException) -> None:
        if isinstance(exc, (AeroFTPError, OSError)):
            msg = str(exc)
        else:
            msg = f"{type(exc).__name__}: {exc}"
        self.statusBar().showMessage(msg, 8000)
        QMessageBox.warning(self, "AeroFTP", msg)

    def _set_connected(self, connected: bool) -> None:
        self.remote.set_connected(connected)
        self.disconnect_btn.setEnabled(connected)
        self.upload_btn.setEnabled(connected)
        self.download_btn.setEnabled(connected)
        self.pause_btn.setEnabled(connected)
        if connected and self.profile:
            feats = ", ".join(sorted(self.session.features)) if self.session else ""
            self.status_conn.setText(f"Connecté : {self.profile.url}   [{feats}]")
            self.setWindowTitle(f"AeroFTP — {self.profile.name}")
        else:
            self.status_conn.setText("Déconnecté")
            self.setWindowTitle("AeroFTP")

    def _queue_settings(self) -> QueueSettings:
        return QueueSettings(
            workers=self.settings.workers,
            conflict_policy=ConflictPolicy(self.settings.conflict_policy),
            bandwidth_limit=(self.settings.bandwidth_limit_kib * 1024) or None,
            verify_hash=self.settings.verify_hash,
        )

    def _settings_changed(self) -> None:
        self.settings.workers = self.workers_spin.value()
        self.settings.conflict_policy = str(self.conflict_combo.currentData())
        self.settings.bandwidth_limit_kib = self.limit_spin.value()
        self.settings.save()
        if self.queue:
            self.queue.settings.conflict_policy = ConflictPolicy(self.settings.conflict_policy)
            self.queue.set_bandwidth_limit((self.settings.bandwidth_limit_kib * 1024) or None)

    # ----------------------------------------------------------- connexion
    def _open_site_manager(self) -> None:
        dlg = SiteManagerDialog(self.sites, self)
        if dlg.exec() and dlg.selected is not None:
            profile = self.sites.with_secret(dlg.selected)
            self._spawn(self.connect_to(profile))

    def _quick_connect(self) -> None:
        host = self.q_host.text().strip()
        if not host:
            self.q_host.setFocus()
            return
        if "://" in host:
            profile = SiteProfile.from_url(host)
        else:
            profile = SiteProfile(
                name=host, host=host, protocol=Protocol(self.q_proto.currentData()),
                port=self.q_port.value() or None,
                username=self.q_user.text().strip() or "anonymous",
                password=self.q_pass.text() or None,
            )
        self._spawn(self.connect_to(profile))

    async def connect_to(self, profile: SiteProfile) -> None:
        from ..protocols.sftp import trust_host_key

        if self.session is not None:
            await self.disconnect()
        self.status_conn.setText(f"Connexion à {profile.host}…")
        self.connect_btn.setEnabled(False)
        try:
            for _ in range(4):
                session = BrowseSession(profile, cache_ttl=self.settings.cache_ttl)
                try:
                    await session.connect()
                    break
                except HostKeyUnknown as exc:
                    if not self._ask_trust(exc):
                        self.status_conn.setText("Connexion annulée")
                        return
                    trust_host_key(profile, exc.key)
                except HostKeyMismatch:
                    raise
                except AuthenticationError:
                    pw, ok = QInputDialog.getText(
                        self, "Authentification",
                        f"Mot de passe pour {profile.username}@{profile.host} :",
                        QLineEdit.EchoMode.Password,
                    )
                    if not ok:
                        self.status_conn.setText("Connexion annulée")
                        return
                    profile = replace(profile, password=pw)
            else:
                raise AuthenticationError("Échec de la connexion")
        except BaseException:
            self.status_conn.setText("Déconnecté")
            raise
        finally:
            self.connect_btn.setEnabled(True)

        self.profile = profile
        self.session = session
        self.queue = TransferQueue(profile, self._queue_settings(), self.checkpoints)
        self.queue.subscribe(self._on_task)
        await self.queue.start()
        self._set_connected(True)
        if profile.protocol == Protocol.FTP:
            self.statusBar().showMessage("Attention : FTP non chiffré.", 8000)
        await self.browse(session.home)

    def _ask_trust(self, exc: HostKeyUnknown) -> bool:
        box = QMessageBox(self)
        box.setIcon(QMessageBox.Icon.Question)
        box.setWindowTitle("Clé d'hôte inconnue")
        box.setText(
            f"Le serveur <b>{exc.host}:{exc.port}</b> présente une clé inconnue.<br><br>"
            f"Empreinte : <code>{exc.fingerprint}</code><br><br>"
            "Vérifiez cette empreinte auprès de l'administrateur avant de continuer."
        )
        box.setStandardButtons(QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.No)
        box.button(QMessageBox.StandardButton.Yes).setText("Faire confiance")
        box.button(QMessageBox.StandardButton.No).setText("Annuler")
        box.setDefaultButton(QMessageBox.StandardButton.No)
        return box.exec() == QMessageBox.StandardButton.Yes

    async def disconnect(self) -> None:
        queue, session = self.queue, self.session
        self.queue = self.session = None
        self._set_connected(False)
        if queue:
            await queue.stop()
        if session:
            await session.close()

    # ---------------------------------------------------------- navigation
    async def browse(self, path: str, refresh: bool = False) -> None:
        if self.session is None:
            return
        entries = await self.session.list(path, refresh=refresh)
        self.remote.path = path
        self.remote.bar.edit.setText(path)
        self.remote.model.set_entries(entries)

    def _remote_double_click(self, index: QModelIndex) -> None:
        entry = self.remote.entry_at(index)
        if entry.is_dir:
            self._spawn(self.browse(entry.path))
        else:
            self._download_selected()

    # ----------------------------------------------------------- transferts
    def _upload_selected(self) -> None:
        if not self.queue:
            return
        paths = self.local.selected_paths()
        if not paths:
            self.statusBar().showMessage("Sélectionnez des fichiers locaux à téléverser.", 4000)
            return

        async def go():
            for p in paths:
                await self.queue.enqueue_upload(p, self.remote.path)

        self._spawn(go())

    def _download_selected(self) -> None:
        if not self.queue or not self.session:
            return
        entries = self.remote.selected_entries()
        if not entries:
            self.statusBar().showMessage("Sélectionnez des éléments distants à télécharger.", 4000)
            return
        target = self.local.path
        self.settings.last_local_dir = target
        self.settings.save()

        async def go():
            for e in entries:
                # Les dossiers sont explorés sur une connexion dédiée :
                # la navigation reste fluide.
                await self.queue.enqueue_download(e, target)

        self._spawn(go())

    def _on_task(self, task) -> None:
        self._dirty[task.id] = task
        if task.state == TransferState.DONE and task.direction == Direction.UPLOAD:
            current = self.remote.path.rstrip("/") or "/"
            if posixpath.dirname(task.remote_path) == current:
                self._refresh_remote_pending = True

    def _flush_updates(self) -> None:
        if self._dirty:
            tasks, self._dirty = list(self._dirty.values()), {}
            self.queue_model.upsert(tasks)
        if self.queue:
            running = [t for t in self.queue.tasks.values()
                       if t.state in (TransferState.RUNNING, TransferState.RETRYING)]
            pending = sum(t.state == TransferState.QUEUED for t in self.queue.tasks.values())
            rate = sum(t.rate for t in running)
            remaining = sum(max(0, t.size - t.transferred) for t in self.queue.tasks.values()
                            if not t.state.finished)
            eta = remaining / rate if rate > 0 else None
            limit = self.queue.limiter.rate
            limit_txt = f"  (limite {format_bytes(limit)}/s)" if limit else ""
            self.status_rate.setText(
                f"{len(running)} actif(s), {pending} en attente — "
                f"{format_bytes(rate)}/s — ETA {format_eta(eta)}{limit_txt}"
            )
        else:
            self.status_rate.setText("")
        if self._refresh_remote_pending and self.session:
            self._refresh_remote_pending = False
            self.session.cache.invalidate(self.remote.path)
            self._spawn(self.browse(self.remote.path, refresh=True))

    def _selected_tasks(self):
        rows = {i.row() for i in self.queue_view.selectionModel().selectedRows()}
        return [self.queue_model.task_at(r) for r in sorted(rows)]

    def _toggle_pause(self) -> None:
        if not self.queue:
            return
        if self.queue.paused:
            self._spawn(self.queue.resume())
            self.pause_btn.setText("Pause")
        else:
            self.queue.pause()
            self.pause_btn.setText("Reprendre")

    def _cancel_selected(self) -> None:
        if self.queue:
            for t in self._selected_tasks():
                self.queue.cancel(t.id)

    def _retry_selected(self) -> None:
        if self.queue:
            for t in self._selected_tasks():
                self._spawn(self.queue.retry(t.id))

    def _clear_finished(self) -> None:
        if self.queue:
            self.queue.clear_finished()
        self.queue_model.remove_finished()

    # ------------------------------------------------------- menus contextuels
    def _remote_menu(self, pos) -> None:
        if not self.session:
            return
        entries = self.remote.selected_entries()
        menu = QMenu(self)
        menu.addAction("Télécharger", self._download_selected).setEnabled(bool(entries))
        menu.addSeparator()
        menu.addAction("Nouveau dossier…", self._remote_mkdir)
        rename = menu.addAction("Renommer…", lambda: self._remote_rename(entries[0]))
        rename.setEnabled(len(entries) == 1)
        menu.addAction("Supprimer", lambda: self._remote_delete(entries)).setEnabled(bool(entries))
        menu.addSeparator()
        menu.addAction("Actualiser", lambda: self._spawn(self.browse(self.remote.path, True)))
        menu.exec(self.remote.view.viewport().mapToGlobal(pos))

    def _local_menu(self, pos) -> None:
        menu = QMenu(self)
        menu.addAction("Téléverser", self._upload_selected).setEnabled(self.queue is not None)
        menu.addAction("Nouveau dossier…", self._local_mkdir)
        menu.exec(self.local.view.viewport().mapToGlobal(pos))

    def _remote_mkdir(self) -> None:
        name, ok = QInputDialog.getText(self, "Nouveau dossier", "Nom :")
        if ok and name.strip():
            path = posixpath.join(self.remote.path, name.strip())

            async def go():
                await self.session.mkdir(path)
                await self.browse(self.remote.path, refresh=True)

            self._spawn(go())

    def _remote_rename(self, entry: RemoteEntry) -> None:
        name, ok = QInputDialog.getText(self, "Renommer", "Nouveau nom :", text=entry.name)
        if ok and name.strip() and name.strip() != entry.name:
            dst = posixpath.join(posixpath.dirname(entry.path), name.strip())

            async def go():
                await self.session.rename(entry.path, dst)
                await self.browse(self.remote.path, refresh=True)

            self._spawn(go())

    def _remote_delete(self, entries: list[RemoteEntry]) -> None:
        names = ", ".join(e.name for e in entries[:5]) + (" …" if len(entries) > 5 else "")
        answer = QMessageBox.question(
            self, "Supprimer", f"Supprimer définitivement sur le serveur :\n{names}"
        )
        if answer != QMessageBox.StandardButton.Yes:
            return

        async def go():
            for e in entries:
                await self.session.delete(e)
            await self.browse(self.remote.path, refresh=True)

        self._spawn(go())

    def _local_mkdir(self) -> None:
        name, ok = QInputDialog.getText(self, "Nouveau dossier", "Nom :")
        if ok and name.strip():
            try:
                os.makedirs(os.path.join(self.local.path, name.strip()), exist_ok=False)
            except OSError as exc:
                self._error(exc)

    def _queue_menu(self, pos) -> None:
        tasks = self._selected_tasks()
        if not tasks:
            return
        menu = QMenu(self)
        menu.addAction("Annuler", self._cancel_selected)
        menu.addAction("Réessayer", self._retry_selected)
        if len(tasks) == 1 and tasks[0].error:
            menu.addSeparator()
            error = tasks[0].error
            menu.addAction(
                "Voir l'erreur", lambda: QMessageBox.information(self, "Détail", error)
            )
        menu.exec(self.queue_view.viewport().mapToGlobal(pos))

    # ------------------------------------------------------------- fermeture
    def closeEvent(self, event) -> None:  # noqa: N802
        if self._closing or (self.queue is None and self.session is None):
            self.settings.last_local_dir = self.local.path
            self.settings.save()
            event.accept()
            return
        event.ignore()
        self._closing = True

        async def shutdown():
            with contextlib.suppress(Exception):
                await self.disconnect()
            self.close()

        self._spawn(shutdown())

