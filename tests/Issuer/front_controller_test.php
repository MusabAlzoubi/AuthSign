<?php

declare(strict_types=1);

/** Run public/index.php as a CLI process with the given env; returns stdout+stderr. */
function run_issuer_front(array $env): string
{
    $cmd = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'zend.exception_ignore_args=0',
        '-d', 'log_errors=1', '-d', 'error_log=', dirname(__DIR__, 2) . '/public/index.php'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($proc);

    return (string) $out;
}

test('issuer front controller: a DB connection error never exposes the DSN or password (AS-22 P14)', function (): void {
    if (!function_exists('proc_open') || !extension_loaded('pdo_mysql')) {
        return;
    }
    $marker = 'pw-' . bin2hex(random_bytes(6));
    $out = run_issuer_front([
        'AUTH_DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=probe_db_name',
        'AUTH_DB_USER' => 'probe_user_name',
        'AUTH_DB_PASSWORD' => $marker,
    ]);
    assertTrue(strpos($out, '"error":"server_error"') !== false, 'generic error: ' . substr($out, 0, 200));
    assertFalse(strpos($out, $marker) !== false, 'password leaked');
    assertFalse(strpos($out, 'probe_db_name') !== false, 'DSN leaked');
    assertFalse(strpos($out, 'probe_user_name') !== false, 'user leaked');
    assertFalse(strpos($out, 'Stack trace') !== false, 'trace shown');
});

test('issuer front controller: missing config answers a generic error (name goes to the log only)', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    $out = run_issuer_front([]);
    assertTrue(strpos($out, '{"error":"server_error","error_description":"Internal error."}') !== false);
    assertFalse(strpos($out, 'Missing config: AUTH_DB_DSN"') !== false, 'name not in the JSON body');
});
