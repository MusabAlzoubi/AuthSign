<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Client\Cache\Cache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * The per-client kill switch. The issuer publishes, per client, a `revoked_before`
 * timestamp; any token issued at or before it is rejected. Polled on a short TTL
 * (60s), so a revocation takes effect within that window without a per-request DB hit.
 *
 * Fail-safe: if the list cannot be fetched, nothing is treated as revoked (the
 * short token lifetime remains the backstop), so an outage does not lock everyone out.
 */
final class RevocationList
{
    private HttpClient $http;
    private Cache $cache;
    private Clock $clock;

    private string $url;
    private int $ttl;
    private int $timeout;
    private string $cacheKey;

    public function __construct(
        HttpClient $http,
        Cache $cache,
        string $revocationsUrl,
        int $ttl = 60,
        int $timeout = 3,
        ?Clock $clock = null,
        string $cacheKey = 'authsign.revocations'
    ) {
        $this->http = $http;
        $this->cache = $cache;
        $this->url = $revocationsUrl;
        $this->ttl = $ttl;
        $this->timeout = max(1, $timeout);
        $this->clock = $clock ?? new SystemClock();
        $this->cacheKey = $cacheKey;
    }

    /** A token for $clientId issued at or before this time is revoked; null means no revocation. */
    public function revokedBefore(string $clientId): ?int
    {
        $map = $this->load();

        return isset($map[$clientId]) ? (int) $map[$clientId] : null;
    }

    /**
     * Is a token revoked, given its client and issued-at? Unknown client or missing
     * iat is treated as not revoked (the signature + expiry already bound it).
     */
    public function isRevoked(string $clientId, ?int $issuedAt): bool
    {
        $revokedBefore = $this->revokedBefore($clientId);
        if ($revokedBefore === null || $issuedAt === null) {
            return false;
        }

        return $issuedAt <= $revokedBefore;
    }

    /** @return array<string,int> */
    private function load(): array
    {
        $cached = $this->cache->get($this->cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $map = [];
        try {
            $response = $this->http->get($this->url, ['Accept' => 'application/json'], $this->timeout);
            if ($response->isOk()) {
                $data = json_decode($response->body(), true);
                // Accept either {"client":ts,...} or {"revocations":{...}}.
                $entries = is_array($data['revocations'] ?? null) ? $data['revocations'] : $data;
                if (is_array($entries)) {
                    foreach ($entries as $client => $ts) {
                        if (is_string($client) && is_numeric($ts)) {
                            $map[$client] = (int) $ts;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // leave $map empty: fail-safe, nothing treated as revoked
        }

        $this->cache->set($this->cacheKey, $map, $this->ttl);

        return $map;
    }
}
