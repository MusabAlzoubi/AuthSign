<?php

declare(strict_types=1);

/**
 * Minimal PSR-4 autoloader + micro test framework, so `php tests/run.php` works
 * with no Composer install. PHPUnit tests can reuse the same autoloader later.
 */

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'AuthSign\\Tests\\' => __DIR__ . '/',
        'AuthSign\\' => dirname(__DIR__) . '/src/',
    ];
    foreach ($prefixes as $prefix => $baseDir) {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }
        return;
    }
});

final class T
{
    /** @var array<int,array{0:string,1:callable}> */
    public static array $tests = [];
    public static int $assertions = 0;

    public static function add(string $name, callable $fn): void
    {
        self::$tests[] = [$name, $fn];
    }
}

function test(string $name, callable $fn): void
{
    T::add($name, $fn);
}

function assertTrue($value, string $message = ''): void
{
    T::$assertions++;
    if ($value !== true) {
        throw new RuntimeException('assertTrue failed. ' . $message);
    }
}

function assertFalse($value, string $message = ''): void
{
    T::$assertions++;
    if ($value !== false) {
        throw new RuntimeException('assertFalse failed. ' . $message);
    }
}

function assertSame($expected, $actual, string $message = ''): void
{
    T::$assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "assertSame failed. %s\n  expected: %s\n  actual:   %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

/**
 * Assert that $fn throws an exception of (or extending) $expectedClass.
 */
function assertThrows(string $expectedClass, callable $fn, string $message = ''): void
{
    T::$assertions++;
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $expectedClass) {
            return;
        }
        throw new RuntimeException(sprintf(
            'assertThrows: expected %s but got %s (%s). %s',
            $expectedClass,
            get_class($e),
            $e->getMessage(),
            $message
        ));
    }
    throw new RuntimeException(sprintf('assertThrows: expected %s but nothing was thrown. %s', $expectedClass, $message));
}

/** Delete a test directory tree (files, sub-directories, links). */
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
