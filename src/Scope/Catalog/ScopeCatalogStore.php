<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/**
 * Where the imported scope catalog lives: in memory (tests), a JSON file (local,
 * single node) or the issuer database (migration m261220_000005_authsign_scope_catalog). An import
 * replaces the whole catalog at once.
 */
interface ScopeCatalogStore
{
    /**
     * @param array<int,array<string,mixed>> $modules as returned by {@see CatalogParseResult::modules()}
     * @param callable|null $inTransaction runs inside the replace (PDO: same transaction, before
     *        the commit); if it throws, the catalog is not changed (QA-SP-06: the audit row)
     */
    public function replace(array $modules, string $source, int $importedAt, ?callable $inTransaction = null): void;

    public function load(): ScopeCatalog;

    // ---- URL rule → guard route map (migration m261220_000006_authsign_scope_overrides) ----

    /** @param array<int,array{version:string,verb:string,pattern:string,route:string}> $rows replaces the map */
    public function replaceRouteMap(array $rows): void;

    /** @return array<int,array{version:string,verb:string,pattern:string,route:string}> */
    public function routeMap(): array;

    // ---- per-route scope overrides (migration m261220_000006_authsign_scope_overrides) ----

    /**
     * @return array<string,array{route:string,scope:?string,reason:string,created_by:string,created_at:int}>
     *   route => row; scope null = reviewed, the verb rule stays (no override)
     */
    public function overrides(): array;

    public function putOverride(string $route, ?string $scope, string $reason, string $actor, int $at): void;

    public function deleteOverride(string $route): void;
}
