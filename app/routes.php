<?php
declare(strict_types=1);

use AeroFTP\Controllers\ActivityController;
use AeroFTP\Controllers\AdminController;
use AeroFTP\Controllers\AuthController;
use AeroFTP\Controllers\FileController;
use AeroFTP\Controllers\RemoteController;
use AeroFTP\Controllers\SiteController;
use AeroFTP\Controllers\TransferController;
use AeroFTP\Core\Router;

$r = new Router();
$guest = ['auth' => 'guest'];
$admin = ['auth' => 'admin'];

// Authentification
$r->get('/', [FileController::class, 'home'], ['auth' => 'any']);
$r->get('/login', [AuthController::class, 'showLogin'], $guest);
$r->post('/login', [AuthController::class, 'login'], $guest);
$r->get('/register', [AuthController::class, 'showRegister'], $guest);
$r->post('/register', [AuthController::class, 'register'], $guest);
$r->post('/logout', [AuthController::class, 'logout']);

// Espace de travail
$r->get('/files', [FileController::class, 'index']);
$r->get('/files/download', [FileController::class, 'download']);
$r->post('/files/upload', [FileController::class, 'uploadForm']);
$r->get('/api/local/list', [FileController::class, 'list']);
$r->post('/api/local/mkdir', [FileController::class, 'mkdir']);
$r->post('/api/local/rename', [FileController::class, 'rename']);
$r->post('/api/local/move', [FileController::class, 'move']);
$r->post('/api/local/delete', [FileController::class, 'delete']);
$r->post('/api/upload/init', [FileController::class, 'uploadInit']);
$r->post('/api/upload/chunk', [FileController::class, 'uploadChunk']);
$r->post('/api/upload/complete', [FileController::class, 'uploadComplete']);
$r->post('/api/upload/abort', [FileController::class, 'uploadAbort']);

// Serveur distant
$r->get('/api/remote/list', [RemoteController::class, 'list']);
$r->post('/api/remote/mkdir', [RemoteController::class, 'mkdir']);
$r->post('/api/remote/rename', [RemoteController::class, 'rename']);
$r->post('/api/remote/move', [RemoteController::class, 'move']);
$r->post('/api/remote/delete', [RemoteController::class, 'delete']);
$r->post('/api/transfers/queue', [RemoteController::class, 'queue']);

// File de transferts
$r->get('/transfers', [TransferController::class, 'index']);
$r->get('/api/transfers', [TransferController::class, 'list']);
$r->post('/api/transfers/cancel', [TransferController::class, 'cancel']);
$r->post('/api/transfers/retry', [TransferController::class, 'retry']);
$r->post('/api/transfers/clear', [TransferController::class, 'clear']);

// Gestionnaire de sites
$r->get('/sites', [SiteController::class, 'index']);
$r->get('/sites/edit', [SiteController::class, 'form']);
$r->post('/sites/save', [SiteController::class, 'save']);
$r->post('/sites/delete', [SiteController::class, 'delete']);
$r->get('/sites/hostkey', [SiteController::class, 'hostKey']);
$r->post('/sites/trust', [SiteController::class, 'trust']);
$r->post('/api/sites/test', [SiteController::class, 'test']);

// Audit et administration
$r->get('/activity', [ActivityController::class, 'index']);
$r->get('/admin/users', [AdminController::class, 'users'], $admin);
$r->post('/admin/users/update', [AdminController::class, 'update'], $admin);

return $r;
