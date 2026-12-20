<?php

declare(strict_types=1);

namespace common\tests\_support;

use AuthSign\Jwt\KeyPair;
use PDO;

/**
 * Test configuration: the wiped test database, an optional Redis, a throwaway
 * signing key (generated per run, in a temp dir, deleted at exit) and the env
 * a server under test gets.
 */
final class TestEnv
{
    private static ?string $dir = null;
    private static ?KeyPair $key = null;
    private static ?PDO $pdo = null;

    public static function root(): string
    {
        return dirname(__DIR__, 3); // Web_Code/AuthSign/
    }

    public static function repo(): string
    {
        return dirname(self::root(), 2); // the AuthSign package (repository root)
    }

    public static function tmp(): string
    {
        if (self::$dir === null) {
            self::$dir = sys_get_temp_dir() . '/authsign-server-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
            mkdir(self::$dir, 0700, true);
            if (\common\components\Env::raw('AUTH_TEST_KEEP') !== '1') { // AUTH_TEST_KEEP=1 keeps server logs for debugging
                register_shutdown_function(static function (): void {
                    self::rmrf((string) self::$dir);
                });
            }
        }

        return self::$dir;
    }

    /** A fresh 0700 directory under the run's temp dir. */
    public static function newDir(string $name): string
    {
        $dir = self::tmp() . '/' . $name . '-' . bin2hex(random_bytes(3));
        mkdir($dir, 0700, true);

        return $dir;
    }

    public static function dbConfigured(): bool
    {
        return (string) \common\components\Env::raw('AUTH_TEST_DB_DSN') !== '';
    }

    public static function redisHost(): ?string
    {
        $h = (string) \common\components\Env::raw('AUTH_TEST_REDIS_HOST');

        return $h === '' ? null : $h;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = new PDO((string) \common\components\Env::raw('AUTH_TEST_DB_DSN'), (string) \common\components\Env::raw('AUTH_TEST_DB_USER'), (string) \common\components\Env::raw('AUTH_TEST_DB_PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false, // as the apps configure it
            ]);
        }

        return self::$pdo;
    }

    public static function key(): KeyPair
    {
        if (self::$key === null) {
            self::$key = KeyPair::generate('test-' . bin2hex(random_bytes(3)));
        }

        return self::$key;
    }

    /** Delete every row (keeps the schema). */
    public static function wipe(): void
    {
        $pdo = self::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (['client_secrets', 'clients', 'signing_keys', 'audit_log', 'admin_users', 'scope_catalog', 'scope_overrides', 'scope_route_map', 'issued_tokens', 'guard_denials'] as $t) {
            $pdo->exec("DELETE FROM `{$t}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * Base environment for a server under test.
     *
     * @param array<string,string> $extra
     * @return array<string,string>
     */
    public static function serverEnv(array $extra = []): array
    {
        $env = [
            'PATH' => (string) getenv('PATH'),
            'XDEBUG_MODE' => 'off',
            'AUTH_ENV_FILE' => 'none', // only what the test passes, never a developer's .env
            'AUTH_DB_DSN' => (string) \common\components\Env::raw('AUTH_TEST_DB_DSN'),
            'AUTH_DB_USER' => (string) \common\components\Env::raw('AUTH_TEST_DB_USER'),
            'AUTH_DB_PASSWORD' => (string) \common\components\Env::raw('AUTH_TEST_DB_PASSWORD'),
            'AUTH_SIGNING_KEY' => self::key()->privatePem(),
            'AUTH_SIGNING_KID' => self::key()->kid(),
            'AUTH_ISSUER_URL' => 'https://auth.test.invalid',
            'AUTH_AUDIENCE' => 'hakeem-api',
            'AUTH_SERVER_COOKIE_KEY' => 'test-cookie-key-' . str_repeat('x', 32),
            'AUTH_ADMIN_LANG' => 'en',
        ];

        return array_merge($env, $extra);
    }

    /** @return array<string,string> Redis settings for a server, when a test Redis exists */
    public static function redisEnv(string $prefix): array
    {
        $host = self::redisHost();
        if ($host === null) {
            return [];
        }

        return [
            'AUTH_REDIS_HOST' => $host,
            'AUTH_REDIS_PORT' => (string) (\common\components\Env::raw('AUTH_TEST_REDIS_PORT') ?: '6379'),
            'AUTH_REDIS_PREFIX' => $prefix,
        ];
    }

    public static function service(int $maxTtl = 3600): \AuthSign\Admin\AdminService
    {
        return new \AuthSign\Admin\AdminService(new \AuthSign\Admin\PdoAdminStore(self::pdo()), null, $maxTtl, self::key()->kid());
    }

    /** Create a client directly through the core; returns its plaintext secret. @param string[] $scopes */
    public static function seedClient(string $id, array $scopes = ['hakeemi:read', 'hakeemi:write'], int $ttl = 600): string
    {
        return self::service()->createClient($id, 'Test ' . $id, 'qa', $scopes, $ttl, 'test');
    }

    /** Register the run's signing key as the active key row. */
    public static function seedActiveKey(): void
    {
        $store = new \AuthSign\Admin\PdoAdminStore(self::pdo());
        $store->addKey(self::key()->kid(), (string) json_encode(self::key()->toPublicJwk()), 'active');
    }

    public static function seedAdmin(string $username, string $password, string $role = 'admin', bool $enabled = true): void
    {
        $store = new \AuthSign\Admin\PdoAdminStore(self::pdo());
        $store->upsertAdmin($username, password_hash($password, PASSWORD_DEFAULT), $enabled);
        $store->setRole($username, $role);
    }

    public static function rmrf(string $path): void
    {
        if ($path === '' || !file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    self::rmrf($path . '/' . $f);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
