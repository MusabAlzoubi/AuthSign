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
 *
 * Security events (SEC-13) go to an optional logger callable
 * `function (string $event, array $context): void` — token_issued, token_denied,
 * rate_limited, introspect_denied. The context holds only client_id, jti, scope,
 * ip, error/limit: never a secret or a token.
 *
 * Issued-token register (optional {@see IssuedTokenStore}): every token is recorded
 * (jti, client, scope, iat, exp, ip) AFTER the limits pass and BEFORE it is returned.
 * Fail closed: when the record cannot be written the exception propagates and the
 * caller answers 500 server_error, so no token exists that the dashboard cannot list
 * or revoke individually. The issuer already depends on the same database for the
 * client lookup, so this adds no new point of failure; the cost is one INSERT by
 * primary key.
 */
final class TokenEndpoint
{
    private Issuer $issuer;
    private RateLimiter $ipLimiter;
    private RateLimiter $issuedLimiter;
    private RateLimiter $failedLimiter;
    /** @var callable|null */
    private $log;
    private ?IssuedTokenStore $tokens;

    public function __construct(
        Issuer $issuer,
        RateLimiter $ipLimiter,
        RateLimiter $issuedLimiter,
        RateLimiter $failedLimiter,
        ?callable $securityLog = null,
        ?IssuedTokenStore $tokens = null
    ) {
        $this->issuer = $issuer;
        $this->ipLimiter = $ipLimiter;
        $this->issuedLimiter = $issuedLimiter;
        $this->failedLimiter = $failedLimiter;
        $this->log = $securityLog;
        $this->tokens = $tokens;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed> the RFC 6749 token response
     * @throws OAuthException
     */
    public function token(string $ip, string $clientId, string $clientSecret, array $params): array
    {
        $this->limit($this->ipLimiter, $ip, 'ip', $ip, null);
        try {
            $response = $this->issuer->issueToken($clientId, $clientSecret, $params);
        } catch (OAuthException $e) {
            $this->event('token_denied', ['client_id' => self::label($clientId), 'ip' => $ip, 'error' => $e->error(), 'reason' => $e->reason()]);
            if ($e->error() === 'invalid_client' && $clientId !== '') {
                $this->limit($this->failedLimiter, self::key($clientId), 'client_failures', $ip, $clientId);
            }
            throw $e;
        }
        $this->limit($this->issuedLimiter, self::key($clientId), 'client_issued', $ip, $clientId);
        $claims = self::claims((string) $response['access_token']);
        if ($this->tokens !== null) {
            // Fail closed: no record, no token (the exception becomes a 500).
            $this->tokens->record(
                (string) ($claims['jti'] ?? ''),
                (string) ($claims['client_id'] ?? self::key($clientId)),
                (string) $response['scope'],
                (int) ($claims['iat'] ?? 0),
                (int) ($claims['exp'] ?? 0),
                $ip === '' ? null : $ip
            );
        }
        $this->event('token_issued', [
            'client_id' => self::label($clientId),
            'jti' => isset($claims['jti']) ? (string) $claims['jti'] : null,
            'scope' => (string) $response['scope'],
            'ip' => $ip,
        ]);

        return $response;
    }

    /**
     * @return array<string,mixed> the RFC 7662 introspection response
     * @throws OAuthException when the caller is not an authenticated client (or is limited)
     */
    public function introspect(string $ip, string $callerId, string $callerSecret, string $token): array
    {
        $this->limit($this->ipLimiter, $ip, 'ip', $ip, null);
        if (!$this->issuer->verifyClient($callerId, $callerSecret)) {
            $this->event('introspect_denied', ['client_id' => self::label($callerId), 'ip' => $ip, 'error' => 'invalid_client', 'reason' => 'caller_auth_failed']);
            if ($callerId !== '') {
                $this->limit($this->failedLimiter, self::key($callerId), 'client_failures', $ip, $callerId);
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

    private function limit(RateLimiter $limiter, string $id, string $name, string $ip, ?string $clientId): void
    {
        if (!$limiter->hit($id)) {
            $this->event('rate_limited', ['limit' => $name, 'ip' => $ip, 'client_id' => $clientId === null ? null : self::label($clientId)]);
            throw OAuthException::tooManyRequests();
        }
    }

    /** @param array<string,mixed> $context */
    private function event(string $event, array $context): void
    {
        if ($this->log === null) {
            return;
        }
        try {
            ($this->log)($event, $context);
        } catch (\Throwable $e) {
            // logging must never break the endpoint
        }
    }

    /** A caller-supplied client id, made safe for a log line (bounded, printable). */
    private static function label(string $clientId): string
    {
        return substr((string) preg_replace('/[^\x21-\x7e]/', '?', $clientId), 0, 100);
    }

    /** The claims of a token we just minted (our own payload; never log the token itself). @return array<string,mixed> */
    private static function claims(string $token): array
    {
        $parts = explode('.', $token);
        $payload = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);

        return is_array($payload) ? $payload : [];
    }
}
