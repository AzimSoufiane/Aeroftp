<?php
declare(strict_types=1);

namespace AeroFTP\Services;

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;
use AeroFTP\Drivers\DriverException;
use AeroFTP\Drivers\DriverFactory;
use AeroFTP\Drivers\ListingParser;
use AeroFTP\Drivers\ProtocolDriver;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\Site;
use AeroFTP\Models\Transfer;

/**
 * Couche 2 — gestionnaire de file (diagramme UML : QueueManager::planifier(), checkpoint(offset)).
 * Construit la file atomique (exploration en largeur), puis les workers exécutent les tâches
 * avec reconnexion et backoff exponentiel.
 */
final class QueueManager
{
    public const POLICIES = ['newer' => 'Écraser si plus récent', 'overwrite' => 'Écraser', 'skip' => 'Ignorer', 'rename' => 'Renommer'];

    /**
     * Planifie le téléchargement d'éléments distants vers un dossier de l'espace.
     * Les dossiers sont explorés en largeur et reproduits dans l'espace.
     * @return int nombre de fichiers mis en file
     */
    public static function planifierGet(int $userId, array $site, array $remotePaths, string $localDir, string $policy, ?ProtocolDriver $driver = null): int
    {
        $driver ??= DriverFactory::forSite($site);
        $driver->connect();
        $batch = bin2hex(random_bytes(16));
        $rows = [];
        $local = Workspace::driver($userId);
        if (!is_dir($local->real($localDir))) {
            throw new HttpException('Dossier de destination introuvable.', 404);
        }
        foreach ($remotePaths as $remotePath) {
            $entry = $driver->stat($remotePath);
            if ($entry === null) {
                throw new HttpException('Introuvable sur le serveur : ' . $remotePath, 404);
            }
            if (!$entry['is_dir']) {
                $rows[] = [$entry, PathGuard::join($localDir, $entry['name'])];
                continue;
            }
            $rootLocal = PathGuard::join($localDir, $entry['name']);
            Workspace::mkdirs($userId, $rootLocal);
            $queue = [[$entry['path'], $rootLocal]];
            while ($queue) {
                [$rdir, $ldir] = array_shift($queue);
                foreach ($driver->list($rdir) as $child) {
                    $lpath = PathGuard::join($ldir, $child['name']);
                    if ($child['is_dir']) {
                        if (!$child['is_link']) {
                            Workspace::mkdirs($userId, $lpath);
                            $queue[] = [$child['path'], $lpath];
                        }
                    } elseif (!str_ends_with($child['name'], TransferEngine::PART_SUFFIX)) {
                        $rows[] = [$child, $lpath];
                    }
                }
                if (count($rows) > 20000) {
                    throw new HttpException('Trop de fichiers (20 000 maximum par opération).', 413);
                }
            }
        }
        App::db()->transaction(function () use ($rows, $userId, $site, $batch, $policy) {
            foreach ($rows as [$entry, $lpath]) {
                Transfer::create([
                    'user_id' => $userId, 'site_id' => (int) $site['id'], 'batch_id' => $batch,
                    'direction' => 'get', 'source_path' => $entry['path'], 'dest_path' => $lpath,
                    'conflict_policy' => $policy, 'bytes_total' => (int) $entry['size'],
                ]);
            }
        });
        ActivityLog::log($userId, 'transfer_queued', implode(', ', $remotePaths), ['direction' => 'get', 'files' => count($rows), 'to' => $localDir], (int) $site['id']);
        return count($rows);
    }

    /** Planifie l'envoi d'éléments de l'espace vers un dossier distant. */
    public static function planifierPut(int $userId, array $site, array $localPaths, string $remoteDir, string $policy): int
    {
        $local = Workspace::driver($userId);
        $batch = bin2hex(random_bytes(16));
        $rows = [];
        foreach ($localPaths as $lp) {
            $entry = $local->stat($lp);
            if ($entry === null) {
                throw new HttpException('Introuvable dans votre espace : ' . $lp, 404);
            }
            $rootRemote = ListingParser::join($remoteDir, $entry['name']);
            if (!$entry['is_dir']) {
                $rows[] = [$lp, $rootRemote, $entry['size']];
                continue;
            }
            foreach ($local->walk($lp)['files'] as $f) {
                $rel = substr($f['path'], strlen(rtrim($lp, '/')));
                $rows[] = [$f['path'], rtrim($rootRemote, '/') . $rel, $f['size']];
            }
        }
        if (count($rows) > 20000) {
            throw new HttpException('Trop de fichiers (20 000 maximum par opération).', 413);
        }
        App::db()->transaction(function () use ($rows, $userId, $site, $batch, $policy) {
            foreach ($rows as [$src, $dst, $size]) {
                Transfer::create([
                    'user_id' => $userId, 'site_id' => (int) $site['id'], 'batch_id' => $batch,
                    'direction' => 'put', 'source_path' => $src, 'dest_path' => $dst,
                    'conflict_policy' => $policy, 'bytes_total' => (int) $size,
                ]);
            }
        });
        ActivityLog::log($userId, 'transfer_queued', implode(', ', $localPaths), ['direction' => 'put', 'files' => count($rows), 'to' => $remoteDir], (int) $site['id']);
        return count($rows);
    }

    // ------------------------------------------------------------------ worker
    /** @var array<int, TransferEngine> moteurs (et connexions) par site */
    private array $engines = [];

    public function __construct(private string $workerId)
    {
    }

    /** Traite une tâche ; retourne false si la file est vide. */
    public function processNext(): bool
    {
        $t = Transfer::claim($this->workerId, (int) App::config('transfers.lease', 90));
        if ($t === null) {
            return false;
        }
        $this->process($t);
        return true;
    }

    public function process(array $t): void
    {
        $id = (int) $t['id'];
        $site = $t['site_id'] ? Site::find((int) $t['site_id']) : null;
        if ($site === null) {
            Transfer::finish($id, 'failed', 'Le site associé a été supprimé.');
            return;
        }
        $engine = $this->engines[$site['id']] ??= new TransferEngine(fn() => DriverFactory::forSite($site));
        try {
            $engine->run($t);
            $done = Transfer::find($id);
            if ($done && $done['state'] === 'done') {
                ActivityLog::log((int) $t['user_id'], 'transfer_done', $t['source_path'] . ' → ' . $done['dest_path'],
                    ['direction' => $t['direction'], 'bytes' => (int) $done['bytes_total'], 'sha256' => $done['sha256']],
                    (int) $site['id'], $id);
            }
        } catch (DriverException $e) {
            $this->handleFailure($t, $e, $engine);
        } catch (HttpException $e) {
            Transfer::finish($id, 'failed', $e->getMessage());
            ActivityLog::log((int) $t['user_id'], 'transfer_failed', $t['source_path'], ['error' => $e->getMessage()], (int) $site['id'], $id);
        } catch (\Throwable $e) {
            error_log('[AeroFTP worker] ' . $e);
            Transfer::finish($id, 'failed', 'Erreur interne : ' . $e->getMessage());
        }
    }

    private function handleFailure(array $t, DriverException $e, TransferEngine $engine): void
    {
        $id = (int) $t['id'];
        $current = Transfer::find($id);
        if ($e->kind() === DriverException::CANCELLED || ($current['state'] ?? '') === 'cancelled') {
            @unlink(TransferEngine::partFile($id));
            if (($current['state'] ?? '') !== 'cancelled') {
                Transfer::finish($id, 'cancelled');
            }
            ActivityLog::log((int) $t['user_id'], 'transfer_cancelled', $t['source_path'], [], (int) $t['site_id'], $id);
            return;
        }
        $engine->disconnect();
        $max = (int) App::config('transfers.max_attempts', 6);
        $retryable = $e->transient() || ($e->kind() === DriverException::INTEGRITY && (int) $t['attempts'] < 2);
        if ($e->kind() === DriverException::INTEGRITY) {
            @unlink(TransferEngine::partFile($id));
            Transfer::update($id, ['bytes_acked' => 0, 'bytes_total' => 0]); // reprise depuis zéro
        }
        if ($retryable && (int) $t['attempts'] < $max) {
            $backoff = new Backoff((float) App::config('transfers.backoff_base', 2), (float) App::config('transfers.backoff_max', 300));
            $delay = (int) ceil($backoff->delay((int) $t['attempts']));
            Transfer::update($id, [
                'state' => 'retrying', 'worker_id' => null, 'rate_ema_bps' => 0,
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $delay),
                'error_message' => mb_substr("Tentative {$t['attempts']}/$max : " . $e->getMessage(), 0, 1000),
            ]);
            return;
        }
        Transfer::finish($id, 'failed', $e->getMessage());
        ActivityLog::log((int) $t['user_id'], 'transfer_failed', $t['source_path'], ['error' => $e->getMessage()], (int) $t['site_id'], $id);
    }

    public function shutdown(): void
    {
        foreach ($this->engines as $engine) {
            $engine->disconnect();
        }
        $this->engines = [];
    }
}
