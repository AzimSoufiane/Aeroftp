<?php
declare(strict_types=1);

// Serveur intégré de PHP (php -S) : sert directement les fichiers statiques existants.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($file !== __DIR__ . '/' && is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use AeroFTP\Core\App;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\Request;
use AeroFTP\Core\Response;
use AeroFTP\Core\Session;
use AeroFTP\Core\View;
use AeroFTP\Drivers\DriverException;

Response::securityHeaders();

try {
    Session::start();
    $router = require dirname(__DIR__) . '/app/routes.php';
    $router->dispatch(Request::method() === 'HEAD' ? 'GET' : Request::method(), Request::path());
} catch (HttpException | DriverException $e) {
    $isDriver = $e instanceof DriverException;
    $status = $isDriver
        ? ($e->kind() === DriverException::NOT_FOUND ? 404 : 502)
        : $e->status();
    if (!$isDriver && $status === 401 && !Request::wantsJson()) {
        Response::redirect('/login');
        return;
    }
    if (Request::wantsJson()) {
        Response::json(['error' => $e->getMessage()] + ($isDriver ? ['kind' => $e->kind()] : $e->extra()), $status);
    } elseif ($isDriver || in_array($status, [400, 409, 413, 419, 422], true)) {
        Session::flash('error', $e->getMessage());
        $back = $_SERVER['HTTP_REFERER'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        Response::redirect($back !== '' && parse_url($back, PHP_URL_HOST) === explode(':', $host)[0]
            ? (string) (parse_url($back, PHP_URL_PATH) . (($q = parse_url($back, PHP_URL_QUERY)) ? "?$q" : ''))
            : '/files');
    } else {
        View::render('errors/error', ['title' => 'Erreur', 'status' => $status, 'message' => $e->getMessage(),
            'user' => \AeroFTP\Core\Auth::user()], $status);
    }
} catch (\Throwable $e) {
    error_log('[AeroFTP] ' . $e);
    $message = App::config('app.debug') ? $e->getMessage() : 'Erreur interne du serveur.';
    if (Request::wantsJson()) {
        Response::json(['error' => $message], 500);
    } else {
        http_response_code(500);
        echo '<!doctype html><meta charset="utf-8"><title>Erreur</title><p>' . htmlspecialchars($message) . '</p>';
    }
}
