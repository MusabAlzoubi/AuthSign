<?php

declare(strict_types=1);

namespace console\tests;

use AuthSign\Admin\PdoAdminStore;
use AuthSign\Client\Cache\FileCache;
use common\tests\_support\Console;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/** ./yii migrate (schema parity with migrations/*.sql), admin/*, key/*, cleanup/*. */
final class ConsoleCommandsTest extends TestCase
{
    private const TABLES = ['clients', 'client_secrets', 'signing_keys', 'audit_log', 'admin_users', 'scope_catalog', 'scope_overrides', 'scope_route_map', 'issued_tokens', 'guard_denials'];

    private static function dropAll(): void
    {
        $pdo = TestEnv::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (array_merge(self::TABLES, ['authsign_migration']) as $t) {
            $pdo->exec("DROP TABLE IF EXISTS `{$t}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private static function applySqlFiles(array $files): void
    {
        foreach ($files as $f) {
            foreach (\console\migrations\SqlFileMigration::statements(TestEnv::repo() . '/migrations/' . $f) as $sql) {
                TestEnv::pdo()->exec($sql);
            }
        }
    }

    /** @return array<string,string> table => SHOW CREATE TABLE (auto-increment counter removed) */
    private static function schema(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $row = TestEnv::pdo()->query("SHOW CREATE TABLE `{$t}`")->fetch(\PDO::FETCH_NUM);
            $out[$t] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $row[1]);
        }

        return $out;
    }

    public static function tearDownAfterClass(): void
    {
        // Leave the test database migrated for the other suites.
        Console::migrate();
    }

    public function testYiiMigrationsBuildExactlyTheSqlFileSchema(): void
    {
        self::dropAll();
        self::applySqlFiles(['001_init.sql', '002_admin.sql', '003_key_retired_at.sql', '004_admin_role.sql', '005_scope_catalog.sql', '006_scope_overrides.sql', '007_tokens_dashboard.sql', '008_guard_denials.sql']);
        $bySql = self::schema();

        self::dropAll();
        [$code, $out, $err] = Console::run(['migrate']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('8 migrations were applied', $out);
        $this->assertSame($bySql, self::schema());
    }

    public function testMigrateOnADatabaseMigratedByTheSqlFilesOnlyRecordsHistory(): void
    {
        self::dropAll();
        self::applySqlFiles(['001_init.sql', '002_admin.sql', '003_key_retired_at.sql']);
        TestEnv::pdo()->exec("INSERT INTO clients (id, name, status, allowed_scopes, token_ttl, created_at, updated_at) VALUES ('kept', 'Kept', 'active', 'a:read', 600, NOW(), NOW())");
        [$code, $out, $err] = Console::run(['migrate']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('column audit_log.actor already exists, skipped', $out);
        $this->assertStringContainsString('column signing_keys.retired_at already exists, skipped', $out);
        $this->assertSame('Kept', TestEnv::pdo()->query("SELECT name FROM clients WHERE id = 'kept'")->fetchColumn(), 'data untouched');
        [$code, $out] = Console::run(['migrate']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No new migrations found', $out);
        [$code, $out] = Console::run(['migrate/down', '1']);
        $this->assertNotSame(0, $code, 'schema migrations refuse to roll back from the console');
    }

    public function testAdminCommands(): void
    {
        TestEnv::wipe();
        [$code, $out, $err] = Console::run(['admin/add', 'ops', '--role=viewer'], ['ADMIN_PASSWORD' => 'a-long-enough-password']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringNotContainsString('a-long-enough-password', $out . $err);
        $store = new PdoAdminStore(TestEnv::pdo());
        $this->assertTrue($store->findAdmin('ops')->verify('a-long-enough-password'));
        $this->assertSame('viewer', $store->roleOf('ops'));

        [$code] = Console::run(['admin/add', 'weak'], ['ADMIN_PASSWORD' => 'short']);
        $this->assertNotSame(0, $code);
        $this->assertNull($store->findAdmin('weak'));
        [$code] = Console::run(['admin/add', 'x', '--role=root'], ['ADMIN_PASSWORD' => 'a-long-enough-password']);
        $this->assertNotSame(0, $code);

        // Password from stdin when ADMIN_PASSWORD is not set.
        [$code] = Console::run(['admin/add', 'stdin-user'], [], "from-stdin-password\n");
        $this->assertSame(0, $code);
        $this->assertTrue($store->findAdmin('stdin-user')->verify('from-stdin-password'));

        $this->assertSame(0, Console::run(['admin/role', 'ops', 'admin'])[0]);
        $this->assertSame('admin', $store->roleOf('ops'));
        $this->assertSame(0, Console::run(['admin/disable', 'ops'])[0]);
        $this->assertFalse($store->findAdmin('ops')->isEnabled());
        $this->assertSame(0, Console::run(['admin/enable', 'ops'])[0]);
        $this->assertTrue($store->findAdmin('ops')->verify('a-long-enough-password'));
        $this->assertNotSame(0, Console::run(['admin/disable', 'ghost'])[0]);
    }

    /**
     * The file store (AUTH_ADMIN_STORE=file, AUTH_ADMIN_FILE): what the removed
     * bin/authsign-admin add-admin --store=file --file=PATH did, without a database.
     */
    public function testAdminAddWorksWithTheFileStore(): void
    {
        $file = TestEnv::newDir('admin-file') . '/admins.json';
        $env = ['AUTH_ADMIN_STORE' => 'file', 'AUTH_ADMIN_FILE' => $file, 'AUTH_DB_DSN' => ''];
        [$code, $out, $err] = Console::run(['admin/add', 'root'], $env + ['ADMIN_PASSWORD' => 'file-store-password-1']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString("Admin 'root' created (role: admin)", $out);
        $this->assertFileExists($file);
        $this->assertStringNotContainsString('file-store-password-1', (string) file_get_contents($file));
        $store = new \AuthSign\Admin\FileAdminStore($file);
        $this->assertTrue($store->findAdmin('root')->verify('file-store-password-1'));
        $this->assertSame('admin', $store->roleOf('root'));

        $this->assertSame(0, Console::run(['admin/disable', 'root'], $env)[0]);
        $this->assertFalse((new \AuthSign\Admin\FileAdminStore($file))->findAdmin('root')->isEnabled());
    }

    /** seeder/admins: one admin and one viewer; idempotent; env or one-time generated passwords. */
    public function testSeederCreatesAdminAndViewerOnceAndNeverResets(): void
    {
        TestEnv::wipe();
        $store = new PdoAdminStore(TestEnv::pdo());
        [$code, $out, $err] = Console::run(['seeder/admins'], ['SEED_ADMIN_PASSWORD' => 'seed-admin-password-1']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame('admin', $store->roleOf('admin'));
        $this->assertSame('viewer', $store->roleOf('viewer'));
        $this->assertTrue($store->findAdmin('admin')->verify('seed-admin-password-1'));
        $this->assertStringNotContainsString('seed-admin-password-1', $out, 'a given password is never echoed');
        $this->assertSame(1, preg_match("/'viewer' created \\(role: viewer\\), password: ([A-Za-z0-9]{20})/", $out, $m), $out);
        $this->assertTrue($store->findAdmin('viewer')->verify($m[1]), 'the printed password is the stored one');

        [$code, $out] = Console::run(['seeder/admins'], ['SEED_ADMIN_PASSWORD' => 'another-password-22']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString("'admin' already exists: left unchanged.", $out);
        $this->assertTrue($store->findAdmin('admin')->verify('seed-admin-password-1'), 'a second run never resets');

        $this->assertSame(1, Console::run(['seeder/admins', '--admin=x1', '--viewer=x2'], ['SEED_VIEWER_PASSWORD' => 'short'])[0] > 0 ? 1 : 0);
        $this->assertNull($store->findAdmin('x1'), 'a bad password variable stops before any account is created');
        $this->assertSame(0, Console::run(['seeder/admins', '--admin=ops', '--viewer=audit'])[0]);
        $this->assertSame('viewer', $store->roleOf('audit'));
    }

    /** QA-SV-02: a password reset without --role must not promote (or re-enable) an account. */
    public function testPasswordResetKeepsRoleAndEnabledState(): void
    {
        TestEnv::wipe();
        $store = new PdoAdminStore(TestEnv::pdo());
        $this->assertSame(0, Console::run(['admin/add', 'bob', '--role=viewer'], ['ADMIN_PASSWORD' => 'first-password-123'])[0]);

        [$code, $out] = Console::run(['admin/add', 'bob'], ['ADMIN_PASSWORD' => 'second-password-123']);
        $this->assertSame(0, $code);
        $this->assertSame('viewer', $store->roleOf('bob'), 'reset without --role keeps viewer');
        $this->assertStringContainsString('role: viewer', $out);
        $this->assertTrue($store->findAdmin('bob')->verify('second-password-123'));

        $this->assertSame(0, Console::run(['admin/disable', 'bob'])[0]);
        [$code, $out] = Console::run(['admin/add', 'bob'], ['ADMIN_PASSWORD' => 'third-password-1234']);
        $this->assertSame(0, $code);
        $this->assertFalse($store->findAdmin('bob')->isEnabled(), 'a reset does not re-enable');
        $this->assertStringContainsString('disabled', $out);

        $this->assertSame(0, Console::run(['admin/add', 'bob', '--role=admin'], ['ADMIN_PASSWORD' => 'third-password-1234'])[0]);
        $this->assertSame('admin', $store->roleOf('bob'), 'an explicit --role still applies');

        [$code, $out] = Console::run(['admin/add', 'newbie'], ['ADMIN_PASSWORD' => 'newbie-password-12']);
        $this->assertSame(0, $code);
        $this->assertSame('admin', $store->roleOf('newbie'), 'a new account defaults to admin, as documented');
        $this->assertStringContainsString('role: admin', $out);
    }

    public function testKeyGenerateWritesAPrivateFileAndRegistersNext(): void
    {
        TestEnv::wipe();
        $out = TestEnv::newDir('keys') . '/new.pem';
        [$code, $stdout, $err] = Console::run(['key/generate', '--out=' . $out]);
        $this->assertSame(0, $code, $stdout . $err);
        $this->assertStringNotContainsString('PRIVATE KEY', $stdout, 'the PEM goes to the file only');
        $this->assertSame(0600, fileperms($out) & 0777);
        $pem = (string) file_get_contents($out);
        $this->assertStringContainsString('PRIVATE KEY-----', $pem);
        $kid = (string) TestEnv::pdo()->query("SELECT kid FROM signing_keys WHERE status = 'next'")->fetchColumn();
        $this->assertStringContainsString("kid: {$kid}", $stdout);
        $this->assertSame($kid, \AuthSign\Jwt\KeyPair::fromPrivatePem($pem, $kid)->kid());

        [$code] = Console::run(['key/generate', '--out=' . $out]);
        $this->assertNotSame(0, $code, 'never overwrites');
        [$code, $list] = Console::run(['key/list']);
        $this->assertStringContainsString($kid, $list);
    }

    public function testCleanupRemovesExpiredCounters(): void
    {
        $dir = TestEnv::newDir('counters');
        $cache = new FileCache($dir);
        $cache->increment('live', 600);
        $cache->increment('old', 600);
        $file = $dir . '/' . sha1('old') . '.cache';
        $raw = (string) file_get_contents($file);
        file_put_contents($file, (time() - 10) . substr($raw, (int) strpos($raw, "\n")));
        [$code, $out] = Console::run(['cleanup/rate-limits', '--dir=' . $dir]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 expired file(s) removed', $out);
        $this->assertFileExists($dir . '/' . sha1('live') . '.cache');
    }

    public function testMigration007OnASqlFileDatabaseSkipsExistingIndexAndColumn(): void
    {
        self::dropAll();
        self::applySqlFiles(['001_init.sql', '002_admin.sql', '003_key_retired_at.sql', '004_admin_role.sql', '005_scope_catalog.sql', '006_scope_overrides.sql', '007_tokens_dashboard.sql']);
        [$code, $out, $err] = Console::run(['migrate']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('index audit_log.idx_audit_event_at already exists, skipped', $out);
        $this->assertStringContainsString('column admin_users.last_login_at already exists, skipped', $out);
    }

    public function testCleanupTokensKeepsRowsInsideTheRetention(): void
    {
        TestEnv::wipe();
        $pdo = TestEnv::pdo();
        $now = time();
        foreach (['old' => $now - 40 * 86400, 'recent' => $now - 5 * 86400, 'live' => $now + 600] as $jti => $exp) {
            $pdo->exec("INSERT INTO issued_tokens (jti, client_id, scope, issued_at, expires_at) VALUES ('{$jti}', 'a', 'x:read', " . ($exp - 600) . ", {$exp})");
        }
        [$code, $out] = Console::run(['cleanup/tokens'], ['AUTH_TOKEN_RETENTION_DAYS' => '30']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 issued-token row(s)', $out);
        [$code, $out] = Console::run(['cleanup/tokens', '--days=1']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['live'], $pdo->query('SELECT jti FROM issued_tokens')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertNotSame(0, Console::run(['cleanup/tokens', '--days=0'])[0]);
    }

    public function testCleanupTokensAlsoPurgesOldGuardDenials(): void
    {
        TestEnv::wipe();
        $pdo = TestEnv::pdo();
        $now = time();
        foreach (['old' => $now - 100 * 86400, 'recent' => $now - 10 * 86400] as $route => $at) {
            $pdo->exec("INSERT INTO guard_denials (at, received_at, reporter, client_id, reason, route, method) VALUES ({$at}, {$at}, 'gw', NULL, 'missing_token', '{$route}/x', 'GET')");
        }
        [$code, $out] = Console::run(['cleanup/tokens'], ['AUTH_GUARD_EVENTS_RETENTION_DAYS' => '90']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 guard denial row(s)', $out);
        $this->assertSame(['recent/x'], $pdo->query('SELECT route FROM guard_denials')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAdminUnlockClearsThePerUsernameLock(): void
    {
        TestEnv::wipe();
        TestEnv::seedAdmin('locked-out', 'some-password-123456');
        $cacheDir = TestEnv::newDir('unlock-cache');
        $env = ['AUTH_CACHE_DIR' => $cacheDir, 'AUTH_ADMIN_USER_LOGIN_LIMIT' => '1'];
        $limiter = new \AuthSign\Issuer\RateLimiter(new FileCache($cacheDir), 1, 900, null, 'authsign.admin.login.user.');
        $limiter->hit('locked-out');
        $this->assertTrue($limiter->exceeded('locked-out'));
        [$code, $out] = Console::run(['admin/unlock', 'locked-out'], $env);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Sign-in for 'locked-out' unlocked.", $out);
        $this->assertFalse($limiter->exceeded('locked-out'));
        $this->assertSame(1, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'admin_unlocked' AND actor = 'console'")->fetchColumn());
        $this->assertNotSame(0, Console::run(['admin/unlock', 'ghost'], $env)[0]);
    }

    public function testScopeCatalogImportFromFileAndUrl(): void
    {
        TestEnv::wipe();
        $fixture = TestEnv::repo() . '/tests/Scope/fixtures/openapi-catalog.json';
        [$code, $out, $err] = Console::run(['scope-catalog/import', $fixture]);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('Imported console:openapi-catalog.json: 7 modules, 13 endpoints; 7 skipped, 2 warnings.', $out);
        $this->assertSame('7', (string) TestEnv::pdo()->query('SELECT COUNT(*) FROM scope_catalog')->fetchColumn());
        $audit = TestEnv::pdo()->query("SELECT actor, reason FROM audit_log WHERE event = 'scope_catalog_imported'")->fetch();
        $this->assertSame('console', $audit['actor']);
        [$code, $out] = Console::run(['scope-catalog/show']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('orders', $out);

        $bad = TestEnv::newDir('catalog') . '/bad.json';
        file_put_contents($bad, '{"openapi":"3.0.0","paths":{}}');
        [$code, , $err] = Console::run(['scope-catalog/import', $bad]);
        $this->assertSame(65, $code, 'DATAERR');
        $this->assertStringContainsString('Not imported: No usable operations', $err);
        $this->assertSame('7', (string) TestEnv::pdo()->query('SELECT COUNT(*) FROM scope_catalog')->fetchColumn(), 'unchanged');

        $this->assertSame(64, Console::run(['scope-catalog/import'])[0], 'no file and no AUTH_SCOPE_CATALOG_URL');
        [$code, , $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => 'file://' . $fixture]);
        $this->assertSame(69, $code);
        $this->assertStringContainsString('must be an http or https URL', $err);

        // From AUTH_SCOPE_CATALOG_URL (a local php -S serving the fixture directory).
        $dir = dirname($fixture);
        $web = new HttpServer(['-t', $dir], ['PATH' => (string) getenv('PATH')], $dir);
        try {
            [$code, $out, $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => $web->base . '/openapi-catalog.json?token=hidden']);
            $this->assertSame(0, $code, $out . $err);
            $this->assertStringContainsString('Imported url:' . $web->base . '/openapi-catalog.json: 7 modules', $out);
            $this->assertStringNotContainsString('hidden', $out, 'no query string in the source label');
            [$code, , $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => $web->base . '/missing.json']);
            $this->assertSame(69, $code);
            $this->assertStringContainsString('HTTP 404', $err);
            [$code, , $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => $web->base . '/openapi-catalog.json', 'AUTH_SCOPE_CATALOG_MAX_BYTES' => '2048']);
            $this->assertSame(65, $code);
            $this->assertStringContainsString('too large', $err);
        } finally {
            $web->stop();
        }
    }

    public function testRouteMapAndOverridesExport(): void
    {
        TestEnv::wipe();
        $fixtures = TestEnv::repo() . '/tests/Scope/fixtures';
        $this->assertSame(0, Console::run(['scope-catalog/import', $fixtures . '/openapi-overrides.json'])[0]);
        [$code, $out, $err] = Console::run(['scope-catalog/routes', $fixtures . '/sample-api']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('Route map: 10 rules from 3 files (2 skipped', $out);
        $this->assertStringContainsString('Catalog endpoints linked: 8 of 9.', $out);
        $this->assertStringContainsString('5 GET operation(s) look like writes', $out);
        $this->assertStringNotContainsString('fixture config was executed', $out . $err, 'configs are read as text');
        $this->assertSame(65, Console::run(['scope-catalog/routes', $fixtures])[0], 'no config files');

        (new \AuthSign\Scope\Catalog\PdoScopeCatalogStore(TestEnv::pdo()))->putOverride('orders/item/remove-item', 'orders:write', 'test', 't', 1);
        (new \AuthSign\Scope\Catalog\PdoScopeCatalogStore(TestEnv::pdo()))->putOverride('orders/main/get-settings', null, 'reviewed', 't', 1);
        [$code, $php] = Console::run(['scope-catalog/overrides']);
        $this->assertSame(0, $code);
        $file = TestEnv::newDir('ovr') . '/o.php';
        file_put_contents($file, $php);
        $this->assertSame(['orders/item/remove-item' => 'orders:write'], require $file, 'reviewed rows are not exported');
        [$code, $json] = Console::run(['scope-catalog/overrides', '--format=json']);
        $this->assertSame(0, $code);
        $this->assertSame(['orders/item/remove-item' => 'orders:write'], \AuthSign\Scope\ScopeOverrides::fromJson($json), 'what ClientTokenFilter::$scopeOverridesFile reads');
        $this->assertSame(64, Console::run(['scope-catalog/overrides', '--format=xml'])[0]);
    }

    /** QA-SP-02: AUTH_SCOPE_CATALOG_TIMEOUT is a total deadline, not a per-read idle timeout. */
    public function testUrlFetchHasATotalDeadline(): void
    {
        $dir = TestEnv::newDir('drip');
        file_put_contents($dir . '/drip.php', '<?php header("Content-Type: application/json"); for ($i = 0; $i < 30; $i++) { echo " "; @ob_flush(); flush(); sleep(1); } echo "{}";');
        file_put_contents($dir . '/moved.php', '<?php header("Location: http://169.254.169.254/latest/meta-data/", true, 302);');
        $web = new HttpServer(['-t', $dir], ['PATH' => (string) getenv('PATH')], $dir);
        try {
            $t = microtime(true);
            [$code, , $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => $web->base . '/drip.php', 'AUTH_SCOPE_CATALOG_TIMEOUT' => '2']);
            $elapsed = microtime(true) - $t;
            $this->assertSame(69, $code);
            $this->assertStringContainsString('timed out (limit 2 s in total)', $err);
            $this->assertLessThan(8.0, $elapsed, 'a trickling server cannot hold the command');
        } finally {
            $web->stop();
        }
        $web = new HttpServer(['-t', $dir], ['PATH' => (string) getenv('PATH')], $dir);
        try {
            [$code, , $err] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => $web->base . '/moved.php']);
            $this->assertSame(69, $code);
            $this->assertStringContainsString('HTTP 302', $err, 'redirects are not followed');
        } finally {
            $web->stop();
        }
    }

    /** QA-SP-06: the catalog and its audit row commit or roll back together; refusals are audited. */
    public function testCatalogReplaceAndAuditShareOneTransaction(): void
    {
        TestEnv::wipe();
        $pdo = TestEnv::pdo();
        $store = new \AuthSign\Scope\Catalog\PdoScopeCatalogStore($pdo);
        $audit = new \AuthSign\Admin\PdoAdminStore($pdo);
        $store->replace([['module' => 'old', 'name' => 'Old', 'endpoints' => []]], 'first', 1);
        try {
            $store->replace([['module' => 'new', 'name' => 'New', 'endpoints' => []]], 'second', 2, static function () use ($audit): void {
                $audit->audit('scope_catalog_imported', 't', null, 'second');
                throw new \RuntimeException('simulated failure after the audit row');
            });
            $this->fail('expected the failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated failure after the audit row', $e->getMessage());
        }
        $this->assertSame(['old'], $pdo->query('SELECT module FROM scope_catalog')->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame('0', (string) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE event = 'scope_catalog_imported'")->fetchColumn(), 'the audit row rolled back with the catalog');

        $bad = TestEnv::newDir('refused') . '/bad.json';
        file_put_contents($bad, '{not json');
        $this->assertSame(65, Console::run(['scope-catalog/import', $bad])[0]);
        [$code] = Console::run(['scope-catalog/import'], ['AUTH_SCOPE_CATALOG_URL' => 'https://user:secret@127.0.0.1:1/x.json?t=1', 'AUTH_SCOPE_CATALOG_TIMEOUT' => '2']);
        $this->assertSame(69, $code);
        $rows = $pdo->query("SELECT actor, reason FROM audit_log WHERE event = 'scope_catalog_import_refused' ORDER BY id")->fetchAll();
        $this->assertCount(2, $rows);
        $this->assertSame('console:bad.json The file is not valid JSON.', $rows[0]['reason']);
        $this->assertStringStartsWith('url:https://127.0.0.1:1/x.json Could not fetch', $rows[1]['reason']);
        $this->assertStringNotContainsString('secret', $rows[1]['reason']);
    }
}
