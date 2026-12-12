<?php
declare(strict_types=1);

namespace AeroFTP\Core;

final class Request
{
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $base = (string) App::config('app.base_path', '');
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base)) ?: '/';
        }
        return '/' . trim($uri, '/');
    }

    public static function query(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    public static function post(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    /** Corps JSON (API fetch). */
    public static function json(): array
    {
        static $data = null;
        if ($data === null) {
            $raw = file_get_contents('php://input', false, null, 0, 1_048_576) ?: '';
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                $data = [];
            }
        }
        return $data;
    }

    public static function input(string $key, string $default = ''): string
    {
        $json = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? self::json() : [];
        $v = $json[$key] ?? $_POST[$key] ?? $_GET[$key] ?? $default;
        return is_scalar($v) ? (string) $v : $default;
    }

    public static function wantsJson(): bool
    {
        return str_starts_with(self::path(), '/api/')
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    public static function ip(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }

    public static function userAgent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return $ua === null ? null : mb_substr($ua, 0, 255);
    }
}
