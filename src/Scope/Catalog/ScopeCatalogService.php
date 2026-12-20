<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Admin\AdminStore;
use AuthSign\Scope\Scope;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Scope\ScopeOverrides;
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

    /**
     * The catalog as the guard sees it: each endpoint is linked to its Yii route (URL
     * rule map, when imported) and its scope is computed with the real ScopeMapper and
     * the current overrides. Extra endpoint fields: route (?string), base_scope (verb
     * rule only), override (?string), reviewed (bool), suspect (GET whose name looks
     * like a write and that has no override and was not reviewed).
     */
    public function catalog(): ScopeCatalog
    {
        $raw = $this->store->load();
        $index = UrlRuleRouteMap::index($this->store->routeMap());
        $overrides = $this->store->overrides();
        $applied = [];
        foreach ($overrides as $route => $o) {
            if ($o['scope'] !== null) {
                $applied[$route] = $o['scope'];
            }
        }
        $plain = new ScopeMapper();
        $mapper = new ScopeMapper($applied);
        $modules = [];
        $linked = [];
        foreach ($raw->modules() as $m) {
            foreach ($m['endpoints'] as $i => $e) {
                $split = OpenApiCatalogParser::splitPath((string) $e['path']);
                $route = null;
                $key = '';
                $action = '';
                if (is_array($split)) {
                    $route = UrlRuleRouteMap::resolve($index, (string) $e['version'], (string) $e['method'], $split[2]);
                    $key = $route ?? $split[2];
                    $parts = explode('/', $split[2]);
                    $action = $split[3] ? (string) end($parts) : '';
                }
                $o = $route !== null ? ($overrides[strtolower($route)] ?? null) : null;
                $base = $key !== '' ? $plain->required($key, (string) $e['method']) : (string) $e['scope'];
                $e['route'] = $route;
                $e['base_scope'] = $base;
                $e['scope'] = $key !== '' ? $mapper->required($key, (string) $e['method']) : (string) $e['scope'];
                $e['override'] = ($o !== null && $o['scope'] !== null) ? $o['scope'] : null;
                $e['reviewed'] = $o !== null && $o['scope'] === null;
                $e['suspect'] = $e['override'] === null && !$e['reviewed']
                    && in_array($e['method'], ['GET', 'HEAD', 'OPTIONS'], true)
                    && substr($base, -5) === ':read'
                    && WriteVerbs::suspect($action);
                $m['endpoints'][$i] = $e;
                if ($route !== null) {
                    $linked[strtolower($e['version'] . ' ' . $e['method'] . ' ' . $route)] = true;
                }
            }
            $modules[(string) $m['module']] = $m;
        }

        $this->addRuleOnlyEndpoints($modules, $linked, $plain, $mapper, $overrides);
        ksort($modules, SORT_STRING);

        return new ScopeCatalog(array_values($modules), $raw->source(), $raw->importedAt());
    }

    /**
     * URL rules of the API (route map) that no OpenAPI operation documents: they are
     * real routes the guard protects, so they are listed too (source "rules"), under the
     * module the guard derives from the route, with the rule's URL as their path.
     *
     * @param array<string,array<string,mixed>> $modules module key => module (changed)
     * @param array<string,true> $linked "version VERB route" already in the catalog
     * @param array<string,array{scope:?string}> $overrides
     */
    private function addRuleOnlyEndpoints(array &$modules, array $linked, ScopeMapper $plain, ScopeMapper $mapper, array $overrides): void
    {
        foreach ($this->store->routeMap() as $r) {
            $version = (string) $r['version'];
            $verb = strtoupper((string) $r['verb']);
            $route = (string) $r['route'];
            $key = strtolower($version . ' ' . $verb . ' ' . $route);
            if (isset($linked[$key])) {
                continue;
            }
            $linked[$key] = true;
            $base = $plain->required($route, $verb);
            if ($base === '') {
                continue;
            }
            $module = strtolower(explode('/', trim($route, '/'))[0]);
            if (!isset($modules[$module])) {
                $modules[$module] = ['module' => $module, 'name' => $module, 'description' => '', 'endpoints' => []];
            }
            $o = $overrides[strtolower($route)] ?? null;
            $parts = explode('/', trim((string) $r['pattern'], '/'));
            $e = [
                'version' => $version,
                'method' => $verb,
                'path' => '/' . ($version !== '' ? $version . '/' : '') . 'index.php/' . trim((string) $r['pattern'], '/'),
                'summary' => '',
                'description' => '',
                'scope' => $mapper->required($route, $verb),
                'tags' => [],
                'deprecated' => false,
                'source' => 'rules',
                'route' => $route,
                'base_scope' => $base,
                'override' => ($o !== null && $o['scope'] !== null) ? $o['scope'] : null,
                'reviewed' => $o !== null && $o['scope'] === null,
            ];
            $e['suspect'] = $e['override'] === null && !$e['reviewed']
                && in_array($verb, ['GET', 'HEAD', 'OPTIONS'], true)
                && substr($base, -5) === ':read'
                && WriteVerbs::suspect((string) end($parts));
            $modules[$module]['endpoints'][] = $e;
        }
    }

    /**
     * Suspected GET-writes, one per guard route (or per path while the route is unknown).
     *
     * @return array<int,array{route:?string,module:string,method:string,paths:string[],base_scope:string,suggested:string}>
     */
    public function suggestions(?ScopeCatalog $catalog = null): array
    {
        $out = [];
        foreach (($catalog ?? $this->catalog())->modules() as $m) {
            foreach ($m['endpoints'] as $e) {
                if (empty($e['suspect'])) {
                    continue;
                }
                $k = $e['route'] ?? ('path:' . $e['path']);
                if (!isset($out[$k])) {
                    $out[$k] = [
                        'route' => $e['route'],
                        'module' => (string) $m['module'],
                        'method' => (string) $e['method'],
                        'paths' => [],
                        'base_scope' => (string) $e['base_scope'],
                        'suggested' => substr((string) $e['base_scope'], 0, -5) . ':write',
                    ];
                }
                $out[$k]['paths'][] = (string) $e['path'];
            }
        }
        ksort($out, SORT_STRING);

        return array_values($out);
    }

    public function routeMapSize(): int
    {
        return count($this->store->routeMap());
    }

    /** @return array<string,array<string,mixed>> */
    public function overrides(): array
    {
        return $this->store->overrides();
    }

    /** @return array<string,string> route => scope, for ClientTokenFilter scopeOverrides (reviewed rows excluded) */
    public function exportOverrides(): array
    {
        $map = [];
        foreach ($this->store->overrides() as $route => $o) {
            if ($o['scope'] !== null) {
                $map[$route] = $o['scope'];
            }
        }

        return ScopeOverrides::validate($map);
    }

    /**
     * Set an override (scope) or mark a route as reviewed (scope null: keep the verb rule).
     *
     * @throws \InvalidArgumentException
     */
    public function setOverride(string $route, ?string $scope, string $reason, string $actor): void
    {
        $route = ScopeOverrides::route($route);
        $scope = ($scope === null || trim($scope) === '') ? null : ScopeOverrides::scope($scope);
        $reason = OpenApiCatalogParser::clean($reason, 190);
        $this->store->putOverride($route, $scope, $reason, $actor, $this->clock->now());
        $this->audit->audit(
            $scope === null ? 'scope_override_reviewed' : 'scope_override_set',
            $actor,
            null,
            mb_substr($route . ($scope === null ? ' (verb rule kept)' : ' => ' . $scope), 0, 190)
        );
    }

    public function removeOverride(string $route, string $actor): void
    {
        $route = ScopeOverrides::route($route);
        if (!isset($this->store->overrides()[$route])) {
            throw new \InvalidArgumentException('No override for this route.');
        }
        $this->store->deleteOverride($route);
        $this->audit->audit('scope_override_removed', $actor, null, mb_substr($route, 0, 190));
    }

    /**
     * Accept suggestions: only routes that are CURRENTLY suggested, with the scope the
     * server computes (module:write) or as reviewed. Nothing is applied automatically.
     *
     * @param string[] $routes
     * @return int how many were applied
     */
    public function acceptSuggestions(array $routes, bool $write, string $actor): int
    {
        $suggested = [];
        foreach ($this->suggestions() as $s) {
            if ($s['route'] !== null) {
                $suggested[$s['route']] = $s['suggested'];
            }
        }
        $n = 0;
        foreach (array_unique(array_map('strval', $routes)) as $route) {
            try {
                $route = ScopeOverrides::route($route);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if (!isset($suggested[$route])) {
                continue;
            }
            $this->setOverride($route, $write ? $suggested[$route] : null, $write ? 'suggested: GET looks like a write' : 'reviewed: read-only', $actor);
            $n++;
        }

        return $n;
    }

    /**
     * Replace the URL rule → route map.
     *
     * @param array<int,array<string,string>> $rows
     * @return array{rules:int, endpoints:int, linked:int, rules_only:int} rules_only: URL rules no OpenAPI operation documents (listed in the catalog too)
     */
    public function importRouteMap(array $rows, string $source, string $actor): array
    {
        $this->store->replaceRouteMap($rows);
        $linked = 0;
        $total = 0;
        $rulesOnly = 0;
        foreach ($this->catalog()->modules() as $m) {
            foreach ($m['endpoints'] as $e) {
                if (($e['source'] ?? '') === 'rules') {
                    $rulesOnly++;
                    continue;
                }
                $total++;
                $linked += $e['route'] !== null ? 1 : 0;
            }
        }
        $report = ['rules' => count($rows), 'endpoints' => $total, 'linked' => $linked, 'rules_only' => $rulesOnly];
        $this->audit->audit('scope_routes_imported', $actor, null, mb_substr(sprintf(
            '%s rules=%d linked=%d/%d',
            self::source($source),
            $report['rules'],
            $linked,
            $total
        ), 0, 190));

        return $report;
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
        try {
            $result = $this->parser->parseJson($json);
        } catch (CatalogImportException $e) {
            $this->refused($source, $e->getMessage(), $actor);
            throw $e;
        }
        $before = [];
        foreach ($this->store->load()->modules() as $m) {
            $before[(string) $m['module']] = true;
        }

        // The audit row is written in the same transaction as the catalog.
        $this->store->replace($result->modules(), $source, $this->clock->now(), function () use ($source, $result, $actor): void {
            $this->audit->audit('scope_catalog_imported', $actor, null, mb_substr(sprintf(
                '%s modules=%d endpoints=%d skipped=%d',
                $source,
                count($result->modules()),
                $result->endpointCount(),
                $result->skippedCount()
            ), 0, 190));
        });
        $catalog = $this->catalog();
        $suggestions = $this->suggestions($catalog);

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
            'suggestion_count' => count($suggestions),
            'suggestions' => array_slice($suggestions, 0, 50),
        ];

        return $report;
    }

    /** Audit an import that was refused (bad file, too large …): who tried what, and why. */
    public function refused(string $source, string $reason, string $actor): void
    {
        $this->audit->audit('scope_catalog_import_refused', $actor, null, mb_substr(self::source($source) . ' ' . $reason, 0, 190));
    }

    /**
     * A short label for where the document came from. Credentials (user:password@, up to
     * the LAST "@" of the authority), query and fragment are removed BEFORE the text is
     * cut to length, so no part of a password can survive.
     */
    public static function source(string $source): string
    {
        $source = (string) preg_replace('#//[^/?\#]*@#', '//', $source);
        $source = (string) preg_replace('/[?#].*$/s', '', $source);
        $source = OpenApiCatalogParser::clean($source, 120);

        return $source === '' ? 'unknown' : $source;
    }
}
