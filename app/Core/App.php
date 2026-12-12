<?php
declare(strict_types=1);

namespace AeroFTP\Core;

/** Accès global à la configuration et aux services partagés. */
final class App
{
    private static array $config = [];
    private static ?Database $db = null;
    private static ?Crypto $crypto = null;

    public static function init(array $config): void
    {
        self::$config = $config;
        self::$db = null;
        self::$crypto = null;
    }

    /** config('uploads.chunk_size') */
    public static function config(string $key, mixed $default = null): mixed
    {
        $value = self::$config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public static function db(): Database
    {
        return self::$db ??= new Database(
            (string) self::config('db.dsn'),
            (string) self::config('db.user'),
            (string) self::config('db.pass')
        );
    }

    public static function crypto(): Crypto
    {
        return self::$crypto ??= Crypto::fromKeyFile((string) self::config('security.key_file'));
    }

    public static function storageRoot(): string
    {
        return rtrim((string) self::config('storage.root'), '/');
    }
}
