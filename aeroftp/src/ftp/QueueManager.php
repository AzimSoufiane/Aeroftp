<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Superviseur : garde en vie 2 à 8 workers de transfert (réglable à chaud) et 2 workers pour l'explorateur,
 * qui reste ainsi utilisable pendant de gros transferts.
 *
 * Ni signaux ni pcntl (absents de Windows) : le superviseur tient un verrou, et ses enfants s'arrêtent
 * d'eux-mêmes en moins de deux secondes s'il disparaît. Un seul superviseur par dossier de données.
 */
final class QueueManager
{
    private const LOCK = 'superviseur';
    private const EXPLORERS = 2;

    private static function stateFile(): string
    {
        return dossier_ftp('workers') . '/superviseur.json';
    }

    /** Le service de transfert tourne-t-il ? */
    public static function running(): bool
    {
        return WorkerLock::alive(self::LOCK);
    }

    /** Condition de survie d'un enfant : son superviseur vit toujours et a encore besoin de lui. */
    public static function wanted(string $token, string $role, int $index): bool
    {
        $s = JsonStore::read(self::stateFile());
        return ($s['token'] ?? '') === $token && ($role === 'explorateur' || $index < $s['workers']) && self::running();
    }

    /** Boucle du superviseur ; retourne false si un autre tourne déjà. */
    public static function supervise(string $script): bool
    {
        $lock = WorkerLock::acquire(self::LOCK);
        if ($lock === null) {
            return false;
        }
        $token = bin2hex(random_bytes(8));
        $log = dossier_ftp() . '/workers.log';
        if (@filesize($log) > 1_000_000) {
            @rename($log, $log . '.1');
        }
        $php = self::phpCommand();
        $children = []; // clé => [processus, démarré à, échecs rapides, pas avant]
        $minute = 0;
        $n = 0;
        while (true) {
            $want = reglages_ftp()['workers'];
            if ($want !== $n) {
                $n = $want;
                JsonStore::update(self::stateFile(), static function (array &$s) use ($token, $n) {
                    $s = ['token' => $token, 'workers' => $n, 'pid' => getmypid()];
                });
            }
            $keys = array_merge(array_map(static fn($i) => "transferts:$i", range(0, $n - 1)),
                array_map(static fn($i) => "explorateur:$i", range(0, self::EXPLORERS - 1)));
            foreach (array_unique(array_merge($keys, array_keys($children))) as $key) {
                [$proc, $since, $quick, $notBefore] = $children[$key] ?? [null, 0, 0, 0];
                if ($proc !== null) {
                    if (proc_get_status($proc)['running']) {
                        continue;
                    }
                    proc_close($proc);
                    // Un enfant qui meurt aussitôt n'est pas relancé en boucle.
                    $quick = time() - $since < 5 ? $quick + 1 : 0;
                    $children[$key] = [null, 0, $quick, $notBefore = $quick ? time() + min(60, 2 ** $quick) : 0];
                }
                if (!in_array($key, $keys, true)) {
                    unset($children[$key]);
                } elseif (time() >= $notBefore) {
                    $p = proc_open([...$php, $script, "--enfant=$key", "--superviseur=$token"],
                        [['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
                    $children[$key] = [$p ?: null, time(), $quick, $p ? 0 : time() + 5];
                }
            }
            if (time() - $minute >= 60) {
                $minute = time();
                WorkerLock::sweep();
                Job::purge();
                Transfer::prune();
            }
            usleep(500_000);
        }
    }

    /**
     * Commande PHP des enfants. Sans php.ini (Windows), les extensions viennent des options du lanceur, que
     * les enfants n'héritent pas : on vérifie ce qu'ils chargeraient et on ajoute ce qui manque.
     */
    private static function phpCommand(): array
    {
        $null = ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w'];
        $p = proc_open([PHP_BINARY, '-r', 'echo implode(",", get_loaded_extensions());'], [1 => ['pipe', 'w'], 2 => $null], $pipes);
        $has = $p ? explode(',', strtolower((string) stream_get_contents($pipes[1]))) : [];
        $p && proc_close($p);
        $cmd = [PHP_BINARY];
        $missing = array_filter(['curl', 'openssl', 'sodium'], static fn($e) => extension_loaded($e) && !in_array($e, $has, true));
        if ($missing) {
            array_push($cmd, '-d', 'extension_dir=' . realpath((string) ini_get('extension_dir')));
            foreach ($missing as $e) {
                array_push($cmd, '-d', "extension=$e");
            }
        }
        foreach (['curl.cainfo', 'openssl.cafile'] as $k) {
            if ((string) ini_get($k) !== '') {
                array_push($cmd, '-d', "$k=" . ini_get($k));
            }
        }
        array_push($cmd, '-d', 'memory_limit=512M', '-d', 'max_execution_time=0', '-d', 'display_errors=stderr');
        return $cmd;
    }
}
