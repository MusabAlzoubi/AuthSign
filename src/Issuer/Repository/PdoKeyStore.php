<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\KeyPublication;
use AuthSign\Issuer\KeyStore;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;
use PDO;

/**
 * KeyStore backed by the database for public keys (JWKS), with the active private
 * signing key supplied out-of-band (environment/secret), never stored in the DB.
 * Publication rules: {@see KeyPublication}. Needs migration m261220_000003_authsign_key_retired_at.
 */
final class PdoKeyStore implements KeyStore
{
    private PDO $pdo;
    private KeyPair $signing;
    private int $retiredGrace;
    private Clock $clock;
    private ?KeyPublication $publication = null;

    /**
     * @param int $retiredGrace how long a retired key stays published: at least
     *        AUTH_MAX_TTL plus clock leeway (default 3600 + 60)
     */
    public function __construct(
        PDO $pdo,
        string $signingPrivatePem,
        string $signingKid,
        int $retiredGrace = 3660,
        ?Clock $clock = null
    ) {
        $this->pdo = $pdo;
        $this->signing = KeyPair::fromPrivatePem($signingPrivatePem, $signingKid);
        $this->retiredGrace = $retiredGrace;
        $this->clock = $clock ?? new SystemClock();
    }

    /** @throws JwtException when the database has withdrawn the configured signing key */
    public function signingKey(): KeyPair
    {
        $publication = $this->publication();
        if (!$publication->signingAllowed()) {
            throw new JwtException($publication->reason());
        }

        return $this->signing;
    }

    public function jwks(): Jwks
    {
        return $this->publication()->jwks();
    }

    /** Loaded once per instance (one request). */
    private function publication(): KeyPublication
    {
        if ($this->publication === null) {
            $rows = $this->pdo->query('SELECT kid, public_jwk, status, retired_at FROM signing_keys')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $this->publication = new KeyPublication($rows, $this->signing, $this->clock->now(), $this->retiredGrace);
        }

        return $this->publication;
    }
}
