<?php
declare(strict_types=1);

namespace AeroFTP\Services;

use AeroFTP\Core\App;

/** Cache des listings distants en session, avec TTL configurable. */
final class ListingCache
{
    private const KEY = '_listing_cache';
    private const MAX_ENTRIES = 50;

    public static function get(int $siteId, string $path): ?array
    {
        $ttl = (int) App::config('cache.listing_ttl', 30);
        $item = $_SESSION[self::KEY]["$siteId:$path"] ?? null;
        if ($item === null || $ttl <= 0 || time() - $item['t'] > $ttl) {
            return null;
        }
        return $item['entries'];
    }

    public static function put(int $siteId, string $path, array $entries): void
    {
        $_SESSION[self::KEY] ??= [];
        if (count($_SESSION[self::KEY]) >= self::MAX_ENTRIES) {
            array_shift($_SESSION[self::KEY]);
        }
        $_SESSION[self::KEY]["$siteId:$path"] = ['t' => time(), 'entries' => $entries];
    }

    public static function invalidate(int $siteId, ?string $path = null): void
    {
        foreach (array_keys($_SESSION[self::KEY] ?? []) as $k) {
            if ($path === null ? str_starts_with($k, "$siteId:") : $k === "$siteId:$path") {
                unset($_SESSION[self::KEY][$k]);
            }
        }
    }
}
