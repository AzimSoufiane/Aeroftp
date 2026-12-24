<?php
/** API du client FTP : le vrai serveur HTTP (une requête à la fois, comme sous Windows) et le vrai service. */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/serveurs.php';

$d = dossier_temp();
$app = dirname(__DIR__) . '/aeroftp';
$pc = "$d/pc";
mkdir("$pc/Downloads", 0755, true);
$port = port_libre();
$options = ['-d', 'post_max_size=64M', '-d', 'enable_post_data_reading=0', '-d', 'memory_limit=512M', '-d', 'max_execution_time=0', '-d', 'display_errors=0'];
$env = ['AEROFTP_DATA' => "$d/data", 'HOME' => $pc, 'USERPROFILE' => $pc];

/** @return array{0:int, 1:array} */
function http(int $port, string $methode, string $chemin, ?array $corps = null, ?string $jeton = null, ?string $hote = null): array
{
    $ctx = stream_context_create(['http' => ['method' => $methode, 'content' => $corps === null ? '' : json_encode($corps), 'ignore_errors' => true, 'timeout' => 20,
        'header' => array_merge(['Host: ' . ($hote ?? "localhost:$port"), 'Content-Type: application/json'], $jeton ? ["X-AeroFTP-Token: $jeton"] : [])]]);
    $h = fopen("http://127.0.0.1:$port$chemin", 'rb', false, $ctx);
    $brut = (string) stream_get_contents($h);
    preg_match('#^HTTP/\S+ (\d+)#', stream_get_meta_data($h)['wrapper_data'][0], $m);
    $GLOBALS['brut'] = $brut;
    $GLOBALS['tout'] = ($GLOBALS['tout'] ?? '') . $brut;
    return [(int) $m[1], json_decode($brut, true) ?? []];
}

$jetonDe = function (int $port): string {
    http($port, 'GET', '/');
    preg_match('/name="aeroftp-token" content="([0-9a-f]{64})"/', $GLOBALS['brut'], $m);
    return $m[1];
};

echo "Sans les extensions\n";
$nu = port_libre();
demarre([PHP_BINARY, '-n', ...$options, '-S', "127.0.0.1:$nu", '-t', "$app/public", "$app/public/index.php"], ['AEROFTP_PORT' => (string) $nu, 'AEROFTP_DATA' => "$d/data-nu"] + $env, "$d/nu.log");
attend_port($nu);
test('message clair dans l\'onglet FTP seulement, PC à PC intact', function () use ($nu, $jetonDe) {
    $j = $jetonDe($nu);
    [$st, $r] = http($nu, 'GET', '/api/ftp/state', null, $j);
    egal([200, false, true], [$st, $r['available'], str_contains(implode($r['missing']), '« curl »')]);
    egal(503, http($nu, 'POST', '/api/ftp/site', [], $j)[0]);
    egal([200, 200], [http($nu, 'GET', '/api/state', null, $j)[0], http($nu, 'GET', '/p/hello')[0]]);
});

if (!function_exists('posix_getuid') || !trouve('proftpd')) {
    test('suite', fn() => throw new TestIgnore('nécessite Linux et : sudo apt install proftpd-core proftpd-mod-crypto openssh-client'));
    bilan();
}
certificats($d);
$pro = proftpd($d);
[$srv, $ports] = [$pro['racine'], $pro['ports']];
$php = php_minimal("$d/ca.crt");
$env['PHP_CLI_SERVER_WORKERS'] = ''; // une seule requête à la fois
demarre([...$php, ...$options, '-S', "127.0.0.1:$port", '-t', "$app/public", "$app/public/index.php"], ['AEROFTP_PORT' => (string) $port] + $env, "$d/serveur.log");
attend_port($port);
$jeton = $jetonDe($port);
$api = fn(string $m, string $route, ?array $corps = null) => http($port, $m, "/api/ftp/$route", $corps, $jeton);
$bon = function (array $r): array {
    egal(200, $r[0], json_encode($r[1], JSON_UNESCAPED_UNICODE));
    return $r[1];
};
$attend = function (callable $fn, string $quoi, float $max = 20) {
    $fin = microtime(true) + $max;
    while (microtime(true) < $fin) {
        if ($r = $fn()) {
            return $r;
        }
        usleep(50_000);
    }
    throw new RuntimeException("délai dépassé : $quoi");
};
$demande = function (string $action, array $args) use ($api, $bon, $attend): array {
    $id = $bon($api('POST', 'job', ['action' => $action] + $args))['id'];
    return ['id' => $id] + $attend(fn() => in_array(($j = $bon($api('GET', "job?id=$id")))['state'], ['done', 'failed'], true) ? $j : null, $action);
};

echo "Accès\n";
$routes = [['GET', 'state'], ['POST', 'site'], ['POST', 'site/delete'], ['POST', 'site/approve'], ['POST', 'job'], ['GET', 'job?id=x'], ['GET', 'local'],
    ['POST', 'local/mkdir'], ['POST', 'local/rename'], ['POST', 'transfers'], ['POST', 'settings']];
test('toutes les routes : refusées sans jeton, avec un faux jeton, ou depuis un autre nom d\'hôte', function () use ($routes, $port, $jeton) {
    foreach ($routes as [$m, $r]) {
        egal([403, 403, 403], [http($port, $m, "/api/ftp/$r")[0], http($port, $m, "/api/ftp/$r", null, str_repeat('0', 64))[0],
            http($port, $m, "/api/ftp/$r", null, $jeton, 'pirate.example')[0]], $r);
    }
});
test('rien sous /p/*, même avec le jeton', function () use ($routes, $port, $jeton) {
    foreach ($routes as [$m, $r]) {
        egal([404, 404], [http($port, $m, "/p/ftp/$r", null, $jeton)[0], http($port, $m, "/p/$r", null, $jeton)[0]], $r);
    }
    egal([404, 404], [http($port, 'GET', '/src/ftp/api.php')[0], http($port, 'GET', '/data/ftp/sites.json')[0]]);
});
test('service arrêté : signalé tout de suite', function () use ($api) {
    egal([503, false], [$api('POST', 'job', ['action' => 'test'])[0], $api('GET', 'state')[1]['running']]);
});
$service = demarre([...$php, "$app/bin/ftp-worker.php"], $env, "$d/service.out");
$attend(fn() => $api('GET', 'state')[1]['running'], 'démarrage du service');

echo "Sites\n";
$base = ['host' => 'localhost', 'username' => COMPTE, 'password' => MOT_DE_PASSE];
$sites = [];
test('ajouter, modifier sans ressaisir le mot de passe, tester (4 protocoles)', function () use ($api, $bon, $demande, $ports, $base, &$sites) {
    foreach (['ftp', 'ftps', 'ftps_implicit', 'sftp'] as $p) {
        $s = $bon($api('POST', 'site', ['name' => $p, 'protocol' => $p, 'port' => $ports[$p]] + $base))['site'];
        $sites[$p] = $s['id'];
        egal([true, $p !== 'ftp', false], [$s['has_password'], $s['encrypted'], isset($s['secret'])]);
    }
    $bon($api('POST', 'site', ['id' => $sites['ftp'], 'name' => 'Mon serveur é', 'password' => '']));
    foreach (['ftp', 'ftps', 'ftps_implicit'] as $p) {
        egal('done', $demande('test', ['site' => $sites[$p]])['state']);
    }
    egal('Mon serveur é', array_column($bon($api('GET', 'state'))['sites'], 'name', 'id')[$sites['ftp']]);
});
test('saisie invalide ou site inconnu : message clair', function () use ($api, $base) {
    egal(400, $api('POST', 'site', ['host' => "a\r\nb", 'protocol' => 'ftp'] + $base)[0]);
    egal(404, $api('POST', 'site', ['id' => str_repeat('0', 16)] + $base)[0]);
    egal(400, $api('POST', 'job', ['action' => 'formater'])[0]);
});
test('SFTP : approbation obligatoire, de la clé réellement vue', function () use ($api, $bon, $demande, $ports, $d, &$sites) {
    $id = $sites['sftp'];
    egal('host_key_unknown', $demande('test', ['site' => $id])['kind']);
    $j = $demande('host_key', ['site' => $id]);
    $attendu = explode(' ', (string) exec('ssh-keygen -lf ' . escapeshellarg("$d/cle1.pub")))[1];
    egal([$attendu, null], [$j['result']['fingerprint'], $j['result']['known']]);
    egal(409, $api('POST', 'site/approve', ['id' => $id, 'job' => $demande('test', ['site' => $sites['ftp']])['id']])[0]);
    egal($attendu, $bon($api('POST', 'site/approve', ['id' => $id, 'job' => $j['id']]))['site']['fingerprint']);
    egal('done', $demande('test', ['site' => $id])['state']);
});
test('SFTP : clé changée, bloquée jusqu\'au remplacement explicite', function () use ($api, $bon, $demande, $attend, $ports, $d, &$sites) {
    // Même site et même port, autre clé : le serveur est remplacé derrière un relais.
    $relais = port_libre();
    $lance = fn(int $vers) => demarre([PHP_BINARY, '-n', '-r', '$s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]); $p = [];
        while (true) { $r = array_merge([$s], array_column($p, 0)); $w = $e = null; stream_select($r, $w, $e, 5);
            foreach ($r as $x) { if ($x === $s) { $a = stream_socket_accept($s); $b = stream_socket_client("tcp://127.0.0.1:" . $argv[2]); $p[(int) $a] = [$a, $b]; $p[(int) $b] = [$b, $a]; continue; }
                if (!isset($p[(int) $x])) continue; $o = $p[(int) $x][1]; $t = fread($x, 65536); if ($t === "" || $t === false) { unset($p[(int) $x], $p[(int) $o]); fclose($x); fclose($o); } else fwrite($o, $t); } }',
        '--', (string) $relais, (string) $vers]);
    $un = $lance($ports['sftp']);
    attend_port($relais);
    $s = $bon($api('POST', 'site', ['name' => 'relais', 'protocol' => 'sftp', 'host' => 'localhost', 'port' => $relais, 'username' => COMPTE, 'password' => MOT_DE_PASSE]))['site']['id'];
    $bon($api('POST', 'site/approve', ['id' => $s, 'job' => $demande('host_key', ['site' => $s])['id']]));
    egal('done', $demande('test', ['site' => $s])['state']);
    arrete($un);
    $deux = $lance($ports['sftp_cle2']);
    attend_port($relais);
    $r = $demande('test', ['site' => $s]);
    $r['kind'] === 'network' && $r = $demande('test', ['site' => $s]); // l'ancienne connexion, coupée
    egal('host_key', $r['kind'], (string) $r['error']);
    $j = $demande('host_key', ['site' => $s]);
    egal(true, $j['result']['known'] !== null && $j['result']['known'] !== $j['result']['fingerprint']);
    egal(409, $api('POST', 'site/approve', ['id' => $s, 'job' => $j['id']])[0]);
    $bon($api('POST', 'site/approve', ['id' => $s, 'job' => $j['id'], 'replace' => true]));
    egal('done', $demande('test', ['site' => $s])['state']);
    $bon($api('POST', 'site/delete', ['id' => $s]));
});

echo "Panneau local\n";
test('lister, créer, renommer, supprimer', function () use ($api, $bon, $demande, $pc) {
    $bon($api('POST', 'local/mkdir', ['path' => '/', 'name' => 'été']));
    egal(409, $api('POST', 'local/mkdir', ['path' => '/', 'name' => 'été'])[0]);
    file_put_contents("$pc/été/a.txt", 'abc');
    egal([['a.txt', 3, false]], array_map(fn($e) => [$e['name'], $e['size'], $e['is_dir']], $bon($api('GET', 'local?path=' . rawurlencode('/été')))['entries']));
    $bon($api('POST', 'local/rename', ['path' => '/été/a.txt', 'name' => 'b.txt']));
    file_put_contents("$pc/été/c.txt", '');
    egal(409, $api('POST', 'local/rename', ['path' => '/été/b.txt', 'name' => 'c.txt'])[0]);
    egal(3, $demande('local_delete', ['paths' => ['/été']])['result']['deleted']);
    egal(false, file_exists("$pc/été"));
});
test('impossible de sortir du dossier choisi', function () use ($api, $demande, $pc, $d) {
    mkdir("$d/dehors");
    file_put_contents("$d/dehors/precieux", 'x');
    symlink("$d/dehors", "$pc/lien");
    egal([400, 400, 403], [$api('GET', 'local?path=/../dehors')[0], $api('GET', 'local?path=' . rawurlencode('..\\dehors'))[0], $api('GET', 'local?path=/lien')[0]]);
    egal(403, $api('POST', 'local/rename', ['path' => '/lien/precieux', 'name' => 'x'])[0]);
    egal([400, 400], [$api('POST', 'local/mkdir', ['path' => '/', 'name' => '../x'])[0], $api('POST', 'local/rename', ['path' => '/', 'name' => 'x'])[0]]);
    foreach (['/', '/../dehors', '/lien/precieux'] as $p) {
        egal('input', $demande('local_delete', ['paths' => [$p]])['kind'], $p);
    }
    egal('done', $demande('local_delete', ['paths' => ['/lien']])['state'], 'le lien lui-même se supprime');
    egal([false, true], [is_link("$pc/lien"), is_file("$d/dehors/precieux")]);
});
test('réglages : dossier racine et nombre de transferts', function () use ($api, $bon, $pc) {
    egal([400, 400, 400, 400], [$api('POST', 'settings', ['workers' => 9])[0], $api('POST', 'settings', ['workers' => '3'])[0], $api('POST', 'settings', ['root' => 'relatif'])[0], $api('POST', 'settings', ['root' => '/nexiste/pas'])[0]]);
    $bon($api('POST', 'settings', ['workers' => 3, 'root' => "$pc/Downloads"]));
    egal([3, realpath("$pc/Downloads")], [($e = $bon($api('GET', 'state')))['workers'], $e['root']]);
    $bon($api('POST', 'settings', ['root' => $pc]));
    egal(3, $bon($api('GET', 'state'))['workers']);
});

echo "Transferts\n";
$finis = function () use ($api, $bon, $attend): array {
    $e = $attend(fn() => ($e = $bon($api('GET', 'state')))['counts']['attente'] + $e['counts']['encours'] === 0 ? $e : null, 'fin des transferts', 30);
    return $e['transfers'];
};
test('envoi et téléchargement d\'un dossier, par protocole : SHA-256 identiques', function () use ($demande, $finis, $pc, $srv, &$sites) {
    mkdir("$pc/dossier é/vide", 0755, true);
    file_put_contents("$pc/dossier é/gros.bin", random_bytes(4_000_000));
    file_put_contents("$pc/dossier é/rien", '');
    foreach ($sites as $p => $id) {
        egal('done', $demande('mkdir', ['site' => $id, 'path' => '/', 'name' => $p])['state']);
        egal(2, $demande('upload', ['site' => $id, 'paths' => ['/dossier é'], 'to' => "/$p", 'policy' => 'overwrite'])['result']['files']);
        egal(['done'], array_values(array_unique(array_column($finis(), 'state'))));
        mkdir("$pc/$p");
        egal(2, $demande('download', ['site' => $id, 'paths' => ["/$p/dossier é"], 'to' => "/$p", 'policy' => 'overwrite'])['result']['files']);
        egal(['done'], array_values(array_unique(array_column($finis(), 'state'))));
        $sha = hash_file('sha256', "$pc/dossier é/gros.bin");
        egal([$sha, $sha, 0, true], [hash_file('sha256', "$srv/$p/dossier é/gros.bin"), hash_file('sha256', "$pc/$p/dossier é/gros.bin"), filesize("$pc/$p/dossier é/rien"), is_dir("$pc/$p/dossier é/vide")]);
    }
});
test('avancement, débit, annulation, relance, retrait', function () use ($api, $bon, $demande, $attend, $finis, $ports, $base, $pc, $srv) {
    $lent = $bon($api('POST', 'site', ['name' => 'lent', 'protocol' => 'ftp', 'port' => $ports['ftp_lent']] + $base))['site']['id'];
    file_put_contents("$pc/lent.bin", random_bytes(16_000_000));
    $demande('upload', ['site' => $lent, 'paths' => ['/lent.bin'], 'to' => '/']);
    $t = $attend(fn() => ($t = $bon($api('GET', 'state'))['transfers'][0])['state'] === 'running' && $t['done'] > 3_000_000 ? $t : null, 'avancement');
    egal([true, true, 16_000_000], [$t['rate'] > 0, $t['eta'] !== null, $t['size']]);
    egal(409, $api('POST', 'site/delete', ['id' => $lent])[0], 'site encore utilisé');
    $bon($api('POST', 'transfers', ['action' => 'cancel', 'id' => $t['id']]));
    $finis();
    egal(409, $api('POST', 'transfers', ['action' => 'cancel', 'id' => $t['id']])[0]);
    $bon($api('POST', 'transfers', ['action' => 'retry', 'id' => $t['id']]));
    $finis();
    egal(hash_file('sha256', "$pc/lent.bin"), hash_file('sha256', "$srv/lent.bin"));
    $bon($api('POST', 'transfers', ['action' => 'forget', 'id' => $t['id']]));
    egal(false, in_array($t['id'], array_column($bon($api('GET', 'state'))['transfers'], 'id'), true));
    $bon($api('POST', 'site/delete', ['id' => $lent]));
});
test('actions groupées par tranches courtes, sur 3 000 transferts', function () use ($api, $bon, $env, $app, $php, $attend, $ports, $base) {
    $s = $bon($api('POST', 'site', ['name' => 'faux', 'protocol' => 'ftp', 'port' => $ports['ftp'], 'password' => 'faux'] + $base))['site']['id'];
    $code = 'require $argv[1]; AeroFTP\Transfer::create(array_map(fn($i) => ["direction" => "get", "source" => "/n$i", "dest" => "/n$i", "size" => 1], range(1, 3000)), ["site_id" => $argv[2], "racine" => getenv("HOME"), "policy" => "skip"]);';
    proc_close(proc_open([...$php, '-r', $code, '--', "$app/src/ftp/bootstrap.php", $s], [], $x, null, $env + getenv()));
    $attend(fn() => ($e = $bon($api('GET', 'state')))['counts']['attente'] + $e['counts']['encours'] === 0, 'échecs');
    egal(true, str_contains((string) array_column($bon($api('GET', 'state'))['sites'], 'blocked', 'id')[$s], 'mot de passe refusé'));
    foreach (['retry' => 3000, 'cancel' => null, 'forget' => null] as $action => $attendu) {
        [$n, $next, $max] = [0, '', 0];
        do {
            $t = microtime(true);
            $r = $bon($api('POST', 'transfers', ['action' => $action, 'all' => true, 'after' => (string) $next]));
            $max = max($max, microtime(true) - $t);
            $n += $r['changed'];
        } while (($next = $r['next']) !== null);
        $attendu !== null && egal($attendu, $n, $action);
        egal(true, $max < 2.0, sprintf('%s : tranche de %.1f s', $action, $max));
        $action === 'retry' || $attend(fn() => ($e = $bon($api('GET', 'state')))['counts']['attente'] + $e['counts']['encours'] === 0, 'file vide');
    }
    $attend(fn() => array_sum($bon($api('GET', 'state'))['counts']) === 0, 'liste vide');
});

echo "Robustesse\n";
test('serveur FTP muet : PC à PC répond toujours aussitôt', function () use ($api, $bon, $port, $jeton, $base) {
    $muet = port_libre();
    demarre([PHP_BINARY, '-n', '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $muet . '"); while (true) { $c[] = @stream_socket_accept($s, 60); }']);
    attend_port($muet);
    $s = $bon($api('POST', 'site', ['name' => 'muet', 'protocol' => 'ftp', 'port' => $muet] + $base))['site']['id'];
    $id = $bon($api('POST', 'job', ['action' => 'list', 'site' => $s]))['id'];
    usleep(600_000);
    egal('running', $bon($api('GET', "job?id=$id"))['state']);
    $t = microtime(true);
    egal([200, 200], [http($port, 'GET', '/api/state', null, $jeton)[0], http($port, 'GET', '/p/hello')[0]]);
    egal(true, microtime(true) - $t < 0.5);
});
test('service tué : l\'interface le sait', function () use ($service, $api, $attend) {
    posix_kill(proc_get_status($service)['pid'], 9);
    $attend(fn() => !$api('GET', 'state')[1]['running'], 'arrêt vu', 5);
    // Ses workers s'arrêtent d'eux-mêmes ; attendre leur fin évite qu'ils recréent le dossier de test effacé.
    $attend(fn() => !array_filter(glob("$GLOBALS[d]/data/ftp/workers/w*.verrou"), fn($f) => flock(fopen($f, 'r'), LOCK_SH | LOCK_NB) === false), 'arrêt des workers', 10);
    usleep(300_000);
});
test('aucun mot de passe dans les réponses, les fichiers ni les journaux ; aucune erreur PHP', function () use ($d) {
    $brut = MOT_DE_PASSE;
    $json = trim(json_encode($brut, JSON_UNESCAPED_UNICODE), '"');
    egal([false, false, false], [str_contains($GLOBALS['tout'], $brut), str_contains($GLOBALS['tout'], $json), str_contains($GLOBALS['tout'], '"secret"')]);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$d/data", FilesystemIterator::SKIP_DOTS)) as $f) {
        egal(false, str_contains((string) file_get_contents((string) $f), 'p@ss'), (string) $f);
    }
    $log = file_get_contents("$d/serveur.log");
    egal([0, 0, 0], [preg_match('/PHP (Warning|Fatal|Deprecated|Notice)|AeroFTP : /', $log), substr_count($log, 'p@ss'), (int) @filesize("$d/data/ftp/workers.log")], (string) @file_get_contents("$d/data/ftp/workers.log"));
});
bilan();
