<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;

/**
 * KeyStore backed by in-memory key pairs. The first key is the signing key; all
 * given keys are published in the JWKS (so a "next" key can be trusted before
 * the issuer starts signing with it).
 */
final class ArrayKeyStore implements KeyStore
{
    private KeyPair $signing;
    private Jwks $jwks;

    /** @param KeyPair[] $publishKeys additional public keys (e.g. the next key) */
    public function __construct(KeyPair $signingKey, array $publishKeys = [])
    {
        $this->signing = $signingKey;
        $this->jwks = new Jwks(array_merge([$signingKey], $publishKeys));
    }

    public function signingKey(): KeyPair
    {
        return $this->signing;
    }

    public function jwks(): Jwks
    {
        return $this->jwks;
    }
}
