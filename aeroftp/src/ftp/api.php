<?php
/**
 * AeroFTP — routes /api/ftp/*, incluses par public/index.php après require_local() : ce PC et le jeton
 * de la page uniquement. Aucune opération réseau ici : tout ce qui touche un serveur est confié aux
 * workers, pour ne jamais bloquer php -S, qui ne traite qu'une requête à la fois sous Windows.
 *
 *  GET  state                                       tout ce que l'onglet affiche
 *  POST site {id?, name, protocol, host, …}         ajoute ou modifie ; mot de passe vide = inchangé
 *  POST site/delete {id}
 *  POST site/approve {id, job, replace?}            approuve la clé SSH vue par la demande « host_key »
 *  POST job {action, site, …}  puis  GET job?id=    opérations sur un serveur (Explorer::ACTIONS)
 *  GET  local?path=   POST local/mkdir {path, name}   POST local/rename {path, name}
 *  POST transfers {action, id}                      action : cancel, retry ou forget
 *  POST transfers {action, all: true, after?}       toute la file ; rappeler avec after = next
 *  POST settings {workers?, root?}
 */
declare(strict_types=1);

namespace AeroFTP;

if (!isset($path, $method) || !function_exists('require_local')) {
    exit; // jamais exécuté seul
}

require_once __DIR__ . '/bootstrap.php';

(static function (string $route, string $method): never {
    if ($missing = manques()) {
        $route === 'state' && $method === 'GET'
            ? out(['available' => false, 'missing' => $missing])
            : fail('Client FTP indisponible, il manque : ' . implode(', ', $missing) . '.', 503);
    }
    $in = $method === 'POST' ? body_json() : [];
    $str = static fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';

    try {
        switch ("$method $route") {
            case 'GET state':
                $r = reglages_ftp();
                $o = Transfer::overview();
                out([
                    'available' => true, 'running' => QueueManager::running(), 'workers' => $r['workers'], 'root' => $r['racine'],
                    'sites' => array_map(static fn($s) => Site::view($s) + ['blocked' => SiteBlock::get($s)?->getMessage()], Site::all()),
                    'counts' => $o['counts'], 'rate' => array_sum(array_column($o['items'], 'rate')),
                    'transfers' => array_map(static fn($t) => array_diff_key($t, array_flip(['racine', 'worker', 'decided', 'forget', 'offset', 'restarts', 'mtime'])), $o['items']),
                ]);

            case 'POST site':
                $site = Site::save($in, $str('id') !== '' ? $str('id') : null);
                SiteBlock::clear($site['id']);
                out(['site' => Site::view($site)]);

            case 'POST site/delete':
                if (Transfer::pending($str('id'))) {
                    fail('Ce site a encore des transferts en cours ou en attente : annulez-les d\'abord.', 409);
                }
                Site::delete($str('id'));
                SiteBlock::clear($str('id'));
                out(['ok' => true]);

            case 'POST site/approve':
                // La clé vient de la demande faite au serveur, jamais de la page.
                $site = Site::find($str('id')) ?? throw new InputException('Site introuvable.', 404);
                $job = Job::find($str('job'));
                $seen = $job['result'] ?? null;
                if (($job['action'] ?? '') !== 'host_key' || $job['state'] !== 'done' || $job['args']['site'] !== $site['id']
                    || [$seen['host'], $seen['port']] !== [$site['host'], $site['port']]) {
                    fail('Relancez la vérification de la clé de ce serveur.', 409);
                }
                if ($site['host_key'] !== null && $site['host_key'] !== $seen['key'] && ($in['replace'] ?? false) !== true) {
                    fail('La clé de ce serveur a changé : confirmez son remplacement.', 409);
                }
                Site::approveHostKey($site['id'], $seen['key']);
                SiteBlock::clear($site['id']);
                out(['site' => Site::view(Site::find($site['id']))]);

            case 'POST job':
                if (!QueueManager::running()) {
                    fail('Le service de transfert ne tourne pas. Relancez AeroFTP.', 503);
                }
                out(['id' => Job::create($str('action'), array_diff_key($in, ['action' => 0]))]);

            case 'GET job':
                $job = Job::find(q('id')) ?? throw new InputException('Demande introuvable.', 404);
                if (in_array($job['state'], ['queued', 'running'], true) && !QueueManager::running()) {
                    fail('Le service de transfert s\'est arrêté. Relancez AeroFTP.', 503);
                }
                out(array_intersect_key($job, array_flip(['id', 'state', 'result', 'error', 'kind'])));

            case 'GET local':
                out(LocalFiles::list(q('path')));

            case 'POST local/mkdir':
                LocalFiles::mkdir($str('path'), $str('name'));
                out(['ok' => true]);

            case 'POST local/rename':
                LocalFiles::rename($str('path'), $str('name'));
                out(['ok' => true]);

            case 'POST transfers':
                $action = $str('action');
                if (!in_array($action, ['cancel', 'retry', 'forget'], true)) {
                    fail('Action inconnue.');
                }
                if (($in['all'] ?? false) === true) {
                    out(Transfer::bulk($action, $str('after')));
                }
                $ok = match ($action) {
                    'cancel' => Transfer::cancel($str('id')),
                    'retry' => Transfer::retry($str('id')),
                    'forget' => Transfer::forget($str('id')),
                };
                $ok ? out(['ok' => true]) : fail('Ce transfert a changé d\'état ou n\'existe plus.', 409);

            case 'POST settings':
                $root = null;
                if (isset($in['root'])) {
                    $root = realpath($str('root'));
                    if ($root === false || !is_dir($root) || preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $str('root')) !== 1) {
                        fail('Indiquez le chemin complet d\'un dossier existant.');
                    }
                }
                if (isset($in['workers']) && (!is_int($in['workers']) || $in['workers'] < 2 || $in['workers'] > 8)) {
                    fail('Le nombre de transferts simultanés va de 2 à 8.');
                }
                JsonStore::update(dossier_ftp() . '/reglages.json', static function (array &$r) use ($in, $root) {
                    $r = array_filter(['workers' => $in['workers'] ?? null, 'racine' => $root], static fn($v) => $v !== null) + $r;
                });
                out(['ok' => true]);
        }
        fail('Route inconnue.', 404);
    } catch (InputException $e) {
        fail($e->getMessage(), $e->getCode() ?: 400);
    } catch (\Throwable $e) {
        // Ni trace ni arguments : ils pourraient contenir un mot de passe.
        error_log('AeroFTP : ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        fail('Erreur interne (voir data/server.log).', 500);
    }
})(substr($path, strlen('/api/ftp/')), $method);
