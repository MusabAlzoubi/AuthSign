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
            return Jwks::fromJson($fresh);
        }

        return $this->fetch();
    }

    /**
     * Force a refresh, but at most once per throttle window; outside the window
     * the current (possibly just-cached) set is returned unchanged.
     */
    public function refresh(): Jwks
    {
        $lastKey = $this->prefix . 'last_refresh';
        $last = (int) ($this->cache->get($lastKey) ?? 0);
        if ($this->clock->now() - $last < $this->refreshThrottle) {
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
                $jwks = Jwks::fromJson($json); // validates before we cache it
                $this->cache->set($this->prefix . 'fresh', $json, $this->freshTtl);
                $this->cache->set($this->prefix . 'stale', $json, $this->staleTtl);
                return $jwks;
            }
        } catch (\Throwable $e) {
            // fall through to stale
        }

        $stale = $this->cache->get($this->prefix . 'stale');
        if (is_string($stale)) {
            return Jwks::fromJson($stale);
        }

        throw new JwtException('No signing keys available (issuer unreachable and no cached JWKS).');
    }
}
