<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Support\SecurePath;

/**
 * JSON-file catalog store for a local / single-node setup (next to the
 * FileAdminStore). The file and its directory must be owned by this user and not
 * writable by others (SEC-14); a failed write throws.
 */
final class FileScopeCatalogStore implements ScopeCatalogStore
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
        SecurePath::directory(dirname($path));
        SecurePath::file($path);
    }

    public function replace(array $modules, string $source, int $importedAt, ?callable $inTransaction = null): void
    {
        $inner = $this->inner();
        $inner->replace($modules, $source, $importedAt);
        $this->write($inner, $inTransaction);
    }

    public function replaceRouteMap(array $rows): void
    {
        $inner = $this->inner();
        $inner->replaceRouteMap($rows);
        $this->write($inner);
    }

    public function routeMap(): array
    {
        return $this->inner()->routeMap();
    }

    public function overrides(): array
    {
        return $this->inner()->overrides();
    }

    public function putOverride(string $route, ?string $scope, string $reason, string $actor, int $at): void
    {
        $inner = $this->inner();
        $inner->putOverride($route, $scope, $reason, $actor, $at);
        $this->write($inner);
    }

    public function deleteOverride(string $route): void
    {
        $inner = $this->inner();
        $inner->deleteOverride($route);
        $this->write($inner);
    }

    /** Write a temp file, run $beforeCommit, then rename (a throw leaves the old file). */
    private function write(ArrayScopeCatalogStore $inner, ?callable $beforeCommit = null): void
    {
        $json = json_encode($inner->export(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Scope catalog: could not encode the catalog.');
        }
        $tmp = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException('Scope catalog: could not write ' . $this->path);
        }
        @chmod($tmp, 0600);
        if ($beforeCommit !== null) {
            try {
                $beforeCommit();
            } catch (\Throwable $e) {
                @unlink($tmp);
                throw $e;
            }
        }
        if (!@rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new \RuntimeException('Scope catalog: could not replace ' . $this->path);
        }
    }

    public function load(): ScopeCatalog
    {
        return $this->inner()->load();
    }

    private function inner(): ArrayScopeCatalogStore
    {
        $inner = new ArrayScopeCatalogStore();
        $raw = @file_get_contents($this->path);
        if ($raw !== false && $raw !== '') {
            $data = json_decode($raw, true, 64);
            if (is_array($data)) {
                $inner->import($data);
            }
        }

        return $inner;
    }
}
