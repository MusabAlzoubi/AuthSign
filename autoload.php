<?php

declare(strict_types=1);

/**
 * Dependency-free PSR-4 autoloader for AuthSign\, so the package runs without a
 * Composer install. If Composer's autoloader exists, prefer it.
 */

$composer = __DIR__ . '/vendor/autoload.php';
if (is_file($composer)) {
    require $composer;

    return;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'AuthSign\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
