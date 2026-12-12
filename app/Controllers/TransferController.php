<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\Transfer;

final class TransferController extends Controller
{
    public function index(): void
    {
        $this->view('transfers/index', ['title' => 'Transferts', 'transfers' => Transfer::recent(Auth::id())]);
    }

    public function list(): void
    {
        $rows = Transfer::recent(Auth::id(), 300);
        $out = array_map(fn($t) => [
            'id' => (int) $t['id'], 'direction' => $t['direction'], 'site' => $t['site_name'],
            'source' => $t['source_path'], 'dest' => $t['dest_path'], 'state' => $t['state'],
            'total' => (int) $t['bytes_total'], 'acked' => (int) $t['bytes_acked'],
            'rate' => (float) $t['rate_ema_bps'], 'attempts' => (int) $t['attempts'],
            'error' => $t['error_message'], 'sha256' => $t['sha256'], 'next' => $t['next_attempt_at'],
            'created' => $t['created_at'],
        ], $rows);
        $stats = Transfer::stats(Auth::id());
        $this->json(['transfers' => $out, 'stats' => [
            'active' => (int) ($stats['active'] ?? 0), 'queued' => (int) ($stats['queued'] ?? 0),
            'rate' => (float) ($stats['rate'] ?? 0), 'remaining' => (int) ($stats['remaining'] ?? 0),
        ]]);
    }

    public function cancel(): void
    {
        $id = $this->intInput('id');
        $t = Transfer::owned($id, Auth::id());
        $ok = Transfer::cancel($id, Auth::id());
        if ($ok) {
            ActivityLog::log(Auth::id(), 'transfer_cancelled', $t['source_path'], [], $t['site_id'] ? (int) $t['site_id'] : null, $id);
        }
        $this->json(['ok' => $ok]);
    }

    public function retry(): void
    {
        $this->json(['ok' => Transfer::retry($this->intInput('id'), Auth::id())]);
    }

    public function clear(): void
    {
        Transfer::clearFinished(Auth::id());
        $this->json(['ok' => true]);
    }
}
