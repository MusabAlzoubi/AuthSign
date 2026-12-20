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

// Exceptions must never carry call arguments (DSN, DB password, private key PEM)
// into a trace that could be displayed or logged (AS-22).
ini_set('zend.exception_ignore_args', '1');

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__) . '/autoload.php';

use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\FormFields;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\TokenEndpoint;
use AuthSign\Issuer\Repository\PdoClientRepository;
use AuthSign\Issuer\Repository\PdoIssuedTokenStore;
use AuthSign\Issuer\Repository\PdoKeyStore;
use AuthSign\Issuer\Repository\PdoSecurityEventLog;
use AuthSign\Support\ClientIp;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

try {
    [$issuer, $pdo] = buildIssuer();
} catch (\Throwable $e) {
    // Log only the exception class and our own messages: never the PDO message,
    // the trace, or any config value (AS-22).
    error_log('AuthSign issuer: startup failed: ' . ($e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage() : get_class($e)));
    http_response_code(500);
    echo json_encode(['error' => 'server_error', 'error_description' => 'Internal error.']);
    exit;
}

// Rate limiting on the sensitive endpoints, backed by a file cache with atomic
// counters (per node; use a shared Redis-backed Cache + AtomicCounter for a
// cluster-wide limit). Fixed windows, tunable via env:
//   AUTH_RL_IP         requests per window per client IP
//   AUTH_RL_CLIENT     tokens issued per window per AUTHENTICATED client (runaway cap)
//   AUTH_RL_CLIENT_FAIL failed authentications per window per client id; over it,
//                      failures get 429 — a correct secret is never blocked by them
//   AUTH_TRUSTED_PROXIES comma-separated IPs/CIDRs whose X-Forwarded-For is believed
// Default under the package's var/ (0700), never a shared /tmp (SEC-14).
$cacheDir = getenv('AUTH_CACHE_DIR') ?: (dirname(__DIR__) . '/var/cache');
try {
    $rlCache = new FileCache($cacheDir);
} catch (\RuntimeException $e) {
    error_log('AuthSign issuer: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'server_error', 'error_description' => 'Internal error.']);
    exit;
}
$rlWindow = (int) (getenv('AUTH_RL_WINDOW') ?: 60);
$ipLimiter = new RateLimiter($rlCache, (int) (getenv('AUTH_RL_IP') ?: 120), $rlWindow, null, 'authsign.rl.ip.');
$clientLimiter = new RateLimiter($rlCache, (int) (getenv('AUTH_RL_CLIENT') ?: 60), $rlWindow, null, 'authsign.rl.cli.');
$failLimiter = new RateLimiter($rlCache, (int) (getenv('AUTH_RL_CLIENT_FAIL') ?: 20), $rlWindow, null, 'authsign.rl.fail.');
// Security events (SEC-13) as one JSON line each in the PHP error log, for the SIEM.
// Context is limited to client_id / jti / scope / ip / error — never secrets or tokens.
// Refused requests also go to audit_log (dashboard Failures page; migration 007).
$dbEvents = new PdoSecurityEventLog($pdo, new RateLimiter($rlCache, 1, $rlWindow, null, 'authsign.rl.logged.'));
$securityLog = static function (string $event, array $context) use ($dbEvents): void {
    error_log('authsign.security ' . json_encode(['event' => $event, 'at' => gmdate('c')] + $context, JSON_UNESCAPED_SLASHES));
    $dbEvents($event, $context);
};
// Every issued token is recorded (jti, never the token) before it is returned; fail closed.
$endpoint = new TokenEndpoint($issuer, $ipLimiter, $clientLimiter, $failLimiter, $securityLog, new PdoIssuedTokenStore($pdo));
$clientIp = ClientIp::resolve($_SERVER, ClientIp::parseList((string) getenv('AUTH_TRUSTED_PROXIES')));

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
// Normalise so it works whether or not the vhost strips a script-name prefix.
$path = '/' . ltrim(preg_replace('#^.*/index\.php#', '', $path) ?: $path, '/');

try {
    if ($method === 'POST' && $path === '/oauth/token') {
        [$clientId, $clientSecret] = resolveClientCredentials();
        echo json_encode($endpoint->token($clientIp, $clientId, $clientSecret, FormFields::normalise($_POST)));
        return;
    }

    if ($method === 'POST' && $path === '/oauth/introspect') {
        // RFC 7662: the introspection endpoint must be protected.
        [$callerId, $callerSecret] = resolveClientCredentials();
        echo json_encode($endpoint->introspect($clientIp, $callerId, $callerSecret, FormFields::value($_POST['token'] ?? '')));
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
        header('Retry-After: ' . $endpoint->retryAfter());
    }
    echo json_encode($e->toArray());
} catch (\Throwable $e) {
    http_response_code(500);
    // Operators need to see e.g. "signing key is retired" (our own message); other
    // exceptions are logged by class only (their messages/traces may hold DB detail).
    error_log('AuthSign issuer: ' . get_class($e)
        . ($e instanceof \AuthSign\Jwt\Exception\JwtException ? ': ' . $e->getMessage() : ''));
    // Do not leak internal detail (or anything secret) to the caller.
    echo json_encode(['error' => 'server_error', 'error_description' => 'Internal error.']);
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

    return [FormFields::value($_POST['client_id'] ?? ''), FormFields::value($_POST['client_secret'] ?? '')]; // QA-SV-04
}

/**
 * Build the issuer from the environment. Takes no arguments, so no secret can
 * appear in the frames of a stack trace; a DB connection error is replaced by a
 * generic exception (the PDOException, with its DSN/user details, is dropped).
 */
/** @return array{0:Issuer,1:PDO} */
function buildIssuer(): array
{
    $env = static function (string $name): string {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new \RuntimeException("Missing config: {$name}"); // the name only, never a value
        }

        return $value;
    };

    try {
        $pdo = new PDO(
            $env('AUTH_DB_DSN'),
            $env('AUTH_DB_USER'),
            $env('AUTH_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
    } catch (\PDOException $e) {
        throw new \RuntimeException('Database connection failed.');
    }

    try {
        // Retired keys stay published for one max token lifetime + leeway.
        $keys = new PdoKeyStore($pdo, $env('AUTH_SIGNING_KEY'), $env('AUTH_SIGNING_KID'), (int) (getenv('AUTH_MAX_TTL') ?: 3600) + 60);
    } catch (\AuthSign\Jwt\Exception\JwtException $e) {
        throw new \RuntimeException('AUTH_SIGNING_KEY is not a usable EC P-256 private key.');
    }

    return [new Issuer(
        new PdoClientRepository($pdo),
        $keys,
        $env('AUTH_ISSUER_URL'),
        $env('AUTH_AUDIENCE'),
        (int) (getenv('AUTH_DEFAULT_TTL') ?: 600),
        (int) (getenv('AUTH_MAX_TTL') ?: 3600),
        null,
        new PdoIssuedTokenStore($pdo) // per-token revocation: introspection + revocation document
    ), $pdo];
}
