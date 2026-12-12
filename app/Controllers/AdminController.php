<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\Request;
use AeroFTP\Models\ActivityLog;
use AeroFTP\Models\User;

/** Administration des comptes (rôle « admin »). */
final class AdminController extends Controller
{
    public function users(): void
    {
        $this->view('admin/users', ['title' => 'Utilisateurs', 'users' => User::all()]);
    }

    public function update(): void
    {
        $id = $this->intInput('id');
        $target = User::find($id) ?? throw new HttpException('Utilisateur introuvable.', 404);
        $role = Request::post('role') === 'admin' ? 'admin' : 'user';
        $active = Request::post('is_active') === '1';
        $quotaMb = Request::post('quota_mb', '0');
        if (!ctype_digit($quotaMb) || (int) $quotaMb > 104857600) {
            throw new HttpException('Quota invalide.', 422);
        }
        // Garde-fou : il doit toujours rester un administrateur actif.
        $wasActiveAdmin = $target['role'] === 'admin' && $target['is_active'];
        if ($wasActiveAdmin && ($role !== 'admin' || !$active) && User::adminCount() <= 1) {
            $this->redirect('/admin/users', 'error', 'Impossible : ce compte est le dernier administrateur actif.');
            return;
        }
        User::update($id, $role, (int) $quotaMb * 1048576, $active);
        ActivityLog::log(Auth::id(), 'user_update', $target['username'],
            ['role' => $role, 'active' => $active, 'quota_mb' => (int) $quotaMb]);
        $this->redirect('/admin/users', 'success', 'Compte « ' . $target['username'] . ' » mis à jour.');
    }
}
