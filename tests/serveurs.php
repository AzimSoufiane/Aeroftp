<?php
/**
 * Serveurs FTP / FTPS / SFTP réels, locaux et jetables, pour les tests (aucun serveur public).
 *   - ProFTPD (paquets proftpd-core et proftpd-mod-crypto) : FTP, FTPS explicite et implicite, SFTP, SHA-256 ;
 *   - vsftpd (facultatif, VSFTPD=/chemin pour un binaire non installé) : listing « ls -l », réutilisation TLS stricte ;
 *   - OpenSSH (facultatif) : AEROFTP_TEST_SSH=compte:motdepasse, un compte de cette machine ; lancer en root.
 */
declare(strict_types=1);

const COMPTE = 'essai';
const MOT_DE_PASSE = 'p@ss "é" %41'; // caractères délicats : guillemets, accent, pourcent

const BESOINS = 'nécessite Linux, root (sudo php tests/run.php) et les paquets proftpd-core proftpd-mod-crypto openssh-client';

/** ProFTPD doit être root pour enfermer le compte de test dans son dossier (chroot). */
function serveurs_possibles(): bool
{
    return function_exists('posix_getuid') && posix_getuid() === 0 && trouve('proftpd') !== null;
}

function trouve(string $nom): ?string
{
    foreach (['/usr/sbin', '/usr/bin', '/usr/local/sbin', '/opt/homebrew/sbin'] as $d) {
        if (is_executable("$d/$nom")) {
            return "$d/$nom";
        }
    }
    return null;
}

/** Autorité de certification et certificats de test. */
function certificats(string $d): void
{
    file_put_contents("$d/openssl.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign\n"
        . "[bon]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\n[autre]\nsubjectAltName=DNS:autre.invalid\n");
    $conf = fn(string $ext) => ['config' => "$d/openssl.cnf", 'x509_extensions' => $ext, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
    $creer = function (string $nom, string $ext, ?array $ca) use ($d, $conf): array {
        $cle = openssl_pkey_new($conf($ext));
        $csr = openssl_csr_new(['commonName' => $nom], $cle, $conf($ext));
        $crt = openssl_csr_sign($csr, $ca[0] ?? null, $ca[1] ?? $cle, 2, $conf($ext), random_int(1, PHP_INT_MAX));
        openssl_x509_export($crt, $pem);
        openssl_pkey_export($cle, $pk, null, $conf($ext));
        file_put_contents("$d/$nom.crt", $pem);
        file_put_contents("$d/$nom.key", $pk);
        chmod("$d/$nom.key", 0600);
        return [$crt, $cle];
    };
    $ca = $creer('ca', 'ca', null);
    $creer('bon', 'bon', $ca);
    $creer('autre', 'autre', $ca);         // signé, mais pour un autre nom
    $creer('autosigne', 'bon', null);      // bon nom, autorité inconnue
}

/** @return array{ports:array<string,int>, racine:string, journal:string, proc:resource} */
function proftpd(string $d): array
{
    $bin = trouve('proftpd') ?? throw new RuntimeException('proftpd introuvable : sudo apt install proftpd-core proftpd-mod-crypto');
    $root = posix_getuid() === 0;
    [$uid, $gid] = $root ? [65534, 65534] : [posix_getuid(), posix_getgid()];
    [$u, $g] = [posix_getpwuid($uid)['name'], posix_getgrgid($gid)['name']];
    chmod($d, 0711);
    mkdir("$d/racine", 0755);
    chown("$d/racine", $uid);
    file_put_contents("$d/passwd", COMPTE . ':' . crypt(MOT_DE_PASSE, '$6$' . bin2hex(random_bytes(6)) . '$') . ":$uid:$gid::$d/racine:/bin/sh\n");
    chmod("$d/passwd", 0600);
    foreach (['cle1', 'cle2'] as $k) {
        exec('ssh-keygen -q -t ed25519 -N "" -f ' . escapeshellarg("$d/$k"));
    }
    exec('ssh-keygen -q -t rsa -b 2048 -m PEM -N "" -f ' . escapeshellarg("$d/rsa"));
    $ports = [];
    $hote = function (string $nom, string $conf) use (&$ports): string {
        $ports[$nom] = port_libre();
        return "<VirtualHost 127.0.0.1>\nPort {$ports[$nom]}\n$conf\n</VirtualHost>\n";
    };
    $tls = fn(string $crt, string $plus = '') => "TLSEngine on\nTLSRequired on\nTLSProtocol TLSv1.2 TLSv1.3\n"
        . "TLSRSACertificateFile $d/$crt.crt\nTLSRSACertificateKeyFile $d/$crt.key\nTLSVerifyClient off\nTLSLog $d/tls.log\n$plus";
    $ssh = fn(string $cle) => "SFTPEngine on\nSFTPLog $d/sftp-$cle.log\nSFTPHostKey $d/$cle\nSFTPAuthMethods password";
    // Selon la version, ces modules sont compilés dans ProFTPD (1.3.8) ou livrés à part (1.3.9).
    $integres = (string) shell_exec(escapeshellarg($bin) . ' -l');
    $modules = array_filter(['mod_ls.c', 'mod_xfer.c'], fn($m) => !str_contains($integres, $m));
    $conf = implode('', array_map(fn($m) => "LoadModule $m\n", [...$modules, 'mod_tls.c', 'mod_digest.c', 'mod_sftp.c']))
        . "ServerName essai\nServerType standalone\nDefaultAddress 127.0.0.1\nPort 0\nUseIPv6 off\nUseReverseDNS off\n"
        . "User $u\nGroup $g\nPidFile $d/proftpd.pid\nScoreboardFile $d/scoreboard\nSystemLog $d/proftpd.log\nTransferLog none\nWtmpLog off\n"
        . "<IfModule mod_delay.c>\nDelayTable none\n</IfModule>\nMaxInstances 200\nPassivePorts 40000 60000\nTimesGMT on\n"
        . "<Global>\nAuthOrder mod_auth_file.c\nAuthUserFile $d/passwd\nRequireValidShell off\nDefaultRoot ~\nAllowOverwrite on\n"
        . "AllowStoreRestart on\nAllowRetrieveRestart on\nUmask 022\n</Global>\n"
        . $hote('ftp', '') . $hote('ftps', $tls('bon')) . $hote('ftps_implicit', $tls('bon', 'TLSOptions UseImplicitSSL'))
        . $hote('tls_autosigne', $tls('autosigne')) . $hote('tls_autre_nom', $tls('autre'))
        . $hote('tls_ancien', "TLSEngine on\nTLSProtocol TLSv1.1\nTLSCipherSuite ALL:@SECLEVEL=0\nTLSRSACertificateFile $d/bon.crt\nTLSRSACertificateKeyFile $d/bon.key")
        // Débit limité (Kio/s) : laisse le temps de tuer un processus en plein transfert.
        . $hote('ftp_lent', 'TransferRate RETR,STOR,APPE 4000') . $hote('ftps_lent', $tls('bon', 'TransferRate RETR,STOR,APPE 4000'))
        . $hote('ftps_implicit_lent', $tls('bon', "TLSOptions UseImplicitSSL\nTransferRate RETR,STOR,APPE 4000"))
        . $hote('ftp_limite', 'MaxClientsPerUser 1')
        . $hote('tls13', str_replace('TLSv1.2 ', '', $tls('bon', 'TLSOptions NoSessionReuseRequired')))
        . $hote('sftp', $ssh('cle1')) . $hote('sftp_cle2', $ssh('cle2')) . $hote('sftp_deux', $ssh('cle1') . "\nSFTPHostKey $d/rsa") . $hote('sftp_rsa', $ssh('rsa'));
    file_put_contents("$d/proftpd.conf", $conf);
    $cmd = [$bin, '-n', '-q', '-c', "$d/proftpd.conf"];
    $p = demarre($cmd, [], "$d/proftpd.out");
    try {
        attend_port($ports['sftp_rsa']);
    } catch (RuntimeException $e) {
        throw new RuntimeException("ProFTPD n'a pas démarré :\n" . @file_get_contents("$d/proftpd.out") . @file_get_contents("$d/proftpd.log"));
    }
    return ['ports' => $ports, 'racine' => "$d/racine", 'proc' => $p, 'cmd' => $cmd];
}

/** Relais TCP local à débit limité (octets/s), pour ralentir un serveur SFTP. Retourne son port. */
function relais_lent(int $vers, int $debit): int
{
    $port = port_libre();
    $code = <<<'PHP'
        [, $port, $vers, $debit] = $argv;
        $nd = stream_context_create(["socket" => ["tcp_nodelay" => true]]);
        $srv = stream_socket_server("tcp://127.0.0.1:$port", $no, $err, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $nd);
        [$pair, $socks, $credit, $avant] = [[], [(int) $srv => $srv], [], microtime(true)];
        while (true) {
            $t = microtime(true);
            // Crédit plafonné à 0,1 s : une connexion restée inactive ne repart pas à pleine vitesse.
            foreach ($credit as $k => $c) { $credit[$k] = min($debit * 0.1, $c + $debit * ($t - $avant)); }
            $avant = $t;
            $r = array_filter($socks, fn($s) => $s === $srv || $credit[(int) $s] > 0);
            $w = $e = null;
            if (!$r || !@stream_select($r, $w, $e, 0, 5000)) { $r || usleep(5000); continue; }
            foreach ($r as $s) {
                if ($s === $srv) {
                    $a = stream_socket_accept($srv);
                    $b = stream_socket_client("tcp://127.0.0.1:$vers", $no, $err, 5, STREAM_CLIENT_CONNECT, $nd);
                    foreach ([[$a, $b], [$b, $a]] as [$x, $y]) { $pair[(int) $x] = $y; $socks[(int) $x] = $x; $credit[(int) $x] = 0; }
                    continue;
                }
                if (!isset($socks[(int) $s])) { continue; }
                $d = @fread($s, 65536); $o = $pair[(int) $s];
                if ($d === '' || $d === false) { if (feof($s)) { unset($socks[(int) $s], $socks[(int) $o], $credit[(int) $s], $credit[(int) $o]); fclose($s); fclose($o); } continue; }
                $credit[(int) $s] -= strlen($d);
                @fwrite($o, $d);
            }
        }
        PHP;
    demarre([PHP_BINARY, '-n', '-r', $code, '--', (string) $port, (string) $vers, (string) $debit]);
    attend_port($port);
    return $port;
}

/** Arguments PHP « comme sous Windows » : aucun php.ini, seules curl, openssl et sodium sont chargées. */
function php_minimal(string $ca): array
{
    $args = [PHP_BINARY, '-n', '-d', "curl.cainfo=$ca"];
    foreach (['curl', 'openssl', 'sodium'] as $e) {
        if (is_file(ini_get('extension_dir') . "/$e.so")) {
            array_push($args, '-d', "extension=$e");
        }
    }
    return $args;
}

/** vsftpd en anonyme avec écriture ; null s'il n'est pas disponible. */
function vsftpd(string $d, bool $tls): ?array
{
    $bin = getenv('VSFTPD') ?: trouve('vsftpd');
    if (!$bin || posix_getuid() !== 0) {
        return null;
    }
    $nom = $tls ? 'vsftpd-tls' : 'vsftpd';
    $port = port_libre();
    mkdir("$d/$nom/w", 0755, true);
    mkdir("$d/$nom-vide", 0755);
    chown("$d/$nom/w", 'daemon');
    $o = ['listen' => 'YES', 'listen_address' => '127.0.0.1', 'listen_port' => $port, 'background' => 'NO', 'anonymous_enable' => 'YES',
        'local_enable' => 'NO', 'write_enable' => 'YES', 'anon_upload_enable' => 'YES', 'anon_mkdir_write_enable' => 'YES',
        'anon_other_write_enable' => 'YES', 'anon_world_readable_only' => 'NO', 'anon_umask' => '022', 'anon_root' => "$d/$nom",
        'ftp_username' => 'daemon', 'no_anon_password' => 'YES', 'secure_chroot_dir' => "$d/$nom-vide", 'seccomp_sandbox' => 'NO', 'isolate' => 'NO',
        'isolate_network' => 'NO', 'utf8_filesystem' => 'YES', 'xferlog_enable' => 'NO',
        'pasv_min_port' => 40000, 'pasv_max_port' => 60000];
    if ($tls) {
        $o += ['ssl_enable' => 'YES', 'allow_anon_ssl' => 'YES', 'force_anon_data_ssl' => 'YES', 'force_anon_logins_ssl' => 'YES',
            'require_ssl_reuse' => 'YES', 'rsa_cert_file' => "$d/bon.crt", 'rsa_private_key_file' => "$d/bon.key", 'ssl_ciphers' => 'HIGH'];
    }
    file_put_contents("$d/$nom.conf", implode('', array_map(fn($k, $v) => "$k=$v\n", array_keys($o), $o)));
    demarre([$bin, "$d/$nom.conf"], [], "$d/$nom.out");
    attend_port($port);
    return ['port' => $port, 'racine' => "$d/$nom/w"];
}

/** OpenSSH ; null si AEROFTP_TEST_SSH n'est pas défini. */
function openssh(string $d): ?array
{
    $compte = getenv('AEROFTP_TEST_SSH');
    $bin = trouve('sshd');
    if (!$compte || !$bin || posix_getuid() !== 0) {
        return null;
    }
    [$user, $pass] = explode(':', $compte, 2);
    $port = port_libre();
    exec('ssh-keygen -q -t ed25519 -N "" -f ' . escapeshellarg("$d/sshd_cle"));
    file_put_contents("$d/sshd.conf", "Port $port\nListenAddress 127.0.0.1\nHostKey $d/sshd_cle\nPidFile $d/sshd.pid\nUsePAM no\n"
        . "PasswordAuthentication yes\nAllowUsers $user\nSubsystem sftp internal-sftp\nMaxStartups 100\n");
    @mkdir('/run/sshd');
    demarre([$bin, '-D', '-e', '-f', "$d/sshd.conf"], [], "$d/sshd.out");
    attend_port($port);
    $r = "$d/openssh";
    mkdir($r, 0755);
    chown($r, $user);
    return ['port' => $port, 'racine' => $r, 'user' => $user, 'pass' => $pass];
}
