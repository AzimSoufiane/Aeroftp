<?php
declare(strict_types=1);

namespace AeroFTP\Core;

final class Router
{
    /** @var array<string, array<string, array{0: callable|array, 1: array}>> */
    private array $routes = [];

    public function get(string $path, callable|array $handler, array $opts = []): void
    {
        $this->routes['GET'][$path] = [$handler, $opts];
    }

    public function post(string $path, callable|array $handler, array $opts = []): void
    {
        $this->routes['POST'][$path] = [$handler, $opts];
    }

    public function dispatch(string $method, string $path): void
    {
        $route = $this->routes[$method][$path] ?? null;
        if ($route === null) {
            $allowed = array_keys(array_filter($this->routes, fn($r) => isset($r[$path])));
            if ($allowed) {
                header('Allow: ' . implode(', ', $allowed));
                throw new HttpException('Méthode non autorisée.', 405);
            }
            throw new HttpException('Page introuvable.', 404);
        }
        [$handler, $opts] = $route;
        if ($method === 'POST') {
            Csrf::check();
        }
        $auth = $opts['auth'] ?? 'user';
        if ($auth !== 'guest' && $auth !== 'any') {
            Auth::require($auth === 'admin');
        }
        if (is_array($handler)) {
            [$class, $action] = $handler;
            (new $class())->$action();
        } else {
            $handler();
        }
    }
}
