<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\KeyPublication;
use AuthSign\Issuer\KeyStore;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * A KeyStore whose published JWKS comes from the admin-managed key list, while the
 * private signing key is supplied out-of-band (env/secret) and never read from
 * storage — mirrors {@see \AuthSign\Issuer\Repository\PdoKeyStore} for the
 * file/array backends. Publication rules: {@see KeyPublication}.
 */
final class StoreKeyStore implements KeyStore
{
    private AdminStore $store;
    private KeyPair $signing;
    private int $retiredGrace;
    private Clock $clock;

    /**
     * @param int $retiredGrace how long a retired key stays published: at least the
     *        issuer's max token TTL plus clock leeway (default 3600 + 60)
     */
    public function __construct(
        AdminStore $store,
        string $signingPrivatePem,
        string $signingKid,
        int $retiredGrace = 3660,
        ?Clock $clock = null
    ) {
        $this->store = $store;
        $this->signing = KeyPair::fromPrivatePem($signingPrivatePem, $signingKid);
        $this->retiredGrace = $retiredGrace;
        $this->clock = $clock ?? new SystemClock();
    }

    /** @throws JwtException when the store has withdrawn the configured signing key */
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

    private function publication(): KeyPublication
    {
        return new KeyPublication($this->store->listKeys(), $this->signing, $this->clock->now(), $this->retiredGrace);
    }
}
