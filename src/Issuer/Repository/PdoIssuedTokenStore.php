<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\IssuedTokenStore;
use PDO;

/**
 * {@see IssuedTokenStore} on the issuer database (migration m261220_000007_authsign_tokens_dashboard).
 * One single-row INSERT by primary key per issued token; the revocation lookups use
 * the (revoked_at, expires_at) index and are bounded by the token lifetime.
 */
final class PdoIssuedTokenStore implements IssuedTokenStore
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function record(string $jti, string $clientId, string $scope, int $issuedAt, int $expiresAt, ?string $ip): void
    {
        $this->pdo->prepare(
            'INSERT INTO issued_tokens (jti, client_id, scope, issued_at, expires_at, ip) VALUES (:j, :c, :s, :i, :e, :ip)'
        )->execute([':j' => $jti, ':c' => $clientId, ':s' => $scope, ':i' => $issuedAt, ':e' => $expiresAt, ':ip' => $ip === null ? null : substr($ip, 0, 45)]);
    }

    public function isRevoked(string $jti): bool
    {
        $stmt = $this->pdo->prepare('SELECT revoked_at FROM issued_tokens WHERE jti = :j');
        $stmt->execute([':j' => $jti]);
        $v = $stmt->fetchColumn();

        return $v !== false && $v !== null;
    }

    public function revokedJtis(int $now, int $limit): array
    {
        $limit = max(1, $limit);
        $stmt = $this->pdo->prepare(
            "SELECT jti, expires_at FROM issued_tokens WHERE revoked_at IS NOT NULL AND expires_at >= :now ORDER BY expires_at DESC LIMIT {$limit}"
        );
        $stmt->execute([':now' => $now]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) ?: [] as $row) {
            $out[(string) $row[0]] = (int) $row[1];
        }

        return $out;
    }

    public function findToken(string $jti): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT jti, client_id, scope, issued_at, expires_at, ip, revoked_at, revoked_by, revoke_reason FROM issued_tokens WHERE jti = :j'
        );
        $stmt->execute([':j' => $jti]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::row($row);
    }

    public function countRevokedUnexpired(int $now): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM issued_tokens WHERE revoked_at IS NOT NULL AND expires_at >= :now');
        $stmt->execute([':now' => $now]);

        return (int) $stmt->fetchColumn();
    }

    public function markRevoked(string $jti, int $at, string $by, string $reason): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE issued_tokens SET revoked_at = :at, revoked_by = :by, revoke_reason = :r WHERE jti = :j AND revoked_at IS NULL'
        );
        $stmt->execute([':at' => $at, ':by' => $by, ':r' => $reason, ':j' => $jti]);

        return $stmt->rowCount() === 1;
    }

    public function purgeExpired(int $before, int $batch = 5000): int
    {
        $batch = max(1, $batch);
        $total = 0;
        do {
            // Small batches: no long lock on a busy table.
            $stmt = $this->pdo->prepare("DELETE FROM issued_tokens WHERE expires_at < :b LIMIT {$batch}");
            $stmt->execute([':b' => $before]);
            $n = $stmt->rowCount();
            $total += $n;
        } while ($n === $batch);

        return $total;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    public static function row(array $r): array
    {
        return [
            'jti' => (string) $r['jti'],
            'client_id' => (string) $r['client_id'],
            'scope' => (string) $r['scope'],
            'issued_at' => (int) $r['issued_at'],
            'expires_at' => (int) $r['expires_at'],
            'ip' => $r['ip'] !== null ? (string) $r['ip'] : null,
            'revoked_at' => $r['revoked_at'] !== null ? (int) $r['revoked_at'] : null,
            'revoked_by' => $r['revoked_by'] !== null ? (string) $r['revoked_by'] : null,
            'revoke_reason' => $r['revoke_reason'] !== null ? (string) $r['revoke_reason'] : null,
        ];
    }
}
