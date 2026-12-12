<?php $err = fn(string $k) => isset($errors[$k]) ? '<small class="field-error">' . e($errors[$k]) . '</small>' : ''; ?>
<section class="auth glass">
    <div class="auth-head">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M4 18 28 6l-8 22-4-9z"/></svg>
        <h1>Créer un compte</h1>
        <p>Le premier compte créé devient administrateur.</p>
    </div>
    <form method="post" action="<?= e(url('/register')) ?>" class="form" novalidate>
        <?= csrf_field() ?>
        <label>Nom d'utilisateur
            <input name="username" autocomplete="username" required pattern="[A-Za-z0-9_.\-]{3,50}" maxlength="50" value="<?= e($old['username'] ?? '') ?>">
            <?= $err('username') ?>
        </label>
        <label>E-mail
            <input type="email" name="email" autocomplete="email" required maxlength="255" value="<?= e($old['email'] ?? '') ?>">
            <?= $err('email') ?>
        </label>
        <label>Mot de passe <span class="muted">(10 caractères minimum)</span>
            <input type="password" name="password" autocomplete="new-password" required minlength="10">
            <?= $err('password') ?>
        </label>
        <label>Confirmation
            <input type="password" name="password_confirm" autocomplete="new-password" required minlength="10">
            <?= $err('password_confirm') ?>
        </label>
        <button class="btn btn-primary btn-block">Créer mon compte</button>
    </form>
    <p class="muted center-text">Déjà inscrit ? <a href="<?= e(url('/login')) ?>">Se connecter</a></p>
</section>
