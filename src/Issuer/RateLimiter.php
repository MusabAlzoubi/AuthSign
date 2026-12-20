<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Client\Cache\AtomicCounter;
use AuthSign\Client\Cache\Cache;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * A coarse fixed-window rate limiter for the token and introspection endpoints:
 * it blunts credential-stuffing and runaway clients without needing any extra
 * infrastructure — it rides on the same {@see Cache} the client already uses
 * (FileCache / APCu / Redis in production, ArrayCache in tests).
 *
 * Fixed window: each `windowSeconds` bucket holds its own counter, so at a
 * window boundary the count resets. When the cache implements {@see AtomicCounter}
 * (FileCache, ArrayCache; Redis/APCu adapters can) the count is a hard cap on that
 * backend; otherwise it falls back to get-then-set, which can drift above `limit`
 * under concurrency. A node-local cache gives a per-node limit. The limiter never
 * throws — the caller decides what a block means.
 */
final class RateLimiter
{
    private Cache $cache;
    private int $limit;
    private int $window;
    private string $prefix;
    private Clock $clock;

    public function __construct(
        Cache $cache,
        int $limit,
        int $windowSeconds,
        ?Clock $clock = null,
        string $prefix = 'authsign.rl.'
    ) {
        $this->cache = $cache;
        $this->limit = max(1, $limit);
        $this->window = max(1, $windowSeconds);
        $this->prefix = $prefix;
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Count one hit against $id (e.g. a client id or client IP). Returns true
     * while the caller is within the limit for the current window, false once
     * it is exceeded.
     */
    public function hit(string $id): bool
    {
        $now = $this->clock->now();
        $bucket = intdiv($now, $this->window);
        $key = $this->prefix . $bucket . '.' . sha1($id);

        if ($this->cache instanceof AtomicCounter) {
            try {
                return $this->cache->increment($key, $this->window + 1) <= $this->limit;
            } catch (\Throwable $e) {
                return true; // never throw; a broken counter store must not block everyone
            }
        }

        $count = (int) $this->cache->get($key);
        if ($count >= $this->limit) {
            return false;
        }

        // TTL slightly over the window so the counter outlives its bucket.
        $this->cache->set($key, $count + 1, $this->window + 1);

        return true;
    }

    /**
     * Has $id already used up the current window? A read only: nothing is counted.
     * Lets a caller count only failures (check first, hit() after a failure). Never
     * throws; an unreadable counter reads as "not exceeded", like hit().
     */
    public function exceeded(string $id): bool
    {
        $bucket = intdiv($this->clock->now(), $this->window);
        try {
            return (int) $this->cache->get($this->prefix . $bucket . '.' . sha1($id)) >= $this->limit;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Forget $id's count in the current window (an operator unlocking an account).
     * Never throws; returns false when the counter store refused.
     */
    public function reset(string $id): bool
    {
        $bucket = intdiv($this->clock->now(), $this->window);
        try {
            $this->cache->delete($this->prefix . $bucket . '.' . sha1($id));

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Seconds until the current window rolls over (for a Retry-After header). */
    public function retryAfter(): int
    {
        $now = $this->clock->now();

        return $this->window - ($now % $this->window);
    }
}
