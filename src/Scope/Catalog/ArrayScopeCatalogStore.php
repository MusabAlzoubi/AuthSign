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

    public function replace(array $modules, string $source, int $importedAt): void
    {
        $this->modules = array_values($modules);
        $this->source = $source;
        $this->importedAt = $importedAt;
    }

    public function load(): ScopeCatalog
    {
        return new ScopeCatalog($this->modules, $this->source, $this->importedAt);
    }

    /** @return array<string,mixed> */
    public function export(): array
    {
        return ['source' => $this->source, 'imported_at' => $this->importedAt, 'modules' => $this->modules];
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
