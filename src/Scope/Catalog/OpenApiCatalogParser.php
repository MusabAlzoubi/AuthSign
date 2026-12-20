<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

use AuthSign\Scope\ScopeMapper;

/**
 * Turns an OpenAPI 3.x (or Swagger 2.0) document — e.g. the protected API's swagger.json —
 * into a scope catalog: one entry per module with its endpoints and the scope each
 * one needs.
 *
 * The document is UNTRUSTED input. It is only decoded (size and nesting limits),
 * read as data and copied into short, cleaned strings; nothing in it is executed,
 * fetched or rendered here. Callers must still escape every value they display.
 *
 * Module key = the path segment after `index.php/` (else the first segment after an
 * optional version prefix), lowercased: the same rule {@see ScopeMapper} applies to
 * the Yii route, so the catalog and the guard agree on the module. The required
 * scope of each endpoint comes from the real ScopeMapper (verb → read/write and any
 * per-route overrides).
 */
final class OpenApiCatalogParser
{
    /** Display order (as Swagger UI lists them). */
    public const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

    /** Same module pattern the admin service enforces for scopes. */
    public const MODULE_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';
    public const SCOPE_PATTERN = '/^[a-z0-9][a-z0-9_-]*:(read|write)$/';

    private const MAX_PATH = 300;
    private const MAX_MODULE = 64;
    private const MAX_SUMMARY = 200;
    private const MAX_DESCRIPTION = 500;
    private const MAX_TAG = 60;
    private const MAX_TAGS = 5;
    private const MAX_REPORTED = 100;
    /** Bounds that keep json_decode() of a hostile file well under memory_limit=128M (QA-SP-04). */
    private const MAX_CONTAINERS = 100000;
    private const MAX_VALUES = 200000;
    private const MAX_PATHS = 20000;
    private const VERSION_PATTERN = '/^v\d+(?:[._]\d+)*$/i';

    private ScopeMapper $mapper;
    private int $maxBytes;
    private int $maxDepth;
    private int $maxEndpoints;
    private int $maxModules;

    public function __construct(
        ?ScopeMapper $mapper = null,
        int $maxBytes = 3145728,
        int $maxDepth = 64,
        int $maxEndpoints = 5000,
        int $maxModules = 500
    ) {
        $this->mapper = $mapper ?? new ScopeMapper();
        $this->maxBytes = max(1024, $maxBytes);
        $this->maxDepth = max(8, $maxDepth);
        $this->maxEndpoints = max(1, $maxEndpoints);
        $this->maxModules = max(1, $maxModules);
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /** @throws CatalogImportException */
    public function parseJson(string $json): CatalogParseResult
    {
        if (strlen($json) > $this->maxBytes) {
            throw new CatalogImportException(sprintf('The file is too large (limit %d KB).', intdiv($this->maxBytes, 1024)));
        }
        if (strncmp($json, "\xEF\xBB\xBF", 3) === 0) {
            $json = substr($json, 3);
        }
        if (trim($json) === '') {
            throw new CatalogImportException('The file is empty.');
        }
        // Cheap upper bounds before decoding (characters inside strings count too, so
        // these over-estimate): a small file of tiny values must not explode in memory.
        if (substr_count($json, '{') + substr_count($json, '[') > self::MAX_CONTAINERS) {
            throw new CatalogImportException(sprintf('The JSON has too many objects or arrays (limit %d).', self::MAX_CONTAINERS));
        }
        if (substr_count($json, ',') > self::MAX_VALUES) {
            throw new CatalogImportException(sprintf('The JSON has too many values (limit %d).', self::MAX_VALUES));
        }
        $doc = json_decode($json, true, $this->maxDepth);
        if (json_last_error() === JSON_ERROR_DEPTH) {
            throw new CatalogImportException(sprintf('The JSON is nested too deeply (limit %d levels).', $this->maxDepth));
        }
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new CatalogImportException('The file is not valid JSON.');
        }
        if (!is_array($doc)) {
            throw new CatalogImportException('The file is not an OpenAPI document (expected a JSON object).');
        }

        return $this->parse($doc);
    }

    /**
     * @param array<mixed> $doc a decoded OpenAPI document
     * @throws CatalogImportException
     */
    public function parse(array $doc): CatalogParseResult
    {
        $isOpenApi = isset($doc['openapi']) && is_string($doc['openapi']) && preg_match('/^3\.\d+(\.\d+)?$/', $doc['openapi']) === 1;
        $isSwagger = isset($doc['swagger']) && $doc['swagger'] === '2.0';
        if (!$isOpenApi && !$isSwagger) {
            throw new CatalogImportException('The file is not an OpenAPI 3.x or Swagger 2.0 document (no "openapi"/"swagger" version).');
        }
        if (!isset($doc['paths']) || !is_array($doc['paths']) || self::isList($doc['paths'])) {
            throw new CatalogImportException('The document has no "paths" object.');
        }
        if (count($doc['paths']) > self::MAX_PATHS) {
            throw new CatalogImportException(sprintf('Too many paths (limit %d).', self::MAX_PATHS));
        }

        $tagDescriptions = [];
        foreach (is_array($doc['tags'] ?? null) ? $doc['tags'] : [] as $tag) {
            if (is_array($tag) && isset($tag['name']) && is_string($tag['name'])) {
                $tagDescriptions[strtolower(self::clean($tag['name'], self::MAX_TAG))] = self::clean(
                    is_string($tag['description'] ?? null) ? $tag['description'] : '',
                    self::MAX_DESCRIPTION
                );
            }
        }

        $result = new CatalogParseResult();
        $seen = [];
        /** @var array<string,array<string,mixed>> $modules */
        $modules = [];
        /** @var array<string,array<string,int>> $segmentNames module => original-case segment => count */
        $segmentNames = [];

        foreach ($doc['paths'] as $rawPath => $item) {
            $path = (string) $rawPath;
            $where = self::clean($path, self::MAX_PATH);
            if (!is_array($item)) {
                $result->skip($where, '', 'path item is not an object');
                continue;
            }
            $route = self::splitPath($path);
            if (is_string($route)) {
                $result->skip($where, '', $route);
                continue;
            }
            [$version, $segment, $routeString, $hasAction] = $route;
            $module = strtolower($segment);

            $any = false;
            foreach ($item as $method => $op) {
                $method = strtolower((string) $method);
                if (!in_array($method, self::METHODS, true)) {
                    continue; // parameters, summary, servers, $ref, vendor keys like module_name …
                }
                $any = true;
                $upper = strtoupper($method);
                if (!is_array($op)) {
                    $result->skip($where, $upper, 'operation is not an object');
                    continue;
                }
                $key = $upper . ' ' . strtolower($path);
                if (isset($seen[$key])) {
                    $result->skip($where, $upper, 'duplicate of ' . $seen[$key]);
                    continue;
                }
                $scope = $this->mapper->required($routeString, $upper);
                if (preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
                    $result->skip($where, $upper, 'no valid scope for this route');
                    continue;
                }
                if ($result->endpointCount() >= $this->maxEndpoints) {
                    throw new CatalogImportException(sprintf('Too many operations (limit %d).', $this->maxEndpoints));
                }
                if (!isset($modules[$module])) {
                    if (count($modules) >= $this->maxModules) {
                        throw new CatalogImportException(sprintf('Too many modules (limit %d).', $this->maxModules));
                    }
                    $modules[$module] = ['module' => $module, 'name' => '', 'description' => '', 'endpoints' => [], 'tags' => []];
                }
                $seen[$key] = $upper . ' ' . $where;

                $tags = [];
                foreach (is_array($op['tags'] ?? null) ? $op['tags'] : [] as $tag) {
                    if (is_string($tag) && count($tags) < self::MAX_TAGS) {
                        $t = self::clean($tag, self::MAX_TAG);
                        if ($t !== '') {
                            $tags[] = $t;
                            $modules[$module]['tags'][$t] = ($modules[$module]['tags'][$t] ?? 0) + 1;
                        }
                    }
                }
                if ($tags === []) {
                    $result->warn($where, $upper, 'no tags');
                }
                if (!$hasAction) {
                    $result->warn($where, $upper, 'no action after the module');
                }

                $modules[$module]['endpoints'][] = [
                    'version' => $version,
                    'method' => $upper,
                    'path' => $where,
                    'summary' => self::clean(is_string($op['summary'] ?? null) ? $op['summary'] : '', self::MAX_SUMMARY),
                    'description' => self::clean(is_string($op['description'] ?? null) ? $op['description'] : '', self::MAX_DESCRIPTION),
                    'scope' => $scope,
                    'tags' => $tags,
                    'deprecated' => ($op['deprecated'] ?? false) === true,
                ];
                $segmentNames[$module][$segment] = ($segmentNames[$module][$segment] ?? 0) + 1;
                $result->countEndpoint($version);
            }
            if (!$any) {
                $result->skip($where, '', 'no HTTP operations');
            }
        }

        if ($modules === []) {
            throw new CatalogImportException('No usable operations were found in the document.');
        }

        ksort($modules, SORT_STRING);
        $order = array_flip(self::METHODS);
        $out = [];
        foreach ($modules as $key => $m) {
            $m['name'] = self::displayName((string) $key, $m['tags'], $segmentNames[$key] ?? []);
            $m['description'] = $tagDescriptions[strtolower($m['name'])] ?? '';
            unset($m['tags']);
            usort($m['endpoints'], static function (array $a, array $b) use ($order): int {
                return [$a['path'], $order[strtolower($a['method'])]] <=> [$b['path'], $order[strtolower($b['method'])]];
            });
            $out[] = $m;
        }
        $result->setModules($out);

        return $result;
    }

    /**
     * @return array{0:string,1:string,2:string,3:bool}|string [version, module segment,
     *         URL route (after index.php/ or the version), has an action] or the reason to skip
     */
    public static function splitPath(string $path)
    {
        if ($path === '' || $path[0] !== '/') {
            return 'path does not start with "/"';
        }
        if (strlen($path) > self::MAX_PATH) {
            return 'path is too long';
        }
        if (preg_match('#^[A-Za-z0-9._~{}/-]+$#', $path) !== 1) {
            return 'path has unexpected characters';
        }
        $segments = array_values(array_filter(explode('/', $path), static function (string $s): bool {
            return $s !== '';
        }));
        foreach ($segments as $s) {
            if ($s === '.' || $s === '..') {
                return 'path has a dot segment';
            }
        }
        $version = '';
        if (isset($segments[0]) && preg_match(self::VERSION_PATTERN, $segments[0]) === 1) {
            $version = $segments[0];
        }
        $start = null;
        foreach ($segments as $i => $s) {
            if (strtolower($s) === 'index.php') {
                $start = $i + 1;
                break;
            }
        }
        if ($start === null) {
            $start = $version !== '' ? 1 : 0;
        }
        $rest = array_slice($segments, $start);
        if ($rest === []) {
            return 'no module segment';
        }
        $segment = $rest[0];
        if (strlen($segment) > self::MAX_MODULE || preg_match(self::MODULE_PATTERN, strtolower($segment)) !== 1) {
            return 'module segment is not a valid scope module';
        }

        return [$version, $segment, implode('/', $rest), count($rest) > 1];
    }

    /**
     * A declared tag that equals the module key (any case) is the best label, e.g.
     * "SickLeave" for sickleave; else the most common spelling of the path segment.
     *
     * @param array<string,int> $tags
     * @param array<string,int> $segments
     */
    private static function displayName(string $key, array $tags, array $segments): string
    {
        arsort($tags);
        foreach ($tags as $tag => $_) {
            if (strtolower((string) $tag) === $key) {
                return (string) $tag;
            }
        }
        arsort($segments);
        foreach ($segments as $segment => $_) {
            return (string) $segment;
        }

        return $key;
    }

    /** A non-empty JSON array (list), checked without allocating (QA-SP-04). */
    private static function isList(array $a): bool
    {
        if ($a === []) {
            return false;
        }
        $i = 0;
        foreach ($a as $k => $_) {
            if ($k !== $i++) {
                return false;
            }
        }

        return true;
    }

    /**
     * One line of plain text: control and bidi-override characters become spaces,
     * whitespace is collapsed, the result is cut to $max characters. (Escaping for
     * HTML is the renderer's job; this only keeps stored values short and tidy.)
     */
    public static function clean(string $value, int $max): string
    {
        if (strlen($value) > $max * 4 + 64) {
            $value = mb_strcut($value, 0, $max * 4 + 64, 'UTF-8'); // bound the regex work below
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        $value = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value, 'UTF-8') > $max) {
            $value = rtrim(mb_substr($value, 0, $max - 1, 'UTF-8')) . '…';
        }

        return $value;
    }
}
