<?php
/**
 * Transferts de bout en bout : le vrai service (superviseur et workers) contre de vrais serveurs locaux,
 * avec des processus tués net et un serveur coupé en plein transfert.
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/serveurs.php';

if (($argv[1] ?? '') !== 'enfant') {
    $d = dossier_temp();
    if (!function_exists('posix_getuid') || !trouve('proftpd')) {
        echo "Transferts\n";
        test('serveurs de test', fn() => throw new TestIgnore('nécessite Linux et : sudo apt install proftpd-core proftpd-mod-crypto openssh-client'));
        bilan();
    }
    certificats($d);
    // Trois parties indépendantes, chacune avec ses serveurs et son service, lancées en même temps.
    $parties = [];
    foreach (array_slice($argv, 1) ?: ['dossiers', 'arrets', 'coupures'] as $p) { // php tests/transferts.php coupures
        mkdir("$d/$p");
        foreach (['ca', 'bon', 'autre', 'autosigne'] as $f) {
            copy("$d/$f.crt", "$d/$p/$f.crt");
            copy("$d/$f.key", "$d/$p/$f.key");
            chmod("$d/$p/$f.key", 0600);
        }
        $parties[$p] = proc_open([...php_minimal("$d/ca.crt"), '-d', 'extension=posix', __FILE__, 'enfant', "$d/$p", $p],
            [1 => ['file', "$d/$p.sortie", 'w'], 2 => ['file', "$d/$p.sortie", 'a']], $tubes);
    }
    foreach ($parties as $p => $proc) {
        proc_close($proc);
        $sortie = file_get_contents("$d/$p.sortie");
        if (preg_match('/^@@ (\d+) (\d+) (\d+)\n/m', $sortie, $m)) {
            $sortie = str_replace($m[0], '', $sortie);
        } else {
            $m = [0, 0, 1, 0];
            $sortie .= "  ✘ partie « $p » arrêtée avant la fin\n";
        }
        echo $sortie;
        $GLOBALS['resultats']['ok'] += $m[1];
        $GLOBALS['resultats']['ko'] += $m[2];
        $GLOBALS['resultats']['ignores'] += $m[3];
    }
    bilan();
}

$d = $argv[2];
$partie = $argv[3];
chmod(dirname($d), 0711); // les serveurs changent d'utilisateur
$pc = "$d/pc";
mkdir("$pc/recu", 0755, true);
putenv("AEROFTP_DATA=$d/data");
putenv("HOME=$pc");
require dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php';

use AeroFTP\Job;
use AeroFTP\JsonStore;
use AeroFTP\QueueManager;
use AeroFTP\Site;
use AeroFTP\SshKeyScanner;
use AeroFTP\Transfer;

$pro = proftpd($d);
$ports = $pro['ports'];
$srv = $pro['racine'];
$ports['sftp_lent'] = relais_lent($ports['sftp'], 4_000_000);

function site(string $protocole, int $port, array $plus = []): string
{
    $s = Site::save($plus + ['name' => "$protocole $port", 'protocol' => $protocole, 'host' => 'localhost', 'port' => $port, 'username' => COMPTE, 'password' => MOT_DE_PASSE]);
    if ($protocole === 'sftp') {
        Site::approveHostKey($s['id'], SshKeyScanner::scan('localhost', $port)['key']);
    }
    return $s['id'];
}

function jusqua(string $quoi, callable $fn, float $max = 40.0): mixed
{
    $fin = microtime(true) + $max;
    while (microtime(true) < $fin) {
        if ($r = $fn()) {
            return $r;
        }
        usleep(50_000);
    }
    throw new RuntimeException("délai dépassé : $quoi. File : " . json_encode(array_map(
        fn($t) => array_intersect_key($t, array_flip(['source', 'state', 'phase', 'done', 'size', 'attempts', 'error'])), array_slice(Transfer::overview()['items'], 0, 8)), JSON_UNESCAPED_UNICODE)
        . ' Journal : ' . substr((string) @file_get_contents(AeroFTP\dossier_ftp() . '/workers.log'), -1500));
}

/** Dépose une demande et attend sa réponse. */
function demande(string $action, string $site, array $args = []): array
{
    $id = Job::create($action, ['site' => $site] + $args);
    return jusqua("demande $action", function () use ($id) {
        $j = Job::find($id);
        return in_array($j['state'], ['done', 'failed'], true) ? $j : null;
    });
}

function reussie(array $j): array
{
    egal('done', $j['state'], (string) $j['error']);
    return $j['result'];
}

/** Identifiants des transferts créés par $fn. @return string[] */
function crees(callable $fn): array
{
    $tous = fn() => array_column(Transfer::overview(1000)['items'], 'id');
    $avant = $tous();
    $fn();
    return array_values(array_diff($tous(), $avant));
}

function etats(array $ids): array
{
    return array_map(fn($id) => Transfer::find($id)['state'], $ids);
}

/** Attend la fin et retourne les transferts. */
function finis(array $ids, float $max = 40.0): array
{
    jusqua('fin des transferts', fn() => !array_intersect(['queued', 'running', 'retrying'], etats($ids)), $max);
    return array_map(Transfer::find(...), $ids);
}

function envoie(string $site, array $paths, string $to, string $policy = 'newer'): array
{
    return crees(fn() => reussie(demande('upload', $site, ['paths' => $paths, 'to' => $to, 'policy' => $policy])));
}

function recoit(string $site, array $paths, string $to, string $policy = 'newer'): array
{
    return crees(fn() => reussie(demande('download', $site, ['paths' => $paths, 'to' => $to, 'policy' => $policy])));
}

function arbre(string $racine): array
{
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($racine, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $out[substr((string) $f, strlen($racine))] = $f->isDir() ? 'dossier' : hash_file('sha256', (string) $f);
    }
    ksort($out);
    return $out;
}

$proc = null;
$service = function () use ($d) {
    if (QueueManager::running()) {
        return $GLOBALS['proc'];
    }
    $p = demarre([...php_minimal("$d/ca.crt"), dirname(__DIR__) . '/aeroftp/bin/ftp-worker.php'], [], "$d/service.out");
    jusqua('démarrage du service', fn() => QueueManager::running());
    return $p;
};
/** PID des enfants du superviseur actuel. */
$enfants = function (string $role = ''): array {
    $token = JsonStore::read(AeroFTP\dossier_ftp('workers') . '/superviseur.json')['token'];
    exec('pgrep -f ' . escapeshellarg("[e]nfant=$role.*superviseur=$token"), $pids);
    return array_map('intval', array_diff($pids, [getmypid()]));
};
$reglages = fn(array $r) => JsonStore::update(AeroFTP\dossier_ftp() . '/reglages.json', function (array &$x) use ($r) { $x = $r + $x; });
$reglages(['workers' => 8]);
$proc = $service();

$sites = ['ftp' => site('ftp', $ports['ftp']), 'ftps' => site('ftps', $ports['ftps']),
    'ftps_implicit' => site('ftps_implicit', $ports['ftps_implicit']), 'sftp' => site('sftp', $ports['sftp'])];
$ftp = $sites['ftp'];

$lents = ['ftp' => site('ftp', $ports['ftp_lent']), 'ftps' => site('ftps', $ports['ftps_lent']),
    'ftps_implicit' => site('ftps_implicit', $ports['ftps_implicit_lent']), 'sftp' => site('sftp', $ports['sftp_lent'])];
$gros = function (string $f, int $mo = 30): string {
    $h = fopen($f, 'wb');
    for ($i = 0; $i < $mo; $i++) {
        fwrite($h, random_bytes(1_000_000));
    }
    fclose($h);
    chmod($f, 0644);
    return hash_file('sha256', $f);
};
/** Lance un envoi et un téléchargement par protocole, les 8 à la fois, et attend qu'ils soient bien avancés. */
$lance = function (string $nom) use ($lents, $gros, $pc, $srv): array {
    $attendu = [];
    $ids = [];
    foreach ($lents as $proto => $id) {
        $attendu["$srv/$nom-$proto"] = $gros("$pc/$nom-$proto");
        $attendu["$pc/recu/$nom-$proto-srv"] = $gros("$srv/$nom-$proto-srv");
    }
    @mkdir("$pc/recu");
    foreach ($lents as $proto => $id) {
        // Mis en file directement, pour que les huit démarrent ensemble.
        $ids = array_merge($ids, Transfer::create([
            ['direction' => 'put', 'source' => "/$nom-$proto", 'dest' => "/$nom-$proto", 'size' => 0],
            ['direction' => 'get', 'source' => "/$nom-$proto-srv", 'dest' => "/recu/$nom-$proto-srv", 'size' => 0],
        ], ['site_id' => $id, 'racine' => $pc, 'policy' => 'newer']));
    }
    jusqua('8 transferts bien avancés', fn() => !array_filter(array_map(Transfer::find(...), $ids), fn($t) => $t['state'] !== 'running' || $t['done'] < 4_000_000 || ($t['direction'] === 'get' && !$t['offset'])));
    return [$ids, $attendu];
};
$verifie = function (array $ids, array $attendu): void {
    foreach (finis($ids) as $t) {
        egal('done', $t['state'], $t['source'] . ' : ' . $t['error']);
        if ($t['resumed'] <= 0 || $t['resumed'] >= $t['size']) {
            throw new RuntimeException("{$t['direction']} {$t['source']} : repris à {$t['resumed']} au lieu d'un point intermédiaire");
        }
    }
    foreach ($attendu as $f => $sha) {
        egal($sha, hash_file('sha256', $f), $f);
    }
};

if ($partie === 'dossiers') {
echo "Service\n";
test('un seul service par dossier de données', function () use ($d) {
    exec(implode(' ', array_map('escapeshellarg', [...php_minimal("$d/ca.crt"), dirname(__DIR__) . '/aeroftp/bin/ftp-worker.php'])) . ' 2>&1', $out, $code);
    egal([1, true], [$code, str_contains(implode($out), 'tourne déjà')]);
});
test('8 workers de transfert et 2 pour l\'explorateur, réglables à chaud', function () use ($enfants, $reglages) {
    jusqua('10 enfants', fn() => count($enfants('transferts')) === 8 && count($enfants('explorateur')) === 2);
    $reglages(['workers' => 1]); // borné à 2
    jusqua('2 workers', fn() => count($enfants('transferts')) === 2);
    $reglages(['workers' => 8]);
    jusqua('8 workers', fn() => count($enfants('transferts')) === 8);
});

echo "Dossiers complets (accents, vides, imbriqués)\n";
mkdir("$pc/Été à Fès/sous/très profond", 0755, true);
mkdir("$pc/Été à Fès/dossier vide");
file_put_contents("$pc/Été à Fès/vide.txt", '');
file_put_contents("$pc/Été à Fès/moyen é.bin", random_bytes(3_000_000));
file_put_contents("$pc/Été à Fès/sous/très profond/note \"1\" 100%.txt", "salut\n");
for ($i = 0; $i < 25; $i++) {
    file_put_contents("$pc/Été à Fès/sous/petit $i", "n° $i");
}
symlink('/etc', "$pc/Été à Fès/lien");
foreach ($sites as $proto => $id) {
    test("aller-retour en $proto : contenu identique", function () use ($proto, $id, $pc, $srv) {
        mkdir("$srv/$proto");
        chown("$srv/$proto", fileowner($srv));
        $up = null;
        $ids = crees(function () use (&$up, $id, $proto) {
            $up = reussie(demande('upload', $id, ['paths' => ['/Été à Fès'], 'to' => "/$proto", 'policy' => 'newer']));
        });
        egal([28, 1], [$up['files'], $up['ignored']], 'le lien symbolique est signalé, pas suivi');
        foreach ($t = finis($ids) as $x) {
            egal('done', $x['state'], $x['source'] . ' : ' . $x['error']);
            egal($proto === 'sftp' ? 'size' : 'sha256', $x['verified']);
        }
        unlink("$pc/Été à Fès/lien");
        $attendu = arbre("$pc/Été à Fès");
        egal($attendu, arbre("$srv/$proto/Été à Fès"), 'sur le serveur (et aucun fichier temporaire)');
        mkdir("$pc/retour $proto");
        foreach (finis(recoit($id, ["/$proto/Été à Fès"], "/retour $proto")) as $x) {
            egal('done', $x['state'], $x['source'] . ' : ' . $x['error']);
        }
        egal($attendu, arbre("$pc/retour $proto/Été à Fès"), 'de retour sur ce PC');
        symlink('/etc', "$pc/Été à Fès/lien");
    });
}

echo "Politique de conflit\n";
foreach (['envoi', 'téléchargement'] as $sens) {
    test("$sens : écraser, ignorer, renommer, plus récent", function () use ($sens, $ftp, $pc, $srv) {
        $envoi = $sens === 'envoi';
        [$src, $dst] = $envoi ? [$pc, $srv] : [$srv, $pc];
        @mkdir($s = "$src/pol-$sens");
        @mkdir($x = "$dst/arrivee-$sens");
        chown($envoi ? $x : $s, fileowner($srv));
        $essai = function (string $policy, int $age) use ($envoi, $sens, $ftp, $s, $x, $srv): array {
            file_put_contents("$s/f.txt", "neuf $policy");
            file_put_contents("$x/f.txt", 'ancien');
            chmod("$x/f.txt", 0644);
            chown($envoi ? "$x/f.txt" : "$s/f.txt", fileowner($srv));
            touch("$x/f.txt", 1_700_000_000);
            touch("$s/f.txt", 1_700_000_000 + $age);
            $ids = $envoi ? envoie($ftp, ["/pol-$sens/f.txt"], "/arrivee-$sens", $policy) : recoit($ftp, ["/pol-$sens/f.txt"], "/arrivee-$sens", $policy);
            return [finis($ids)[0]['state'], file_get_contents("$x/f.txt")];
        };
        egal(['done', 'neuf overwrite'], $essai('overwrite', -500));
        egal(['skipped', 'ancien'], $essai('skip', 500));
        egal(['skipped', 'ancien'], $essai('newer', -500));
        egal(['skipped', 'ancien'], $essai('newer', 0));
        egal(['done', 'neuf newer'], $essai('newer', 500));
        egal(['done', 'ancien'], $essai('rename', 500));
        egal(['done', 'ancien'], $essai('rename', 500));
        $noms = array_values(array_diff(scandir($x), ['.', '..']));
        egal(['f (1).txt', 'f (2).txt', 'f.txt'], $noms);
        egal('neuf rename', file_get_contents("$x/f (2).txt"));
    });
}

echo "Erreurs définitives\n";
test('mot de passe faux, 60 fichiers en file : chacun échoue, au plus un essai par worker', function () use ($ports, $pc, $d, $ftp) {
    mkdir("$pc/soixante");
    for ($i = 0; $i < 60; $i++) {
        file_put_contents("$pc/soixante/$i", 'x');
    }
    $id = site('ftp', $ports['ftp'], ['password' => 'faux']);
    $rows = array_map(fn($i) => ['direction' => 'put', 'source' => "/soixante/$i", 'dest' => "/soixante/$i", 'size' => 1], range(0, 59));
    $refus = fn() => preg_match_all('/Login failed/i', (string) file_get_contents("$d/proftpd.log"));
    $avant = $refus();
    $t = finis(Transfer::create($rows, ['site_id' => $id, 'racine' => $pc, 'policy' => 'newer']));
    egal([['failed'], ['auth'], [0]], [array_values(array_unique(array_column($t, 'state'))), array_values(array_unique(array_column($t, 'kind'))), array_values(array_unique(array_column($t, 'attempts')))]);
    $n = $refus() - $avant;
    if ($n < 1 || $n > 8) {
        throw new RuntimeException("$n connexions refusées sur le serveur");
    }
    // Mot de passe corrigé : la relance suffit.
    Site::save(['password' => MOT_DE_PASSE], $id);
    array_map(Transfer::retry(...), array_column($t, 'id'));
    egal(['done'], array_values(array_unique(array_column(finis(array_column($t, 'id')), 'state'))));
});
test('mauvais certificat et clé d\'hôte changée : échec immédiat, message clair', function () use ($ports, $pc) {
    file_put_contents("$pc/un", 'x');
    $tls = site('ftps', $ports['tls_autosigne']);
    $ssh = site('sftp', $ports['sftp']);
    Site::approveHostKey($ssh, SshKeyScanner::scan('localhost', $ports['sftp_cle2'])['key']);
    foreach ([[$tls, 'tls', '/Certificat du serveur refusé/'], [$ssh, 'host_key', '/a changé/']] as [$id, $kind, $motif]) {
        $t = finis(Transfer::create([['direction' => 'put', 'source' => '/un', 'dest' => '/un', 'size' => 1]], ['site_id' => $id, 'racine' => $pc, 'policy' => 'newer']), 5)[0];
        egal(['failed', $kind, 0, 1], [$t['state'], $t['kind'], $t['attempts'], preg_match($motif, $t['error'])]);
    }
});

echo "Explorateur\n";
test('tester, lister, créer, renommer, supprimer un dossier plein', function () use ($ftp, $sites, $srv) {
    foreach ($sites as $id) {
        egal('/', reussie(demande('test', $id))['home']);
        reussie(demande('mkdir', $id, ['path' => '/', 'name' => 'neuf é']));
        egal(true, in_array('neuf é', array_column(reussie(demande('list', $id))['entries'], 'name'), true));
        reussie(demande('rename', $id, ['path' => '/neuf é', 'name' => 'vieux']));
        mkdir("$srv/vieux/a/b", 0755, true);
        file_put_contents("$srv/vieux/a/b/f", 'x');
        symlink('../ftp', "$srv/vieux/lien");
        exec('chown -R ' . fileowner($srv) . ' ' . escapeshellarg("$srv/vieux"));
        egal(5, reussie(demande('delete', $id, ['paths' => ['/vieux']]))['deleted']);
        egal([false, true], [file_exists("$srv/vieux"), is_dir("$srv/ftp/Été à Fès")], 'la cible du lien est intacte');
    }
    egal('input', demande('mkdir', $ftp, ['path' => '/', 'name' => "x\r\nDELE y"])['kind']);
    egal('input', demande('delete', $ftp, ['paths' => ['/../etc']])['kind']);
    egal('failed', demande('delete', $ftp, ['paths' => ['/']])['state']);
});
test('l\'explorateur répond pendant que tous les workers transfèrent', function () use ($lents, $gros, $pc, $ftp) {
    $ids = [];
    for ($i = 0; $i < 9; $i++) {
        $gros("$pc/charge$i", 12);
        $ids = [...$ids, ...envoie($lents['ftp'], ["/charge$i"], '/')];
    }
    jusqua('8 en cours', fn() => count(array_keys(etats($ids), 'running')) === 8, 10);
    $t = microtime(true);
    reussie(demande('list', $ftp));
    $dt = microtime(true) - $t;
    egal(true, $dt < 1.5, sprintf('réponse en %.1f s', $dt));
    finis($ids);
});
test('aucun mot de passe dans les données ni les journaux', function () use ($d) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$d/data", FilesystemIterator::SKIP_DOTS)) as $f) {
        egal(false, str_contains((string) file_get_contents((string) $f), 'p@ss') , (string) $f);
    }
    egal('', (string) @file_get_contents("$d/data/ftp/workers.log"), 'aucune erreur interne');
});
}

if ($partie === 'arrets') {
echo "Processus tués en plein transfert\n";
test('tout le service tué (kill -9) puis relancé : 8 reprises, SHA-256 identiques', function () use ($lance, $verifie, $enfants, &$proc, $service) {
    [$ids, $attendu] = $lance('tout');
    $pids = [proc_get_status($proc)['pid'], ...$enfants()];
    foreach ($pids as $p) {
        posix_kill($p, 9);
    }
    jusqua('mort du service', fn() => !QueueManager::running());
    egal(['running'], array_values(array_unique(etats($ids))), 'rien n\'était fini');
    $proc = $service();
    $verifie($ids, $attendu);
});
test('chaque worker tué (kill -9) : relancé par le superviseur, reprise, SHA-256 identiques', function () use ($lance, $verifie, $enfants) {
    [$ids, $attendu] = $lance('worker');
    foreach ($enfants('transferts') as $p) {
        posix_kill($p, 9);
    }
    $verifie($ids, $attendu);
});
}

if ($partie === 'coupures') {
echo "Coupures\n";
test('superviseur seul tué : ses workers s\'arrêtent d\'eux-mêmes, puis tout reprend', function () use ($lents, $gros, $pc, $srv, $enfants, &$proc, $service) {
    $sha = $gros("$pc/orphelin", 40);
    $ids = envoie($lents['ftp'], ['/orphelin'], '/');
    jusqua('transfert avancé', fn() => Transfer::find($ids[0])['done'] > 4_000_000);
    $pids = $enfants();
    posix_kill(proc_get_status($proc)['pid'], 9);
    jusqua('fin des enfants', fn() => !array_filter($pids, fn($p) => is_dir("/proc/$p") && !str_contains(file_get_contents("/proc/$p/stat"), ') Z')), 6);
    egal('queued', Transfer::find($ids[0])['state']);
    $proc = $service();
    egal('done', finis($ids)[0]['state']);
    egal($sha, hash_file('sha256', "$srv/orphelin"));
});
test('serveur coupé puis rétabli : nouvelles tentatives, reprise', function () use ($lents, $gros, $pc, $srv, &$pro, $ports, $d) {
    [$up, $down] = [$gros("$pc/coupure"), $gros("$srv/coupure-srv")];
    $ids = [...envoie($lents['ftp'], ['/coupure'], '/'), ...recoit($lents['ftps'], ['/coupure-srv'], '/recu')];
    jusqua('transferts avancés', fn() => !array_filter(array_map(Transfer::find(...), $ids), fn($t) => $t['state'] !== 'running' || $t['done'] < 4_000_000 || ($t['direction'] === 'get' && !$t['offset'])));
    // Ce serveur-ci et ses connexions, rien d'autre : d'autres séries de tests ont le leur.
    $maitre = proc_get_status($pro['proc'])['pid'];
    exec("pgrep -P $maitre", $connexions);
    foreach ([$maitre, ...$connexions] as $p) {
        posix_kill((int) $p, 9);
    }
    jusqua('état « retrying »', fn() => etats($ids) === ['retrying', 'retrying']);
    egal('network', Transfer::find($ids[0])['kind']);
    @unlink("$d/proftpd.pid");
    @unlink("$d/scoreboard");
    $pro['proc'] = demarre($pro['cmd'], [], "$d/proftpd.out");
    attend_port($ports['sftp_rsa']);
    foreach (finis($ids) as $t) {
        egal(['done', true], [$t['state'], $t['resumed'] > 0], (string) $t['error']);
    }
    egal([$up, $down], [hash_file('sha256', "$srv/coupure"), hash_file('sha256', "$pc/recu/coupure-srv")]);
});

echo "Source modifiée, annulation\n";
test('source modifiée pendant l\'interruption : reprise de zéro, bon contenu', function () use ($lents, $gros, $pc, $srv, $enfants) {
    [$a, $b] = [$gros("$pc/change"), $gros("$srv/change-srv")];
    $ids = [...envoie($lents['ftp'], ['/change'], '/'), ...recoit($lents['ftp'], ['/change-srv'], '/recu')];
    jusqua('transferts avancés', fn() => !array_filter(array_map(Transfer::find(...), $ids), fn($t) => $t['state'] !== 'running' || $t['done'] < 4_000_000 || ($t['direction'] === 'get' && !$t['offset'])));
    [$a, $b] = [$gros("$pc/change.neuf", 31), $gros("$srv/change-srv.neuf", 31)];
    foreach ($enfants('transferts') as $p) {
        posix_kill($p, 9);
    }
    rename("$pc/change.neuf", "$pc/change");
    rename("$srv/change-srv.neuf", "$srv/change-srv");
    foreach (finis($ids) as $t) {
        egal(['done', 0, 31_000_000], [$t['state'], $t['resumed'], $t['size']], (string) $t['error']);
    }
    egal([$a, $b], [hash_file('sha256', "$srv/change"), hash_file('sha256', "$pc/recu/change-srv")]);
});
test('annulation en cours : arrêt rapide, fichiers partiels effacés ; puis relance', function () use ($lents, $gros, $pc, $srv) {
    $ids = [];
    foreach (['ftp', 'sftp'] as $p) {
        $gros("$pc/annule-$p");
        $gros("$srv/annule-$p-srv");
        $ids = [...$ids, ...envoie($lents[$p], ["/annule-$p"], '/'), ...recoit($lents[$p], ["/annule-$p-srv"], '/recu')];
    }
    jusqua('transferts avancés', fn() => !array_filter(array_map(Transfer::find(...), $ids), fn($t) => $t['done'] < 6_000_000));
    egal([true, true, true, true], array_map(Transfer::cancel(...), $ids));
    jusqua('nettoyage', fn() => !array_filter(array_map(Transfer::find(...), $ids), fn($t) => $t['cleanup'] || $t['worker']), 8);
    egal(['cancelled'], array_values(array_unique(etats($ids))));
    egal([], [...glob("$srv/*.aeropart"), ...glob("$pc/recu/*.aeropart"), ...glob("$srv/annule-*p")]);
    array_map(Transfer::retry(...), $ids);
    egal(['done'], array_values(array_unique(array_column(finis($ids), 'state'))));
    egal(hash_file('sha256', "$pc/annule-ftp"), hash_file('sha256', "$srv/annule-ftp"));
});

}
foreach ([proc_get_status($proc)['pid'], ...$enfants()] as $p) {
    posix_kill($p, 9);
}
bilan();
