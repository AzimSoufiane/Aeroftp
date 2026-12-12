<?php
declare(strict_types=1);

namespace AeroFTP\Models;

use AeroFTP\Core\App;
use AeroFTP\Core\Request;

/** Journal d'audit : chaque action significative laisse une trace. */
final class ActivityLog
{
    public const LABELS = [
        'register' => 'Inscription', 'login' => 'Connexion', 'login_failed' => 'Échec de connexion',
        'logout' => 'Déconnexion', 'upload' => 'Envoi', 'download' => 'Téléchargement',
        'rename' => 'Renommage', 'move' => 'Déplacement', 'delete' => 'Suppression', 'mkdir' => 'Nouveau dossier',
        'site_create' => 'Site créé', 'site_update' => 'Site modifié', 'site_delete' => 'Site supprimé',
        'site_trust' => 'Clé d\'hôte approuvée', 'transfer_queued' => 'Transfert en file',
        'transfer_done' => 'Transfert terminé', 'transfer_failed' => 'Transfert échoué',
        'transfer_cancelled' => 'Transfert annulé', 'user_update' => 'Utilisateur modifié',
    ];

    public static function log(
        ?int $userId,
        string $action,
        ?string $target = null,
        array $details = [],
        ?int $siteId = null,
        ?int $transferId = null,
    ): void {
        $ip = Request::ip();
        App::db()->run(
            'INSERT INTO activity_log (user_id, action, target, site_id, transfer_id, ip_address, user_agent, details)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId, $action, $target === null ? null : mb_substr($target, 0, 1024),
                $siteId, $transferId,
                $ip !== null ? (@inet_pton($ip) ?: null) : null,
                PHP_SAPI === 'cli' ? 'worker' : Request::userAgent(),
                $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            ]
        );
    }

    /** Pagination par utilisateur (ou globale pour l'administrateur si $userId = null). */
    public static function page(?int $userId, int $page, int $perPage = 50, string $action = ''): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'a.user_id = ?';
            $params[] = $userId;
        }
        if ($action !== '' && isset(self::LABELS[$action])) {
            $where[] = 'a.action = ?';
            $params[] = $action;
        }
        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) App::db()->value("SELECT COUNT(*) FROM activity_log a $sqlWhere", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = App::db()->all(
            "SELECT a.*, u.username, s.name AS site_name
               FROM activity_log a
               LEFT JOIN users u ON u.id = a.user_id
               LEFT JOIN sites s ON s.id = a.site_id
               $sqlWhere ORDER BY a.id DESC LIMIT $perPage OFFSET $offset",
            $params
        );
        foreach ($rows as &$r) {
            $r['ip'] = $r['ip_address'] !== null ? (@inet_ntop($r['ip_address']) ?: '') : '';
        }
        return ['rows' => $rows, 'total' => $total, 'pages' => max(1, (int) ceil($total / $perPage))];
    }
}
