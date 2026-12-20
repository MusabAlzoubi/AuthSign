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

    /** @param array<int,array<string,mixed>> $modules */
    public function __construct(array $modules, ?string $source = null, ?int $importedAt = null)
    {
        foreach ($modules as $m) {
            $this->modules[(string) $m['module']] = $m;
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

    /** Is the scope's module in the catalog? */
    public function knows(string $scope): bool
    {
        $pos = strrpos($scope, ':');

        return $pos !== false && isset($this->modules[substr($scope, 0, $pos)]);
    }

    /**
     * What a scope set can reach.
     *
     * @return array{endpoints:int, modules:array<string,array<int,array<string,mixed>>>, unknown:string[]}
     *   modules: module key => covered endpoints; unknown: granted scopes whose module is not in the catalog
     */
    public function coverage(Scope $granted): array
    {
        $covered = [];
        $n = 0;
        foreach ($this->modules as $key => $m) {
            foreach ($m['endpoints'] as $e) {
                if ($granted->grants((string) $e['scope'])) {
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
