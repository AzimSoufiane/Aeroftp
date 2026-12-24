<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Demandes courtes de l'interface (lister, créer un dossier, préparer un transfert…), exécutées par un worker :
 * un serveur lent ne bloque jamais le serveur HTTP, qui ne traite qu'une requête à la fois sous Windows.
 * L'interface dépose une demande, puis relit son fichier jusqu'à la réponse.
 */
final class Job
{
    private const TTL = 3600;

    private static function file(string $id): string
    {
        return dossier_ftp('demandes') . "/$id.json";
    }

    private static function lock(callable $fn): mixed
    {
        return JsonStore::locked(dossier_ftp('demandes') . '/file', LOCK_EX, $fn);
    }

    public static function create(string $action, array $args): string
    {
        if (!in_array($action, Explorer::ACTIONS, true)) {
            throw new InputException('Action inconnue.');
        }
        $id = sprintf('%011x%05x', (int) (microtime(true) * 1000), random_int(0, 0xFFFFF));
        self::lock(static fn() => JsonStore::write(self::file($id), ['id' => $id, 'action' => $action, 'args' => $args,
            'state' => 'queued', 'worker' => null, 'result' => null, 'error' => null, 'kind' => null, 'created' => time()]));
        return $id;
    }

    public static function find(string $id): ?array
    {
        return valid_id($id) ? self::lock(static fn() => read_json(self::file($id)) ?: null) : null;
    }

    /** @var array<string, true> demandes déjà terminées, vues par ce processus */
    private static array $seen = [];

    public static function claim(string $worker): ?array
    {
        return self::lock(static function () use ($worker) {
            foreach (glob(dossier_ftp('demandes') . '/*.json') ?: [] as $f) {
                if (isset(self::$seen[$f])) {
                    continue;
                }
                $j = read_json($f);
                $state = $j['state'] ?? '';
                if ($state === 'running' && !WorkerLock::alive($j['worker'])) {
                    // Jamais rejouée : une suppression ou un renommage a pu être fait à moitié.
                    JsonStore::write($f, ['state' => 'failed', 'error' => 'Opération interrompue. Actualisez pour voir où elle en est.', 'kind' => DriverException::LOCAL] + $j);
                } elseif ($state === 'queued') {
                    $j = ['state' => 'running', 'worker' => $worker] + $j;
                    JsonStore::write($f, $j);
                    return $j;
                } elseif ($state === 'done' || $state === 'failed') {
                    self::$seen[$f] = true;
                }
            }
            return null;
        });
    }

    public static function finish(array $job, mixed $result, ?string $error = null, ?string $kind = null): void
    {
        self::lock(static fn() => JsonStore::write(self::file($job['id']), ['state' => $error === null ? 'done' : 'failed',
            'result' => $result, 'error' => $error, 'kind' => $kind] + $job));
    }

    public static function purge(): void
    {
        foreach (glob(dossier_ftp('demandes') . '/*.json') ?: [] as $f) {
            if (time() - (int) @filemtime($f) > self::TTL && in_array(read_json($f)['state'] ?? 'done', ['done', 'failed'], true)) {
                @unlink($f);
            }
        }
    }
}
