<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;
use AeroFTP\Core\Request;
use AeroFTP\Drivers\DriverFactory;
use AeroFTP\Drivers\ListingParser;
use AeroFTP\Drivers\ProtocolDriver;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\Site;
use AeroFTP\Services\ListingCache;
use AeroFTP\Services\QueueManager;
use AeroFTP\Services\UploadService;

/** Panneau « Distant » : navigation et gestion sur le serveur FTP / FTPS / SFTP. */
final class RemoteController extends Controller
{
    private function site(): array
    {
        return Site::owned($this->intInput('site'), Auth::id());
    }

    private function driver(array $site): ProtocolDriver
    {
        $d = DriverFactory::forSite($site);
        $d->connect();
        if ($d->features() && implode(',', $d->features()) !== (string) $site['server_features']) {
            Site::setFeatures((int) $site['id'], $d->features());
        }
        return $d;
    }

    /** Chemin distant : '..' résolu lexicalement, caractères de contrôle (CR/LF) refusés. */
    private function remotePath(string $key, string $default = ''): string
    {
        return PathGuard::normalize(Request::input($key, $default), true);
    }

    public function list(): void
    {
        $site = $this->site();
        $raw = Request::query('path');
        $refresh = Request::query('refresh') === '1';
        $driver = null;
        if ($raw === '') {
            $driver = $this->driver($site);
            $path = $site['remote_dir'] && $site['remote_dir'] !== '/' ? PathGuard::normalize($site['remote_dir'], true) : $driver->pwd();
        } else {
            $path = PathGuard::normalize($raw, true);
        }
        $entries = $refresh ? null : ListingCache::get((int) $site['id'], $path);
        $cached = $entries !== null;
        if ($entries === null) {
            $driver ??= $this->driver($site);
            $entries = $driver->list($path);
            ListingCache::put((int) $site['id'], $path, $entries);
        }
        $this->json([
            'path' => $path, 'entries' => $entries, 'cached' => $cached,
            'features' => $driver ? $driver->features() : array_filter(explode(',', (string) $site['server_features'])),
        ]);
    }

    public function mkdir(): void
    {
        $site = $this->site();
        $dir = $this->remotePath('path', '/');
        $path = ListingParser::join($dir, UploadService::validateName(Request::input('name')));
        $this->driver($site)->mkdir($path);
        ListingCache::invalidate((int) $site['id'], $dir);
        ActivityLog::log(Auth::id(), 'mkdir', $path, ['remote' => true], (int) $site['id']);
        $this->json(['ok' => true, 'path' => $path]);
    }

    public function rename(): void
    {
        $site = $this->site();
        $from = $this->remotePath('path');
        $to = ListingParser::join(PathGuard::parent($from), UploadService::validateName(Request::input('name')));
        $this->driver($site)->rename($from, $to);
        ListingCache::invalidate((int) $site['id']);
        ActivityLog::log(Auth::id(), 'rename', $from, ['to' => $to, 'remote' => true], (int) $site['id']);
        $this->json(['ok' => true, 'path' => $to]);
    }

    public function move(): void
    {
        $site = $this->site();
        $dest = $this->remotePath('dest', '/');
        $driver = $this->driver($site);
        foreach ($this->stringList('paths') as $p) {
            $from = PathGuard::normalize($p, true);
            $to = ListingParser::join($dest, basename($from));
            if ($from === $to || PathGuard::isWithin($dest, $from)) {
                continue;
            }
            if ($driver->stat($to) !== null) {
                throw new HttpException('« ' . basename($from) . ' » existe déjà à la destination.', 409);
            }
            $driver->rename($from, $to);
            ActivityLog::log(Auth::id(), 'move', $from, ['to' => $to, 'remote' => true], (int) $site['id']);
        }
        ListingCache::invalidate((int) $site['id']);
        $this->json(['ok' => true]);
    }

    public function delete(): void
    {
        $site = $this->site();
        $driver = $this->driver($site);
        $count = 0;
        foreach ($this->stringList('paths') as $p) {
            $path = PathGuard::normalize($p, true);
            if ($path === '/') {
                throw new HttpException('La racine ne peut pas être supprimée.', 400);
            }
            $entry = $driver->stat($path);
            if ($entry === null) {
                continue;
            }
            $this->deleteRecursive($driver, $entry);
            ActivityLog::log(Auth::id(), 'delete', $path, ['remote' => true], (int) $site['id']);
            $count++;
        }
        ListingCache::invalidate((int) $site['id']);
        $this->json(['ok' => true, 'deleted' => $count]);
    }

    private function deleteRecursive(ProtocolDriver $driver, array $entry, int $depth = 0): void
    {
        if ($depth > 64) {
            throw new HttpException('Arborescence trop profonde.', 400);
        }
        if ($entry['is_dir'] && !$entry['is_link']) {
            foreach ($driver->list($entry['path']) as $child) {
                $this->deleteRecursive($driver, $child, $depth + 1);
            }
            $driver->rmdir($entry['path']);
        } else {
            $driver->delete($entry['path']);
        }
    }

    /** Met en file des transferts entre l'espace et le serveur (glisser-déposer entre panneaux). */
    public function queue(): void
    {
        $uid = Auth::id();
        $site = $this->site();
        $policy = Request::input('policy', 'newer');
        if (!isset(QueueManager::POLICIES[$policy])) {
            throw new HttpException('Politique de conflit invalide.', 422);
        }
        $direction = Request::input('direction');
        $paths = $this->stringList('paths');
        if ($direction === 'get') {
            $dest = PathGuard::normalize(Request::input('dest', '/'));
            $remote = array_map(fn($p) => PathGuard::normalize($p, true), $paths);
            $n = QueueManager::planifierGet($uid, $site, $remote, $dest, $policy);
        } elseif ($direction === 'put') {
            $dest = $this->remotePath('dest', '/');
            $local = array_map(fn($p) => PathGuard::normalize($p), $paths);
            $n = QueueManager::planifierPut($uid, $site, $local, $dest, $policy);
            ListingCache::invalidate((int) $site['id']);
        } else {
            throw new HttpException('Sens de transfert invalide.', 422);
        }
        $this->json(['ok' => true, 'queued' => $n]);
    }
}
