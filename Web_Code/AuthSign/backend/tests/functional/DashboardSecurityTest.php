<?php

declare(strict_types=1);

namespace backend\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\TestEnv;

/** Roles, session lifetime, login limits, error handling, i18n, mounting and multi-node sessions. */
final class DashboardSecurityTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('watcher', self::VIEWER_PW, 'viewer');
        TestEnv::seedClient('some-app');
    }

    public function testViewerCanReadButNotChangeAnything(): void
    {
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->assertSeeOther($this->login($http, 'watcher', self::VIEWER_PW), '/');
        foreach (['/', '/clients/some-app', '/keys', '/audit'] as $p) {
            $r = $http->get($p);
            $this->assertSame(200, $r->status, $p);
            $this->assertStringNotContainsString('rotate-secret', $r->body, "{$p}: no write forms for a viewer");
            $this->assertStringNotContainsString('/keys/generate', $r->body, $p);
        }
        $this->assertStringContainsString('<span class="role">viewer</span>', $http->get('/')->body);
        $page = $http->get('/');
        foreach (['/clients', '/clients/some-app', '/clients/some-app/rotate-secret', '/clients/some-app/disable',
                  '/clients/some-app/revoke', '/keys/generate', '/keys/' . TestEnv::key()->kid() . '/retire'] as $p) {
            $r = $this->submit($http, $page, $p, ['id' => 'x', 'name' => 'x', 'scopes' => 'a:read', 'token_ttl' => '600']);
            $this->assertSame(403, $r->status, $p);
            $this->assertStringContainsString('read-only', $r->body);
        }
        $this->assertSame(1, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM client_secrets')->fetchColumn(), 'nothing changed');
        $this->assertSame(0, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM clients WHERE status <> 'active'")->fetchColumn());
        $this->assertSeeOther($this->submit($http, $page, '/logout'), '/login');

        // A role change ends the account's open sessions at their next request; after
        // signing in again the new role applies.
        $admin = new HttpClient($node->base);
        $this->login($admin, 'watcher', self::VIEWER_PW);
        (new \AuthSign\Admin\PdoAdminStore(TestEnv::pdo()))->setRole('watcher', 'admin');
        $this->assertSeeOther($admin->get('/clients/some-app'), '/login');
        $this->login($admin, 'watcher', self::VIEWER_PW);
        $this->assertStringContainsString('rotate-secret', $admin->get('/clients/some-app')->body);
    }

    public function testDisablingAnAdminEndsTheirSessionAtTheNextRequest(): void
    {
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $this->assertSame(200, $http->get('/')->status);
        $store = new \AuthSign\Admin\PdoAdminStore(TestEnv::pdo());
        $store->upsertAdmin('root', (string) $store->findAdmin('root')->passwordHash(), false);
        $this->assertSeeOther($http->get('/'), '/login');
        $this->assertStringContainsString('Your session has ended', self::flashText($http->get('/login')));
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/login');
    }

    /** @return array<string,array{0:string}> */
    public function timeouts(): array
    {
        return ['idle timeout (AUTH_ADMIN_IDLE)' => ['_seen_at'], 'absolute timeout (AUTH_ADMIN_ABSOLUTE)' => ['_login_at']];
    }

    /** @dataProvider timeouts */
    public function testSessionTimeouts(string $field): void
    {
        $node = self::node(['AUTH_ADMIN_IDLE' => '120', 'AUTH_ADMIN_ABSOLUTE' => '600']);
        $http = new HttpClient($node->base);
        $this->login($http, 'root', self::ADMIN_PW);
        $this->assertSame(200, $http->get('/')->status);
        $files = self::sessionFiles($node);
        $this->assertNotEmpty($files);
        $age = $field === '_seen_at' ? 121 : 601;
        foreach ($files as $file) {
            $data = (string) file_get_contents($file);
            $data = (string) preg_replace_callback('/' . $field . '\|i:(\d+);/', static function (array $m) use ($age): string {
                return substr($m[0], 0, strpos($m[0], 'i:')) . 'i:' . ((int) $m[1] - $age) . ';';
            }, $data);
            file_put_contents($file, $data);
        }
        if ($field === '_login_at') {
            // keep the idle clock fresh so only the absolute limit can end it
        }
        $this->assertSeeOther($http->get('/'), '/login');
        $this->assertStringContainsString('Your session has ended', self::flashText($http->get('/login')));
    }

    public function testLoginRateLimitPerIp(): void
    {
        $node = self::node(['AUTH_ADMIN_LOGIN_LIMIT' => '3']);
        $http = new HttpClient($node->base);
        for ($i = 0; $i < 3; $i++) {
            $this->login($http, 'root', 'wrong-' . $i);
        }
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/login');
        $this->assertStringContainsString('Too many attempts', self::flashText($http->get('/login')));
        for ($i = 0; $i < 3; $i++) {
            $this->login($http, 'root', 'flood-' . $i);
        }
        $this->assertSame(1, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'admin_login_rate_limited'")->fetchColumn(), 'one row per IP per window, not one per request');
        $this->assertSame(0, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'admin_login'")->fetchColumn(), 'even the right password is refused while limited');
    }

    /**
     * an unknown, empty or disabled username, an empty password and a wrong
     * password all cost one full password operation, so timing does not tell them apart.
     */
    public function testLoginTimingDoesNotRevealWhichUsernamesExist(): void
    {
        TestEnv::seedAdmin('off', self::ADMIN_PW, 'admin', false);
        $node = self::node(['AUTH_ADMIN_LOGIN_LIMIT' => '1000', 'AUTH_ADMIN_USER_LOGIN_LIMIT' => '1000']);
        $http = new HttpClient($node->base);
        $csrf = $http->get('/login')->csrf();
        $time = function (string $user, string $pw) use ($http, $csrf): float {
            $samples = [];
            for ($i = 0; $i < 5; $i++) {
                $t = microtime(true);
                $r = $http->post('/login', ['_csrf-backend' => $csrf, 'username' => $user, 'password' => $pw]);
                $samples[] = microtime(true) - $t;
                $this->assertSame(303, $r->status);
            }
            sort($samples);

            return $samples[2]; // median
        };
        $time('root', 'warm-up');
        $ref = $time('root', 'wrong-password');
        foreach (['unknown user' => ['ghost', 'wrong-password'], 'empty username' => ['', ''],
                  'empty password' => ['root', ''], 'disabled' => ['off', 'wrong-password']] as $case => [$user, $pw]) {
            $t = $time($user, $pw);
            $this->assertTrue($t > $ref * 0.6 && $t < $ref * 1.6, sprintf('%s: %.3fs vs wrong password %.3fs', $case, $t, $ref));
        }
        $r = $http->post('/login', ['_csrf-backend' => $csrf, 'username' => ['root'], 'password' => [self::ADMIN_PW]]);
        $this->assertSame(303, $r->status, 'array-valued fields are a failed login, not a 500');
        $this->assertSame(0, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'admin_login'")->fetchColumn());
    }

    /** a password reset ends the account's other sessions; the new password works. */
    public function testPasswordResetEndsExistingSessions(): void
    {
        $node = self::node();
        $http = new HttpClient($node->base);
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/');
        $this->assertSame(200, $http->get('/')->status);
        $other = new HttpClient($node->base);
        $this->assertSeeOther($this->login($other, 'watcher', self::VIEWER_PW), '/');

        TestEnv::seedAdmin('root', 'a-brand-new-password-1');   // what ./yii admin/add does
        $this->assertSeeOther($http->get('/'), '/login');
        $this->assertStringContainsString('session has ended', self::flashText($http->get('/login')));
        $this->assertSame(200, $other->get('/')->status, "another account's session is untouched");

        $again = new HttpClient($node->base);
        $this->assertSeeOther($this->login($again, 'root', 'a-brand-new-password-1'), '/');
        $this->assertSame(200, $again->get('/')->status);
    }

    /**
     * failed sign-ins are limited per username across IPs (trusted-proxy XFF
     * gives each attempt its own client IP), only failures count, and the block is
     * bounded by the window.
     */
    public function testLoginLimitPerUsernameAcrossIps(): void
    {
        $node = self::node(['AUTH_ADMIN_USER_LOGIN_LIMIT' => '3', 'AUTH_ADMIN_USER_LOGIN_WINDOW' => '3', 'AUTH_TRUSTED_PROXIES' => '127.0.0.1']);
        $from = function (string $ip) use ($node): HttpClient {
            return new HttpClient($node->base, ['X-Forwarded-For' => $ip]);
        };
        // Correct sign-ins do not count.
        for ($i = 0; $i < 4; $i++) {
            $this->assertSeeOther($this->login($from("10.0.1.{$i}"), 'root', self::ADMIN_PW), '/');
        }
        $this->waitForNextWindow(3);
        for ($i = 0; $i < 3; $i++) {
            $this->login($from("10.0.0.{$i}"), ' ROOT ', 'guess-' . $i);   // case/space variants share one budget
        }
        $http = $from('10.0.0.99');
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/login');
        $this->assertStringContainsString('Too many attempts', self::flashText($http->get('/login')));
        $this->assertSeeOther($this->login($from('10.0.0.98'), 'watcher', self::VIEWER_PW), '/', 'other accounts are not affected');
        $this->assertSame(1, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'admin_login_rate_limited' AND reason LIKE '%per-username'")->fetchColumn());

        $this->waitForNextWindow(3);
        $this->assertSeeOther($this->login($from('10.0.0.97'), 'root', self::ADMIN_PW), '/', 'the block ends with the window');
    }

    private function waitForNextWindow(int $window): void
    {
        $now = microtime(true);
        usleep((int) ((($window - fmod($now, $window)) + 0.05) * 1e6));
    }

    public function testStoreFailureDuringLoginIsAPlain500(): void
    {
        // an unsafe state dir makes the store throw while the login is processed.
        $bad = TestEnv::newDir('unsafe');
        chmod($bad, 0777);
        $node = self::node(['AUTH_ADMIN_STORE' => 'file', 'AUTH_ADMIN_FILE' => $bad . '/admin.json']);
        $http = new HttpClient($node->base);
        $page = $http->get('/login');
        $r = $http->post('/login', ['_csrf-backend' => $page->csrf(), 'username' => 'root', 'password' => 'x']);
        $this->assertSame(500, $r->status);
        $this->assertStringContainsString('Internal error.', $r->body);
        $this->assertStringNotContainsString($bad, $r->body, 'no path disclosed');
        $this->assertStringNotContainsString('Exception', $r->body);
        $this->assertSame("default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", $r->header('Content-Security-Policy'));
    }

    public function testArabicIsTheDefaultAndRtl(): void
    {
        $node = self::node(['AUTH_ADMIN_LANG' => 'ar']);
        $http = new HttpClient($node->base);
        $r = $http->get('/login');
        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $r->body);
        $this->assertStringContainsString('تسجيل الدخول', $r->body);

        $this->login($http, 'root', self::ADMIN_PW);
        $page = $http->get('/clients/some-app');
        $this->submit($http, $page, '/clients/some-app', ['name' => 'x', 'scopes' => 'bad', 'token_ttl' => '600']);
        $this->assertStringContainsString('صلاحية غير صالحة «bad»', self::flashText($http->get('/clients/some-app')), 'core messages are translated');

        $this->assertSeeOther($http->get('/lang/en?r=/keys'), '/keys');
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $http->get('/keys')->body);
        $this->assertSeeOther($http->get('/lang/ar?r=//evil.example/x'), '/', 'no open redirect');
        $this->assertSeeOther($http->get('/lang/ar?r=https://evil.example/'), '/');
    }

    public function testMountedUnderABasePath(): void
    {
        $node = self::node(['AUTH_ADMIN_BASE' => '/authsign-admin']);
        $http = new HttpClient($node->base);
        $this->assertSame(404, $http->get('/login')->status);
        $page = $http->get('/authsign-admin/login');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('action="/authsign-admin/login"', $page->body);
        $this->assertStringContainsString('path=/authsign-admin', implode("\n", $page->all('Set-Cookie')));
        $r = $http->post('/authsign-admin/login', ['_csrf-backend' => $page->csrf(), 'username' => 'root', 'password' => self::ADMIN_PW]);
        $this->assertSeeOther($r, '/authsign-admin/');
        $this->assertSame(200, $http->get('/authsign-admin/clients/some-app')->status);
    }

    public function testSecureCookieFlag(): void
    {
        $forced = self::node(['AUTH_ADMIN_SECURE_COOKIE' => '1']);
        $this->assertStringContainsString('secure', strtolower(implode("\n", (new HttpClient($forced->base))->get('/login')->all('Set-Cookie'))));

        $proxied = self::node(['AUTH_TRUSTED_PROXIES' => '127.0.0.1']);
        $viaProxy = (new HttpClient($proxied->base))->get('/login', ['X-Forwarded-Proto' => 'https']);
        $this->assertStringContainsString('secure', strtolower(implode("\n", $viaProxy->all('Set-Cookie'))), 'https seen through a trusted proxy');

        $plain = self::node();
        $spoofed = (new HttpClient($plain->base))->get('/login', ['X-Forwarded-Proto' => 'https']);
        $this->assertStringNotContainsString('secure', strtolower(implode("\n", $spoofed->all('Set-Cookie'))), 'X-Forwarded-Proto from an untrusted peer is ignored');
    }

    public function testMissingCookieKeyRefusesToRun(): void
    {
        $node = self::node(['AUTH_SERVER_COOKIE_KEY' => '']);
        $r = (new HttpClient($node->base))->get('/login');
        $this->assertSame(500, $r->status);
        $this->assertStringNotContainsString('AUTH_SERVER_COOKIE_KEY', $r->body);
    }

    public function testRedisSessionsAreSharedAcrossDashboardNodes(): void
    {
        if (TestEnv::redisHost() === null) {
            $this->markTestSkipped('AUTH_TEST_REDIS_HOST not set');
        }
        $env = TestEnv::redisEnv('authsign-test-' . bin2hex(random_bytes(4)) . ':');
        $a = self::node($env);
        $b = self::node($env);
        $onA = new HttpClient($a->base);
        $this->login($onA, 'root', self::ADMIN_PW);
        $onB = new HttpClient($b->base);
        $onB->cookies = $onA->cookies;
        $page = $onB->get('/clients/some-app');
        $this->assertSame(200, $page->status, 'a session from node A is valid on node B');
        // A CSRF token issued by B is accepted by A (one session store), and a rotation done
        // through A can be revealed through B.
        $r = $this->submit($onA, $page, '/clients/some-app/rotate-secret');
        $this->assertSame(303, $r->status);
        $onB->cookies = $onA->cookies;
        $this->assertSame(200, $onB->get((string) $r->header('Location'))->status);
        $this->assertSame([], self::sessionFiles($a), 'no local session files with Redis');
    }
}
