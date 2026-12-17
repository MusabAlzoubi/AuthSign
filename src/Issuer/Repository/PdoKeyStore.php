<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\KeyStore;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use PDO;

/**
 * KeyStore backed by the database for public keys (JWKS), with the active private
 * signing key supplied out-of-band (environment/secret), never stored in the DB.
 */
final class PdoKeyStore implements KeyStore
{
    private PDO $pdo;
    private KeyPair $signing;

    public function __construct(PDO $pdo, string $signingPrivatePem, string $signingKid)
    {
        $this->pdo = $pdo;
        $this->signing = KeyPair::fromPrivatePem($signingPrivatePem, $signingKid);
    }

    public function signingKey(): KeyPair
    {
        return $this->signing;
    }

    public function jwks(): Jwks
    {
        $stmt = $this->pdo->query(
            "SELECT public_jwk FROM signing_keys WHERE status IN ('active','next')"
        );
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $jwkJson) {
            $keys[] = json_decode((string) $jwkJson, true);
        }

        // If the DB has no rows yet, at least publish the active signing key.
        if ($keys === []) {
            return new Jwks([$this->signing]);
        }

        return Jwks::fromJson(json_encode(['keys' => $keys]));
    }
}
