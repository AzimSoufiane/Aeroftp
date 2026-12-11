"""Gestionnaire de sites."""

from __future__ import annotations

from PySide6.QtCore import Qt
from PySide6.QtWidgets import (
    QCheckBox,
    QComboBox,
    QDialog,
    QDialogButtonBox,
    QFileDialog,
    QFormLayout,
    QHBoxLayout,
    QLabel,
    QLineEdit,
    QListWidget,
    QListWidgetItem,
    QMessageBox,
    QPushButton,
    QSpinBox,
    QVBoxLayout,
    QWidget,
)

from ..models import Protocol, SiteProfile
from ..sites import SiteStore, keyring_available

PROTOCOL_LABELS = {
    Protocol.SFTP: "SFTP (SSH)",
    Protocol.FTPS: "FTPS explicite (AUTH TLS)",
    Protocol.FTPS_IMPLICIT: "FTPS implicite",
    Protocol.FTP: "FTP (non chiffré)",
}


class SiteForm(QWidget):
    def __init__(self, parent=None) -> None:
        super().__init__(parent)
        form = QFormLayout(self)
        self.name = QLineEdit()
        self.protocol = QComboBox()
        for proto, label in PROTOCOL_LABELS.items():
            self.protocol.addItem(label, proto.value)
        self.host = QLineEdit()
        self.port = QSpinBox()
        self.port.setRange(0, 65535)
        self.port.setSpecialValueText("par défaut")
        self.username = QLineEdit()
        self.password = QLineEdit()
        self.password.setEchoMode(QLineEdit.EchoMode.Password)
        self.save_password = QCheckBox("Enregistrer dans le trousseau du système")
        if not keyring_available():
            self.save_password.setEnabled(False)
            self.save_password.setToolTip("Aucun trousseau sécurisé disponible.")
        key_row = QHBoxLayout()
        self.key_path = QLineEdit()
        self.key_path.setPlaceholderText("~/.ssh/id_ed25519 (optionnel)")
        browse = QPushButton("…")
        browse.setFixedWidth(30)
        browse.clicked.connect(self._pick_key)
        key_row.addWidget(self.key_path)
        key_row.addWidget(browse)
        self.remote_dir = QLineEdit("/")
        self.verify_tls = QCheckBox("Vérifier le certificat TLS")
        self.verify_tls.setChecked(True)
        self.warning = QLabel()
        self.warning.setStyleSheet("color: #b9770e")

        form.addRow("Nom", self.name)
        form.addRow("Protocole", self.protocol)
        form.addRow("Hôte", self.host)
        form.addRow("Port", self.port)
        form.addRow("Utilisateur", self.username)
        form.addRow("Mot de passe", self.password)
        form.addRow("", self.save_password)
        form.addRow("Clé SSH", key_row)
        form.addRow("Dossier distant", self.remote_dir)
        form.addRow("", self.verify_tls)
        form.addRow("", self.warning)
        self.protocol.currentIndexChanged.connect(self._sync)
        self._sync()

    def _pick_key(self) -> None:
        path, _ = QFileDialog.getOpenFileName(self, "Clé privée SSH")
        if path:
            self.key_path.setText(path)

    def _sync(self) -> None:
        proto = Protocol(self.protocol.currentData())
        self.key_path.setEnabled(proto == Protocol.SFTP)
        self.verify_tls.setEnabled(proto in (Protocol.FTPS, Protocol.FTPS_IMPLICIT))
        self.warning.setText(
            "FTP transmet identifiants et données en clair." if proto == Protocol.FTP else ""
        )

    def load(self, p: SiteProfile, password: str | None = None) -> None:
        self.name.setText(p.name)
        self.protocol.setCurrentIndex(self.protocol.findData(Protocol(p.protocol).value))
        self.host.setText(p.host)
        self.port.setValue(p.port or 0)
        self.username.setText(p.username)
        self.password.setText(password or "")
        self.save_password.setChecked(bool(password))
        self.key_path.setText(p.key_path or "")
        self.remote_dir.setText(p.remote_dir or "/")
        self.verify_tls.setChecked(p.verify_tls)

    def profile(self, base: SiteProfile | None = None) -> SiteProfile:
        p = SiteProfile(
            name=self.name.text().strip() or self.host.text().strip(),
            host=self.host.text().strip(),
            protocol=Protocol(self.protocol.currentData()),
            port=self.port.value() or None,
            username=self.username.text().strip() or "anonymous",
            password=self.password.text() or None,
            key_path=self.key_path.text().strip() or None,
            remote_dir=self.remote_dir.text().strip() or "/",
            verify_tls=self.verify_tls.isChecked(),
        )
        if base is not None:
            p.id = base.id
            p.known_hosts = base.known_hosts
        return p


class SiteManagerDialog(QDialog):
    """Retourne le profil choisi via `selected` si l'utilisateur clique « Connexion »."""

    def __init__(self, store: SiteStore, parent=None) -> None:
        super().__init__(parent)
        self.setWindowTitle("Gestionnaire de sites")
        self.resize(720, 440)
        self.store = store
        self.selected: SiteProfile | None = None
        self._current: SiteProfile | None = None

        self.list = QListWidget()
        self.form = SiteForm()
        new_btn = QPushButton("Nouveau")
        del_btn = QPushButton("Supprimer")
        new_btn.clicked.connect(self._new)
        del_btn.clicked.connect(self._delete)

        left = QVBoxLayout()
        left.addWidget(self.list)
        row = QHBoxLayout()
        row.addWidget(new_btn)
        row.addWidget(del_btn)
        left.addLayout(row)

        buttons = QDialogButtonBox()
        self.save_btn = buttons.addButton("Enregistrer", QDialogButtonBox.ButtonRole.ApplyRole)
        self.connect_btn = buttons.addButton("Connexion", QDialogButtonBox.ButtonRole.AcceptRole)
        buttons.addButton("Fermer", QDialogButtonBox.ButtonRole.RejectRole)
        self.save_btn.clicked.connect(self._save)
        self.connect_btn.clicked.connect(self._connect)
        buttons.rejected.connect(self.reject)

        right = QVBoxLayout()
        right.addWidget(self.form)
        right.addStretch()
        right.addWidget(buttons)

        layout = QHBoxLayout(self)
        layout.addLayout(left, 1)
        layout.addLayout(right, 2)

        self.list.currentItemChanged.connect(self._on_select)
        self._reload()

    def _reload(self, select_id: str | None = None) -> None:
        self.list.clear()
        for p in self.store:
            item = QListWidgetItem(p.name)
            item.setData(Qt.ItemDataRole.UserRole, p.id)
            item.setToolTip(p.url)
            self.list.addItem(item)
            if p.id == select_id:
                self.list.setCurrentItem(item)
        if self.list.currentItem() is None and self.list.count():
            self.list.setCurrentRow(0)
        if not self.list.count():
            self._new()

    def _on_select(self, item: QListWidgetItem | None, _prev=None) -> None:
        if item is None:
            return
        p = self.store.get(item.data(Qt.ItemDataRole.UserRole))
        if p:
            self._current = p
            self.form.load(p, self.store.get_password(p))

    def _new(self) -> None:
        self.list.clearSelection()
        self._current = None
        self.form.load(SiteProfile(name="", host="", username=""))
        self.form.name.setFocus()

    def _validate(self) -> SiteProfile | None:
        p = self.form.profile(self._current)
        if not p.host:
            QMessageBox.warning(self, "AeroFTP", "Indiquez un hôte.")
            return None
        return p

    def _save(self) -> SiteProfile | None:
        p = self._validate()
        if p is None:
            return None
        want = self.form.save_password.isChecked() and bool(p.password)
        stored = self.store.put(p, save_password=want)
        if not self.form.save_password.isChecked():
            self.store.delete_password(p)
        if want and not stored:
            QMessageBox.warning(
                self, "AeroFTP",
                "Le trousseau du système est indisponible : le mot de passe n'a pas été "
                "enregistré (il n'est jamais stocké en clair).",
            )
        self._current = p
        self._reload(p.id)
        return p

    def _connect(self) -> None:
        p = self._validate()
        if p is None:
            return
        if self._current is not None:
            self._save()
        self.selected = p
        self.accept()

    def _delete(self) -> None:
        if self._current is None:
            return
        answer = QMessageBox.question(
            self, "AeroFTP", f"Supprimer le site « {self._current.name} » ?"
        )
        if answer == QMessageBox.StandardButton.Yes:
            self.store.remove(self._current)
            self._current = None
            self._reload()
