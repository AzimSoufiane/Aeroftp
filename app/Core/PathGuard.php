<?php
declare(strict_types=1);

namespace AeroFTP\Core;

/**
 * Protection contre la traversée de répertoires et l'injection de commandes.
 * Tout chemin fourni par l'utilisateur passe par normalize() avant usage.
 */
final class PathGuard
{
    public const MAX_PATH = 1024;
    public const MAX_NAME = 255;

    /**
     * Normalise un chemin virtuel : '/a/b/c'. Les '..' sont refusés (pas résolus) pour
     * l'espace local ; $allowParent les résout lexicalement (navigation distante).
     */
    public static function normalize(string $path, bool $allowParent = false): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new HttpException('Chemin invalide (caractères de contrôle).');
        }
        $path = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (!$allowParent) {
                    throw new HttpException('Chemin invalide (« .. » interdit).');
                }
                array_pop($parts);
                continue;
            }
            if (strlen($seg) > self::MAX_NAME) {
                throw new HttpException('Nom trop long.');
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        if (strlen($norm) > self::MAX_PATH) {
            throw new HttpException('Chemin trop long.');
        }
        return $norm;
    }

    /** Valide un nom de fichier ou dossier isolé (renommage, création, envoi). */
    public static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..'
            || strlen($name) > self::MAX_NAME
            || preg_match('#[/\\\\\x00-\x1F\x7F]#', $name)
            || !mb_check_encoding($name, 'UTF-8')) {
            throw new HttpException('Nom de fichier invalide.');
        }
        return $name;
    }

    public static function join(string $dir, string $name): string
    {
        return self::normalize(rtrim($dir, '/') . '/' . self::name($name));
    }

    public static function parent(string $path): string
    {
        $p = dirname($path);
        return $p === '.' || $p === '\\' ? '/' : $p;
    }

    /**
     * Résout un chemin virtuel sous $root et vérifie qu'il ne s'en échappe pas,
     * y compris via un lien symbolique.
     */
    public static function resolve(string $root, string $virtual): string
    {
        $root = rtrim($root, '/');
        $full = $root . self::normalize($virtual);
        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new HttpException('Espace de stockage introuvable.', 500);
        }
        // Remonte jusqu'au premier ancêtre existant et vérifie son emplacement réel.
        $probe = $full;
        while (!file_exists($probe) && $probe !== $root && $probe !== dirname($probe)) {
            $probe = dirname($probe);
        }
        $real = realpath($probe);
        if ($real === false || ($real !== $realRoot && !str_starts_with($real, $realRoot . '/'))) {
            throw new HttpException('Accès refusé.', 403);
        }
        if (is_link($full)) {
            throw new HttpException('Les liens symboliques ne sont pas pris en charge.', 403);
        }
        return $full;
    }

    /** Vrai si $child est $parent ou l'un de ses descendants. */
    public static function isWithin(string $child, string $parent): bool
    {
        return $child === $parent || str_starts_with($child, rtrim($parent, '/') . '/');
    }
}
