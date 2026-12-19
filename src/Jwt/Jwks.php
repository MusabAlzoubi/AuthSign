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
     * Keys read from a JWKS document but not yet turned into openssl keys:
     * kid => [x, y]. Building a public key costs ~0.5 ms each (PERF-01), so only
     * the key a token actually names is built, on first use.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private array $pending = [];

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
        if (isset($this->keys[$kid])) {
            return $this->keys[$kid];
        }
        if (!isset($this->pending[$kid])) {
            return null;
        }

        [$x, $y] = $this->pending[$kid];
        unset($this->pending[$kid]);
        try {
            // openssl rejects a point that is not on the curve: that key is simply unusable.
            return $this->keys[$kid] = KeyPair::fromCoordinates($x, $y, $kid);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function has(string $kid): bool
    {
        return isset($this->keys[$kid]) || isset($this->pending[$kid]);
    }

    /** @return string[] */
    public function kids(): array
    {
        return array_merge(array_keys($this->keys), array_keys($this->pending));
    }

    /** The JWKS document (public keys only). */
    public function toArray(): array
    {
        foreach (array_keys($this->pending) as $kid) {
            $this->get((string) $kid);
        }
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
     * Parse a JWKS JSON document into public keys. Unknown key types and curves,
     * malformed coordinates and repeated kids are skipped, so one bad entry does
     * not sink the whole set (AS-15). Keys with a kid are built lazily on first use;
     * one whose point turns out not to be on the curve is then treated as unknown.
     *
     * @throws JwtException when the document itself is not valid JSON.
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
            throw new JwtException('Invalid JWKS document.');
        }

        $set = new self();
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
            if (!isset($jwk['x'], $jwk['y']) || !is_string($jwk['x']) || !is_string($jwk['y'])) {
                continue;
            }

            try {
                $x = Base64Url::decode($jwk['x']);
                $y = Base64Url::decode($jwk['y']);
            } catch (JwtException $e) {
                continue;
            }
            if (strlen(ltrim($x, "\x00")) > 32 || strlen(ltrim($y, "\x00")) > 32) {
                continue;
            }

            if (isset($jwk['kid']) && is_string($jwk['kid']) && $jwk['kid'] !== '') {
                if ($set->has($jwk['kid'])) {
                    continue; // duplicate kid: keep the first, never silently replace it
                }
                $set->pending[$jwk['kid']] = [$x, $y];
                continue;
            }

            // No kid: the thumbprint (the default kid) needs the parsed key.
            try {
                $key = KeyPair::fromCoordinates($x, $y, null);
            } catch (\Throwable $e) {
                continue;
            }
            if (!$set->has($key->kid())) {
                $set->keys[$key->kid()] = $key;
            }
        }

        if ($set->keys === [] && $set->pending === []) {
            throw new InvalidTokenException('JWKS contains no usable P-256 keys.');
        }

        return $set;
    }
}
