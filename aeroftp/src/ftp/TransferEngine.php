<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Transfère un fichier : écrit dans un fichier temporaire à côté de la destination, reprend là où il
 * s'était arrêté, vérifie la taille (et le SHA-256 si le serveur sait le calculer), puis renomme.
 *
 * $save(array $champs): bool enregistre l'avancement et retourne false s'il faut s'arrêter.
 */
final class TransferEngine
{
    public const SUFFIX = '.aeropart';
    private const SYNC = 2.0; // secondes entre deux points de reprise écrits sur le disque

    /** @var array<string, true> dossiers distants déjà vérifiés */
    private array $dirs = [];

    public function __construct(private ProtocolDriver $driver)
    {
    }

    /** Nom temporaire, unique à ce transfert, dans le même dossier pour que le renommage soit immédiat. */
    public static function part(array $t, string $dest): string
    {
        return PathGuard::join(PathGuard::parent($dest), utf8_cut(PathGuard::base($dest), 200) . ".{$t['id']}" . self::SUFFIX);
    }

    /** @return array{state:string, error:?string, verified:?string} */
    public function run(array $t, callable $save): array
    {
        return $t['direction'] === 'get' ? $this->get($t, $save) : $this->put($t, $save);
    }

    /** Efface le fichier partiel d'un transfert annulé. */
    public function clean(array $t): void
    {
        if ($t['direction'] === 'put') {
            $part = self::part($t, $t['dest']);
            if ($this->driver->stat($part) !== null) {
                $this->driver->delete($part);
            }
        } else {
            self::cleanLocal($t);
        }
    }

    public static function cleanLocal(array $t): void
    {
        @unlink(PathGuard::resolve($t['racine'], self::part($t, $t['dest'])));
    }

    private static function result(string $state, ?string $error = null, ?string $verified = null): array
    {
        return ['state' => $state, 'error' => $error, 'verified' => $verified];
    }

    private static function need(bool $continue): void
    {
        if (!$continue) {
            throw new DriverException('Transfert annulé.', DriverException::CANCELLED);
        }
    }

    /**
     * Politique de conflit, appliquée une seule fois : une reprise garde la décision du premier passage.
     * Retourne la raison si le fichier est ignoré, sinon null ($dest peut avoir changé).
     */
    private static function decide(array $t, ?array $existing, ?int $mtime, string &$dest, callable $exists): ?string
    {
        if ($existing === null) {
            return null;
        }
        if ($t['policy'] === 'rename') {
            $dest = self::freeName($dest, $exists);
            return null;
        }
        if ($t['policy'] === 'skip') {
            return 'Existe déjà.';
        }
        if ($existing['is_dir']) {
            throw new DriverException('Un dossier porte déjà ce nom : ' . $dest, DriverException::EXISTS);
        }
        if ($t['policy'] === 'newer') {
            if ($mtime === null || $existing['mtime'] === null) {
                return 'Existe déjà, et sa date est inconnue : non écrasé.';
            }
            if ($mtime <= $existing['mtime'] + 2) { // certains disques arrondissent la date à 2 secondes
                return 'La version existante est aussi récente.';
            }
        }
        return null;
    }

    public static function freeName(string $path, callable $exists): string
    {
        $name = PathGuard::base($path);
        $dot = strrpos($name, '.');
        [$stem, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
        for ($i = 1; ; $i++) {
            $p = PathGuard::join(PathGuard::parent($path), "$stem ($i)$ext");
            if (!$exists($p)) {
                return $p;
            }
        }
    }

    /** Suivi d'un transfert : débit, temps restant, et point de reprise pour un fichier local $fh. */
    private static function meter(int $start, int $size, callable $save, $fh = null): \Closure
    {
        $meter = new Telemetry();
        $done = $start;
        $sync = hrtime(true) / 1e9;
        return static function (int $n) use (&$done, &$sync, $start, $size, $save, $meter, $fh): bool {
            $done += $n;
            if (!$meter->add($n)) {
                return true;
            }
            $f = ['done' => min($done, $size), 'rate' => (int) $meter->rate, 'eta' => $meter->eta($size - $done)];
            if ($done > $start) {
                $f['attempts'] = 0; // le transfert avance : les échecs précédents ne comptent plus
            }
            if ($fh !== null && hrtime(true) / 1e9 - $sync >= self::SYNC) {
                $f['offset'] = self::sync($fh);
                $sync = hrtime(true) / 1e9;
            }
            return $save($f);
        };
    }

    /** Écrit réellement sur le disque : après une coupure de courant, les octets annoncés seront là. */
    private static function sync($fh): int
    {
        if (!fflush($fh) || !fsync($fh)) {
            throw new DriverException('Écriture impossible sur ce PC (disque plein ?).', DriverException::LOCAL);
        }
        return (int) ftell($fh);
    }

    // ------------------------------------------------------------------ serveur → ce PC

    private function get(array $t, callable $save): array
    {
        $local = static fn(string $virtual) => PathGuard::resolve($t['racine'], $virtual);
        $exists = static function (string $virtual) use ($local): bool {
            clearstatcache();
            return file_exists($local($virtual));
        };
        [$dest, $src] = [$t['dest'], $t['source']];
        $part = $local(self::part($t, $dest));
        clearstatcache();
        // Arrêté juste après la mise en place du fichier : il n'y a plus rien à faire.
        if ($t['phase'] === 'commit' && !file_exists($part) && is_file($local($dest)) && filesize($local($dest)) === $t['size']) {
            return self::result('done', null, $t['verified']);
        }
        $remote = $this->driver->stat($src);
        if ($remote === null) {
            throw new DriverException('Fichier introuvable sur le serveur.', DriverException::NOT_FOUND);
        }
        if ($remote['is_dir']) {
            throw new DriverException('Ce n\'est pas un fichier.');
        }
        [$size, $mtime] = [$remote['size'], $remote['mtime']];

        if (!$t['decided']) {
            $f = $local($dest);
            $existing = file_exists($f) ? ['is_dir' => is_dir($f), 'mtime' => filemtime($f) ?: null] : null;
            if (($why = self::decide($t, $existing, $mtime, $dest, $exists)) !== null) {
                return self::result('skipped', $why);
            }
            self::need($save(['decided' => true, 'dest' => $dest]));
            $part = $local(self::part($t, $dest));
        }
        $dir = $local(PathGuard::parent($dest));
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new DriverException('Création du dossier local impossible : ' . PathGuard::parent($dest), DriverException::LOCAL);
        }

        // Reprise au dernier point enregistré, si la source n'a pas changé.
        $offset = 0;
        if ($t['size'] === $size && $t['mtime'] === $mtime && is_file($part)) {
            $offset = min($t['offset'], (int) filesize($part), $size);
        }
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $size - $offset) {
            throw new DriverException('Espace disque insuffisant sur ce PC.', DriverException::LOCAL);
        }
        self::need($save(['size' => $size, 'mtime' => $mtime, 'done' => $offset, 'offset' => $offset, 'resumed' => $offset, 'phase' => null]));

        $fh = @fopen($part, 'c+b');
        if ($fh === false) {
            throw new DriverException('Écriture impossible dans ' . PathGuard::parent($dest), DriverException::LOCAL);
        }
        try {
            ftruncate($fh, $offset);
            fseek($fh, $offset);
            if ($offset < $size) {
                try {
                    $this->driver->get($src, $fh, $offset, self::meter($offset, $size, $save, $fh));
                } catch (DriverException $e) {
                    if ($e->kind() !== DriverException::NO_RESUME || $offset === 0) {
                        throw $e;
                    }
                    ftruncate($fh, 0); // ce serveur ne sait pas reprendre
                    rewind($fh);
                    self::need($save(['done' => 0, 'offset' => 0, 'resumed' => 0]));
                    $this->driver->get($src, $fh, 0, self::meter(0, $size, $save, $fh));
                }
            }
        } finally {
            $got = self::sync($fh);
            fclose($fh);
            $alive = $save(['done' => min($got, $size), 'offset' => $got]);
        }
        self::need($alive);
        $after = $this->driver->stat($src);
        if ($got > $size || $after === null || $after['size'] !== $size || $after['mtime'] !== $mtime) {
            throw new DriverException('Le fichier a changé sur le serveur pendant le transfert.', DriverException::INTEGRITY);
        }
        if ($got !== $size) {
            throw new DriverException("Transfert incomplet : $got octets sur $size.", DriverException::NETWORK);
        }
        self::need($save(['phase' => 'verify', 'rate' => 0, 'eta' => null]));
        $verified = $this->compare($src, $part);
        if ($mtime !== null) {
            @touch($part, $mtime);
        }

        self::need($save(['phase' => 'commit', 'verified' => $verified]));
        // Un fichier du même nom a pu apparaître pendant le transfert.
        if (in_array($t['policy'], ['skip', 'rename'], true) && $exists($dest)) {
            if ($t['policy'] === 'skip') {
                @unlink($part);
                return self::result('skipped', 'Existe déjà.');
            }
            $dest = self::freeName($dest, $exists);
        }
        if (!@rename($part, $local($dest))) {
            throw new DriverException('Remplacement impossible (fichier ouvert dans un autre programme ?) : ' . $dest, DriverException::LOCAL);
        }
        if ($dest !== $t['dest']) {
            $save(['dest' => $dest]);
        }
        return self::result('done', null, $verified);
    }

    // ------------------------------------------------------------------ ce PC → serveur

    private function put(array $t, callable $save): array
    {
        [$dest, $d] = [$t['dest'], $this->driver];
        $src = PathGuard::resolve($t['racine'], $t['source']);
        $state = static function () use ($src): ?array {
            clearstatcache();
            return is_file($src) ? [(int) filesize($src), (int) filemtime($src)] : null;
        };
        $part = self::part($t, $dest);
        if ($t['phase'] === 'commit' && $d->stat($part) === null && ($d->stat($dest)['size'] ?? null) === $t['size']) {
            return self::result('done', null, $t['verified']);
        }
        [$size, $mtime] = $state() ?? throw new DriverException('Fichier introuvable sur ce PC.', DriverException::NOT_FOUND);
        $this->ensureDir(PathGuard::parent($dest));

        if (!$t['decided']) {
            $why = self::decide($t, $d->stat($dest), $mtime, $dest, function (string $p) use ($d): bool {
                static $names = null;
                $names ??= array_flip(array_column($d->list(PathGuard::parent($p)), 'name'));
                return isset($names[PathGuard::base($p)]);
            });
            if ($why !== null) {
                return self::result('skipped', $why);
            }
            self::need($save(['decided' => true, 'dest' => $dest]));
            $part = self::part($t, $dest);
        }

        // Le serveur seul sait combien d'octets il a gardés : sa taille fait foi, pas la nôtre.
        $offset = 0;
        $partial = $t['decided'] ? $d->stat($part) : null; // au premier passage, il n'existe pas encore
        if ($partial !== null) {
            if ($t['size'] === $size && $t['mtime'] === $mtime && $partial['size'] <= $size) {
                $offset = $partial['size'];
            } else {
                $d->delete($part);
            }
        }
        self::need($save(['size' => $size, 'mtime' => $mtime, 'done' => $offset, 'offset' => $offset, 'resumed' => $offset, 'phase' => null]));

        $fh = @fopen($src, 'rb');
        if ($fh === false) {
            throw new DriverException('Lecture impossible : ' . $t['source'], DriverException::LOCAL);
        }
        try {
            if ($offset < $size || $partial === null || $size === 0) {
                fseek($fh, $offset);
                try {
                    $d->put($fh, $part, $offset, self::meter($offset, $size, $save));
                } catch (DriverException $e) {
                    if ($e->kind() !== DriverException::NO_RESUME || $offset === 0) {
                        throw $e;
                    }
                    $d->delete($part);
                    rewind($fh);
                    self::need($save(['done' => 0, 'offset' => 0, 'resumed' => 0]));
                    $d->put($fh, $part, 0, self::meter(0, $size, $save));
                }
            }
        } finally {
            fclose($fh);
        }
        if ($state() !== [$size, $mtime]) {
            throw new DriverException('Le fichier a changé sur ce PC pendant le transfert.', DriverException::INTEGRITY);
        }
        $got = $d->stat($part)['size'] ?? 0;
        self::need($save(['done' => min($got, $size), 'offset' => $got, 'phase' => 'verify', 'rate' => 0, 'eta' => null]));
        if ($got !== $size) {
            throw new DriverException("Transfert incomplet : $got octets sur $size.", $got > $size ? DriverException::INTEGRITY : DriverException::NETWORK);
        }
        $verified = $this->compare($part, $src);

        self::need($save(['phase' => 'commit', 'verified' => $verified]));
        try {
            $d->rename($part, $dest, in_array($t['policy'], ['overwrite', 'newer'], true));
        } catch (DriverException $e) {
            if ($e->kind() !== DriverException::EXISTS) {
                throw $e;
            }
            // Un fichier du même nom est apparu pendant le transfert.
            if ($t['policy'] === 'skip') {
                $d->delete($part);
                return self::result('skipped', 'Existe déjà.');
            }
            $new = self::freeName($dest, static fn(string $p) => $d->stat($p) !== null);
            // Le nom temporaire dépend de la destination enregistrée : elle ne change qu'après le renommage.
            $d->rename($part, $new);
            $save(['dest' => $new]);
        }
        return self::result('done', null, $verified);
    }

    /** Compare les empreintes si le serveur sait calculer la sienne ; la taille est déjà vérifiée. */
    private function compare(string $remote, string $file): string
    {
        $sha = $this->driver->sha256($remote);
        if ($sha === null) {
            return 'size';
        }
        if (!hash_equals($sha, (string) hash_file('sha256', $file))) {
            throw new DriverException('Contenu différent (SHA-256) après le transfert.', DriverException::INTEGRITY);
        }
        return 'sha256';
    }

    public function ensureDir(string $dir): void
    {
        if ($dir === '/' || isset($this->dirs[$dir])) {
            return;
        }
        $e = $this->driver->stat($dir);
        if ($e === null) {
            $this->ensureDir(PathGuard::parent($dir));
            try {
                $this->driver->mkdir($dir);
            } catch (DriverException $x) {
                $e = $this->driver->stat($dir); // un autre worker l'a peut-être créé au même moment
                if ($e === null || !$e['is_dir']) {
                    throw $x;
                }
            }
        } elseif (!$e['is_dir'] && !$e['is_link']) {
            throw new DriverException("Un fichier porte déjà le nom de ce dossier : $dir", DriverException::EXISTS);
        }
        $this->dirs[$dir] = true;
    }
}
