<?php
declare(strict_types=1);

namespace AeroFTP;

/** Analyse des listings : MLSD/MLST (RFC 3659), `ls -l` (FTP Unix et SFTP) et format DOS (IIS). */
final class ListingParser
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private static function entry(string $dir, string $name, bool $isDir, bool $isLink, int $size, ?int $mtime, ?string $perms): array
    {
        $valid = PathGuard::validName($name);
        if (preg_match('//u', $name) !== 1) { // encodage inconnu : affichage seulement
            $name = preg_replace('/[\x80-\xFF]/', '?', $name);
        }
        $name = preg_replace('/[\x00-\x1F\x7F]/', '?', $name);
        return ['name' => $name, 'path' => PathGuard::join($dir, $name), 'is_dir' => $isDir, 'is_link' => $isLink,
            'size' => $size, 'mtime' => $mtime, 'perms' => $perms, 'valid' => $valid];
    }

    /** Une ligne « faits;faits; nom » ; null pour le dossier lui-même et son parent. */
    public static function mlst(string $line, string $dir, ?string $forcedName = null): ?array
    {
        if (!str_contains($line, '=') || !str_contains($line, ' ')) {
            return null;
        }
        [$raw, $name] = explode(' ', $line, 2);
        $facts = [];
        foreach (explode(';', $raw) as $f) {
            if (str_contains($f, '=')) {
                [$k, $v] = explode('=', $f, 2);
                $facts[strtolower($k)] = $v;
            }
        }
        $type = strtolower($facts['type'] ?? 'file');
        if ($forcedName === null && (in_array($type, ['cdir', 'pdir'], true) || $name === '.' || $name === '..')) {
            return null;
        }
        $isDir = in_array($type, ['dir', 'cdir', 'pdir'], true);
        $mtime = null;
        if (preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)/', $facts['modify'] ?? '', $m)) {
            $mtime = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
        }
        $perms = preg_match('/^[0-7]{3,4}$/', $facts['unix.mode'] ?? '')
            ? self::modeString((int) octdec($facts['unix.mode']), $isDir) : null;
        return self::entry($dir, $forcedName ?? $name, $isDir, str_starts_with($type, 'os.unix='),
            (int) ($facts['size'] ?? 0), $mtime, $perms);
    }

    public static function mlsd(string $data, string $dir): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $data) as $line) {
            $e = self::mlst($line, $dir);
            if ($e !== null) {
                $out[] = $e;
            }
        }
        return self::sort($out);
    }

    /** LIST FTP (Unix ou DOS) et listing SFTP de libcurl. */
    public static function ls(string $data, string $dir, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        $unix = '/^([\-dlbcps])([rwxsStTl\-]{9})[+.@]?\s+\d+\s+\S.*?\s+(\d+)\s+'
            . '([A-Za-z]{3})\s+(\d{1,2})\s+(\d{1,2}:\d{2}|\d{4})\s(.+)$/s';
        $dos = '/^(\d\d)-(\d\d)-(\d{2,4})\s+(\d\d):(\d\d)(AM|PM)?\s+(<DIR>|\d+)\s(.+)$/s';
        foreach (preg_split('/\r?\n/', $data) as $line) {
            if (preg_match($unix, $line, $m)) {
                $name = $m[7];
                $isLink = $m[1] === 'l';
                if ($isLink) {
                    $name = explode(' -> ', $name, 2)[0];
                }
                $month = self::MONTHS[strtolower($m[4])] ?? 1;
                if (str_contains($m[6], ':')) {
                    [$h, $i] = array_map('intval', explode(':', $m[6]));
                    $year = (int) gmdate('Y', $now);
                    $mtime = gmmktime($h, $i, 0, $month, (int) $m[5], $year);
                    if ($mtime > $now + 86400) { // date sans année dans le futur : année précédente
                        $mtime = gmmktime($h, $i, 0, $month, (int) $m[5], $year - 1);
                    }
                } else {
                    $mtime = gmmktime(0, 0, 0, $month, (int) $m[5], (int) $m[6]);
                }
                $e = [$name, $m[1] === 'd', $isLink, (int) $m[3], $mtime, $m[1] . $m[2]];
            } elseif (preg_match($dos, $line, $m)) {
                $year = (int) $m[3] + (strlen($m[3]) === 2 ? ((int) $m[3] < 70 ? 2000 : 1900) : 0);
                $h = (int) $m[4] % ($m[6] !== '' ? 12 : 24) + ($m[6] === 'PM' ? 12 : 0);
                $isDir = $m[7] === '<DIR>';
                $e = [ltrim($m[8]), $isDir, false, $isDir ? 0 : (int) $m[7],
                    gmmktime($h, (int) $m[5], 0, (int) $m[1], (int) $m[2], $year), null];
            } else {
                continue;
            }
            if ($e[0] !== '.' && $e[0] !== '..') {
                $out[] = self::entry($dir, ...$e);
            }
        }
        return self::sort($out);
    }

    public static function modeString(int $mode, bool $isDir): string
    {
        $s = $isDir ? 'd' : '-';
        foreach ([6, 3, 0] as $shift) {
            $bits = ($mode >> $shift) & 7;
            $s .= ($bits & 4 ? 'r' : '-') . ($bits & 2 ? 'w' : '-') . ($bits & 1 ? 'x' : '-');
        }
        return $s;
    }

    /** Dossiers d'abord, puis ordre alphabétique. */
    public static function sort(array $entries): array
    {
        usort($entries, static fn($a, $b) => [$b['is_dir'], strtolower($a['name'])] <=> [$a['is_dir'], strtolower($b['name'])]);
        return $entries;
    }
}
