<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Preuve de vie d'un processus : un fichier qu'il garde verrouillé. Le système rend le verrou dès que le
 * processus meurt, même tué net : ni délai d'expiration, ni signal, donc le même code sous Windows.
 */
final class WorkerLock
{
    /** @param resource $h */
    private function __construct(private $h, private string $file)
    {
    }

    private static function file(string $name): string
    {
        return dossier_ftp('workers') . "/$name.verrou";
    }

    /** Null si un autre processus tient déjà ce verrou. */
    public static function acquire(string $name): ?self
    {
        // « e » : non transmis aux processus enfants, qui le garderaient après la mort de leur parent.
        $h = fopen(self::file($name), 'ce');
        for ($i = 0; $h !== false; $i++) {
            if (flock($h, LOCK_EX | LOCK_NB)) {
                return new self($h, self::file($name));
            }
            if ($i >= 20) { // alive() tient le verrou un très court instant
                break;
            }
            usleep(25_000);
        }
        return null;
    }

    public static function alive(string $name): bool
    {
        $h = is_file(self::file($name)) ? @fopen(self::file($name), 're') : false;
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_SH | LOCK_NB);
        fclose($h);
        return !$free;
    }

    public function release(): void
    {
        fclose($this->h);
        @unlink($this->file);
    }

    /** Efface les fichiers laissés par des processus tués. Les récents sont peut-être en cours de création. */
    public static function sweep(): void
    {
        foreach (glob(dossier_ftp('workers') . '/w*.verrou') ?: [] as $f) {
            if (time() - (int) @filemtime($f) > 60 && !self::alive(basename($f, '.verrou'))) {
                @unlink($f);
            }
        }
    }
}
