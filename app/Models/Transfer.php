<?php
declare(strict_types=1);

namespace AeroFTP\Models;

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;

/** File d'attente persistante des transferts (MySQL). */
final class Transfer
{
    public const FINISHED = ['done', 'skipped', 'failed', 'cancelled'];
    public const LABELS = [
        'queued' => 'En attente', 'running' => 'En cours', 'retrying' => 'Reconnexion…',
        'done' => 'Terminé', 'skipped' => 'Ignoré', 'failed' => 'Échec', 'cancelled' => 'Annulé',
    ];
    public const DIRECTIONS = [
        'browser_upload' => '↑ Envoi navigateur', 'browser_download' => '↓ Téléchargement navigateur',
        'get' => '↓ Distant → espace', 'put' => '↑ Espace → distant',
    ];

    public static function create(array $t): int
    {
        return App::db()->insert(
            'INSERT INTO transfers (user_id, site_id, batch_id, direction, source_path, dest_path, state,
                                    conflict_policy, bytes_total, bytes_acked, source_mtime)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $t['user_id'], $t['site_id'] ?? null, $t['batch_id'] ?? null, $t['direction'],
                $t['source_path'], $t['dest_path'], $t['state'] ?? 'queued',
                $t['conflict_policy'] ?? 'newer', $t['bytes_total'] ?? 0, $t['bytes_acked'] ?? 0,
                $t['source_mtime'] ?? null,
            ]
        );
    }

    public static function find(int $id): ?array
    {
        return App::db()->one('SELECT * FROM transfers WHERE id = ?', [$id]);
    }

    public static function owned(int $id, int $userId): array
    {
        $t = App::db()->one('SELECT * FROM transfers WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($t === null) {
            throw new HttpException('Transfert introuvable.', 404);
        }
        return $t;
    }

    public static function recent(int $userId, int $limit = 200): array
    {
        return App::db()->all(
            "SELECT t.*, s.name AS site_name FROM transfers t LEFT JOIN sites s ON s.id = t.site_id
              WHERE t.user_id = ?
              ORDER BY (t.state IN ('running','retrying','queued')) DESC, t.id DESC
              LIMIT $limit",
            [$userId]
        );
    }

    public static function update(int $id, array $cols): void
    {
        if (!$cols) {
            return;
        }
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($cols)));
        App::db()->run("UPDATE transfers SET $set WHERE id = ?", [...array_values($cols), $id]);
    }

    /**
     * Réserve atomiquement la prochaine tâche prête (FOR UPDATE SKIP LOCKED) pour un worker.
     * Remet d'abord en file les tâches dont le worker a cessé de battre.
     */
    public static function claim(string $workerId, int $leaseSeconds): ?array
    {
        $db = App::db();
        $db->run(
            "UPDATE transfers SET state = 'retrying', worker_id = NULL, next_attempt_at = UTC_TIMESTAMP()
              WHERE state = 'running' AND direction IN ('get','put')
                AND heartbeat_at < UTC_TIMESTAMP() - INTERVAL ? SECOND",
            [$leaseSeconds]
        );
        return $db->transaction(function ($db) use ($workerId) {
            $row = $db->one(
                "SELECT * FROM transfers
                  WHERE state IN ('queued','retrying') AND direction IN ('get','put')
                    AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())
                  ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED"
            );
            if ($row === null) {
                return null;
            }
            $db->run(
                "UPDATE transfers SET state = 'running', worker_id = ?, heartbeat_at = UTC_TIMESTAMP(),
                        started_at = COALESCE(started_at, UTC_TIMESTAMP()), attempts = attempts + 1
                  WHERE id = ?",
                [$workerId, $row['id']]
            );
            $row['attempts']++;
            $row['state'] = 'running';
            return $row;
        });
    }

    public static function heartbeat(int $id, int $acked, float $rate): string
    {
        App::db()->run(
            "UPDATE transfers SET bytes_acked = ?, rate_ema_bps = ?, heartbeat_at = UTC_TIMESTAMP()
              WHERE id = ? AND state = 'running'",
            [$acked, $rate, $id]
        );
        // Renvoie l'état courant : permet l'annulation depuis l'interface.
        return (string) App::db()->value('SELECT state FROM transfers WHERE id = ?', [$id]);
    }

    public static function finish(int $id, string $state, ?string $error = null, array $extra = []): void
    {
        self::update($id, $extra + [
            'state' => $state, 'error_message' => $error === null ? null : mb_substr($error, 0, 1000),
            'finished_at' => gmdate('Y-m-d H:i:s'), 'worker_id' => null, 'rate_ema_bps' => 0,
        ]);
    }

    public static function cancel(int $id, int $userId): bool
    {
        return App::db()->run(
            "UPDATE transfers SET state = 'cancelled', finished_at = UTC_TIMESTAMP(), rate_ema_bps = 0
              WHERE id = ? AND user_id = ? AND state IN ('queued','running','retrying')",
            [$id, $userId]
        )->rowCount() > 0;
    }

    public static function retry(int $id, int $userId): bool
    {
        return App::db()->run(
            "UPDATE transfers SET state = 'queued', attempts = 0, error_message = NULL, finished_at = NULL,
                    next_attempt_at = NULL
              WHERE id = ? AND user_id = ? AND state IN ('failed','cancelled') AND direction IN ('get','put')",
            [$id, $userId]
        )->rowCount() > 0;
    }

    public static function clearFinished(int $userId): void
    {
        // L'historique reste dans activity_log ; on masque seulement les lignes terminées.
        App::db()->run(
            "DELETE FROM transfers WHERE user_id = ? AND state IN ('done','skipped','failed','cancelled')",
            [$userId]
        );
    }

    public static function stats(int $userId): array
    {
        return App::db()->one(
            "SELECT SUM(state IN ('running','retrying')) AS active, SUM(state = 'queued') AS queued,
                    COALESCE(SUM(IF(state = 'running', rate_ema_bps, 0)), 0) AS rate,
                    COALESCE(SUM(IF(state IN ('running','retrying','queued'), bytes_total - bytes_acked, 0)), 0) AS remaining
               FROM transfers WHERE user_id = ?",
            [$userId]
        ) ?? [];
    }
}
