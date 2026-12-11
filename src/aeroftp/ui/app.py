"""Point d'entrée graphique : boucle Qt et boucle asyncio partagées via qasync."""

from __future__ import annotations

import asyncio
import sys


def run(argv: list[str] | None = None) -> int:
    try:
        import qasync
        from PySide6.QtWidgets import QApplication
    except ImportError as exc:  # pragma: no cover - dépend de l'installation
        print(
            "L'interface graphique nécessite PySide6 et qasync :\n"
            "    pip install 'aeroftp[gui]'\n"
            f"({exc})",
            file=sys.stderr,
        )
        return 1

    from .main_window import MainWindow

    app = QApplication.instance() or QApplication(argv or sys.argv)
    app.setApplicationName("AeroFTP")
    app.setOrganizationName("AeroFTP")
    _install_qt_translations(app)
    loop = qasync.QEventLoop(app)
    asyncio.set_event_loop(loop)
    closing = asyncio.Event()
    app.aboutToQuit.connect(closing.set)

    window = MainWindow()
    window.show()
    with loop:
        loop.run_until_complete(closing.wait())
    return 0


def _install_qt_translations(app) -> None:
    """Traduit les textes fournis par Qt (en-têtes de l'explorateur local, boutons)."""
    from PySide6.QtCore import QLibraryInfo, QLocale, QTranslator

    translator = QTranslator(app)
    path = QLibraryInfo.path(QLibraryInfo.LibraryPath.TranslationsPath)
    if translator.load(QLocale(QLocale.Language.French), "qtbase", "_", path):
        app.installTranslator(translator)
