<?php
declare(strict_types=1);

namespace AeroFTP;

/** Panneau local : fichiers de ce PC, sous le dossier racine choisi dans les réglages. */
final class LocalFiles
{
    private static function root(): string
    {
        return reglages_ftp()['racine'];
    }

    public static function list(string $path): array
    {
        $path = PathGuard::local($path);
        $dir = PathGuard::resolve(self::root(), $path);
        $names = is_dir($dir) ? @scandir($dir) : false;
        if ($names === false) {
            throw new InputException('Dossier introuvable ou illisible sur ce PC.', 404);
        }
        $out = [];
        foreach ($names as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $real = $dir . DIRECTORY_SEPARATOR . $n;
            $valid = PathGuard::validName($n);
            $isDir = is_dir($real);
            $shown = $valid ? $n : (string) preg_replace('/[^\x20-\x7E]/', '?', $n);
            $out[] = ['name' => $shown, 'path' => PathGuard::join($path, $shown), 'is_dir' => $isDir, 'is_link' => self::isLink($real),
                'size' => $isDir ? 0 : (int) @filesize($real), 'mtime' => @filemtime($real) ?: null, 'valid' => $valid];
        }
        return ['path' => $path, 'entries' => ListingParser::sort($out)];
    }

    public static function mkdir(string $path, string $name): void
    {
        $dir = PathGuard::resolve(self::root(), PathGuard::join(PathGuard::local($path), self::name($name)));
        if (file_exists($dir)) {
            throw new InputException('Un élément porte déjà ce nom.', 409);
        }
        if (!@mkdir($dir)) {
            throw new InputException('Création du dossier impossible (droits insuffisants ?).');
        }
    }

    public static function rename(string $path, string $name): void
    {
        $from = self::entry($path);
        $to = dirname($from) . DIRECTORY_SEPARATOR . self::name($name);
        // Changer seulement la casse reste possible sur un disque qui l'ignore.
        if ((file_exists($to) || is_link($to)) && strtolower($from) !== strtolower($to)) {
            throw new InputException('Un élément porte déjà ce nom.', 409);
        }
        if (!@rename($from, $to)) {
            throw new InputException('Renommage impossible (fichier ouvert ou droits insuffisants ?).');
        }
    }

    public static function delete(array $paths): array
    {
        $n = 0;
        $remove = static function (string $p) use (&$remove, &$n): void {
            $link = self::isLink($p);
            if (is_dir($p) && !$link) {
                foreach (@scandir($p) ?: [] as $e) {
                    if ($e !== '.' && $e !== '..') {
                        $remove($p . DIRECTORY_SEPARATOR . $e);
                    }
                }
                $ok = @rmdir($p);
            } else {
                $ok = @unlink($p) || ($link && @rmdir($p)); // un lien vers un dossier se retire par rmdir sous Windows
            }
            if (!$ok) {
                throw new InputException('Suppression impossible (fichier ouvert ou droits insuffisants ?) : ' . PathGuard::base(str_replace('\\', '/', $p)));
            }
            $n++;
        };
        foreach (array_map(static fn($p) => self::entry((string) $p), $paths) as $p) {
            $remove($p);
        }
        return ['deleted' => $n];
    }

    /**
     * Chemin réel d'un élément à renommer ou supprimer. Seul son dossier est résolu : on agit sur un lien
     * lui-même, jamais sur ce qu'il désigne.
     */
    private static function entry(string $path): string
    {
        $path = PathGuard::local($path);
        if ($path === '/') {
            throw new InputException('Le dossier racine ne peut pas être modifié.');
        }
        $name = PathGuard::base($path);
        if (DIRECTORY_SEPARATOR === '\\' && str_contains($name, ':')) {
            throw new InputException('Nom invalide.');
        }
        $p = rtrim(PathGuard::resolve(self::root(), PathGuard::parent($path)), '/\\') . DIRECTORY_SEPARATOR . $name;
        if (!file_exists($p) && !is_link($p)) {
            throw new InputException('Introuvable sur ce PC : ' . $name, 404);
        }
        return $p;
    }

    private static function name(string $name): string
    {
        $name = PathGuard::name($name);
        if (DIRECTORY_SEPARATOR === '\\' && clean_segment($name) !== $name) {
            throw new InputException('Nom interdit par Windows.');
        }
        if (str_contains($name, '\\')) {
            throw new InputException('Nom invalide.');
        }
        return $name;
    }

    /** Lien symbolique, ou jonction Windows (que is_link ne reconnaît pas toujours). */
    private static function isLink(string $p): bool
    {
        if (is_link($p)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\' || !is_dir($p)) {
            return false;
        }
        $here = realpath(dirname($p));
        $real = realpath($p);
        return $here === false || $real === false
            || strcasecmp(rtrim($here, '\\') . '\\' . substr($p, (int) strrpos($p, '\\') + 1), $real) !== 0;
    }
}
