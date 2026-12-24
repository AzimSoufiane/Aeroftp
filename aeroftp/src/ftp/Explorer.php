<?php
declare(strict_types=1);

namespace AeroFTP;

/** Opérations sur un serveur demandées par l'interface, et préparation des transferts de dossiers. */
final class Explorer
{
    public const ACTIONS = ['host_key', 'test', 'list', 'mkdir', 'rename', 'delete', 'download', 'upload', 'local_delete'];
    public const MAX_FILES = 20000;

    /** @var string[] éléments laissés de côté (liens, noms inutilisables), signalés à l'utilisateur */
    private array $ignored = [];

    public function __construct(private array $site, private ProtocolDriver $driver)
    {
    }

    public function run(string $action, array $a): array
    {
        $path = static fn(string $k) => PathGuard::remote((string) ($a[$k] ?? '/'));
        switch ($action) {
            case 'test':
                return $this->driver->connect();
            case 'list':
                // Sans chemin : dossier de départ du site, sinon celui où le serveur nous place.
                $dir = ($a['path'] ?? '') !== '' ? $path('path') : ($this->site['remote_dir'] ?: $this->driver->connect()['home']);
                return ['path' => $dir, 'entries' => $this->driver->list($dir)];
            case 'mkdir':
                $this->driver->mkdir(PathGuard::join($path('path'), PathGuard::name((string) ($a['name'] ?? ''))));
                return [];
            case 'rename':
                $from = $path('path');
                $this->driver->rename($from, PathGuard::join(PathGuard::parent($from), PathGuard::name((string) ($a['name'] ?? ''))));
                return [];
            case 'delete':
                return $this->delete($this->paths($a));
            case 'download':
                return $this->download($this->paths($a), $a);
            case 'upload':
                return $this->upload($this->paths($a), $a);
        }
        throw new InputException('Action inconnue.');
    }

    private function paths(array $a): array
    {
        $paths = array_filter((array) ($a['paths'] ?? []), 'is_string');
        if (!$paths) {
            throw new InputException('Aucun élément choisi.');
        }
        return array_values($paths);
    }

    private function entry(string $path): array
    {
        return $this->driver->stat($path) ?? throw new DriverException("Introuvable sur le serveur : $path", DriverException::NOT_FOUND);
    }

    private static function limit(int $n): void
    {
        if ($n > self::MAX_FILES) {
            throw new InputException('Trop de fichiers (20 000 maximum par opération).', 413);
        }
    }

    private function summary(int $files): array
    {
        return ['files' => $files, 'ignored' => count($this->ignored), 'examples' => array_slice($this->ignored, 0, 5)];
    }

    /** Un lien est supprimé lui-même ; le dossier qu'il désigne n'est jamais parcouru. */
    private function delete(array $paths): array
    {
        $n = 0;
        $remove = function (array $e) use (&$remove, &$n): void {
            if (!$e['valid']) {
                throw new DriverException('Nom inutilisable, suppression impossible : ' . $e['name']);
            }
            self::limit(++$n);
            $dir = $e['is_dir'] && !$e['is_link'];
            if ($dir) {
                foreach ($this->driver->list($e['path']) as $child) {
                    $remove($child);
                }
            }
            $this->driver->delete($e['path'], $dir);
        };
        foreach ($paths as $p) {
            $remove($this->entry(PathGuard::remote($p)));
        }
        return ['deleted' => $n];
    }

    /** Parcourt les dossiers distants, crée les dossiers locaux (même vides) et met les fichiers en file. */
    private function download(array $paths, array $a): array
    {
        $root = reglages_ftp()['racine'];
        $target = PathGuard::local((string) ($a['to'] ?? '/'));
        if (!is_dir(PathGuard::resolve($root, $target))) {
            throw new InputException('Dossier de destination introuvable sur ce PC.', 404);
        }
        [$rows, $dirs, $taken] = [[], [], []];
        $walk = function (array $e, string $to, int $depth) use (&$walk, &$rows, &$dirs, &$taken): void {
            if (!$e['valid'] || $e['is_link'] || $depth > 100) {
                $this->ignored[] = $e['path'];
                return;
            }
            if (!$e['is_dir'] && str_ends_with($e['name'], TransferEngine::SUFFIX)) {
                return; // reste d'un envoi en cours
            }
            $dest = self::localName($to, $e['name'], $taken);
            if (!$e['is_dir']) {
                $rows[] = ['direction' => 'get', 'source' => $e['path'], 'dest' => $dest, 'size' => $e['size']];
                self::limit(count($rows));
                return;
            }
            $dirs[] = $dest;
            self::limit(count($dirs));
            foreach ($this->driver->list($e['path']) as $child) {
                $walk($child, $dest, $depth + 1);
            }
        };
        foreach ($paths as $p) {
            $walk($this->entry(PathGuard::remote($p)), $target, 0);
        }
        foreach ($dirs as $d) {
            $real = PathGuard::resolve($root, $d);
            if (!is_dir($real) && !@mkdir($real, 0777, true) && !is_dir($real)) {
                throw new DriverException("Création du dossier local impossible : $d", DriverException::LOCAL);
            }
        }
        return $this->enqueue($rows, $root, $a);
    }

    /** Nom valable sur ce PC ; deux noms distants différents ne doivent pas tomber sur le même fichier. */
    private static function localName(string $dir, string $name, array &$taken): string
    {
        $folds = PHP_OS_FAMILY === 'Windows' || PHP_OS_FAMILY === 'Darwin'; // disques insensibles à la casse
        if (PHP_OS_FAMILY === 'Windows') {
            $name = clean_segment($name) ?? '_';
        }
        $key = static fn(string $p) => $folds ? strtolower($p) : $p;
        $path = PathGuard::join($dir, $name);
        if (isset($taken[$key($path)])) {
            $path = TransferEngine::freeName($path, static fn(string $p) => isset($taken[$key($p)]));
        }
        $taken[$key($path)] = true;
        return $path;
    }

    /** Parcourt les dossiers locaux, crée les dossiers distants (même vides) et met les fichiers en file. */
    private function upload(array $paths, array $a): array
    {
        $root = reglages_ftp()['racine'];
        $target = PathGuard::remote((string) ($a['to'] ?? '/'));
        [$rows, $dirs] = [[], []];
        $walk = function (string $virtual, string $to, int $depth) use (&$walk, &$rows, &$dirs, $root): void {
            $real = PathGuard::resolve($root, $virtual);
            $dest = PathGuard::join($to, PathGuard::base($virtual));
            if (is_file($real) && !str_ends_with($real, TransferEngine::SUFFIX)) {
                $rows[] = ['direction' => 'put', 'source' => $virtual, 'dest' => $dest, 'size' => (int) filesize($real)];
                self::limit(count($rows));
            } elseif (is_dir($real)) {
                $names = @scandir($real);
                if ($names === false) {
                    throw new DriverException("Lecture impossible du dossier : $virtual", DriverException::LOCAL);
                }
                $dirs[] = $dest;
                self::limit(count($dirs));
                foreach ($names as $n) {
                    if ($n === '.' || $n === '..') {
                        continue;
                    }
                    // Un lien vers un dossier peut boucler ou sortir du dossier choisi.
                    if (!PathGuard::validName($n) || $depth > 100 || is_link($real . DIRECTORY_SEPARATOR . $n)) {
                        $this->ignored[] = (string) preg_replace('/[^\x20-\x7E]/', '?', PathGuard::join($virtual, $n));
                        continue;
                    }
                    $walk(PathGuard::join($virtual, $n), $dest, $depth + 1);
                }
            }
        };
        foreach ($paths as $p) {
            $p = PathGuard::local($p);
            if ($p === '/' || !file_exists(PathGuard::resolve($root, $p))) {
                throw new InputException("Introuvable sur ce PC : $p", 404);
            }
            $walk($p, $target, 0);
        }
        $engine = new TransferEngine($this->driver);
        foreach ($dirs as $d) {
            $engine->ensureDir($d);
        }
        return $this->enqueue($rows, $root, $a);
    }

    private function enqueue(array $rows, string $root, array $a): array
    {
        SiteBlock::clear($this->site['id']);
        Transfer::create($rows, ['site_id' => $this->site['id'], 'racine' => $root, 'policy' => (string) ($a['policy'] ?? 'newer')]);
        return $this->summary(count($rows));
    }
}
