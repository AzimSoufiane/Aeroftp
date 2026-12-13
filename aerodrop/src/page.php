<?php /** @var string $token */ ?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="aerodrop-token" content="<?= htmlspecialchars($token, ENT_QUOTES) ?>">
    <title>AeroDrop</title>
    <link rel="stylesheet" href="/app.css">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M4 18 28 6l-8 22-4-9z' fill='%2338bdf8'/%3E%3C/svg%3E">
</head>
<body>
<div class="backdrop" aria-hidden="true"><span></span><span></span><span></span></div>

<header class="topbar glass">
    <div class="brand">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M4 18 28 6l-8 22-4-9z"/></svg>
        <span>AeroDrop</span>
    </div>
    <div class="me">
        <div>
            <span class="muted">Cet appareil :</span>
            <strong id="me-name">…</strong>
            <button class="link" id="rename">Renommer</button>
        </div>
        <div class="small muted">
            <span id="me-ips"></span> · Reçus dans <code id="me-dir"></code>
            <button class="link" id="change-dir">Changer</button>
        </div>
    </div>
</header>

<main class="main">
    <section class="incoming" id="incoming" aria-live="assertive"></section>

    <section class="panel glass">
        <div class="panel-head">
            <h1>Appareils à proximité</h1>
            <span class="radar" id="radar"><span class="dot"></span> Recherche…</span>
        </div>
        <div class="devices" id="devices"></div>
        <div class="empty" id="no-devices">
            <p class="big">Aucun autre appareil pour l'instant.</p>
            <ol>
                <li>Reliez les deux PC avec un <strong>câble RJ45</strong>, ou connectez-les au même <strong>hotspot</strong>.</li>
                <li>Lancez AeroDrop sur l'autre PC aussi.</li>
                <li>Windows : acceptez l'accès réseau de PHP (réseaux privés <em>et</em> publics), ou lancez <code>pare-feu-windows.bat</code>.</li>
            </ol>
            <p class="muted small" id="discovery-warning" hidden>La découverte automatique ne fonctionne pas : relancez AeroDrop.</p>
        </div>
        <form class="add-ip" id="add-ip">
            <label class="muted small" for="ip-input">Pas détecté ? Ajoutez-le par son adresse IP :</label>
            <input id="ip-input" placeholder="ex. 192.168.137.12" inputmode="decimal" autocomplete="off">
            <button class="btn btn-sm">Ajouter</button>
        </form>
    </section>

    <section class="panel glass">
        <div class="panel-head">
            <h2>Transferts</h2>
            <button class="btn btn-ghost btn-sm" id="clear">Effacer les terminés</button>
        </div>
        <div id="transfers" class="transfers"></div>
        <p class="empty small" id="no-transfers">Glissez des fichiers ou des dossiers sur un appareil pour les envoyer.</p>
    </section>
</main>

<div class="page-drop" id="page-drop" hidden>Déposez sur un appareil</div>
<div id="toasts" class="toasts" aria-live="polite"></div>
<script src="/app.js" defer></script>
</body>
</html>
