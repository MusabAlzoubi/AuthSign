<?php

declare(strict_types=1);

namespace backend\tests\functional;

use AuthSign\Issuer\Secret;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;

/** Every dashboard flow of the legacy panel, over HTTP, as an admin. */
final class DashboardFlowTest extends DashboardTestCase
{
    private static HttpServer $node;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        self::$node = self::node(['AUTH_SECRET_ROTATION_GRACE' => '7200', 'AUTH_ADMIN_LOGIN_LIMIT' => '1000']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$node->stop();
    }

    private function admin(): HttpClient
    {
        $http = new HttpClient(self::$node->base);
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/');

        return $http;
    }

    public function testSecurityHeadersOnEveryKindOfResponse(): void
    {
        $http = new HttpClient(self::$node->base);
        foreach (['/login', '/', '/nope'] as $p) {
            $r = $http->get($p);
            $this->assertSame("default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", $r->header('Content-Security-Policy'), $p);
            $this->assertSame('DENY', $r->header('X-Frame-Options'), $p);
            $this->assertSame('nosniff', $r->header('X-Content-Type-Options'), $p);
            $this->assertSame('no-store', $r->header('Cache-Control'), $p);
            $this->assertSame('same-origin', $r->header('Referrer-Policy'), $p);
        }
        $this->assertSame(404, $http->get('/nope')->status);
        $this->assertStringNotContainsString('<script>', $http->get('/login')->body, 'no inline script (CSP)');
        $this->assertStringNotContainsString('style="', $http->get('/login')->body, 'no inline style (CSP)');
    }

    public function testAnonymousIsSentToLoginAndCookieIsHardened(): void
    {
        $http = new HttpClient(self::$node->base);
        $this->assertSeeOther($http->get('/'), '/login');
        $this->assertSeeOther($http->get('/keys'), '/login');
        $this->assertSeeOther($http->get('/audit'), '/login');
        $cookie = implode("\n", (new HttpClient(self::$node->base))->get('/login')->all('Set-Cookie'));
        $this->assertStringContainsString('authsign_admin=', $cookie);
        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Lax', $cookie);
    }

    public function testLoginFailuresAreGenericTimedAndAudited(): void
    {
        $http = new HttpClient(self::$node->base);
        $this->assertSeeOther($this->login($http, 'root', 'wrong-password'), '/login');
        $this->assertStringContainsString('Invalid username or password.', self::flashText($http->get('/login')));
        $this->assertSeeOther($this->login($http, 'my-secret-password-typed-as-user', 'x'), '/login');
        $this->assertStringContainsString('Invalid username or password.', self::flashText($http->get('/login')));

        $rows = TestEnv::pdo()->query("SELECT actor, reason FROM audit_log WHERE event = 'admin_login_failed' ORDER BY id")->fetchAll();
        $this->assertSame('root', $rows[0]['actor']);
        $this->assertSame('(unknown user)', $rows[1]['actor'], 'an unknown username is not stored (QA-AS-10)');
        $this->assertSame('ip=127.0.0.1', $rows[1]['reason']);
    }

    public function testLoginNeedsCsrfAndRegeneratesTheSessionId(): void
    {
        $http = new HttpClient(self::$node->base);
        $page = $http->get('/login');
        $before = $http->cookies['authsign_admin'];
        $r = $http->post('/login', ['username' => 'root', 'password' => self::ADMIN_PW]);
        $this->assertSame(400, $r->status, 'no CSRF token → 400');
        $this->assertSeeOther($http->post('/login', ['_csrf-backend' => $page->csrf(), 'username' => 'root', 'password' => self::ADMIN_PW]), '/');
        $this->assertNotSame($before, $http->cookies['authsign_admin'], 'new session id on login (fixation)');
        $home = $http->get('/');
        $this->assertSame(200, $home->status);
        $this->assertNotSame($page->csrf(), $home->csrf(), 'new CSRF token on login');
        $this->assertSeeOther($http->get('/login'), '/');
    }

    public function testPlantedSessionIdIsReplaced(): void
    {
        $http = new HttpClient(self::$node->base);
        $http->cookies['authsign_admin'] = 'plantedsessionid1234567890';
        $http->get('/login');
        $this->assertNotSame('plantedsessionid1234567890', $http->cookies['authsign_admin'] ?? 'plantedsessionid1234567890', 'strict mode (QA-AS-11)');
    }

    public function testCreateClientShowsTheSecretOnceWithPostRedirectGet(): void
    {
        $http = $this->admin();
        $form = $http->get('/clients/new');
        $r = $this->submit($http, $form, '/clients', ['id' => 'Web-App', 'name' => 'Web app', 'owner' => 'web team', 'scopes' => "hakeemi:read\nhakeemi:write", 'token_ttl' => '600']);
        $this->assertSame(303, $r->status);
        $this->assertMatchesRegularExpression('#^/reveal/[a-f0-9]{32}$#', (string) $r->header('Location'));
        $reveal = $http->get((string) $r->header('Location'));
        $this->assertSame(200, $reveal->status);
        $this->assertSame('no-store', $reveal->header('Cache-Control'));
        $this->assertSame(1, preg_match('#<pre class="v" dir="ltr">([A-Za-z0-9_-]{20,})</pre>#', $reveal->body, $m), $reveal->body);
        $secret = $m[1];
        $hash = TestEnv::pdo()->query("SELECT secret_sha256 FROM client_secrets WHERE client_id = 'web-app'")->fetchColumn();
        $this->assertTrue(Secret::verify($secret, [(string) $hash]), 'the shown value is the stored secret');

        // Refresh: no value, nothing repeated.
        $again = $http->get((string) $r->header('Location'));
        $this->assertSeeOther($again, '/');
        $this->assertStringNotContainsString($secret, $again->body);
        $this->assertStringContainsString('already shown or has expired', self::flashText($http->get('/')));

        // The plaintext was never written to the session store.
        foreach (self::sessionFiles(self::$node) as $file) {
            $this->assertStringNotContainsString($secret, (string) file_get_contents($file));
        }
        $this->assertStringContainsString('<code>web-app</code>', $http->get('/')->body);
    }

    public function testRotateIsNotRepeatedByARefreshAndNeedsBothRevealHalves(): void
    {
        $http = $this->admin();
        TestEnv::seedClient('rot-app');
        $page = $http->get('/clients/rot-app');
        $r = $this->submit($http, $page, '/clients/rot-app/rotate-secret');
        $location = (string) $r->header('Location');
        $this->assertStringStartsWith('/reveal/', $location);
        $this->assertStringContainsString('Older secrets stop working in 2 hour(s).', self::flashText($http->get('/clients/rot-app')));

        // Same session cookie but without the reveal cookie (e.g. a copied session): nothing shown.
        $thief = new HttpClient(self::$node->base);
        $thief->cookies = ['authsign_admin' => $http->cookies['authsign_admin']];
        $this->assertSeeOther($thief->get($location), '/');

        $this->assertSeeOther($http->get($location), '/'); // consumed by the attempt above
        $count = (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM client_secrets WHERE client_id = 'rot-app'")->fetchColumn();
        $this->assertSame(2, $count, 'one rotation only');
        $expiring = (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM client_secrets WHERE client_id = 'rot-app' AND expires_at IS NOT NULL")->fetchColumn();
        $this->assertSame(1, $expiring, 'the old secret got the grace expiry');

        $r = $this->submit($http, $http->get('/clients/rot-app'), '/clients/rot-app/rotate-secret');
        $ok = $http->get((string) $r->header('Location'));
        $this->assertSame(200, $ok->status);
        $this->assertStringContainsString('New secret for rot-app', $ok->body);
    }

    public function testClientLifecycle(): void
    {
        $http = $this->admin();
        TestEnv::seedClient('life-app');
        $page = $http->get('/clients/life-app');
        $this->assertSame(200, $page->status);

        $this->assertSeeOther($this->submit($http, $page, '/clients/life-app', ['name' => 'Renamed', 'owner' => '', 'scopes' => 'certificate:read', 'token_ttl' => '300']), '/clients/life-app');
        $page = $http->get('/clients/life-app');
        $this->assertStringContainsString('Client updated.', self::flashText($page));
        $this->assertStringContainsString('Renamed', $page->body);

        $this->submit($http, $page, '/clients/life-app', ['name' => 'x', 'scopes' => 'bad scope', 'token_ttl' => '300']);
        $this->assertStringContainsString("Invalid scope 'bad'", self::flashText($http->get('/clients/life-app')));
        $this->submit($http, $page, '/clients/life-app', ['name' => 'x', 'scopes' => 'a:read', 'token_ttl' => '999999']);
        $this->assertStringContainsString('Token TTL must be between 60 and 3600', self::flashText($http->get('/clients/life-app')));

        $this->assertSeeOther($this->submit($http, $page, '/clients/life-app/delete'), '/clients/life-app');
        $this->assertStringContainsString('Disable the client first', self::flashText($http->get('/clients/life-app')));

        $this->submit($http, $page, '/clients/life-app/disable');
        $page = $http->get('/clients/life-app');
        $this->assertStringContainsString('Client disabled.', self::flashText($page));
        $this->assertStringContainsString('badge rounded-pill text-bg-secondary', $page->body);
        $this->assertNotNull(TestEnv::pdo()->query("SELECT revoked_before FROM clients WHERE id = 'life-app'")->fetchColumn());

        $this->submit($http, $page, '/clients/life-app/delete');
        $this->assertStringContainsString('Tokens of this client may still be valid', self::flashText($http->get('/clients/life-app')));

        $this->submit($http, $page, '/clients/life-app/enable');
        $this->submit($http, $page, '/clients/life-app/clear-revocation');
        $this->assertNull(TestEnv::pdo()->query("SELECT revoked_before FROM clients WHERE id = 'life-app'")->fetchColumn() ?: null);
        $this->submit($http, $page, '/clients/life-app/revoke');
        $this->assertStringContainsString('All tokens revoked.', self::flashText($http->get('/clients/life-app')));

        $sid = (string) TestEnv::pdo()->query("SELECT id FROM client_secrets WHERE client_id = 'life-app'")->fetchColumn();
        $this->assertSeeOther($this->submit($http, $page, "/clients/life-app/secrets/{$sid}/delete"), '/clients/life-app');
        $this->assertSame(0, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM client_secrets WHERE client_id = 'life-app'")->fetchColumn());

        $this->assertSame(404, $http->get('/clients/does-not-exist')->status);
        $this->submit($http, $page, '/clients/ghost/disable');
        $this->assertStringContainsString("Unknown client 'ghost'", self::flashText($http->get('/')));

        $events = TestEnv::pdo()->query("SELECT event FROM audit_log WHERE client_id = 'life-app'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['client_updated', 'client_disabled', 'client_enabled', 'revocation_cleared', 'tokens_revoked', 'secret_deleted'] as $e) {
            $this->assertContains($e, $events);
        }
    }

    public function testCreateErrorsKeepTheFormInput(): void
    {
        $http = $this->admin();
        $r = $this->submit($http, $http->get('/clients/new'), '/clients', ['id' => '1bad', 'name' => 'Keep Me', 'scopes' => 'a:read', 'token_ttl' => '600']);
        $this->assertSeeOther($r, '/clients/new');
        $form = $http->get('/clients/new');
        $this->assertStringContainsString('Client id must be', self::flashText($form));
        $this->assertStringContainsString('value="Keep Me"', $form->body);
    }

    public function testSigningKeyLifecycleWithCoreGuards(): void
    {
        $http = $this->admin();
        $page = $http->get('/keys');
        $this->assertSame(200, $page->status);
        $r = $this->submit($http, $page, '/keys/generate');
        $reveal = $http->get((string) $r->header('Location'));
        $this->assertStringContainsString('PRIVATE KEY-----', $reveal->body);
        $newKid = (string) TestEnv::pdo()->query("SELECT kid FROM signing_keys WHERE status = 'next'")->fetchColumn();
        $this->assertNotSame('', $newKid);
        foreach (self::sessionFiles(self::$node) as $file) {
            $this->assertStringNotContainsString('PRIVATE KEY', (string) file_get_contents($file));
        }

        $signing = TestEnv::key()->kid();
        $page = $http->get('/keys');
        $this->submit($http, $page, "/keys/{$newKid}/activate");
        $this->assertStringContainsString("is not the issuer's signing key", self::flashText($http->get('/keys')));
        $this->submit($http, $page, "/keys/{$signing}/retire");
        $this->assertStringContainsString("current signing key", self::flashText($http->get('/keys')));
        $this->submit($http, $page, "/keys/{$signing}/delete", ['compromised' => '1']);
        $this->assertStringContainsString("current signing key", self::flashText($http->get('/keys')));

        $this->submit($http, $page, "/keys/{$newKid}/retire");
        $this->assertStringContainsString("Key {$newKid} retired.", self::flashText($http->get('/keys')));
        $this->submit($http, $page, "/keys/{$newKid}/delete");
        $this->assertStringContainsString('may still be valid', self::flashText($http->get('/keys')));
        $this->submit($http, $page, "/keys/{$newKid}/delete", ['compromised' => '1']);
        $this->assertStringContainsString("Key {$newKid} removed.", self::flashText($http->get('/keys')));
        $this->submit($http, $page, '/keys/nope/activate');
        $this->assertStringContainsString("Unknown key 'nope'", self::flashText($http->get('/keys')));
    }

    public function testAuditLogPage(): void
    {
        $http = $this->admin();
        $r = $http->get('/audit');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('<code>admin_login</code>', $r->body);
    }

    public function testMethodOverrideIsIgnoredOnTheDashboard(): void
    {
        $http = $this->admin();
        // A GET disguised as POST via _method/header is still a GET (no state change, no 403/400).
        $r = $http->request('GET', '/clients/new?_method=POST', null, ['X-HTTP-Method-Override' => 'POST']);
        $this->assertSame(200, $r->status);
        // A POST disguised as GET is still a POST: CSRF applies.
        $r = $http->request('POST', '/clients', 'id=x&_method=GET', ['X-HTTP-Method-Override' => 'GET', 'Content-Type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(400, $r->status);
    }

    public function testLogout(): void
    {
        $http = $this->admin();
        $page = $http->get('/');
        $this->assertSeeOther($this->submit($http, $page, '/logout'), '/login');
        $this->assertSeeOther($http->get('/'), '/login');
    }
}
