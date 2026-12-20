<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/** In-memory catalog store (tests, demos). */
final class ArrayScopeCatalogStore implements ScopeCatalogStore
{
    /** @var array<int,array<string,mixed>> */
    private array $modules = [];
    private ?string $source = null;
    private ?int $importedAt = null;
    /** @var array<int,array<string,string>> */
    private array $routes = [];
    /** @var array<string,array<string,mixed>> */
    private array $overrides = [];

    public function replace(array $modules, string $source, int $importedAt, ?callable $inTransaction = null): void
    {
        if ($inTransaction !== null) {
            $inTransaction();
        }
        $this->modules = array_values($modules);
        $this->source = $source;
        $this->importedAt = $importedAt;
    }

    public function load(): ScopeCatalog
    {
        return new ScopeCatalog($this->modules, $this->source, $this->importedAt);
    }

    public function replaceRouteMap(array $rows): void
    {
        $this->routes = array_values($rows);
    }

    public function routeMap(): array
    {
        return $this->routes;
    }

    public function overrides(): array
    {
        ksort($this->overrides, SORT_STRING);

        return $this->overrides;
    }

    public function putOverride(string $route, ?string $scope, string $reason, string $actor, int $at): void
    {
        $this->overrides[$route] = ['route' => $route, 'scope' => $scope, 'reason' => $reason, 'created_by' => $actor, 'created_at' => $at];
    }

    public function deleteOverride(string $route): void
    {
        unset($this->overrides[$route]);
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        return ['source' => $this->source, 'imported_at' => $this->importedAt, 'modules' => $this->modules, 'routes' => $this->routes, 'overrides' => $this->overrides];
    }

    /** @param array<string,mixed> $data */
    public function import(array $data): void
    {
        $modules = [];
        foreach (is_array($data['modules'] ?? null) ? $data['modules'] : [] as $m) {
            if (is_array($m) && isset($m['module'], $m['endpoints']) && is_string($m['module']) && is_array($m['endpoints'])) {
                $modules[] = self::module($m);
            }
        }
        $this->modules = $modules;
        $this->source = is_string($data['source'] ?? null) ? $data['source'] : null;
        $this->importedAt = is_int($data['imported_at'] ?? null) ? $data['imported_at'] : null;
        $this->routes = [];
        foreach (is_array($data['routes'] ?? null) ? $data['routes'] : [] as $r) {
            if (is_array($r) && isset($r['version'], $r['verb'], $r['pattern'], $r['route'])) {
                $this->routes[] = ['version' => (string) $r['version'], 'verb' => (string) $r['verb'], 'pattern' => (string) $r['pattern'], 'route' => (string) $r['route']];
            }
        }
        $this->overrides = [];
        foreach (is_array($data['overrides'] ?? null) ? $data['overrides'] : [] as $o) {
            if (is_array($o) && isset($o['route']) && is_string($o['route'])) {
                $this->overrides[$o['route']] = [
                    'route' => $o['route'],
                    'scope' => is_string($o['scope'] ?? null) ? $o['scope'] : null,
                    'reason' => (string) ($o['reason'] ?? ''),
                    'created_by' => (string) ($o['created_by'] ?? ''),
                    'created_at' => (int) ($o['created_at'] ?? 0),
                ];
            }
        }
    }

    /**
     * Re-shape a stored module so every field has the expected type (a hand-edited
     * or old file must not break the pages).
     *
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    public static function module(array $m): array
    {
        $endpoints = [];
        foreach ($m['endpoints'] as $e) {
            if (!is_array($e)) {
                continue;
            }
            $endpoints[] = [
                'version' => (string) ($e['version'] ?? ''),
                'method' => strtoupper((string) ($e['method'] ?? '')),
                'path' => (string) ($e['path'] ?? ''),
                'summary' => (string) ($e['summary'] ?? ''),
                'description' => (string) ($e['description'] ?? ''),
                'scope' => (string) ($e['scope'] ?? ''),
                'tags' => array_values(array_filter(is_array($e['tags'] ?? null) ? $e['tags'] : [], 'is_string')),
                'deprecated' => ($e['deprecated'] ?? false) === true,
            ];
        }

        return [
            'module' => (string) $m['module'],
            'name' => (string) ($m['name'] ?? $m['module']),
            'description' => (string) ($m['description'] ?? ''),
            'endpoints' => $endpoints,
        ];
    }
}
