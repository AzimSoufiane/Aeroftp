<?php
/** Tests unitaires du client FTP : chemins, listings, chiffrement, sites. Aucun serveur. */
declare(strict_types=1);

require __DIR__ . '/lib.php';
$d = dossier_temp();
putenv("AEROFTP_DATA=$d/data");
require dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php';

use AeroFTP\Crypto;
use AeroFTP\InputException;
use AeroFTP\JsonStore;
use AeroFTP\ListingParser;
use AeroFTP\PathGuard;
use AeroFTP\Site;

echo "Chemins\n";
test('normalisation', function () {
    egal('/a/b/c', PathGuard::remote('a//b/./c/'));
    egal('/', PathGuard::remote(''));
    egal('/a/b', PathGuard::local('a\\b'));
    egal('/a\\b', PathGuard::remote('/a\\b'), '« \ » est un caractère normal sur un serveur Unix');
});
foreach (['/a/../b', '..', "/a\r\nDELE b", "/a\0b", "/\xE9t\xE9"] as $mauvais) {
    test('refus de « ' . addcslashes($mauvais, "\0..\37\177..\377") . ' »', fn() => leve(fn() => PathGuard::remote($mauvais), InputException::class));
}
test('« ..\\ » refusé dans le panneau local', fn() => leve(fn() => PathGuard::local('a\\..\\..\\b'), InputException::class));
test('noms', function () {
    egal('été.bin', PathGuard::name('été.bin'));
    foreach (['', '.', '..', 'a/b', "a\nb", ' ', str_repeat('x', 256)] as $n) {
        leve(fn() => PathGuard::name($n), InputException::class);
    }
});
test('parent, nom, jonction', function () {
    egal(['/a', '/', 'b', '/b', '/a/b'], [PathGuard::parent('/a/b'), PathGuard::parent('/a'), PathGuard::base('/a/b'), PathGuard::join('/', 'b'), PathGuard::join('/a', 'b')]);
});
test('panneau local : impossible de sortir du dossier', function () use ($d) {
    mkdir("$d/racine/sous", 0700, true);
    mkdir("$d/racine-voisine");
    egal(realpath("$d/racine") . DIRECTORY_SEPARATOR . 'sous' . DIRECTORY_SEPARATOR . 'neuf', PathGuard::resolve("$d/racine", '/sous/neuf'));
    if (!@symlink("$d/racine-voisine", "$d/racine/lien")) {
        throw new TestIgnore('liens symboliques non permis sur ce système');
    }
    symlink("$d/racine-voisine/absent", "$d/racine/casse");
    foreach (['/lien', '/lien/x', '/casse'] as $p) {
        egal(403, leve(fn() => PathGuard::resolve("$d/racine", $p), InputException::class)->getCode(), $p);
    }
});

echo "Listings\n";
test('MLSD', function () {
    $l = ListingParser::mlsd("type=cdir;perm=el; .\r\ntype=file;size=42;modify=20240102030405;UNIX.mode=0644; é t.txt\r\n"
        . "type=dir;modify=20240102030405.123; sous dossier\r\ntype=OS.unix=slink:/x;size=1; lien\r\n", '/base');
    egal(['sous dossier', 'lien', 'é t.txt'], array_column($l, 'name'));
    egal(['/base/é t.txt', 42, gmmktime(3, 4, 5, 1, 2, 2024), '-rw-r--r--', false], [$l[2]['path'], $l[2]['size'], $l[2]['mtime'], $l[2]['perms'], $l[2]['is_link']]);
    egal(true, $l[1]['is_link']);
});
test('ls -l : espaces, liens, propriétaire composé, année implicite', function () {
    $l = ListingParser::ls("total 8\ndrwxr-xr-x    2 u g     4096 Jan  5 10:20 docs\n-rw-r--r--    1 u g      123 Dec 31  2023  a b \n"
        . "lrwxrwxrwx    1 u g        5 Jan  5 10:20 lien -> cible\n-rw-r--r--    1 Domain Users 7 Dec 30 09:00 x -> y\n", '/', gmmktime(0, 0, 0, 6, 1, 2024));
    egal(['docs', ' a b ', 'lien', 'x -> y'], array_column($l, 'name'));
    egal([4096, 123, 5, 7], array_column($l, 'size'));
    egal([false, false, true, false], array_column($l, 'is_link'));
    egal(gmmktime(9, 0, 0, 12, 30, 2023), $l[3]['mtime']);
});
test('format DOS (IIS)', function () {
    $l = ListingParser::ls("01-15-24  02:30PM       <DIR>          Mes documents\r\n12-31-2023  12:05AM             1234 a b.txt\r\n", '/');
    egal([['Mes documents', true, gmmktime(14, 30, 0, 1, 15, 2024)], ['a b.txt', false, gmmktime(0, 5, 0, 12, 31, 2023)]],
        array_map(fn($e) => [$e['name'], $e['is_dir'], $e['mtime']], $l));
});
test('un serveur malveillant ne peut pas glisser un chemin dans un nom', function () {
    $l = ListingParser::mlsd("type=file;size=1; ../../.bashrc\r\ntype=file;size=1; a/b\r\ntype=file;size=1; \xE9t\xE9\r\ntype=file;size=1; bon\r\n", '/');
    egal(['bon'], array_values(array_column(array_filter($l, fn($e) => $e['valid']), 'name')));
    json_encode($l, JSON_THROW_ON_ERROR);
});

echo "Mots de passe et sites\n";
$ok = ['protocol' => 'ftp', 'host' => 'ftp.exemple.com', 'username' => 'moi', 'password' => 'S3cret-é'];
test('chiffrement authentifié', function () use ($d) {
    $b = Crypto::encrypt('mot de passe ✓');
    egal('mot de passe ✓', Crypto::decrypt($b));
    egal(false, $b === Crypto::encrypt('mot de passe ✓'));
    $raw = base64_decode($b);
    $raw[-1] = chr(ord($raw[-1]) ^ 1);
    leve(fn() => Crypto::decrypt(base64_encode($raw)), InputException::class);
    if (DIRECTORY_SEPARATOR === '/') {
        egal('0600', substr(decoct(fileperms("$d/data/ftp/secret.key")), -4));
    }
});
test('le mot de passe n\'est ni en clair sur le disque, ni envoyé au navigateur', function () use ($d, $ok) {
    $s = Site::save($ok);
    foreach (glob("$d/data/ftp/*") as $f) {
        egal(false, is_file($f) && str_contains(file_get_contents($f), 'S3cret'), $f);
    }
    $vue = json_encode(Site::view($s));
    egal(false, str_contains($vue, 'S3cret') || str_contains($vue, $s['secret']) || str_contains($vue, '"secret"'));
    egal(true, Site::view($s)['has_password']);
    egal('S3cret-é', Site::password(Site::find($s['id'])));
});
test('modification sans ressaisir le mot de passe', function () use ($ok) {
    $s = Site::save($ok);
    $s = Site::save(['name' => 'Fac', 'password' => ''], $s['id']);
    egal(['Fac', 'ftp.exemple.com', 21, 'S3cret-é'], [$s['name'], $s['host'], $s['port'], Site::password($s)]);
    Site::delete($s['id']);
    egal(null, Site::find($s['id']));
});
test('la clé SSH approuvée est oubliée si le serveur change', function () use ($ok) {
    $cle = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('k', 32));
    $s = Site::save(['protocol' => 'sftp'] + $ok);
    Site::approveHostKey($s['id'], $cle);
    egal($cle, Site::save(['name' => 'x'], $s['id'])['host_key']);
    egal(null, Site::save(['host' => 'autre.exemple.com'], $s['id'])['host_key']);
    leve(fn() => Site::approveHostKey($s['id'], "ssh-ed25519 AAAA\nautre ligne"), InputException::class);
});
test('saisies refusées', function () use ($ok) {
    foreach ([['host' => 'a b'], ['host' => "x\r\ny"], ['host' => 'x/../y'], ['host' => 'u@h'], ['host' => ''], ['port' => 70000], ['protocol' => 'http'],
        ['username' => "a\r\nDELE b"], ['password' => "a\nb"], ['remote_dir' => '/a/../b'], ['protocol' => 'sftp', 'username' => '']] as $mauvais) {
        leve(fn() => Site::build($mauvais + $ok), InputException::class);
    }
    egal(['::1', 990], [($s = Site::build(['host' => '[::1]', 'protocol' => 'ftps_implicit'] + $ok))['host'], $s['port']]);
    egal(true, $s['verify_tls'], 'certificats vérifiés par défaut');
});
test('écritures concurrentes : aucune perte', function () use ($d) {
    $code = 'putenv(' . var_export("AEROFTP_DATA=$d/data", true) . '); require ' . var_export(dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php', true)
        . '; for ($i = 0; $i < 50; $i++) { AeroFTP\JsonStore::update(' . var_export("$d/compteur.json", true) . ', function (array &$x) { $x["n"] = ($x["n"] ?? 0) + 1; }); }';
    $p = array_map(fn() => proc_open([PHP_BINARY, '-r', $code], [], $pipes), range(1, 4));
    array_map('proc_close', $p);
    egal(200, JsonStore::read("$d/compteur.json")['n']);
});
test('extensions absentes : message clair, sans plantage', function () {
    $code = 'require ' . var_export(dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php', true) . '; echo implode("|", AeroFTP\manques());';
    putenv('AEROFTP_CODE=' . $code);
    exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('eval(getenv("AEROFTP_CODE"));') . ' 2>&1', $out);
    if (!str_contains(implode($out), 'extension PHP') ) {
        throw new TestIgnore('extensions compilées dans PHP sur ce système');
    }
    egal(1, count($out), implode("\n", $out));
});
bilan();
