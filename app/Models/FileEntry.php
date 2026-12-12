<?php
declare(strict_types=1);

namespace AeroFTP\Models;

use AeroFTP\Core\App;

/**
 * Métadonnées des fichiers de l'espace de travail (taille, MIME, SHA-256).
 * Le système de fichiers reste la source de vérité pour l'existence des éléments ;
 * cette table est maintenue à chaque opération pour l'audit et les quotas.
 */
final class FileEntry
{
    public static function upsertFile(int $userId, string $path, int $size, ?string $mime, ?string $sha256, int $mtime): void
    {
        App::db()->run(
            'INSERT INTO files (user_id, path, path_hash, is_dir, size_bytes, mime_type, sha256, modified_at)
             VALUES (?, ?, UNHEX(SHA2(?, 256)), 0, ?, ?, ?, FROM_UNIXTIME(?))
             ON DUPLICATE KEY UPDATE is_dir = 0, size_bytes = VALUES(size_bytes), mime_type = VALUES(mime_type),
                 sha256 = VALUES(sha256), modified_at = VALUES(modified_at)',
            [$userId, $path, $path, $size, $mime, $sha256, $mtime]
        );
    }

    public static function upsertDir(int $userId, string $path): void
    {
        App::db()->run(
            'INSERT INTO files (user_id, path, path_hash, is_dir, size_bytes, modified_at)
             VALUES (?, ?, UNHEX(SHA2(?, 256)), 1, 0, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE is_dir = 1',
            [$userId, $path, $path]
        );
    }

    /** Renomme / déplace un élément et tous ses descendants. */
    public static function movePrefix(int $userId, string $old, string $new): void
    {
        $len = strlen($old);
        App::db()->run(
            'UPDATE files
                SET path = CONCAT(?, SUBSTRING(path, ?)),
                    path_hash = UNHEX(SHA2(CONCAT(?, SUBSTRING(path, ?)), 256))
              WHERE user_id = ? AND (path = ? OR LEFT(path, ?) = ?)',
            [$new, $len + 1, $new, $len + 1, $userId, $old, $len + 1, $old . '/']
        );
    }

    public static function deletePrefix(int $userId, string $path): void
    {
        $len = strlen($path) + 1;
        App::db()->run(
            'DELETE FROM files WHERE user_id = ? AND (path = ? OR LEFT(path, ?) = ?)',
            [$userId, $path, $len, $path . '/']
        );
    }

    public static function find(int $userId, string $path): ?array
    {
        return App::db()->one(
            'SELECT * FROM files WHERE user_id = ? AND path_hash = UNHEX(SHA2(?, 256))',
            [$userId, $path]
        );
    }

    /** @return array<string, array> métadonnées des enfants directs de $dir, indexées par chemin */
    public static function children(int $userId, string $dir): array
    {
        $prefix = rtrim($dir, '/') . '/';
        $rows = App::db()->all(
            'SELECT path, mime_type, sha256 FROM files
              WHERE user_id = ? AND LEFT(path, ?) = ? AND LOCATE(\'/\', path, ?) = 0',
            [$userId, strlen($prefix), $prefix, strlen($prefix) + 1]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['path']] = $r;
        }
        return $out;
    }
}
