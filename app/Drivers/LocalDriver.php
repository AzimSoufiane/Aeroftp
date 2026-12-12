<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;

/**
 * Espace de travail de l'utilisateur sur le serveur (panneau « Mon espace »).
 * Tous les chemins sont virtuels (« /docs/a.pdf ») et résolus sous la racine de l'utilisateur
 * par PathGuard : aucune sortie possible de cette racine.
 */
final class LocalDriver
{
    public function __construct(private string $root)
    {
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            throw new HttpException('Impossible de créer l\'espace de stockage.', 500);
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public function real(string $path): string
    {
        return PathGuard::resolve($this->root, $path);
    }

    public function list(string $path): array
    {
        $dir = $this->real($path);
        if (!is_dir($dir)) {
            throw new HttpException('Dossier introuvable.', 404);
        }
        $out = [];
        foreach (new \DirectoryIterator($dir) as $item) {
            if ($item->isDot() || $item->isLink()) {
                continue;
            }
            $out[] = [
                'name' => $item->getFilename(),
                'path' => ListingParser::join($path, $item->getFilename()),
                'is_dir' => $item->isDir(),
                'size' => $item->isDir() ? 0 : $item->getSize(),
                'mtime' => $item->getMTime(),
                'perms' => ListingParser::modeString($item->getPerms() & 0777, $item->isDir()),
                'is_link' => false,
            ];
        }
        return ListingParser::sort($out);
    }

    public function stat(string $path): ?array
    {
        $real = $this->real($path);
        if (!file_exists($real)) {
            return null;
        }
        return [
            'name' => basename($path), 'path' => $path, 'is_dir' => is_dir($real),
            'size' => is_dir($real) ? 0 : (int) filesize($real), 'mtime' => (int) filemtime($real),
            'perms' => null, 'is_link' => false,
        ];
    }

    public function exists(string $path): bool
    {
        return file_exists($this->real($path));
    }

    public function mkdir(string $path, bool $parents = false): void
    {
        $real = $this->real($path);
        if (is_dir($real)) {
            if ($parents) {
                return;
            }
            throw new HttpException('Ce dossier existe déjà.', 409);
        }
        if (file_exists($real)) {
            throw new HttpException('Un fichier porte déjà ce nom.', 409);
        }
        if (!@mkdir($real, 0750, $parents)) {
            throw new HttpException('Création du dossier impossible.', 500);
        }
    }

    public function rename(string $from, string $to): void
    {
        if ($from === '/' || PathGuard::isWithin($to, $from)) {
            throw new HttpException('Impossible de déplacer un dossier dans lui-même.', 400);
        }
        $src = $this->real($from);
        $dst = $this->real($to);
        if (!file_exists($src)) {
            throw new HttpException('Élément introuvable.', 404);
        }
        if (file_exists($dst)) {
            throw new HttpException('Un élément porte déjà ce nom à la destination.', 409);
        }
        if (!is_dir(dirname($dst))) {
            throw new HttpException('Dossier de destination introuvable.', 404);
        }
        if (!@rename($src, $dst)) {
            throw new HttpException('Renommage impossible.', 500);
        }
    }

    /** Supprime un fichier ou un dossier (récursivement). */
    public function delete(string $path): void
    {
        if ($path === '/') {
            throw new HttpException('La racine ne peut pas être supprimée.', 400);
        }
        $real = $this->real($path);
        if (!file_exists($real)) {
            throw new HttpException('Élément introuvable.', 404);
        }
        if (is_dir($real)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($real);
        } else {
            unlink($real);
        }
    }

    /** Nom libre « nom (1).ext » dans le même dossier. */
    public function freeName(string $path): string
    {
        $dir = PathGuard::parent($path);
        $name = basename($path);
        $dot = strrpos($name, '.');
        [$base, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
        for ($i = 1; ; $i++) {
            $candidate = ListingParser::join($dir, "$base ($i)$ext");
            if (!$this->exists($candidate)) {
                return $candidate;
            }
        }
    }

    /** Parcours en largeur : liste des fichiers sous $path (chemins virtuels). */
    public function walk(string $path): array
    {
        $files = [];
        $dirs = [];
        $queue = [$path];
        while ($queue) {
            $current = array_shift($queue);
            foreach ($this->list($current) as $e) {
                if ($e['is_dir']) {
                    $queue[] = $e['path'];
                    $dirs[] = $e['path'];
                } else {
                    $files[] = $e;
                }
            }
        }
        return ['files' => $files, 'dirs' => $dirs];
    }
}
