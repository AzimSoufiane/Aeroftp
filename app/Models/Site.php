<?php
declare(strict_types=1);

namespace AeroFTP\Models;

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;

/** Profils de serveurs distants. Les mots de passe sont chiffrés (sodium). */
final class Site
{
    public const PROTOCOLS = [
        'sftp'          => ['label' => 'SFTP (SSHv2)',              'port' => 22],
        'ftps'          => ['label' => 'FTPS explicite (AUTH TLS)', 'port' => 21],
        'ftps_implicit' => ['label' => 'FTPS implicite',            'port' => 990],
        'ftp'           => ['label' => 'FTP (non chiffré)',         'port' => 21],
    ];

    public static function forUser(int $userId): array
    {
        return App::db()->all('SELECT * FROM sites WHERE user_id = ? ORDER BY name', [$userId]);
    }

    /** Charge un site en vérifiant qu'il appartient à l'utilisateur. */
    public static function owned(int $id, int $userId): array
    {
        $site = App::db()->one('SELECT * FROM sites WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($site === null) {
            throw new HttpException('Site introuvable.', 404);
        }
        return $site;
    }

    public static function find(int $id): ?array
    {
        return App::db()->one('SELECT * FROM sites WHERE id = ?', [$id]);
    }

    public static function port(array $site): int
    {
        return (int) ($site['port'] ?: self::PROTOCOLS[$site['protocol']]['port']);
    }

    public static function password(array $site): ?string
    {
        if ($site['secret_cipher'] === null || $site['secret_nonce'] === null) {
            return null;
        }
        return App::crypto()->decrypt($site['secret_cipher'], $site['secret_nonce']);
    }

    /** @param ?string $password null = inchangé, '' = effacé */
    public static function save(?int $id, int $userId, array $f, ?string $password): int
    {
        $db = App::db();
        $cols = [
            'name' => $f['name'], 'protocol' => $f['protocol'], 'host' => $f['host'],
            'port' => $f['port'] ?: null, 'username' => $f['username'],
            'remote_dir' => $f['remote_dir'], 'verify_tls' => $f['verify_tls'] ? 1 : 0,
        ];
        if ($password !== null) {
            if ($password === '') {
                $cols['secret_cipher'] = $cols['secret_nonce'] = null;
            } else {
                [$cols['secret_cipher'], $cols['secret_nonce']] = App::crypto()->encrypt($password);
            }
        }
        if ($id === null) {
            $cols['user_id'] = $userId;
            $names = implode(', ', array_keys($cols));
            $marks = implode(', ', array_fill(0, count($cols), '?'));
            return $db->insert("INSERT INTO sites ($names) VALUES ($marks)", array_values($cols));
        }
        $existing = self::owned($id, $userId);
        if ($existing['host'] !== $cols['host'] || self::port($existing) !== ((int) $cols['port'] ?: self::PROTOCOLS[$cols['protocol']]['port'])
            || $existing['protocol'] !== $cols['protocol']) {
            $cols['host_key'] = $cols['host_key_sha256'] = null; // nouvel hôte : clé à approuver
        }
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($cols)));
        $db->run("UPDATE sites SET $set WHERE id = ? AND user_id = ?", [...array_values($cols), $id, $userId]);
        return $id;
    }

    public static function trustHostKey(int $id, int $userId, string $key, string $fingerprint): void
    {
        App::db()->run(
            'UPDATE sites SET host_key = ?, host_key_sha256 = ? WHERE id = ? AND user_id = ?',
            [$key, $fingerprint, $id, $userId]
        );
    }

    public static function setFeatures(int $id, array $features): void
    {
        App::db()->run('UPDATE sites SET server_features = ? WHERE id = ?', [mb_substr(implode(',', $features), 0, 255), $id]);
    }

    public static function delete(int $id, int $userId): void
    {
        App::db()->run('DELETE FROM sites WHERE id = ? AND user_id = ?', [$id, $userId]);
    }
}
