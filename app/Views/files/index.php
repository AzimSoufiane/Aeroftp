<?php
use AeroFTP\Core\PathGuard;

$crumbs = [];
$acc = '';
foreach (array_filter(explode('/', $path)) as $seg) {
    $acc .= '/' . $seg;
    $crumbs[] = [$seg, $acc];
}
$pct = $quota > 0 ? min(100, (int) round($usage / $quota * 100)) : 0;
?>
<section class="explorer" id="explorer" data-chunk-size="<?= (int) $chunkSize ?>">
    <div class="toolbar glass">
        <div class="tool-group">
            <label class="inline">Conflits
                <select id="policy">
                    <?php foreach ($policies as $k => $label): ?>
                        <option value="<?= e($k) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="tool-group stats" id="global-stats" aria-live="polite">Aucun transfert actif</div>
        <div class="tool-group usage" title="Espace utilisé">
            <span id="usage-text"><?= e(format_bytes($usage)) ?><?= $quota > 0 ? ' / ' . e(format_bytes($quota)) : '' ?></span>
            <?php if ($quota > 0): ?><progress id="usage-bar" max="100" value="<?= $pct ?>"></progress><?php endif; ?>
        </div>
    </div>

    <div class="panes">
        <!-- Panneau gauche : espace de travail sur la plateforme -->
        <section class="pane glass" id="pane-local" data-pane="local" data-path="<?= e($path) ?>" data-quota="<?= (int) $quota ?>">
            <header class="pane-head">
                <h2>Mon espace</h2>
                <nav class="crumbs" data-crumbs>
                    <a href="<?= e(url('/files', ['path' => '/'])) ?>" data-nav="/">/</a>
                    <?php foreach ($crumbs as [$name, $p]): ?>
                        <span>›</span><a href="<?= e(url('/files', ['path' => $p])) ?>" data-nav="<?= e($p) ?>"><?= e($name) ?></a>
                    <?php endforeach; ?>
                </nav>
                <div class="actions js-only">
                    <button class="icon-btn" data-act="up" title="Dossier parent">↑</button>
                    <button class="icon-btn" data-act="refresh" title="Actualiser">⟳</button>
                    <button class="icon-btn" data-act="mkdir" title="Nouveau dossier">＋📁</button>
                    <button class="icon-btn" data-act="rename" title="Renommer (F2)">✎</button>
                    <button class="icon-btn" data-act="delete" title="Supprimer (Suppr)">🗑</button>
                    <button class="icon-btn" data-act="download" title="Télécharger sur mon ordinateur">⤓</button>
                    <label class="btn btn-primary btn-sm" title="Envoyer des fichiers">Envoyer…
                        <input type="file" multiple hidden data-upload="files">
                    </label>
                    <label class="btn btn-ghost btn-sm" title="Envoyer un dossier">Dossier…
                        <input type="file" multiple webkitdirectory hidden data-upload="folder">
                    </label>
                </div>
            </header>
            <div class="table-wrap" data-dropzone>
                <table class="files">
                    <thead><tr><th>Nom</th><th class="num">Taille</th><th>Modifié (UTC)</th></tr></thead>
                    <tbody data-rows>
                    <?php if ($path !== '/'): ?>
                        <tr class="row-parent"><td colspan="3"><a href="<?= e(url('/files', ['path' => PathGuard::parent($path)])) ?>">↰ ..</a></td></tr>
                    <?php endif; ?>
                    <?php foreach ($entries as $f): ?>
                        <tr draggable="true" data-path="<?= e($f['path']) ?>" data-name="<?= e($f['name']) ?>" data-dir="<?= $f['is_dir'] ? '1' : '0' ?>" data-size="<?= (int) $f['size'] ?>">
                            <td class="name">
                                <span class="ico <?= $f['is_dir'] ? 'ico-dir' : 'ico-file' ?>" aria-hidden="true"></span>
                                <?php if ($f['is_dir']): ?>
                                    <a href="<?= e(url('/files', ['path' => $f['path']])) ?>"><?= e($f['name']) ?></a>
                                <?php else: ?>
                                    <a href="<?= e(url('/files/download', ['path' => $f['path']])) ?>"><?= e($f['name']) ?></a>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= $f['is_dir'] ? '' : e(format_bytes($f['size'])) ?></td>
                            <td><?= e(gmdate('Y-m-d H:i', (int) $f['mtime'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="empty" data-empty <?= $entries ? 'hidden' : '' ?>>Dossier vide — glissez des fichiers ici.</p>
                <div class="drop-hint" aria-hidden="true">Déposez pour envoyer dans <strong data-drop-target><?= e($path) ?></strong></div>
            </div>
            <noscript>
                <form class="nojs-upload" method="post" action="<?= e(url('/files/upload')) ?>" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <input type="hidden" name="policy" value="newer">
                    <input type="file" name="files[]" multiple required>
                    <button class="btn btn-primary btn-sm">Envoyer</button>
                </form>
            </noscript>
        </section>

        <div class="pane-arrows js-only">
            <button class="arrow-btn" data-act="put" title="Envoyer la sélection de « Mon espace » vers le serveur" disabled>→</button>
            <button class="arrow-btn" data-act="get" title="Récupérer la sélection du serveur dans « Mon espace »" disabled>←</button>
        </div>

        <!-- Panneau droit : serveur distant -->
        <section class="pane glass" id="pane-remote" data-pane="remote">
            <header class="pane-head">
                <h2>Distant</h2>
                <select id="site-select" class="js-only" aria-label="Site distant">
                    <option value="">— Choisir un site —</option>
                    <?php foreach ($sites as $s): ?>
                        <option value="<?= (int) $s['id'] ?>" data-protocol="<?= e($s['protocol']) ?>" data-trusted="<?= $s['protocol'] !== 'sftp' || $s['host_key'] ? '1' : '0' ?>">
                            <?= e($s['name']) ?> (<?= e(strtoupper(str_replace('_implicit', '', $s['protocol']))) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <nav class="crumbs" data-crumbs></nav>
                <div class="actions js-only">
                    <button class="icon-btn" data-act="up" title="Dossier parent">↑</button>
                    <button class="icon-btn" data-act="refresh" title="Actualiser">⟳</button>
                    <button class="icon-btn" data-act="mkdir" title="Nouveau dossier">＋📁</button>
                    <button class="icon-btn" data-act="rename" title="Renommer (F2)">✎</button>
                    <button class="icon-btn" data-act="delete" title="Supprimer (Suppr)">🗑</button>
                </div>
            </header>
            <div class="table-wrap" data-dropzone>
                <table class="files">
                    <thead><tr><th>Nom</th><th class="num">Taille</th><th>Modifié (UTC)</th><th>Droits</th></tr></thead>
                    <tbody data-rows></tbody>
                </table>
                <div class="empty" data-empty>
                    <?php if ($sites): ?>
                        Choisissez un site pour parcourir le serveur.
                    <?php else: ?>
                        Aucun site enregistré. <a href="<?= e(url('/sites/edit')) ?>">Ajouter un serveur</a>
                    <?php endif; ?>
                </div>
                <div class="drop-hint" aria-hidden="true">Déposez pour envoyer vers <strong data-drop-target>le serveur</strong></div>
            </div>
            <noscript><p class="empty">Le panneau distant nécessite JavaScript.</p></noscript>
        </section>
    </div>

    <section class="queue glass js-only">
        <header class="queue-head">
            <h2>File de transferts</h2>
            <div class="actions">
                <a class="btn btn-ghost btn-sm" href="<?= e(url('/transfers')) ?>">Historique complet</a>
                <button class="btn btn-ghost btn-sm" data-act="clear">Vider les terminés</button>
            </div>
        </header>
        <table class="queue-table">
            <thead><tr><th>Fichier</th><th>Sens</th><th>Progression</th><th class="num">Débit</th><th class="num">ETA</th><th>État</th><th></th></tr></thead>
            <tbody id="queue-rows"></tbody>
        </table>
        <p class="empty" id="queue-empty">Glissez des fichiers depuis votre ordinateur, ou entre les deux panneaux.</p>
    </section>
</section>
