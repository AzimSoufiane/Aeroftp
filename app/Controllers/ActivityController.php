<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\Request;
use AeroFTP\Models\ActivityLog;

/** Journal d'audit : le sien, ou celui de tous pour un administrateur. */
final class ActivityController extends Controller
{
    public function index(): void
    {
        $all = Auth::isAdmin() && Request::query('all') === '1';
        $page = max(1, (int) Request::query('page', '1'));
        $action = Request::query('action');
        $result = ActivityLog::page($all ? null : Auth::id(), $page, 50, $action);
        $this->view('activity/index', [
            'title' => 'Activité', 'all' => $all, 'page' => $page, 'action' => $action,
            'labels' => ActivityLog::LABELS,
        ] + $result);
    }
}
