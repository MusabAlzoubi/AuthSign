<?php

declare(strict_types=1);

namespace backend\tests\functional;

use AuthSign\Admin\PdoAdminStore;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpResponse;
use common\tests\_support\TestEnv;

/** Admin users page: admin only, CSRF, audit, reveal-once passwords, session ends, last admin, unlock. */
final class AdminUsersTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('watcher', self::VIEWER_PW, 'viewer');
    }

    private static function store(): PdoAdminStore
    {
        return new PdoAdminStore(TestEnv::pdo());
    }

    /** Follow a redirect to the reveal page and return the one-time value. */
    private function revealed(HttpClient $http, HttpResponse $r): string
    {
        $this->assertSame(303, $r->status, $r->body);
        $page = $http->get((string) $r->header('Location'));
        $this->assertSame(200, $page->status);
        $this->assertSame(1, preg_match('#<pre class="v" dir="ltr">([^<]+)</pre>#', $page->body, $m), $page->body);

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    private function audited(string $event): array
    {
        return TestEnv::pdo()->query('SELECT actor, reason FROM audit_log WHERE event = ' . TestEnv::pdo()->quote($event) . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testAnUnknownStoredRoleReadsAsViewer(): void
    {
        TestEnv::pdo()->exec("UPDATE admin_users SET role = 'superuser' WHERE username = 'root'");
        $this->assertSame('viewer', self::store()->roleOf('root'));
        $this->assertSame('viewer', self::store()->roleOf('watcher'));
    }

    public function testViewersGetNothing(): void
    {
        $node = self::node();
        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $this->assertSame(403, $viewer->get('/admins')->status);
        $page = $viewer->get('/');
        foreach (['/admins', '/admins/role', '/admins/disable', '/admins/reset-password', '/admins/unlock'] as $p) {
            $this->assertSame(403, $this->submit($viewer, $page, $p, ['username' => 'root', 'role' => 'viewer'])->status, $p);
        }
        $this->assertSame('admin', self::store()->roleOf('root'));
        // Each attempt without permission is recorded (who, from where, what), and the
        // Failures page lists it.
        $rows = $this->audited('admin_forbidden');
        $this->assertCount(6, $rows);
        $this->assertSame('watcher', $rows[0]['actor']);
        $this->assertSame('ip=127.0.0.1 GET /admins', $rows[0]['reason']);
        $this->assertSame('ip=127.0.0.1 POST /admins/unlock', $rows[5]['reason']);
        $f = $viewer->get('/failures?event=admin_forbidden');
        $this->assertStringContainsString('6 event(s) match.', $f->body);
    }

    public function testCreateWithGeneratedPasswordShownOnceAndAudited(): void
    {
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $page = $http->get('/admins');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('watcher', $page->body);
        $this->assertSame(400, $http->post('/admins', ['username' => 'nocsrf', 'role' => 'viewer'])->status, 'CSRF');
        $pw = $this->revealed($http, $this->submit($http, $page, '/admins', ['username' => 'nadia', 'role' => 'viewer', 'mode' => 'generate']));
        $this->assertSame(20, strlen($pw));
        $this->assertTrue(self::store()->findAdmin('nadia')->verify($pw));
        $this->assertSame('viewer', self::store()->roleOf('nadia'));
        $this->assertSame([['actor' => 'root', 'reason' => 'nadia role=viewer']], $this->audited('admin_created'));
        $this->assertSame(0, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM audit_log WHERE reason LIKE ' . TestEnv::pdo()->quote('%' . $pw . '%'))->fetchColumn());
        // The new account signs in; its last sign-in is shown.
        $n = new HttpClient($node->base);
        $this->assertSeeOther($this->login($n, 'nadia', $pw), '/');
        $this->assertNotNull(self::store()->listAdmins()[1]['last_login_at']);

        // A chosen password must follow the policy; a duplicate is refused.
        $page = $http->get('/admins');
        $this->submit($http, $page, '/admins', ['username' => 'weak', 'role' => 'admin', 'mode' => 'set', 'password' => 'short']);
        $this->assertNull(self::store()->findAdmin('weak'));
        $this->submit($http, $http->get('/admins'), '/admins', ['username' => 'nadia', 'role' => 'admin', 'mode' => 'set', 'password' => 'long-enough-password']);
        $this->assertStringContainsString('already exists', self::flashText($http->get('/admins')));
        $this->submit($http, $http->get('/admins'), '/admins', ['username' => 'set-by-admin', 'role' => 'admin', 'mode' => 'set', 'password' => 'long-enough-password']);
        $this->assertTrue(self::store()->findAdmin('set-by-admin')->verify('long-enough-password'));
    }

    public function testRoleChangeDisableAndResetEndTheTargetsSessions(): void
    {
        TestEnv::seedAdmin('second', 'second-password-123456');
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);

        $w = new HttpClient($node->base);
        $this->login($w, 'watcher', self::VIEWER_PW);
        $this->assertSame(200, $w->get('/')->status);
        $this->submit($http, $http->get('/admins'), '/admins/role', ['username' => 'watcher', 'role' => 'admin']);
        $this->assertSame('admin', self::store()->roleOf('watcher'));
        $this->assertSeeOther($w->get('/'), '/login');
        $this->assertSame([['actor' => 'root', 'reason' => 'watcher role=admin']], $this->audited('admin_role_changed'));

        $s = new HttpClient($node->base);
        $this->login($s, 'second', 'second-password-123456');
        $pw = $this->revealed($http, $this->submit($http, $http->get('/admins'), '/admins/reset-password', ['username' => 'second']));
        $this->assertSeeOther($s->get('/'), '/login');
        $this->assertSeeOther($this->login($s, 'second', $pw), '/');
        $this->assertCount(1, $this->audited('admin_password_reset'));

        $this->submit($http, $http->get('/admins'), '/admins/disable', ['username' => 'second']);
        $this->assertFalse(self::store()->findAdmin('second')->isEnabled());
        $this->assertSeeOther($s->get('/'), '/login');
        $this->submit($http, $http->get('/admins'), '/admins/enable', ['username' => 'second']);
        $this->assertTrue(self::store()->findAdmin('second')->isEnabled());
        $this->assertCount(1, $this->audited('admin_disabled'));
        $this->assertCount(1, $this->audited('admin_enabled'));
    }

    public function testLastAdminAndSelfProtection(): void
    {
        TestEnv::seedAdmin('other', 'other-password-123456');
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $page = $http->get('/admins');
        $this->assertStringContainsString('(you)', $page->body);
        foreach (['/admins/role' => ['role' => 'viewer'], '/admins/disable' => [], '/admins/reset-password' => []] as $p => $extra) {
            // The store matches names case-insensitively: a case variant is still "you".
            foreach (['root', 'ROOT'] as $name) {
                $this->submit($http, $http->get('/admins'), $p, ['username' => $name] + $extra);
                $this->assertStringContainsString('cannot change your own account', self::flashText($http->get('/admins')), $p . ' ' . $name);
            }
        }
        $this->assertSame('admin', self::store()->roleOf('root'));
        $this->assertTrue(self::store()->findAdmin('root')->isEnabled());
        // Another admin can be demoted (the signed-in admin remains). Through the dashboard
        // the actor is always an enabled admin, so "last admin" is reached only through the
        // console or out of band; AdminUsers refuses it (tests/Admin/admin_users_test.php).
        $this->submit($http, $http->get('/admins'), '/admins/role', ['username' => 'other', 'role' => 'viewer']);
        $this->assertSame('viewer', self::store()->roleOf('other'));
        $this->assertStringNotContainsString('/admins/role" data-confirm="Change the role of root', $http->get('/admins')->body, 'no forms for your own row');
    }

    public function testUnlockClearsThePerUsernameLock(): void
    {
        $node = self::node(['AUTH_ADMIN_USER_LOGIN_LIMIT' => '2', 'AUTH_ADMIN_LOGIN_LIMIT' => '50']);
        $attacker = new HttpClient($node->base);
        $this->login($attacker, 'watcher', 'wrong-1');
        $this->login($attacker, 'watcher', 'wrong-2');
        $w = new HttpClient($node->base);
        $this->login($w, 'watcher', self::VIEWER_PW);
        $this->assertStringContainsString('Too many attempts', self::flashText($w->get('/login')));

        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $page = $http->get('/admins');
        $this->assertStringContainsString('locked', $page->body);
        $this->submit($http, $page, '/admins/unlock', ['username' => 'watcher']);
        $this->assertSame([['actor' => 'root', 'reason' => 'watcher']], $this->audited('admin_unlocked'));
        $this->assertSeeOther($this->login($w, 'watcher', self::VIEWER_PW), '/');
    }

    public function testUsernamesAreEscaped(): void
    {
        TestEnv::seedAdmin('<img/src=x/onerror=alert(1)>', 'some-password-123456', 'viewer');
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $page = $http->get('/admins');
        $this->assertStringNotContainsString('<img/src=x', $page->body);
        $this->assertStringContainsString('&lt;img/src=x/onerror=alert(1)&gt;', $page->body);
    }
}
