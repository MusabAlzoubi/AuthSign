<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Scope\ScopeOverrides;

/**
 * Links the catalog's URL paths to the routes the guard sees.
 *
 * A Yii2 API maps URLs to Yii routes with urlManager rules in each version's
 * modules/<M>/config/main.php, e.g. 'GET Orders/removeItem' => 'orders/item/remove-item'.
 * The guard (ClientTokenFilter) gets $action->getUniqueId() — the right-hand side —
 * so overrides must be keyed by it, and the OpenAPI document only has the URL.
 *
 * The rules are read as TEXT with a regular expression: the config files are never
 * included or executed (they also hold DB credentials; nothing but rule lines is
 * kept). Rules with <params> are skipped (the catalog has no templated paths to
 * match them against).
 */
final class UrlRuleRouteMap
{
    private const VERB = '(?:GET|POST|PUT|DELETE|PATCH|HEAD|OPTIONS)';
    private const VERSION_DIR = '/^v\d+(?:_\d+)*$/';
    private const MAX_FILE = 1048576;
    private const MAX_ROWS = 20000;

    /**
     * @return array{rows:array<int,array{version:string,verb:string,pattern:string,route:string}>, skipped:int}
     */
    public static function parse(string $source, string $version): array
    {
        $rows = [];
        $skipped = 0;
        $re = "/'(" . self::VERB . "(?:\\s*,\\s*" . self::VERB . ")*)\\s+([^'\\s]+)'\\s*=>\\s*'([^']+)'/";
        if (preg_match_all($re, $source, $m, PREG_SET_ORDER) === false) {
            return ['rows' => [], 'skipped' => 0];
        }
        foreach ($m as $hit) {
            $pattern = trim($hit[2], '/');
            try {
                $route = ScopeOverrides::route($hit[3]);
            } catch (\InvalidArgumentException $e) {
                $skipped++;
                continue;
            }
            if ($pattern === '' || strpos($pattern, '<') !== false || strlen($pattern) > 300) {
                $skipped++;
                continue;
            }
            foreach (preg_split('/\s*,\s*/', $hit[1]) ?: [] as $verb) {
                $rows[] = ['version' => $version, 'verb' => strtoupper($verb), 'pattern' => $pattern, 'route' => $route];
            }
        }

        return ['rows' => $rows, 'skipped' => $skipped];
    }

    /**
     * Read every <root>/<version>/modules/<M>/config/main.php.
     *
     * @return array{rows:array<int,array<string,string>>, files:int, skipped:int}
     * @throws \RuntimeException
     */
    public static function fromDirectory(string $root): array
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            throw new \RuntimeException('Not a directory.');
        }
        $rows = [];
        $files = 0;
        $skipped = 0;
        foreach (glob($root . '/*/modules/*/config/main.php') ?: [] as $file) {
            $version = basename(dirname($file, 4));
            if (preg_match(self::VERSION_DIR, $version) !== 1 || is_link($file) || filesize($file) > self::MAX_FILE) {
                continue;
            }
            $r = self::parse((string) file_get_contents($file), $version);
            $rows = array_merge($rows, $r['rows']);
            $skipped += $r['skipped'];
            $files++;
            if (count($rows) > self::MAX_ROWS) {
                throw new \RuntimeException('Too many URL rules (limit ' . self::MAX_ROWS . ').');
            }
        }
        if ($files === 0) {
            throw new \RuntimeException('No <version>/modules/*/config/main.php files found.');
        }

        return ['rows' => $rows, 'files' => $files, 'skipped' => $skipped];
    }

    /**
     * @param array<int,array<string,string>> $rows
     * @return array<string,string> "version VERB pattern" (lowercased) => route
     */
    public static function index(array $rows): array
    {
        $index = [];
        foreach ($rows as $r) {
            $key = strtolower($r['version'] . ' ' . $r['verb'] . ' ' . $r['pattern']);
            $index[$key] = $index[$key] ?? (string) $r['route']; // first rule wins, as in Yii
        }

        return $index;
    }

    /**
     * Route for a catalog endpoint. Yii rules match case-sensitively by default; the
     * lookup here is case-insensitive, which only matters if two rules differ by case.
     *
     * @param array<string,string> $index
     */
    public static function resolve(array $index, string $version, string $method, string $urlRoute): ?string
    {
        return $index[strtolower($version . ' ' . $method . ' ' . trim($urlRoute, '/'))] ?? null;
    }
}
