<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Scope\Scope;

/**
 * The imported catalog of modules and endpoints (read model). Values came from an
 * untrusted document: escape them wherever they are shown.
 */
final class ScopeCatalog
{
    /** @var array<string,array<string,mixed>> module key => module */
    private array $modules = [];
    private ?string $source;
    private ?int $importedAt;
    /** @var array<string,true> endpoint scopes (linked guard routes) present in the catalog */
    private array $routes = [];

    /** @param array<int,array<string,mixed>> $modules */
    public function __construct(array $modules, ?string $source = null, ?int $importedAt = null)
    {
        foreach ($modules as $m) {
            $this->modules[(string) $m['module']] = $m;
            foreach ($m['endpoints'] as $e) {
                $ep = self::endpointScope($e);
                if ($ep !== null) {
                    $this->routes[$ep] = true;
                }
            }
        }
        ksort($this->modules, SORT_STRING);
        $this->source = $source;
        $this->importedAt = $importedAt;
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function isEmpty(): bool
    {
        return $this->modules === [];
    }

    /** @return array<int,array<string,mixed>> */
    public function modules(): array
    {
        return array_values($this->modules);
    }

    /** @return array<string,mixed>|null */
    public function module(string $key): ?array
    {
        return $this->modules[$key] ?? null;
    }

    public function source(): ?string
    {
        return $this->source;
    }

    public function importedAt(): ?int
    {
        return $this->importedAt;
    }

    public function endpointCount(): int
    {
        $n = 0;
        foreach ($this->modules as $m) {
            $n += count($m['endpoints']);
        }

        return $n;
    }

    /** @return string[] versions present, natural order ('' = unversioned omitted) */
    public function versions(): array
    {
        $v = [];
        foreach ($this->modules as $m) {
            foreach ($m['endpoints'] as $e) {
                if ((string) $e['version'] !== '') {
                    $v[(string) $e['version']] = true;
                }
            }
        }
        $v = array_keys($v);
        natsort($v);

        return array_values($v);
    }

    /** @return array<string,int> HTTP method => count, for one module */
    public static function methodCounts(array $module): array
    {
        $c = [];
        foreach ($module['endpoints'] as $e) {
            $c[(string) $e['method']] = ($c[(string) $e['method']] ?? 0) + 1;
        }
        $order = array_flip(array_map('strtoupper', OpenApiCatalogParser::METHODS));
        uksort($c, static function ($a, $b) use ($order): int {
            return ($order[$a] ?? 99) <=> ($order[$b] ?? 99) ?: strcmp((string) $a, (string) $b);
        });

        return $c;
    }

    /**
     * The endpoint scope that grants only this endpoint: its linked guard route, when it
     * has one that is a valid endpoint scope; null otherwise (no route map yet, or the
     * rule was not found).
     *
     * @param array<string,mixed> $endpoint
     */
    public static function endpointScope(array $endpoint): ?string
    {
        $route = $endpoint['route'] ?? null;

        return is_string($route) && $route !== '' ? Scope::endpointFor($route) : null;
    }

    /** Does the scope set reach this endpoint (module scope, or its endpoint scope)? */
    public static function reaches(Scope $granted, array $endpoint): bool
    {
        return $granted->grantsRoute((string) $endpoint['scope'], (string) (self::endpointScope($endpoint) ?? ''));
    }

    /** Is the scope's module in the catalog (module scope), or its route (endpoint scope)? */
    public function knows(string $scope): bool
    {
        if (strpos($scope, '/') !== false) {
            return isset($this->routes[$scope]);
        }
        $pos = strrpos($scope, ':');

        return $pos !== false && isset($this->modules[substr($scope, 0, $pos)]);
    }

    /**
     * What a scope set can reach.
     *
     * @return array{endpoints:int, modules:array<string,array<int,array<string,mixed>>>, unknown:string[]}
     *   modules: module key => covered endpoints; unknown: granted scopes whose module (or,
     *   for an endpoint scope, whose route) is not in the catalog
     */
    public function coverage(Scope $granted): array
    {
        $covered = [];
        $n = 0;
        foreach ($this->modules as $key => $m) {
            foreach ($m['endpoints'] as $e) {
                if (self::reaches($granted, $e)) {
                    $covered[$key][] = $e;
                    $n++;
                }
            }
        }
        $unknown = [];
        foreach ($granted->toArray() as $s) {
            if (!$this->knows($s)) {
                $unknown[] = $s;
            }
        }

        return ['endpoints' => $n, 'modules' => $covered, 'unknown' => $unknown];
    }
}
