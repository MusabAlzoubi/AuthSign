<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Jwt\Exception\ExpiredTokenException;
use AuthSign\Jwt\Exception\InvalidTokenException;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Exception\UnknownKeyException;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * The resource-server check for Hakeem API. For each request it decides, with no
 * per-request network call, whether to allow it:
 *
 *   1. public route?            -> allow (no token needed)
 *   2. Bearer token present?    -> else 401 invalid_request
 *   3. signature + claims valid -> verified locally against the cached JWKS
 *        (on an unknown kid, refresh the JWKS once and retry)
 *   4. not revoked (client kill switch or this token's jti)?
 *                               -> else 401 invalid_token (503 if revocation status is unknown)
 *   5. scope covers the route?  -> else 403 insufficient_scope
 *        (module scope for the route, or the endpoint scope equal to the route key)
 *
 * Deny by default: any verification error is a rejection, never a pass-through.
 */
final class ResourceGuard
{
    private JwksProvider $jwks;
    private RevocationList $revocations;
    private ScopeMapper $scopeMapper;
    private string $issuer;
    private string $audience;
    private int $leeway;
    private Clock $clock;
    private ?DenyReporter $reporter = null;

    /** @var string[] route patterns that need no token, e.g. ["site/*", "base/base/error"] */
    private array $publicRoutes;

    /**
     * @param string[] $publicRoutes
     */
    public function __construct(
        JwksProvider $jwks,
        RevocationList $revocations,
        ScopeMapper $scopeMapper,
        string $issuer,
        string $audience,
        array $publicRoutes = [],
        int $leeway = 30,
        ?Clock $clock = null
    ) {
        $this->jwks = $jwks;
        $this->revocations = $revocations;
        $this->scopeMapper = $scopeMapper;
        $this->issuer = $issuer;
        $this->audience = $audience;
        $this->publicRoutes = array_map('strtolower', $publicRoutes);
        $this->leeway = $leeway;
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param string      $route        the real route, e.g. "pharmacy/get-list" (never the Referer)
     * @param string      $method       HTTP method
     * @param string|null $headerValue  the raw X-Client-Token header value ("Bearer …")
     */
    public function check(string $route, string $method, ?string $headerValue, ?string $clientIp = null): GuardResult
    {
        $result = $this->decide($route, $method, $headerValue);
        if (!$result->allowed() && $this->reporter !== null) {
            $this->reporter->report($result, $route, $method, $clientIp); // never throws, never blocks
        }

        return $result;
    }

    /**
     * Optional, off by default: send denials (no token, header or body) to the issuer's
     * POST /guard/events in batches. The decision never depends on it.
     */
    public function setDenyReporter(?DenyReporter $reporter): void
    {
        $this->reporter = $reporter;
    }

    private function decide(string $route, string $method, ?string $headerValue): GuardResult
    {
        if ($this->isPublic($route)) {
            return GuardResult::allow();
        }

        $token = $this->extractBearer($headerValue);
        if ($token === null) {
            return GuardResult::deny(401, 'invalid_request', 'A client token is required for this endpoint.')->withReason('missing_token');
        }

        try {
            $claims = $this->verify($token);
        } catch (ExpiredTokenException $e) {
            return GuardResult::deny(401, 'invalid_token', 'The client token has expired.')->withReason('token_expired');
        } catch (InvalidTokenException $e) {
            // Covers signature failures, unknown kid after a refresh, bad claims, malformed tokens.
            return GuardResult::deny(401, 'invalid_token', 'The client token is not valid.')->withReason('token_invalid');
        } catch (JwtException $e) {
            // e.g. no keys available at all
            return GuardResult::deny(503, 'temporarily_unavailable', 'Token verification is unavailable.')->withReason('verification_unavailable');
        }

        try {
            $revoked = $this->revocations->isRevoked((string) $claims->clientId(), $claims->issuedAt(), $claims->jwtId());
        } catch (RevocationUnavailableException $e) {
            // Fail closed: we cannot tell whether this token was revoked.
            return GuardResult::deny(503, 'temporarily_unavailable', 'Token revocation status is unavailable.')->withReason('revocation_unavailable', $claims);
        }
        if ($revoked) {
            return GuardResult::deny(401, 'invalid_token', 'The client token has been revoked.')->withReason('token_revoked', $claims);
        }

        $required = $this->scopeMapper->required($route, $method);
        if (!$claims->scope()->grantsRoute($required, $route)) {
            return GuardResult::deny(403, 'insufficient_scope', 'The client is not allowed to access this endpoint.')->withReason('insufficient_scope', $claims, $required);
        }

        return GuardResult::allow($claims);
    }

    /** Verify, refreshing the JWKS once if the token names an unknown key. */
    private function verify(string $token)
    {
        $verifier = new TokenVerifier($this->jwks->current(), $this->issuer, $this->audience, $this->leeway, $this->clock);
        try {
            return $verifier->verify($token);
        } catch (UnknownKeyException $e) {
            // The issuer may have rotated keys; refetch once (throttled) and retry.
            return $verifier->withJwks($this->jwks->refresh())->verify($token);
        }
    }

    private function isPublic(string $route): bool
    {
        $route = strtolower(trim($route, '/'));
        foreach ($this->publicRoutes as $pattern) {
            if ($this->matches($pattern, $route)) {
                return true;
            }
        }

        return false;
    }

    private function matches(string $pattern, string $route): bool
    {
        if ($pattern === $route) {
            return true;
        }
        // Support a trailing "/*" wildcard, e.g. "site/*".
        if (substr($pattern, -2) === '/*') {
            $prefix = substr($pattern, 0, -1); // keep the slash
            return strncmp($route . '/', $prefix, strlen($prefix)) === 0;
        }

        return false;
    }

    private function extractBearer(?string $headerValue): ?string
    {
        if ($headerValue === null) {
            return null;
        }
        if (preg_match('/^Bearer\s+(.+)$/i', trim($headerValue), $m) !== 1) {
            return null;
        }
        $token = trim($m[1]);

        return $token === '' ? null : $token;
    }
}
