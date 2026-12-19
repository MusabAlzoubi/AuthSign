<?php

declare(strict_types=1);

namespace AuthSign\Yii;

use AuthSign\Guard\JwksProvider;
use AuthSign\Guard\ResourceGuard;
use AuthSign\Guard\RevocationList;
use AuthSign\Client\Http\CurlHttpClient;
use AuthSign\Scope\ScopeMapper;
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
    /** @var array<string,string> exact "route" => required scope overrides */
    public $scopeOverrides = [];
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
        $method = Yii::$app->request->getMethod();
        $result = $this->guard()->check($route, $method, $this->readHeader());

        if ($result->allowed()) {
            // Expose the verified client to the app (e.g. for logging/audit).
            if ($result->claims() !== null) {
                Yii::$app->params['authSignClaims'] = $result->claims();
            }
            return true;
        }

        if ($this->mode === 'report') {
            Yii::warning(sprintf(
                'AuthSign would reject %s: %s (%s)',
                $route,
                $result->error(),
                $result->description()
            ), 'authsign');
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
                new ScopeMapper($this->scopeOverrides),
                (string) $this->issuer,
                (string) $this->audience,
                $this->public,
                (int) $this->leeway
            );
        }

        return $this->guard;
    }
}
