<?php

declare(strict_types=1);

namespace AuthSign\Client\Cache;

/**
 * A dependency-free file-backed cache with per-entry TTL. Good enough for the
 * issuer front controller's rate limiting and for a guard/client that runs
 * outside Yii (where {@see \AuthSign\Yii\Cache\YiiCacheAdapter} is used instead).
 *
 * Each entry is one file holding `expiry\n` followed by the serialized value.
 * Writes are atomic (temp file + rename). Expired or unreadable entries read as
 * absent, so the cache always fails safe.
 */
final class FileCache implements Cache
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
    }

    /** @return mixed|null */
    public function get(string $key)
    {
        $file = $this->path($key);
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }

        $nl = strpos($raw, "\n");
        if ($nl === false) {
            return null;
        }

        $expiry = (int) substr($raw, 0, $nl);
        if ($expiry !== 0 && $expiry < time()) {
            @unlink($file);

            return null;
        }

        $value = @unserialize(substr($raw, $nl + 1));

        return $value === false ? null : $value;
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        $expiry = $ttlSeconds > 0 ? time() + $ttlSeconds : 0;
        $data = $expiry . "\n" . serialize($value);

        $file = $this->path($key);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . sha1($key) . '.cache';
    }
}
