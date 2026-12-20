<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/**
 * Where the imported scope catalog lives: in memory (tests), a JSON file (local,
 * single node) or the issuer database (migrations/005_scope_catalog.sql). An import
 * replaces the whole catalog at once.
 */
interface ScopeCatalogStore
{
    /**
     * @param array<int,array<string,mixed>> $modules as returned by {@see CatalogParseResult::modules()}
     */
    public function replace(array $modules, string $source, int $importedAt): void;

    public function load(): ScopeCatalog;
}
