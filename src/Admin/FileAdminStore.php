<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\Client;
use AuthSign\Issuer\ClientRepository;
use AuthSign\Support\Clock;
use AuthSign\Support\SecurePath;

/**
 * JSON-file-backed AdminStore + ClientRepository for a local or small single-node
 * setup with no database (and for the runnable pilot). It wraps an
 * {@see ArrayAdminStore}, loading the file on construction and writing it back
 * (atomically) after every change. Reads are served from memory.
 *
 * Not built for high concurrency: use {@see PdoAdminStore} in production.
 */
final class FileAdminStore implements AdminStore, AdminRoles, AdminDirectory, ClientRepository
{
    private ArrayAdminStore $inner;
    private string $path;

    /**
     * @throws \RuntimeException when the file or its directory is not owned by this
     *         user or is writable by others (it could have been planted) (SEC-14)
     */
    public function __construct(string $path, ?Clock $clock = null)
    {
        $this->path = $path;
        $this->inner = new ArrayAdminStore($clock);
        SecurePath::directory(dirname($path));
        SecurePath::file($path);

        $raw = @file_get_contents($path);
        if ($raw !== false && $raw !== '') {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $this->inner->import($data);
            }
        }
    }

    /**
     * Write the snapshot atomically. A failed write THROWS: a change (e.g. a
     * revocation) must never be reported as done when it was not saved (SEC-14).
     */
    private function persist(): void
    {
        $tmp = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($this->inner->export(), JSON_PRETTY_PRINT), LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException('Admin store: could not write ' . $this->path);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new \RuntimeException('Admin store: could not replace ' . $this->path);
        }
    }

    // ---- reads (delegate) --------------------------------------------------

    public function find(string $clientId): ?Client
    {
        return $this->inner->find($clientId);
    }

    public function activeSecretHashes(string $clientId): array
    {
        return $this->inner->activeSecretHashes($clientId);
    }

    public function revocations(): array
    {
        return $this->inner->revocations();
    }

    public function listClients(): array
    {
        return $this->inner->listClients();
    }

    public function getClient(string $id): ?Client
    {
        return $this->inner->getClient($id);
    }

    public function clientExists(string $id): bool
    {
        return $this->inner->clientExists($id);
    }

    public function listSecrets(string $clientId): array
    {
        return $this->inner->listSecrets($clientId);
    }

    public function listKeys(): array
    {
        return $this->inner->listKeys();
    }

    public function recentAudit(int $limit): array
    {
        return $this->inner->recentAudit($limit);
    }

    public function findAdmin(string $username): ?AdminAccount
    {
        return $this->inner->findAdmin($username);
    }

    // ---- writes (delegate, then persist) -----------------------------------

    public function upsertClient(string $id, string $name, ?string $owner, array $allowedScopes, int $tokenTtl, bool $enabled): void
    {
        $this->inner->upsertClient($id, $name, $owner, $allowedScopes, $tokenTtl, $enabled);
        $this->persist();
    }

    public function setClientEnabled(string $id, bool $enabled): void
    {
        $this->inner->setClientEnabled($id, $enabled);
        $this->persist();
    }

    public function setRevokedBefore(string $id, ?int $timestamp): void
    {
        $this->inner->setRevokedBefore($id, $timestamp);
        $this->persist();
    }

    public function deleteClient(string $id): void
    {
        $this->inner->deleteClient($id);
        $this->persist();
    }

    public function addSecret(string $clientId, string $sha256, ?string $label, ?int $expiresAt): string
    {
        $id = $this->inner->addSecret($clientId, $sha256, $label, $expiresAt);
        $this->persist();

        return $id;
    }

    public function deleteSecret(string $clientId, string $secretId): void
    {
        $this->inner->deleteSecret($clientId, $secretId);
        $this->persist();
    }

    public function expireSecret(string $clientId, string $secretId, int $expiresAt): void
    {
        $this->inner->expireSecret($clientId, $secretId, $expiresAt);
        $this->persist();
    }

    public function addKey(string $kid, string $publicJwkJson, string $status): void
    {
        $this->inner->addKey($kid, $publicJwkJson, $status);
        $this->persist();
    }

    public function setKeyStatus(string $kid, string $status): void
    {
        $this->inner->setKeyStatus($kid, $status);
        $this->persist();
    }

    public function deleteKey(string $kid): void
    {
        $this->inner->deleteKey($kid);
        $this->persist();
    }

    public function audit(string $event, ?string $actor, ?string $clientId, ?string $reason): void
    {
        $this->inner->audit($event, $actor, $clientId, $reason);
        $this->persist();
    }

    public function upsertAdmin(string $username, string $passwordHash, bool $enabled): void
    {
        $this->inner->upsertAdmin($username, $passwordHash, $enabled);
        $this->persist();
    }

    public function roleOf(string $username): string
    {
        return $this->inner->roleOf($username);
    }

    public function setRole(string $username, string $role): void
    {
        $this->inner->setRole($username, $role);
        $this->persist();
    }

    public function listAdmins(): array
    {
        return $this->inner->listAdmins();
    }

    public function recordLogin(string $username, int $at): void
    {
        $this->inner->recordLogin($username, $at);
        $this->persist();
    }
}
