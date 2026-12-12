<?php
declare(strict_types=1);

namespace AeroFTP\Services;

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\PathGuard;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\Transfer;

/**
 * Envois depuis le navigateur, découpés en morceaux et reprenables :
 *   init     → crée (ou retrouve) le transfert et renvoie l'offset validé (B_ack)
 *   chunk    → ajoute un morceau exactement à cet offset
 *   complete → vérifie la taille, calcule le SHA-256, détecte le type MIME et publie le fichier
 * Le fichier partiel vit dans storage/parts/, hors de la racine web.
 */
final class UploadService
{
    public static function validateName(string $name): string
    {
        $name = PathGuard::name($name);
        $blocked = array_map('strtolower', (array) App::config('uploads.blocked_names', []));
        if (in_array(mb_strtolower($name), $blocked, true)) {
            throw new HttpException("Le nom « $name » n'est pas autorisé.", 422);
        }
        return $name;
    }

    /** @return array{transfer_id:int, offset:int, chunk_size:int, dest:string}|array{skipped:true, reason:string} */
    public static function init(int $userId, string $dir, string $relative, int $size, int $mtime, string $policy): array
    {
        $max = (int) App::config('uploads.max_file_size', 2147483648);
        if ($size < 0 || $size > $max) {
            throw new HttpException('Fichier trop volumineux (maximum ' . format_bytes($max) . ').', 413);
        }
        if (!isset(QueueManager::POLICIES[$policy])) {
            $policy = 'newer';
        }
        // $relative peut contenir des sous-dossiers (dossier glissé-déposé) : chaque segment est validé.
        $segments = array_values(array_filter(explode('/', str_replace('\\', '/', $relative)), fn($s) => $s !== ''));
        if (!$segments) {
            throw new HttpException('Nom de fichier manquant.', 422);
        }
        $name = self::validateName(array_pop($segments));
        $targetDir = PathGuard::normalize($dir);
        foreach ($segments as $seg) {
            $targetDir = PathGuard::join($targetDir, $seg);
        }
        $dest = PathGuard::join($targetDir, $name);
        $local = Workspace::driver($userId);
        $local->real($dest); // contrôle de traversée

        // Reprise : même destination, même taille, même date source, transfert non terminé.
        $existing = App::db()->one(
            "SELECT * FROM transfers WHERE user_id = ? AND direction = 'browser_upload' AND dest_path = ?
                AND bytes_total = ? AND source_mtime <=> ? AND state IN ('running','failed')
              ORDER BY id DESC LIMIT 1",
            [$userId, $dest, $size, gmdate('Y-m-d H:i:s', $mtime)]
        );
        if ($existing !== null) {
            $part = TransferEngine::partFile((int) $existing['id']);
            $offset = is_file($part) ? min((int) filesize($part), (int) $existing['bytes_acked']) : 0;
            if (is_file($part) && filesize($part) !== $offset) {
                $fh = fopen($part, 'c+b');
                ftruncate($fh, $offset);
                fclose($fh);
            }
            Transfer::update((int) $existing['id'], ['state' => 'running', 'bytes_acked' => $offset, 'error_message' => null]);
            return ['transfer_id' => (int) $existing['id'], 'offset' => $offset,
                'chunk_size' => self::chunkSize(), 'dest' => $existing['dest_path'], 'resumed' => $offset > 0];
        }

        if ($local->exists($dest)) {
            $current = $local->stat($dest);
            if ($current['is_dir']) {
                throw new HttpException("Un dossier « $name » existe déjà.", 409);
            }
            if ($policy === 'skip') {
                return ['skipped' => true, 'reason' => 'Existe déjà.'];
            }
            if ($policy === 'newer' && $mtime > 0 && $mtime <= (int) $current['mtime'] + 1) {
                return ['skipped' => true, 'reason' => 'La version de votre espace est à jour.'];
            }
            if ($policy === 'rename') {
                $dest = $local->freeName($dest);
            }
        }
        $replaced = $local->exists($dest) ? (int) $local->stat($dest)['size'] : 0;
        Workspace::assertQuota($userId, max(0, $size - $replaced));

        $id = Transfer::create([
            'user_id' => $userId, 'direction' => 'browser_upload', 'source_path' => $relative,
            'dest_path' => $dest, 'state' => 'running', 'conflict_policy' => $policy,
            'bytes_total' => $size, 'source_mtime' => gmdate('Y-m-d H:i:s', $mtime),
        ]);
        Transfer::update($id, ['started_at' => gmdate('Y-m-d H:i:s')]);
        touch(TransferEngine::partFile($id));
        return ['transfer_id' => $id, 'offset' => 0, 'chunk_size' => self::chunkSize(), 'dest' => $dest, 'resumed' => false];
    }

    public static function chunkSize(): int
    {
        return max(65536, (int) App::config('uploads.chunk_size', 1048576));
    }

    /** Ajoute un morceau ; l'offset doit correspondre exactement au dernier octet validé. */
    public static function chunk(int $userId, int $transferId, int $offset): int
    {
        $t = self::active($userId, $transferId);
        $part = TransferEngine::partFile($transferId);
        clearstatcache(true, $part);
        $current = is_file($part) ? (int) filesize($part) : 0;
        if ($offset !== $current) {
            // Le client se recale sur l'offset réel (reprise déterministe).
            throw new HttpException('Décalage de reprise : reprise à l\'octet validé.', 409, ['offset' => $current]);
        }
        $in = fopen('php://input', 'rb');
        $out = fopen($part, 'ab');
        if (!flock($out, LOCK_EX | LOCK_NB)) {
            throw new HttpException('Un autre envoi écrit déjà ce fichier.', 409);
        }
        $limit = self::chunkSize();
        $written = 0;
        try {
            while (!feof($in)) {
                $data = fread($in, 262144);
                if ($data === false || $data === '') {
                    break;
                }
                $written += strlen($data);
                if ($written > $limit || $offset + $written > (int) $t['bytes_total']) {
                    ftruncate($out, $offset);
                    throw new HttpException('Morceau trop volumineux.', 413);
                }
                fwrite($out, $data);
            }
            fflush($out);
        } finally {
            flock($out, LOCK_UN);
            fclose($out);
            fclose($in);
        }
        $acked = $offset + $written;
        Transfer::update($transferId, ['bytes_acked' => $acked]);
        return $acked;
    }

    public static function complete(int $userId, int $transferId): array
    {
        $t = self::active($userId, $transferId);
        $part = TransferEngine::partFile($transferId);
        clearstatcache(true, $part);
        $size = is_file($part) ? (int) filesize($part) : -1;
        if ($size !== (int) $t['bytes_total']) {
            throw new HttpException("Envoi incomplet : $size / {$t['bytes_total']} octets.", 409);
        }
        $dest = $t['dest_path'];
        Workspace::mkdirs($userId, PathGuard::parent($dest));
        $mtime = $t['source_mtime'] ? strtotime($t['source_mtime'] . ' UTC') : null;
        $info = Workspace::commitFile($userId, $part, $dest, $mtime ?: null);
        Transfer::finish($transferId, 'done', null, ['sha256' => $info['sha256'], 'bytes_acked' => $size]);
        ActivityLog::log($userId, 'upload', $dest, ['bytes' => $size, 'sha256' => $info['sha256'], 'mime' => $info['mime']], null, $transferId);
        return $info;
    }

    public static function abort(int $userId, int $transferId): void
    {
        $t = Transfer::owned($transferId, $userId);
        if ($t['direction'] === 'browser_upload' && $t['state'] === 'running') {
            Transfer::finish($transferId, 'cancelled');
            @unlink(TransferEngine::partFile($transferId));
        }
    }

    private static function active(int $userId, int $transferId): array
    {
        $t = Transfer::owned($transferId, $userId);
        if ($t['direction'] !== 'browser_upload' || $t['state'] !== 'running') {
            throw new HttpException('Cet envoi n\'est plus actif.', 409);
        }
        return $t;
    }

    /** Envoi classique sans JavaScript (formulaire multipart). */
    public static function fromForm(int $userId, string $dir, array $file, string $policy): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpException(self::uploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)), 422);
        }
        $size = (int) $file['size'];
        $init = self::init($userId, $dir, (string) $file['name'], $size, time(), $policy);
        if (!empty($init['skipped'])) {
            return $init['reason'];
        }
        $part = TransferEngine::partFile($init['transfer_id']);
        if (!move_uploaded_file($file['tmp_name'], $part)) {
            throw new HttpException('Impossible d\'enregistrer l\'envoi.', 500);
        }
        Transfer::update($init['transfer_id'], ['bytes_acked' => $size]);
        $info = self::complete($userId, $init['transfer_id']);
        return 'Fichier envoyé : ' . $info['path'];
    }

    private static function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Fichier trop volumineux pour la configuration du serveur.',
            UPLOAD_ERR_PARTIAL => 'Envoi interrompu.',
            UPLOAD_ERR_NO_FILE => 'Aucun fichier reçu.',
            default => 'Erreur d\'envoi (code ' . $code . ').',
        };
    }
}
