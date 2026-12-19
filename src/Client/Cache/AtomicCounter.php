<?php

declare(strict_types=1);

namespace AuthSign\Client\Cache;

/**
 * Optional capability of a {@see Cache}: an atomic counter, so concurrent requests
 * cannot both read N and write N+1 (AS-09). {@see \AuthSign\Issuer\RateLimiter}
 * uses it when the cache provides it, and falls back to get+set otherwise.
 *
 * Implemented by FileCache (flock) and ArrayCache. For Redis use
 * `INCR key` followed by `EXPIRE key ttl NX` (or a MULTI/EXEC of INCR + EXPIRE when
 * the counter is new); for APCu, `apcu_add(key, 0, ttl)` then `apcu_inc(key)`.
 * A shared backend (Redis) is required for a cluster-wide limit.
 */
interface AtomicCounter
{
    /**
     * Add 1 to the counter at $key and return the new value. A missing or expired
     * counter starts at 0 and lives $ttlSeconds from its creation (the TTL is not
     * extended by later increments).
     */
    public function increment(string $key, int $ttlSeconds): int;
}
