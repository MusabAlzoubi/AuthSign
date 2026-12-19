<?php

declare(strict_types=1);

/**
 * Minimal issuer front controller. Point a vhost DocumentRoot at this `public/`
 * directory only (nothing else is web-reachable). Wire it to the DB and the
 * signing key via environment variables.
 *
 * Endpoints:
 *   POST /oauth/token
 *   POST /oauth/introspect          (RFC 7662; caller must authenticate as a client)
 *   GET  /.well-known/jwks.json
 *   GET  /.well-known/oauth-authorization-server
 *   GET  /oauth/revocations         (restrict to the internal network at the vhost)
 */

require dirname(__DIR__) . '/vendor/autoload.php'; // or the package's own autoloader

use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\Repository\PdoClientRepository;
use AuthSign\Issuer\Repository\PdoKeyStore;

$env = static function (string $name) {
    $value = getenv($name);
    if ($value === false || $value === '') {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'server_error', 'error_description' => "Missing config: {$name}"]);
        exit;
    }
    return $value;
};

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$pdo = new PDO(
    $env('AUTH_DB_DSN'),
    $env('AUTH_DB_USER'),
    $env('AUTH_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

$issuer = new Issuer(
    new PdoClientRepository($pdo),
    // Retired keys stay published for one max token lifetime + leeway.
    new PdoKeyStore($pdo, $env('AUTH_SIGNING_KEY'), $env('AUTH_SIGNING_KID'), (int) (getenv('AUTH_MAX_TTL') ?: 3600) + 60),
    $env('AUTH_ISSUER_URL'),
    $env('AUTH_AUDIENCE'),
    (int) (getenv('AUTH_DEFAULT_TTL') ?: 600),
    (int) (getenv('AUTH_MAX_TTL') ?: 3600)
);

// Rate limiting on the sensitive endpoints, backed by a file cache (swap the
// cache for APCu/Redis under load). Limits are per fixed window, by IP and by
// client id, and tunable via env.
$cacheDir = getenv('AUTH_CACHE_DIR') ?: (sys_get_temp_dir() . '/authsign-cache');
$rlCache = new FileCache($cacheDir);
$rlWindow = (int) (getenv('AUTH_RL_WINDOW') ?: 60);
$ipLimiter = new RateLimiter($rlCache, (int) (getenv('AUTH_RL_IP') ?: 120), $rlWindow, null, 'authsign.rl.ip.');
$clientLimiter = new RateLimiter($rlCache, (int) (getenv('AUTH_RL_CLIENT') ?: 60), $rlWindow, null, 'authsign.rl.cli.');
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
// Normalise so it works whether or not the vhost strips a script-name prefix.
$path = '/' . ltrim(preg_replace('#^.*/index\.php#', '', $path) ?: $path, '/');

try {
    if ($method === 'POST' && $path === '/oauth/token') {
        rateLimit($ipLimiter, $clientIp);
        [$clientId, $clientSecret] = resolveClientCredentials();
        if ($clientId !== '') {
            rateLimit($clientLimiter, $clientId);
        }
        $response = $issuer->issueToken($clientId, $clientSecret, $_POST);
        echo json_encode($response);
        return;
    }

    if ($method === 'POST' && $path === '/oauth/introspect') {
        rateLimit($ipLimiter, $clientIp);
        // RFC 7662: the introspection endpoint must be protected.
        [$callerId, $callerSecret] = resolveClientCredentials();
        if (!$issuer->verifyClient($callerId, $callerSecret)) {
            throw OAuthException::invalidClient();
        }
        echo json_encode($issuer->introspect((string) ($_POST['token'] ?? '')));
        return;
    }

    if ($method === 'GET' && $path === '/.well-known/jwks.json') {
        echo json_encode($issuer->jwks());
        return;
    }

    if ($method === 'GET' && $path === '/.well-known/oauth-authorization-server') {
        echo json_encode($issuer->metadata());
        return;
    }

    if ($method === 'GET' && $path === '/oauth/revocations') {
        echo json_encode($issuer->revocations());
        return;
    }

    http_response_code(404);
    echo json_encode(['error' => 'not_found', 'error_description' => 'Unknown endpoint.']);
} catch (OAuthException $e) {
    http_response_code($e->status());
    if ($e->error() === 'invalid_client') {
        header('WWW-Authenticate: Basic realm="authsign"');
    }
    if ($e->status() === 429) {
        header('Retry-After: ' . max($ipLimiter->retryAfter(), $clientLimiter->retryAfter()));
    }
    echo json_encode($e->toArray());
} catch (\Throwable $e) {
    http_response_code(500);
    // Do not leak internal detail (or anything secret) to the caller.
    echo json_encode(['error' => 'server_error', 'error_description' => 'Internal error.']);
}

/** Count a hit and reject with 429 once the window limit is exceeded. */
function rateLimit(RateLimiter $limiter, string $id): void
{
    if (!$limiter->hit($id)) {
        throw OAuthException::tooManyRequests();
    }
}

/**
 * Client credentials via HTTP Basic (preferred) or form body (client_secret_post).
 *
 * @return array{0:string,1:string}
 */
function resolveClientCredentials(): array
{
    if (isset($_SERVER['PHP_AUTH_USER'])) {
        return [(string) $_SERVER['PHP_AUTH_USER'], (string) ($_SERVER['PHP_AUTH_PW'] ?? '')];
    }
    // Some SAPIs pass Basic creds only in the raw header.
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (stripos($header, 'Basic ') === 0) {
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded !== false && strpos($decoded, ':') !== false) {
            [$id, $secret] = explode(':', $decoded, 2);
            return [$id, $secret];
        }
    }

    return [(string) ($_POST['client_id'] ?? ''), (string) ($_POST['client_secret'] ?? '')];
}
