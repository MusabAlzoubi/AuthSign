<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * The register of issued tokens (migration 007, table `issued_tokens`) and its
 * per-token revocations.
 *
 * Only the token's metadata is kept: its jti, client, granted scope, iat/exp and the
 * caller's IP. The token string, or any hash of it, is NEVER stored: a jti alone cannot
 * be replayed as a bearer token.
 *
 *   - the token endpoint calls record() before it returns a token; if record() throws,
 *     no token is returned (fail closed: there is no token without a record);
 *   - the issuer uses isRevoked() for introspection and revokedJtis() for the
 *     revocation document the guards poll.
 */
interface IssuedTokenStore
{
    /**
     * The most revoked jtis the issuer ever publishes, and the most a guard accepts in
     * one document (a larger document is treated as a failed fetch).
     */
    public const MAX_PUBLISHED = 10000;

    /** @throws \Throwable when the record cannot be written (the caller must not hand out the token) */
    public function record(string $jti, string $clientId, string $scope, int $issuedAt, int $expiresAt, ?string $ip): void;

    public function isRevoked(string $jti): bool;

    /**
     * Individually revoked tokens that have not expired yet (expires_at >= $now),
     * at most $limit of them (soonest-to-expire last is not guaranteed; callers cap
     * the size at revoke time, see {@see \AuthSign\Admin\TokenAdmin}).
     *
     * @return array<string,int> jti => expires_at
     */
    public function revokedJtis(int $now, int $limit): array;

    /**
     * @return array<string,mixed>|null jti, client_id, scope, issued_at, expires_at, ip,
     *   revoked_at, revoked_by, revoke_reason
     */
    public function findToken(string $jti): ?array;

    /** How many individually revoked tokens are still unexpired. */
    public function countRevokedUnexpired(int $now): int;

    /** Mark a token revoked. Returns false when it was already revoked (or does not exist). */
    public function markRevoked(string $jti, int $at, string $by, string $reason): bool;

    /** Delete rows whose expires_at is before $before. @return int rows deleted */
    public function purgeExpired(int $before, int $batch = 5000): int;
}
