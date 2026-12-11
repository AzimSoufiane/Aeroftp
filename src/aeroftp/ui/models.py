"""Modèles Qt : listing distant et file de transferts."""

from __future__ import annotations

from PySide6.QtCore import QAbstractTableModel, QModelIndex, QSortFilterProxyModel, Qt
from PySide6.QtWidgets import QApplication, QStyle

from ..models import Direction, RemoteEntry, TransferState, TransferTask
from ..telemetry import format_bytes, format_eta

SORT_ROLE = Qt.ItemDataRole.UserRole + 1
ENTRY_ROLE = Qt.ItemDataRole.UserRole + 2
PROGRESS_ROLE = Qt.ItemDataRole.UserRole + 3

STATE_LABELS = {
    TransferState.QUEUED: "En attente",
    TransferState.RUNNING: "En cours",
    TransferState.RETRYING: "Reconnexion…",
    TransferState.DONE: "Terminé",
    TransferState.SKIPPED: "Ignoré",
    TransferState.FAILED: "Échec",
    TransferState.CANCELLED: "Annulé",
}


class RemoteModel(QAbstractTableModel):
    HEADERS = ("Nom", "Taille", "Modifié (UTC)", "Droits")

    def __init__(self, parent=None) -> None:
        super().__init__(parent)
        self.entries: list[RemoteEntry] = []
        style = QApplication.style()
        self._dir_icon = style.standardIcon(QStyle.StandardPixmap.SP_DirIcon)
        self._file_icon = style.standardIcon(QStyle.StandardPixmap.SP_FileIcon)
        self._link_icon = style.standardIcon(QStyle.StandardPixmap.SP_FileLinkIcon)

    def set_entries(self, entries: list[RemoteEntry]) -> None:
        self.beginResetModel()
        self.entries = list(entries)
        self.endResetModel()

    def rowCount(self, parent=QModelIndex()) -> int:  # noqa: N802
        return 0 if parent.isValid() else len(self.entries)

    def columnCount(self, parent=QModelIndex()) -> int:  # noqa: N802
        return len(self.HEADERS)

    def headerData(self, section, orientation, role=Qt.ItemDataRole.DisplayRole):  # noqa: N802
        if role == Qt.ItemDataRole.DisplayRole and orientation == Qt.Orientation.Horizontal:
            return self.HEADERS[section]
        return None

    def data(self, index, role=Qt.ItemDataRole.DisplayRole):
        if not index.isValid():
            return None
        e = self.entries[index.row()]
        col = index.column()
        if role == ENTRY_ROLE:
            return e
        if role == Qt.ItemDataRole.DisplayRole:
            if col == 0:
                return e.name
            if col == 1:
                return "" if e.is_dir else format_bytes(e.size)
            if col == 2:
                return e.mtime.strftime("%Y-%m-%d %H:%M") if e.mtime else ""
            if col == 3:
                return e.permissions_str
        if role == Qt.ItemDataRole.DecorationRole and col == 0:
            if e.is_link:
                return self._link_icon
            return self._dir_icon if e.is_dir else self._file_icon
        if role == Qt.ItemDataRole.TextAlignmentRole and col == 1:
            return int(Qt.AlignmentFlag.AlignRight | Qt.AlignmentFlag.AlignVCenter)
        if role == SORT_ROLE:
            key = {0: e.name.lower(), 1: e.size, 2: e.mtime.timestamp() if e.mtime else 0,
                   3: e.permissions or 0}[col]
            return (0 if e.is_dir else 1, key)
        if role == Qt.ItemDataRole.ToolTipRole:
            return e.path
        return None


class DirsFirstProxy(QSortFilterProxyModel):
    def __init__(self, parent=None) -> None:
        super().__init__(parent)
        self.setSortRole(SORT_ROLE)

    def lessThan(self, left, right) -> bool:  # noqa: N802
        a, b = left.data(SORT_ROLE), right.data(SORT_ROLE)
        asc = self.sortOrder() == Qt.SortOrder.AscendingOrder
        if a[0] != b[0]:  # dossiers toujours en premier
            return (a[0] < b[0]) if asc else (a[0] > b[0])
        return a[1] < b[1]


class QueueModel(QAbstractTableModel):
    HEADERS = ("Fichier", "Sens", "Taille", "Progression", "Débit", "ETA", "État")

    def __init__(self, parent=None) -> None:
        super().__init__(parent)
        self.tasks: list[TransferTask] = []
        self._rows: dict[str, int] = {}

    def upsert(self, tasks: list[TransferTask]) -> None:
        new = [t for t in tasks if t.id not in self._rows]
        for t in tasks:
            if t.id in self._rows:
                row = self._rows[t.id]
                self.tasks[row] = t
                self.dataChanged.emit(self.index(row, 0), self.index(row, len(self.HEADERS) - 1))
        if new:
            start = len(self.tasks)
            self.beginInsertRows(QModelIndex(), start, start + len(new) - 1)
            for t in new:
                self._rows[t.id] = len(self.tasks)
                self.tasks.append(t)
            self.endInsertRows()

    def remove_finished(self) -> None:
        self.beginResetModel()
        self.tasks = [t for t in self.tasks if not t.state.finished]
        self._rows = {t.id: i for i, t in enumerate(self.tasks)}
        self.endResetModel()

    def task_at(self, row: int) -> TransferTask:
        return self.tasks[row]

    def rowCount(self, parent=QModelIndex()) -> int:  # noqa: N802
        return 0 if parent.isValid() else len(self.tasks)

    def columnCount(self, parent=QModelIndex()) -> int:  # noqa: N802
        return len(self.HEADERS)

    def headerData(self, section, orientation, role=Qt.ItemDataRole.DisplayRole):  # noqa: N802
        if role == Qt.ItemDataRole.DisplayRole and orientation == Qt.Orientation.Horizontal:
            return self.HEADERS[section]
        return None

    def data(self, index, role=Qt.ItemDataRole.DisplayRole):
        if not index.isValid():
            return None
        t = self.tasks[index.row()]
        col = index.column()
        if role == PROGRESS_ROLE:
            return t.progress
        if role == Qt.ItemDataRole.DisplayRole:
            if col == 0:
                return t.remote_path if t.direction == Direction.DOWNLOAD else t.local_path
            if col == 1:
                return "↓ Téléch." if t.direction == Direction.DOWNLOAD else "↑ Envoi"
            if col == 2:
                return format_bytes(t.size)
            if col == 3:
                return f"{t.progress * 100:.0f} %"
            if col == 4:
                return f"{format_bytes(t.rate)}/s" if t.rate else ""
            if col == 5:
                return format_eta(t.eta) if t.state == TransferState.RUNNING else ""
            if col == 6:
                label = STATE_LABELS[t.state]
                if t.resumed_from and t.state in (TransferState.RUNNING, TransferState.DONE):
                    label += f" (repris à {format_bytes(t.resumed_from)})"
                return label
        if role == Qt.ItemDataRole.ToolTipRole:
            lines = [f"Local : {t.local_path}", f"Distant : {t.remote_path}"]
            if t.error:
                lines.append(f"Message : {t.error}")
            if t.sha256:
                lines.append(f"SHA-256 : {t.sha256}")
            return "\n".join(lines)
        if role == Qt.ItemDataRole.ForegroundRole and col == 6:
            from PySide6.QtGui import QColor

            if t.state == TransferState.FAILED:
                return QColor("#c0392b")
            if t.state == TransferState.DONE:
                return QColor("#1e8449")
        return None
