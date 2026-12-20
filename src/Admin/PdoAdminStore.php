<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Issuer\Client;
use AuthSign\Issuer\ClientRepository;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;
use PDO;

/**
 * Production AdminStore backed by the issuer database (migrations m261220_000001…000005:
 * clients, client_secrets, signing_keys, audit_log, admin_users). Also implements {@see ClientRepository} so a single connection
 * can serve both sides when desired. Run the admin panel on an internal-only vhost.
 */
final class PdoAdminStore implements AdminStore, AdminRoles, AdminDirectory, ClientRepository
{
    private PDO $pdo;
    private Clock $clock;

    public function __construct(PDO $pdo, ?Clock $clock = null)
    {
        $this->pdo = $pdo;
        $this->clock = $clock ?? new SystemClock();
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock->now());
    }

    /** @param array<string,mixed> $params */
    private function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    // ---- ClientRepository --------------------------------------------------

    public function find(string $clientId): ?Client
    {
        $row = $this->run(
            'SELECT id, status, allowed_scopes, token_ttl, revoked_before FROM clients WHERE id = :id',
            [':id' => $clientId]
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new Client(
            (string) $row['id'],
            $this->splitScopes((string) $row['allowed_scopes']),
            (int) $row['token_ttl'],
            (string) $row['status'] === 'active',
            $row['revoked_before'] !== null ? (int) $row['revoked_before'] : null
        );
    }

    public function activeSecretHashes(string $clientId): array
    {
        $stmt = $this->run(
            'SELECT secret_sha256 FROM client_secrets
             WHERE client_id = :id AND (expires_at IS NULL OR expires_at > :now)',
            [':id' => $clientId, ':now' => $this->clock->now()]
        );

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function revocations(): array
    {
        $rows = $this->run('SELECT id, revoked_before FROM clients WHERE revoked_before IS NOT NULL')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['id']] = (int) $row['revoked_before'];
        }

        return $map;
    }

    public function getClient(string $id): ?Client
    {
        return $this->find($id);
    }

    public function clientExists(string $id): bool
    {
        return $this->run('SELECT 1 FROM clients WHERE id = :id', [':id' => $id])->fetchColumn() !== false;
    }

    // ---- clients -----------------------------------------------------------

    public function listClients(): array
    {
        $rows = $this->run(
            'SELECT c.id, c.name, c.owner, c.status, c.allowed_scopes, c.token_ttl, c.revoked_before,
                    (SELECT COUNT(*) FROM client_secrets s
                       WHERE s.client_id = c.id AND (s.expires_at IS NULL OR s.expires_at > :now)) AS secret_count
             FROM clients c ORDER BY c.id',
            [':now' => $this->clock->now()]
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'owner' => $row['owner'] !== null ? (string) $row['owner'] : null,
                'enabled' => (string) $row['status'] === 'active',
                'scopes' => $this->splitScopes((string) $row['allowed_scopes']),
                'token_ttl' => (int) $row['token_ttl'],
                'revoked_before' => $row['revoked_before'] !== null ? (int) $row['revoked_before'] : null,
                'secret_count' => (int) $row['secret_count'],
            ];
        }

        return $out;
    }

    public function upsertClient(string $id, string $name, ?string $owner, array $allowedScopes, int $tokenTtl, bool $enabled): void
    {
        $this->run(
            'INSERT INTO clients (id, name, owner, status, allowed_scopes, token_ttl, created_at, updated_at)
             VALUES (:id, :name, :owner, :status, :scopes, :ttl, :created, :updated)
             ON DUPLICATE KEY UPDATE name = VALUES(name), owner = VALUES(owner), status = VALUES(status),
                 allowed_scopes = VALUES(allowed_scopes), token_ttl = VALUES(token_ttl), updated_at = VALUES(updated_at)',
            [
                ':id' => $id,
                ':name' => $name,
                ':owner' => $owner,
                ':status' => $enabled ? 'active' : 'disabled',
                ':scopes' => implode(' ', $allowedScopes),
                ':ttl' => $tokenTtl,
                // Two placeholders, not one used twice: with PDO::ATTR_EMULATE_PREPARES off (as the
                // front controllers configure it) MySQL rejects a repeated named parameter (HY093).
                ':created' => $this->now(),
                ':updated' => $this->now(),
            ]
        );
    }

    public function setClientEnabled(string $id, bool $enabled): void
    {
        $this->run(
            'UPDATE clients SET status = :s, updated_at = :now WHERE id = :id',
            [':s' => $enabled ? 'active' : 'disabled', ':now' => $this->now(), ':id' => $id]
        );
    }

    public function setRevokedBefore(string $id, ?int $timestamp): void
    {
        $this->run(
            'UPDATE clients SET revoked_before = :ts, updated_at = :now WHERE id = :id',
            [':ts' => $timestamp, ':now' => $this->now(), ':id' => $id]
        );
    }

    public function deleteClient(string $id): void
    {
        $this->run('DELETE FROM clients WHERE id = :id', [':id' => $id]);
    }

    // ---- secrets -----------------------------------------------------------

    public function addSecret(string $clientId, string $sha256, ?string $label, ?int $expiresAt): string
    {
        $this->run(
            'INSERT INTO client_secrets (client_id, secret_sha256, label, expires_at, created_at)
             VALUES (:cid, :h, :label, :exp, :now)',
            [':cid' => $clientId, ':h' => $sha256, ':label' => $label, ':exp' => $expiresAt, ':now' => $this->now()]
        );

        return (string) $this->pdo->lastInsertId();
    }

    public function listSecrets(string $clientId): array
    {
        $rows = $this->run(
            'SELECT id, label, expires_at, created_at FROM client_secrets WHERE client_id = :cid ORDER BY id',
            [':cid' => $clientId]
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'label' => $row['label'] !== null ? (string) $row['label'] : null,
                'expires_at' => $row['expires_at'] !== null ? (int) $row['expires_at'] : null,
                'created_at' => strtotime((string) $row['created_at']) ?: 0,
            ];
        }

        return $out;
    }

    public function deleteSecret(string $clientId, string $secretId): void
    {
        $this->run(
            'DELETE FROM client_secrets WHERE id = :id AND client_id = :cid',
            [':id' => $secretId, ':cid' => $clientId]
        );
    }

    public function expireSecret(string $clientId, string $secretId, int $expiresAt): void
    {
        $this->run(
            'UPDATE client_secrets SET expires_at = :exp WHERE id = :id AND client_id = :cid',
            [':exp' => $expiresAt, ':id' => $secretId, ':cid' => $clientId]
        );
    }

    // ---- keys --------------------------------------------------------------

    public function listKeys(): array
    {
        $rows = $this->run('SELECT kid, public_jwk, status, created_at, retired_at FROM signing_keys ORDER BY created_at DESC')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'kid' => (string) $row['kid'],
                'public_jwk' => (string) $row['public_jwk'],
                'status' => (string) $row['status'],
                'created_at' => strtotime((string) $row['created_at']) ?: 0,
                'retired_at' => $row['retired_at'] !== null ? (int) $row['retired_at'] : null,
            ];
        }

        return $out;
    }

    public function addKey(string $kid, string $publicJwkJson, string $status): void
    {
        $this->run(
            'INSERT INTO signing_keys (kid, public_jwk, status, created_at) VALUES (:kid, :jwk, :status, :now)
             ON DUPLICATE KEY UPDATE public_jwk = VALUES(public_jwk), status = VALUES(status)',
            [':kid' => $kid, ':jwk' => $publicJwkJson, ':status' => $status, ':now' => $this->now()]
        );
    }

    public function setKeyStatus(string $kid, string $status): void
    {
        $this->run(
            'UPDATE signing_keys SET status = :s, retired_at = :r WHERE kid = :kid',
            [':s' => $status, ':r' => $status === 'retired' ? $this->clock->now() : null, ':kid' => $kid]
        );
    }

    public function deleteKey(string $kid): void
    {
        $this->run('DELETE FROM signing_keys WHERE kid = :kid', [':kid' => $kid]);
    }

    // ---- audit -------------------------------------------------------------

    public function audit(string $event, ?string $actor, ?string $clientId, ?string $reason): void
    {
        $this->run(
            'INSERT INTO audit_log (event, actor, client_id, reason, at) VALUES (:e, :actor, :cid, :reason, :now)',
            [':e' => $event, ':actor' => $actor, ':cid' => $clientId, ':reason' => $reason, ':now' => $this->now()]
        );
    }

    public function recentAudit(int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        $rows = $this->run(
            "SELECT event, actor, client_id, reason, at FROM audit_log ORDER BY at DESC, id DESC LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'event' => (string) $row['event'],
                'actor' => $row['actor'] !== null ? (string) $row['actor'] : null,
                'client_id' => $row['client_id'] !== null ? (string) $row['client_id'] : null,
                'reason' => $row['reason'] !== null ? (string) $row['reason'] : null,
                'at' => strtotime((string) $row['at']) ?: 0,
            ];
        }

        return $out;
    }

    // ---- admins ------------------------------------------------------------

    public function findAdmin(string $username): ?AdminAccount
    {
        $row = $this->run(
            'SELECT username, password_hash, status FROM admin_users WHERE username = :u',
            [':u' => $username]
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new AdminAccount((string) $row['username'], (string) $row['password_hash'], (string) $row['status'] === 'active');
    }

    public function upsertAdmin(string $username, string $passwordHash, bool $enabled): void
    {
        $this->run(
            'INSERT INTO admin_users (username, password_hash, status, created_at) VALUES (:u, :h, :s, :now)
             ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), status = VALUES(status)',
            [':u' => $username, ':h' => $passwordHash, ':s' => $enabled ? 'active' : 'disabled', ':now' => $this->now()]
        );
    }

    /**
     * The `role` column of admin_users (NOT NULL, default admin). A value that is not a
     * known role (edited by hand, a typo) reads as the least privilege, viewer.
     */
    public function roleOf(string $username): string
    {
        $role = $this->run('SELECT role FROM admin_users WHERE username = :u', [':u' => $username])->fetchColumn();

        return is_string($role) && in_array($role, AdminRoles::ALL, true) ? $role : AdminRoles::VIEWER;
    }

    public function setRole(string $username, string $role): void
    {
        if (!in_array($role, AdminRoles::ALL, true)) {
            throw new \InvalidArgumentException("Unknown role '{$role}'.");
        }
        if ($this->findAdmin($username) === null) {
            throw new \InvalidArgumentException("Unknown admin '{$username}'.");
        }
        $this->run('UPDATE admin_users SET role = :r WHERE username = :u', [':r' => $role, ':u' => $username]);
    }

    /** The `last_login_at` column of admin_users. */
    public function listAdmins(): array
    {
        $rows = $this->run('SELECT username, status, role, created_at, last_login_at FROM admin_users ORDER BY username')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'username' => (string) $row['username'],
                'enabled' => (string) $row['status'] === 'active',
                'role' => in_array($row['role'], AdminRoles::ALL, true) ? (string) $row['role'] : AdminRoles::ADMIN,
                'created_at' => $row['created_at'] !== null ? (strtotime((string) $row['created_at'] . ' UTC') ?: null) : null,
                'last_login_at' => $row['last_login_at'] !== null ? (int) $row['last_login_at'] : null,
            ];
        }

        return $out;
    }

    public function recordLogin(string $username, int $at): void
    {
        $this->run('UPDATE admin_users SET last_login_at = :t WHERE username = :u', [':t' => $at, ':u' => $username]);
    }

    /** @return string[] */
    private function splitScopes(string $raw): array
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];

        return array_values(array_filter($parts, static function ($s): bool {
            return $s !== '';
        }));
    }
}
