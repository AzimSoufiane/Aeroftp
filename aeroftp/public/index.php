<?php
/**
 * AeroFTP — serveur local (php -S). Deux familles de routes :
 *
 *  /api/*  interface locale (ce PC seulement, jeton obligatoire) : état, accepter, refuser, réglages.
 *          /api/ftp/* : client FTP / FTPS / SFTP (src/ftp/api.php).
 *  /p/*    routes « pair à pair » appelées par le navigateur d'un autre PC : offre, blocs, fin.
 *          Rien n'est écrit sur le disque tant que l'utilisateur n'a pas accepté l'offre.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/lib.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (PHP_SAPI === 'cli-server' && preg_match('#^/(app\.js|ftp\.js|app\.css)$#', $path)) {
    return false; // fichiers statiques servis par php -S
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): never
{
    out(['error' => $message], $status);
}

function body_json(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 8 << 20) ?: '';
    $v = json_decode($raw, true);
    return is_array($v) ? $v : [];
}

function is_loopback(): bool
{
    $addr = $_SERVER['REMOTE_ADDR'] ?? '';
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($addr, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
        && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

/** Interface locale : uniquement depuis ce PC, avec le jeton de la page. */
function require_local(): void
{
    $token = $_SERVER['HTTP_X_AEROFTP_TOKEN'] ?? '';
    if (!is_loopback() || !hash_equals(local_token(), $token)) {
        fail('Accès réservé à l\'interface locale.', 403);
    }
}

function q(string $key): string
{
    $v = $_GET[$key] ?? '';
    return is_string($v) ? $v : '';
}

/** Offre authentifiée par la clé de l'expéditeur. */
function peer_offer(): array
{
    $o = load_offer(q('id'));
    if ($o === null || !hash_equals($o['key'], q('key'))) {
        fail('Transfert inconnu.', 404);
    }
    return $o;
}

// ----------------------------------------------------------------------- routes pair à pair
if (str_starts_with($path, '/p/')) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 600');
    header('Access-Control-Allow-Private-Network: true');
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    $s = settings();

    switch ("$method $path") {
        case 'GET /p/hello':
            out(['app' => 'aeroftp', 'v' => AEROFTP_VERSION, 'id' => $s['id'], 'name' => $s['name'], 'port' => cfg()['port']]);

        case 'POST /p/offer':
            $in = body_json();
            $items = $in['items'] ?? null;
            if (!is_array($items) || !$items || count($items) > 20000) {
                fail('Liste de fichiers invalide.');
            }
            $pending = 0;
            foreach (glob(cfg()['data'] . '/offers/*.json') ?: [] as $f) {
                $o = read_json($f);
                if (($o['status'] ?? '') === 'pending' && time() - ($o['created'] ?? 0) < OFFER_TTL) {
                    $pending++;
                }
            }
            if ($pending >= MAX_PENDING) {
                fail('Trop de demandes en attente sur cet appareil.', 429);
            }
            $clean = [];
            $total = 0;
            $seen = [];
            foreach ($items as $it) {
                $p = is_array($it) ? clean_relpath((string) ($it['path'] ?? '')) : null;
                $size = $it['size'] ?? null;
                if ($p === null || !is_int($size) || $size < 0 || $size > (1 << 50)) {
                    fail('Nom ou taille de fichier invalide.');
                }
                if (isset($seen[$p])) {
                    continue;
                }
                $seen[$p] = true;
                $isDir = !empty($it['dir']);
                $clean[] = ['path' => $p, 'size' => $isDir ? 0 : $size, 'dir' => $isDir];
                $total += $isDir ? 0 : $size;
            }
            $chunk = (int) ($in['chunk'] ?? (8 << 20));
            $chunk = max(MIN_CHUNK, min(MAX_CHUNK, $chunk));
            $from = is_array($in['from'] ?? null) ? $in['from'] : [];
            $offer = [
                'id' => bin2hex(random_bytes(8)), 'key' => bin2hex(random_bytes(24)),
                'from' => [
                    'id' => valid_id((string) ($from['id'] ?? '')) ? $from['id'] : null,
                    'name' => clean_label((string) ($from['name'] ?? 'Appareil inconnu')),
                    'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
                ],
                'items' => $clean, 'total' => $total, 'chunk' => $chunk, 'status' => 'pending',
                'created' => time(), 'updated' => time(), 'dir' => $s['dir'], 'done' => [], 'names' => [],
            ];
            write_json(offer_file($offer['id']), $offer);
            out(['id' => $offer['id'], 'key' => $offer['key'], 'chunk' => $chunk]);

        case 'GET /p/status':
            $o = peer_offer();
            if ($o['status'] === 'pending' && time() - $o['created'] >= OFFER_TTL) {
                with_offer($o['id'], function (array &$x) { $x['status'] = 'expired'; });
                $o['status'] = 'expired';
            }
            $res = ['status' => $o['status']];
            if (q('have') === '1' && $o['status'] === 'accepted') {
                $res['have'] = [];
                foreach ($o['items'] as $f => $it) {
                    $res['have'][$f] = !empty($o['done'][$f]) ? 'done' : received_chunks($o, $f);
                }
            }
            out($res);

        case 'POST /p/chunk':
            $o = peer_offer();
            if ($o['status'] !== 'accepted') {
                fail('Transfert ' . $o['status'] . '.', 410);
            }
            $f = q('f');
            $c = q('c');
            if (!is_digits($f) || !is_digits($c) || !isset($o['items'][(int) $f]) || !empty($o['items'][(int) $f]['dir'])) {
                fail('Bloc invalide.');
            }
            [$f, $c] = [(int) $f, (int) $c];
            $size = $o['items'][$f]['size'];
            $n = chunk_count($size, $o['chunk']);
            if ($c >= $n) {
                fail('Bloc invalide.');
            }
            if (!empty($o['done'][$f])) {
                out(['ok' => true]);
            }
            $expected = $c === $n - 1 ? $size - $c * $o['chunk'] : $o['chunk'];
            $data = file_get_contents('php://input', false, null, 0, $expected + 1);
            if ($data === false || strlen($data) !== $expected) {
                fail('Bloc incomplet (' . strlen((string) $data) . " / $expected octets).", 422);
            }
            $dir = parts_dir($o);
            $fh = @fopen($dir . DIRECTORY_SEPARATOR . "f$f.part", 'c+b');
            if (!$fh) {
                fail('Écriture impossible dans le dossier de réception.', 500);
            }
            fseek($fh, $c * $o['chunk']);
            $written = fwrite($fh, $data);
            fflush($fh);
            fclose($fh);
            if ($written !== $expected) {
                fail('Disque plein ?', 507);
            }
            file_put_contents($dir . DIRECTORY_SEPARATOR . "f$f.idx", "$c\n", FILE_APPEND | LOCK_EX);
            out(['ok' => true]);

        case 'POST /p/finish':
            $o = peer_offer();
            $f = q('f');
            if (!is_digits($f) || !isset($o['items'][(int) $f])) {
                fail('Fichier invalide.');
            }
            $f = (int) $f;
            $res = with_offer($o['id'], function (array &$o) use ($f) {
                if ($o['status'] !== 'accepted') {
                    return ['error' => 'Transfert ' . $o['status'] . '.', 'status' => 410];
                }
                if (!empty($o['done'][$f])) {
                    return ['ok' => true, 'name' => $o['names'][$f] ?? ''];
                }
                $it = $o['items'][$f];
                $target = $o['dir'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $it['path']);
                if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                    return ['error' => 'Création du dossier impossible.', 'status' => 500];
                }
                if ($it['dir']) {
                    if (!is_dir($target)) {
                        @mkdir($target, 0755, true);
                    }
                    $final = $target;
                } else {
                    $part = parts_dir($o) . DIRECTORY_SEPARATOR . "f$f.part";
                    if ($it['size'] === 0) {
                        touch($part);
                    }
                    $n = chunk_count($it['size'], $o['chunk']);
                    clearstatcache(true, $part);
                    if (count(received_chunks($o, $f)) !== $n || @filesize($part) !== $it['size']) {
                        return ['error' => 'Fichier incomplet.', 'status' => 409];
                    }
                    $final = free_path($target);
                    if (!@rename($part, $final)) {
                        return ['error' => 'Impossible de placer le fichier reçu.', 'status' => 500];
                    }
                    @unlink(parts_dir($o) . DIRECTORY_SEPARATOR . "f$f.idx");
                }
                $o['done'][$f] = true;
                $o['names'][$f] = substr($final, strlen($o['dir']) + 1);
                $o['updated'] = time();
                if (count(array_filter($o['done'])) === count($o['items'])) {
                    $o['status'] = 'done';
                    cleanup_parts($o);
                }
                return ['ok' => true, 'name' => $o['names'][$f]];
            });
            if ($res === null) {
                fail('Transfert inconnu.', 404);
            }
            isset($res['error']) ? fail($res['error'], $res['status']) : out($res);

        case 'POST /p/cancel':
            $o = peer_offer();
            with_offer($o['id'], function (array &$o) {
                if (in_array($o['status'], ['pending', 'accepted'], true)) {
                    $o['status'] = 'cancelled';
                    $o['updated'] = time();
                    cleanup_parts($o);
                }
            });
            out(['ok' => true]);
    }
    fail('Route inconnue.', 404);
}

// ----------------------------------------------------------------------- interface locale
if ($path === '/' && $method === 'GET') {
    if (!is_loopback()) {
        header('Content-Type: text/plain; charset=utf-8');
        echo "AeroFTP fonctionne sur cet appareil.\nOuvrez AeroFTP sur votre propre PC pour lui envoyer des fichiers.\n";
        exit;
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; connect-src *; img-src 'self' data:; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
    $token = local_token();
    require dirname(__DIR__) . '/src/page.php';
    exit;
}

if (str_starts_with($path, '/api/')) {
    require_local();
    if (str_starts_with($path, '/api/ftp/')) {
        require dirname(__DIR__) . '/src/ftp/api.php'; // client FTP ; répond et termine toujours
    }
    $s = settings();
    $id = static function (): string {
        $v = body_json()['id'] ?? '';
        return is_string($v) ? $v : '';
    };

    switch ("$method $path") {
        case 'GET /api/state':
            $peers = array_values(array_filter(read_json(cfg()['data'] . '/peers.json'), fn($p) => time() - ($p['seen'] ?? 0) < 8));
            $offers = [];
            foreach (glob(cfg()['data'] . '/offers/*.json') ?: [] as $file) {
                $o = read_json($file, null);
                if (!is_array($o)) {
                    continue;
                }
                if ($o['status'] === 'pending' && time() - $o['created'] >= OFFER_TTL) {
                    $o['status'] = 'expired';
                }
                $files = array_values(array_filter($o['items'], fn($i) => !$i['dir']));
                $offers[] = [
                    'id' => $o['id'], 'from' => $o['from'], 'status' => $o['status'], 'total' => $o['total'],
                    'count' => count($files), 'received' => received_bytes($o), 'created' => $o['created'],
                    'updated' => $o['updated'] ?? $o['created'], 'dir' => $o['dir'],
                    'names' => array_slice(array_map(fn($i) => $i['path'], $files ?: $o['items']), 0, 4),
                    'ttl' => max(0, OFFER_TTL - (time() - $o['created'])),
                ];
            }
            usort($offers, fn($a, $b) => $b['created'] <=> $a['created']);
            $alive = @filemtime(cfg()['data'] . '/discovery.alive');
            out([
                'self' => [
                    'id' => $s['id'], 'name' => $s['name'], 'dir' => $s['dir'], 'port' => cfg()['port'],
                    'ips' => array_values(array_unique(array_column(local_networks(), 'ip'))),
                    'discovery' => $alive !== false && time() - $alive < 8,
                ],
                'peers' => $peers,
                'offers' => array_slice($offers, 0, 100),
            ]);

        case 'POST /api/accept':
            $res = with_offer($id(), function (array &$o) {
                if ($o['status'] !== 'pending' || time() - $o['created'] >= OFFER_TTL) {
                    return 'Cette demande n\'est plus valable.';
                }
                if (!is_dir($o['dir']) && !@mkdir($o['dir'], 0755, true) && !is_dir($o['dir'])) {
                    return 'Dossier de réception inaccessible : ' . $o['dir'];
                }
                $free = @disk_free_space($o['dir']);
                if ($free !== false && $free < $o['total'] + (64 << 20)) {
                    return 'Espace disque insuffisant.';
                }
                if (!@mkdir(parts_dir($o), 0755, true) && !is_dir(parts_dir($o))) {
                    return 'Écriture impossible dans ' . $o['dir'];
                }
                $o['status'] = 'accepted';
                $o['updated'] = time();
                return null;
            });
            is_string($res) ? fail($res, 409) : out(['ok' => true]);

        case 'POST /api/refuse':
        case 'POST /api/cancel':
            with_offer($id(), function (array &$o) use ($path) {
                $from = $path === '/api/refuse' ? ['pending'] : ['pending', 'accepted'];
                if (in_array($o['status'], $from, true)) {
                    $o['status'] = $path === '/api/refuse' ? 'refused' : 'cancelled';
                    $o['updated'] = time();
                    cleanup_parts($o);
                }
            });
            out(['ok' => true]);

        case 'POST /api/dismiss':
            $o = load_offer($id());
            if ($o && !in_array($o['status'], ['pending', 'accepted'], true)) {
                @unlink(offer_file($o['id']));
                @unlink(offer_file($o['id']) . '.lock');
            }
            out(['ok' => true]);

        case 'POST /api/settings':
            $in = body_json();
            if (isset($in['name'])) {
                $s['name'] = clean_label((string) $in['name']);
            }
            if (isset($in['dir'])) {
                $dir = rtrim(trim((string) $in['dir']), '/\\');
                $abs = preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $dir) === 1;
                if (!$abs || preg_match('/[\x00-\x1F]/', $dir)) {
                    fail('Indiquez un chemin complet (ex. C:\\Users\\moi\\Downloads\\AeroFTP).');
                }
                if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    fail('Impossible de créer ce dossier.');
                }
                if (!is_writable($dir)) {
                    fail('Ce dossier n\'est pas accessible en écriture.');
                }
                $s['dir'] = $dir;
            }
            save_settings($s);
            out(['ok' => true]);
    }
    fail('Route inconnue.', 404);
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Introuvable.\n";
