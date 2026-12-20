<?php

declare(strict_types=1);

namespace AuthSign\Guard;

use AuthSign\Jwt\Claims;

/**
 * The outcome of a guard check: either allow (with the verified claims) or deny
 * with an HTTP status and an RFC 6750 error code for the WWW-Authenticate header.
 */
final class GuardResult
{
    private bool $allowed;
    private int $status;
    private ?string $error;
    private ?string $description;
    private ?Claims $claims;
    /** Machine reason for a denial (missing_token, token_expired, …); '' when allowed. */
    private string $reason = '';
    private ?string $requiredScope = null;

    private function __construct(bool $allowed, int $status, ?string $error, ?string $description, ?Claims $claims)
    {
        $this->allowed = $allowed;
        $this->status = $status;
        $this->error = $error;
        $this->description = $description;
        $this->claims = $claims;
    }

    public static function allow(?Claims $claims = null): self
    {
        return new self(true, 200, null, null, $claims);
    }

    public static function deny(int $status, string $error, string $description): self
    {
        return new self(false, $status, $error, $description, null);
    }

    /**
     * The same denial with its machine reason, and (only for a token that VERIFIED) its
     * claims and the scope the route needed. Used for deny reporting; the HTTP answer
     * (status, error, description) is unchanged.
     */
    public function withReason(string $reason, ?Claims $verifiedClaims = null, ?string $requiredScope = null): self
    {
        $copy = clone $this;
        $copy->reason = $reason;
        if (!$copy->allowed) {
            $copy->claims = $verifiedClaims;
        }
        $copy->requiredScope = $requiredScope;

        return $copy;
    }

    public function reason(): string
    {
        return $this->reason !== '' ? $this->reason : (string) $this->error;
    }

    public function requiredScope(): ?string
    {
        return $this->requiredScope;
    }

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function claims(): ?Claims
    {
        return $this->claims;
    }

    /** The value for a WWW-Authenticate response header, or null when allowed. */
    public function wwwAuthenticate(): ?string
    {
        if ($this->allowed || $this->error === null) {
            return null;
        }

        return sprintf('Bearer error="%s", error_description="%s"', $this->error, (string) $this->description);
    }

    /** A uniform JSON error body (RFC 6750 style). @return array<string,string> */
    public function toErrorBody(): array
    {
        return ['error' => (string) $this->error, 'error_description' => (string) $this->description];
    }
}
