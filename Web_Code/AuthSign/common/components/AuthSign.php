<?php

declare(strict_types=1);

namespace common\components;

use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\AdminService;
use AuthSign\Admin\AdminStore;
use AuthSign\Admin\FileAdminStore;
use AuthSign\Admin\Http\SessionPolicy;
use AuthSign\Admin\PdoAdminStore;
use AuthSign\Client\Cache\AtomicCounter;
use AuthSign\Client\Cache\Cache;
use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\Repository\PdoClientRepository;
use AuthSign\Issuer\Repository\PdoIssuedTokenStore;
use AuthSign\Issuer\Repository\PdoKeyStore;
use AuthSign\Issuer\Repository\PdoSecurityEventLog;
use AuthSign\Issuer\TokenEndpoint;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Scope\Catalog\FileScopeCatalogStore;
use AuthSign\Scope\Catalog\OpenApiCatalogParser;
use AuthSign\Scope\Catalog\PdoScopeCatalogStore;
use AuthSign\Scope\Catalog\ScopeCatalogService;
use AuthSign\Scope\Catalog\ScopeCatalogStore;
use AuthSign\Support\ClientIp;
use PDO;
use Yii;
use yii\base\Component;

/**
 * Yii component (`Yii::$app->authsign`) that wires the AuthSign core from the
 * environment, once per request. Wiring only: every decision (client
 * authentication, limits, key publication, admin rules) is made by the
 * framework-free classes under src/.
 *
 * Bootstrap errors carry only our own messages (a missing config NAME, "Database
 * connection failed.") — never a DSN, user, password or PEM — and the builders take
 * no secret as an argument, so none can appear in a trace frame.
 */
final class AuthSign extends Component
{
    private ?PDO $pdo = null;
    private ?Issuer $issuer = null;
    /** @var (Cache&AtomicCounter)|null */
    private $counters = null;
    private ?TokenEndpoint $endpoint = null;
    /** @var (AdminStore&AdminRoles)|null */
    private $adminStore = null;
    private ?AdminService $adminService = null;
    private ?ScopeCatalogService $scopeCatalog = null;

    /** Shared PDO for the issuer and the PDO admin store. @throws \RuntimeException */
    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = self::required('AUTH_DB_DSN');
            $user = self::required('AUTH_DB_USER');
            $password = self::required('AUTH_DB_PASSWORD');
            try {
                $this->pdo = new PDO($dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (\PDOException $e) {
                throw new \RuntimeException('Database connection failed.');
            }
        }

        return $this->pdo;
    }

    /** The issuer, built exactly like buildIssuer() in the legacy issuer. @throws \RuntimeException */
    public function issuer(): Issuer
    {
        if ($this->issuer === null) {
            $pdo = $this->pdo();
            try {
                // Retired keys stay published for one max token lifetime + leeway.
                $keys = new PdoKeyStore($pdo, self::signingKeyPem(), self::required('AUTH_SIGNING_KID'), Env::int('AUTH_MAX_TTL', 3600) + 60);
            } catch (JwtException $e) {
                throw new \RuntimeException('AUTH_SIGNING_KEY is not a usable EC P-256 private key.');
            }
            $this->issuer = new Issuer(
                new PdoClientRepository($pdo),
                $keys,
                self::required('AUTH_ISSUER_URL'),
                self::required('AUTH_AUDIENCE'),
                Env::int('AUTH_DEFAULT_TTL', 600),
                Env::int('AUTH_MAX_TTL', 3600),
                null,
                $this->issuedTokens()
            );
        }

        return $this->issuer;
    }

    /** The issued-token register (migration 007): written by the issuer, read by the dashboard. */
    public function issuedTokens(): PdoIssuedTokenStore
    {
        return new PdoIssuedTokenStore($this->pdo());
    }

    /** Denials reported by the API guards (migration 008). */
    public function guardEvents(): \AuthSign\Issuer\Repository\PdoGuardEventStore
    {
        return new \AuthSign\Issuer\Repository\PdoGuardEventStore($this->pdo());
    }

    /**
     * POST /guard/events: reporting token with scope authsign/guard/report, at most
     * AUTH_GUARD_EVENTS_RL batches per client and AUTH_RL_IP requests per IP per window.
     */
    public function guardEventIntake(): \AuthSign\Issuer\GuardEventIntake
    {
        $window = Env::int('AUTH_RL_WINDOW', 60);

        return new \AuthSign\Issuer\GuardEventIntake(
            $this->issuer(),
            new PdoClientRepository($this->pdo()),
            $this->guardEvents(),
            new RateLimiter($this->counters(), Env::int('AUTH_GUARD_EVENTS_RL', 120), $window, null, 'authsign.rl.guard.'),
            $this->securityEvents(),
            null,
            new RateLimiter($this->counters(), Env::int('AUTH_RL_IP', 120), $window, null, 'authsign.rl.gip.')
        );
    }

    /** Dashboard queries over the issuer database, or null with the file store (no database). */
    public function insights(): ?Insights
    {
        if (Env::get('AUTH_ADMIN_STORE', Env::get('AUTH_DB_DSN') !== null ? 'pdo' : 'file') !== 'pdo') {
            return null;
        }

        return new Insights($this->pdo());
    }

    /** Per-token revocation, capped at AUTH_REVOKED_JTI_MAX (default 1000, at most 5000). */
    public function tokenAdmin(): \AuthSign\Admin\TokenAdmin
    {
        return new \AuthSign\Admin\TokenAdmin($this->issuedTokens(), $this->adminStore(), Env::int('AUTH_REVOKED_JTI_MAX', 1000));
    }

    public function tokenAdminCap(): int
    {
        return \AuthSign\Admin\TokenAdmin::clampCap(Env::int('AUTH_REVOKED_JTI_MAX', 1000));
    }

    public function adminUsers(): \AuthSign\Admin\AdminUsers
    {
        return new \AuthSign\Admin\AdminUsers($this->adminStore());
    }

    /**
     * Rate-limit counters: Redis (shared by every node) when AUTH_REDIS_HOST is set,
     * with the node-local FileCache as the degraded fallback; otherwise the
     * node-local FileCache only (per-node limits, as with the legacy issuer).
     *
     * @return Cache&AtomicCounter
     * @throws \RuntimeException when the local cache directory is unsafe
     */
    public function counters()
    {
        if ($this->counters === null) {
            $local = new FileCache(self::cacheDir());
            if (Env::redisEnabled()) {
                $this->counters = new RedisCounterCache(
                    Yii::$app->get('redis'),
                    $local,
                    Env::get('AUTH_REDIS_PREFIX', 'authsign:') . 'rl:',
                    Env::int('AUTH_REDIS_RETRY', 10),
                    static function (string $class): void {
                        self::securityLog('counter_store_degraded', [
                            'error' => $class,
                            'effect' => 'rate limits are per node until Redis is back',
                        ]);
                    }
                );
            } else {
                $this->counters = $local;
            }
        }

        return $this->counters;
    }

    /** Token + introspection policy: same limits, env names and key prefixes as the legacy issuer. */
    public function tokenEndpoint(): TokenEndpoint
    {
        if ($this->endpoint === null) {
            $issuer = $this->issuer();
            $cache = $this->counters();
            $window = Env::int('AUTH_RL_WINDOW', 60);
            $this->endpoint = new TokenEndpoint(
                $issuer,
                new RateLimiter($cache, Env::int('AUTH_RL_IP', 120), $window, null, 'authsign.rl.ip.'),
                new RateLimiter($cache, Env::int('AUTH_RL_CLIENT', 60), $window, null, 'authsign.rl.cli.'),
                new RateLimiter($cache, Env::int('AUTH_RL_CLIENT_FAIL', 20), $window, null, 'authsign.rl.fail.'),
                $this->securityEvents(),
                $this->issuedTokens()
            );
        }

        return $this->endpoint;
    }

    /**
     * The token endpoint's security-event sink: the error-log line (SIEM) and, for refused
     * requests, a row in audit_log (Failures page). Rate-limit events are written at most
     * once per limit and IP per window.
     */
    private function securityEvents(): callable
    {
        $db = new PdoSecurityEventLog(
            $this->pdo(),
            new RateLimiter($this->counters(), 1, Env::int('AUTH_RL_WINDOW', 60), null, 'authsign.rl.logged.')
        );

        return static function (string $event, array $context) use ($db): void {
            self::securityLog($event, $context);
            $db($event, $context);
        };
    }

    /**
     * Security events: one `authsign.security {json}` line each in the PHP
     * error log — the format of the legacy issuer, so SIEM parsing is unchanged.
     *
     * @param array<string,mixed> $context
     */
    public static function securityLog(string $event, array $context): void
    {
        error_log('authsign.security ' . json_encode(['event' => $event, 'at' => gmdate('c')] + $context, JSON_UNESCAPED_SLASHES));
    }

    /** The caller's IP for rate limiting (X-Forwarded-For only from AUTH_TRUSTED_PROXIES). */
    public function clientIp(): string
    {
        return ClientIp::resolve($_SERVER, Env::csv('AUTH_TRUSTED_PROXIES'));
    }

    /**
     * May the caller reach the internal-only issuer endpoints (GET /oauth/revocations,
     * POST /guard/events)? With AUTH_INTERNAL_CIDRS unset: yes (restrict them at the load
     * balancer). With it set: only when the caller's IP ({@see clientIp()}) is inside one
     * of those ranges, whatever URL spelling reached the issuer.
     */
    public function isInternalCaller(): bool
    {
        $ranges = Env::csv('AUTH_INTERNAL_CIDRS');

        return $ranges === [] || ClientIp::inRanges($this->clientIp(), $ranges);
    }

    /**
     * The dashboard's store: the issuer database (AUTH_ADMIN_STORE=pdo, the default
     * when AUTH_DB_DSN is set) or a JSON file for a single-node local setup.
     *
     * @return AdminStore&AdminRoles
     */
    public function adminStore()
    {
        if ($this->adminStore === null) {
            $driver = Env::get('AUTH_ADMIN_STORE', Env::get('AUTH_DB_DSN') !== null ? 'pdo' : 'file');
            if ($driver === 'pdo') {
                $this->adminStore = new PdoAdminStore($this->pdo());
            } elseif ($driver === 'file') {
                $this->adminStore = new FileAdminStore((string) Env::get('AUTH_ADMIN_FILE', self::adminDataDir() . '/authsign-admin.json'));
            } else {
                throw new \RuntimeException('AUTH_ADMIN_STORE must be pdo or file.');
            }
        }

        return $this->adminStore;
    }

    public function adminService(): AdminService
    {
        if ($this->adminService === null) {
            $this->adminService = new AdminService(
                $this->adminStore(),
                null,
                Env::int('AUTH_MAX_TTL', 3600),
                Env::get('AUTH_SIGNING_KID') // key actions then protect the issuer's signing key
            );
        }

        return $this->adminService;
    }

    /**
     * Where the scope catalog (dashboard scope picker) is kept: the same driver as the
     * admin store — table scope_catalog (migration 005) or a JSON file next to the
     * admin file (AUTH_SCOPE_CATALOG_FILE).
     */
    public function scopeCatalogStore(): ScopeCatalogStore
    {
        $driver = Env::get('AUTH_ADMIN_STORE', Env::get('AUTH_DB_DSN') !== null ? 'pdo' : 'file');
        if ($driver === 'pdo') {
            return new PdoScopeCatalogStore($this->pdo());
        }

        return new FileScopeCatalogStore((string) Env::get('AUTH_SCOPE_CATALOG_FILE', self::adminDataDir() . '/authsign-scope-catalog.json'));
    }

    /** Import/read the scope catalog. Imports are limited to AUTH_SCOPE_CATALOG_MAX_BYTES (default 3 MiB). */
    public function scopeCatalogService(): ScopeCatalogService
    {
        if ($this->scopeCatalog === null) {
            $this->scopeCatalog = new ScopeCatalogService(
                $this->scopeCatalogStore(),
                $this->adminStore(),
                new OpenApiCatalogParser(null, self::scopeCatalogMaxBytes())
            );
        }

        return $this->scopeCatalog;
    }

    public static function scopeCatalogMaxBytes(): int
    {
        return max(1024, Env::int('AUTH_SCOPE_CATALOG_MAX_BYTES', 3 * 1024 * 1024));
    }

    public function sessionPolicy(): SessionPolicy
    {
        return new SessionPolicy(Env::int('AUTH_ADMIN_IDLE', 900), Env::int('AUTH_ADMIN_ABSOLUTE', 28800));
    }

    /** Brute-force guard for the dashboard sign-in (per client IP), on the shared counters. */
    public function loginLimiter(): RateLimiter
    {
        return new RateLimiter(
            $this->counters(),
            Env::int('AUTH_ADMIN_LOGIN_LIMIT', 10),
            Env::int('AUTH_ADMIN_LOGIN_WINDOW', 300),
            null,
            'authsign.admin.login.'
        );
    }

    /** Rate-limited sign-ins are audited at most once per IP (and kind) per login window. */
    public function loginAuditLimiter(): RateLimiter
    {
        return new RateLimiter($this->counters(), 1, Env::int('AUTH_ADMIN_LOGIN_WINDOW', 300), null, 'authsign.admin.login.logged.');
    }

    /**
     * Failed sign-ins per username, on the same shared counters, so guessing
     * spread over many IPs is bounded too. Only failures are counted, and the window is
     * fixed, so the most an attacker can do to the real admin is block their sign-in
     * until the window ends (default 20 failures, 15 minutes).
     */
    public function loginUserLimiter(): RateLimiter
    {
        return new RateLimiter(
            $this->counters(),
            Env::int('AUTH_ADMIN_USER_LOGIN_LIMIT', 20),
            Env::int('AUTH_ADMIN_USER_LOGIN_WINDOW', 900),
            null,
            'authsign.admin.login.user.'
        );
    }

    /** The key for the per-username limiter: case and surrounding space do not matter. */
    public static function loginUserKey(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
    }

    public static function cacheDir(): string
    {
        return rtrim((string) Env::get('AUTH_CACHE_DIR', Yii::getAlias('@runtime') . '/authsign-cache'), '/');
    }

    public static function adminDataDir(): string
    {
        return rtrim((string) Env::get('AUTH_ADMIN_DATA_DIR', Yii::getAlias('@runtime') . '/authsign-data'), '/');
    }

    /**
     * The file named by AUTH_SIGNING_KEY_FILE (the normal way), or the PEM itself in
     * AUTH_SIGNING_KEY. The PEM is accepted from the real environment only: a private
     * key is never kept in .env, so one found there is refused.
     */
    private static function signingKeyPem(): string
    {
        $pem = getenv('AUTH_SIGNING_KEY');
        if ($pem !== false && $pem !== '') {
            return $pem;
        }
        if (Env::get('AUTH_SIGNING_KEY') !== null) {
            throw new \RuntimeException('AUTH_SIGNING_KEY must not be set in .env: put the key in a file and set AUTH_SIGNING_KEY_FILE.');
        }
        $file = Env::get('AUTH_SIGNING_KEY_FILE');
        if ($file === null) {
            throw new \RuntimeException('Missing config: AUTH_SIGNING_KEY');
        }
        $pem = @file_get_contents($file);
        if ($pem === false || $pem === '') {
            throw new \RuntimeException('AUTH_SIGNING_KEY_FILE is not readable.');
        }

        return $pem;
    }

    private static function required(string $name): string
    {
        $value = Env::get($name);
        if ($value === null) {
            throw new \RuntimeException("Missing config: {$name}"); // the name only, never a value
        }

        return $value;
    }
}
