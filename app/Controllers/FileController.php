<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;
use AeroFTP\Core\Request;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\FileEntry;
use AeroFTP\Models\Site;
use AeroFTP\Models\Transfer;
use AeroFTP\Models\User;
use AeroFTP\Services\QueueManager;
use AeroFTP\Services\UploadService;
use AeroFTP\Services\Workspace;

/** Panneau « Mon espace » : navigation, envoi, téléchargement et gestion des fichiers. */
final class FileController extends Controller
{
    public function home(): void
    {
        $this->redirect(Auth::user() ? '/files' : '/login');
    }

    /** Explorateur double panneau. Sans JavaScript, le panneau local reste utilisable. */
    public function index(): void
    {
        $uid = Auth::id();
        $path = PathGuard::normalize(Request::query('path', '/'));
        $user = Auth::user();
        $this->view('files/index', [
            'title' => 'Fichiers',
            'path' => $path,
            'entries' => Workspace::driver($uid)->list($path),
            'sites' => Site::forUser($uid),
            'policies' => QueueManager::POLICIES,
            'usage' => User::usage($uid),
            'quota' => (int) $user['quota_bytes'],
            'chunkSize' => UploadService::chunkSize(),
        ]);
    }

    public function list(): void
    {
        $uid = Auth::id();
        $path = PathGuard::normalize(Request::query('path', '/'));
        $entries = Workspace::driver($uid)->list($path);
        $meta = FileEntry::children($uid, $path);
        foreach ($entries as &$e) {
            $e['sha256'] = $meta[$e['path']]['sha256'] ?? null;
            $e['mime'] = $meta[$e['path']]['mime_type'] ?? null;
        }
        $this->json(['path' => $path, 'entries' => $entries, 'usage' => User::usage($uid)]);
    }

    public function mkdir(): void
    {
        $uid = Auth::id();
        $path = PathGuard::join(PathGuard::normalize(Request::input('path', '/')), Request::input('name'));
        Workspace::driver($uid)->mkdir($path);
        FileEntry::upsertDir($uid, $path);
        ActivityLog::log($uid, 'mkdir', $path);
        $this->json(['ok' => true, 'path' => $path]);
    }

    public function rename(): void
    {
        $uid = Auth::id();
        $from = PathGuard::normalize(Request::input('path'));
        $to = PathGuard::join(PathGuard::parent($from), UploadService::validateName(Request::input('name')));
        if ($from === $to) {
            $this->json(['ok' => true, 'path' => $to]);
            return;
        }
        Workspace::driver($uid)->rename($from, $to);
        FileEntry::movePrefix($uid, $from, $to);
        ActivityLog::log($uid, 'rename', $from, ['to' => $to]);
        $this->json(['ok' => true, 'path' => $to]);
    }

    public function move(): void
    {
        $uid = Auth::id();
        $dest = PathGuard::normalize(Request::input('dest', '/'));
        $local = Workspace::driver($uid);
        if (!is_dir($local->real($dest))) {
            throw new HttpException('Dossier de destination introuvable.', 404);
        }
        $moved = [];
        foreach ($this->stringList('paths') as $p) {
            $from = PathGuard::normalize($p);
            $to = PathGuard::join($dest, basename($from));
            if ($from === $to) {
                continue;
            }
            $local->rename($from, $to);
            FileEntry::movePrefix($uid, $from, $to);
            ActivityLog::log($uid, 'move', $from, ['to' => $to]);
            $moved[] = $to;
        }
        $this->json(['ok' => true, 'moved' => $moved]);
    }

    public function delete(): void
    {
        $uid = Auth::id();
        $local = Workspace::driver($uid);
        $paths = array_map(fn($p) => PathGuard::normalize($p), $this->stringList('paths'));
        foreach ($paths as $p) {
            $local->delete($p);
            FileEntry::deletePrefix($uid, $p);
            ActivityLog::log($uid, 'delete', $p);
        }
        $this->json(['ok' => true, 'deleted' => count($paths)]);
    }

    /** Téléchargement avec prise en charge des requêtes Range (reprise côté navigateur). */
    public function download(): void
    {
        $uid = Auth::id();
        $path = PathGuard::normalize(Request::query('path'));
        $real = Workspace::driver($uid)->real($path);
        if (!is_file($real)) {
            throw new HttpException('Fichier introuvable.', 404);
        }
        $size = (int) filesize($real);
        $start = 0;
        $end = $size - 1;
        $partial = false;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range !== '' && $size > 0) {
            if (!preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) || ($m[1] === '' && $m[2] === '')) {
                header("Content-Range: bytes */$size");
                throw new HttpException('Plage invalide.', 416);
            }
            if ($m[1] === '') { // suffixe : les N derniers octets
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                header("Content-Range: bytes */$size");
                throw new HttpException('Plage invalide.', 416);
            }
            $partial = true;
        }
        if ($start === 0) {
            $tid = Transfer::create([
                'user_id' => $uid, 'direction' => 'browser_download', 'source_path' => $path,
                'dest_path' => basename($path), 'state' => 'done', 'bytes_total' => $size, 'bytes_acked' => $size,
            ]);
            Transfer::update($tid, ['finished_at' => gmdate('Y-m-d H:i:s'), 'started_at' => gmdate('Y-m-d H:i:s')]);
            ActivityLog::log($uid, 'download', $path, ['bytes' => $size], null, $tid);
        }
        $name = basename($path);
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
        http_response_code($partial ? 206 : 200);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . ($end - $start + 1));
        if ($partial) {
            header("Content-Range: bytes $start-$end/$size");
        }
        if (Request::method() === 'HEAD') {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $fh = fopen($real, 'rb');
        fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh) && !connection_aborted()) {
            $chunk = fread($fh, min(262144, $remaining));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            flush();
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    }

    // --------------------------------------------------------- envois navigateur
    public function uploadInit(): void
    {
        $data = Request::json();
        $size = $data['size'] ?? null;
        $mtime = $data['mtime'] ?? 0;
        if (!is_int($size) || !is_int($mtime)) {
            throw new HttpException('Paramètres d\'envoi invalides.', 422);
        }
        $this->json(UploadService::init(
            Auth::id(),
            (string) ($data['dir'] ?? '/'),
            (string) ($data['name'] ?? ''),
            $size,
            intdiv($mtime, 1000), // le navigateur fournit des millisecondes
            (string) ($data['policy'] ?? 'newer'),
        ));
    }

    public function uploadChunk(): void
    {
        $acked = UploadService::chunk(Auth::id(), $this->intInput('id'), $this->intInput('offset'));
        $this->json(['offset' => $acked]);
    }

    public function uploadComplete(): void
    {
        $this->json(['ok' => true] + UploadService::complete(Auth::id(), $this->intInput('id')));
    }

    public function uploadAbort(): void
    {
        UploadService::abort(Auth::id(), $this->intInput('id'));
        $this->json(['ok' => true]);
    }

    /** Envoi par formulaire classique (sans JavaScript). */
    public function uploadForm(): void
    {
        $dir = PathGuard::normalize(Request::post('path', '/'));
        $files = $_FILES['files'] ?? null;
        if (!is_array($files) || !is_array($files['name'] ?? null)) {
            $this->redirect('/files?' . http_build_query(['path' => $dir]), 'error', 'Aucun fichier reçu.');
            return;
        }
        $messages = [];
        foreach (array_keys($files['name']) as $i) {
            $one = ['name' => $files['name'][$i], 'tmp_name' => $files['tmp_name'][$i],
                'error' => $files['error'][$i], 'size' => $files['size'][$i]];
            try {
                $messages[] = UploadService::fromForm(Auth::id(), $dir, $one, Request::post('policy', 'newer'));
            } catch (HttpException $e) {
                $messages[] = $one['name'] . ' : ' . $e->getMessage();
            }
        }
        $this->redirect('/files?' . http_build_query(['path' => $dir]), 'success', implode(' — ', $messages));
    }
}
