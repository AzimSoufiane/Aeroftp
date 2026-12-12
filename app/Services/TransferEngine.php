<?php
declare(strict_types=1);

namespace AeroFTP\Services;

use AeroFTP\Core\App;
use AeroFTP\Core\PathGuard;
use AeroFTP\Drivers\DriverException;
use AeroFTP\Drivers\ListingParser;
use AeroFTP\Drivers\ProtocolDriver;
use AeroFTP\Models\Transfer;

/**
 * Couche 4 — transport (diagramme UML : TransferEngine::connecter(), streamerBlocs()).
 * Streaming par blocs (64–256 Kio), empreinte SHA-256 incrémentale, point de contrôle
 * (B_ack) écrit en base toutes les 500 ms, reprise par REST / offset SFTP.
 */
final class TransferEngine
{
    public const PART_SUFFIX = '.aeropart';

    private ?ProtocolDriver $driver = null;

    public function __construct(private \Closure $driverFactory)
    {
    }

    public function connecter(): ProtocolDriver
    {
        if ($this->driver === null) {
            $driver = ($this->driverFactory)();
            $driver->connect();
            $this->driver = $driver;
        }
        return $this->driver;
    }

    public function disconnect(): void
    {
        $this->driver?->close();
        $this->driver = null;
    }

    public static function partFile(int $transferId): string
    {
        $dir = App::storageRoot() . '/parts';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir . '/t' . $transferId . self::PART_SUFFIX;
    }

    /** Exécute un transfert « get » (distant → espace) ou « put » (espace → distant). */
    public function run(array $t): void
    {
        $t['direction'] === 'get' ? $this->get($t) : $this->put($t);
    }

    private function progressCallback(array $t, int &$acked, ?callable $flush = null): \Closure
    {
        $meter = new Telemetry();
        return function (int $n) use ($t, &$acked, $meter, $flush): bool {
            $acked += $n;
            if ($meter->add($n)) {
                $flush && $flush();
                // Point de contrôle + battement ; l'état renvoyé permet l'annulation.
                return Transfer::heartbeat((int) $t['id'], $acked, $meter->rate) === 'running';
            }
            return true;
        };
    }

    // ------------------------------------------------------------ distant → espace
    private function get(array $t): void
    {
        $driver = $this->connecter();
        $userId = (int) $t['user_id'];
        $remote = $driver->stat($t['source_path']);
        if ($remote === null || $remote['is_dir']) {
            throw new DriverException('Fichier distant introuvable : ' . $t['source_path'], DriverException::NOT_FOUND);
        }
        $size = (int) $remote['size'];
        $mtime = $remote['mtime'] ? gmdate('Y-m-d H:i:s', $remote['mtime']) : null;
        $local = Workspace::driver($userId);
        $dest = PathGuard::normalize($t['dest_path']);

        // Politique de conflit : décidée une seule fois, au premier passage.
        if ((int) $t['bytes_acked'] === 0 && (int) $t['attempts'] <= 1 && $local->exists($dest)) {
            $existing = $local->stat($dest);
            switch ($t['conflict_policy']) {
                case 'skip':
                    Transfer::finish((int) $t['id'], 'skipped', 'Existe déjà dans votre espace.');
                    return;
                case 'newer':
                    if ($remote['mtime'] === null || $remote['mtime'] <= (int) $existing['mtime'] + 1) {
                        Transfer::finish((int) $t['id'], 'skipped', 'La version de votre espace est à jour.');
                        return;
                    }
                    break;
                case 'rename':
                    $dest = $local->freeName($dest);
                    Transfer::update((int) $t['id'], ['dest_path' => $dest]);
                    break;
            }
        }

        $part = self::partFile((int) $t['id']);
        $offset = 0;
        $sameSource = (int) $t['bytes_total'] === $size && $t['source_mtime'] === $mtime;
        if ($sameSource && is_file($part)) {
            $offset = min((int) filesize($part), (int) $t['bytes_acked'] ?: (int) filesize($part), $size);
        }
        Workspace::assertQuota($userId, $size - $offset);
        Transfer::update((int) $t['id'], ['bytes_total' => $size, 'source_mtime' => $mtime, 'bytes_acked' => $offset]);

        $fh = fopen($part, $offset > 0 ? 'c+b' : 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Fichier temporaire impossible à ouvrir.');
        }
        try {
            if ($offset > 0) {
                ftruncate($fh, $offset);
                fseek($fh, $offset);
            }
            $acked = $offset;
            $progress = $this->progressCallback($t, $acked, fn() => fflush($fh));
            $driver->get($t['source_path'], $fh, $offset, $progress);
            fflush($fh);
        } finally {
            fclose($fh);
            clearstatcache(true, $part);
            if (is_file($part)) {
                Transfer::update((int) $t['id'], ['bytes_acked' => (int) filesize($part)]);
            }
        }
        $got = (int) filesize($part);
        if ($got !== $size) {
            throw new DriverException("Transfert incomplet : $got / $size octets.", DriverException::NETWORK);
        }
        $digest = hash_file('sha256', $part);
        $remoteDigest = $driver->sha256($t['source_path']);
        if ($remoteDigest !== null && $remoteDigest !== $digest) {
            @unlink($part);
            throw new DriverException('Empreinte SHA-256 différente de celle du serveur.', DriverException::INTEGRITY);
        }
        Workspace::mkdirs($userId, PathGuard::parent($dest));
        Workspace::commitFile($userId, $part, $dest, $remote['mtime'], $digest);
        Transfer::finish((int) $t['id'], 'done', null, ['sha256' => $digest, 'bytes_acked' => $size]);
    }

    // ------------------------------------------------------------ espace → distant
    private function put(array $t): void
    {
        $driver = $this->connecter();
        $userId = (int) $t['user_id'];
        $local = Workspace::driver($userId);
        $src = $local->real(PathGuard::normalize($t['source_path']));
        if (!is_file($src)) {
            throw new DriverException('Fichier introuvable dans votre espace : ' . $t['source_path'], DriverException::NOT_FOUND);
        }
        clearstatcache(true, $src);
        $size = (int) filesize($src);
        $mtime = gmdate('Y-m-d H:i:s', (int) filemtime($src));
        $dest = PathGuard::normalize($t['dest_path'], true);
        $this->ensureRemoteDir($driver, PathGuard::parent($dest));

        if ((int) $t['bytes_acked'] === 0 && (int) $t['attempts'] <= 1) {
            $existing = $driver->stat($dest);
            if ($existing !== null) {
                switch ($t['conflict_policy']) {
                    case 'skip':
                        Transfer::finish((int) $t['id'], 'skipped', 'Existe déjà sur le serveur.');
                        return;
                    case 'newer':
                        if ($existing['mtime'] !== null && filemtime($src) <= $existing['mtime'] + 60) {
                            Transfer::finish((int) $t['id'], 'skipped', 'La version du serveur est à jour.');
                            return;
                        }
                        break;
                    case 'rename':
                        $dest = $this->freeRemoteName($driver, $dest);
                        Transfer::update((int) $t['id'], ['dest_path' => $dest]);
                        break;
                }
            }
        }

        $part = $dest . self::PART_SUFFIX;
        $offset = 0;
        if ((int) $t['bytes_total'] === $size && $t['source_mtime'] === $mtime) {
            $remotePart = $driver->stat($part);
            if ($remotePart !== null && !$remotePart['is_dir'] && $remotePart['size'] <= $size) {
                $offset = (int) $remotePart['size']; // octets réellement reçus par le serveur
            }
        }
        Transfer::update((int) $t['id'], ['bytes_total' => $size, 'source_mtime' => $mtime, 'bytes_acked' => $offset]);

        $fh = fopen($src, 'rb');
        try {
            fseek($fh, $offset);
            $acked = $offset;
            $driver->put($fh, $part, $offset, $this->progressCallback($t, $acked));
        } finally {
            fclose($fh);
        }
        $remotePart = $driver->stat($part);
        $got = $remotePart['size'] ?? 0;
        Transfer::update((int) $t['id'], ['bytes_acked' => $got]);
        if ($got !== $size) {
            throw new DriverException("Taille distante incorrecte : $got / $size octets.", DriverException::NETWORK);
        }
        $digest = hash_file('sha256', $src);
        $remoteDigest = $driver->sha256($part);
        if ($remoteDigest !== null && $remoteDigest !== $digest) {
            try {
                $driver->delete($part);
            } catch (DriverException) {
            }
            throw new DriverException('Empreinte SHA-256 différente de celle du serveur.', DriverException::INTEGRITY);
        }
        $driver->rename($part, $dest);
        Transfer::finish((int) $t['id'], 'done', null, ['sha256' => $digest, 'bytes_acked' => $size]);
    }

    private array $knownDirs = [];

    private function ensureRemoteDir(ProtocolDriver $driver, string $dir): void
    {
        if ($dir === '/' || isset($this->knownDirs[$dir])) {
            return;
        }
        $entry = $driver->stat($dir);
        if ($entry === null) {
            $this->ensureRemoteDir($driver, PathGuard::parent($dir));
            try {
                $driver->mkdir($dir);
            } catch (DriverException $e) {
                // Un autre worker a pu le créer entre-temps.
                $entry = $driver->stat($dir);
                if ($entry === null || !$entry['is_dir']) {
                    throw $e;
                }
            }
        } elseif (!$entry['is_dir']) {
            throw new DriverException("$dir existe déjà sur le serveur et n'est pas un dossier.");
        }
        $this->knownDirs[$dir] = true;
    }

    private function freeRemoteName(ProtocolDriver $driver, string $path): string
    {
        $dir = PathGuard::parent($path);
        $name = basename($path);
        $dot = strrpos($name, '.');
        [$base, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
        $taken = array_column($driver->list($dir), 'name');
        for ($i = 1; ; $i++) {
            if (!in_array("$base ($i)$ext", $taken, true)) {
                return ListingParser::join($dir, "$base ($i)$ext");
            }
        }
    }
}
