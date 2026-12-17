<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * Client secrets. A secret is 32 random bytes shown to the client once; the issuer
 * stores only its SHA-256. Because the secret is high-entropy and never
 * user-chosen, a fast hash (SHA-256) is appropriate here — not bcrypt.
 */
final class Secret
{
    /** Generate a new client secret (base64url, 256 bits of entropy). */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Constant-time check of a presented secret against any of the stored hashes
     * (two may be active during rotation).
     *
     * @param string[] $storedHashes
     */
    public static function verify(string $secret, array $storedHashes): bool
    {
        $candidate = self::hash($secret);
        $ok = false;
        foreach ($storedHashes as $stored) {
            // Compare every entry (no early return) to keep timing uniform.
            if (hash_equals((string) $stored, $candidate)) {
                $ok = true;
            }
        }

        return $ok;
    }
}
