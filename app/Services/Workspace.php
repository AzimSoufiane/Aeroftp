<?php
declare(strict_types=1);

namespace AeroFTP\Services;

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;
use AeroFTP\Drivers\LocalDriver;
use AeroFTP\Models\FileEntry;
use AeroFTP\Models\User;

/** Opérations sur l'espace de travail, avec mise à jour des métadonnées et contrôle de quota. */
final class Workspace
{
    public static function driver(int $userId): LocalDriver
    {
        return new LocalDriver(App::storageRoot() . '/users/' . $userId);
    }

    public static function assertQuota(int $userId, int $additional): void
    {
        $user = User::find($userId);
        $quota = (int) ($user['quota_bytes'] ?? 0);
        if ($quota > 0 && User::usage($userId) + $additional > $quota) {
            throw new HttpException(
                'Quota de stockage dépassé (' . format_bytes($quota) . ').', 413
            );
        }
    }

    /**
     * Place un fichier terminé à son emplacement final et enregistre ses métadonnées.
     * @return array{path:string, sha256:string, mime:string, size:int}
     */
    public static function commitFile(int $userId, string $tmpFile, string $virtualPath, ?int $mtime = null, ?string $sha256 = null): array
    {
        $local = self::driver($userId);
        $real = $local->real($virtualPath);
        $dir = dirname($real);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new HttpException('Dossier de destination impossible à créer.', 500);
        }
        if (is_dir($real)) {
            throw new HttpException('Un dossier porte déjà ce nom.', 409);
        }
        $sha256 ??= hash_file('sha256', $tmpFile);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpFile) ?: 'application/octet-stream';
        $size = (int) filesize($tmpFile);
        if (!rename($tmpFile, $real)) {
            throw new HttpException('Impossible d\'enregistrer le fichier.', 500);
        }
        @chmod($real, 0640);
        if ($mtime !== null && $mtime > 0) {
            @touch($real, $mtime);
        }
        clearstatcache(true, $real);
        FileEntry::upsertFile($userId, $virtualPath, $size, $mime, $sha256, (int) filemtime($real));
        return ['path' => $virtualPath, 'sha256' => $sha256, 'mime' => $mime, 'size' => $size];
    }

    public static function mkdirs(int $userId, string $virtual): void
    {
        $local = self::driver($userId);
        $current = '';
        foreach (array_filter(explode('/', $virtual)) as $seg) {
            $current .= '/' . $seg;
            if (!$local->exists($current)) {
                $local->mkdir($current);
                FileEntry::upsertDir($userId, $current);
            }
        }
    }
}
