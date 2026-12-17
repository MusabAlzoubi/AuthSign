<?php

declare(strict_types=1);

namespace AuthSign\Jwt;

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Support\Base64Url;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Mints signed ES256 access tokens in the RFC 9068 "at+jwt" profile.
 *
 * Used by the issuer. The signing key must be a KeyPair that can sign.
 */
final class TokenBuilder
{
    private KeyPair $signingKey;
    private Clock $clock;

    public function __construct(KeyPair $signingKey, ?Clock $clock = null)
    {
        if (!$signingKey->canSign()) {
            throw new JwtException('TokenBuilder needs a key pair with a private key.');
        }
        $this->signingKey = $signingKey;
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param string          $issuer   e.g. https://auth.hakeem.internal
     * @param string          $audience the resource server, e.g. hakeem-api
     * @param string          $clientId the application the token is for
     * @param string          $scope    space-delimited granted scopes
     * @param int             $ttl      lifetime in seconds
     * @param array<string,mixed> $extra additional claims (merged first, never overriding the standard set)
     */
    public function issue(
        string $issuer,
        string $audience,
        string $clientId,
        string $scope,
        int $ttl,
        array $extra = []
    ): string {
        if ($ttl <= 0) {
            throw new JwtException('Token TTL must be positive.');
        }

        $now = $this->clock->now();
        $claims = array_merge($extra, [
            'iss' => $issuer,
            'aud' => $audience,
            'sub' => $clientId,
            'client_id' => $clientId,
            'scope' => trim($scope),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => self::generateJti(),
        ]);

        $header = [
            'alg' => Es256::ALG,
            'typ' => 'at+jwt',
            'kid' => $this->signingKey->kid(),
        ];

        $signingInput = Base64Url::encode(self::json($header))
            . '.' . Base64Url::encode(self::json($claims));

        $signature = Es256::sign($signingInput, $this->signingKey->privateKey());

        return $signingInput . '.' . Base64Url::encode($signature);
    }

    private static function json(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new JwtException('Could not encode token claims.');
        }

        return $json;
    }

    /** A 128-bit random id, base64url-encoded, unique per token. */
    private static function generateJti(): string
    {
        return Base64Url::encode(random_bytes(16));
    }
}
