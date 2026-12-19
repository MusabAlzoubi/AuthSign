<?php

declare(strict_types=1);

/**
 * AuthSign admin panel front controller. Serve this on an INTERNAL-ONLY vhost
 * (never public): it manages clients, secrets, signing keys and shows the audit log.
 *
 * Local run (file store, no database):
 *   bin/authsign-admin add-admin root            # once; file store in var/ (0700)
 *   \
 *     php -S 127.0.0.1:8787 public/admin/index.php
 *
 * Production (database):
 *   AUTH_ADMIN_STORE=pdo AUTH_DB_DSN=... AUTH_DB_USER=... AUTH_DB_PASSWORD=... \
 *   AUTH_ADMIN_BASE=/authsign-admin   (if mounted under a path; add a rewrite to index.php)
 */

ini_set('zend.exception_ignore_args', '1'); // no DSN/password/PEM in traces (AS-22)
require dirname(__DIR__, 2) . '/autoload.php';

use AuthSign\Admin\AdminLogin;
use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\AdminService;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Admin\FileAdminStore;
use AuthSign\Admin\Http\Csrf;
use AuthSign\Admin\Http\SessionPolicy;
use AuthSign\Admin\Http\View;
use AuthSign\Admin\PdoAdminStore;
use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\RateLimiter;

// ---- session (hardened cookie) --------------------------------------------
// Behind a TLS-terminating proxy the request looks like plain HTTP: set
// AUTH_ADMIN_SECURE_COOKIE=1 to force the Secure flag (AS-18).
$https = getenv('AUTH_ADMIN_SECURE_COOKIE') === '1'
    || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443';
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $https,
]);
session_name('authsign_admin');
session_start();
unset($_SESSION['_once']); // written by older versions; one-time secrets never live in the session now

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
// Tight CSP: same-origin only; inline styles allowed (the layout ships one <style>),
// no scripts, no framing. Shrinks the blast radius of any stored/reflected XSS.
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

// ---- store + service -------------------------------------------------------
// Private state (file store, login limiter). Override with AUTH_ADMIN_DATA_DIR.
$dataDir = rtrim((string) (getenv('AUTH_ADMIN_DATA_DIR') ?: (dirname(__DIR__, 2) . '/var')), '/');
try {
    $driver = getenv('AUTH_ADMIN_STORE') ?: 'file';
    if ($driver === 'pdo') {
        $pdo = new PDO(
            (string) getenv('AUTH_DB_DSN'),
            (string) getenv('AUTH_DB_USER'),
            (string) getenv('AUTH_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
        $store = new PdoAdminStore($pdo);
    } else {
        // Default under the package's var/ (0700), never a shared /tmp (SEC-14).
        $store = new FileAdminStore((string) (getenv('AUTH_ADMIN_FILE') ?: ($dataDir . '/authsign-admin.json')));
    }
} catch (\Throwable $e) {
    http_response_code(500);
    echo 'Admin store is not available.';
    exit;
}

$service = new AdminService(
    $store,
    null,
    (int) (getenv('AUTH_MAX_TTL') ?: 3600),
    getenv('AUTH_SIGNING_KID') ?: null // set it here too, so key actions can protect the signing key
);

$base = rtrim((string) (getenv('AUTH_ADMIN_BASE') ?: ''), '/');
$view = new View(dirname(__DIR__, 2) . '/src/Admin/views', $base);

// ---- routing helpers -------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($base !== '' && strpos($path, $base) === 0) {
    $path = substr($path, strlen($base));
}
$path = '/' . ltrim((string) preg_replace('#^.*/index\.php#', '', $path) ?: $path, '/');
$path = rtrim($path, '/');
if ($path === '') {
    $path = '/';
}

$redirect = static function (string $to) use ($base): void {
    header('Location: ' . $base . $to, true, 303);
    exit;
};
$flash = static function (string $type, string $msg): void {
    $_SESSION['_flash'][] = ['type' => $type, 'msg' => $msg];
};
$actor = static function (): string {
    return (string) ($_SESSION['admin'] ?? 'unknown');
};
$requirePost = static function () use ($method, $redirect): void {
    if ($method !== 'POST') {
        $redirect('/');
    }
    if (!Csrf::check($_POST['_csrf'] ?? null)) {
        http_response_code(400);
        echo 'Invalid CSRF token.';
        exit;
    }
};

$pull = static function (string $key) {
    $v = $_SESSION[$key] ?? null;
    unset($_SESSION[$key]);

    return $v;
};

// Session validity is re-checked on every request: account still enabled, idle and
// absolute timeouts (AS-11). Configurable via AUTH_ADMIN_IDLE / AUTH_ADMIN_ABSOLUTE (seconds).
$sessionPolicy = new SessionPolicy(
    (int) (getenv('AUTH_ADMIN_IDLE') ?: 900),
    (int) (getenv('AUTH_ADMIN_ABSOLUTE') ?: 28800)
);
// This legacy panel has no read-only mode: only the admin role may use it. A viewer
// (migrations/004, server/backend) is refused at sign-in and on every request (QA-SV-03).
$isAdminRole = static function (string $username) use ($store): bool {
    return !($store instanceof AdminRoles) || $store->roleOf($username) === AdminRoles::ADMIN;
};
$hadLogin = isset($_SESSION['admin']);
$loggedIn = $sessionPolicy->check(
    $_SESSION,
    $hadLogin ? $store->findAdmin((string) $_SESSION['admin']) : null,
    time()
);
if ($loggedIn && !$isAdminRole((string) $_SESSION['admin'])) {
    unset($_SESSION['admin'], $_SESSION['_login_at'], $_SESSION['_seen_at'], $_SESSION['_cred']);
    $loggedIn = false;
}
if ($hadLogin && !$loggedIn) {
    $flash('err', 'Your session has ended. Please sign in again.');
}

// ---- auth routes -----------------------------------------------------------
if ($path === '/login') {
    if ($method === 'POST') {
        $requirePost();
        // Brute-force guard: cap sign-in attempts per client IP.
        $loginLimiter = new RateLimiter(
            new FileCache($dataDir . '/admin-rl'),
            (int) (getenv('AUTH_ADMIN_LOGIN_LIMIT') ?: 10),
            (int) (getenv('AUTH_ADMIN_LOGIN_WINDOW') ?: 300),
            null,
            'authsign.admin.login.'
        );
        $loginIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $loginUser = substr((string) preg_replace('/[^\x21-\x7e]/', '?', (string) ($_POST['username'] ?? '')), 0, 190);
        if (!$loginLimiter->hit($loginIp)) {
            $store->audit('admin_login_rate_limited', $loginUser, null, 'ip=' . $loginIp); // SEC-13
            $flash('err', 'Too many attempts. Wait a few minutes and try again.');
            $redirect('/login');
        }
        // One full-cost password operation on every path, so response time does not
        // reveal valid usernames (QA-SV-01).
        $account = (new AdminLogin($store))->attempt(
            is_string($_POST['username'] ?? null) ? $_POST['username'] : '',
            is_string($_POST['password'] ?? null) ? $_POST['password'] : ''
        );
        if ($account !== null && $isAdminRole($account->username())) {
            session_regenerate_id(true); // new session id on login (fixation)
            $sessionPolicy->start($_SESSION, $account->username(), time(), $account); // QA-SV-05
            $store->audit('admin_login', $account->username(), null, 'ip=' . $loginIp);
            $redirect('/');
        }
        $store->audit('admin_login_failed', $loginUser, null, 'ip=' . $loginIp); // SEC-13
        $flash('err', 'Invalid username or password.');
        $redirect('/login');
    }
    if ($loggedIn) {
        $redirect('/');
    }
    echo $view->render('login', [], layoutContext($pull, null));
    exit;
}

if ($path === '/logout') {
    $requirePost();
    $_SESSION = [];
    session_destroy();
    $redirect('/login');
}

// ---- everything below requires a session ----------------------------------
if (!$loggedIn) {
    $redirect('/login');
}
$me = $actor();

try {
    // Clients list
    if ($path === '/' && $method === 'GET') {
        echo $view->render('clients', ['clients' => $service->listClients()], layoutContext($pull, $me, 'clients'));
        exit;
    }

    // New client form
    if ($path === '/clients/new' && $method === 'GET') {
        echo $view->render('client_new', ['old' => $pull('_old') ?: []], layoutContext($pull, $me, 'clients'));
        exit;
    }

    // Create client
    if ($path === '/clients' && $method === 'POST') {
        $requirePost();
        try {
            $id = strtolower(trim((string) ($_POST['id'] ?? '')));
            $secret = $service->createClient(
                $id,
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['owner'] ?? ''),
                preg_split('/\s+/', trim((string) ($_POST['scopes'] ?? ''))) ?: [],
                (int) ($_POST['token_ttl'] ?? 600),
                $me
            );
            // Shown once, in THIS response only: never written to the session (AS-06).
            $flash('ok', "Client '{$id}' created.");
            echo $view->render('client_detail', ['client' => $service->clientDetail($id)], layoutContext($pull, $me, 'clients', [
                'label' => 'Client secret for ' . $id, 'note' => 'Copy it now — it is shown only once.', 'value' => $secret,
            ]));
            exit;
        } catch (AdminException $e) {
            $_SESSION['_old'] = $_POST;
            $flash('err', $e->getMessage());
            $redirect('/clients/new');
        }
    }

    // Client-scoped routes: /clients/{id}[/action[/secrets/{sid}/delete]]
    if (preg_match('#^/clients/([^/]+)(/.*)?$#', $path, $m) === 1) {
        $id = rawurldecode($m[1]);
        $sub = $m[2] ?? '';

        if ($sub === '' && $method === 'GET') {
            $detail = $service->clientDetail($id);
            if ($detail === null) {
                http_response_code(404);
                echo $view->render('clients', ['clients' => $service->listClients()], layoutContext($pull, $me, 'clients'));
                exit;
            }
            echo $view->render('client_detail', ['client' => $detail], layoutContext($pull, $me, 'clients'));
            exit;
        }

        if ($sub === '' && $method === 'POST') { // update
            $requirePost();
            try {
                $service->updateClient(
                    $id,
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['owner'] ?? ''),
                    preg_split('/\s+/', trim((string) ($_POST['scopes'] ?? ''))) ?: [],
                    (int) ($_POST['token_ttl'] ?? 600),
                    $me
                );
                $flash('ok', 'Client updated.');
            } catch (AdminException $e) {
                $flash('err', $e->getMessage());
            }
            $redirect('/clients/' . rawurlencode($id));
        }

        // POST actions
        $actions = [
            '/enable' => static function () use ($service, $id, $me) { $service->setEnabled($id, true, $me); return 'Client enabled.'; },
            '/disable' => static function () use ($service, $id, $me) { $service->setEnabled($id, false, $me); return 'Client disabled.'; },
            '/revoke' => static function () use ($service, $id, $me) { $service->revokeTokens($id, $me); return 'All tokens revoked.'; },
            '/clear-revocation' => static function () use ($service, $id, $me) { $service->clearRevocation($id, $me); return 'Revocation cleared.'; },
            '/delete' => static function () use ($service, $id, $me) { $service->deleteClient($id, $me); return 'deleted'; },
        ];
        if (isset($actions[$sub]) && $method === 'POST') {
            $requirePost();
            try {
                $msg = $actions[$sub]();
                if ($sub === '/delete') {
                    $flash('ok', "Client '{$id}' deleted.");
                    $redirect('/');
                }
                $flash('ok', $msg);
            } catch (AdminException $e) {
                $flash('err', $e->getMessage());
            }
            $redirect('/clients/' . rawurlencode($id));
        }

        if ($sub === '/rotate-secret' && $method === 'POST') {
            $requirePost();
            try {
                $grace = (int) (getenv('AUTH_SECRET_ROTATION_GRACE') ?: 86400);
                $secret = $service->rotateSecret($id, $me, $grace);
                $flash('ok', sprintf('New secret issued. Older secrets stop working in %d hour(s).', intdiv($grace + 3599, 3600)));
                echo $view->render('client_detail', ['client' => $service->clientDetail($id)], layoutContext($pull, $me, 'clients', [
                    'label' => 'New secret for ' . $id, 'note' => 'Copy it now — it is shown only once.', 'value' => $secret,
                ]));
                exit;
            } catch (AdminException $e) {
                $flash('err', $e->getMessage());
            }
            $redirect('/clients/' . rawurlencode($id));
        }

        if (preg_match('#^/secrets/([^/]+)/delete$#', $sub, $sm) === 1 && $method === 'POST') {
            $requirePost();
            try {
                $service->deleteSecret($id, rawurldecode($sm[1]), $me);
                $flash('ok', 'Secret deleted.');
            } catch (AdminException $e) {
                $flash('err', $e->getMessage());
            }
            $redirect('/clients/' . rawurlencode($id));
        }
    }

    // Keys
    if ($path === '/keys' && $method === 'GET') {
        echo $view->render('keys', ['keys' => $service->listKeys()], layoutContext($pull, $me, 'keys'));
        exit;
    }
    if ($path === '/keys/generate' && $method === 'POST') {
        $requirePost();
        $res = $service->generateKey($me);
        $flash('ok', 'Key ' . $res['kid'] . ' generated as "next".');
        // The private PEM goes into this response only — never into the session store (AS-06).
        echo $view->render('keys', ['keys' => $service->listKeys()], layoutContext($pull, $me, 'keys', [
            'label' => 'Private key for ' . $res['kid'],
            'note' => 'Put this in the issuer\'s AUTH_SIGNING_KEY (and AUTH_SIGNING_KID=' . $res['kid'] . '), then Activate. Shown once.',
            'value' => $res['private_pem'],
        ]));
        exit;
    }
    if (preg_match('#^/keys/([^/]+)/(activate|retire|delete)$#', $path, $km) === 1 && $method === 'POST') {
        $requirePost();
        $kid = rawurldecode($km[1]);
        try {
            if ($km[2] === 'activate') { $service->activateKey($kid, $me); $flash('ok', "Key {$kid} is now active."); }
            elseif ($km[2] === 'retire') { $service->retireKey($kid, $me); $flash('ok', "Key {$kid} retired."); }
            else { $service->deleteKey($kid, $me, ($_POST['compromised'] ?? '') === '1'); $flash('ok', "Key {$kid} removed."); }
        } catch (AdminException $e) {
            $flash('err', $e->getMessage());
        }
        $redirect('/keys');
    }

    // Audit
    if ($path === '/audit' && $method === 'GET') {
        echo $view->render('audit', ['rows' => $service->recentAudit(150)], layoutContext($pull, $me, 'audit'));
        exit;
    }

    http_response_code(404);
    echo $view->render('clients', ['clients' => $service->listClients()], layoutContext($pull, $me, 'clients'));
} catch (\Throwable $e) {
    http_response_code(500);
    echo 'Internal error.';
}

/**
 * Assemble the layout context (flash messages from the session + current user).
 * A one-time secret is passed in directly by the POST handler that created it;
 * it is never stored in the session.
 *
 * @param array{label:string,note:string,value:string}|null $once
 * @return array<string,mixed>
 */
function layoutContext(callable $pull, ?string $user, string $active = '', ?array $once = null): array
{
    return [
        'user' => $user,
        'flash' => $pull('_flash') ?: [],
        'once' => $once,
        'active' => $active,
        'title' => ucfirst($active ?: 'Admin'),
    ];
}
