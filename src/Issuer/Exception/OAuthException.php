<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Exception;

use RuntimeException;

/**
 * An OAuth2 token-endpoint error (RFC 6749 §5.2): carries the error code and the
 * HTTP status the endpoint should return. The message is the human description.
 */
class OAuthException extends RuntimeException
{
    private string $error;
    private int $status;

    public function __construct(string $error, string $description, int $status)
    {
        parent::__construct($description);
        $this->error = $error;
        $this->status = $status;
    }

    public static function invalidRequest(string $description): self
    {
        return new self('invalid_request', $description, 400);
    }

    public static function invalidClient(string $description = 'Client authentication failed.'): self
    {
        return new self('invalid_client', $description, 401);
    }

    public static function invalidScope(string $description = 'The requested scope is invalid.'): self
    {
        return new self('invalid_scope', $description, 400);
    }

    public static function unsupportedGrantType(string $description = 'Unsupported grant_type.'): self
    {
        return new self('unsupported_grant_type', $description, 400);
    }

    public static function tooManyRequests(string $description = 'Too many requests; slow down.'): self
    {
        return new self('temporarily_unavailable', $description, 429);
    }

    public function error(): string
    {
        return $this->error;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string,string> */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
