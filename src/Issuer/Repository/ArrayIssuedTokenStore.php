<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\IssuedTokenStore;

/** In-memory {@see IssuedTokenStore}, for tests, demos and the pilot. */
final class ArrayIssuedTokenStore implements IssuedTokenStore
{
    /** @var array<string,array<string,mixed>> */
    private array $rows = [];
    /** Make record() throw (tests of the fail-closed path). */
    public bool $failWrites = false;

    public function record(string $jti, string $clientId, string $scope, int $issuedAt, int $expiresAt, ?string $ip): void
    {
        if ($this->failWrites) {
            throw new \RuntimeException('issued token store unavailable');
        }
        if (isset($this->rows[$jti])) {
            throw new \RuntimeException('duplicate jti');
        }
        $this->rows[$jti] = [
            'jti' => $jti, 'client_id' => $clientId, 'scope' => $scope, 'issued_at' => $issuedAt,
            'expires_at' => $expiresAt, 'ip' => $ip, 'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null,
        ];
    }

    public function isRevoked(string $jti): bool
    {
        return isset($this->rows[$jti]) && $this->rows[$jti]['revoked_at'] !== null;
    }

    public function revokedJtis(int $now, int $limit): array
    {
        $out = [];
        foreach ($this->rows as $jti => $row) {
            if ($row['revoked_at'] !== null && (int) $row['expires_at'] >= $now) {
                $out[(string) $jti] = (int) $row['expires_at'];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    public function findToken(string $jti): ?array
    {
        return $this->rows[$jti] ?? null;
    }

    public function countRevokedUnexpired(int $now): int
    {
        return count($this->revokedJtis($now, PHP_INT_MAX));
    }

    public function markRevoked(string $jti, int $at, string $by, string $reason): bool
    {
        if (!isset($this->rows[$jti]) || $this->rows[$jti]['revoked_at'] !== null) {
            return false;
        }
        $this->rows[$jti]['revoked_at'] = $at;
        $this->rows[$jti]['revoked_by'] = $by;
        $this->rows[$jti]['revoke_reason'] = $reason;

        return true;
    }

    public function purgeExpired(int $before, int $batch = 5000): int
    {
        $n = 0;
        foreach ($this->rows as $jti => $row) {
            if ((int) $row['expires_at'] < $before) {
                unset($this->rows[$jti]);
                $n++;
            }
        }

        return $n;
    }

    /** @return array<string,array<string,mixed>> */
    public function all(): array
    {
        return $this->rows;
    }
}
