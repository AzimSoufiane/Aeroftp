<?php
/**
 * Tests unitaires AeroFTP (PHP pur, sans dépendance) : php tests/run.php
 * Ne nécessitent ni base de données ni serveur distant.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use AeroFTP\Core\Crypto;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;
use AeroFTP\Core\Validator;
use AeroFTP\Drivers\ListingParser;
use AeroFTP\Services\Backoff;
use AeroFTP\Services\Telemetry;
use AeroFTP\Services\UploadService;

$passed = 0;
$failed = [];
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ✔ $name\n";
    } catch (Throwable $e) {
        $failed[] = $name;
        echo "  ✘ $name\n      " . $e->getMessage() . "\n";
    }
}
function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? "$msg : " : '') . 'attendu ' . var_export($expected, true) . ', obtenu ' . var_export($actual, true));
    }
}
function throws(callable $fn, string $class = Throwable::class): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new RuntimeException('exception inattendue ' . get_class($e) . ' : ' . $e->getMessage());
    }
    throw new RuntimeException("aucune exception $class levée");
}

echo "PathGuard\n";
test('normalise les séparateurs et les segments vides', fn() => eq('/a/b/c', PathGuard::normalize('a//b\\c/./')));
test('racine', fn() => eq('/', PathGuard::normalize('')));
test('refuse .. pour les chemins locaux', fn() => throws(fn() => PathGuard::normalize('/a/../../etc')));
test('résout .. lexicalement pour les chemins distants', fn() => eq('/etc', PathGuard::normalize('/a/b/../../etc', true)));
test('.. ne remonte pas au-dessus de la racine distante', fn() => eq('/x', PathGuard::normalize('/../../x', true)));
test('refuse CR/LF (injection de commande FTP)', fn() => throws(fn() => PathGuard::normalize("/a\r\nDELE b", true)));
test('refuse l\'octet nul', fn() => throws(fn() => PathGuard::normalize("/a\0b")));
test('join / parent', function () {
    eq('/a/b', PathGuard::join('/a', 'b'));
    eq('/b', PathGuard::join('/', 'b'));
    eq('/a', PathGuard::parent('/a/b'));
    eq('/', PathGuard::parent('/a'));
});
test('isWithin ne confond pas les préfixes', function () {
    eq(true, PathGuard::isWithin('/srv/u1/x', '/srv/u1'));
    eq(false, PathGuard::isWithin('/srv/u10/x', '/srv/u1'));
});
test('resolve reste dans la racine', function () {
    $root = sys_get_temp_dir() . '/aeroftp-test-' . getmypid();
    @mkdir($root . '/d', 0700, true);
    eq(realpath($root) . '/d/f.txt', PathGuard::resolve($root, '/d/f.txt'));
    @symlink('/etc', $root . '/evil');
    throws(fn() => PathGuard::resolve($root, '/evil/passwd'));
    @unlink($root . '/evil');
    @rmdir($root . '/d');
    @rmdir($root);
});

echo "Noms de fichiers\n";
test('noms valides', fn() => eq('données été.bin', UploadService::validateName('données été.bin')));
foreach (['..', '.', 'a/b', '.htaccess', '.user.ini', "a\nb", ''] as $bad) {
    test('refuse « ' . addcslashes($bad, "\n") . ' »', fn() => throws(fn() => UploadService::validateName($bad), HttpException::class));
}

echo "Crypto\n";
test('chiffrement authentifié aller-retour', function () {
    $file = sys_get_temp_dir() . '/aeroftp-key-' . getmypid();
    @unlink($file);
    $c = Crypto::fromKeyFile($file);
    eq('0600', substr(sprintf('%o', fileperms($file)), -4), 'droits du fichier de clé');
    $box = $c->encrypt('mot de passe ✓');
    eq('mot de passe ✓', $c->decrypt(...array_values($box)));
    $vals = array_values($box);
    $vals[0][0] = $vals[0][0] === 'A' ? 'B' : 'A';
    throws(fn() => $c->decrypt(...$vals));
    unlink($file);
});

echo "Validator\n";
test('règles et messages', function () {
    $v = new Validator(['name' => 'ab', 'email' => 'x', 'port' => '70000', 'proto' => 'sftp']);
    $v->required('name', 'Nom')->minLength('name', 3, 'Nom')->email('email')->intRange('port', 1, 65535, 'Port')->in('proto', ['sftp', 'ftp'], 'Protocole');
    eq(true, $v->fails());
    eq(['name', 'email', 'port'], array_keys($v->errors()));
});

echo "ListingParser\n";
test('MLSD', function () {
    $out = ListingParser::mlsd("type=cdir;perm=el; .\r\ntype=dir;modify=20240102030405; sous dossier\r\ntype=file;size=42;modify=20240102030405;UNIX.mode=0644; é t.txt\r\n", '/base');
    eq(['sous dossier', 'é t.txt'], array_column($out, 'name'));
    eq('/base/é t.txt', $out[1]['path']);
    eq(42, $out[1]['size']);
    eq(gmmktime(3, 4, 5, 1, 2, 2024), $out[1]['mtime']);
    eq('-rw-r--r--', $out[1]['perms']);
});
test('ls -l (SFTP)', function () {
    $now = gmmktime(0, 0, 0, 6, 1, 2024);
    $data = "drwxr-xr-x    2 u g     4096 Jan  5 10:20 docs\n-rw-r--r--    1 u g      123 Dec 31  2023 a b.txt\nlrwxrwxrwx    1 u g        5 Jan  5 10:20 lien -> cible\n";
    $out = ListingParser::unix($data, '/', $now);
    eq(['docs', 'a b.txt', 'lien'], array_column($out, 'name'));
    eq(true, $out[0]['is_dir']);
    eq(123, $out[1]['size']);
    eq(true, $out[2]['is_link']);
});
test('tri : dossiers d\'abord', function () {
    $s = ListingParser::sort([['name' => 'b', 'is_dir' => false], ['name' => 'z', 'is_dir' => true], ['name' => 'a', 'is_dir' => false]]);
    eq(['z', 'a', 'b'], array_column($s, 'name'));
});

echo "Télémétrie et reprise\n";
test('EMA α = 0,25 et ETA', function () {
    $t = 0.0;
    $tel = new Telemetry(0.25, 0.5, function () use (&$t) { return $t; });
    $t = 1.0; $tel->add(1000);           // 1000 o/s
    eq(1000.0, $tel->rate);
    $t = 2.0; $tel->add(2000);           // 2000 o/s → 0,25×2000 + 0,75×1000
    eq(1250.0, $tel->rate);
    eq(4.0, $tel->eta(5000));
    $t = 2.1; eq(false, $tel->add(10));  // sous l'intervalle de 500 ms : pas d'échantillon
});
test('backoff exponentiel plafonné avec gigue ±20 %', function () {
    $b = new Backoff(2, 300, 0.2);
    for ($i = 0; $i < 50; $i++) {
        $d1 = $b->delay(1);
        $d4 = $b->delay(4);
        $d20 = $b->delay(20);
        if ($d1 < 1.6 || $d1 > 2.4 || $d4 < 12.8 || $d4 > 19.2 || $d20 > 360) {
            throw new RuntimeException("délais hors bornes : $d1 $d4 $d20");
        }
    }
    eq(16.0, (new Backoff(2, 300, 0))->delay(4));
});

echo "\n$passed réussi(s), " . count($failed) . " échec(s)\n";
exit($failed ? 1 : 0);
