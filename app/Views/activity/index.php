<?php $q = fn(array $over) => url('/activity', array_filter(['all' => $all ? '1' : null, 'action' => $action ?: null, 'page' => $page] + $over + [], fn($v) => $v !== null && $v !== '')); ?>
<section class="panel glass">
    <header class="panel-head">
        <h1>Journal d'activité <?= $all ? '<span class="badge badge-admin">Tous les utilisateurs</span>' : '' ?></h1>
        <form method="get" action="<?= e(url('/activity')) ?>" class="inline-form">
            <?php if ($all): ?><input type="hidden" name="all" value="1"><?php endif; ?>
            <select name="action" aria-label="Filtrer par action">
                <option value="">Toutes les actions</option>
                <?php foreach ($labels as $k => $label): ?>
                    <option value="<?= e($k) ?>" <?= $action === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-ghost btn-sm">Filtrer</button>
            <?php if (($user['role'] ?? '') === 'admin'): ?>
                <a class="btn btn-ghost btn-sm" href="<?= e(url('/activity', $all ? [] : ['all' => '1'])) ?>"><?= $all ? 'Mon activité' : 'Toute l\'activité' ?></a>
            <?php endif; ?>
        </form>
    </header>
    <table class="data">
        <thead><tr><th>Date (UTC)</th><?= $all ? '<th>Utilisateur</th>' : '' ?><th>Action</th><th>Élément</th><th>Site</th><th>Détails</th><th>IP</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td class="nowrap"><?= e($r['created_at']) ?></td>
                <?php if ($all): ?><td><?= e($r['username'] ?? '—') ?></td><?php endif; ?>
                <td><span class="act act-<?= e($r['action']) ?>"><?= e($labels[$r['action']] ?? $r['action']) ?></span></td>
                <td class="mono small break"><?= e($r['target'] ?? '') ?></td>
                <td><?= e($r['site_name'] ?? '') ?></td>
                <td class="small muted break"><?php
                    $d = $r['details'] ? json_decode($r['details'], true) : [];
                    echo e(implode(' · ', array_map(fn($k, $v) => $k . ' : ' . (is_scalar($v) ? (string) $v : json_encode($v)), array_keys($d ?: []), $d ?: [])));
                ?></td>
                <td class="mono small"><?= e($r['ip']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$rows): ?><p class="empty">Aucune activité.</p><?php endif; ?>
    <nav class="pager">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e($q(['page' => $page - 1])) ?>">← Précédent</a><?php endif; ?>
        <span class="muted">Page <?= (int) $page ?> / <?= (int) $pages ?> — <?= (int) $total ?> entrées</span>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= e($q(['page' => $page + 1])) ?>">Suivant →</a><?php endif; ?>
    </nav>
</section>
