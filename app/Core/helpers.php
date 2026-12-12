<?php
declare(strict_types=1);

use AeroFTP\Core\App;
use AeroFTP\Core\Csrf;

/** Échappement HTML systématique dans les vues. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path, array $query = []): string
{
    $base = (string) App::config('app.base_path', '');
    return $base . $path . ($query ? '?' . http_build_query($query) : '');
}

function csrf_field(): string
{
    return Csrf::field();
}

function format_bytes(int|float $n): string
{
    $units = ['o', 'Kio', 'Mio', 'Gio', 'Tio'];
    $i = 0;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    return $i === 0 ? sprintf('%d %s', $n, $units[$i]) : sprintf('%.1f %s', $n, $units[$i]);
}
