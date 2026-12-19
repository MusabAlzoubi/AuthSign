<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Issuer\Exception\OAuthException;

/**
 * Rate-limit policy around the token and introspection endpoints (the HTTP front
 * controller only maps requests onto these two methods):
 *
 *   - per client IP: every request counts;
 *   - per client id, FAILED authentications only: over the limit a failure is
 *     answered 429 instead of 401, but a correct secret is never blocked by
 *     someone else's failures (AS-08, P6);
 *   - per AUTHENTICATED client: tokens issued (caps a runaway client).
 *
 * Client ids are normalised (lower case, trimmed) for limiter keys, like client
 * lookup, so case variants share one bucket (SEC-12).
 */
final class TokenEndpoint
{
    private Issuer $issuer;
    private RateLimiter $ipLimiter;
    private RateLimiter $issuedLimiter;
    private RateLimiter $failedLimiter;

    public function __construct(Issuer $issuer, RateLimiter $ipLimiter, RateLimiter $issuedLimiter, RateLimiter $failedLimiter)
    {
        $this->issuer = $issuer;
        $this->ipLimiter = $ipLimiter;
        $this->issuedLimiter = $issuedLimiter;
        $this->failedLimiter = $failedLimiter;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed> the RFC 6749 token response
     * @throws OAuthException
     */
    public function token(string $ip, string $clientId, string $clientSecret, array $params): array
    {
        self::limit($this->ipLimiter, $ip);
        try {
            $response = $this->issuer->issueToken($clientId, $clientSecret, $params);
        } catch (OAuthException $e) {
            if ($e->error() === 'invalid_client' && $clientId !== '') {
                self::limit($this->failedLimiter, self::key($clientId));
            }
            throw $e;
        }
        self::limit($this->issuedLimiter, self::key($clientId));

        return $response;
    }

    /**
     * @return array<string,mixed> the RFC 7662 introspection response
     * @throws OAuthException when the caller is not an authenticated client (or is limited)
     */
    public function introspect(string $ip, string $callerId, string $callerSecret, string $token): array
    {
        self::limit($this->ipLimiter, $ip);
        if (!$this->issuer->verifyClient($callerId, $callerSecret)) {
            if ($callerId !== '') {
                self::limit($this->failedLimiter, self::key($callerId));
            }
            throw OAuthException::invalidClient();
        }

        return $this->issuer->introspect($token);
    }

    /** Seconds until the limit window rolls over (all limiters share one window length). */
    public function retryAfter(): int
    {
        return $this->ipLimiter->retryAfter();
    }

    private static function key(string $clientId): string
    {
        return strtolower(trim($clientId));
    }

    private static function limit(RateLimiter $limiter, string $id): void
    {
        if (!$limiter->hit($id)) {
            throw OAuthException::tooManyRequests();
        }
    }
}
