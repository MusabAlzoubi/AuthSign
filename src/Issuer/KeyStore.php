<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;

/**
 * The issuer's signing keys: the one active key used to sign new tokens, plus the
 * public keys to publish (active + the next key during rotation).
 */
interface KeyStore
{
    /** The current signing key (must be able to sign). */
    public function signingKey(): KeyPair;

    /** Public keys to publish as JWKS (active, and the next key before cut-over). */
    public function jwks(): Jwks;
}
