<?php

declare(strict_types=1);

namespace AuthSign\Yii;

use AuthSign\Client\TokenProvider;
use AuthSign\Guard\DenyReporter;
use AuthSign\Guard\GuardResult;
use AuthSign\Guard\JwksProvider;
use AuthSign\Guard\ResourceGuard;
use AuthSign\Guard\RevocationList;
use AuthSign\Client\Http\CurlHttpClient;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Scope\ScopeOverrides;
use AuthSign\Yii\Cache\YiiCacheAdapter;
use Yii;
use yii\base\ActionFilter;
use yii\base\InvalidConfigException;
use yii\web\Response;

/**
 * Yii action filter that verifies the incoming client token for Hakeem API,
 * replacing the per-request HTTP call to the old auth server.
 *
 * Attach it in a base controller's behaviors(). Modes:
 *   - off     : do nothing (kill switch)
 *   - report  : verify and log would-be rejections, but let the request through
 *               (used during migration to find clients that are not ready)
 *   - enforce : reject invalid requests with the right HTTP status
 *
 * Config example:
 *   'clientAuth' => [
 *       'class'          => \AuthSign\Yii\ClientTokenFilter::class,
 *       'issuer'         => 'https://auth.hakeem.internal',
 *       'audience'       => 'hakeem-api',
 *       'jwksUrl'        => 'https://auth.hakeem.internal/.well-known/jwks.json',
 *       'revocationsUrl' => 'https://auth.hakeem.internal/oauth/revocations', // required
 *       // 'revocation'   => false, // explicit opt-out of revocation checks (NOT recommended)
 *       'public'         => ['site/*', 'base/base/error'],
 *       'legacyHeaders'  => ['webauthorization', 'web_authorization'], // migration only
 *       'mode'           => getenv('AUTH_MODE') ?: 'enforce',
 *       // Routes whose verb does not tell the truth (e.g. a GET that deletes). Keys are
 *       // Yii routes ($action->getUniqueId(), lowercased), NOT URL paths. Export them
 *       // from the AuthSign dashboard (Scope catalog → Overrides) or
 *       // ./yii scope-catalog/overrides --format=json > overrides.json:
 *       'scopeOverridesFile' => '/etc/authsign/scope-overrides.json',
 *       // 'scopeOverrides' => ['orders/item/remove-item' => 'orders:write'], // inline, wins over the file
 *       // Optional, off by default: report denials to the issuer (dashboard → Access denied (API)).
 *       // 'denyReporter' => [
 *       //     'url'           => 'https://auth.example.internal/guard/events',
 *       //     'tokenProvider' => 'authSignReporter', // an AuthClient component with scope authsign/guard/report
 *       //     'api'           => 'example-api', 'apiVersion' => 'v1',
 *       // ],
 *   ],
 */
class ClientTokenFilter extends ActionFilter
{
    /** @var string */
    public $issuer;
    /** @var string */
    public $audience;
    /** @var string */
    public $jwksUrl;
    /** @var string|null required unless $revocation is explicitly false */
    public $revocationsUrl;
    /**
     * @var bool set to false to explicitly opt out of revocation checks. Without a
     *      revocationsUrl and without this opt-out, enforce mode refuses to start.
     */
    public $revocation = true;
    /** @var string primary token header */
    public $header = 'X-Client-Token';
    /** @var string[] header names also accepted during migration */
    public $legacyHeaders = [];
    /** @var string[] route patterns needing no token, e.g. ['site/*'] */
    public $public = [];
    /**
     * @var array<string,string> exact route => required scope overrides. The route is
     *      $action->getUniqueId() ("module/controller/action"), compared lowercased.
     */
    public $scopeOverrides = [];
    /**
     * @var string|null JSON file {"route": "module:write", …} as exported by the AuthSign
     *      dashboard; merged under $scopeOverrides. A missing or invalid file is a
     *      config error (the guard must not silently fall back to the verb rule).
     */
    public $scopeOverridesFile;

    /** @var array<string,string>|null */
    private ?array $overrides = null;
    /** @var string off|report|enforce */
    public $mode = 'enforce';
    /** @var string cache component id */
    public $cache = 'cache';
    /** @var int */
    public $leeway = 30;
    /** @var int */
    public $timeout = 3;
    /** @var bool */
    public $allowInsecure = false;
    /**
     * @var DenyReporter|array|null optional, null = off. Either a DenyReporter, or
     *      ['url' => …/guard/events, 'tokenProvider' => component id or TokenProvider,
     *       'api' => …, 'apiVersion' => …, 'maxBatch' => 50, 'maxPerMinute' => 600,
     *       'timeout' => 1, 'backoff' => 60]. It never changes the decision.
     */
    public $denyReporter;
    private ?DenyReporter $reporter = null;

    private ?ResourceGuard $guard = null;

    public function init(): void
    {
        parent::init();
        if ($this->mode === 'off') {
            return;
        }
        foreach (['issuer', 'audience', 'jwksUrl'] as $required) {
            if (empty($this->$required)) {
                throw new InvalidConfigException("ClientTokenFilter: '{$required}' must be set.");
            }
        }
        $this->overrides();
        $this->reporter = $this->buildReporter();
        if ($this->revocation !== false && empty($this->revocationsUrl)) {
            $message = "ClientTokenFilter: 'revocationsUrl' must be set (or set 'revocation' => false to opt out explicitly).";
            if ($this->mode === 'enforce') {
                throw new InvalidConfigException($message);
            }
            // report mode: keep the rollout running, but say loudly that revocation is off.
            Yii::warning($message . ' Revocation checks are disabled.', 'authsign');
        }
    }

    public function beforeAction($action): bool
    {
        if ($this->mode === 'off') {
            return true;
        }

        $route = $action->getUniqueId();
        try {
            $result = $this->guard()->check($route, $this->scopeMethod(), $this->readHeader(), $this->clientIp());
        } catch (\Throwable $e) {
            // Never let a guard/cache failure take the API down in report mode;
            // in enforce mode fail closed with a 503 (not a 500 with a stack trace).
            Yii::error('AuthSign guard error on ' . $route . ': ' . get_class($e), 'authsign');
            if ($this->mode === 'report') {
                return true;
            }
            $result = GuardResult::deny(503, 'temporarily_unavailable', 'Token verification is unavailable.')->withReason('guard_error');
            if ($this->reporter !== null) {
                $this->reporter->report($result, $route, $this->scopeMethod(), $this->clientIp());
            }
        }

        if ($result->allowed()) {
            // Expose the verified client to the app (e.g. for logging/audit).
            if ($result->claims() !== null) {
                Yii::$app->params['authSignClaims'] = $result->claims();
            }
            return true;
        }

        // Log every rejection, in both modes (SEC-13, AS-23).
        Yii::warning($this->denyLogLine($route, $result), 'authsign');
        if ($this->mode === 'report') {
            return true;
        }

        // enforce: reject
        $response = Yii::$app->response;
        $response->statusCode = $result->status();
        $wwwAuthenticate = $result->wwwAuthenticate();
        if ($wwwAuthenticate !== null) {
            $response->headers->set('WWW-Authenticate', $wwwAuthenticate);
        }
        $response->format = Response::FORMAT_JSON;
        // Keep the shape the current API consumers already understand (auth_code),
        // alongside the standard OAuth fields.
        $response->data = array_merge($result->toErrorBody(), [
            'auth_code' => 0,
            'response_code' => $result->status(),
            'message' => $result->description(),
        ]);

        return false;
    }

    /**
     * The HTTP method used to pick the required scope (read vs write).
     *
     * Yii's Request::getMethod() honours X-Http-Method-Override, so a POST that says
     * "GET" would only need a read scope while the action still reads the POST body
     * (SEC-06). Use the real transport method instead, and if an override header is
     * present and differs, require the stricter (write) scope.
     */
    private function scopeMethod(): string
    {
        $real = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? Yii::$app->request->getMethod()));
        $override = Yii::$app->request->headers->get('X-Http-Method-Override');
        if (is_string($override) && $override !== '' && strtoupper(trim($override)) !== $real) {
            $read = ['GET', 'HEAD', 'OPTIONS'];
            if (!in_array($real, $read, true) || !in_array(strtoupper(trim($override)), $read, true)) {
                return 'POST';
            }
        }

        return $real;
    }

    /**
     * One structured line per rejection: route, status, error, method, ip, and the
     * client_id/jti read from the token payload WITHOUT verification (labelled as
     * such — the token was rejected). Never the token or header value itself.
     */
    private function denyLogLine(string $route, GuardResult $result): string
    {
        $hint = ['client_id' => null, 'jti' => null];
        $header = $this->readHeader();
        if ($header !== null && preg_match('/^Bearer\s+[^.\s]+\.([A-Za-z0-9_-]{1,4096})\./i', trim($header), $m) === 1) {
            $payload = json_decode((string) base64_decode(strtr($m[1], '-_', '+/')), true);
            if (is_array($payload)) {
                foreach (['client_id', 'jti'] as $claim) {
                    if (isset($payload[$claim]) && is_scalar($payload[$claim])) {
                        $hint[$claim] = substr((string) preg_replace('/[^\x21-\x7e]/', '?', (string) $payload[$claim]), 0, 100);
                    }
                }
            }
        }

        return sprintf(
            '%s %s',
            $this->mode === 'report' ? 'AuthSign would reject' : 'AuthSign rejected',
            json_encode([
                'event' => 'guard_denied',
                'mode' => $this->mode,
                'route' => $route,
                'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
                'status' => $result->status(),
                'error' => $result->error(),
                'reason' => $result->description(),
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                'unverified_client_id' => $hint['client_id'],
                'unverified_jti' => $hint['jti'],
            ], JSON_UNESCAPED_SLASHES)
        );
    }

    private function clientIp(): ?string
    {
        $ip = Yii::$app->request->getUserIP();

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    /**
     * @throws InvalidConfigException
     */
    private function buildReporter(): ?DenyReporter
    {
        if ($this->denyReporter === null || $this->denyReporter === false || $this->denyReporter === []) {
            return null;
        }
        if ($this->denyReporter instanceof DenyReporter) {
            return $this->denyReporter;
        }
        if (!is_array($this->denyReporter) || empty($this->denyReporter['url']) || empty($this->denyReporter['tokenProvider'])) {
            throw new InvalidConfigException("ClientTokenFilter: 'denyReporter' needs 'url' and 'tokenProvider'.");
        }
        $config = $this->denyReporter;
        $url = (string) $config['url'];
        if (strncmp($url, 'https://', 8) !== 0 && !$this->allowInsecure) {
            throw new InvalidConfigException("ClientTokenFilter: 'denyReporter.url' must be https.");
        }
        $provider = is_string($config['tokenProvider']) ? Yii::$app->get($config['tokenProvider']) : $config['tokenProvider'];
        if (!$provider instanceof TokenProvider) {
            throw new InvalidConfigException("ClientTokenFilter: 'denyReporter.tokenProvider' must be a TokenProvider (e.g. an AuthClient).");
        }
        unset($config['url'], $config['tokenProvider']);

        return new DenyReporter(
            new CurlHttpClient($this->allowInsecure),
            $url,
            $provider,
            new YiiCacheAdapter(Yii::$app->get($this->cache)),
            $config
        );
    }

    private function readHeader(): ?string
    {
        $headers = Yii::$app->request->headers;
        $value = $headers->get($this->header);
        if ($value !== null && $value !== '') {
            return $value;
        }
        foreach ($this->legacyHeaders as $name) {
            $legacy = $headers->get($name);
            if ($legacy !== null && $legacy !== '') {
                return $legacy;
            }
        }

        return null;
    }

    private function guard(): ResourceGuard
    {
        if ($this->guard === null) {
            $http = new CurlHttpClient($this->allowInsecure);
            $cache = new YiiCacheAdapter(Yii::$app->get($this->cache));
            $jwks = new JwksProvider($http, $cache, (string) $this->jwksUrl, 600, 86400, 60, (int) $this->timeout);
            $revocations = ($this->revocation === false || empty($this->revocationsUrl))
                ? RevocationList::disabled()
                : new RevocationList($http, $cache, (string) $this->revocationsUrl, 60, (int) $this->timeout);
            $this->guard = new ResourceGuard(
                $jwks,
                $revocations,
                new ScopeMapper($this->overrides()),
                (string) $this->issuer,
                (string) $this->audience,
                $this->public,
                (int) $this->leeway
            );
            $this->guard->setDenyReporter($this->reporter);
        }

        return $this->guard;
    }

    /**
     * The effective overrides: the file (if any), then the inline map on top.
     *
     * @return array<string,string>
     * @throws InvalidConfigException
     */
    public function overrides(): array
    {
        if ($this->overrides === null) {
            $map = [];
            try {
                if ($this->scopeOverridesFile !== null && $this->scopeOverridesFile !== '') {
                    $json = @file_get_contents((string) $this->scopeOverridesFile);
                    if ($json === false) {
                        throw new \InvalidArgumentException('cannot read the file');
                    }
                    $map = ScopeOverrides::fromJson($json);
                }
                $map = array_merge($map, ScopeOverrides::validate((array) $this->scopeOverrides));
            } catch (\InvalidArgumentException $e) {
                throw new InvalidConfigException('ClientTokenFilter: invalid scope overrides: ' . $e->getMessage());
            }
            $this->overrides = $map;
        }

        return $this->overrides;
    }
}
