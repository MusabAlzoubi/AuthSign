<?php

declare(strict_types=1);

namespace common\components;

/**
 * Yii request with the legacy front controllers' routing semantics, so the HTTP
 * contract of the legacy issuer is kept exactly:
 *
 *  - The method is the real transport method ($_SERVER['REQUEST_METHOD']), never a
 *    `_method` body field or an X-Http-Method-Override header.
 *  - The path is normalised the way the legacy issuer does it: trailing slashes are
 *    dropped, anything up to a `/index.php` segment is removed, and the path is NOT
 *    percent-decoded (`/oauth/%74oken` is not `/oauth/token`). The dashboard decodes
 *    the segments it needs (client ids, kids) itself, like the legacy panel did.
 *  - $stripPrefix removes a mount prefix (the dashboard's AUTH_ADMIN_BASE).
 */
class Request extends \yii\web\Request
{
    /** @var string path prefix to strip before routing ('' = none) */
    public $stripPrefix = '';

    public function getMethod()
    {
        return isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
    }

    protected function resolvePathInfo()
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if ($this->stripPrefix !== '') {
            $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
            if ($path !== $this->stripPrefix && strpos($path, $this->stripPrefix . '/') !== 0) {
                return "\0outside-base"; // matches no rule → 404
            }
            $uri = substr($path, strlen($this->stripPrefix)) ?: '/';
        }

        return ltrim(self::legacyPath($uri), '/');
    }

    /** The path exactly as the legacy issuer computes it (always starts with '/'). */
    public static function legacyPath(string $requestUri): string
    {
        $path = rtrim(parse_url($requestUri, PHP_URL_PATH) ?: '/', '/');

        $stripped = preg_replace('#^.*/index\.php#', '', $path);
        return '/' . ltrim($stripped !== null ? $stripped : $path, '/');
    }
}
