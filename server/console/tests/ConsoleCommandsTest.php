<?php

declare(strict_types=1);

namespace console\tests;

use AuthSign\Admin\PdoAdminStore;
use AuthSign\Client\Cache\FileCache;
use common\tests\_support\Console;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/** ./yii migrate (schema parity with migrations/*.sql), admin/*, key/*, cleanup/*. */
final class ConsoleCommandsTest extends TestCase
{
    private const TABLES = ['clients', 'client_secrets', 'signing_keys', 'audit_log', 'admin_users'];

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
        self::applySqlFiles(['001_init.sql', '002_admin.sql', '003_key_retired_at.sql', '004_admin_role.sql']);
        $bySql = self::schema();

        self::dropAll();
        [$code, $out, $err] = Console::run(['migrate']);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('4 migrations were applied', $out);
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
}
