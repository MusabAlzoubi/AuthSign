<?php

namespace common\components;

use yii\base\InvalidConfigException;

/**
 * Wires the AuthSign application-token guard into Hakeem API.
 *
 * The guard verifies every request's application token (ES256 JWT) locally —
 * no network call on the request path. Patient/user authorization stays in the
 * API (VistA token, RBAC, patient checks).
 *
 * Usage — at the end of each API version's config/main.php:
 *   return AuthSignGuard::attach($config, 'v1');
 *
 * Settings (later values win):
 *   1. common/config/params.php['authsign']   — defaults, no secrets
 *   2. common/config/authsign-local.php        — git-ignored, local/server values
 *   3. AUTHSIGN_* environment variables
 *
 * mode: off | report (log only, never block) | enforce
 */
final class AuthSignGuard
{
    private const MODES = ['off', 'report', 'enforce'];

    private const ENV_MAP = [
        'AUTHSIGN_MODE'                   => 'mode',
        'AUTHSIGN_ISSUER'                 => 'issuer',
        'AUTHSIGN_AUDIENCE'               => 'audience',
        'AUTHSIGN_HEADER'                 => 'header',
        'AUTHSIGN_JWKS_URL'               => 'jwksUrl',
        'AUTHSIGN_REVOCATIONS_URL'        => 'revocationsUrl',
        'AUTHSIGN_SCOPE_OVERRIDES_FILE'   => 'scopeOverridesFile',
        'AUTHSIGN_ALLOW_INSECURE'         => 'allowInsecure',
        'AUTHSIGN_AUTOLOAD'               => 'autoload',
        'AUTHSIGN_REPORTER_CLIENT_ID'     => 'reporterClientId',
        'AUTHSIGN_REPORTER_CLIENT_SECRET' => 'reporterClientSecret',
    ];


    /** @var array<string,mixed>|null */
    private static $cfg;

    /**
     * Inserts the guard into a Yii application config and returns it.
     *
     * Placement rules:
     * - After 'components' so the cache is ready when the filter starts.
     * - Before 'on beforeAction' so the app token is checked before the VistA check.
     */
    public static function attach(array $config, string $apiVersion): array
    {
        $config = self::maskTokenHeaders($config);

        $filter = self::buildFilter($apiVersion);
        if ($filter === null) {
            return $config; // mode = off
        }

        $filter['scopeOverrides'] = array_merge(
            self::writeOnlyRoutes($config),
            self::overridesFromFile($filter),
            (array) ($filter['scopeOverrides'] ?? [])
        );

        if ($filter['mode'] === 'enforce') {
            $existing = $config['on beforeRequest'] ?? null;
            $config['on beforeRequest'] = static function ($event) use ($existing): void {
                self::dropBodyOnSafeRequest();
                if ($existing !== null) {
                    ($existing)($event);
                }
            };
        }

        return self::insertBefore($config, 'on beforeAction', 'as authsign', $filter);
    }

    /** Is the guard active (report or enforce)? */
    public static function enabled(): bool
    {
        return self::config()['mode'] !== 'off';
    }

    /** Name of the header that carries the application token. */
    public static function tokenHeader(): string
    {
        return self::config()['header'];
    }

    /**
     * Drops the request body on GET / HEAD / OPTIONS.
     * Prevents a read-scoped client from smuggling write data through Yii's body parser.
     */
    public static function dropBodyOnSafeRequest(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $request = \Yii::$app->request;
        if ($request->getRawBody() === '' && $_POST === []) {
            return;
        }
        \Yii::warning('AuthSign: dropped body on ' . $method . ' (' . $request->getPathInfo() . ')', 'authsign');
        $request->setRawBody('');
        $request->setBodyParams([]);
        $_POST = [];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Builds the ClientTokenFilter config, or null when mode is "off".
     * Throws (fail-closed) if the guard is on but misconfigured.
     */
    private static function buildFilter(string $apiVersion): ?array
    {
        $cfg = self::config();
        if ($cfg['mode'] === 'off') {
            return null;
        }

        self::loadPackage($cfg['autoload']);

        if ($cfg['issuer'] === '') {
            throw new InvalidConfigException('AuthSign: AUTHSIGN_ISSUER is not set.');
        }
        $issuer = rtrim($cfg['issuer'], '/');

        $filter = [
            'class'          => \AuthSign\Yii\ClientTokenFilter::class,
            'mode'           => $cfg['mode'],
            'issuer'         => $issuer,
            'audience'       => $cfg['audience'],
            'jwksUrl'        => $cfg['jwksUrl'] ?: $issuer . '/.well-known/jwks.json',
            'revocationsUrl' => $cfg['revocationsUrl'] ?: $issuer . '/oauth/revocations',
            'header'         => $cfg['header'],
            'public'         => $cfg['public'],
            'cache'          => $cfg['cache'],
            'allowInsecure'  => $cfg['allowInsecure'],
        ];

        if ($cfg['scopeOverridesFile'] !== '') {
            $filter['scopeOverridesFile'] = $cfg['scopeOverridesFile'];
        }

        $reporter = self::buildDenyReporter($issuer, $cfg, $apiVersion);
        if ($reporter !== null) {
            $filter['denyReporter'] = $reporter;
        }

        return $filter;
    }

    private static function buildDenyReporter(string $issuer, array $cfg, string $apiVersion): ?array
    {
        if ($cfg['reporterClientId'] === '' || $cfg['reporterClientSecret'] === '') {
            return null;
        }
        return [
            'url'           => $issuer . '/guard/events',
            'tokenProvider' => new \AuthSign\Yii\AuthClient([
                'tokenUrl'      => $issuer . '/oauth/token',
                'clientId'      => $cfg['reporterClientId'],
                'clientSecret'  => $cfg['reporterClientSecret'],
                'scope'         => 'authsign/guard/report',
                'cache'         => $cfg['cache'],
                'allowInsecure' => $cfg['allowInsecure'],
            ]),
            'api'        => $cfg['audience'],
            'apiVersion' => $apiVersion,
        ];
    }

    /**
     * Routes declared ONLY with unsafe verbs (POST/PUT/PATCH/DELETE) get a
     * "module:write" scope override. Routes also reachable with GET keep the
     * transport-verb rule so a plain GET still needs only module:read.
     *
     * @return array<string,string>
     */
    private static function writeOnlyRoutes(array $config): array
    {
        $rules      = (array) ($config['components']['urlManager']['rules'] ?? []);
        $routeVerbs = [];

        foreach ($rules as $key => $rule) {
            [$route, $verbs] = self::parseUrlRule($key, $rule);
            if ($route === null) {
                continue;
            }
            $route = strtolower(trim($route, '/'));
            $routeVerbs[$route] = array_merge($routeVerbs[$route] ?? [], $verbs ?: ['*']);
        }

        $safeVerbs = ['GET', 'HEAD', 'OPTIONS', '*'];
        $result    = [];

        foreach ($routeVerbs as $route => $verbs) {
            if (array_intersect($verbs, $safeVerbs) !== []) {
                continue; // reachable safely → transport-verb rule applies
            }
            try {
                $route = \AuthSign\Scope\ScopeOverrides::route($route);
            } catch (\InvalidArgumentException $_e) {
                continue; // routes with <placeholders> are skipped
            }
            $result[$route] = explode('/', $route)[0] . ':write';
        }

        return $result;
    }

    /**
     * @param  mixed $key
     * @param  mixed $rule
     * @return array{0: string|null, 1: string[]}  [route, verbs]
     */
    private static function parseUrlRule($key, $rule): array
    {
        $vp = 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS'; // verb pattern

        if (is_string($key) && is_string($rule)) {
            if (preg_match("/^((?:(?:$vp),)*(?:$vp))\\s+/", $key, $m)) {
                return [$rule, explode(',', $m[1])];
            }
            return [$rule, []];
        }

        if (is_array($rule) && isset($rule['route']) && is_string($rule['route'])) {
            if (isset($rule['verb'])) {
                return [$rule['route'], array_map('strtoupper', (array) $rule['verb'])];
            }
            $pattern = (string) ($rule['pattern'] ?? '');
            if (preg_match("/^((?:(?:$vp),)*(?:$vp))\\s+/", $pattern, $m)) {
                return [$rule['route'], explode(',', $m[1])];
            }
            return [$rule['route'], []];
        }

        return [null, []];
    }

    private static function overridesFromFile(array $filter): array
    {
        $file = $filter['scopeOverridesFile'] ?? '';
        if ($file === '') {
            return [];
        }
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new InvalidConfigException('AuthSign: cannot read scope overrides file: ' . $file);
        }
        try {
            return \AuthSign\Scope\ScopeOverrides::fromJson($json);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigException('AuthSign: invalid scope overrides file: ' . $e->getMessage());
        }
    }

    /** Adds the app-token header to Yii's log maskVars so it is never written to logs. */
    private static function maskTokenHeaders(array $config): array
    {
        $targets = $config['components']['log']['targets'] ?? null;
        if (!is_array($targets)) {
            return $config;
        }

        $header = self::config()['header'];
        $mask   = [
            '_SERVER.HTTP_AUTHORIZATION',
            '_SERVER.PHP_AUTH_USER',
            '_SERVER.PHP_AUTH_PW',
            '_SERVER.HTTP_' . strtoupper(str_replace('-', '_', $header)),
            '_SERVER.HTTP_WEBAUTHORIZATION',
            '_SERVER.HTTP_WEB_AUTHORIZATION',
        ];

        foreach ($targets as $i => $target) {
            if (is_array($target)) {
                $existing = (array) ($target['maskVars'] ?? []);
                $config['components']['log']['targets'][$i]['maskVars'] =
                    array_values(array_unique(array_merge($existing, $mask)));
            }
        }

        return $config;
    }

    /**
     * Inserts [$insertKey => $insertValue] immediately before $beforeKey in $array.
     * Waits until 'components' has been seen first (placement rule).
     * Appends at the end if $beforeKey is never found.
     */
    private static function insertBefore(array $array, string $beforeKey, string $insertKey, $insertValue): array
    {
        $result         = [];
        $inserted       = false;
        $seenComponents = false;

        foreach ($array as $k => $v) {
            $seenComponents = $seenComponents || $k === 'components';
            if (!$inserted && $seenComponents && $k === $beforeKey) {
                $result[$insertKey] = $insertValue;
                $inserted = true;
            }
            $result[$k] = $v;
        }

        if (!$inserted) {
            $result[$insertKey] = $insertValue;
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }

        $params = require __DIR__ . '/../config/params.php';
        $cfg    = (array) ($params['authsign'] ?? []);

        $localFile = __DIR__ . '/../config/authsign-local.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            if (is_array($local)) {
                $cfg = array_merge($cfg, $local);
            }
        }

        foreach (self::ENV_MAP as $envVar => $settingKey) {
            $value = getenv($envVar);
            if ($value !== false && $value !== '') {
                $cfg[$settingKey] = $value;
            }
        }

        $cfg += [
            'mode'                 => 'off',
            'issuer'               => '',
            'audience'             => 'hakeem-api',
            'header'               => 'webauthorization',
            'jwksUrl'              => '',
            'revocationsUrl'       => '',
            'public'               => [],
            'cache'                => 'cache',
            'scopeOverridesFile'   => '',
            'allowInsecure'        => false,
            'autoload'             => '',
            'reporterClientId'     => '',
            'reporterClientSecret' => '',
        ];

        $cfg['mode'] = strtolower(trim((string) $cfg['mode']));
        if (!in_array($cfg['mode'], self::MODES, true)) {
            throw new InvalidConfigException('AuthSign: mode must be off, report, or enforce.');
        }

        $stringKeys = ['issuer', 'audience', 'header', 'jwksUrl', 'revocationsUrl',
                       'scopeOverridesFile', 'autoload', 'reporterClientId', 'reporterClientSecret'];
        foreach ($stringKeys as $key) {
            $cfg[$key] = trim((string) $cfg[$key]);
        }

        $cfg['allowInsecure'] = filter_var($cfg['allowInsecure'], FILTER_VALIDATE_BOOLEAN);
        $cfg['public']        = array_values(array_filter(array_map('strval', (array) $cfg['public'])));

        return self::$cfg = $cfg;
    }

    private static function loadPackage(string $autoload): void
    {
        if (class_exists(\AuthSign\Yii\ClientTokenFilter::class)) {
            return;
        }
        if ($autoload !== '' && is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(\AuthSign\Yii\ClientTokenFilter::class)) {
            throw new InvalidConfigException(
                'AuthSign: package not installed. Run: composer require musab/authsign  (or set AUTHSIGN_AUTOLOAD).'
            );
        }
    }
}
