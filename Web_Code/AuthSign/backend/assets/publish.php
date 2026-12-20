<?php

/**
 * Copies the pinned Bootstrap CSS into backend/web/vendor/ (run by Composer after
 * install and update; safe to run again by hand: php backend/assets/publish.php).
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

try {
    $dir = \backend\assets\BootstrapAsset::publish(dirname(__DIR__, 2));
    fwrite(STDOUT, 'Bootstrap ' . \backend\assets\BootstrapAsset::VERSION . ' published to ' . substr($dir, strlen(dirname(__DIR__, 2)) + 1) . "\n");
} catch (\RuntimeException $e) {
    fwrite(STDERR, 'AuthSign: ' . $e->getMessage() . "\n");
    exit(1);
}
