<?php
$val = fn(string $k, $default = '') => $old[$k] ?? ($site[$k] ?? $default);
$err = fn(string $k) => isset($errors[$k]) ? '<small class="field-error">' . e($errors[$k]) . '</small>' : '';
$proto = $val('protocol', 'sftp');
?>
<section class="panel glass narrow">
    <header class="panel-head"><h1><?= e($title) ?></h1></header>
    <form method="post" action="<?= e(url('/sites/save')) ?>" class="form grid-2" autocomplete="off">
        <?= csrf_field() ?>
        <?php if ($site): ?><input type="hidden" name="id" value="<?= (int) $site['id'] ?>"><?php endif; ?>
        <label class="span-2">Nom
            <input name="name" required maxlength="100" value="<?= e($val('name')) ?>" placeholder="Serveur de production">
            <?= $err('name') ?>
        </label>
        <label>Protocole
            <select name="protocol" id="protocol">
                <?php foreach ($protocols as $k => $p): ?>
                    <option value="<?= e($k) ?>" data-port="<?= (int) $p['port'] ?>" <?= $proto === $k ? 'selected' : '' ?>><?= e($p['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <?= $err('protocol') ?>
        </label>
        <label>Port <span class="muted">(vide = par défaut)</span>
            <input name="port" inputmode="numeric" pattern="\d{1,5}" maxlength="5" value="<?= e($val('port') ?? '') ?>" placeholder="<?= (int) $protocols[$proto]['port'] ?>">
            <?= $err('port') ?>
        </label>
        <label class="span-2">Hôte
            <input name="host" required maxlength="255" value="<?= e($val('host')) ?>" placeholder="ftp.exemple.fr">
            <?= $err('host') ?>
        </label>
        <label>Utilisateur
            <input name="username" required maxlength="255" value="<?= e($val('username')) ?>">
            <?= $err('username') ?>
        </label>
        <label>Mot de passe <?php if ($site && $site['secret_cipher']): ?><span class="muted">(laisser vide pour conserver)</span><?php endif; ?>
            <input type="password" name="password" maxlength="1024" autocomplete="new-password">
            <?= $err('password') ?>
        </label>
        <?php if ($site && $site['secret_cipher']): ?>
            <label class="check span-2"><input type="checkbox" name="clear_password" value="1"> Effacer le mot de passe enregistré</label>
        <?php endif; ?>
        <label class="span-2">Dossier distant initial
            <input name="remote_dir" maxlength="1024" value="<?= e($val('remote_dir', '/')) ?>" placeholder="/ (dossier de connexion)">
            <?= $err('remote_dir') ?>
        </label>
        <label class="check span-2"><input type="checkbox" name="verify_tls" value="1" <?= $val('verify_tls', 1) ? 'checked' : '' ?>>
            Vérifier le certificat TLS (FTPS) — désactivez uniquement pour un certificat auto-signé de confiance</label>
        <p class="muted span-2 small">Le mot de passe est chiffré (libsodium) avant d'être stocké. En SFTP, l'empreinte de la clé d'hôte vous sera présentée pour approbation.</p>
        <div class="span-2 form-actions">
            <a class="btn btn-ghost" href="<?= e(url('/sites')) ?>">Annuler</a>
            <button class="btn btn-primary">Enregistrer</button>
        </div>
    </form>
</section>
