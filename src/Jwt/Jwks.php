<?php

declare(strict_types=1);

namespace AuthSign\Jwt;

use AuthSign\Jwt\Exception\InvalidTokenException;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Support\Base64Url;

/**
 * A JSON Web Key Set: the public keys a resource server trusts, keyed by `kid`.
 *
 * The issuer builds one from its signing keys and serves it at
 * /.well-known/jwks.json; a guard parses that document and looks keys up by kid.
 */
final class Jwks
{
    /** @var array<string,KeyPair> */
    private array $keys = [];

    /**
     * @param KeyPair[] $keys
     */
    public function __construct(array $keys = [])
    {
        foreach ($keys as $key) {
            $this->keys[$key->kid()] = $key;
        }
    }

    public function get(string $kid): ?KeyPair
    {
        return $this->keys[$kid] ?? null;
    }

    public function has(string $kid): bool
    {
        return isset($this->keys[$kid]);
    }

    /** @return string[] */
    public function kids(): array
    {
        return array_keys($this->keys);
    }

    /** The JWKS document (public keys only). */
    public function toArray(): array
    {
        $jwks = [];
        foreach ($this->keys as $key) {
            $jwks[] = $key->toPublicJwk();
        }

        return ['keys' => $jwks];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Parse a JWKS JSON document into public keys. Unknown key types and curves
     * are skipped, so one bad entry does not sink the whole set.
     *
     * @throws JwtException when the document itself is not valid JSON.
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
            throw new JwtException('Invalid JWKS document.');
        }

        $keys = [];
        foreach ($data['keys'] as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }
            if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
                continue;
            }
            if (($jwk['alg'] ?? 'ES256') !== 'ES256' || ($jwk['use'] ?? 'sig') !== 'sig') {
                continue;
            }
            if (!isset($jwk['x'], $jwk['y'])) {
                continue;
            }

            $kid = isset($jwk['kid']) ? (string) $jwk['kid'] : null;
            $keys[] = KeyPair::fromCoordinates(
                Base64Url::decode((string) $jwk['x']),
                Base64Url::decode((string) $jwk['y']),
                $kid
            );
        }

        if ($keys === []) {
            throw new InvalidTokenException('JWKS contains no usable P-256 keys.');
        }

        return new self($keys);
    }
}
