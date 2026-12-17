<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\KeyStore;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;

/**
 * A KeyStore whose published JWKS comes from the admin-managed key list (every key
 * with status active or next), while the active private signing key is supplied
 * out-of-band (env/secret) and never read from storage — mirrors
 * {@see \AuthSign\Issuer\Repository\PdoKeyStore} for the file/array backends.
 */
final class StoreKeyStore implements KeyStore
{
    private AdminStore $store;
    private KeyPair $signing;

    public function __construct(AdminStore $store, string $signingPrivatePem, string $signingKid)
    {
        $this->store = $store;
        $this->signing = KeyPair::fromPrivatePem($signingPrivatePem, $signingKid);
    }

    public function signingKey(): KeyPair
    {
        return $this->signing;
    }

    public function jwks(): Jwks
    {
        $keys = [];
        foreach ($this->store->listKeys() as $row) {
            if ($row['status'] === 'active' || $row['status'] === 'next') {
                $jwk = json_decode((string) $row['public_jwk'], true);
                if (is_array($jwk)) {
                    $keys[] = $jwk;
                }
            }
        }

        if ($keys === []) {
            return new Jwks([$this->signing]);
        }

        return Jwks::fromJson(json_encode(['keys' => $keys]));
    }
}
