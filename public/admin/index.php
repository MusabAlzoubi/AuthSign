<?php

declare(strict_types=1);

/**
 * AuthSign admin panel front controller. Serve this on an INTERNAL-ONLY vhost
 * (never public): it manages clients, secrets, signing keys and shows the audit log.
 *
 * Local run (file store, no database):
 *   bin/authsign-admin add-admin root --file=/tmp/authsign-admin.json   # once
 *   AUTH_ADMIN_FILE=/tmp/authsign-admin.json \
 *     php -S 127.0.0.1:8787 public/admin/index.php
 *
 * Production (database):
 *   AUTH_ADMIN_STORE=pdo AUTH_DB_DSN=... AUTH_DB_USER=... AUTH_DB_PASSWORD=... \
 *   AUTH_ADMIN_BASE=/authsign-admin   (if mounted under a path; add a rewrite to index.php)
 */

require dirname(__DIR__, 2) . '/autoload.php';

use AuthSign\Admin\AdminService;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Admin\FileAdminStore;
use AuthSign\Admin\Http\Csrf;
use AuthSign\Admin\Http\View;
use AuthSign\Admin\PdoAdminStore;
use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\RateLimiter;

// ---- session (hardened cookie) --------------------------------------------
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443';
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $https,
]);
session_name('authsign_admin');
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
// Tight CSP: same-origin only; inline styles allowed (the layout ships one <style>),
// no scripts, no framing. Shrinks the blast radius of any stored/reflected XSS.
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

// ---- store + service -------------------------------------------------------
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
        $store = new FileAdminStore((string) (getenv('AUTH_ADMIN_FILE') ?: (sys_get_temp_dir() . '/authsign-admin.json')));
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

$loggedIn = isset($_SESSION['admin']);

// ---- auth routes -----------------------------------------------------------
if ($path === '/login') {
    if ($method === 'POST') {
        $requirePost();
        // Brute-force guard: cap sign-in attempts per client IP.
        $loginLimiter = new RateLimiter(
            new FileCache(sys_get_temp_dir() . '/authsign-admin-rl'),
            (int) (getenv('AUTH_ADMIN_LOGIN_LIMIT') ?: 10),
            (int) (getenv('AUTH_ADMIN_LOGIN_WINDOW') ?: 300),
            null,
            'authsign.admin.login.'
        );
        if (!$loginLimiter->hit((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'))) {
            $flash('err', 'Too many attempts. Wait a few minutes and try again.');
            $redirect('/login');
        }
        $account = $store->findAdmin((string) ($_POST['username'] ?? ''));
        if ($account !== null && $account->verify((string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = $account->username();
            $redirect('/');
        }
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
            $_SESSION['_once'] = ['label' => 'Client secret for ' . $id, 'note' => 'Copy it now — it is shown only once.', 'value' => $secret];
            $flash('ok', "Client '{$id}' created.");
            $redirect('/clients/' . rawurlencode($id));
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
                $secret = $service->rotateSecret($id, $me);
                $_SESSION['_once'] = ['label' => 'New secret for ' . $id, 'note' => 'Copy it now — it is shown only once.', 'value' => $secret];
                $flash('ok', 'New secret issued. Both secrets are valid until you delete the old one.');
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
        $_SESSION['_once'] = [
            'label' => 'Private key for ' . $res['kid'],
            'note' => 'Put this in the issuer\'s AUTH_SIGNING_KEY (and AUTH_SIGNING_KID=' . $res['kid'] . '), then Activate. Shown once.',
            'value' => $res['private_pem'],
        ];
        $flash('ok', 'Key ' . $res['kid'] . ' generated as "next".');
        $redirect('/keys');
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
 * Assemble the layout context (flash + one-time secret + current user) from the
 * session, clearing the one-shot values.
 *
 * @return array<string,mixed>
 */
function layoutContext(callable $pull, ?string $user, string $active = ''): array
{
    return [
        'user' => $user,
        'flash' => $pull('_flash') ?: [],
        'once' => $pull('_once') ?: null,
        'active' => $active,
        'title' => ucfirst($active ?: 'Admin'),
    ];
}
