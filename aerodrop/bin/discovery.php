<?php
/**
 * AeroDrop — découverte automatique des appareils (UDP, réseau local).
 *
 * Toutes les 2 secondes, annonce cet appareil sur l'adresse de diffusion de chaque réseau
 * (câble RJ45, hotspot, Wi-Fi) et écoute les annonces des autres. La liste est écrite dans
 * data/peers.json, lue par l'interface. Aucun accès à Internet.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/src/lib.php';

$cfg = cfg();
$ctx = stream_context_create(['socket' => ['so_broadcast' => true, 'so_reuseport' => true]]);
$sock = @stream_socket_server("udp://0.0.0.0:{$cfg['udp']}", $errno, $errstr, STREAM_SERVER_BIND, $ctx);
if (!$sock) {
    fwrite(STDERR, "AeroDrop : découverte impossible sur le port UDP {$cfg['udp']} ($errstr).\n");
    exit(1);
}

$peersFile = $cfg['data'] . '/peers.json';
$aliveFile = $cfg['data'] . '/discovery.alive';
$peers = [];
$settings = settings();
$lastBeacon = 0.0;
$lastSettings = time();

$beacon = static function () use (&$settings, $cfg): string {
    return json_encode([
        'app' => 'aerodrop', 'v' => AERODROP_VERSION, 'id' => $settings['id'],
        'name' => $settings['name'], 'port' => $cfg['port'], 'os' => PHP_OS_FAMILY,
    ], JSON_UNESCAPED_UNICODE);
};

$save = static function () use (&$peers, $peersFile): void {
    $now = time();
    $peers = array_filter($peers, fn($p) => $now - $p['seen'] < 30);
    write_json($peersFile, array_values($peers));
};

while (true) {
    $now = microtime(true);
    if ($now - $lastBeacon >= 2.0) {
        $lastBeacon = $now;
        if (time() - $lastSettings >= 5) {
            $settings = settings();
            $lastSettings = time();
        }
        $msg = $beacon();
        $targets = ['255.255.255.255' => true];
        foreach (local_networks() as $n) {
            if ($n['broadcast']) {
                $targets[$n['broadcast']] = true;
            }
        }
        foreach (array_keys($targets) as $t) {
            @stream_socket_sendto($sock, $msg, 0, "$t:{$cfg['udp']}");
        }
        @touch($aliveFile);
        $save();
    }

    $r = [$sock];
    $w = $e = null;
    if (@stream_select($r, $w, $e, 0, 500_000) < 1) {
        continue;
    }
    $data = @stream_socket_recvfrom($sock, 2048, 0, $from);
    if (!$data || !$from) {
        continue;
    }
    $m = json_decode($data, true);
    if (!is_array($m) || ($m['app'] ?? '') !== 'aerodrop' || !valid_id((string) ($m['id'] ?? ''))
        || $m['id'] === $settings['id']) {
        continue;
    }
    $ip = substr($from, 0, (int) strrpos($from, ':'));
    $port = (int) ($m['port'] ?? 0);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $port < 1 || $port > 65535) {
        continue;
    }
    $isNew = !isset($peers[$m['id']]) || time() - $peers[$m['id']]['seen'] > 5;
    $peers[$m['id']] = [
        'id' => $m['id'], 'name' => clean_label((string) ($m['name'] ?? 'PC')), 'ip' => $ip,
        'port' => $port, 'os' => clean_label((string) ($m['os'] ?? ''), 16), 'seen' => time(),
    ];
    if ($isNew) {
        // Réponse directe : l'autre appareil nous voit tout de suite.
        @stream_socket_sendto($sock, $beacon(), 0, "$ip:{$cfg['udp']}");
        $save();
    }
}
