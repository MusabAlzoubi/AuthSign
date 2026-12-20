<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\Client;
use AuthSign\Issuer\ClientRepository;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;
use PDO;

/**
 * Client repository backed by the issuer database (see migration m261220_000001_authsign_init).
 */
final class PdoClientRepository implements ClientRepository
{
    private PDO $pdo;
    private Clock $clock;

    public function __construct(PDO $pdo, ?Clock $clock = null)
    {
        $this->pdo = $pdo;
        $this->clock = $clock ?? new SystemClock();
    }

    public function find(string $clientId): ?Client
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, status, allowed_scopes, token_ttl, revoked_before FROM clients WHERE id = :id'
        );
        $stmt->execute([':id' => $clientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $scopes = preg_split('/\s+/', trim((string) $row['allowed_scopes'])) ?: [];
        $scopes = array_values(array_filter($scopes, static function ($s): bool {
            return $s !== '';
        }));

        return new Client(
            (string) $row['id'],
            $scopes,
            (int) $row['token_ttl'],
            (string) $row['status'] === 'active',
            $row['revoked_before'] !== null ? (int) $row['revoked_before'] : null
        );
    }

    public function activeSecretHashes(string $clientId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT secret_sha256 FROM client_secrets
             WHERE client_id = :id AND (expires_at IS NULL OR expires_at > :now)'
        );
        $stmt->execute([':id' => $clientId, ':now' => $this->clock->now()]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function revocations(): array
    {
        $stmt = $this->pdo->query('SELECT id, revoked_before FROM clients WHERE revoked_before IS NOT NULL');
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $map[(string) $row['id']] = (int) $row['revoked_before'];
        }

        return $map;
    }
}
