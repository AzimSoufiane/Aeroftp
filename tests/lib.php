<?php
/** Mini-outillage de test AeroFTP (PHP pur, aucune dépendance). */
declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false; // erreur masquée par « @ »
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

$GLOBALS['resultats'] = ['ok' => 0, 'ko' => 0, 'ignores' => 0];

final class TestIgnore extends RuntimeException
{
}

function test(string $nom, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['resultats']['ok']++;
        echo "  ✔ $nom\n";
    } catch (TestIgnore $e) {
        $GLOBALS['resultats']['ignores']++;
        echo "  – $nom (ignoré : {$e->getMessage()})\n";
    } catch (Throwable $e) {
        $GLOBALS['resultats']['ko']++;
        echo "  ✘ $nom\n      " . get_class($e) . ' : ' . $e->getMessage() . "\n      " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}

function egal(mixed $attendu, mixed $obtenu, string $msg = ''): void
{
    if ($attendu !== $obtenu) {
        throw new RuntimeException(($msg !== '' ? "$msg : " : '') . 'attendu ' . var_export($attendu, true) . ', obtenu ' . var_export($obtenu, true));
    }
}

/** Vérifie qu'une exception est levée ; la retourne pour examen. */
function leve(callable $fn, string $classe = Throwable::class): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $classe) {
            return $e;
        }
        throw new RuntimeException('exception inattendue ' . get_class($e) . ' : ' . $e->getMessage());
    }
    throw new RuntimeException("aucune exception $classe levée");
}

/** Bilan sur la dernière ligne, lu par run.php ; code de sortie 1 en cas d'échec. */
function bilan(): never
{
    $r = $GLOBALS['resultats'];
    echo "@@ {$r['ok']} {$r['ko']} {$r['ignores']}\n";
    exit($r['ko'] > 0 ? 1 : 0);
}

/** Dossier temporaire supprimé à la fin du processus. */
function dossier_temp(): string
{
    $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aeroftp-test-' . bin2hex(random_bytes(5));
    mkdir($d, 0700, true);
    $pid = getmypid();
    register_shutdown_function(static function () use ($d, $pid): void {
        if (getmypid() === $pid) {
            efface($d);
        }
    });
    return $d;
}

function efface(string $p): void
{
    if (is_dir($p) && !is_link($p)) {
        foreach (scandir($p) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                efface($p . DIRECTORY_SEPARATOR . $e);
            }
        }
        @rmdir($p);
    } else {
        @unlink($p);
    }
}

function port_libre(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}

function attend_port(int $port, float $max = 10.0): void
{
    $fin = microtime(true) + $max;
    while (microtime(true) < $fin) {
        $s = @stream_socket_client("tcp://127.0.0.1:$port", $no, $err, 0.5);
        if ($s) {
            fclose($s);
            return;
        }
        usleep(50_000);
    }
    throw new RuntimeException("Le port $port ne répond pas.");
}

/** Lance un processus en arrière-plan, arrêté à la fin des tests. @return resource */
function demarre(array $cmd, array $env = [], ?string $journal = null)
{
    $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $sortie = ['file', $journal ?? $nul, 'a'];
    $p = proc_open($cmd, [['file', $nul, 'r'], $sortie, $sortie], $pipes, null, $env + getenv());
    if (!is_resource($p)) {
        throw new RuntimeException('Lancement impossible : ' . $cmd[0]);
    }
    register_shutdown_function(static fn() => arrete($p));
    return $p;
}

function arrete($p): void
{
    if (is_resource($p)) {
        @proc_terminate($p);
        @proc_close($p);
    }
}
