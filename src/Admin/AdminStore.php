<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\Client;

/**
 * The write + read surface the admin panel needs: clients, their secrets, signing
 * keys, the audit log and admin accounts. Kept separate from the read-only
 * {@see \AuthSign\Issuer\ClientRepository} the token endpoint uses, so the hot path
 * stays minimal. Backed in memory (tests), by a JSON file (local/pilot) or by PDO
 * (production).
 */
interface AdminStore
{
    // ---- clients -----------------------------------------------------------

    /**
     * @return array<int,array<string,mixed>> one row per client with keys:
     *   id, name, owner, enabled(bool), scopes(string[]), token_ttl(int),
     *   revoked_before(int|null), secret_count(int)
     */
    public function listClients(): array;

    public function getClient(string $id): ?Client;

    public function clientExists(string $id): bool;

    /** @param string[] $allowedScopes */
    public function upsertClient(
        string $id,
        string $name,
        ?string $owner,
        array $allowedScopes,
        int $tokenTtl,
        bool $enabled
    ): void;

    public function setClientEnabled(string $id, bool $enabled): void;

    public function setRevokedBefore(string $id, ?int $timestamp): void;

    public function deleteClient(string $id): void;

    // ---- secrets -----------------------------------------------------------

    public function addSecret(string $clientId, string $sha256, ?string $label, ?int $expiresAt): string;

    /**
     * @return array<int,array<string,mixed>> each: id, label, expires_at(int|null), created_at(int)
     */
    public function listSecrets(string $clientId): array;

    public function deleteSecret(string $clientId, string $secretId): void;

    /** Set a secret's expiry (unix time); the issuer stops accepting it after that. */
    public function expireSecret(string $clientId, string $secretId, int $expiresAt): void;

    // ---- signing keys ------------------------------------------------------

    /**
     * @return array<int,array<string,mixed>> each: kid, status, created_at(int), public_jwk(string),
     *   retired_at(int|null — set by setKeyStatus(…, 'retired'), cleared by any other status)
     */
    public function listKeys(): array;

    public function addKey(string $kid, string $publicJwkJson, string $status): void;

    public function setKeyStatus(string $kid, string $status): void;

    public function deleteKey(string $kid): void;

    // ---- audit -------------------------------------------------------------

    public function audit(string $event, ?string $actor, ?string $clientId, ?string $reason): void;

    /** @return array<int,array<string,mixed>> newest first: event, actor, client_id, reason, at(int) */
    public function recentAudit(int $limit): array;

    // ---- admin accounts ----------------------------------------------------

    public function findAdmin(string $username): ?AdminAccount;

    public function upsertAdmin(string $username, string $passwordHash, bool $enabled): void;
}
