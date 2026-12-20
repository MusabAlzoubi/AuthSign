<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use PDO;

/**
 * Catalog store in the issuer database: table `scope_catalog`
 * (migrations/005_scope_catalog.sql), one row per module, endpoints as JSON.
 * An import replaces every row in one transaction.
 */
final class PdoScopeCatalogStore implements ScopeCatalogStore
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function replace(array $modules, string $source, int $importedAt): void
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
}
