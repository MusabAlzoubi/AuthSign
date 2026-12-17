<?php

declare(strict_types=1);

namespace AuthSign\Admin;

/**
 * An administrator who can sign in to the admin panel. The password is held only
 * as a password_hash() digest (bcrypt/argon); the plaintext is never stored.
 */
final class AdminAccount
{
    private string $username;
    private string $passwordHash;
    private bool $enabled;

    public function __construct(string $username, string $passwordHash, bool $enabled = true)
    {
        $this->username = $username;
        $this->passwordHash = $passwordHash;
        $this->enabled = $enabled;
    }

    public function username(): string
    {
        return $this->username;
    }

    public function passwordHash(): string
    {
        return $this->passwordHash;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** Constant-time password check via password_verify(). */
    public function verify(string $password): bool
    {
        return $this->enabled && $password !== '' && password_verify($password, $this->passwordHash);
    }
}
