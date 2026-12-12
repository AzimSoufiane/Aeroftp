<?php use AeroFTP\Models\Site; ?>
<section class="panel glass">
    <header class="panel-head">
        <h1>Gestionnaire de sites</h1>
        <a class="btn btn-primary" href="<?= e(url('/sites/edit')) ?>">＋ Nouveau site</a>
    </header>
    <?php if (!$sites): ?>
        <p class="empty">Aucun site. Ajoutez un serveur FTP, FTPS ou SFTP pour commencer.</p>
    <?php else: ?>
    <table class="data">
        <thead><tr><th>Nom</th><th>Protocole</th><th>Adresse</th><th>Sécurité</th><th>Extensions</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($sites as $s): ?>
            <tr>
                <td><strong><?= e($s['name']) ?></strong></td>
                <td><span class="badge proto-<?= e($s['protocol']) ?>"><?= e(Site::PROTOCOLS[$s['protocol']]['label']) ?></span></td>
                <td class="mono"><?= e($s['username']) ?>@<?= e($s['host']) ?>:<?= (int) Site::port($s) ?><?= e($s['remote_dir']) ?></td>
                <td>
                    <?php if ($s['protocol'] === 'sftp'): ?>
                        <?php if ($s['host_key_sha256']): ?>
                            <span class="ok" title="<?= e($s['host_key_sha256']) ?>">Clé approuvée</span>
                        <?php else: ?>
                            <a class="warn" href="<?= e(url('/sites/hostkey', ['id' => $s['id']])) ?>">Clé à vérifier</a>
                        <?php endif; ?>
                    <?php elseif ($s['protocol'] === 'ftp'): ?>
                        <span class="warn">Non chiffré</span>
                    <?php else: ?>
                        <span class="<?= $s['verify_tls'] ? 'ok' : 'warn' ?>"><?= $s['verify_tls'] ? 'Certificat vérifié' : 'Certificat non vérifié' ?></span>
                    <?php endif; ?>
                </td>
                <td class="muted small"><?= e($s['server_features'] ?: '—') ?></td>
                <td class="row-actions">
                    <button class="btn btn-ghost btn-sm js-only" data-test-site="<?= (int) $s['id'] ?>">Tester</button>
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('/sites/edit', ['id' => $s['id']])) ?>">Modifier</a>
                    <form method="post" action="<?= e(url('/sites/delete')) ?>" data-confirm="Supprimer le site « <?= e($s['name']) ?> » ?">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                        <button class="btn btn-danger btn-sm">Supprimer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</section>
