<?php

declare(strict_types=1);

namespace AuthSign\Support;

use RuntimeException;

/**
 * Checks for files and directories that hold security state (admin store, rate
 * limit counters, caches). In a shared directory such as /tmp another local user
 * could pre-create them and so control their content (SEC-14). Directories are
 * created 0700; an existing one, or an existing file, must not be a symlink, must
 * be owned by this process's user, and must not be writable by group or others.
 */
final class SecurePath
{
    /** Create $dir (0700) if missing, then verify it. @throws RuntimeException */
    public static function directory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create state directory: ' . $dir);
        }
        self::verify($dir);
    }

    /** Verify an existing file (a missing one is fine: it will be created 0600). @throws RuntimeException */
    public static function file(string $path): void
    {
        if (file_exists($path) || is_link($path)) {
            self::verify($path);
        }
    }

    private static function verify(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing a symlinked state path: ' . $path);
        }
        clearstatcache(true, $path);
        $owner = @fileowner($path);
        $perms = @fileperms($path);
        if ($owner === false || $perms === false) {
            throw new RuntimeException('Cannot stat state path: ' . $path);
        }
        $me = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($owner !== $me) {
            throw new RuntimeException('State path is owned by another user: ' . $path);
        }
        if (($perms & 0022) !== 0) {
            throw new RuntimeException('State path is writable by group/others: ' . $path);
        }
    }
}
