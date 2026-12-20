<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Scope\Scope;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;
use Throwable;

/**
 * The OAuth2 token endpoint logic (grant_type=client_credentials) plus the data a
 * resource server pulls: the JWKS and the revocation list. Framework-agnostic; an
 * HTTP front controller maps requests onto these three methods.
 */
final class Issuer
{
    private ClientRepository $clients;
    private KeyStore $keys;
    private Clock $clock;
    private ?IssuedTokenStore $tokens;

    private string $issuerUrl;
    private string $audience;
    private int $defaultTtl;
    private int $maxTtl;

    public function __construct(
        ClientRepository $clients,
        KeyStore $keys,
        string $issuerUrl,
        string $audience,
        int $defaultTtl = 600,
        int $maxTtl = 3600,
        ?Clock $clock = null,
        ?IssuedTokenStore $tokens = null
    ) {
        $this->clients = $clients;
        $this->keys = $keys;
        $this->issuerUrl = $issuerUrl;
        $this->audience = $audience;
        $this->defaultTtl = $defaultTtl;
        $this->maxTtl = $maxTtl;
        $this->clock = $clock ?? new SystemClock();
        $this->tokens = $tokens;
    }

    /**
     * Handle a token request. Returns the RFC 6749 token response as an array.
     *
     * @param array<string,mixed> $params the parsed request (grant_type, scope, and
     *        optionally client_id/client_secret when not sent via HTTP Basic)
     * @throws OAuthException on any client, grant or scope error
     */
    public function issueToken(string $clientId, string $clientSecret, array $params): array
    {
        $grantType = (string) ($params['grant_type'] ?? '');
        if ($grantType !== 'client_credentials') {
            throw OAuthException::unsupportedGrantType()->because('unsupported_grant_type');
        }
        if ($clientId === '' || $clientSecret === '') {
            throw OAuthException::invalidClient('Missing client credentials.')->because('missing_credentials');
        }

        $client = $this->clients->find($clientId);
        if ($client === null) {
            throw OAuthException::invalidClient()->because('unknown_client');
        }
        if (!$client->isEnabled()) {
            throw OAuthException::invalidClient()->because('client_disabled');
        }
        if (!Secret::verify($clientSecret, $this->clients->activeSecretHashes($clientId))) {
            throw OAuthException::invalidClient()->because('wrong_secret');
        }

        $granted = $this->resolveScope((string) ($params['scope'] ?? ''), $client->allowedScopes());
        $ttl = $this->resolveTtl($client);

        $token = (new TokenBuilder($this->keys->signingKey(), $this->clock))->issue(
            $this->issuerUrl,
            $this->audience,
            $client->id(),
            (string) $granted,
            $ttl
        );

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'scope' => (string) $granted,
        ];
    }

    /**
     * Token introspection (RFC 7662). Verifies the token locally against the
     * issuer's own keys and the revocation list, and returns its metadata.
     *
     * Per the RFC, an invalid, expired, unknown or malformed token is NOT an
     * error: the response is simply {"active": false}. This never throws.
     *
     * The endpoint itself must be protected (caller authenticated) by the front
     * controller — this method only inspects the token.
     *
     * @return array<string,mixed>
     */
    public function introspect(string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            return ['active' => false];
        }

        $verifier = new TokenVerifier($this->keys->jwks(), $this->issuerUrl, $this->audience, 30, $this->clock);
        try {
            $claims = $verifier->verify($token);
        } catch (Throwable $e) {
            // Any verification failure → inactive. Fail closed, leak nothing.
            return ['active' => false];
        }

        // Honour the per-client revocation list (revoked_before).
        $clientId = (string) $claims->clientId();
        $iat = $claims->issuedAt();
        $revocations = $this->clients->revocations();
        // Same boundary as the guard (RevocationList::isRevoked): issued AT or before is revoked.
        if ($clientId !== '' && $iat !== null
            && isset($revocations[$clientId]) && $iat <= (int) $revocations[$clientId]) {
            return ['active' => false];
        }

        // And the per-token revocations (issued_tokens.revoked_at). A store error is
        // treated as "revoked": fail closed, never throw.
        if ($this->tokens !== null) {
            try {
                if ($this->tokens->isRevoked((string) $claims->jwtId())) {
                    return ['active' => false];
                }
            } catch (Throwable $e) {
                return ['active' => false];
            }
        }

        return [
            'active' => true,
            'token_type' => 'Bearer',
            'client_id' => $claims->clientId(),
            'sub' => $claims->subject(),
            'scope' => (string) $claims->scope(),
            'aud' => $this->audience,
            'iss' => $claims->issuer(),
            'iat' => $claims->issuedAt(),
            'exp' => $claims->expiresAt(),
            'jti' => $claims->jwtId(),
        ];
    }

    /**
     * Authenticate a client by id + secret, without issuing anything. Used to
     * protect the introspection endpoint. Constant-time on the secret; returns
     * false for an unknown, disabled or mis-authenticated client.
     */
    public function verifyClient(string $clientId, string $clientSecret): bool
    {
        if ($clientId === '' || $clientSecret === '') {
            return false;
        }

        $client = $this->clients->find($clientId);
        if ($client === null || !$client->isEnabled()) {
            return false;
        }

        return Secret::verify($clientSecret, $this->clients->activeSecretHashes($clientId));
    }

    /** The JWKS document to serve at /.well-known/jwks.json. */
    public function jwks(): array
    {
        return $this->keys->jwks()->toArray();
    }

    /**
     * The revocation document to serve at /oauth/revocations:
     *
     *   {"revocations": {client_id: revoked_before, …}, "revoked_jtis": {jti: exp, …}}
     *
     * `revocations` is unchanged. `revoked_jtis` (only with an issued-token store) lists
     * the individually revoked tokens that have not expired yet; guards that predate it
     * ignore it. It is bounded: revokes are refused beyond AUTH_REVOKED_JTI_MAX, and at
     * most {@see IssuedTokenStore::MAX_PUBLISHED} entries are ever served.
     */
    public function revocations(): array
    {
        $doc = ['revocations' => $this->clients->revocations()];
        if ($this->tokens !== null) {
            $doc['revoked_jtis'] = $this->tokens->revokedJtis($this->clock->now(), IssuedTokenStore::MAX_PUBLISHED);
        }

        return $doc;
    }

    /** OAuth2 authorization-server metadata (RFC 8414). */
    public function metadata(): array
    {
        return [
            'issuer' => $this->issuerUrl,
            'token_endpoint' => rtrim($this->issuerUrl, '/') . '/oauth/token',
            'introspection_endpoint' => rtrim($this->issuerUrl, '/') . '/oauth/introspect',
            'jwks_uri' => rtrim($this->issuerUrl, '/') . '/.well-known/jwks.json',
            'grant_types_supported' => ['client_credentials'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'token_endpoint_auth_signing_alg_values_supported' => ['ES256'],
        ];
    }

    /** @param string[] $allowed */
    private function resolveScope(string $requested, array $allowed): Scope
    {
        $allowedScope = Scope::fromArray($allowed);
        $requested = trim($requested);

        // No scope requested: grant everything the client is allowed.
        if ($requested === '') {
            return $allowedScope;
        }

        $granted = Scope::fromString($requested)->intersect($allowedScope);
        if ($granted->isEmpty()) {
            throw OAuthException::invalidScope('None of the requested scopes are permitted for this client.')->because('scope_not_allowed');
        }

        return $granted;
    }

    private function resolveTtl(Client $client): int
    {
        $ttl = $client->tokenTtl() > 0 ? $client->tokenTtl() : $this->defaultTtl;

        return min($ttl, $this->maxTtl);
    }
}
