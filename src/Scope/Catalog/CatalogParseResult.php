<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/**
 * The outcome of parsing an OpenAPI document: the modules (catalog rows) plus what
 * was skipped or looked odd, for the import report. Only the first 100 skipped and
 * 100 warning entries are kept (the counts are exact).
 */
final class CatalogParseResult
{
    private const KEEP = 100;

    /** @var array<int,array<string,mixed>> */
    private array $modules = [];
    private int $endpoints = 0;
    /** @var array<string,int> */
    private array $versions = [];
    /** @var array<int,array{path:string,method:string,reason:string}> */
    private array $skipped = [];
    private int $skippedCount = 0;
    /** @var array<int,array{path:string,method:string,reason:string}> */
    private array $warnings = [];
    private int $warningCount = 0;

    /** @internal */
    public function skip(string $path, string $method, string $reason): void
    {
        $this->skippedCount++;
        if (count($this->skipped) < self::KEEP) {
            $this->skipped[] = ['path' => $path, 'method' => $method, 'reason' => $reason];
        }
    }

    /** @internal */
    public function warn(string $path, string $method, string $reason): void
    {
        $this->warningCount++;
        if (count($this->warnings) < self::KEEP) {
            $this->warnings[] = ['path' => $path, 'method' => $method, 'reason' => $reason];
        }
    }

    /** @internal */
    public function countEndpoint(string $version): void
    {
        $this->endpoints++;
        $this->versions[$version] = ($this->versions[$version] ?? 0) + 1;
    }

    /** @internal @param array<int,array<string,mixed>> $modules */
    public function setModules(array $modules): void
    {
        $this->modules = $modules;
    }

    /**
     * @return array<int,array<string,mixed>> each: module, name, description, endpoints[]
     *   (version, method, path, summary, description, scope, tags[], deprecated)
     */
    public function modules(): array
    {
        return $this->modules;
    }

    public function endpointCount(): int
    {
        return $this->endpoints;
    }

    /** @return array<string,int> version ('' = none) => endpoints */
    public function versions(): array
    {
        ksort($this->versions, SORT_NATURAL);

        return $this->versions;
    }

    /** @return array<int,array{path:string,method:string,reason:string}> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    public function skippedCount(): int
    {
        return $this->skippedCount;
    }

    /** @return array<int,array{path:string,method:string,reason:string}> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function warningCount(): int
    {
        return $this->warningCount;
    }
}
