<?php

declare(strict_types=1);

namespace backend\tests\functional;

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Client\Http\CurlHttpClient;
use AuthSign\Guard\RevocationList;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;

/**
 * Dashboard home, issued tokens (list, filters, per-token revoke end to end, CSV) and
 * the failures log: roles, CSRF, audit rows, escaping and filter injection.
 */
final class TokensFailuresTest extends DashboardTestCase
{
    private static ?HttpServer $api = null;
    private static string $secret = '';

    public static function setUpBeforeClass(): void
    {
        self::$api = HttpServer::app('api', TestEnv::serverEnv([
            'AUTH_CACHE_DIR' => TestEnv::newDir('api-cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('api-rt'),
        ]));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$api !== null) {
            self::$api->stop();
        }
    }

    protected function setUp(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('watcher', self::VIEWER_PW, 'viewer');
        self::$secret = TestEnv::seedClient('app-a', ['adt:read', 'lab:read']);
        TestEnv::seedClient('app-b', ['adt:read']);
    }

    private function token(string $client = 'app-a', ?string $secret = null): string
    {
        $r = (new HttpClient(self::$api->base))->post('/oauth/token', ['grant_type' => 'client_credentials'], [
            'Authorization' => 'Basic ' . base64_encode($client . ':' . ($secret ?? self::$secret)),
        ]);
        $this->assertSame(200, $r->status, $r->body);

        return (string) $r->json()['access_token'];
    }

    private static function jti(string $token): string
    {
        return (string) json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true)['jti'];
    }

    private function admin(HttpServer $node): HttpClient
    {
        $http = new HttpClient($node->base);
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/');

        return $http;
    }

    public function testDashboardIsTheLandingPageAndClientsHaveTheirOwnUrl(): void
    {
        $this->token();
        $node = self::node();
        $http = $this->admin($node);
        $home = $http->get('/');
        $this->assertSame(200, $home->status);
        $this->assertStringContainsString('<h1>Dashboard</h1>', $home->body);
        $this->assertStringContainsString('class="as-nav-link active" aria-current="page" href="/"', $home->body);
        $this->assertStringContainsString('role="img"', $home->body, 'chart with a text alternative');
        $this->assertStringContainsString('Show as table', $home->body);
        $this->assertStringContainsString('href="/admins"', $home->body);
        $clients = $http->get('/clients');
        $this->assertSame(200, $clients->status);
        $this->assertStringContainsString('app-a', $clients->body);

        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $v = $viewer->get('/');
        $this->assertSame(200, $v->status);
        $this->assertStringNotContainsString('href="/admins"', $v->body, 'viewers do not see the admin users section');
        $this->assertStringNotContainsString('/clients/new', $v->body);
        // Arabic, right to left.
        $viewer->get('/lang/ar?r=/');
        $ar = $viewer->get('/');
        $this->assertStringContainsString('dir="rtl"', $ar->body);
        $this->assertStringContainsString('لوحة المعلومات', $ar->body);
    }

    public function testPerTokenRevocationEndToEnd(): void
    {
        $t1 = $this->token();
        $t2 = $this->token();
        $row = TestEnv::pdo()->query("SELECT * FROM issued_tokens WHERE jti = " . TestEnv::pdo()->quote(self::jti($t1)))->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('app-a', $row['client_id']);
        $this->assertSame('adt:read lab:read', $row['scope']);
        $this->assertSame(0, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM issued_tokens WHERE jti LIKE ' . TestEnv::pdo()->quote('%' . substr($t1, 0, 20) . '%'))->fetchColumn(), 'no token string');

        // A guard polls the real revocation document.
        $guardList = static function (): RevocationList {
            return new RevocationList(new CurlHttpClient(true), new ArrayCache(), self::$api->base . '/oauth/revocations');
        };
        $this->assertFalse($guardList()->isRevoked('app-a', time() - 1, self::jti($t1)));

        $node = self::node();
        $http = $this->admin($node);
        $page = $http->get('/tokens/' . self::jti($t1));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('/revoke', $page->body);
        // CSRF and reason are required.
        $this->assertSame(400, $http->post('/tokens/' . self::jti($t1) . '/revoke', ['reason' => 'x'])->status);
        $r = $this->submit($http, $page, '/tokens/' . self::jti($t1) . '/revoke', ['reason' => '  ']);
        $this->assertSeeOther($r, '/tokens/' . self::jti($t1));
        $this->assertStringContainsString('reason', self::flashText($http->get('/tokens/' . self::jti($t1))));
        $this->assertNull(TestEnv::pdo()->query('SELECT revoked_at FROM issued_tokens WHERE jti = ' . TestEnv::pdo()->quote(self::jti($t1)))->fetchColumn());
        // A viewer cannot revoke.
        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $vp = $viewer->get('/tokens/' . self::jti($t1));
        $this->assertStringNotContainsString('/revoke', $vp->body);
        $this->assertSame(403, $this->submit($viewer, $vp, '/tokens/' . self::jti($t1) . '/revoke', ['reason' => 'x'])->status);

        $page = $http->get('/tokens/' . self::jti($t1));
        $this->assertSeeOther($this->submit($http, $page, '/tokens/' . self::jti($t1) . '/revoke', ['reason' => 'device lost']), '/tokens/' . self::jti($t1));
        $audit = TestEnv::pdo()->query("SELECT actor, client_id, reason FROM audit_log WHERE event = 'token_revoked'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['actor' => 'root', 'client_id' => 'app-a', 'reason' => 'jti=' . self::jti($t1) . ' reason=device lost'], $audit);

        $doc = (new HttpClient(self::$api->base))->get('/oauth/revocations')->json();
        $this->assertArrayHasKey(self::jti($t1), $doc['revoked_jtis']);
        $this->assertTrue($guardList()->isRevoked('app-a', time() - 1, self::jti($t1)), 'guard denies after its refresh');
        $this->assertFalse($guardList()->isRevoked('app-a', time() - 1, self::jti($t2)), 'other tokens unaffected');

        $intro = (new HttpClient(self::$api->base))->post('/oauth/introspect', ['token' => $t1], ['Authorization' => 'Basic ' . base64_encode('app-a:' . self::$secret)]);
        $this->assertSame(['active' => false], $intro->json());
        $intro2 = (new HttpClient(self::$api->base))->post('/oauth/introspect', ['token' => $t2], ['Authorization' => 'Basic ' . base64_encode('app-a:' . self::$secret)]);
        $this->assertTrue($intro2->json()['active']);
    }

    public function testDenylistCapRefusesFurtherRevokes(): void
    {
        $a = self::jti($this->token());
        $b = self::jti($this->token());
        $node = self::node(['AUTH_REVOKED_JTI_MAX' => '1']);
        $http = $this->admin($node);
        $this->submit($http, $http->get('/tokens/' . $a), '/tokens/' . $a . '/revoke', ['reason' => 'one']);
        $this->submit($http, $http->get('/tokens/' . $b), '/tokens/' . $b . '/revoke', ['reason' => 'two']);
        $this->assertStringContainsString('Revoke all tokens of the client instead', self::flashText($http->get('/tokens/' . $b)));
        $this->assertSame(1, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM issued_tokens WHERE revoked_at IS NOT NULL')->fetchColumn());
        $this->assertCount(1, (new HttpClient(self::$api->base))->get('/oauth/revocations')->json()['revoked_jtis']);
    }

    public function testCsvExportIsAdminOnlyAuditedAndFormulaSafe(): void
    {
        $jti = self::jti($this->token());
        $node = self::node();
        $http = $this->admin($node);
        $this->submit($http, $http->get('/tokens/' . $jti), '/tokens/' . $jti . '/revoke', ['reason' => '=HYPERLINK("http://x.invalid","click")']);
        $csv = $http->get('/tokens/export?client=app-a');
        $this->assertSame(200, $csv->status, $csv->body);
        $this->assertStringStartsWith('text/csv', (string) $csv->header('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $csv->header('Content-Disposition'));
        $this->assertStringContainsString('"\'=HYPERLINK(""http://x.invalid"",""click"")"', $csv->body);
        $this->assertStringNotContainsString(',"=', $csv->body);
        $this->assertSame(1, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'tokens_exported' AND actor = 'root' AND client_id = 'app-a'")->fetchColumn());

        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $this->assertSame(403, $viewer->get('/tokens/export')->status);
        $this->assertStringNotContainsString('/tokens/export', $viewer->get('/tokens')->body);
    }

    public function testFailuresAreRecordedWithoutSecretsAndFilterable(): void
    {
        $api = new HttpClient(self::$api->base);
        $api->post('/oauth/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Basic ' . base64_encode('app-a:wrong-secret-value-xyz')]);
        $api->post('/oauth/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Basic ' . base64_encode('pasted-secret-in-id-field:x')]);
        $api->post('/oauth/token', ['grant_type' => 'client_credentials', 'scope' => 'nope:read'], ['Authorization' => 'Basic ' . base64_encode('app-a:' . self::$secret)]);
        $rows = TestEnv::pdo()->query("SELECT client_id, ip, reason FROM audit_log WHERE event = 'token_denied' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([
            ['client_id' => 'app-a', 'ip' => '127.0.0.1', 'reason' => 'invalid_client:wrong_secret'],
            ['client_id' => '(unknown client)', 'ip' => '127.0.0.1', 'reason' => 'invalid_client:unknown_client'],
            ['client_id' => 'app-a', 'ip' => '127.0.0.1', 'reason' => 'invalid_scope:scope_not_allowed'],
        ], $rows);
        // Hostile content in a row is escaped everywhere it is shown.
        TestEnv::pdo()->exec("INSERT INTO audit_log (event, client_id, ip, reason, at) VALUES ('token_denied', '<b>x</b>', '10.0.0.9', '<script>alert(1)</script>', UTC_TIMESTAMP())");

        $node = self::node();
        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $page = $viewer->get('/failures');
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('wrong-secret-value-xyz', $page->body);
        $this->assertStringNotContainsString('pasted-secret-in-id-field', $page->body);
        $this->assertStringNotContainsString('<script>alert(1)', $page->body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page->body);
        $this->assertStringNotContainsString('<b>x</b>', $page->body);
        $this->assertStringContainsString('invalid_scope', $page->body);
        $home = $viewer->get('/');
        $this->assertStringNotContainsString('<script>alert(1)', $home->body);
        $this->assertStringNotContainsString('<b>x</b>', $home->body);

        $f = $viewer->get('/failures?reason=invalid_scope');
        $this->assertSame(1, substr_count($f->body, '<code>invalid_scope:scope_not_allowed</code></td>'), 'one row matches');
        $this->assertStringContainsString('1 event(s) match.', $f->body);
        $ip = $viewer->get('/failures?ip=10.0.0.9');
        $this->assertStringContainsString('1 event(s) match.', $ip->body);
        // Injection attempts are plain values: they match nothing and break nothing.
        foreach (["' OR 1=1 -- ", '%', "\\", "1' UNION SELECT password_hash FROM admin_users -- "] as $evil) {
            foreach (['client', 'reason', 'ip'] as $field) {
                $r = $viewer->get('/failures?' . http_build_query([$field => $evil]));
                $this->assertSame(200, $r->status, "{$field}={$evil}");
                $this->assertStringContainsString('Nothing matches these filters.', $r->body, "{$field}={$evil}");
            }
        }
        $this->assertSame(200, $viewer->get('/failures?event=drop+table&from=2026-13-45&to=x&page=-5')->status);
    }

    public function testTokenGridFiltersEscapingAndInjection(): void
    {
        $this->token();
        $this->token();
        $b = new HttpClient(self::$api->base);
        $secretB = TestEnv::service()->rotateSecret('app-b', 'test', 0);
        $this->assertSame(200, $b->post('/oauth/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Basic ' . base64_encode('app-b:' . $secretB)])->status);
        TestEnv::pdo()->exec("INSERT INTO issued_tokens (jti, client_id, scope, issued_at, expires_at, ip) VALUES ('evil-jti', '<img src=x onerror=alert(1)>', '<svg/onload=alert(2)>', UNIX_TIMESTAMP() - 5000, UNIX_TIMESTAMP() - 4000, '10.9.9.9')");

        $node = self::node();
        $viewer = new HttpClient($node->base);
        $this->login($viewer, 'watcher', self::VIEWER_PW);
        $all = $viewer->get('/tokens');
        $this->assertSame(200, $all->status);
        $this->assertStringContainsString('4 token(s) match.', $all->body);
        $this->assertStringNotContainsString('<img src=x', $all->body);
        $this->assertStringNotContainsString('<svg/onload', $all->body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $all->body);
        $this->assertStringNotContainsString('Revoke…', $all->body, 'no revoke links for a viewer');

        $this->assertStringContainsString('1 token(s) match.', $viewer->get('/tokens?client=app-b')->body);
        $this->assertStringContainsString('2 token(s) match.', $viewer->get('/tokens?scope=lab:read')->body);
        $this->assertStringContainsString('1 token(s) match.', $viewer->get('/tokens?status=expired')->body);
        $this->assertStringContainsString('3 token(s) match.', $viewer->get('/tokens?status=active')->body);
        $this->assertStringContainsString('1 token(s) match.', $viewer->get('/tokens?jti=evil')->body);
        $sorted = $viewer->get('/tokens?sort=client_id&dir=asc')->body;
        $this->assertLessThan(strpos($sorted, '>app-b<'), strpos($sorted, '>app-a<'));
        $this->assertStringContainsString('aria-sort="ascending"', $sorted);
        foreach ([
            ['client' => "' OR '1'='1"], ['scope' => "%' OR '1'='1"], ['scope' => '%'], ['jti' => '%'], ['jti' => "x' OR 1=1 -- "],
            ['status' => "active' OR 1=1"], ['sort' => 'jti; DROP TABLE issued_tokens'], ['dir' => 'desc; DELETE FROM clients'],
            ['from' => "2026-01-01' OR 1=1"], ['page' => '1 OR 1=1'], ['client' => ['a', 'b']],
        ] as $q) {
            $r = $viewer->get('/tokens?' . http_build_query($q));
            $this->assertSame(200, $r->status, json_encode($q));
            if (isset($q['client']) && is_string($q['client']) || isset($q['scope']) || isset($q['jti'])) {
                $this->assertStringContainsString('No tokens match these filters.', $r->body, json_encode($q));
            }
        }
        $this->assertSame(4, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM issued_tokens')->fetchColumn());
        $this->assertSame(2, (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM clients')->fetchColumn());
        $this->assertSame(404, $viewer->get('/tokens/nope')->status);
        $this->assertSame(404, $viewer->get('/tokens/' . rawurlencode("a'b"))->status);
    }

    public function testIssuerFailsClosedWhenTheTokenRecordCannotBeWritten(): void
    {
        $pdo = TestEnv::pdo();
        $pdo->exec('RENAME TABLE issued_tokens TO issued_tokens_away');
        try {
            $r = (new HttpClient(self::$api->base))->post('/oauth/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Basic ' . base64_encode('app-a:' . self::$secret)]);
        } finally {
            $pdo->exec('RENAME TABLE issued_tokens_away TO issued_tokens');
        }
        $this->assertSame(500, $r->status);
        $this->assertSame('server_error', $r->json()['error']);
        $this->assertStringNotContainsString('access_token', $r->body);
    }
}
