<?php use AeroFTP\Models\Site; ?>
<section class="panel glass narrow">
    <header class="panel-head"><h1>Clé d'hôte SSH — <?= e($site['name']) ?></h1></header>
    <?php if ($error): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
        <a class="btn btn-ghost" href="<?= e(url('/sites')) ?>">Retour</a>
    <?php else: ?>
        <p>Le serveur <strong class="mono"><?= e($site['host']) ?>:<?= (int) Site::port($site) ?></strong> présente la clé suivante :</p>
        <dl class="kv">
            <dt>Type</dt><dd class="mono"><?= e($scan['type']) ?></dd>
            <dt>Empreinte</dt><dd class="mono fingerprint"><?= e($scan['fingerprint']) ?></dd>
            <?php if ($site['host_key_sha256']): ?>
                <dt>Clé approuvée</dt>
                <dd class="mono <?= hash_equals($site['host_key_sha256'], $scan['fingerprint']) ? 'ok' : 'danger' ?>"><?= e($site['host_key_sha256']) ?></dd>
            <?php endif; ?>
        </dl>
        <?php if ($site['host_key_sha256'] && !hash_equals($site['host_key_sha256'], $scan['fingerprint'])): ?>
            <div class="alert alert-error">La clé a CHANGÉ depuis votre dernière approbation. Il peut s'agir d'une réinstallation du serveur… ou d'une attaque de l'homme du milieu. N'approuvez que si l'administrateur du serveur vous l'a confirmé.</div>
        <?php else: ?>
            <p class="muted">Comparez cette empreinte avec celle fournie par l'administrateur du serveur (commande <code>ssh-keygen -lf /etc/ssh/ssh_host_*_key.pub</code>). Une fois approuvée, toute connexion présentant une autre clé sera refusée.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/sites/trust')) ?>" class="form-actions">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $site['id'] ?>">
            <input type="hidden" name="fingerprint" value="<?= e($scan['fingerprint']) ?>">
            <a class="btn btn-ghost" href="<?= e(url('/sites')) ?>">Annuler</a>
            <button class="btn btn-primary">Faire confiance à cette clé</button>
        </form>
    <?php endif; ?>
</section>
