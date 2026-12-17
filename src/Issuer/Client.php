<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * A registered client application (read model for the token endpoint).
 */
final class Client
{
    private string $id;
    /** @var string[] */
    private array $allowedScopes;
    private int $tokenTtl;
    private bool $enabled;
    private ?int $revokedBefore;

    /** @param string[] $allowedScopes */
    public function __construct(
        string $id,
        array $allowedScopes,
        int $tokenTtl,
        bool $enabled = true,
        ?int $revokedBefore = null
    ) {
        $this->id = $id;
        $this->allowedScopes = array_values($allowedScopes);
        $this->tokenTtl = $tokenTtl;
        $this->enabled = $enabled;
        $this->revokedBefore = $revokedBefore;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** @return string[] */
    public function allowedScopes(): array
    {
        return $this->allowedScopes;
    }

    public function tokenTtl(): int
    {
        return $this->tokenTtl;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function revokedBefore(): ?int
    {
        return $this->revokedBefore;
    }
}
