<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

/** Analyse des listings MLSD (RFC 3659) et LIST / SFTP au format `ls -l`. */
final class ListingParser
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    public static function join(string $dir, string $name): string
    {
        return rtrim($dir, '/') . '/' . $name;
    }

    public static function mlsd(string $data, string $dir): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $data) as $line) {
            if ($line === '' || !str_contains($line, ' ')) {
                continue;
            }
            [$factsStr, $name] = explode(' ', $line, 2);
            $facts = [];
            foreach (explode(';', $factsStr) as $f) {
                if (str_contains($f, '=')) {
                    [$k, $v] = explode('=', $f, 2);
                    $facts[strtolower($k)] = $v;
                }
            }
            $type = strtolower($facts['type'] ?? 'file');
            if ($type === 'cdir' || $type === 'pdir' || $name === '.' || $name === '..') {
                continue;
            }
            $mtime = null;
            if (isset($facts['modify']) && preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)/', $facts['modify'], $m)) {
                $mtime = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
            }
            $perms = null;
            if (isset($facts['unix.mode']) && preg_match('/^[0-7]{3,4}$/', $facts['unix.mode'])) {
                $perms = self::modeString(octdec($facts['unix.mode']), $type === 'dir');
            }
            $out[] = [
                'name' => $name, 'path' => self::join($dir, $name), 'is_dir' => $type === 'dir',
                'size' => (int) ($facts['size'] ?? 0), 'mtime' => $mtime, 'perms' => $perms,
                'is_link' => str_starts_with($type, 'os.unix=slink'),
            ];
        }
        return self::sort($out);
    }

    /** Format `ls -l` (LIST FTP Unix et listing SFTP de libcurl). */
    public static function unix(string $data, string $dir, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        $re = '/^([\-dlbcps])([rwxsStTl\-]{9})[+.@]?\s+\d+\s+(\S+)\s+(\S+)\s+(\d+)\s+'
            . '(\w{3})\s+(\d{1,2})\s+(\d{1,2}:\d{2}|\d{4})\s(.+)$/';
        foreach (preg_split('/\r?\n/', $data) as $line) {
            if (!preg_match($re, rtrim($line), $m)) {
                continue;
            }
            $name = $m[9];
            $isLink = $m[1] === 'l';
            if ($isLink && str_contains($name, ' -> ')) {
                $name = explode(' -> ', $name, 2)[0];
            }
            if ($name === '.' || $name === '..') {
                continue;
            }
            $month = self::MONTHS[strtolower($m[6])] ?? 1;
            $day = (int) $m[7];
            if (str_contains($m[8], ':')) {
                [$h, $i] = array_map('intval', explode(':', $m[8]));
                $year = (int) gmdate('Y', $now);
                $mtime = gmmktime($h, $i, 0, $month, $day, $year);
                if ($mtime > $now + 86400) { // date sans année dans le futur => année précédente
                    $mtime = gmmktime($h, $i, 0, $month, $day, $year - 1);
                }
            } else {
                $mtime = gmmktime(0, 0, 0, $month, $day, (int) $m[8]);
            }
            $out[] = [
                'name' => $name, 'path' => self::join($dir, $name), 'is_dir' => $m[1] === 'd',
                'size' => (int) $m[5], 'mtime' => $mtime, 'perms' => $m[1] . $m[2], 'is_link' => $isLink,
            ];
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

    public static function sort(array $entries): array
    {
        usort($entries, fn($a, $b) => [$b['is_dir'], mb_strtolower($a['name'])] <=> [$a['is_dir'], mb_strtolower($b['name'])]);
        return $entries;
    }
}
