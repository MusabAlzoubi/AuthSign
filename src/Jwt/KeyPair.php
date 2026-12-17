<?php

declare(strict_types=1);

namespace AuthSign\Jwt;

use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Support\Base64Url;

/**
 * A P-256 (prime256v1) key pair for ES256, identified by a `kid`.
 *
 * Holds the public part always, and the private part when this process may sign
 * (the issuer). A guard only ever loads the public part, from JWKS or a PEM.
 */
final class KeyPair
{
    private string $kid;

    /** @var resource|\OpenSSLAsymmetricKey */
    private $publicKey;

    /** @var resource|\OpenSSLAsymmetricKey|null */
    private $privateKey;

    /**
     * @param resource|\OpenSSLAsymmetricKey $publicKey
     * @param resource|\OpenSSLAsymmetricKey|null $privateKey
     */
    private function __construct(string $kid, $publicKey, $privateKey)
    {
        $this->kid = $kid;
        $this->publicKey = $publicKey;
        $this->privateKey = $privateKey;
    }

    /** Create a brand-new signing key pair. */
    public static function generate(?string $kid = null): self
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($resource === false) {
            throw new JwtException('Could not generate an EC key pair.');
        }

        $privatePem = '';
        openssl_pkey_export($resource, $privatePem);

        return self::fromPrivatePem($privatePem, $kid);
    }

    public static function fromPrivatePem(string $privatePem, ?string $kid = null): self
    {
        $private = openssl_pkey_get_private($privatePem);
        if ($private === false) {
            throw new JwtException('Invalid EC private key PEM.');
        }
        $details = openssl_pkey_get_details($private);
        self::assertP256($details);

        $public = openssl_pkey_get_public($details['key']);
        if ($public === false) {
            throw new JwtException('Could not derive the public key.');
        }

        return new self($kid ?? self::thumbprint($details), $public, $private);
    }

    public static function fromPublicPem(string $publicPem, ?string $kid = null): self
    {
        $public = openssl_pkey_get_public($publicPem);
        if ($public === false) {
            throw new JwtException('Invalid EC public key PEM.');
        }
        $details = openssl_pkey_get_details($public);
        self::assertP256($details);

        return new self($kid ?? self::thumbprint($details), $public, null);
    }

    /**
     * Build a public-only key from JWK EC coordinates (what a guard gets from JWKS).
     */
    public static function fromCoordinates(string $x, string $y, ?string $kid = null): self
    {
        return self::fromPublicPem(self::coordinatesToPem($x, $y), $kid);
    }

    public function kid(): string
    {
        return $this->kid;
    }

    /** @return resource|\OpenSSLAsymmetricKey */
    public function publicKey()
    {
        return $this->publicKey;
    }

    public function canSign(): bool
    {
        return $this->privateKey !== null;
    }

    /** @return resource|\OpenSSLAsymmetricKey */
    public function privateKey()
    {
        if ($this->privateKey === null) {
            throw new JwtException('This key pair has no private key and cannot sign.');
        }

        return $this->privateKey;
    }

    public function publicPem(): string
    {
        $details = openssl_pkey_get_details($this->publicKey);

        return $details['key'];
    }

    /**
     * Export the private key as PEM. For key provisioning only: the result is a
     * secret — show it once to put in the issuer's env/secret store, never log or
     * persist it in the database.
     *
     * @throws JwtException when this key pair has no private part.
     */
    public function privatePem(): string
    {
        if ($this->privateKey === null) {
            throw new JwtException('This key pair has no private key to export.');
        }

        $pem = '';
        if (!openssl_pkey_export($this->privateKey, $pem)) {
            throw new JwtException('Could not export the private key.');
        }

        return $pem;
    }

    /**
     * The public JWK for this key, for a JWKS document.
     *
     * @return array<string,string>
     */
    public function toPublicJwk(): array
    {
        $details = openssl_pkey_get_details($this->publicKey);
        self::assertP256($details);

        return [
            'kty' => 'EC',
            'crv' => 'P-256',
            'use' => 'sig',
            'alg' => 'ES256',
            'kid' => $this->kid,
            'x' => Base64Url::encode(self::pad($details['ec']['x'])),
            'y' => Base64Url::encode(self::pad($details['ec']['y'])),
        ];
    }

    /** Rebuild a P-256 SPKI public-key PEM from raw x/y coordinates. */
    private static function coordinatesToPem(string $x, string $y): string
    {
        // Fixed DER prefix for an id-ecPublicKey SPKI over prime256v1, up to the
        // uncompressed-point marker (0x04). Followed by X(32) || Y(32).
        $spkiPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004');
        $der = $spkiPrefix . self::pad($x) . self::pad($y);

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /** Left-pad (or validate) a coordinate to exactly 32 bytes. */
    private static function pad(string $coordinate): string
    {
        $coordinate = ltrim($coordinate, "\x00");
        if (strlen($coordinate) > 32) {
            throw new JwtException('EC coordinate larger than the P-256 field.');
        }

        return str_pad($coordinate, 32, "\x00", STR_PAD_LEFT);
    }

    /** RFC 7638 JWK thumbprint, used as a stable default kid. */
    private static function thumbprint(array $details): string
    {
        $json = sprintf(
            '{"crv":"P-256","kty":"EC","x":"%s","y":"%s"}',
            Base64Url::encode(self::pad($details['ec']['x'])),
            Base64Url::encode(self::pad($details['ec']['y']))
        );

        return Base64Url::encode(hash('sha256', $json, true));
    }

    private static function assertP256(array $details): void
    {
        if (
            ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC
            || ($details['ec']['curve_name'] ?? null) !== 'prime256v1'
        ) {
            throw new JwtException('Only P-256 (prime256v1) EC keys are supported.');
        }
    }
}
