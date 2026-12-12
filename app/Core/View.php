<?php
declare(strict_types=1);

namespace AeroFTP\Core;

final class View
{
    public static function render(string $template, array $data = [], int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $content = self::capture($template, $data);
        echo self::capture('layout', $data + ['content' => $content]);
    }

    public static function capture(string $template, array $data = []): string
    {
        $file = dirname(__DIR__) . '/Views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vue introuvable : $template");
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }
}
