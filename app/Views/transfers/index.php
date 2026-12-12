<?php use AeroFTP\Models\Transfer; ?>
<section class="panel glass" id="transfers-page">
    <header class="panel-head">
        <h1>Transferts</h1>
        <div class="actions">
            <span class="muted js-only" id="global-stats"></span>
            <button class="btn btn-ghost btn-sm js-only" data-act="clear">Vider les terminés</button>
        </div>
    </header>
    <table class="data queue-table">
        <thead><tr><th>Fichier</th><th>Sens</th><th>Site</th><th>Progression</th><th class="num">Débit</th><th class="num">ETA</th><th>État</th><th></th></tr></thead>
        <tbody id="queue-rows">
        <?php foreach ($transfers as $t): ?>
            <tr>
                <td class="mono small" title="<?= e($t['source_path']) ?> → <?= e($t['dest_path']) ?>"><?= e($t['source_path']) ?></td>
                <td><?= e(Transfer::DIRECTIONS[$t['direction']]) ?></td>
                <td><?= e($t['site_name'] ?? '—') ?></td>
                <td><progress max="<?= max(1, (int) $t['bytes_total']) ?>" value="<?= (int) $t['bytes_acked'] ?>"></progress></td>
                <td class="num"></td><td class="num"></td>
                <td><span class="state state-<?= e($t['state']) ?>"><?= e(Transfer::LABELS[$t['state']]) ?></span></td>
                <td></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="empty" id="queue-empty" <?= $transfers ? 'hidden' : '' ?>>Aucun transfert.</p>
    <p class="muted small">Les transferts entre votre espace et les serveurs distants sont exécutés en arrière-plan par le worker (<code>php bin/worker.php</code>) : vous pouvez fermer la page.</p>
</section>
