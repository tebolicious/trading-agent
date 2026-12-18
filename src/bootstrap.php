<?php
declare(strict_types=1);

define('TA_ROOT', dirname(__DIR__));
date_default_timezone_set('UTC');

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'TA\\', 3) !== 0) {
        return;
    }
    $path = TA_ROOT . '/src/' . str_replace('\\', '/', substr($class, 3)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

$cfgFile = TA_ROOT . '/config/config.php';
if (!is_file($cfgFile)) {
    $msg = "Missing config/config.php. Copy config/config.example.php and fill it in.\n";
    PHP_SAPI === 'cli' ? fwrite(STDERR, $msg) : print($msg);
    exit(1);
}
TA\Config::load(require $cfgFile);
