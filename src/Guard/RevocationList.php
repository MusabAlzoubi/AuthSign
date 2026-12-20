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
 * Outage behaviour (fail closed):
 * - every successful fetch is also stored as a long-lived last-known-good copy
 *   (`staleTtl`, 7 days by default);
 * - if a fetch fails (network error, non-2xx, unparseable body) the last-known-good
 *   copy is used, and re-served for `retryAfter` seconds before the next attempt, so a
 *   dead issuer is not hit on every request;
 * - if a fetch fails and there is NO last-known-good copy, {@see RevocationUnavailableException}
 *   is thrown and the guard denies (503). "Unknown" is never treated as "not revoked".
 *
 * Revocation can only be switched off explicitly, with {@see RevocationList::disabled()}.
 *
 * Per-token revocation: the document may also carry `revoked_jtis` ({jti: exp}), the
 * individually revoked tokens that have not expired yet. It is optional (an issuer
 * without it revokes per client only). When present it must be well-formed and hold at
 * most {@see MAX_JTIS} entries, or the whole document is treated as a failed fetch
 * (last-known-good copy, else fail closed) — never as "nothing is revoked".
 */
final class RevocationList
{
    /** Same bound as the issuer's IssuedTokenStore::MAX_PUBLISHED. */
    public const MAX_JTIS = 10000;
    /** Marks the cached format that carries both maps (a client id can never start with '#'). */
    private const V2 = '#v2';

    private HttpClient $http;
    private Cache $cache;
    private Clock $clock;

    private string $url;
    private int $ttl;
    private int $timeout;
    private string $cacheKey;
    private int $staleTtl;
    private int $retryAfter;
    private bool $disabled = false;

    /**
     * @param int $staleTtl   how long the last-known-good copy is kept (seconds)
     * @param int $retryAfter after a failed fetch, how long to wait before trying again (seconds)
     * @throws \InvalidArgumentException when $revocationsUrl is empty (use disabled() to opt out)
     */
    public function __construct(
        HttpClient $http,
        Cache $cache,
        string $revocationsUrl,
        int $ttl = 60,
        int $timeout = 3,
        ?Clock $clock = null,
        string $cacheKey = 'authsign.revocations',
        int $staleTtl = 604800,
        int $retryAfter = 10
    ) {
        if (trim($revocationsUrl) === '') {
            throw new \InvalidArgumentException(
                'RevocationList needs a revocations URL; use RevocationList::disabled() to opt out explicitly.'
            );
        }
        $this->http = $http;
        $this->cache = $cache;
        $this->url = $revocationsUrl;
        $this->ttl = $ttl;
        $this->timeout = max(1, $timeout);
        $this->clock = $clock ?? new SystemClock();
        $this->cacheKey = $cacheKey;
        $this->staleTtl = max($ttl, $staleTtl);
        $this->retryAfter = max(1, min($ttl, $retryAfter));
    }

    /**
     * An explicit opt-out: nothing is ever revoked and nothing is fetched. Only for
     * deployments that knowingly rely on token expiry alone.
     */
    public static function disabled(): self
    {
        $list = new self(new NullHttpClient(), new \AuthSign\Client\Cache\ArrayCache(), 'disabled:');
        $list->disabled = true;

        return $list;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    /**
     * A token for $clientId issued at or before this time is revoked; null means no revocation.
     *
     * @throws RevocationUnavailableException when the list cannot be fetched and no last-known-good copy exists.
     */
    public function revokedBefore(string $clientId): ?int
    {
        $map = $this->load()['clients'];

        return isset($map[$clientId]) ? (int) $map[$clientId] : null;
    }

    /**
     * Was this token revoked individually (by its jti)?
     *
     * @throws RevocationUnavailableException when the list cannot be fetched and no last-known-good copy exists.
     */
    public function isJtiRevoked(?string $jti): bool
    {
        if ($jti === null || $jti === '') {
            return false;
        }

        return isset($this->load()['jtis'][$jti]);
    }

    /**
     * Is a token revoked, given its client and issued-at (and, optionally, its jti)?
     * Unknown client or missing iat is treated as not revoked by the client rule (the
     * signature + expiry already bound it).
     *
     * @throws RevocationUnavailableException when the list cannot be fetched and no last-known-good copy exists.
     */
    public function isRevoked(string $clientId, ?int $issuedAt, ?string $jti = null): bool
    {
        if ($this->isJtiRevoked($jti)) {
            return true;
        }
        $revokedBefore = $this->revokedBefore($clientId);
        if ($revokedBefore === null || $issuedAt === null) {
            return false;
        }

        return $issuedAt <= $revokedBefore;
    }

    /** @return array{clients:array<string,int>,jtis:array<string,int>} */
    private function load(): array
    {
        if ($this->disabled) {
            return ['clients' => [], 'jtis' => []];
        }

        $cached = $this->cache->get($this->cacheKey);
        if (is_array($cached)) {
            return self::unpack($cached);
        }

        // A recent failure with no last-known-good copy: deny without re-trying yet.
        if ($this->cache->get($this->cacheKey . '.fail') !== null) {
            throw new RevocationUnavailableException('Revocation list unavailable (recent fetch failed, no cached copy).');
        }

        $doc = $this->fetch();
        if ($doc !== null) {
            $packed = [self::V2 => 1, 'c' => $doc['clients'], 'j' => $doc['jtis']];
            $this->cache->set($this->cacheKey, $packed, $this->ttl);
            $this->cache->set($this->cacheKey . '.stale', $packed, $this->staleTtl);

            return $doc;
        }

        $stale = $this->cache->get($this->cacheKey . '.stale');
        if (is_array($stale)) {
            // Serve the last-known-good copy, and do not retry for a short while.
            $this->cache->set($this->cacheKey, $stale, $this->retryAfter);

            return self::unpack($stale);
        }

        $this->cache->set($this->cacheKey . '.fail', 1, $this->retryAfter);

        throw new RevocationUnavailableException('Revocation list unavailable (fetch failed, no cached copy).');
    }

    /**
     * A cached copy: the current format, or a plain client map written by an older
     * version of this class (still honoured after an upgrade, with no jtis).
     *
     * @param array<mixed> $cached
     * @return array{clients:array<string,int>,jtis:array<string,int>}
     */
    private static function unpack(array $cached): array
    {
        if (isset($cached[self::V2])) {
            return ['clients' => (array) ($cached['c'] ?? []), 'jtis' => (array) ($cached['j'] ?? [])];
        }

        return ['clients' => $cached, 'jtis' => []];
    }

    /** @return array{clients:array<string,int>,jtis:array<string,int>}|null null when the fetch failed or the body is not a revocation document */
    private function fetch(): ?array
    {
        try {
            $response = $this->http->get($this->url, ['Accept' => 'application/json'], $this->timeout);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$response->isOk()) {
            return null;
        }

        $data = json_decode($response->body(), true);
        if (!is_array($data)) {
            return null;
        }
        // Only the issuer's document shape {"revocations":{client:ts,...}} is
        // accepted. Anything else (an error body, a bare [] from a proxy) is
        // treated as a failed fetch, never as "nothing is revoked": that would
        // admit revoked tokens and overwrite the last-known-good copy.
        if (!array_key_exists('revocations', $data) || !is_array($data['revocations'])) {
            return null;
        }

        $map = [];
        foreach ($data['revocations'] as $client => $ts) {
            if (!is_string($client) || !is_numeric($ts)) {
                return null; // malformed entry: don't trust a partial list
            }
            $map[$client] = (int) $ts;
        }

        $jtis = [];
        if (array_key_exists('revoked_jtis', $data)) {
            $list = $data['revoked_jtis'];
            if (!is_array($list) || count($list) > self::MAX_JTIS) {
                return null; // malformed or over the bound: don't trust it
            }
            foreach ($list as $jti => $exp) {
                $jti = (string) $jti; // an all-digit jti arrives as an int key
                if ($jti === '' || strlen($jti) > 64 || !is_numeric($exp)) {
                    return null;
                }
                $jtis[$jti] = (int) $exp;
            }
        }

        return ['clients' => $map, 'jtis' => $jtis];
    }
}
