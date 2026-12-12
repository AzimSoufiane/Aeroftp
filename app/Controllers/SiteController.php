<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\Request;
use AeroFTP\Core\Session;
use AeroFTP\Core\Validator;
use AeroFTP\Drivers\DriverException;
use AeroFTP\Drivers\DriverFactory;
use AeroFTP\Drivers\SshKeyScanner;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\Site;
use AeroFTP\Services\ListingCache;

/** Gestionnaire de sites. */
final class SiteController extends Controller
{
    public function index(): void
    {
        $this->view('sites/index', ['title' => 'Sites', 'sites' => Site::forUser(Auth::id())]);
    }

    public function form(): void
    {
        $id = Request::query('id');
        $site = $id !== '' && ctype_digit($id) ? Site::owned((int) $id, Auth::id()) : null;
        $old = Session::old();
        $this->view('sites/form', [
            'title' => $site ? 'Modifier le site' : 'Nouveau site',
            'site' => $site, 'old' => $old, 'errors' => $_SESSION['_errors'] ?? [],
            'protocols' => Site::PROTOCOLS,
        ]);
        unset($_SESSION['_errors']);
    }

    public function save(): void
    {
        $uid = Auth::id();
        $id = Request::post('id');
        $id = $id !== '' && ctype_digit($id) ? (int) $id : null;
        $v = new Validator($_POST);
        $v->required('name', 'Le nom')->maxLength('name', 100, 'Le nom')
            ->in('protocol', array_keys(Site::PROTOCOLS), 'Le protocole')
            ->required('host', 'L\'hôte')->maxLength('host', 255, 'L\'hôte')
            ->regex('host', '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$|^\[?[0-9A-Fa-f:.]+\]?$/', 'Hôte invalide (nom DNS ou adresse IP).')
            ->intRange('port', 1, 65535, 'Le port')
            ->required('username', 'L\'utilisateur')->maxLength('username', 255, 'L\'utilisateur')
            ->regex('username', '/^[^\x00-\x1F\x7F]+$/', 'Utilisateur invalide.')
            ->maxLength('remote_dir', 1024, 'Le dossier distant');
        $remoteDir = $v->str('remote_dir') ?: '/';
        try {
            $remoteDir = \AeroFTP\Core\PathGuard::normalize($remoteDir, true);
        } catch (HttpException $e) {
            $v->error('remote_dir', $e->getMessage());
        }
        if (strlen($v->raw('password')) > 1024 || preg_match('/[\x00\r\n]/', $v->raw('password'))) {
            $v->error('password', 'Mot de passe invalide.');
        }
        if ($v->fails()) {
            Session::old(array_diff_key($_POST, ['password' => 1, '_csrf' => 1]));
            $_SESSION['_errors'] = $v->errors();
            $this->redirect('/sites/edit' . ($id ? '?id=' . $id : ''));
            return;
        }
        $password = $v->bool('clear_password') ? '' : ($v->raw('password') === '' ? null : $v->raw('password'));
        if ($id === null && $password === null) {
            $password = '';
        }
        try {
            $siteId = Site::save($id, $uid, [
                'name' => $v->str('name'), 'protocol' => $v->str('protocol'), 'host' => trim($v->str('host'), '[]'),
                'port' => $v->str('port') === '' ? null : (int) $v->str('port'), 'username' => $v->str('username'),
                'remote_dir' => $remoteDir, 'verify_tls' => $v->bool('verify_tls'),
            ], $password);
        } catch (\PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            Session::old(array_diff_key($_POST, ['password' => 1, '_csrf' => 1]));
            $_SESSION['_errors'] = ['name' => 'Vous avez déjà un site portant ce nom.'];
            $this->redirect('/sites/edit' . ($id ? '?id=' . $id : ''));
            return;
        }
        ListingCache::invalidate($siteId);
        ActivityLog::log($uid, $id ? 'site_update' : 'site_create', $v->str('name'), ['protocol' => $v->str('protocol'), 'host' => $v->str('host')], $siteId);
        $site = Site::owned($siteId, $uid);
        if ($site['protocol'] === 'sftp' && empty($site['host_key'])) {
            $this->redirect('/sites/hostkey?id=' . $siteId, 'success', 'Site enregistré. Vérifiez maintenant la clé d\'hôte SSH.');
            return;
        }
        $this->redirect('/sites', 'success', 'Site enregistré.');
    }

    public function delete(): void
    {
        $uid = Auth::id();
        $site = Site::owned($this->intInput('id'), $uid);
        Site::delete((int) $site['id'], $uid);
        @unlink(\AeroFTP\Core\App::storageRoot() . '/known_hosts/site-' . (int) $site['id']);
        ListingCache::invalidate((int) $site['id']);
        ActivityLog::log($uid, 'site_delete', $site['name']);
        $this->redirect('/sites', 'success', 'Site supprimé.');
    }

    /** Affiche l'empreinte de la clé d'hôte SSH pour approbation explicite. */
    public function hostKey(): void
    {
        $site = Site::owned($this->intInput('id'), Auth::id());
        if ($site['protocol'] !== 'sftp') {
            $this->redirect('/sites');
            return;
        }
        $scan = null;
        $error = null;
        try {
            $scan = SshKeyScanner::scan($site['host'], Site::port($site));
        } catch (DriverException $e) {
            $error = $e->getMessage();
        }
        $this->view('sites/hostkey', ['title' => 'Clé d\'hôte SSH', 'site' => $site, 'scan' => $scan, 'error' => $error]);
    }

    public function trust(): void
    {
        $uid = Auth::id();
        $site = Site::owned($this->intInput('id'), $uid);
        $approved = Request::post('fingerprint');
        // Nouvelle lecture : on n'enregistre que la clé dont l'empreinte a été montrée et approuvée.
        $scan = SshKeyScanner::scan($site['host'], Site::port($site));
        if (!hash_equals($scan['fingerprint'], $approved)) {
            $this->redirect('/sites/hostkey?id=' . $site['id'], 'error', 'La clé du serveur a changé pendant la vérification. Vérifiez à nouveau.');
            return;
        }
        Site::trustHostKey((int) $site['id'], $uid, $scan['type'] . ' ' . $scan['key'], $scan['fingerprint']);
        ActivityLog::log($uid, 'site_trust', $site['name'], ['fingerprint' => $scan['fingerprint']], (int) $site['id']);
        $this->redirect('/sites', 'success', 'Clé d\'hôte approuvée pour « ' . $site['name'] . ' ».');
    }

    /** Teste la connexion (JSON). */
    public function test(): void
    {
        $site = Site::owned($this->intInput('id'), Auth::id());
        $start = microtime(true);
        $driver = DriverFactory::forSite($site);
        $driver->connect();
        $home = $driver->pwd();
        $driver->close();
        if ($driver->features()) {
            Site::setFeatures((int) $site['id'], $driver->features());
        }
        $this->json(['ok' => true, 'home' => $home, 'features' => $driver->features(),
            'ms' => (int) round((microtime(true) - $start) * 1000)]);
    }
}
