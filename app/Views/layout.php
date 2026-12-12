<?php
use AeroFTP\Core\Csrf;
use AeroFTP\Core\Session;

/** @var string $content */
$flash = Session::takeFlash();
$current = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$nav = [
    '/files' => 'Fichiers', '/transfers' => 'Transferts', '/sites' => 'Sites', '/activity' => 'Activité',
];
if (($user['role'] ?? '') === 'admin') {
    $nav['/admin/users'] = 'Administration';
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
    <meta name="base-path" content="<?= e(url('')) ?>">
    <title><?= e(($title ?? '') !== '' ? $title . ' — AeroFTP' : 'AeroFTP') ?></title>
    <link rel="stylesheet" href="<?= e(url('/assets/css/app.css')) ?>">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M4 18 28 6l-8 22-4-9z' fill='%2338bdf8'/%3E%3C/svg%3E">
</head>
<body class="<?= $user ? 'app' : 'guest' ?>">
<div class="backdrop" aria-hidden="true"><span></span><span></span><span></span></div>
<?php if ($user): ?>
<header class="topbar glass">
    <a class="brand" href="<?= e(url('/files')) ?>">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M4 18 28 6l-8 22-4-9z"/></svg>
        <span>AeroFTP</span>
    </a>
    <nav>
        <?php foreach ($nav as $href => $label): ?>
            <a href="<?= e(url($href)) ?>" class="<?= str_starts_with((string) $current, url($href)) ? 'active' : '' ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="who">
        <span class="badge <?= $user['role'] === 'admin' ? 'badge-admin' : '' ?>"><?= e($user['role'] === 'admin' ? 'Admin' : 'Utilisateur') ?></span>
        <span><?= e($user['username']) ?></span>
        <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm">Déconnexion</button></form>
    </div>
</header>
<?php endif; ?>
<main class="<?= $user ? 'main' : 'center' ?>">
    <?php foreach ($flash as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?> glass" role="status"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<div id="toasts" class="toasts" aria-live="polite"></div>
<script src="<?= e(url('/assets/js/app.js')) ?>" defer></script>
</body>
</html>
