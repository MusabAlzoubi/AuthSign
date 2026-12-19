<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;

/**
 * Decides, from the admin-managed key rows and the out-of-band signing key, which
 * public keys the issuer publishes and whether it may sign. Shared by
 * {@see \AuthSign\Admin\StoreKeyStore} and {@see Repository\PdoKeyStore}.
 *
 * Published: every `active` or `next` row, plus every `retired` row whose
 * retired_at is within the grace window (max token TTL + leeway), so tokens signed
 * just before a rotation keep verifying until they expire.
 *
 * The configured signing key may sign (and is always published) when:
 *   - no key rows exist at all (bootstrap / legacy deployments), or
 *   - its row is `active` or `next`.
 * If its row is `retired`, or the rows exist but none is for it (deleted, e.g. as
 * compromised), it may NOT sign: the issuer refuses to mint tokens nobody should
 * trust, instead of silently re-publishing a key the admin withdrew.
 */
final class KeyPublication
{
    private Jwks $jwks;
    private bool $signingAllowed;
    private string $reason = '';

    /**
     * @param array<int,array<string,mixed>> $rows each: kid, public_jwk(string), status, retired_at(int|null)
     */
    public function __construct(array $rows, KeyPair $signing, int $now, int $retiredGrace)
    {
        $keys = [];
        $signingRow = null;
        foreach ($rows as $row) {
            $kid = (string) ($row['kid'] ?? '');
            $status = (string) ($row['status'] ?? '');
            if ($kid === $signing->kid()) {
                $signingRow = $status;
            }
            $retiredAt = isset($row['retired_at']) ? (int) $row['retired_at'] : null;
            $published = $status === 'active' || $status === 'next'
                || ($status === 'retired' && $retiredAt !== null && $retiredAt + $retiredGrace > $now);
            if (!$published || $kid === $signing->kid()) {
                continue;
            }
            $key = self::parse((string) ($row['public_jwk'] ?? ''), $kid);
            if ($key !== null) {
                $keys[] = $key;
            }
        }

        if ($rows === [] || $signingRow === 'active' || $signingRow === 'next') {
            $this->signingAllowed = true;
            array_unshift($keys, $signing);
        } else {
            $this->signingAllowed = false;
            $this->reason = $signingRow === null
                ? "Signing key '{$signing->kid()}' is not in the key store (deleted?); refusing to sign."
                : "Signing key '{$signing->kid()}' is {$signingRow}; deploy the new key (AUTH_SIGNING_KEY/KID).";
            // A retired signing key stays published for its grace window, like any retired key.
            if ($signingRow === 'retired') {
                foreach ($rows as $row) {
                    $retiredAt = isset($row['retired_at']) ? (int) $row['retired_at'] : null;
                    if ((string) $row['kid'] === $signing->kid() && $retiredAt !== null && $retiredAt + $retiredGrace > $now) {
                        $keys[] = $signing;
                    }
                }
            }
        }

        $this->jwks = new Jwks($keys);
    }

    public function jwks(): Jwks
    {
        return $this->jwks;
    }

    public function signingAllowed(): bool
    {
        return $this->signingAllowed;
    }

    /** Why signing is refused (empty when it is allowed). */
    public function reason(): string
    {
        return $this->reason;
    }

    /** One bad row must not sink the whole set (AS-15): skip it. */
    private static function parse(string $jwkJson, string $kid): ?KeyPair
    {
        $jwk = json_decode($jwkJson, true);
        if (!is_array($jwk)) {
            return null;
        }
        $jwk['kid'] = $kid;
        try {
            return Jwks::fromJson(json_encode(['keys' => [$jwk]]))->get($kid);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
