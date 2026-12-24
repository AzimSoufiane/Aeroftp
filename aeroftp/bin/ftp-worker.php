<?php
/**
 * AeroFTP — service de transfert FTP / FTPS / SFTP : lance et surveille les workers.
 *
 *   php bin/ftp-worker.php
 *
 * À laisser tourner à côté du serveur HTTP. Tué puis relancé, il reprend les transferts en cours.
 * (Les options --enfant et --superviseur sont réservées aux processus qu'il lance lui-même.)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/ftp/bootstrap.php';

use AeroFTP\QueueManager;
use AeroFTP\Worker;

if ($m = AeroFTP\manques()) {
    fwrite(STDERR, 'AeroFTP : client FTP indisponible, il manque : ' . implode(', ', $m) . ".\nL'envoi PC à PC fonctionne normalement.\n");
    exit(3);
}
$opts = getopt('', ['enfant:', 'superviseur:']);
if (isset($opts['enfant'], $opts['superviseur'])) {
    [$role, $index] = explode(':', $opts['enfant']) + [1 => '0'];
    (new Worker(fn() => QueueManager::wanted($opts['superviseur'], $role, (int) $index)))->loop($role);
    exit;
}
if (!QueueManager::supervise(__FILE__)) {
    fwrite(STDERR, "AeroFTP : le service de transfert tourne déjà.\n");
    exit(1);
}
