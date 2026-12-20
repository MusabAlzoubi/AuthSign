<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\Client;
use AuthSign\Issuer\ClientRepository;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * In-memory AdminStore that also serves as the token endpoint's
 * {@see ClientRepository} — so one instance backs both the admin panel and the
 * issuer in tests, demos and the pilot (a single process, no database).
 */
final class ArrayAdminStore implements AdminStore, AdminRoles, AdminDirectory, ClientRepository
{
    /** @var array<string,array<string,mixed>> */
    private array $clients = [];
    /** @var array<string,array<string,array<string,mixed>>> clientId => secretId => row */
    private array $secrets = [];
    /** @var array<string,array<string,mixed>> kid => row */
    private array $keys = [];
    /** @var array<int,array<string,mixed>> */
    private array $audit = [];
    /** @var array<string,AdminAccount> */
    private array $admins = [];
    /** @var array<string,string> username => role (absent = admin) */
    private array $roles = [];
    /** @var array<string,array{created_at:?int,last_login_at:?int}> */
    private array $adminMeta = [];

    private Clock $clock;
    private int $seq = 0;

    public function __construct(?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    // ---- ClientRepository (read side for the issuer) -----------------------

    public function find(string $clientId): ?Client
    {
        return $this->getClient($clientId);
    }

    public function activeSecretHashes(string $clientId): array
    {
        $now = $this->clock->now();
        $hashes = [];
        foreach ($this->secrets[$clientId] ?? [] as $row) {
            if ($row['expires_at'] === null || (int) $row['expires_at'] > $now) {
                $hashes[] = (string) $row['sha256'];
            }
        }

        return $hashes;
    }

    public function revocations(): array
    {
        $map = [];
        foreach ($this->clients as $id => $c) {
            if ($c['revoked_before'] !== null) {
                $map[$id] = (int) $c['revoked_before'];
            }
        }

        return $map;
    }

    // ---- clients -----------------------------------------------------------

    public function listClients(): array
    {
        $out = [];
        foreach ($this->clients as $id => $c) {
            $out[] = [
                'id' => $id,
                'name' => $c['name'],
                'owner' => $c['owner'],
                'enabled' => $c['enabled'],
                'scopes' => $c['scopes'],
                'token_ttl' => $c['token_ttl'],
                'revoked_before' => $c['revoked_before'],
                'secret_count' => count($this->activeSecretHashes($id)),
            ];
        }

        usort($out, static function (array $a, array $b): int {
            return strcmp((string) $a['id'], (string) $b['id']);
        });

        return $out;
    }

    public function getClient(string $id): ?Client
    {
        $c = $this->clients[$id] ?? null;
        if ($c === null) {
            return null;
        }

        return new Client($id, $c['scopes'], (int) $c['token_ttl'], (bool) $c['enabled'], $c['revoked_before']);
    }

    public function clientExists(string $id): bool
    {
        return isset($this->clients[$id]);
    }

    public function upsertClient(
        string $id,
        string $name,
        ?string $owner,
        array $allowedScopes,
        int $tokenTtl,
        bool $enabled
    ): void {
        $existing = $this->clients[$id] ?? null;
        $this->clients[$id] = [
            'name' => $name,
            'owner' => $owner,
            'scopes' => array_values($allowedScopes),
            'token_ttl' => $tokenTtl,
            'enabled' => $enabled,
            'revoked_before' => $existing['revoked_before'] ?? null,
        ];
        if (!isset($this->secrets[$id])) {
            $this->secrets[$id] = [];
        }
    }

    public function setClientEnabled(string $id, bool $enabled): void
    {
        if (isset($this->clients[$id])) {
            $this->clients[$id]['enabled'] = $enabled;
        }
    }

    public function setRevokedBefore(string $id, ?int $timestamp): void
    {
        if (isset($this->clients[$id])) {
            $this->clients[$id]['revoked_before'] = $timestamp;
        }
    }

    public function deleteClient(string $id): void
    {
        unset($this->clients[$id], $this->secrets[$id]);
    }

    // ---- secrets -----------------------------------------------------------

    public function addSecret(string $clientId, string $sha256, ?string $label, ?int $expiresAt): string
    {
        $secretId = 's' . (++$this->seq);
        $this->secrets[$clientId][$secretId] = [
            'id' => $secretId,
            'sha256' => $sha256,
            'label' => $label,
            'expires_at' => $expiresAt,
            'created_at' => $this->clock->now(),
        ];

        return $secretId;
    }

    public function listSecrets(string $clientId): array
    {
        $out = [];
        foreach ($this->secrets[$clientId] ?? [] as $row) {
            $out[] = [
                'id' => $row['id'],
                'label' => $row['label'],
                'expires_at' => $row['expires_at'],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    public function deleteSecret(string $clientId, string $secretId): void
    {
        unset($this->secrets[$clientId][$secretId]);
    }

    public function expireSecret(string $clientId, string $secretId, int $expiresAt): void
    {
        if (isset($this->secrets[$clientId][$secretId])) {
            $this->secrets[$clientId][$secretId]['expires_at'] = $expiresAt;
        }
    }

    // ---- keys --------------------------------------------------------------

    public function listKeys(): array
    {
        $out = [];
        foreach ($this->keys as $row) {
            $row['retired_at'] = $row['retired_at'] ?? null; // rows persisted before retired_at existed
            $out[] = $row;
        }
        usort($out, static function (array $a, array $b): int {
            return (int) $b['created_at'] <=> (int) $a['created_at'];
        });

        return $out;
    }

    public function addKey(string $kid, string $publicJwkJson, string $status): void
    {
        $this->keys[$kid] = [
            'kid' => $kid,
            'public_jwk' => $publicJwkJson,
            'status' => $status,
            'created_at' => $this->clock->now(),
            'retired_at' => $status === 'retired' ? $this->clock->now() : null,
        ];
    }

    public function setKeyStatus(string $kid, string $status): void
    {
        if (isset($this->keys[$kid])) {
            $this->keys[$kid]['status'] = $status;
            $this->keys[$kid]['retired_at'] = $status === 'retired' ? $this->clock->now() : null;
        }
    }

    public function deleteKey(string $kid): void
    {
        unset($this->keys[$kid]);
    }

    // ---- audit -------------------------------------------------------------

    public function audit(string $event, ?string $actor, ?string $clientId, ?string $reason): void
    {
        $this->audit[] = [
            'event' => $event,
            'actor' => $actor,
            'client_id' => $clientId,
            'reason' => $reason,
            'at' => $this->clock->now(),
        ];
    }

    public function recentAudit(int $limit): array
    {
        $rows = array_reverse($this->audit);

        return array_slice($rows, 0, max(0, $limit));
    }

    // ---- admins ------------------------------------------------------------

    public function findAdmin(string $username): ?AdminAccount
    {
        return $this->admins[$username] ?? null;
    }

    public function upsertAdmin(string $username, string $passwordHash, bool $enabled): void
    {
        if (!isset($this->admins[$username])) {
            $this->adminMeta[$username] = ['created_at' => $this->clock->now(), 'last_login_at' => null];
        }
        $this->admins[$username] = new AdminAccount($username, $passwordHash, $enabled);
    }

    public function listAdmins(): array
    {
        $names = array_keys($this->admins);
        sort($names, SORT_STRING);
        $out = [];
        foreach ($names as $username) {
            $username = (string) $username;
            $out[] = [
                'username' => $username,
                'enabled' => $this->admins[$username]->isEnabled(),
                'role' => $this->roleOf($username),
                'created_at' => $this->adminMeta[$username]['created_at'] ?? null,
                'last_login_at' => $this->adminMeta[$username]['last_login_at'] ?? null,
            ];
        }

        return $out;
    }

    public function recordLogin(string $username, int $at): void
    {
        if (isset($this->admins[$username])) {
            $this->adminMeta[$username]['created_at'] = $this->adminMeta[$username]['created_at'] ?? null;
            $this->adminMeta[$username]['last_login_at'] = $at;
        }
    }

    public function roleOf(string $username): string
    {
        return $this->roles[$username] ?? AdminRoles::ADMIN;
    }

    public function setRole(string $username, string $role): void
    {
        if (!in_array($role, AdminRoles::ALL, true)) {
            throw new \InvalidArgumentException("Unknown role '{$role}'.");
        }
        if (!isset($this->admins[$username])) {
            throw new \InvalidArgumentException("Unknown admin '{$username}'.");
        }
        $this->roles[$username] = $role;
    }

    // ---- snapshot (used by FileAdminStore to persist) ----------------------

    /** @return array<string,mixed> */
    public function export(): array
    {
        $admins = [];
        foreach ($this->admins as $username => $account) {
            $admins[$username] = [
                'username' => $account->username(),
                'hash' => $account->passwordHash(),
                'enabled' => $account->isEnabled(),
                'role' => $this->roleOf($username),
                'created_at' => $this->adminMeta[$username]['created_at'] ?? null,
                'last_login_at' => $this->adminMeta[$username]['last_login_at'] ?? null,
            ];
        }

        return [
            'clients' => $this->clients,
            'secrets' => $this->secrets,
            'keys' => $this->keys,
            'audit' => $this->audit,
            'admins' => $admins,
            'seq' => $this->seq,
        ];
    }

    /** @param array<string,mixed> $data */
    public function import(array $data): void
    {
        $this->clients = $data['clients'] ?? [];
        $this->secrets = $data['secrets'] ?? [];
        $this->keys = $data['keys'] ?? [];
        $this->audit = $data['audit'] ?? [];
        $this->seq = (int) ($data['seq'] ?? 0);
        $this->admins = [];
        $this->roles = [];
        $this->adminMeta = [];
        foreach ($data['admins'] ?? [] as $username => $a) {
            $this->admins[(string) $username] = new AdminAccount((string) $a['username'], (string) $a['hash'], (bool) $a['enabled']);
            $this->adminMeta[(string) $username] = [
                'created_at' => isset($a['created_at']) ? (int) $a['created_at'] : null,
                'last_login_at' => isset($a['last_login_at']) ? (int) $a['last_login_at'] : null,
            ];
            if (isset($a['role']) && in_array($a['role'], AdminRoles::ALL, true)) {
                $this->roles[(string) $username] = (string) $a['role'];
            }
        }
    }
}
