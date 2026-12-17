<?php

declare(strict_types=1);

namespace AuthSign\Jwt;

use AuthSign\Scope\Scope;

/**
 * Read-only access to a verified token's claims.
 */
final class Claims
{
    /** @var array<string,mixed> */
    private array $claims;

    /** @param array<string,mixed> $claims */
    public function __construct(array $claims)
    {
        $this->claims = $claims;
    }

    /** @return mixed */
    public function get(string $name, $default = null)
    {
        return $this->claims[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->claims);
    }

    public function issuer(): ?string
    {
        return isset($this->claims['iss']) ? (string) $this->claims['iss'] : null;
    }

    public function subject(): ?string
    {
        return isset($this->claims['sub']) ? (string) $this->claims['sub'] : null;
    }

    public function clientId(): ?string
    {
        return isset($this->claims['client_id']) ? (string) $this->claims['client_id'] : null;
    }

    public function jwtId(): ?string
    {
        return isset($this->claims['jti']) ? (string) $this->claims['jti'] : null;
    }

    public function issuedAt(): ?int
    {
        return isset($this->claims['iat']) ? (int) $this->claims['iat'] : null;
    }

    public function expiresAt(): ?int
    {
        return isset($this->claims['exp']) ? (int) $this->claims['exp'] : null;
    }

    /** @return string[] */
    public function audiences(): array
    {
        $aud = $this->claims['aud'] ?? [];

        return is_array($aud) ? array_map('strval', $aud) : [(string) $aud];
    }

    public function scope(): Scope
    {
        return Scope::fromString(isset($this->claims['scope']) ? (string) $this->claims['scope'] : '');
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->claims;
    }
}
