<?php
declare(strict_types=1);

namespace AeroFTP;

/** Un processus de travail : exécute des transferts, ou les demandes de l'explorateur. */
final class Worker
{
    public const MAX_ATTEMPTS = 8;  // échecs de suite sans aucun octet transféré
    private const MAX_RESTARTS = 2; // reprises depuis zéro après un contenu incorrect
    private const IDLE = 20;        // secondes avant de fermer une connexion inutilisée

    private string $id;
    private WorkerLock $lock;
    private Backoff $backoff;
    private bool $stopping = false;
    private float $checked = 0.0;
    /** @var array{site:array, driver:ProtocolDriver, engine:TransferEngine, used:int}|null */
    private ?array $link = null;

    /** @param \Closure(): bool $keepGoing consulté chaque seconde, même en plein transfert */
    public function __construct(private \Closure $keepGoing, ?Backoff $backoff = null)
    {
        $this->id = 'w' . bin2hex(random_bytes(8));
        $this->lock = WorkerLock::acquire($this->id) ?? throw new \RuntimeException('Verrou du worker impossible.');
        $this->backoff = $backoff ?? new Backoff();
    }

    private function continues(): bool
    {
        if (!$this->stopping && microtime(true) - $this->checked >= 1.0) {
            $this->checked = microtime(true);
            $this->stopping = !($this->keepGoing)();
        }
        return !$this->stopping;
    }

    /** Boucle principale ; $once : s'arrête quand la file est vide (tests). */
    public function loop(string $role, bool $once = false): void
    {
        try {
            while ($this->continues()) {
                $busy = $role === 'explorateur' ? $this->nextJob() : $this->nextTransfer();
                if (!$busy) {
                    if ($once) {
                        break;
                    }
                    if ($this->link !== null && time() - $this->link['used'] >= self::IDLE) {
                        $this->link = null;
                    }
                    usleep($role === 'explorateur' ? 100_000 : 400_000);
                }
            }
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Connexion à ce site, réutilisée tant que ses réglages ne changent pas. Une seule par worker : les
     * hébergeurs limitent souvent le nombre de connexions simultanées.
     */
    private function link(array $site): array
    {
        if ($this->link === null || $this->link['site'] !== $site) {
            $this->link = null; // ferme l'ancienne avant d'ouvrir la nouvelle
            $driver = DriverFactory::forSite($site, fn() => $this->continues());
            $this->link = ['site' => $site, 'driver' => $driver, 'engine' => new TransferEngine($driver)];
        }
        $this->link['used'] = time();
        return $this->link;
    }

    // ------------------------------------------------------------------ transferts

    public function nextTransfer(): bool
    {
        $t = Transfer::claim($this->id);
        if ($t === null) {
            return false;
        }
        try {
            $t['cleanup'] ? $this->clean($t) : $this->transfer($t);
        } catch (InputException $e) {
            Transfer::finish($t['id'], $this->id, 'failed', $e->getMessage(), DriverException::LOCAL);
        } catch (\Throwable $e) {
            self::log($e);
            Transfer::finish($t['id'], $this->id, 'failed', 'Erreur interne (voir data/ftp/workers.log).', DriverException::LOCAL);
        }
        return true;
    }

    private function transfer(array $t): void
    {
        $id = $t['id'];
        $site = Site::find($t['site_id']);
        if ($site === null) {
            Transfer::finish($id, $this->id, 'failed', 'Le site a été supprimé.', DriverException::NOT_FOUND);
            return;
        }
        if ($blocked = SiteBlock::get($site)) {
            Transfer::finish($id, $this->id, 'failed', $blocked->getMessage(), $blocked->kind());
            return;
        }
        $attempts = $t['attempts'];
        $save = function (array $f) use ($id, &$attempts): bool {
            $attempts = $f['attempts'] ?? $attempts;
            return Transfer::progress($id, $this->id, $f) && $this->continues();
        };
        try {
            $r = $this->link($site)['engine']->run($t, $save);
            Transfer::finish($id, $this->id, $r['state'], $r['error'], null, $r['state'] === 'done' ? ['verified' => $r['verified']] : []);
        } catch (DriverException $e) {
            $this->failed($t, $site, $e, $attempts);
        }
    }

    private function failed(array $t, array $site, DriverException $e, int $attempts): void
    {
        $id = $t['id'];
        if ($e->kind() === DriverException::CANCELLED) {
            $now = Transfer::find($id);
            if ($now !== null && $now['cleanup'] && $now['worker'] === $this->id) {
                $this->clean($now);
            } else {
                Transfer::release($id, $this->id); // arrêt du worker, ou relancé entre-temps
            }
            return;
        }
        $this->link = null;
        if ($e->kind() === DriverException::INTEGRITY && $t['restarts'] < self::MAX_RESTARTS) {
            // Taille oubliée : la prochaine tentative repart de zéro.
            Transfer::progress($id, $this->id, ['restarts' => $t['restarts'] + 1, 'size' => -1, 'done' => 0, 'offset' => 0, 'phase' => null]);
            Transfer::retryLater($id, $this->id, 1.0, 0, $e->getMessage() . ' Reprise depuis le début.', $e->kind());
            return;
        }
        if ($e->transient() && $attempts + 1 < self::MAX_ATTEMPTS) {
            Transfer::retryLater($id, $this->id, $this->backoff->delay($attempts + 1), $attempts + 1, $e->getMessage(), $e->kind());
            return;
        }
        SiteBlock::set($site, $e);
        Transfer::finish($id, $this->id, 'failed', $e->getMessage(), $e->kind());
    }

    /** Efface le fichier partiel d'un transfert annulé ; un seul essai, l'annulation ne doit jamais échouer. */
    private function clean(array $t): void
    {
        try {
            if ($t['direction'] === 'get') {
                TransferEngine::cleanLocal($t);
            } elseif (($site = Site::find($t['site_id'])) !== null && SiteBlock::get($site) === null) {
                $this->link($site)['engine']->clean($t);
            }
        } catch (DriverException | InputException $e) {
            self::log($e);
        }
        Transfer::release($t['id'], $this->id, true);
    }

    // ------------------------------------------------------------------ demandes de l'explorateur

    public function nextJob(): bool
    {
        $j = Job::claim($this->id);
        if ($j === null) {
            return false;
        }
        try {
            if ($j['action'] === 'local_delete') {
                Job::finish($j, LocalFiles::delete((array) ($j['args']['paths'] ?? [])));
                return true;
            }
            $site = Site::find((string) ($j['args']['site'] ?? '')) ?? throw new InputException('Site introuvable.', 404);
            if ($j['action'] === 'host_key') {
                if ($site['protocol'] !== 'sftp') {
                    throw new InputException('Seuls les sites SFTP ont une clé d\'hôte.');
                }
                $result = SshKeyScanner::scan($site['host'], $site['port']) + ['host' => $site['host'], 'port' => $site['port']];
                $result['known'] = $site['host_key'] === null ? null : SshKeyScanner::fingerprintOf($site['host_key']);
            } else {
                $result = $this->explore($site, $j);
            }
            Job::finish($j, $result);
        } catch (DriverException $e) {
            $this->link = null;
            Job::finish($j, null, $e->getMessage(), $e->kind());
        } catch (InputException $e) {
            Job::finish($j, null, $e->getMessage(), 'input');
        } catch (\Throwable $e) {
            self::log($e);
            Job::finish($j, null, 'Erreur interne (voir data/ftp/workers.log).', DriverException::LOCAL);
        }
        return true;
    }

    private function explore(array $site, array $j): array
    {
        $reused = $this->link !== null && $this->link['site'] === $site;
        try {
            return (new Explorer($site, $this->link($site)['driver']))->run($j['action'], $j['args']);
        } catch (DriverException $e) {
            // Le serveur a pu fermer une connexion restée ouverte : une lecture est rejouée sans risque.
            if (!$reused || !$e->transient() || $j['action'] !== 'list') {
                throw $e;
            }
            $this->link = null;
            return (new Explorer($site, $this->link($site)['driver']))->run($j['action'], $j['args']);
        }
    }

    /** Ni trace ni arguments : ils pourraient contenir un mot de passe. */
    private static function log(\Throwable $e): void
    {
        fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    }
}
