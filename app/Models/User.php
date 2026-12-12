<?php
declare(strict_types=1);

namespace AeroFTP\Models;

use AeroFTP\Core\App;

final class User
{
    public static function find(int $id): ?array
    {
        return App::db()->one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public static function findByLogin(string $login): ?array
    {
        return App::db()->one(
            'SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1',
            [$login, mb_strtolower($login)]
        );
    }

    public static function exists(string $username, string $email): array
    {
        $taken = [];
        if (App::db()->value('SELECT 1 FROM users WHERE username = ?', [$username])) {
            $taken[] = 'username';
        }
        if (App::db()->value('SELECT 1 FROM users WHERE email = ?', [mb_strtolower($email)])) {
            $taken[] = 'email';
        }
        return $taken;
    }

    public static function create(string $username, string $email, string $password): int
    {
        $db = App::db();
        return $db->transaction(function ($db) use ($username, $email, $password) {
            // Le tout premier compte devient administrateur.
            $first = !$db->value('SELECT 1 FROM users LIMIT 1 FOR UPDATE');
            return $db->insert(
                'INSERT INTO users (username, email, password_hash, role, quota_bytes) VALUES (?, ?, ?, ?, ?)',
                [
                    $username,
                    mb_strtolower($email),
                    password_hash($password, PASSWORD_DEFAULT),
                    $first ? 'admin' : 'user',
                    $first ? 0 : (int) App::config('uploads.default_quota', 1073741824),
                ]
            );
        });
    }

    public static function recordFailure(int $id): void
    {
        $max = (int) App::config('security.max_login_attempts', 5);
        $minutes = (int) App::config('security.lockout_minutes', 15);
        App::db()->run(
            'UPDATE users SET failed_logins = failed_logins + 1,
                locked_until = IF(failed_logins + 1 >= ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, locked_until)
             WHERE id = ?',
            [$max, $minutes, $id]
        );
    }

    public static function recordSuccess(int $id, string $password, string $hash): void
    {
        $params = [$id];
        $rehash = '';
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $rehash = ', password_hash = ?';
            array_unshift($params, password_hash($password, PASSWORD_DEFAULT));
        }
        App::db()->run(
            "UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP() $rehash WHERE id = ?",
            $params
        );
    }

    public static function isLocked(array $user): bool
    {
        return $user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time();
    }

    public static function usage(int $id): int
    {
        return (int) App::db()->value(
            'SELECT COALESCE(SUM(size_bytes), 0) FROM files WHERE user_id = ? AND is_dir = 0',
            [$id]
        );
    }

    public static function all(): array
    {
        return App::db()->all(
            'SELECT u.*, COALESCE(SUM(f.size_bytes), 0) AS used_bytes
               FROM users u LEFT JOIN files f ON f.user_id = u.id AND f.is_dir = 0
              GROUP BY u.id ORDER BY u.username'
        );
    }

    public static function update(int $id, string $role, int $quota, bool $active): void
    {
        App::db()->run(
            'UPDATE users SET role = ?, quota_bytes = ?, is_active = ?, failed_logins = IF(?, 0, failed_logins),
                    locked_until = IF(?, NULL, locked_until) WHERE id = ?',
            [$role, $quota, $active ? 1 : 0, $active ? 1 : 0, $active ? 1 : 0, $id]
        );
    }

    public static function adminCount(): int
    {
        return (int) App::db()->value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1");
    }
}
