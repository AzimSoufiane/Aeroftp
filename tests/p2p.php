<?php
/**
 * Transfert PC à PC de bout en bout (phase 1) : un vrai serveur AeroFTP, démarré sans aucune
 * extension (php -n), reçoit une offre, des blocs en parallèle et dans le désordre, puis les fichiers finis.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

const BLOC = 1 << 20;
$racine = dirname(__DIR__) . '/aeroftp';
$tmp = dossier_temp();
$port = port_libre();
mkdir("$tmp/accueil/Downloads", 0700, true);
$env = ['AEROFTP_PORT' => (string) $port, 'AEROFTP_DATA' => "$tmp/data", 'HOME' => "$tmp/accueil", 'USERPROFILE' => "$tmp/accueil"];
$cmd = [PHP_BINARY, '-n', '-d', 'post_max_size=64M', '-d', 'enable_post_data_reading=0', '-d', 'memory_limit=512M',
    '-d', 'max_execution_time=0', '-d', 'display_errors=0', '-S', "127.0.0.1:$port", '-t', "$racine/public", "$racine/public/index.php"];
$serveur = demarre($cmd, $env, "$tmp/serveur.log");
attend_port($port);

/** @return array{0:int,1:array|string,2:string} [statut HTTP, réponse décodée, corps brut] */
function http(string $methode, string $chemin, ?string $corps = null, array $entetes = []): array
{
    global $port;
    $ctx = stream_context_create(['http' => [
        'method' => $methode, 'content' => $corps ?? '', 'ignore_errors' => true, 'timeout' => 20,
        'header' => array_merge(['Host: ' . "127.0.0.1:$port", 'Content-Type: application/octet-stream'], $entetes),
    ]]);
    $fh = fopen("http://127.0.0.1:$port$chemin", 'rb', false, $ctx);
    $brut = (string) stream_get_contents($fh);
    preg_match('#^HTTP/\S+ (\d+)#', stream_get_meta_data($fh)['wrapper_data'][0], $m);
    fclose($fh);
    return [(int) $m[1], json_decode($brut, true) ?? $brut, $brut];
}

/** Envoie plusieurs blocs simultanément ; retourne les statuts HTTP. */
function blocs(array $liste, array $offre): array
{
    global $port;
    $socks = [];
    foreach ($liste as [$f, $c, $data]) {
        $s = stream_socket_client("tcp://127.0.0.1:$port", $no, $err, 5);
        stream_set_timeout($s, 20);
        fwrite($s, "POST /p/chunk?id={$offre['id']}&key={$offre['key']}&f=$f&c=$c HTTP/1.1\r\nHost: 127.0.0.1:$port\r\n"
            . 'Content-Length: ' . strlen($data) . "\r\nConnection: close\r\n\r\n");
        $socks[] = [$s, $data];
    }
    $out = [];
    foreach ($socks as [$s, $data]) {
        for ($i = 0, $n = strlen($data); $i < $n;) {
            $i += fwrite($s, substr($data, $i, 262144));
        }
    }
    foreach ($socks as [$s]) {
        $out[] = (int) substr((string) fgets($s), 9, 3);
        fclose($s);
    }
    return $out;
}

$gros = random_bytes(3 * BLOC + 12345);
$fichiers = [
    ['path' => 'dossier/été à la mer/gros.bin', 'data' => $gros],
    ['path' => 'dossier/vide.txt', 'data' => ''],
    ['path' => 'note.txt', 'data' => "bonjour\n"],
];
$jeton = '';
$offre = [];
$recus = "$tmp/accueil/Downloads/AeroFTP";
$proposer = static fn(array $items) => http('POST', '/p/offer', json_encode(['from' => ['name' => 'PC-A'], 'chunk' => BLOC, 'items' => $items]));
$items = array_map(fn($f) => ['path' => $f['path'], 'size' => strlen($f['data'])], $fichiers);

echo "PC à PC (serveur sans extension)\n";
test('la page locale contient le jeton', function () use (&$jeton) {
    [$st, , $brut] = http('GET', '/');
    egal(200, $st);
    egal(1, preg_match('/name="aeroftp-token" content="([0-9a-f]{64})"/', $brut, $m));
    $jeton = $m[1];
});
test('/api/state exige le jeton', function () use (&$jeton) {
    egal(403, http('GET', '/api/state')[0]);
    [$st, $etat] = http('GET', '/api/state', null, ["X-AeroFTP-Token: $jeton"]);
    egal(200, $st);
    egal(['self', 'peers', 'offers'], array_keys($etat));
});
test('un chemin « .. » est refusé', fn() => egal(400, $proposer([['path' => '../../evil', 'size' => 1]])[0]));
test('rien n\'est écrit avant l\'acceptation', function () use (&$offre, $proposer, $items, $gros, $recus) {
    [$st, $offre] = $proposer($items);
    egal(200, $st);
    egal([410], blocs([[0, 0, substr($gros, 0, BLOC)]], $offre));
    egal(false, is_dir($recus));
});
test('acceptation puis blocs parallèles dans le désordre', function () use (&$offre, &$jeton, $gros, $fichiers) {
    egal(200, http('POST', '/api/accept', json_encode(['id' => $offre['id']]), ["X-AeroFTP-Token: $jeton"])[0]);
    $b = fn(int $c) => [0, $c, substr($gros, $c * BLOC, BLOC)];
    egal([200, 200], blocs([$b(3), $b(0)], $offre));
    egal(409, http('POST', "/p/finish?id={$offre['id']}&key={$offre['key']}&f=0")[0], 'fichier incomplet');
    egal([200, 200, 200], blocs([$b(2), [2, 0, $fichiers[2]['data']], $b(1)], $offre));
});
test('mauvaise clé refusée', fn() => egal(404, http('POST', "/p/finish?id={$offre['id']}&key=" . str_repeat('0', 48) . '&f=0')[0]));
test('fichiers reçus identiques (SHA-256), accents et fichier vide compris', function () use (&$offre, $fichiers, $recus) {
    foreach ($fichiers as $i => $f) {
        egal(200, http('POST', "/p/finish?id={$offre['id']}&key={$offre['key']}&f=$i")[0]);
        egal(hash('sha256', $f['data']), hash_file('sha256', "$recus/{$f['path']}"), $f['path']);
    }
    egal('done', http('GET', "/p/status?id={$offre['id']}&key={$offre['key']}")[1]['status']);
    egal(false, is_dir("$recus/.aeroftp-parts"));
});
test('refus par le destinataire', function () use ($proposer, $items, &$jeton) {
    [, $o] = $proposer($items);
    http('POST', '/api/refuse', json_encode(['id' => $o['id']]), ["X-AeroFTP-Token: $jeton"]);
    egal('refused', http('GET', "/p/status?id={$o['id']}&key={$o['key']}")[1]['status']);
});
test('aucune erreur PHP côté serveur', fn() => egal(0, preg_match('/PHP (Warning|Fatal|Deprecated|Notice)/', (string) file_get_contents("$tmp/serveur.log"))));
bilan();
