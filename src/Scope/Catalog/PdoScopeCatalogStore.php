<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use PDO;

/**
 * Catalog store in the issuer database: table `scope_catalog`
 * (migration m261220_000005_authsign_scope_catalog), one row per module, endpoints as JSON.
 * An import replaces every row in one transaction.
 */
final class PdoScopeCatalogStore implements ScopeCatalogStore
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * The catalog rows and $inTransaction (the audit row, when the admin store uses the
     * same PDO connection, as AuthSign wires it) commit or roll back together.
     */
    public function replace(array $modules, string $source, int $importedAt, ?callable $inTransaction = null): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM scope_catalog');
            $insert = $this->pdo->prepare(
                'INSERT INTO scope_catalog (module, name, description, endpoints, source, imported_at)
                 VALUES (:module, :name, :description, :endpoints, :source, :imported_at)'
            );
            foreach ($modules as $m) {
                $m = ArrayScopeCatalogStore::module($m);
                $endpoints = json_encode($m['endpoints'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($endpoints === false) {
                    throw new \RuntimeException('Scope catalog: could not encode the endpoints of a module.');
                }
                $insert->execute([
                    ':module' => $m['module'],
                    ':name' => mb_substr($m['name'], 0, 190),
                    ':description' => $m['description'] === '' ? null : $m['description'],
                    ':endpoints' => $endpoints,
                    ':source' => mb_substr($source, 0, 255),
                    ':imported_at' => $importedAt,
                ]);
            }
            if ($inTransaction !== null) {
                $inTransaction();
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function load(): ScopeCatalog
    {
        $rows = $this->pdo->query('SELECT module, name, description, endpoints, source, imported_at FROM scope_catalog ORDER BY module')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $modules = [];
        $source = null;
        $at = null;
        foreach ($rows as $row) {
            $endpoints = json_decode((string) $row['endpoints'], true, 64);
            $modules[] = ArrayScopeCatalogStore::module([
                'module' => (string) $row['module'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'endpoints' => is_array($endpoints) ? $endpoints : [],
            ]);
            $source = (string) $row['source'];
            $at = (int) $row['imported_at'];
        }

        return new ScopeCatalog($modules, $source, $at);
    }

    public function replaceRouteMap(array $rows): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM scope_route_map');
            $insert = $this->pdo->prepare('INSERT INTO scope_route_map (version, verb, pattern, route) VALUES (:v, :verb, :p, :r)');
            $seen = [];
            foreach ($rows as $r) {
                $key = strtolower($r['version'] . ' ' . $r['verb'] . ' ' . $r['pattern']);
                if (isset($seen[$key])) {
                    continue; // first rule wins (unique key)
                }
                $seen[$key] = true;
                $insert->execute([':v' => $r['version'], ':verb' => $r['verb'], ':p' => $r['pattern'], ':r' => $r['route']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function routeMap(): array
    {
        $rows = $this->pdo->query('SELECT version, verb, pattern, route FROM scope_route_map ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(static function (array $r): array {
            return ['version' => (string) $r['version'], 'verb' => (string) $r['verb'], 'pattern' => (string) $r['pattern'], 'route' => (string) $r['route']];
        }, $rows);
    }

    public function overrides(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT route, scope, reason, created_by, created_at FROM scope_overrides ORDER BY route')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(string) $r['route']] = [
                'route' => (string) $r['route'],
                'scope' => $r['scope'] === null ? null : (string) $r['scope'],
                'reason' => (string) $r['reason'],
                'created_by' => (string) $r['created_by'],
                'created_at' => (int) $r['created_at'],
            ];
        }

        return $out;
    }

    public function putOverride(string $route, ?string $scope, string $reason, string $actor, int $at): void
    {
        $this->pdo->prepare('DELETE FROM scope_overrides WHERE route = :r')->execute([':r' => $route]);
        $this->pdo->prepare(
            'INSERT INTO scope_overrides (route, scope, reason, created_by, created_at) VALUES (:r, :s, :reason, :by, :at)'
        )->execute([':r' => $route, ':s' => $scope, ':reason' => mb_substr($reason, 0, 190), ':by' => mb_substr($actor, 0, 100), ':at' => $at]);
    }

    public function deleteOverride(string $route): void
    {
        $this->pdo->prepare('DELETE FROM scope_overrides WHERE route = :r')->execute([':r' => $route]);
    }
}
