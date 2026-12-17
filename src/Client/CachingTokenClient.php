<?php

declare(strict_types=1);

namespace AuthSign\Client;

use AuthSign\Client\Cache\Cache;
use AuthSign\Client\Exception\TokenRequestException;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Support\Base64Url;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Fetches an OAuth2 client_credentials token and caches it per (client, scope),
 * so an application reuses one short-lived token across all its requests and users
 * instead of minting one per session.
 *
 * - Returns the cached token while it is still fresh (more than refreshSkew from exp).
 * - Renews shortly before expiry, taking a lock so concurrent workers make one
 *   request, not a thundering herd (single-flight).
 * - Never stores or logs the secret; the cache holds only the token and its expiry.
 */
final class CachingTokenClient implements TokenProvider
{
    private HttpClient $http;
    private Cache $cache;
    private Lock $lock;
    private Clock $clock;

    private string $tokenUrl;
    private string $clientId;
    private string $clientSecret;
    private string $defaultScope;
    private int $refreshSkew;
    private int $timeout;
    private string $cachePrefix;

    public function __construct(
        HttpClient $http,
        Cache $cache,
        string $tokenUrl,
        string $clientId,
        string $clientSecret,
        string $defaultScope = '',
        int $refreshSkew = 60,
        int $timeout = 3,
        ?Lock $lock = null,
        ?Clock $clock = null,
        string $cachePrefix = 'authsign.token.'
    ) {
        $this->http = $http;
        $this->cache = $cache;
        $this->tokenUrl = $tokenUrl;
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->defaultScope = trim($defaultScope);
        $this->refreshSkew = max(0, $refreshSkew);
        $this->timeout = max(1, $timeout);
        $this->lock = $lock ?? new NullLock();
        $this->clock = $clock ?? new SystemClock();
        $this->cachePrefix = $cachePrefix;
    }

    public function token(?string $scope = null): string
    {
        $scope = $scope === null ? $this->defaultScope : trim($scope);
        $key = $this->cacheKey($scope);

        $cached = $this->readFresh($key);
        if ($cached !== null) {
            return $cached;
        }

        // Stale or missing: take the lock so only one worker refreshes.
        $locked = $this->lock->acquire($key, $this->timeout);
        try {
            // Re-check: another worker may have refreshed while we waited.
            $cached = $this->readFresh($key);
            if ($cached !== null) {
                return $cached;
            }

            return $this->fetchAndStore($scope, $key);
        } finally {
            if ($locked) {
                $this->lock->release($key);
            }
        }
    }

    public function forget(?string $scope = null): void
    {
        $scope = $scope === null ? $this->defaultScope : trim($scope);
        $this->cache->delete($this->cacheKey($scope));
    }

    /** Return the cached token if present and not within refreshSkew of expiry. */
    private function readFresh(string $key): ?string
    {
        $entry = $this->cache->get($key);
        if (!is_array($entry) || !isset($entry['access_token'], $entry['exp'])) {
            return null;
        }
        if ($this->clock->now() >= (int) $entry['exp'] - $this->refreshSkew) {
            return null;
        }

        return (string) $entry['access_token'];
    }

    private function fetchAndStore(string $scope, string $key): string
    {
        $fields = ['grant_type' => 'client_credentials'];
        if ($scope !== '') {
            $fields['scope'] = $scope;
        }

        $headers = [
            'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ];

        $response = $this->http->post($this->tokenUrl, http_build_query($fields), $headers, $this->timeout);
        if (!$response->isOk()) {
            throw new TokenRequestException(sprintf(
                'Token endpoint returned HTTP %d.',
                $response->status()
            ));
        }

        $data = json_decode($response->body(), true);
        if (!is_array($data) || empty($data['access_token']) || !isset($data['expires_in'])) {
            throw new TokenRequestException('Token endpoint returned an unexpected body.');
        }

        $accessToken = (string) $data['access_token'];
        $expiresIn = (int) $data['expires_in'];
        if ($expiresIn <= 0) {
            throw new TokenRequestException('Token endpoint returned a non-positive expires_in.');
        }

        $exp = $this->clock->now() + $expiresIn;
        // Keep the cache entry a little past the token's own expiry so readFresh,
        // not cache eviction, decides when to renew.
        $this->cache->set($key, ['access_token' => $accessToken, 'exp' => $exp], $expiresIn + 5);

        return $accessToken;
    }

    private function cacheKey(string $scope): string
    {
        // Bucket by client + scope; hash to keep the key short and backend-safe.
        return $this->cachePrefix . substr(hash('sha256', $this->clientId . '|' . $scope), 0, 32);
    }
}
