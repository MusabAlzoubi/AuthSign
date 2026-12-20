<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\GuardEventStore;
use PDO;

/** {@see GuardEventStore} on the issuer database (migration m261220_000008_authsign_guard_denials). */
final class PdoGuardEventStore implements GuardEventStore
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function store(string $reporter, string $api, string $apiVersion, int $receivedAt, array $events): void
    {
        if ($events === []) {
            return;
        }
        $rows = [];
        $params = [];
        foreach ($events as $i => $e) {
            $rows[] = "(:at{$i}, :rcv{$i}, :rep{$i}, :api{$i}, :ver{$i}, :cl{$i}, :rs{$i}, :rt{$i}, :m{$i}, :sc{$i}, :ip{$i}, :j{$i})";
            $params += [
                ":at{$i}" => $e['at'], ":rcv{$i}" => $receivedAt, ":rep{$i}" => $reporter, ":api{$i}" => $api, ":ver{$i}" => $apiVersion,
                ":cl{$i}" => $e['client_id'], ":rs{$i}" => $e['reason'], ":rt{$i}" => $e['route'], ":m{$i}" => $e['method'],
                ":sc{$i}" => $e['required_scope'], ":ip{$i}" => $e['ip'], ":j{$i}" => $e['jti'],
            ];
        }
        $this->pdo->prepare(
            'INSERT INTO guard_denials (at, received_at, reporter, api, api_version, client_id, reason, route, method, required_scope, ip, jti) VALUES '
            . implode(', ', $rows)
        )->execute($params);
    }

    public function purge(int $before, int $batch = 5000): int
    {
        $batch = max(1, min(50000, $batch));
        $total = 0;
        do {
            $stmt = $this->pdo->prepare("DELETE FROM guard_denials WHERE at < :b ORDER BY at LIMIT {$batch}");
            $stmt->execute([':b' => $before]);
            $n = $stmt->rowCount();
            $total += $n;
        } while ($n === $batch);

        return $total;
    }
}
