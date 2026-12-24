<?php
/** Pilotes FTP, FTPS et SFTP contre de vrais serveurs locaux (voir serveurs.php). */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/serveurs.php';

if (($argv[1] ?? '') !== 'enfant') {
    // Processus parent : prépare les serveurs, puis relance les tests avec l'autorité de certification
    // de test dans curl.cainfo (réglage possible seulement au démarrage de PHP).
    $d = dossier_temp();
    if (!serveurs_possibles()) {
        echo "Pilotes\n";
        test('serveurs de test', fn() => throw new TestIgnore(BESOINS));
        bilan();
    }
    certificats($d);
    $pro = proftpd($d);
    file_put_contents("$d/essai.json", json_encode(['ports' => $pro['ports'], 'racine' => $pro['racine'],
        'vsftpd' => vsftpd($d, false), 'vsftpd_tls' => vsftpd($d, true), 'openssh' => openssh($d)]));
    passthru(implode(' ', array_map('escapeshellarg', [...php_minimal("$d/ca.crt"), __FILE__, 'enfant', $d])), $code);
    exit($code);
}

$d = $argv[2];
putenv("AEROFTP_DATA=$d/data");
require dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php';

use AeroFTP\DriverException;
use AeroFTP\DriverFactory;
use AeroFTP\InputException;
use AeroFTP\ProtocolDriver;
use AeroFTP\Site;
use AeroFTP\SshKeyScanner;

$essai = json_decode(file_get_contents("$d/essai.json"), true);

function site(string $protocole, int $port, array $plus = []): array
{
    $s = Site::build($plus + ['protocol' => $protocole, 'host' => 'localhost', 'port' => $port, 'username' => COMPTE, 'password' => MOT_DE_PASSE]);
    if ($protocole === 'sftp') {
        $s['host_key'] = SshKeyScanner::scan($s['host'], $port)['key'];
    }
    return $s;
}

function genre(string $attendu, callable $fn): DriverException
{
    $e = leve($fn, DriverException::class);
    egal($attendu, $e->kind(), $e->getMessage());
    return $e;
}

function flux(string $data = '')
{
    $h = fopen('php://temp', 'w+b');
    fwrite($h, $data);
    rewind($h);
    return $h;
}

function lit(ProtocolDriver $p, string $chemin, int $offset = 0): string
{
    $h = flux();
    $n = $p->get($chemin, $h, $offset);
    rewind($h);
    $data = stream_get_contents($h);
    egal(strlen($data), $n, 'octets annoncés');
    return $data;
}

/** Même série d'essais pour chaque serveur. $racine : dossier réel ; $base : le même vu par le client. */
function serie(string $titre, array $site, string $racine, string $base, bool $sha): void
{
    echo "$titre\n";
    $p = DriverFactory::forSite($site);
    $gros = random_bytes(5_000_000);
    $base = rtrim($base, '/');
    $T = "$base/essai été \"n°1\" 100% #a";
    test('connexion et dossier de départ', function () use ($p) {
        $s = $p->connect();
        egal('/', $s['home'][0]);
    });
    test('création de dossiers imbriqués (accents, espaces, guillemets, %, #)', function () use ($p, $T) {
        $p->mkdir($T);
        $p->mkdir("$T/sous dossier");
        egal(true, $p->stat("$T/sous dossier")['is_dir']);
        egal(null, $p->stat("$T/absent"));
        egal(null, $p->stat("$T/absent/plus loin"));
    });
    test('envoi puis téléchargement : contenu identique', function () use ($p, $T, $gros, $racine, $base) {
        egal(strlen($gros), $p->put(flux($gros), "$T/gros.bin"));
        egal(hash('sha256', $gros), hash_file('sha256', $racine . substr("$T/gros.bin", strlen($base))), 'fichier sur le serveur');
        egal(hash('sha256', $gros), hash('sha256', lit($p, "$T/gros.bin")), 'fichier téléchargé');
    });
    test('fichier vide', function () use ($p, $T) {
        egal(0, $p->put(flux(), "$T/vide.txt"));
        egal(0, $p->stat("$T/vide.txt")['size']);
        egal('', lit($p, "$T/vide.txt"));
    });
    test('listing : noms, tailles, dates, dossiers d\'abord', function () use ($p, $T, $gros) {
        $p->put(flux('x'), "$T/Été à Fès.txt");
        $l = $p->list($T);
        egal(['sous dossier', 'gros.bin', 'vide.txt', 'Été à Fès.txt'], array_column($l, 'name'));
        egal([true, false, false, false], array_column($l, 'is_dir'));
        egal(strlen($gros), $l[1]['size']);
        egal("$T/Été à Fès.txt", $l[3]['path']);
        egal([], $p->list("$T/sous dossier"));
    });
    test('stat : date exacte en UTC', function () use ($p, $T, $racine, $base) {
        touch($racine . substr("$T/gros.bin", strlen($base)), 1700000123);
        clearstatcache();
        egal(1700000123, $p->stat("$T/gros.bin")['mtime']);
    });
    test('vingt petits envois et lectures de suite', function () use ($p, $T) {
        for ($i = 0; $i < 20; $i++) {
            $p->put(flux("n° $i"), "$T/suite");
            egal("n° $i", lit($p, "$T/suite"));
        }
        $p->delete("$T/suite");
    });
    test('reprise du téléchargement (REST / offset)', function () use ($p, $T, $gros) {
        foreach ([1, 1_234_567, strlen($gros) - 1] as $o) {
            egal(hash('sha256', substr($gros, $o)), hash('sha256', lit($p, "$T/gros.bin", $o)), "offset $o");
        }
    });
    test('reprise au-delà de 2 Go', function () use ($p, $T, $racine, $base) {
        $f = $racine . substr("$T/enorme", strlen($base));
        $h = fopen($f, 'wb'); // fichier creux : n'occupe presque rien
        fseek($h, 5_000_000_000);
        fwrite($h, 'la fin');
        fclose($h);
        chmod($f, 0644);
        egal(5_000_000_006, $p->stat("$T/enorme")['size']);
        egal("\0la fin", lit($p, "$T/enorme", 4_999_999_999));
        unlink($f);
    });
    test('envoi annulé puis repris : fichier identique', function () use ($p, $T) {
        // Coupé à 12 Mo sur 20 : les derniers Mo, encore dans les tampons du réseau, n'arrivent jamais.
        $gros = random_bytes(20_000_000);
        $vus = 0;
        genre(DriverException::CANCELLED, fn() => $p->put(flux($gros), "$T/reprise.part", 0, function (int $n) use (&$vus) {
            return ($vus += $n) < 12_000_000;
        }));
        // Le serveur peut mettre un instant à constater la coupure et à écrire ses derniers octets.
        for ($i = 0, $o = 0, $avant = -1; $i < 30 && ($o === 0 || $o !== $avant); $i++) {
            usleep(100_000);
            [$avant, $o] = [$o, $p->stat("$T/reprise.part")['size'] ?? 0];
        }
        if ($o <= 0 || $o >= strlen($gros)) {
            throw new RuntimeException("fichier partiel inattendu : $o octets");
        }
        $in = flux($gros);
        fseek($in, $o);
        egal(strlen($gros) - $o, $p->put($in, "$T/reprise.part", $o));
        egal(hash('sha256', $gros), hash('sha256', lit($p, "$T/reprise.part")));
    });
    test('téléchargement annulé', function () use ($p, $T) {
        genre(DriverException::CANCELLED, fn() => $p->get("$T/gros.bin", flux(), 0, fn() => false));
        egal('x', lit($p, "$T/Été à Fès.txt"), 'le pilote reste utilisable');
    });
    test('renommage : sans écraser, puis en écrasant', function () use ($p, $T) {
        $p->put(flux('nouveau'), "$T/a.txt");
        genre(DriverException::EXISTS, fn() => $p->rename("$T/a.txt", "$T/vide.txt"));
        $p->rename("$T/a.txt", "$T/vide.txt", true);
        egal('nouveau', lit($p, "$T/vide.txt"));
        egal(null, $p->stat("$T/a.txt"));
        $p->rename("$T/vide.txt", "$T/plein.txt");
        egal('nouveau', lit($p, "$T/plein.txt"));
        egal([], array_filter(array_column($p->list($T), 'name'), fn($n) => str_contains($n, '.aeroftp-')), 'aucun reste');
    });
    test($sha ? 'SHA-256 calculé par le serveur' : 'SHA-256 : non proposé par ce serveur', function () use ($p, $T, $gros, $sha) {
        egal($sha ? hash('sha256', $gros) : null, $p->sha256("$T/gros.bin"));
    });
    test('fichier absent : erreur claire, pas de nouvelle tentative', function () use ($p, $T) {
        egal(false, genre(DriverException::NOT_FOUND, fn() => $p->get("$T/absent.bin", flux()))->transient());
    });
    test('CR/LF et « .. » refusés avant tout envoi', function () use ($p, $T) {
        foreach (["$T/x\r\nDELE gros.bin", "$T/x\nDELE y", "$T/../../etc", "$T/x\0y"] as $mauvais) {
            foreach (['list', 'stat', 'mkdir', 'delete', 'sha256'] as $op) {
                leve(fn() => $p->$op($mauvais), InputException::class);
            }
            leve(fn() => $p->rename("$T/gros.bin", $mauvais), InputException::class);
            leve(fn() => $p->put(flux('x'), $mauvais), InputException::class);
            leve(fn() => $p->get($mauvais, flux()), InputException::class);
        }
    });
    test('suppression (un dossier non vide est refusé)', function () use ($p, $T) {
        leve(fn() => $p->delete($T, true), DriverException::class);
        foreach ($p->list($T) as $e) {
            $p->delete($e['path'], $e['is_dir']);
        }
        $p->delete($T, true);
        egal(null, $p->stat($T));
    });
}

$ports = $essai['ports'];
serie('FTP (ProFTPD)', site('ftp', $ports['ftp']), $essai['racine'], '/', true);
serie('FTPS explicite (ProFTPD)', site('ftps', $ports['ftps']), $essai['racine'], '/', true);
serie('FTPS implicite (ProFTPD)', site('ftps_implicit', $ports['ftps_implicit']), $essai['racine'], '/', true);
serie('SFTP (ProFTPD mod_sftp)', site('sftp', $ports['sftp']), $essai['racine'], '/', false);
foreach (['vsftpd' => ['ftp', 'FTP (vsftpd)'], 'vsftpd_tls' => ['ftps', 'FTPS (vsftpd, réutilisation de session TLS exigée)']] as $k => [$proto, $titre]) {
    if ($v = $essai[$k]) {
        serie($titre, site($proto, $v['port'], ['username' => 'anonymous', 'password' => 'x']), $v['racine'], '/w', false);
    } else {
        echo "$titre\n";
        test('série complète', fn() => throw new TestIgnore('vsftpd absent ou pas de droits root'));
    }
}
if ($v = $essai['openssh']) {
    serie('SFTP (OpenSSH)', site('sftp', $v['port'], ['username' => $v['user'], 'password' => $v['pass']]), $v['racine'], $v['racine'], false);
} else {
    echo "SFTP (OpenSSH)\n";
    test('série complète', fn() => throw new TestIgnore('définir AEROFTP_TEST_SSH=compte:motdepasse, en root'));
}

echo "Erreurs définitives (jamais retentées)\n";
$definitive = function (string $genre, array $site, string $motif): void {
    $e = genre($genre, fn() => DriverFactory::forSite($site)->connect());
    egal(false, $e->transient());
    egal(1, preg_match($motif, $e->getMessage()), $e->getMessage());
};
foreach (['ftp', 'ftps', 'ftps_implicit', 'sftp'] as $proto) {
    test("mot de passe faux ($proto)", fn() => $definitive(DriverException::AUTH, site($proto, $ports[$proto], ['password' => 'faux']), '/mot de passe refusé/'));
}
test('fichier interdit de lecture : erreur claire et définitive, session toujours utilisable (4 protocoles)', function () use ($ports, $essai) {
    file_put_contents("$essai[racine]/interdit", 'x'); // à root, illisible pour le compte de test
    chmod("$essai[racine]/interdit", 0600);
    foreach (['ftp', 'ftps', 'ftps_implicit', 'sftp'] as $proto) {
        $p = DriverFactory::forSite(site($proto, $ports[$proto]));
        egal(1, $p->stat('/interdit')['size'], $proto);
        $e = genre(DriverException::REMOTE, fn() => $p->get('/interdit', flux()));
        egal([false, 1], [$e->transient(), preg_match('/refusé/', $e->getMessage())], $e->getMessage());
        egal(true, is_array($p->list('/')), $proto);
    }
    unlink("$essai[racine]/interdit");
});
test('certificat autosigné', fn() => $definitive(DriverException::TLS, site('ftps', $ports['tls_autosigne']), '/Certificat du serveur refusé/'));
test('certificat pour un autre nom', fn() => $definitive(DriverException::TLS, site('ftps', $ports['tls_autre_nom']), '/Certificat du serveur refusé/'));
test('vérification désactivée explicitement : connexion acceptée', fn() => DriverFactory::forSite(site('ftps', $ports['tls_autosigne'], ['verify_tls' => false]))->connect());
test('TLS 1.1 refusé', fn() => $definitive(DriverException::TLS, site('ftps', $ports['tls_ancien']), '/TLS/'));
test('serveur en TLS 1.3 uniquement', fn() => egal(true, is_array(DriverFactory::forSite(site('ftps', $ports['tls13']))->list('/'))));
test('serveur sans TLS : jamais de repli en clair', fn() => $definitive(DriverException::TLS, site('ftps', $ports['ftp']), '/ne propose pas TLS/'));
test('trop de connexions simultanées : temporaire, pas une erreur de mot de passe', function () use ($ports) {
    $premier = DriverFactory::forSite(site('ftp', $ports['ftp_limite']));
    $premier->connect();
    egal(true, genre(DriverException::NETWORK, fn() => DriverFactory::forSite(site('ftp', $ports['ftp_limite']))->connect())->transient());
});
test('serveur éteint : erreur temporaire', function () {
    foreach (['ftp', 'sftp'] as $proto) {
        $s = site('ftp', port_libre());
        $s['protocol'] = $proto;
        $s['host_key'] = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32));
        egal(true, genre(DriverException::NETWORK, fn() => DriverFactory::forSite($s)->connect())->transient());
    }
});
test('connexion coupée pendant la négociation SSH : erreur temporaire', function () {
    $port = port_libre();
    // Faux serveur : accepte, se présente en SSH, puis raccroche.
    $code = '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); while ($c = stream_socket_accept($s, 30)) { fwrite($c, "SSH-2.0-x\r\n"); fclose($c); }';
    $faux = demarre([PHP_BINARY, '-n', '-r', $code], [], '/dev/null');
    attend_port($port);
    $s = site('ftp', $port);
    $s['protocol'] = 'sftp';
    $s['host_key'] = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32));
    try {
        egal(true, genre(DriverException::NETWORK, fn() => DriverFactory::forSite($s)->connect())->transient());
    } finally {
        arrete($faux);
    }
});

echo "Clé d'hôte SSH\n";
test('empreinte identique à celle de ssh-keygen (ed25519, RSA)', function () use ($d, $ports) {
    foreach (['cle1' => 'sftp', 'rsa' => 'sftp_rsa'] as $f => $port) {
        $attendu = explode(' ', (string) exec('ssh-keygen -lf ' . escapeshellarg("$d/$f.pub")))[1];
        egal($attendu, SshKeyScanner::scan('localhost', $ports[$port])['fingerprint']);
    }
});
test('clé RSA approuvée : connexion', fn() => DriverFactory::forSite(site('sftp', $ports['sftp_rsa']))->connect());
test('clé jamais approuvée : connexion refusée', function () use ($ports) {
    $s = site('sftp', $ports['sftp']);
    $s['host_key'] = null;
    genre(DriverException::HOST_KEY_UNKNOWN, fn() => DriverFactory::forSite($s)->connect());
});
test('clé changée : blocage', function () use ($ports, $definitive) {
    foreach (['sftp_cle2', 'sftp_rsa'] as $port) { // autre clé du même type, puis autre type
        $s = site('sftp', $ports['sftp']);
        $s['port'] = $ports[$port];
        $definitive(DriverException::HOST_KEY, $s, '/a changé/');
    }
});
test('serveur à plusieurs clés : celle du type approuvé reste acceptée', function () use ($ports) {
    $rsa = SshKeyScanner::scan('localhost', $ports['sftp_rsa'])['key'];
    egal(true, str_starts_with(SshKeyScanner::scan('localhost', $ports['sftp_deux'])['key'], 'ssh-ed25519 '));
    egal($rsa, SshKeyScanner::scan('localhost', $ports['sftp_deux'], 10, $rsa)['key']);
    $s = site('sftp', $ports['sftp']);
    [$s['port'], $s['host_key']] = [$ports['sftp_deux'], $rsa];
    egal(true, is_array(DriverFactory::forSite($s)->list('/')));
});
test('clé changée : aucune authentification tentée (journal du serveur)', function () use ($d) {
    $motif = '/' . COMPTE . '|auth/i';
    egal(1, preg_match($motif, file_get_contents("$d/sftp-cle1.log")), 'le journal montre bien les connexions normales');
    egal(0, preg_match($motif, file_get_contents("$d/sftp-cle2.log")));
});
bilan();
