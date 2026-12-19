<?php

declare(strict_types=1);

namespace AuthSign\Client\Cache;

use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * In-process cache with honest TTL. For tests and single-request fallbacks.
 */
final class ArrayCache implements Cache, AtomicCounter
{
    /** @var array<string,array{0:mixed,1:int}> value => [value, expiresAt] */
    private array $store = [];
    private Clock $clock;

    public function __construct(?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function get(string $key)
    {
        if (!isset($this->store[$key])) {
            return null;
        }
        [$value, $expiresAt] = $this->store[$key];
        if ($expiresAt !== 0 && $this->clock->now() >= $expiresAt) {
            unset($this->store[$key]);
            return null;
        }

        return $value;
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        $expiresAt = $ttlSeconds > 0 ? $this->clock->now() + $ttlSeconds : 0;
        $this->store[$key] = [$value, $expiresAt];
    }

    public function increment(string $key, int $ttlSeconds): int
    {
        $current = $this->get($key);
        if (!is_int($current)) {
            $this->set($key, 1, $ttlSeconds);

            return 1;
        }
        $this->store[$key][0] = $current + 1; // keep the original expiry

        return $current + 1;
    }

    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }
}
