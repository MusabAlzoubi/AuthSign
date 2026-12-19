<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Client\Cache\Cache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Jwks;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Supplies the issuer's public keys (JWKS) to the guard, cached so verification
 * needs no network call on the hot path.
 *
 * - current(): the cached JWKS, fetching once if the cache is cold.
 * - refresh(): force a re-fetch, throttled to once per minute, used when a token
 *   names an unknown kid (the issuer may have rotated keys).
 * - If the issuer is unreachable, the last good JWKS is used for up to staleTtl
 *   (24h by default), so a brief outage does not take verification down.
 * - A failed fetch is remembered for refreshThrottle seconds (`<prefix>fail`): during
 *   an outage each cache sees at most one fetch attempt per window, not one per
 *   request (AS-04).
 * - Parsed key sets are memoised per process, keyed by a hash of the JSON, and
 *   keys are built lazily per kid (PERF-01).
 */
final class JwksProvider
{
    private HttpClient $http;
    private Cache $cache;
    private Clock $clock;

    private string $jwksUrl;
    private int $freshTtl;
    private int $staleTtl;
    private int $refreshThrottle;
    private int $timeout;
    private string $prefix;

    /** @var array<string,Jwks> sha1(json) => parsed set, per process */
    private static array $parsed = [];

    public function __construct(
        HttpClient $http,
        Cache $cache,
        string $jwksUrl,
        int $freshTtl = 600,
        int $staleTtl = 86400,
        int $refreshThrottle = 60,
        int $timeout = 3,
        ?Clock $clock = null,
        string $cachePrefix = 'authsign.jwks.'
    ) {
        $this->http = $http;
        $this->cache = $cache;
        $this->jwksUrl = $jwksUrl;
        $this->freshTtl = $freshTtl;
        $this->staleTtl = $staleTtl;
        $this->refreshThrottle = $refreshThrottle;
        $this->timeout = max(1, $timeout);
        $this->clock = $clock ?? new SystemClock();
        $this->prefix = $cachePrefix;
    }

    public function current(): Jwks
    {
        $fresh = $this->cache->get($this->prefix . 'fresh');
        if (is_string($fresh)) {
            return self::parse($fresh);
        }

        return $this->recentlyFailed() ? $this->stale() : $this->fetch();
    }

    /**
     * Force a refresh, but at most once per throttle window; outside the window
     * the current (possibly just-cached) set is returned unchanged.
     */
    public function refresh(): Jwks
    {
        $lastKey = $this->prefix . 'last_refresh';
        $last = (int) ($this->cache->get($lastKey) ?? 0);
        if ($this->clock->now() - $last < $this->refreshThrottle || $this->recentlyFailed()) {
            return $this->current();
        }
        $this->cache->set($lastKey, $this->clock->now(), $this->refreshThrottle);

        return $this->fetch();
    }

    private function fetch(): Jwks
    {
        try {
            $response = $this->http->get($this->jwksUrl, ['Accept' => 'application/json'], $this->timeout);
            if ($response->isOk()) {
                $json = $response->body();
                $jwks = self::parse($json); // validates before we cache it
                $this->cache->set($this->prefix . 'fresh', $json, $this->freshTtl);
                $this->cache->set($this->prefix . 'stale', $json, $this->staleTtl);
                return $jwks;
            }
        } catch (\Throwable $e) {
            // fall through to stale
        }

        // Remember the failure so the next requests use the stale copy without a network call.
        $this->cache->set($this->prefix . 'fail', $this->clock->now(), $this->refreshThrottle);

        return $this->stale();
    }

    private function recentlyFailed(): bool
    {
        return $this->cache->get($this->prefix . 'fail') !== null;
    }

    private function stale(): Jwks
    {
        $stale = $this->cache->get($this->prefix . 'stale');
        if (is_string($stale)) {
            return self::parse($stale);
        }

        throw new JwtException('No signing keys available (issuer unreachable and no cached JWKS).');
    }

    private static function parse(string $json): Jwks
    {
        $hash = sha1($json);
        if (!isset(self::$parsed[$hash])) {
            if (count(self::$parsed) >= 8) {
                self::$parsed = []; // tiny bound: a process only ever sees a few key sets
            }
            self::$parsed[$hash] = Jwks::fromJson($json);
        }

        return self::$parsed[$hash];
    }
}
