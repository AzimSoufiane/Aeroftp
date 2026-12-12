<?php
// Copiez ce fichier en config/config.php puis adaptez-le.
return [
    'app' => [
        'name'      => 'AeroFTP',
        'base_path' => '',        // ex. '/aeroftp' si l'application n'est pas à la racine du domaine
        'debug'     => false,
    ],
    'db' => [
        'dsn'  => 'mysql:host=127.0.0.1;port=3306;dbname=aeroftp;charset=utf8mb4',
        'user' => 'aeroftp',
        'pass' => 'change-moi',
    ],
    'storage' => [
        // Hors de la racine web : jamais servi directement.
        'root' => dirname(__DIR__) . '/storage',
    ],
    'security' => [
        // Clé de chiffrement des mots de passe des sites (créée automatiquement, chmod 600).
        'key_file'           => __DIR__ . '/secret.key',
        'allow_registration' => true,
        'max_login_attempts' => 5,
        'lockout_minutes'    => 15,
        'session_idle'       => 1800, // secondes
    ],
    'uploads' => [
        'chunk_size'       => 1048576,          // 1 Mio par requête HTTP
        'max_file_size'    => 2147483648,       // 2 Gio
        'default_quota'    => 1073741824,       // 1 Gio par nouvel utilisateur
        // Noms refusés (fichiers de configuration serveur).
        'blocked_names'    => ['.htaccess', '.htpasswd', '.user.ini', 'web.config'],
    ],
    'transfers' => [
        'workers'      => 4,       // N ∈ [2, 8]
        'block_size'   => 131072,  // 64 Kio à 256 Kio
        'max_attempts' => 6,
        'backoff_base' => 2,       // secondes
        'backoff_max'  => 300,
        'lease'        => 90,      // secondes sans battement avant reprise par un autre worker
        'timeout'      => 30,
    ],
    'cache' => [
        'listing_ttl' => 30,       // secondes
    ],
];
