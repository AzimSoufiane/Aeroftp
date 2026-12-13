<?php
/**
 * AeroFTP — fonctions communes (serveur HTTP et découverte UDP).
 * Aucune base de données, aucune extension PHP en dehors du cœur.
 */
declare(strict_types=1);

const AEROFTP_VERSION = 1;
const MIN_CHUNK = 1 << 20;   // 1 Mio
const MAX_CHUNK = 32 << 20;  // 32 Mio
const MAX_PENDING = 10;      // offres en attente simultanées
const OFFER_TTL = 120;       // secondes pour accepter une offre

function cfg(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $root = dirname(__DIR__);
        $cfg = [
            'root' => $root,
            'port' => (int) (getenv('AEROFTP_PORT') ?: 47800),
            'udp' => (int) (getenv('AEROFTP_UDP_PORT') ?: 47801),
            'data' => rtrim(getenv('AEROFTP_DATA') ?: $root . '/data', '/\\'),
        ];
        foreach (['', '/offers'] as $sub) {
            if (!is_dir($cfg['data'] . $sub)) {
                @mkdir($cfg['data'] . $sub, 0700, true);
            }
        }
    }
    return $cfg;
}

function read_json(string $file, $default = [])
{
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return $default;
    }
    $v = json_decode($raw, true);
    return is_array($v) ? $v : $default;
}

/** Écriture atomique (fichier temporaire puis renommage). */
function write_json(string $file, array $data): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    if (!@rename($tmp, $file)) {
        @unlink($file);
        rename($tmp, $file);
    }
}

function default_dir(): string
{
    $home = getenv('USERPROFILE') ?: getenv('HOME') ?: sys_get_temp_dir();
    $dl = $home . DIRECTORY_SEPARATOR . 'Downloads';
    return (is_dir($dl) ? $dl : $home) . DIRECTORY_SEPARATOR . 'AeroFTP';
}

/** Réglages persistants : identifiant, nom de l'appareil, dossier de réception. */
function settings(): array
{
    $file = cfg()['data'] . '/settings.json';
    $s = read_json($file);
    $changed = false;
    if (!isset($s['id']) || !preg_match('/^[0-9a-f]{16}$/', (string) $s['id'])) {
        $s['id'] = bin2hex(random_bytes(8));
        $changed = true;
    }
    if (!isset($s['name']) || $s['name'] === '') {
        $s['name'] = clean_label(gethostname() ?: 'PC');
        $changed = true;
    }
    if (!isset($s['dir']) || $s['dir'] === '') {
        $s['dir'] = default_dir();
        $changed = true;
    }
    if ($changed) {
        write_json($file, $s);
    }
    return $s;
}

function save_settings(array $s): void
{
    write_json(cfg()['data'] . '/settings.json', $s);
}

/** Jeton réservé à l'interface locale (protège les actions locales des autres sites web). */
function local_token(): string
{
    $file = cfg()['data'] . '/local.token';
    $t = trim((string) @file_get_contents($file));
    if (!preg_match('/^[0-9a-f]{64}$/', $t)) {
        $t = bin2hex(random_bytes(32));
        file_put_contents($file, $t);
        @chmod($file, 0600);
    }
    return $t;
}

function clean_label(string $s, int $max = 64): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    $s = trim($s);
    return utf8_cut($s === '' ? 'PC' : $s, $max * 4);
}

/** Coupe une chaîne UTF-8 à $bytes octets maximum sans casser un caractère (PHP de base, sans mbstring). */
function utf8_cut(string $s, int $bytes): string
{
    if (strlen($s) <= $bytes) {
        return $s;
    }
    $s = substr($s, 0, $bytes);
    while ($s !== '' && preg_match('//u', $s) !== 1) {
        $s = substr($s, 0, -1);
    }
    return $s;
}

function is_digits(string $s): bool
{
    return preg_match('/^\d+$/', $s) === 1;
}

/** Nettoie un segment de chemin pour Windows, Linux et macOS. */
function clean_segment(string $seg): ?string
{
    $seg = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]/u', '_', $seg) ?? '';
    $seg = rtrim($seg, ' .');
    $seg = ltrim($seg, ' ');
    if ($seg === '' || $seg === '.' || $seg === '..') {
        return null;
    }
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i', $seg)) {
        $seg = '_' . $seg;
    }
    if (strlen($seg) > 240) {
        $seg = utf8_cut($seg, 240);
    }
    return $seg;
}

/** Chemin relatif sûr (segments nettoyés, jamais de « .. »). */
function clean_relpath(string $path): ?string
{
    if (preg_match('//u', $path) !== 1 || strlen($path) > 4000) {
        return null;
    }
    $out = [];
    foreach (preg_split('#[/\\\\]+#', $path) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        $c = clean_segment($seg);
        if ($c === null) {
            return null;
        }
        $out[] = $c;
    }
    return $out ? implode('/', $out) : null;
}

/** Nom libre : « nom (1).ext », « nom (2).ext »… */
function free_path(string $path): string
{
    if (!file_exists($path)) {
        return $path;
    }
    $dir = dirname($path);
    $name = basename($path);
    $dot = strrpos($name, '.');
    [$base, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
    for ($i = 1; ; $i++) {
        $p = $dir . DIRECTORY_SEPARATOR . "$base ($i)$ext";
        if (!file_exists($p)) {
            return $p;
        }
    }
}

// ----------------------------------------------------------------------- offres de transfert

function offer_file(string $id): string
{
    return cfg()['data'] . '/offers/' . $id . '.json';
}

function valid_id(string $id): bool
{
    return (bool) preg_match('/^[0-9a-f]{16}$/', $id);
}

function load_offer(string $id): ?array
{
    if (!valid_id($id)) {
        return null;
    }
    $o = read_json(offer_file($id), null);
    return is_array($o) ? $o : null;
}

/** Modifie une offre sous verrou exclusif. */
function with_offer(string $id, callable $fn)
{
    if (!valid_id($id) || !is_file(offer_file($id))) {
        return null;
    }
    $lock = fopen(offer_file($id) . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $o = load_offer($id);
        if ($o === null) {
            return null;
        }
        $result = $fn($o);
        write_json(offer_file($id), $o);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function parts_dir(array $o): string
{
    return $o['dir'] . DIRECTORY_SEPARATOR . '.aeroftp-parts' . DIRECTORY_SEPARATOR . $o['id'];
}

function chunk_count(int $size, int $chunk): int
{
    return $size <= 0 ? 0 : intdiv($size + $chunk - 1, $chunk);
}

/** Indices des blocs reçus pour un fichier. */
function received_chunks(array $o, int $f): array
{
    $raw = @file_get_contents(parts_dir($o) . DIRECTORY_SEPARATOR . "f$f.idx");
    if ($raw === false || $raw === '') {
        return [];
    }
    $set = [];
    foreach (explode("\n", trim($raw)) as $line) {
        if ($line !== '' && is_digits($line)) {
            $set[(int) $line] = true;
        }
    }
    return array_keys($set);
}

function received_bytes(array $o): int
{
    $total = 0;
    foreach ($o['items'] as $f => $it) {
        if (!empty($it['dir'])) {
            continue;
        }
        if (!empty($o['done'][$f])) {
            $total += $it['size'];
            continue;
        }
        if ($o['status'] !== 'accepted') {
            continue;
        }
        $n = count(received_chunks($o, $f));
        $total += min($it['size'], $n * $o['chunk']);
    }
    return $total;
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function cleanup_parts(array $o): void
{
    rrmdir(parts_dir($o));
    @rmdir($o['dir'] . DIRECTORY_SEPARATOR . '.aeroftp-parts'); // seulement s'il est vide
}

/** Adresses IPv4 de cet appareil et adresses de diffusion de chaque réseau. */
function local_networks(): array
{
    $out = [];
    foreach (net_get_interfaces() ?: [] as $name => $iface) {
        if (isset($iface['up']) && !$iface['up']) {
            continue;
        }
        foreach ($iface['unicast'] ?? [] as $u) {
            if (($u['family'] ?? 0) !== 2 || empty($u['address']) || str_starts_with($u['address'], '127.')) {
                continue;
            }
            $ip = ip2long($u['address']);
            $mask = isset($u['netmask']) ? ip2long($u['netmask']) : false;
            if ($ip === false) {
                continue;
            }
            $bcast = $mask !== false ? long2ip(($ip | (~$mask & 0xFFFFFFFF)) & 0xFFFFFFFF) : null;
            $out[] = ['iface' => (string) $name, 'ip' => $u['address'], 'broadcast' => $bcast];
        }
    }
    return $out;
}
