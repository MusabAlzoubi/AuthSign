<?php

declare(strict_types=1);

use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\FileAdminStore;

/**
 * Drives the real admin front controller under `php -S` (P12/P12b from the review):
 * one-time secrets never reach the session store; a disabled admin's session dies.
 */
final class AdminHttp
{
    public string $base;
    public string $cookie = '';
    /** @var resource */
    private $proc;
    public string $dir;

    public function __construct(string $dir, array $env)
    {
        $this->dir = $dir;
        // A random port could collide with a parallel run: our php -S would then
        // fail to bind and exit, while fsockopen reached the OTHER run's server.
        // So take a port the OS reports free, and only accept a connection while
        // our own process is still alive; retry on a fresh port otherwise.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = self::freePort();
            $this->base = "http://127.0.0.1:{$port}";
            $cmd = [PHP_BINARY, '-d', 'session.save_path=' . $dir . '/sess', '-S', "127.0.0.1:{$port}", dirname(__DIR__, 2) . '/public/admin/index.php'];
            $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes, null, $env + ['XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH')]);
            for ($i = 0; $i < 50; $i++) {
                if (!proc_get_status($this->proc)['running']) {
                    break; // bind failed (port taken meanwhile): try another port
                }
                if (@fsockopen('127.0.0.1', $port, $e, $s, 0.1)) {
                    usleep(50000);
                    if (proc_get_status($this->proc)['running']) {
                        return;
                    }
                    break;
                }
                usleep(100000);
            }
            proc_close($this->proc);
        }
        throw new RuntimeException('php -S did not start');
    }

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new RuntimeException("no free port: {$errstr}");
        }
        $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        return $port;
    }

    public function stop(): void
    {
        proc_terminate($this->proc);
        proc_close($this->proc);
    }

    /** @return array{0:int,1:string,2:array<int,string>} status, body, headers */
    public function request(string $method, string $path, array $form = []): array
    {
        $headers = "Content-Type: application/x-www-form-urlencoded\r\n";
        if ($this->cookie !== '') {
            $headers .= "Cookie: {$this->cookie}\r\n";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'content' => http_build_query($form),
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 5,
        ]]);
        $body = (string) @file_get_contents($this->base . $path, false, $ctx);
        $respHeaders = $http_response_header ?? [];
        foreach ($respHeaders as $h) {
            if (stripos($h, 'Set-Cookie: authsign_admin=') === 0) {
                $this->cookie = explode(';', substr($h, 12))[0];
            }
        }
        $status = (int) (explode(' ', $respHeaders[0] ?? 'HTTP/1.1 0')[1] ?? 0);

        return [$status, $body, $respHeaders];
    }

    public function csrf(string $path): string
    {
        [, $body] = $this->request('GET', $path);
        preg_match('/name="_csrf" value="([0-9a-f]+)"/', $body, $m);

        return $m[1] ?? '';
    }

    public function sessionFilesContain(string $needle): bool
    {
        foreach (glob($this->dir . '/sess/sess_*') ?: [] as $f) {
            if (strpos((string) file_get_contents($f), $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}

test('admin http: secrets and private keys never touch the session; disabled admin is logged out (AS-06/AS-11)', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    $dir = sys_get_temp_dir() . '/authsign-admin-http-' . bin2hex(random_bytes(4));
    mkdir($dir . '/sess', 0700, true);
    $storeFile = $dir . '/store.json';
    $password = bin2hex(random_bytes(8));
    (new FileAdminStore($storeFile))->upsertAdmin('root', password_hash($password, PASSWORD_DEFAULT), true);

    $http = new AdminHttp($dir, ['AUTH_ADMIN_FILE' => $storeFile, 'AUTH_ADMIN_DATA_DIR' => $dir]);
    try {
        $csrf = $http->csrf('/login');
        [$status] = $http->request('POST', '/login', ['_csrf' => $csrf, 'username' => 'root', 'password' => $password]);
        assertSame(303, $status, 'login');

        $csrf = $http->csrf('/keys');
        [$status, $body] = $http->request('POST', '/keys/generate', ['_csrf' => $csrf]);
        assertSame(200, $status);
        assertTrue(strpos($body, 'PRIVATE KEY') !== false, 'PEM shown in the POST response');
        assertFalse($http->sessionFilesContain('PRIVATE KEY'), 'PEM not in any session file');

        [$status, $body] = $http->request('POST', '/clients', ['_csrf' => $csrf, 'id' => 'app1', 'name' => 'App', 'scopes' => 'a:read', 'token_ttl' => '600']);
        assertSame(200, $status);
        preg_match('/<code class="v">([^<]+)<\/code>/', $body, $m);
        $secret = $m[1] ?? '';
        assertTrue(strlen($secret) > 20, 'secret shown once in the response');
        assertFalse($http->sessionFilesContain($secret), 'secret not in any session file');

        // Disable the admin out-of-band: the existing session must stop working.
        (new FileAdminStore($storeFile))->upsertAdmin('root', password_hash($password, PASSWORD_DEFAULT), false);
        [$status, , $headers] = $http->request('GET', '/keys');
        assertSame(303, $status);
        assertTrue((bool) preg_grep('#^Location: /login#i', $headers));
    } finally {
        $http->stop();
        rm_tree($dir);
    }
});

test('admin http: the legacy panel refuses viewers at sign-in and on every request (QA-SV-03)', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    $dir = sys_get_temp_dir() . '/authsign-admin-http-' . bin2hex(random_bytes(4));
    mkdir($dir . '/sess', 0700, true);
    $storeFile = $dir . '/store.json';
    $password = bin2hex(random_bytes(8));
    $store = new FileAdminStore($storeFile);
    $store->upsertAdmin('root', password_hash($password, PASSWORD_DEFAULT), true);
    $store->upsertAdmin('watcher', password_hash($password, PASSWORD_DEFAULT), true);
    $store->setRole('watcher', AdminRoles::VIEWER);

    $http = new AdminHttp($dir, ['AUTH_ADMIN_FILE' => $storeFile, 'AUTH_ADMIN_DATA_DIR' => $dir]);
    try {
        $csrf = $http->csrf('/login');
        [$status, , $headers] = $http->request('POST', '/login', ['_csrf' => $csrf, 'username' => 'watcher', 'password' => $password]);
        assertSame(303, $status);
        assertTrue((bool) preg_grep('#^Location: /login#i', $headers), 'a viewer cannot sign in');
        [$status] = $http->request('POST', '/keys/generate', ['_csrf' => $http->csrf('/login')]);
        assertSame(303, $status, 'and cannot reach a key action');
        $keys = (new FileAdminStore($storeFile))->listKeys();
        assertSame(0, count($keys), 'no key was generated');

        // An admin signed in, then demoted: the next request ends the session.
        $http->cookie = '';
        $csrf = $http->csrf('/login');
        [$status, , $headers] = $http->request('POST', '/login', ['_csrf' => $csrf, 'username' => 'root', 'password' => $password]);
        assertTrue((bool) preg_grep('#^Location: /$#i', $headers), 'an admin signs in');
        assertSame(200, $http->request('GET', '/keys')[0]);
        $demote = new FileAdminStore($storeFile);
        $demote->setRole('root', AdminRoles::VIEWER);
        [$status, , $headers] = $http->request('GET', '/keys');
        assertSame(303, $status);
        assertTrue((bool) preg_grep('#^Location: /login#i', $headers));
    } finally {
        $http->stop();
        rm_tree($dir);
    }
});

function rm_tree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                rm_tree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    } else {
        @unlink($path);
    }
}
