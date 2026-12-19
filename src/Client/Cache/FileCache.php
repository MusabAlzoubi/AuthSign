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
final class FileCache implements Cache, AtomicCounter
{
    private string $dir;

    /**
     * @throws \RuntimeException when the directory cannot be created, or exists but is
     *         not owned by this user / is writable by others (SEC-14, AS-16)
     */
    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
        \AuthSign\Support\SecurePath::directory($this->dir);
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

        // Only scalars/arrays are ever cached: never instantiate objects (AS-16).
        $value = @unserialize(substr($raw, $nl + 1), ['allowed_classes' => false]);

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

    /**
     * Atomic under concurrent processes on one host: the counter file is updated
     * in place under an exclusive flock. Use only increment() on counter keys
     * (set() replaces the file and would bypass the lock).
     */
    public function increment(string $key, int $ttlSeconds): int
    {
        $file = $this->path($key);
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('FileCache: cannot open counter file.');
        }
        try {
            @chmod($file, 0600);
            if (!flock($fh, LOCK_EX)) {
                throw new \RuntimeException('FileCache: cannot lock counter file.');
            }
            $raw = stream_get_contents($fh);
            $count = 0;
            $expiry = $ttlSeconds > 0 ? time() + $ttlSeconds : 0;
            $nl = is_string($raw) ? strpos($raw, "\n") : false;
            if ($nl !== false) {
                $storedExpiry = (int) substr((string) $raw, 0, $nl);
                $value = @unserialize(substr((string) $raw, $nl + 1), ['allowed_classes' => false]);
                if (($storedExpiry === 0 || $storedExpiry >= time()) && is_int($value)) {
                    $count = $value;
                    $expiry = $storedExpiry;
                }
            }
            $count++;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $expiry . "\n" . serialize($count));
            fflush($fh);

            return $count;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Delete expired entries (QA-AS-03). Rate-limit counter keys carry their window
     * number and are only ever incremented, so without this the directory grows by
     * one file per id per window. Run it from cron (e.g. every 10 minutes). Entries
     * that are still valid, never expire, or are locked by a writer are kept; stray
     * temp files older than $tmpAgeSeconds are removed.
     *
     * @return int the number of files removed
     */
    public function purgeExpired(int $tmpAgeSeconds = 300): int
    {
        $removed = 0;
        $now = time();
        foreach (glob($this->dir . '/*.cache') ?: [] as $file) {
            $fh = @fopen($file, 'r');
            if ($fh === false) {
                continue;
            }
            $expired = false;
            // A counter being incremented holds LOCK_EX: skip it rather than wait.
            if (flock($fh, LOCK_SH | LOCK_NB)) {
                $line = fgets($fh, 32);
                $expiry = is_string($line) ? (int) trim($line) : 0;
                $expired = $expiry !== 0 && $expiry < $now;
                flock($fh, LOCK_UN);
            }
            fclose($fh);
            if ($expired && @unlink($file)) {
                $removed++;
            }
        }
        foreach (glob($this->dir . '/*.tmp') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $now - $tmpAgeSeconds && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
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
