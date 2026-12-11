"""Test de fumée de l'interface : boucle qasync réelle contre un serveur FTP local."""

import asyncio
import os

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
QtWidgets = pytest.importorskip("PySide6.QtWidgets")
qasync = pytest.importorskip("qasync")

from aeroftp.models import TransferState  # noqa: E402


@pytest.fixture(scope="module")
def qapp():
    return QtWidgets.QApplication.instance() or QtWidgets.QApplication([])


def _run(qapp, coro, timeout=30):
    loop = qasync.QEventLoop(qapp)
    asyncio.set_event_loop(loop)
    try:
        return loop.run_until_complete(asyncio.wait_for(coro, timeout))
    finally:
        loop.close()
        asyncio.set_event_loop(None)


async def _until(cond, timeout=15):
    for _ in range(int(timeout / 0.05)):
        if cond():
            return
        await asyncio.sleep(0.05)
    raise AssertionError("condition jamais atteinte")


def test_main_window_browse_download_upload(qapp, ftp_server, remote_root, local_dir, tmp_path):
    from aeroftp.ui.main_window import MainWindow

    (remote_root / "docs").mkdir()
    (remote_root / "docs" / "rapport.txt").write_bytes(b"contenu distant")
    (local_dir / "envoi.txt").write_bytes(b"contenu local")

    async def scenario():
        w = MainWindow()
        w.show()
        w.local.navigate(str(local_dir))
        await w.connect_to(ftp_server)
        assert w.session is not None and w.queue is not None
        assert [e.name for e in w.remote.model.entries] == ["docs"]

        await w.browse("/docs")
        assert w.remote.bar.edit.text() == "/docs"
        assert w.remote.model.entries[0].name == "rapport.txt"

        # Téléchargement de la sélection distante
        w.remote.view.selectAll()
        w._download_selected()
        await _until(lambda: (local_dir / "rapport.txt").exists())
        assert (local_dir / "rapport.txt").read_bytes() == b"contenu distant"

        # Téléversement de la sélection locale
        idx = w.local.model.index(str(local_dir / "envoi.txt"))
        await _until(lambda: w.local.model.index(str(local_dir / "envoi.txt")).isValid())
        idx = w.local.model.index(str(local_dir / "envoi.txt"))
        w.local.view.selectionModel().select(
            idx, w.local.view.selectionModel().SelectionFlag.ClearAndSelect
            | w.local.view.selectionModel().SelectionFlag.Rows,
        )
        w._upload_selected()
        await _until(lambda: (remote_root / "docs" / "envoi.txt").exists()
                     and not (remote_root / "docs" / "envoi.txt.aeropart").exists())
        await w.queue.join()
        assert (remote_root / "docs" / "envoi.txt").read_bytes() == b"contenu local"

        # La file et le panneau distant se mettent à jour
        await _until(lambda: w.queue_model.rowCount() == 2
                     and all(t.state == TransferState.DONE for t in w.queue_model.tasks))
        await _until(lambda: "envoi.txt" in [e.name for e in w.remote.model.entries])
        assert "0 actif(s)" in w.status_rate.text()

        w.grab().save(str(tmp_path / "aeroftp.png"))
        await w.disconnect()
        assert not w.remote.view.isVisible()
        w.close()

    _run(qapp, scenario())


def test_combo_boxes_return_enums(qapp, tmp_path):
    """Qt renvoie les données des listes déroulantes sous forme de str."""
    from aeroftp.models import ConflictPolicy, Protocol, SiteProfile
    from aeroftp.sites import SiteStore
    from aeroftp.ui.main_window import MainWindow
    from aeroftp.ui.site_manager import SiteForm

    w = MainWindow()
    w.conflict_combo.setCurrentIndex(w.conflict_combo.findData(ConflictPolicy.RENAME.value))
    assert w.settings.conflict_policy == "rename"
    w.close()

    form = SiteForm()
    form.load(SiteProfile("x", "h", protocol=Protocol.FTPS_IMPLICIT, username="u"))
    p = form.profile()
    assert p.protocol is Protocol.FTPS_IMPLICIT and p.effective_port == 990
    store = SiteStore(tmp_path / "s.json")
    store.put(p)
    assert SiteStore(tmp_path / "s.json").get("x").protocol is Protocol.FTPS_IMPLICIT
