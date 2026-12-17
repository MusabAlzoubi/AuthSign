<?php

declare(strict_types=1);

namespace AuthSign\Yii;

use AuthSign\Client\CachingTokenClient;
use AuthSign\Client\Http\CurlHttpClient;
use AuthSign\Client\Lock;
use AuthSign\Client\NullLock;
use AuthSign\Client\TokenProvider;
use AuthSign\Yii\Cache\YiiCacheAdapter;
use AuthSign\Yii\Lock\YiiMutexLock;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Yii application component that gives a project a valid client token on demand.
 *
 * Register it and call `Yii::$app->authSign->token()` before an outbound API call;
 * it fetches one token per application and caches it, replacing the old
 * per-session TokenManagement entirely.
 *
 * Config example (common/config/main.php):
 *   'authSign' => [
 *       'class'        => \AuthSign\Yii\AuthClient::class,
 *       'tokenUrl'     => getenv('AUTH_TOKEN_URL'),
 *       'clientId'     => getenv('AUTH_CLIENT_ID'),
 *       'clientSecret' => getenv('AUTH_CLIENT_SECRET'),
 *       'scope'        => 'hakeemi:read hakeemi:write certificate:read',
 *       'cache'        => 'cache',   // a cache component id
 *       'mutex'        => 'mutex',   // optional, for cross-worker single-flight
 *   ],
 */
class AuthClient extends Component implements TokenProvider
{
    /** @var string the issuer token endpoint, e.g. https://auth.hakeem.internal/oauth/token */
    public $tokenUrl;
    /** @var string */
    public $clientId;
    /** @var string */
    public $clientSecret;
    /** @var string space-delimited default scope */
    public $scope = '';
    /** @var string cache component id (or set $cacheComponent) */
    public $cache = 'cache';
    /** @var string|null mutex component id for single-flight refresh */
    public $mutex;
    /** @var int renew this many seconds before expiry */
    public $refreshSkew = 60;
    /** @var int HTTP timeout in seconds */
    public $timeout = 3;
    /** @var bool allow http:// to the issuer (dev only) */
    public $allowInsecure = false;

    private ?CachingTokenClient $client = null;

    public function init(): void
    {
        parent::init();
        foreach (['tokenUrl', 'clientId', 'clientSecret'] as $required) {
            if (empty($this->$required)) {
                throw new InvalidConfigException("AuthClient: '{$required}' must be set.");
            }
        }
    }

    public function token(?string $scope = null): string
    {
        return $this->client()->token($scope);
    }

    public function forget(?string $scope = null): void
    {
        $this->client()->forget($scope);
    }

    private function client(): CachingTokenClient
    {
        if ($this->client === null) {
            $cache = new YiiCacheAdapter(Yii::$app->get($this->cache));
            $lock = $this->lock();
            $this->client = new CachingTokenClient(
                new CurlHttpClient($this->allowInsecure),
                $cache,
                (string) $this->tokenUrl,
                (string) $this->clientId,
                (string) $this->clientSecret,
                (string) $this->scope,
                (int) $this->refreshSkew,
                (int) $this->timeout,
                $lock
            );
        }

        return $this->client;
    }

    private function lock(): Lock
    {
        if ($this->mutex !== null) {
            return new YiiMutexLock(Yii::$app->get($this->mutex));
        }

        return new NullLock();
    }
}
