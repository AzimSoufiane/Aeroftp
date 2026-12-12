#!/usr/bin/env php
<?php
/**
 * Worker de la file de transferts AeroFTP (couche « QueueManager » du README).
 *
 * Usage :
 *   php bin/worker.php                 pool de N processus (transfers.workers, 2 à 8)
 *   php bin/worker.php --workers=4     taille du pool imposée
 *   php bin/worker.php --once          traite la file jusqu'à ce qu'elle soit vide puis s'arrête (cron, tests)
 *
 * Chaque processus enfant réserve une tâche avec SELECT … FOR UPDATE SKIP LOCKED, entretient un bail
 * (heartbeat) pendant le transfert et enregistre un point de reprise (bytes_acked) toutes les 500 ms.
 * Une tâche dont le bail expire (processus tué, machine redémarrée) est remise en file automatiquement.
 *
 * SIGTERM / SIGINT : arrêt propre après la tâche en cours ; un second signal arrête immédiatement
 * (la tâche sera reprise depuis son dernier point de contrôle).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use AeroFTP\Core\App;
use AeroFTP\Services\QueueManager;

$opts = getopt('', ['workers::', 'once', 'child', 'quiet']);
$quiet = isset($opts['quiet']);
$log = static function (string $msg) use ($quiet): void {
    if (!$quiet) {
        fwrite(STDERR, '[' . gmdate('Y-m-d H:i:s') . '] [' . getmypid() . "] $msg\n");
    }
};

$stop = 0;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $handler = static function () use (&$stop, $log): void {
        $stop++;
        if ($stop >= 2) {
            $log('Arrêt immédiat.');
            exit(1);
        }
        $log('Arrêt demandé : fin de la tâche en cours…');
    };
    pcntl_signal(SIGTERM, $handler);
    pcntl_signal(SIGINT, $handler);
}

/** Boucle d'un processus de travail. */
$work = static function (bool $once) use (&$stop, $log): int {
    $id = gethostname() . ':' . getmypid();
    $qm = new QueueManager($id);
    $started = time();
    $jobs = 0;
    $log("Worker $id prêt.");
    try {
        while (!$stop) {
            if ($qm->processNext()) {
                $jobs++;
                // Recyclage périodique : libère la mémoire et relit la configuration des sites.
                if (!$once && ($jobs >= 500 || time() - $started > 3600)) {
                    break;
                }
                continue;
            }
            if ($once) {
                break;
            }
            usleep(1_000_000);
        }
    } catch (PDOException $e) {
        $log('Base de données indisponible : ' . $e->getMessage());
        sleep(5);
        return 2;
    } finally {
        $qm->shutdown();
    }
    $log("Worker $id terminé ($jobs tâche(s)).");
    return 0;
};

if (isset($opts['once'])) {
    exit($work(true));
}
if (isset($opts['child'])) {
    exit($work(false));
}

// --------------------------------------------------------------------- superviseur
$n = (int) ($opts['workers'] ?? App::config('transfers.workers', 4));
$n = max(2, min(8, $n));
if (!function_exists('proc_open')) {
    $log('proc_open indisponible : un seul processus.');
    exit($work(false));
}

$cmd = [PHP_BINARY, __FILE__, '--child'];
if ($quiet) {
    $cmd[] = '--quiet';
}
$children = [];
$spawn = static function () use ($cmd): array {
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    return ['proc' => $p, 'since' => time()];
};

$log("Superviseur : $n worker(s).");
for ($i = 0; $i < $n; $i++) {
    $children[$i] = $spawn();
}

while (!$stop) {
    foreach ($children as $i => $c) {
        $st = proc_get_status($c['proc']);
        if (!$st['running']) {
            proc_close($c['proc']);
            // Évite une boucle de redémarrage rapide si l'enfant échoue immédiatement.
            if (time() - $c['since'] < 5) {
                sleep(5);
            }
            $children[$i] = $spawn();
        }
    }
    usleep(500_000);
}

$log('Arrêt des workers…');
foreach ($children as $c) {
    $st = proc_get_status($c['proc']);
    if ($st['running']) {
        proc_terminate($c['proc'], defined('SIGTERM') ? SIGTERM : 15);
    }
}
foreach ($children as $c) {
    proc_close($c['proc']);
}
$log('Superviseur arrêté.');
