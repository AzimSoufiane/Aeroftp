<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Protection contre la traversée de dossiers et l'injection de commandes FTP.
 * Tout chemin venant de l'interface ou d'un serveur passe par ici. Les chemins sont « virtuels » :
 * absolus, séparés par « / », sans « .. » (/docs/a.pdf).
 */
final class PathGuard
{
    public const MAX_PATH = 4000;
    public const MAX_NAME = 255;

    /** Chemin distant. « \ » est un caractère normal sous Unix : il n'est pas converti. */
    public static function remote(string $path): string
    {
        return self::clean($path);
    }

    /** Chemin du panneau local, relatif à son dossier racine. « \ » vaut « / » (Windows). */
    public static function local(string $path): string
    {
        return self::clean(str_replace('\\', '/', $path));
    }

    private static function clean(string $path): string
    {
        // CR, LF et NUL couperaient la commande FTP en deux.
        if (preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InputException('Chemin invalide (caractères interdits).');
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new InputException('Chemin invalide (« .. » interdit).');
            }
            if (strlen($seg) > self::MAX_NAME) {
                throw new InputException('Nom trop long.');
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        if (strlen($norm) > self::MAX_PATH) {
            throw new InputException('Chemin trop long.');
        }
        return $norm;
    }

    /** Nom isolé (création, renommage). */
    public static function name(string $name): string
    {
        if (!self::validName($name) || trim($name) === '') {
            throw new InputException('Nom invalide.');
        }
        return $name;
    }

    /** Un nom reçu d'un serveur est-il utilisable sans risque ? */
    public static function validName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strlen($name) <= self::MAX_NAME
            && preg_match('//u', $name) === 1 && !preg_match('#[/\x00-\x1F\x7F]#', $name);
    }

    public static function join(string $dir, string $name): string
    {
        return rtrim($dir, '/') . '/' . $name;
    }

    /** Dossier parent et dernier segment, sans dirname()/basename() (sensibles à la plateforme). */
    public static function parent(string $path): string
    {
        $i = (int) strrpos($path, '/');
        return $i === 0 ? '/' : substr($path, 0, $i);
    }

    public static function base(string $path): string
    {
        return substr($path, (int) strrpos($path, '/') + 1);
    }

    /**
     * Chemin réel d'un chemin virtuel local sous $root ; refuse toute sortie, y compris par un
     * lien symbolique ou une jonction Windows.
     */
    public static function resolve(string $root, string $virtual): string
    {
        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new InputException('Dossier local introuvable : ' . $root, 404);
        }
        $rel = self::local($virtual);
        if (DIRECTORY_SEPARATOR === '\\' && str_contains($rel, ':')) {
            throw new InputException('Chemin invalide (« : » interdit sous Windows).'); // flux NTFS
        }
        $base = rtrim($realRoot, '/\\');
        $full = $rel === '/' ? $realRoot : $base . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        // Premier ancêtre existant : son emplacement réel doit rester sous la racine.
        $probe = $full;
        while (!file_exists($probe)) {
            if (is_link($probe)) {
                throw new InputException('Lien symbolique cassé : ' . basename($probe), 403);
            }
            $up = dirname($probe);
            if ($up === $probe) {
                break;
            }
            $probe = $up;
        }
        $real = realpath($probe);
        if ($real === false || !self::within($real, $base)) {
            throw new InputException('Accès refusé : cet élément est hors du dossier local choisi.', 403);
        }
        return $full;
    }

    private static function within(string $child, string $base): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') { // système de fichiers insensible à la casse
            [$child, $base] = [strtolower($child), strtolower($base)];
        }
        return $child === $base || $base === '' || str_starts_with($child, $base . DIRECTORY_SEPARATOR);
    }
}
