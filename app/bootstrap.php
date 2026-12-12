<?php
declare(strict_types=1);

use AeroFTP\Core\App;

define('AERO_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'AeroFTP\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/Core/helpers.php';

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

$configFile = getenv('AEROFTP_CONFIG') ?: AERO_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    $configFile = AERO_ROOT . '/config/config.example.php';
}
App::init(require $configFile);
