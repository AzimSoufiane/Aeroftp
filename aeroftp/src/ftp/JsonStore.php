<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Fichier JSON partagé entre plusieurs processus : verrou flock sur « fichier.lock » et écriture
 * atomique. Contrairement à write_json(), une écriture incomplète (disque plein) ne remplace jamais
 * l'ancien contenu.
 */
final class JsonStore
{
    public static function read(string $file): array
    {
        return self::locked($file, LOCK_SH, static fn() => read_json($file));
    }

    /** Lit, modifie ($fn reçoit les données par référence) puis réécrit sous verrou exclusif. */
    public static function update(string $file, callable $fn): mixed
    {
        return self::locked($file, LOCK_EX, static function () use ($file, $fn) {
            $data = read_json($file);
            $result = $fn($data);
            self::write($file, $data);
            return $result;
        });
    }

    /** Exécute $fn sous le verrou « $file.lock » (LOCK_SH ou LOCK_EX). */
    public static function locked(string $file, int $mode, callable $fn): mixed
    {
        $lock = @fopen($file . '.lock', 'ce');
        if ($lock === false || !flock($lock, $mode)) {
            throw new \RuntimeException('Verrou impossible sur ' . basename($file));
        }
        try {
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        $n = @file_put_contents($tmp, $json);
        umask($old);
        if ($n !== strlen($json)) {
            @unlink($tmp);
            throw new \RuntimeException('Écriture impossible (disque plein ?) : ' . basename($file));
        }
        // Windows : le renommage échoue tant qu'un antivirus ou une lecture tient le fichier ouvert.
        for ($i = 0; !@rename($tmp, $file); $i++) {
            if ($i >= 20) {
                @unlink($tmp);
                throw new \RuntimeException('Remplacement impossible : ' . basename($file));
            }
            usleep(25_000);
        }
    }
}
