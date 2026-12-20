<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Admin\AdminStore;
use AuthSign\Scope\Scope;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * Import the scope catalog from an OpenAPI document and read it back. Every import
 * is written to the audit log. The catalog only helps admins choose scopes: clients'
 * scopes are still validated by AdminService, and the issuer/guard never read it.
 */
final class ScopeCatalogService
{
    private ScopeCatalogStore $store;
    private AdminStore $audit;
    private OpenApiCatalogParser $parser;
    private Clock $clock;

    public function __construct(ScopeCatalogStore $store, AdminStore $audit, ?OpenApiCatalogParser $parser = null, ?Clock $clock = null)
    {
        $this->store = $store;
        $this->audit = $audit;
        $this->parser = $parser ?? new OpenApiCatalogParser();
        $this->clock = $clock ?? new SystemClock();
    }

    public function catalog(): ScopeCatalog
    {
        return $this->store->load();
    }

    public function maxBytes(): int
    {
        return $this->parser->maxBytes();
    }

    /**
     * Parse $json and replace the catalog with it.
     *
     * @return array<string,mixed> the import report: source, modules, endpoints, versions,
     *   skipped(+_count), warnings(+_count), added/removed module keys, clients_outside
     *   (client id => its scopes whose module is not in the new catalog)
     * @throws CatalogImportException when the document cannot be used (nothing is changed)
     */
    public function import(string $json, string $source, string $actor): array
    {
        $source = self::source($source);
        $result = $this->parser->parseJson($json);
        $before = [];
        foreach ($this->store->load()->modules() as $m) {
            $before[(string) $m['module']] = true;
        }

        $this->store->replace($result->modules(), $source, $this->clock->now());
        $catalog = $this->store->load();

        $after = [];
        foreach ($result->modules() as $m) {
            $after[(string) $m['module']] = true;
        }
        $outside = [];
        foreach ($this->audit->listClients() as $client) {
            $unknown = $catalog->coverage(Scope::fromArray((array) $client['scopes']))['unknown'];
            if ($unknown !== []) {
                $outside[(string) $client['id']] = $unknown;
            }
        }

        $report = [
            'source' => $source,
            'modules' => count($result->modules()),
            'endpoints' => $result->endpointCount(),
            'versions' => $result->versions(),
            'skipped' => $result->skipped(),
            'skipped_count' => $result->skippedCount(),
            'warnings' => $result->warnings(),
            'warning_count' => $result->warningCount(),
            'added' => array_keys(array_diff_key($after, $before)),
            'removed' => array_keys(array_diff_key($before, $after)),
            'clients_outside' => $outside,
        ];
        $this->audit->audit('scope_catalog_imported', $actor, null, mb_substr(sprintf(
            '%s modules=%d endpoints=%d skipped=%d',
            $source,
            $report['modules'],
            $report['endpoints'],
            $report['skipped_count']
        ), 0, 190));

        return $report;
    }

    /** A short label for where the document came from (no credentials, no query string). */
    public static function source(string $source): string
    {
        $source = OpenApiCatalogParser::clean($source, 120);
        $source = (string) preg_replace('#//[^/@\s]*@#', '//', $source); // user:password@ in a URL
        $source = (string) preg_replace('/[?#].*$/', '', $source);

        return $source === '' ? 'unknown' : $source;
    }
}
