<section class="panel glass">
    <header class="panel-head"><h1>Utilisateurs</h1>
        <a class="btn btn-ghost btn-sm" href="<?= e(url('/activity', ['all' => '1'])) ?>">Journal global</a></header>
    <table class="data">
        <thead><tr><th>Utilisateur</th><th>E-mail</th><th>Utilisé</th><th>Dernière connexion</th><th>Rôle · Quota · Statut</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><strong><?= e($u['username']) ?></strong>
                    <?php if ($u['locked_until'] && strtotime($u['locked_until'] . ' UTC') > time()): ?><span class="badge badge-warn">Verrouillé</span><?php endif; ?></td>
                <td><?= e($u['email']) ?></td>
                <td><?= e(format_bytes((int) $u['used_bytes'])) ?></td>
                <td class="nowrap"><?= e($u['last_login_at'] ?? '—') ?></td>
                <td>
                    <form method="post" action="<?= e(url('/admin/users/update')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                        <select name="role" aria-label="Rôle">
                            <option value="user" <?= $u['role'] === 'user' ? 'selected' : '' ?>>Utilisateur</option>
                            <option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                        </select>
                        <label class="inline"><input name="quota_mb" class="w-small" inputmode="numeric" pattern="\d+" value="<?= (int) round($u['quota_bytes'] / 1048576) ?>"> Mio <span class="muted">(0 = illimité)</span></label>
                        <select name="is_active" aria-label="Statut">
                            <option value="1" <?= $u['is_active'] ? 'selected' : '' ?>>Actif</option>
                            <option value="0" <?= !$u['is_active'] ? 'selected' : '' ?>>Désactivé</option>
                        </select>
                        <button class="btn btn-ghost btn-sm">Enregistrer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
