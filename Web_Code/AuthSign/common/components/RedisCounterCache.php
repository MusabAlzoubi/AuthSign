<?php

declare(strict_types=1);

namespace common\components;

use AuthSign\Client\Cache\AtomicCounter;
use AuthSign\Client\Cache\Cache;
use yii\redis\Connection;

/**
 * Shared rate-limit counters in Redis, so a limit holds across every issuer node
 * behind the load balancer (AS-08/AS-09 across a cluster).
 *
 * increment() is one atomic Lua script: INCR, and EXPIRE only when the key is new,
 * so the TTL runs from the first hit and is never extended (the AtomicCounter
 * contract). Values written with set() are JSON, never PHP-serialized objects.
 *
 * Redis down → DEGRADED, not open: every call falls back to the node-local
 * counter store (a FileCache), so limits still apply, per node. The outage is
 * remembered locally for $retrySeconds, so a dead Redis costs one connection
 * attempt per node per period, not one per request. Authentication never depends
 * on Redis.
 */
final class RedisCounterCache implements Cache, AtomicCounter
{
    private const INCR_SCRIPT = "local n = redis.call('INCR', KEYS[1]) if n == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end return n";
    private const DOWN_KEY = 'authsign.redis.down';

    private Connection $redis;
    /** @var Cache&AtomicCounter */
    private $local;
    private string $prefix;
    private int $retrySeconds;
    /** @var callable|null */
    private $onDegraded;

    /**
     * @param Cache&AtomicCounter $local node-local fallback (also holds the outage marker)
     * @param callable|null $onDegraded called once per detected outage with the exception class
     */
    public function __construct(Connection $redis, $local, string $prefix = 'authsign:', int $retrySeconds = 10, ?callable $onDegraded = null)
    {
        if (!$local instanceof Cache || !$local instanceof AtomicCounter) {
            throw new \InvalidArgumentException('The local fallback must be a Cache and an AtomicCounter.');
        }
        $this->redis = $redis;
        $this->local = $local;
        $this->prefix = $prefix;
        $this->retrySeconds = max(1, $retrySeconds);
        $this->onDegraded = $onDegraded;
    }

    public function increment(string $key, int $ttlSeconds): int
    {
        if (!$this->isDown()) {
            try {
                return (int) $this->redis->executeCommand('EVAL', [self::INCR_SCRIPT, 1, $this->prefix . $key, max(1, $ttlSeconds)]);
            } catch (\Throwable $e) {
                $this->markDown($e);
            }
        }

        return $this->local->increment($key, $ttlSeconds);
    }

    public function get(string $key)
    {
        if (!$this->isDown()) {
            try {
                $raw = $this->redis->executeCommand('GET', [$this->prefix . $key]);

                return is_string($raw) ? json_decode($raw, true) : null;
            } catch (\Throwable $e) {
                $this->markDown($e);
            }
        }

        return $this->local->get($key);
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        if (!$this->isDown()) {
            try {
                $args = [$this->prefix . $key, json_encode($value)];
                if ($ttlSeconds > 0) {
                    $args[] = 'EX';
                    $args[] = $ttlSeconds;
                }
                $this->redis->executeCommand('SET', $args);

                return;
            } catch (\Throwable $e) {
                $this->markDown($e);
            }
        }
        $this->local->set($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        if (!$this->isDown()) {
            try {
                $this->redis->executeCommand('DEL', [$this->prefix . $key]);

                return;
            } catch (\Throwable $e) {
                $this->markDown($e);
            }
        }
        $this->local->delete($key);
    }

    /** True while a recent Redis failure is remembered on this node. */
    public function isDown(): bool
    {
        return $this->local->get(self::DOWN_KEY) !== null;
    }

    private function markDown(\Throwable $e): void
    {
        $this->local->set(self::DOWN_KEY, 1, $this->retrySeconds);
        try {
            $this->redis->close();
        } catch (\Throwable $ignored) {
        }
        if ($this->onDegraded !== null) {
            try {
                ($this->onDegraded)(get_class($e));
            } catch (\Throwable $ignored) {
            }
        }
    }
}
