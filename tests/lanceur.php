<?php
/** Le lanceur aeroftp.sh démarre tout, et n'oublie rien derrière lui. (AeroFTP.bat est essayé par release.yml.) */
declare(strict_types=1);

require __DIR__ . '/lib.php';

echo "Lanceur\n";
if (!function_exists('posix_kill') || PHP_OS_FAMILY === 'Windows') {
    test('aeroftp.sh', fn() => throw new TestIgnore('Linux et macOS seulement'));
    bilan();
}
$d = dossier_temp();
$copie = function (string $de, string $vers) use (&$copie): void {
    mkdir($vers, 0755, true);
    foreach (array_diff(scandir($de), ['.', '..', 'data', 'php']) as $n) {
        is_dir("$de/$n") ? $copie("$de/$n", "$vers/$n") : copy("$de/$n", "$vers/$n");
    }
};
$copie(dirname(__DIR__) . '/aeroftp', "$d/app é/aeroftp"); // accent et espace dans le chemin
copy(dirname(__DIR__) . '/aeroftp.sh', "$d/app é/aeroftp.sh");
file_put_contents("$d/php-nu", "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " -n \"\$@\"\n");
chmod("$d/php-nu", 0755);

$essai = function (string $php) use ($d): array {
    $port = port_libre();
    $journal = "$d/journal-$port";
    $p = demarre(['bash', "$d/app é/aeroftp.sh"], ['PHP' => $php, 'AEROFTP_PORT' => (string) $port, 'AEROFTP_UDP_PORT' => (string) port_libre(), 'AEROFTP_NO_BROWSER' => '1', 'HOME' => $d], $journal);
    attend_port($port);
    preg_match('/aeroftp-token" content="([0-9a-f]{64})"/', (string) file_get_contents("http://127.0.0.1:$port/"), $m);
    $lit = fn(string $r) => json_decode((string) file_get_contents("http://127.0.0.1:$port$r", false, stream_context_create(['http' => ['header' => "X-AeroFTP-Token: $m[1]"]])), true);
    $fin = microtime(true) + 8;
    do {
        usleep(200_000);
        $ftp = $lit('/api/ftp/state');
    } while (microtime(true) < $fin && ($ftp['available'] ?? false) && !$ftp['running']);
    $pc = $lit('/p/hello');
    // Ctrl+C : le terminal prévient tout le groupe ; ici, arrêter le serveur suffit à terminer le lanceur.
    exec('pkill -f ' . escapeshellarg("0.0.0.0:$port -t public"));
    proc_close($p);
    return [$ftp, $pc, (string) file_get_contents($journal)];
};
$restants = function () use ($d): int {
    exec('pgrep -f ' . escapeshellarg(basename($d) . '/app') . ' | grep -vx ' . getmypid(), $l);
    return count(array_filter($l, fn($pid) => is_dir("/proc/$pid") && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), '--enfant')));
};

test('interface, découverte et service de transfert démarrent, puis s\'arrêtent ensemble', function () use ($essai, $restants) {
    if (array_diff(['curl', 'openssl', 'sodium'], get_loaded_extensions())) {
        throw new TestIgnore('extensions curl, openssl ou sodium absentes');
    }
    [$ftp, $pc] = $essai(PHP_BINARY);
    egal([true, true, 'aeroftp'], [$ftp['available'], $ftp['running'], $pc['app']]);
    for ($i = 0; $i < 40 && $restants() > 0; $i++) {
        usleep(100_000);
    }
    egal(0, $restants(), 'workers restants');
});
test('sans extension : PC à PC démarre, le terminal dit ce qui manque', function () use ($essai, $d) {
    [$ftp, $pc, $journal] = $essai("$d/php-nu");
    egal([false, 'aeroftp', true], [$ftp['available'], $pc['app'], str_contains($journal, 'client FTP indisponible')]);
});
bilan();
