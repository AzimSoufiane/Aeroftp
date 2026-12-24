<?php
/**
 * Interface dans un vrai navigateur (Chromium piloté par Playwright) : onglet FTP contre de vrais serveurs,
 * et onglet PC à PC entre deux AeroFTP. Facultatif : npm install playwright && npx playwright install chromium
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/serveurs.php';

echo "Navigateur\n";
exec('node -e "require(\'playwright\')" 2>&1', $x, $code);
if ($code !== 0 || !function_exists('posix_getuid') || !trouve('proftpd')) {
    test('suite', fn() => throw new TestIgnore('nécessite Linux, ProFTPD, Node.js et Playwright'));
    bilan();
}
$d = dossier_temp();
$app = dirname(__DIR__) . '/aeroftp';
certificats($d);
$pro = proftpd($d);
$php = php_minimal("$d/ca.crt");
$opt = ['-d', 'post_max_size=64M', '-d', 'enable_post_data_reading=0', '-d', 'memory_limit=512M', '-d', 'max_execution_time=0', '-d', 'display_errors=0'];
$pc = [];
foreach (['a' => $php, 'b' => [PHP_BINARY, '-n']] as $n => $bin) { // b : sans extension
    $port = port_libre();
    mkdir("$d/$n/Downloads", 0755, true);
    $env = ['AEROFTP_PORT' => (string) $port, 'AEROFTP_DATA' => "$d/data-$n", 'HOME' => "$d/$n", 'USERPROFILE' => "$d/$n", 'PHP_CLI_SERVER_WORKERS' => ''];
    demarre([...$bin, ...$opt, '-S', "127.0.0.1:$port", '-t', "$app/public", "$app/public/index.php"], $env, "$d/$n.log");
    attend_port($port);
    $pc[$n] = ['port' => $port, 'dossier' => "$d/$n", 'env' => $env];
}
$service = demarre([...$php, "$app/bin/ftp-worker.php"], $pc['a']['env'], "$d/service.out");
$conf = ['a' => $pc['a'], 'b' => $pc['b'], 'ports' => $pro['ports'], 'racine' => $pro['racine'], 'compte' => COMPTE, 'passe' => MOT_DE_PASSE,
    'pid' => proc_get_status($service)['pid'], 'captures' => getenv('AEROFTP_CAPTURES') ?: null,
    'empreinte' => explode(' ', (string) exec('ssh-keygen -lf ' . escapeshellarg("$d/cle1.pub")))[1]];
file_put_contents("$d/conf.json", json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
passthru('node ' . escapeshellarg(__DIR__ . '/interface.js') . ' ' . escapeshellarg("$d/conf.json") . ' 2>&1', $code);
// Les workers s'arrêtent d'eux-mêmes ; attendre leur fin avant d'effacer le dossier de test.
arrete($service);
$fin = microtime(true) + 10;
while (microtime(true) < $fin && array_filter(glob("$d/data-a/ftp/workers/w*.verrou"), fn($f) => flock(fopen($f, 'r'), LOCK_SH | LOCK_NB) === false)) {
    usleep(100_000);
}
usleep(300_000);
$journal = file_get_contents("$d/a.log") . file_get_contents("$d/b.log") . @file_get_contents("$d/data-a/ftp/workers.log");
if (preg_match('/PHP (Warning|Fatal|Deprecated|Notice).*|AeroFTP : .*/', $journal, $m)) {
    echo "  ✘ erreur PHP : $m[0]\n";
    $code = 1;
}
exit($code);
