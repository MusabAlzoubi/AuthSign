<?php

declare(strict_types=1);

/** Run a PHP script of this repo in a fresh process; returns [exit code, stdout+stderr]. */
function run_repo_script(string $relative): array
{
    $cmd = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', dirname(__DIR__, 2) . '/' . $relative];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($proc), (string) $out];
}

/** @return string[] every PHP file under src/ */
function package_sources(): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    return $files;
}

test('package: only src/Yii may use the Yii framework; the rest is framework-free', function (): void {
    $offenders = [];
    foreach (package_sources() as $file) {
        if (strpos($file, '/src/Yii/') !== false) {
            continue;
        }
        $code = (string) file_get_contents($file);
        if (preg_match('/(^|[^A-Za-z_\\\\])(\\\\?yii\\\\|\\\\?Yii::)/m', $code) === 1) {
            $offenders[] = substr($file, strlen(dirname(__DIR__, 2)) + 1);
        }
    }
    assertSame([], $offenders, 'framework code outside src/Yii');
});

test('package: every file under src/ parses on the running PHP (7.4 is the floor)', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    $bad = [];
    foreach (package_sources() as $file) {
        $proc = proc_open([PHP_BINARY, '-n', '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($proc) !== 0) {
            $bad[] = trim((string) $out);
        }
    }
    assertSame([], $bad);
});

test('examples: demo.php issues, publishes and verifies a token with the package autoloader alone', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    [$code, $out] = run_repo_script('examples/demo.php');
    assertSame(0, $code, substr($out, 0, 300));
    assertTrue(strpos($out, 'Verified. client_id = ') !== false, 'verified');
    assertTrue(strpos($out, 'DENIED (403 insufficient_scope)') !== false, 'scope denial shown');
    assertFalse(strpos($out, 'PHP ') !== false && preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $out) === 1, 'no PHP errors');
});

test('examples: the pilot runs admin → issue → verify → revoke without a failure', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    [$code, $out] = run_repo_script('examples/pilot/pilot.php');
    assertSame(0, $code, substr($out, 0, 300));
    assertTrue(strpos($out, 'Pilot complete.') !== false, 'pilot completed');
    assertFalse(strpos($out, 'bug!') !== false, 'a pilot check failed');
    assertFalse(preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $out) === 1, 'no PHP errors');
});
