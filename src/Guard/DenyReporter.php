<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Client\Cache\AtomicCounter;
use AuthSign\Client\Cache\Cache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\TokenProvider;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Optional, OFF by default: tells the issuer about denied API requests so the
 * dashboard can show "access denied (API)". Best effort by design:
 *
 *   - it never changes the allow/deny decision: report() only appends to an
 *     in-memory buffer and never throws;
 *   - it does not slow the request: the buffer is sent once, at the end of the
 *     request (after fastcgi_finish_request() when available), with a short timeout;
 *   - it is bounded: at most $maxBatch events per request and $maxPerMinute per
 *     window across processes (shared counter); after a failed send it stays quiet
 *     for $backoff seconds. Everything beyond that is dropped and counted; the
 *     count travels with the next batch that does get through.
 *
 * What is sent per event: time, client_id (ONLY from a token that verified),
 * reason code, route key (the framework route, never the URL), HTTP method, the
 * scope that was required, source IP, api name/version and the jti (again only
 * from a verified token). Never the token, header values, query strings or bodies.
 *
 * The reporter authenticates with its own client_credentials token carrying the
 * scope SCOPE (TokenProvider, e.g. CachingTokenClient).
 */
final class DenyReporter
{
    public const SCOPE = 'authsign/guard/report';
    public const MAX_BATCH = 100;
    public const REASONS = [
        'missing_token', 'token_expired', 'token_invalid', 'verification_unavailable',
        'revocation_unavailable', 'token_revoked', 'insufficient_scope', 'guard_error',
    ];

    private HttpClient $http;
    private string $url;
    private TokenProvider $tokens;
    private ?Cache $cache;
    private Clock $clock;
    private string $api;
    private string $apiVersion;
    private int $maxBatch;
    private int $maxPerMinute;
    private int $timeout;
    private int $backoff;
    private bool $finishRequest;
    private bool $autoFlush;

    /** @var list<array<string,mixed>> */
    private array $buffer = [];
    /** dropped and not yet reported to the issuer (sent as "dropped" with the next batch) */
    private int $unreported = 0;
    private int $droppedTotal = 0;
    private int $sent = 0;
    private bool $shutdownRegistered = false;

    /**
     * @param array{api?:string,apiVersion?:string,maxBatch?:int,maxPerMinute?:int,timeout?:int,backoff?:int,finishRequest?:bool,autoFlush?:bool} $options
     */
    public function __construct(
        HttpClient $http,
        string $url,
        TokenProvider $tokens,
        ?Cache $cache = null,
        array $options = [],
        ?Clock $clock = null
    ) {
        $this->http = $http;
        $this->url = $url;
        $this->tokens = $tokens;
        $this->cache = $cache;
        $this->clock = $clock ?? new SystemClock();
        $this->api = self::clean((string) ($options['api'] ?? ''), 64);
        $this->apiVersion = self::clean((string) ($options['apiVersion'] ?? ''), 32);
        $this->maxBatch = max(1, min(self::MAX_BATCH, (int) ($options['maxBatch'] ?? 50)));
        $this->maxPerMinute = max(1, (int) ($options['maxPerMinute'] ?? 600));
        $this->timeout = max(1, min(5, (int) ($options['timeout'] ?? 1)));
        $this->backoff = max(1, (int) ($options['backoff'] ?? 60));
        $this->finishRequest = (bool) ($options['finishRequest'] ?? true);
        $this->autoFlush = (bool) ($options['autoFlush'] ?? true);
    }

    /**
     * Queue one denial. Never throws; never blocks.
     */
    public function report(GuardResult $result, string $route, string $method, ?string $ip): void
    {
        try {
            if ($result->allowed()) {
                return;
            }
            if (count($this->buffer) >= $this->maxBatch || !$this->underRate()) {
                $this->drop(1);

                return;
            }
            $claims = $result->claims(); // set only when the token verified
            $this->buffer[] = [
                'at' => $this->clock->now(),
                'client_id' => $claims !== null ? self::clean((string) $claims->clientId(), 100) : null,
                'reason' => in_array($result->reason(), self::REASONS, true) ? $result->reason() : 'guard_error',
                'route' => self::routeKey($route),
                'method' => self::clean(strtoupper($method), 10),
                'required_scope' => $result->requiredScope() !== null ? self::clean((string) $result->requiredScope(), 190) : null,
                'ip' => $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
                'jti' => $claims !== null && $claims->jwtId() !== null ? self::clean((string) $claims->jwtId(), 64) : null,
            ];
            foreach (['client_id', 'required_scope', 'jti'] as $k) {
                if ($this->buffer[count($this->buffer) - 1][$k] === '') {
                    $this->buffer[count($this->buffer) - 1][$k] = null;
                }
            }
            if ($this->autoFlush && !$this->shutdownRegistered) {
                $this->shutdownRegistered = true;
                register_shutdown_function(function (): void {
                    if ($this->finishRequest && $this->buffer !== [] && function_exists('fastcgi_finish_request')) {
                        @fastcgi_finish_request(); // the client already has its answer
                    }
                    $this->flush();
                });
            }
        } catch (\Throwable $e) {
            $this->unreported++;
            $this->droppedTotal++;
        }
    }

    /**
     * Send the buffered events in one request. Never throws. Returns true when the
     * issuer accepted the batch (or there was nothing to send).
     */
    public function flush(): bool
    {
        if ($this->buffer === []) {
            return true;
        }
        $events = $this->buffer;
        $this->buffer = [];
        try {
            if ($this->cache !== null && $this->cache->get('authsign.deny.down') !== null) {
                $this->drop(count($events));

                return false;
            }
            $carried = $this->cache !== null ? (int) ($this->cache->get('authsign.deny.dropped') ?? 0) : 0;
            $body = json_encode([
                'api' => $this->api,
                'api_version' => $this->apiVersion,
                'dropped' => $this->unreported + $carried,
                'events' => $events,
            ], JSON_UNESCAPED_SLASHES);
            if (!is_string($body)) {
                $this->drop(count($events));

                return false;
            }
            $response = $this->http->post($this->url, $body, [
                'Authorization' => 'Bearer ' . $this->tokens->token(self::SCOPE),
                'Content-Type' => 'application/json',
            ], $this->timeout);
            if ($response->status() === 401) {
                $this->tokens->forget(self::SCOPE);
            }
            if ($response->status() !== 202 && $response->status() !== 200) {
                $this->down();
                $this->drop(count($events));

                return false;
            }
            $this->sent += count($events);
            $this->unreported = 0;
            if ($carried > 0 && $this->cache !== null) {
                $this->cache->delete('authsign.deny.dropped');
            }

            return true;
        } catch (\Throwable $e) {
            $this->down();
            $this->drop(count($events));

            return false;
        }
    }

    /** Events dropped by this reporter (buffer full, rate cap, issuer down or slow). */
    public function dropped(): int
    {
        return $this->droppedTotal;
    }

    public function pending(): int
    {
        return count($this->buffer);
    }

    public function sent(): int
    {
        return $this->sent;
    }

    /**
     * The route key as sent: lowercase framework route, nothing after '?' or '#',
     * only [a-z0-9/_.*-], at most 190 characters.
     */
    public static function routeKey(string $route): string
    {
        $route = strtolower((string) preg_replace('/[?#].*$/s', '', $route));
        $route = (string) preg_replace('#[^a-z0-9/_.*-]#', '', $route);

        return substr($route, 0, 190);
    }

    private function underRate(): bool
    {
        if ($this->cache === null) {
            return true; // the per-request cap still applies
        }
        try {
            $key = 'authsign.deny.rate.' . intdiv($this->clock->now(), 60);
            if ($this->cache instanceof AtomicCounter) {
                return $this->cache->increment($key, 120) <= $this->maxPerMinute;
            }
            // Not atomic: approximate, good enough for a cap.
            $n = (int) ($this->cache->get($key) ?? 0) + 1;
            $this->cache->set($key, $n, 120);

            return $n <= $this->maxPerMinute;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function down(): void
    {
        try {
            if ($this->cache !== null) {
                $this->cache->set('authsign.deny.down', 1, $this->backoff);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    private function drop(int $n): void
    {
        $this->droppedTotal += $n;
        $this->unreported += $n;
        try {
            if ($this->cache !== null) {
                // Carried across requests so the issuer eventually learns about it.
                $this->cache->set('authsign.deny.dropped', (int) ($this->cache->get('authsign.deny.dropped') ?? 0) + $this->unreported, 86400);
                $this->unreported = 0;
            }
        } catch (\Throwable $e) {
            // keep the in-process count
        }
    }

    private static function clean(string $value, int $max): string
    {
        return substr((string) preg_replace('/[^\x21-\x7e]/', '', $value), 0, $max);
    }
}
