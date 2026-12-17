<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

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
 * window boundary the count resets. The get-then-set is not atomic, so under
 * heavy concurrency the effective ceiling can drift slightly above `limit`;
 * that is acceptable for abuse-limiting (it never blocks a well-behaved caller,
 * only slows an abusive one). Back it with an atomic store if you need a hard
 * cap. The limiter never throws — the caller decides what a block means.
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

        $count = (int) $this->cache->get($key);
        if ($count >= $this->limit) {
            return false;
        }

        // TTL slightly over the window so the counter outlives its bucket.
        $this->cache->set($key, $count + 1, $this->window + 1);

        return true;
    }

    /** Seconds until the current window rolls over (for a Retry-After header). */
    public function retryAfter(): int
    {
        $now = $this->clock->now();

        return $this->window - ($now % $this->window);
    }
}
