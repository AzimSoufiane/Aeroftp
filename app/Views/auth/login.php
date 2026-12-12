<section class="auth glass">
    <div class="auth-head">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M4 18 28 6l-8 22-4-9z"/></svg>
        <h1>AeroFTP</h1>
        <p>Transferts FTP, FTPS et SFTP depuis votre navigateur.</p>
    </div>
    <form method="post" action="<?= e(url('/login')) ?>" class="form">
        <?= csrf_field() ?>
        <label>Nom d'utilisateur ou e-mail
            <input name="login" autocomplete="username" required maxlength="255" value="<?= e($old['login'] ?? '') ?>" autofocus>
        </label>
        <label>Mot de passe
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn btn-primary btn-block">Se connecter</button>
    </form>
    <?php if ($canRegister): ?>
        <p class="muted center-text">Pas encore de compte ? <a href="<?= e(url('/register')) ?>">Créer un compte</a></p>
    <?php endif; ?>
</section>
