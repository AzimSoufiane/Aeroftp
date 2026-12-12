<?php
declare(strict_types=1);

namespace AeroFTP\Controllers;

use AeroFTP\Core\Auth;
use AeroFTP\Core\HttpException;
use AeroFTP\Core\Request;
use AeroFTP\Core\Response;
use AeroFTP\Core\Session;
use AeroFTP\Core\View;

abstract class Controller
{
    protected function view(string $template, array $data = [], int $status = 200): void
    {
        View::render($template, $data + ['user' => Auth::user()], $status);
    }

    protected function json(array $data, int $status = 200): void
    {
        Response::json($data, $status);
    }

    protected function redirect(string $path, ?string $flashType = null, ?string $message = null): void
    {
        if ($flashType !== null && $message !== null) {
            Session::flash($flashType, $message);
        }
        Response::redirect($path);
    }

    /** Liste de chaînes depuis le corps JSON (ex. « paths »). */
    protected function stringList(string $key, int $max = 1000): array
    {
        $raw = Request::json()[$key] ?? ($_POST[$key] ?? []);
        if (!is_array($raw)) {
            throw new HttpException("Paramètre « $key » invalide.", 422);
        }
        $out = [];
        foreach ($raw as $v) {
            if (!is_string($v) || $v === '') {
                throw new HttpException("Paramètre « $key » invalide.", 422);
            }
            $out[] = $v;
        }
        if (!$out || count($out) > $max) {
            throw new HttpException('Sélection vide ou trop grande.', 422);
        }
        return $out;
    }

    protected function intInput(string $key): int
    {
        $v = Request::input($key);
        if (!ctype_digit($v)) {
            throw new HttpException("Paramètre « $key » invalide.", 422);
        }
        return (int) $v;
    }
}
