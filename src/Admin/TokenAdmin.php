<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Admin\Exception\AdminException;
use AuthSign\Issuer\IssuedTokenStore;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Per-token revocation (one jti), next to the per-client kill switch.
 *
 * A revoked jti is published in the revocation document the guards poll (field
 * `revoked_jtis`, jti => exp) until the token expires; then it drops out by itself.
 * The list is bounded: at most `$cap` unexpired revoked tokens at a time. Beyond that
 * a revoke is REFUSED (nothing is dropped from the list) and the admin is told to
 * revoke the whole client instead, which costs one entry however many tokens it has.
 */
final class TokenAdmin
{
    /** The highest cap an operator may configure (AUTH_REVOKED_JTI_MAX). */
    public const MAX_CAP = 5000;

    private IssuedTokenStore $tokens;
    private AdminStore $audit;
    private Clock $clock;
    private int $cap;

    public function __construct(IssuedTokenStore $tokens, AdminStore $audit, int $cap = 1000, ?Clock $clock = null)
    {
        $this->tokens = $tokens;
        $this->audit = $audit;
        $this->cap = self::clampCap($cap);
        $this->clock = $clock ?? new SystemClock();
    }

    public static function clampCap(int $cap): int
    {
        return max(1, min(self::MAX_CAP, $cap));
    }

    public function cap(): int
    {
        return $this->cap;
    }

    /**
     * Revoke one token. The guards deny it within their poll interval (≤ 60 s);
     * introspection reports it inactive at once.
     *
     * @throws AdminException unknown/expired/already revoked token, missing reason, or the list is full
     */
    public function revoke(string $jti, string $actor, string $reason): void
    {
        $reason = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reason));
        if ($reason === '' || mb_strlen($reason) > 190) {
            throw new AdminException('A reason (1–190 characters) is required to revoke a token.');
        }
        $row = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $jti) === 1 ? $this->tokens->findToken($jti) : null;
        if ($row === null) {
            throw new AdminException('Unknown token.');
        }
        $now = $this->clock->now();
        if ($row['revoked_at'] !== null) {
            throw new AdminException('This token is already revoked.');
        }
        if ((int) $row['expires_at'] < $now) {
            throw new AdminException('This token has already expired; there is nothing to revoke.');
        }
        if ($this->tokens->countRevokedUnexpired($now) >= $this->cap) {
            throw new AdminException(sprintf(
                'Too many individually revoked tokens are still valid (limit %d). Revoke all tokens of the client instead.',
                $this->cap
            ));
        }
        if (!$this->tokens->markRevoked($jti, $now, $actor, $reason)) {
            throw new AdminException('This token is already revoked.');
        }
        $this->audit->audit('token_revoked', $actor, (string) $row['client_id'], 'jti=' . $jti . ' reason=' . mb_substr($reason, 0, 120));
    }
}
