<?php
declare(strict_types=1);

namespace AeroFTP\Core;

use AeroFTP\Models\User;

final class Auth
{
    private static ?array $user = null;

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $id = Session::userId();
        if ($id === null) {
            return null;
        }
        $user = User::find($id);
        if ($user === null || !$user['is_active']) {
            Session::logout();
            return null;
        }
        return self::$user = $user;
    }

    public static function id(): int
    {
        $u = self::user();
        if ($u === null) {
            throw new HttpException('Authentification requise.', 401);
        }
        return (int) $u['id'];
    }

    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? null) === 'admin';
    }

    public static function require(bool $admin = false): void
    {
        if (self::user() === null) {
            throw new HttpException('Authentification requise.', 401);
        }
        if ($admin && !self::isAdmin()) {
            throw new HttpException('Accès réservé aux administrateurs.', 403);
        }
    }

    public static function forget(): void
    {
        self::$user = null;
    }
}
