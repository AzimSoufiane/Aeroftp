<?php /** @var string $token */ ?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="aeroftp-token" content="<?= htmlspecialchars($token, ENT_QUOTES) ?>">
    <title>AeroFTP</title>
    <link rel="stylesheet" href="/app.css">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cpath d='M4 18 28 6l-8 22-4-9z' fill='%2338bdf8'/%3E%3C/svg%3E">
</head>
<body>
<div class="backdrop" aria-hidden="true"><span></span><span></span><span></span></div>

<header class="topbar glass">
    <div class="brand">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M4 18 28 6l-8 22-4-9z"/></svg>
        <span>AeroFTP</span>
    </div>
    <nav class="tabs" role="tablist" aria-label="Mode de transfert">
        <button class="tab-btn" role="tab" id="tab-btn-pc" aria-controls="tab-pc" aria-selected="true">PC à PC</button>
        <button class="tab-btn" role="tab" id="tab-btn-ftp" aria-controls="tab-ftp" aria-selected="false" tabindex="-1">Serveur FTP / SFTP</button>
    </nav>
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

    <div class="tab" id="tab-pc" role="tabpanel" aria-labelledby="tab-btn-pc">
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
                <li>Lancez AeroFTP sur l'autre PC aussi.</li>
                <li>Windows : acceptez l'accès réseau de PHP (réseaux privés <em>et</em> publics), ou lancez <code>pare-feu-windows.bat</code>.</li>
            </ol>
            <p class="muted small" id="discovery-warning" hidden>La découverte automatique ne fonctionne pas : relancez AeroFTP.</p>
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
    </div>

    <div class="tab" id="tab-ftp" role="tabpanel" aria-labelledby="tab-btn-ftp" hidden>
    <section class="panel glass notice" id="ftp-notice" role="status" hidden></section>

    <div class="tab" id="ftp-app" hidden>
    <section class="panel glass">
        <div class="panel-head">
            <h1>Serveurs</h1>
            <button class="btn btn-primary btn-sm" id="ftp-new">Ajouter un serveur</button>
        </div>
        <div class="sites" id="ftp-sites"></div>
        <p class="empty" id="ftp-no-sites">Ajoutez un serveur FTP, FTPS ou SFTP pour échanger des fichiers avec lui.</p>
    </section>

    <section class="panel glass">
        <div class="explorer">
            <div class="pane" id="pane-local"></div>
            <div class="pane-actions">
                <button class="btn btn-primary" id="ftp-upload" disabled>Envoyer →</button>
                <button class="btn btn-primary" id="ftp-download" disabled>← Télécharger</button>
                <label class="small muted" for="ftp-policy">Si le fichier existe déjà</label>
                <select id="ftp-policy">
                    <option value="newer">Écraser si plus ancien</option>
                    <option value="overwrite">Toujours écraser</option>
                    <option value="skip">Ignorer</option>
                    <option value="rename">Garder les deux</option>
                </select>
            </div>
            <div class="pane" id="pane-remote"></div>
        </div>
    </section>

    <section class="panel glass">
        <div class="panel-head wrap">
            <h2>File de transferts</h2>
            <span class="muted small" id="ftp-summary"></span>
            <label class="muted small">Simultanés
                <select id="ftp-workers"><option>2</option><option>3</option><option>4</option><option>5</option><option>6</option><option>7</option><option>8</option></select>
            </label>
            <button class="btn btn-ghost btn-sm" id="ftp-cancel-all" hidden>Tout annuler</button>
            <button class="btn btn-ghost btn-sm" id="ftp-retry-all" hidden>Relancer les échecs</button>
            <button class="btn btn-ghost btn-sm" id="ftp-clear" hidden>Effacer les terminés</button>
        </div>
        <div id="ftp-transfers" class="transfers"></div>
        <p class="empty small" id="ftp-more" hidden></p>
        <p class="empty small" id="ftp-no-transfers">Choisissez des fichiers ou des dossiers, puis « Envoyer » ou « Télécharger ». Les transferts continuent même si vous fermez cette page.</p>
    </section>
    </div>
    </div>
</main>

<div class="page-drop" id="page-drop" hidden>Déposez sur un appareil</div>
<div id="toasts" class="toasts" aria-live="polite"></div>
<script src="/app.js" defer></script>
<script src="/ftp.js" defer></script>
</body>
</html>
