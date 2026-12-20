<?php
/**
 * Router for PHP's built-in server — local development and tests only:
 *
 *   php -S 127.0.0.1:8080 -t api/web     router.php
 *   php -S 127.0.0.1:8081 -t backend/web router.php
 *
 * Serves existing static files (css/js) as is; everything else goes to index.php.
 * Production uses Apache or nginx with the web root set to api/web or backend/web.
 */
$root = (string) $_SERVER['DOCUMENT_ROOT'];
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path !== '/' && strpos($path, '..') === false && preg_match('#\.(css|js|map|txt|ico|woff2)$#', $path) === 1 && is_file($root . $path)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $root . '/index.php';
