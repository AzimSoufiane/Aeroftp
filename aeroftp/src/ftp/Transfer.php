<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * File des transferts : un petit fichier JSON par transfert, rangé selon son état.
 *
 *   transferts/attente/  queued
 *   transferts/encours/  running, retrying, et tout transfert qu'un worker tient encore ou doit nettoyer
 *   transferts/finis/    done, skipped, failed, cancelled
 *
 * Un fichier unique serait réécrit en entier à chaque changement (jusqu'à 20 000 lignes). L'état écrit dans
 * le fichier fait foi ; le dossier n'est qu'un index. Tous les changements passent par un même verrou, tenu
 * le temps de lire et d'écrire un seul petit fichier.
 *
 * L'identifiant commence par la date en hexadécimal : l'ordre alphabétique est l'ordre de création.
 */
final class Transfer
{
    public const STATES = ['queued', 'running', 'retrying', 'done', 'skipped', 'failed', 'cancelled'];
    public const POLICIES = ['newer', 'overwrite', 'skip', 'rename'];
    private const DIRS = ['attente', 'encours', 'finis'];

    private static function dir(string $sub): string
    {
        return dossier_ftp("transferts/$sub");
    }

    private static function lock(int $mode, callable $fn): mixed
    {
        return JsonStore::locked(dossier_ftp('transferts') . '/file', $mode, $fn);
    }

    /** @return string[] identifiants d'un dossier, du plus ancien au plus récent */
    private static function ids(string $sub): array
    {
        $out = [];
        foreach (scandir(self::dir($sub)) ?: [] as $f) {
            if (strlen($f) === 21 && str_ends_with($f, '.json')) {
                $out[] = substr($f, 0, 16);
            }
        }
        return $out;
    }

    private static function locate(string $id): ?string
    {
        if (valid_id($id)) {
            foreach (self::DIRS as $d) {
                $f = self::dir($d) . "/$id.json";
                if (is_file($f)) {
                    return $f;
                }
            }
        }
        return null;
    }

    private static function place(array $t): string
    {
        $sub = match (true) {
            $t['worker'] !== null || $t['cleanup'], in_array($t['state'], ['running', 'retrying'], true) => 'encours',
            $t['state'] === 'queued' => 'attente',
            default => 'finis',
        };
        return self::dir($sub) . "/{$t['id']}.json";
    }

    /** Écrit le transfert puis le range : interrompu entre les deux, il reste lisible à son ancienne place. */
    private static function store(array $t, ?string $from): void
    {
        $to = self::place($t);
        JsonStore::write($from ?? $to, $t);
        if ($from !== null && $from !== $to) {
            for ($i = 0; !@rename($from, $to) && $i < 20; $i++) { // antivirus sous Windows
                usleep(25_000);
            }
        }
    }

    /** Modifie un transfert sous verrou ; $fn reçoit le transfert par référence. Null s'il n'existe plus. */
    private static function change(string $id, callable $fn): mixed
    {
        return self::lock(LOCK_EX, static function () use ($id, $fn) {
            $f = self::locate($id);
            $t = $f !== null ? read_json($f) : [];
            if (!$t) {
                return null;
            }
            $before = $t;
            $result = $fn($t);
            if ($t !== $before) {
                self::store($t, $f);
            }
            return $result;
        });
    }

    /**
     * Met des fichiers en file.
     * @param array $rows chaque ligne : ['direction' => 'put'|'get', 'source', 'dest', 'size']
     * @param array $common ['site_id', 'racine', 'policy'], identiques pour tout le lot
     * @return string[] identifiants
     */
    public static function create(array $rows, array $common): array
    {
        if (!in_array($common['policy'], self::POLICIES, true)) {
            throw new InputException('Politique de conflit inconnue.');
        }
        $lot = bin2hex(random_bytes(8));
        $ids = [];
        foreach (array_chunk($rows, 200) as $slice) { // le verrou est rendu entre deux tranches
            self::lock(LOCK_EX, static function () use ($slice, $common, $lot, &$ids) {
                do {
                    $prefix = sprintf('%011x%03x', (int) (microtime(true) * 1000), random_int(0, 0xFFF));
                } while (self::locate($prefix . '00') !== null || ($ids && $prefix <= substr(end($ids), 0, 14)));
                foreach ($slice as $i => $row) {
                    $id = $prefix . sprintf('%02x', $i);
                    self::store([
                        'id' => $id, 'lot' => $lot, 'site_id' => $common['site_id'], 'racine' => $common['racine'],
                        'direction' => $row['direction'], 'source' => $row['source'], 'dest' => $row['dest'],
                        'policy' => $common['policy'], 'state' => 'queued', 'phase' => null, 'decided' => false,
                        'size' => (int) $row['size'], 'mtime' => null, 'done' => 0, 'offset' => 0, 'resumed' => 0,
                        'rate' => 0, 'eta' => null, 'attempts' => 0, 'restarts' => 0, 'next_at' => null, 'error' => null, 'kind' => null,
                        'verified' => null, 'worker' => null, 'cleanup' => false, 'forget' => false,
                        'created' => time(), 'finished' => null,
                    ], null);
                    $ids[] = $id;
                }
            });
        }
        return $ids;
    }

    public static function find(string $id): ?array
    {
        return self::lock(LOCK_SH, static function () use ($id) {
            $f = self::locate($id);
            return $f !== null ? (read_json($f) ?: null) : null;
        });
    }

    // ------------------------------------------------------------------ côté worker

    /** @var array<string, float> transferts en attente de nouvelle tentative : inutile de les relire avant */
    private static array $notBefore = [];
    /** @var string[] début de file déjà lu par ce processus */
    private static array $waiting = [];

    /**
     * Réserve le prochain transfert prêt pour ce worker, ou null. Un transfert tenu par un worker mort
     * (processus tué, PC redémarré) est repris ici.
     */
    public static function claim(string $worker): ?array
    {
        return self::lock(LOCK_EX, static function () use ($worker) {
            $now = microtime(true);
            foreach (self::ids('encours') as $id) {
                if ((self::$notBefore[$id] ?? 0) > $now) {
                    continue;
                }
                unset(self::$notBefore[$id]);
                $f = self::dir('encours') . "/$id.json";
                $t = read_json($f);
                if (!$t || ($t['worker'] !== null && $t['worker'] !== $worker && WorkerLock::alive($t['worker']))) {
                    continue;
                }
                if ($t['state'] === 'retrying' && $t['next_at'] > $now) {
                    self::$notBefore[$id] = $t['next_at'];
                    continue;
                }
                if ($t['state'] === 'running') {
                    $t['attempts']++; // le worker est mort en plein transfert
                    if ($t['attempts'] >= Worker::MAX_ATTEMPTS) {
                        self::close($t, 'failed', 'Le transfert a été interrompu trop de fois.', DriverException::LOCAL);
                        self::store($t, $f);
                        continue;
                    }
                }
                if (!$t['cleanup'] && in_array($t['state'], ['done', 'skipped', 'failed', 'cancelled'], true)) {
                    $t['worker'] = null;
                    self::store($t, $f);
                    continue;
                }
                return self::take($t, $f, $worker);
            }
            for ($fresh = false; ; $fresh = true) {
                while (self::$waiting) {
                    $id = array_shift(self::$waiting);
                    $f = self::dir('attente') . "/$id.json";
                    $t = is_file($f) ? read_json($f) : [];
                    if ($t && $t['state'] === 'queued') {
                        return self::take($t, $f, $worker);
                    }
                    if ($t) {
                        self::store($t, $f); // mal rangé après un arrêt brutal
                    }
                }
                if ($fresh) {
                    return null;
                }
                self::$waiting = array_slice(self::ids('attente'), 0, 200);
            }
        });
    }

    private static function take(array $t, string $f, string $worker): array
    {
        $t['worker'] = $worker;
        if (!$t['cleanup']) {
            $t['state'] = 'running';
            $t['next_at'] = null;
            $t['error'] = $t['kind'] = null;
        }
        self::store($t, $f);
        return $t;
    }

    /** Avancement et point de contrôle. False si le transfert n'appartient plus à ce worker ou a été annulé. */
    public static function progress(string $id, string $worker, array $fields): bool
    {
        return self::change($id, static function (array &$t) use ($worker, $fields) {
            if ($t['worker'] !== $worker || $t['state'] !== 'running') {
                return false;
            }
            $t = $fields + $t;
            return true;
        }) ?? false;
    }

    private static function close(array &$t, string $state, ?string $error, ?string $kind): void
    {
        $t = ['state' => $state, 'error' => $error, 'kind' => $kind, 'finished' => time(), 'worker' => null,
            'next_at' => null, 'rate' => 0, 'eta' => null, 'phase' => null] + $t;
    }

    /** Résultat définitif. « done » l'emporte sur une annulation arrivée après la mise en place du fichier. */
    public static function finish(string $id, string $worker, string $state, ?string $error = null, ?string $kind = null, array $extra = []): void
    {
        self::change($id, static function (array &$t) use ($worker, $state, $error, $kind, $extra) {
            if ($t['worker'] !== $worker) {
                return;
            }
            if ($t['state'] !== 'running' && $state === 'failed') {
                $t['worker'] = null; // annulé ou relancé entre-temps : ce choix prime sur l'erreur
                return;
            }
            $t = $extra + $t;
            $t['cleanup'] = false;
            if ($state === 'done') {
                $t['done'] = $t['offset'] = $t['size'];
            }
            self::close($t, $state, $error, $kind);
        });
    }

    /** Nouvelle tentative plus tard. */
    public static function retryLater(string $id, string $worker, float $delay, int $attempts, string $error, string $kind): void
    {
        self::change($id, static function (array &$t) use ($worker, $delay, $attempts, $error, $kind) {
            if ($t['worker'] !== $worker) {
                return;
            }
            $t['worker'] = null;
            if ($t['state'] === 'running') {
                $t = ['state' => 'retrying', 'next_at' => microtime(true) + $delay, 'attempts' => $attempts,
                    'error' => $error, 'kind' => $kind, 'rate' => 0, 'eta' => null] + $t;
            }
        });
    }

    /** Rend le transfert sans le terminer (arrêt du worker, annulation ou relance pendant le transfert). */
    public static function release(string $id, string $worker, bool $cleaned = false): void
    {
        self::change($id, static function (array &$t) use ($worker, $cleaned) {
            if ($t['worker'] !== $worker) {
                return;
            }
            $t = ['worker' => null, 'rate' => 0, 'eta' => null] + $t;
            if ($t['state'] === 'running') {
                $t['state'] = 'queued';
            }
            if ($cleaned) {
                $t = ['cleanup' => false, 'done' => 0, 'offset' => 0, 'decided' => false, 'phase' => null] + $t;
            }
        });
        if ($cleaned && (self::find($id)['forget'] ?? false)) {
            self::erase($id);
        }
    }

    private static function erase(string $id): void
    {
        self::lock(LOCK_EX, static function () use ($id) {
            $f = self::locate($id);
            if ($f !== null && (read_json($f)['forget'] ?? false)) {
                @unlink($f);
            }
        });
    }

    // ------------------------------------------------------------------ côté interface

    /** Annule ; le fichier partiel est effacé par le worker en cours, ou par le prochain disponible. */
    public static function cancel(string $id): bool
    {
        return self::change($id, static function (array &$t) {
            if (!in_array($t['state'], ['queued', 'running', 'retrying'], true)) {
                return false;
            }
            $worker = $t['worker'];
            $t['cleanup'] = $worker !== null || $t['decided'];
            self::close($t, 'cancelled', null, null);
            $t['worker'] = $worker;
            return true;
        }) ?? false;
    }

    /** Relance un transfert échoué ou annulé ; il repart de son fichier partiel s'il existe encore. */
    public static function retry(string $id): bool
    {
        $site = self::change($id, static function (array &$t) {
            if (!in_array($t['state'], ['failed', 'cancelled'], true) || $t['forget']) {
                return null;
            }
            $t = ['state' => 'queued', 'attempts' => 0, 'restarts' => 0, 'error' => null, 'kind' => null, 'finished' => null, 'cleanup' => false] + $t;
            return $t['site_id'];
        });
        if ($site !== null) {
            SiteBlock::clear($site);
        }
        return $site !== null;
    }

    /** Retire de la liste un transfert terminé ; un envoi échoué laisse un fichier partiel à effacer d'abord. */
    public static function forget(string $id): bool
    {
        $r = self::change($id, static function (array &$t) {
            if (!in_array($t['state'], ['done', 'skipped', 'failed', 'cancelled'], true)) {
                return null;
            }
            $t['forget'] = true;
            $t['cleanup'] = $t['cleanup'] || ($t['state'] === 'failed' && $t['decided']);
            return $t['cleanup'] || $t['worker'] !== null;
        });
        if ($r === false) {
            self::erase($id);
        }
        return $r !== null;
    }

    /** Vue d'ensemble : compteurs exacts, et les transferts les plus utiles à afficher. */
    public static function overview(int $limit = 200): array
    {
        return self::lock(LOCK_SH, static function () use ($limit) {
            $ids = array_map(self::ids(...), array_combine(self::DIRS, self::DIRS));
            $pick = ['encours' => array_slice($ids['encours'], 0, $limit), 'attente' => array_slice($ids['attente'], 0, $limit),
                'finis' => array_reverse(array_slice($ids['finis'], -$limit))];
            $items = [];
            foreach ($pick as $sub => $list) {
                foreach ($list as $id) {
                    $t = read_json(self::dir($sub) . "/$id.json");
                    if ($t && !$t['forget']) {
                        $items[] = $t;
                    }
                }
            }
            return ['counts' => array_map('count', $ids), 'items' => $items];
        });
    }

    /**
     * Applique cancel, retry ou forget à toute la file, par tranches : une requête HTTP ne doit pas durer.
     * « retry » ne relance que les échecs, pas ce que l'utilisateur a annulé.
     * @return array{changed:int, next:?string} next : à repasser dans $after pour continuer, null si terminé
     */
    public static function bulk(string $action, string $after = '', float $budget = 0.5): array
    {
        $ids = $action === 'cancel' ? array_merge(self::ids('attente'), self::ids('encours')) : self::ids('finis');
        sort($ids);
        $end = microtime(true) + $budget;
        $n = 0;
        foreach ($ids as $id) {
            if ($id <= $after) {
                continue;
            }
            $n += (int) match ($action) {
                'cancel' => self::cancel($id),
                'retry' => (self::find($id)['state'] ?? '') === 'failed' && self::retry($id),
                'forget' => self::forget($id),
            };
            if (microtime(true) >= $end) {
                return ['changed' => $n, 'next' => $id];
            }
        }
        return ['changed' => $n, 'next' => null];
    }

    /** Ce site a-t-il encore des transferts à faire ou à nettoyer ? */
    public static function pending(string $siteId): bool
    {
        foreach (['encours', 'attente'] as $sub) {
            foreach (self::ids($sub) as $id) {
                if ((read_json(self::dir($sub) . "/$id.json")['site_id'] ?? '') === $siteId) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Limite l'historique : efface les plus anciens transferts réussis ou ignorés au-delà de $keep. */
    public static function prune(int $keep = 5000): void
    {
        foreach (array_slice(self::ids('finis'), 0, -$keep) as $id) {
            if (in_array(self::find($id)['state'] ?? '', ['done', 'skipped'], true)) {
                self::forget($id);
            }
        }
    }
}
