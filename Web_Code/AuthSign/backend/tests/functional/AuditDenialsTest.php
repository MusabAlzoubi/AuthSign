<?php

declare(strict_types=1);

namespace backend\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\TestEnv;

/**
 * Audit log paging and filters, the Access denied (API) page, the shared pager and the
 * dashboard's range switch, trends and unauthorized-attempts panel.
 */
final class AuditDenialsTest extends DashboardTestCase
{
    /** Kept for the test's lifetime: the server stops when the object goes away. */
    private ?\common\tests\_support\HttpServer $node = null;

    protected function setUp(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('watcher', self::VIEWER_PW, 'viewer');
        TestEnv::seedClient('app-a', ['orders:read']);
    }

    private function viewer(): HttpClient
    {
        $this->node = self::node();
        $http = new HttpClient($this->node->base);
        $this->login($http, 'watcher', self::VIEWER_PW);

        return $http;
    }

    private static function audit(string $event, ?string $client, ?string $ip, ?string $reason, int $agoSeconds, ?string $actor = null): void
    {
        $st = TestEnv::pdo()->prepare('INSERT INTO audit_log (event, actor, client_id, ip, reason, at) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([$event, $actor, $client, $ip, $reason, gmdate('Y-m-d H:i:s', time() - $agoSeconds)]);
    }

    private static function denial(string $route, string $reason, ?string $client, ?string $ip, int $agoSeconds, ?string $jti = null): void
    {
        $st = TestEnv::pdo()->prepare('INSERT INTO guard_denials (at, received_at, reporter, api, api_version, client_id, reason, route, method, required_scope, ip, jti) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([time() - $agoSeconds, time(), 'gateway', 'example-api', 'v1', $client, $reason, $route, 'GET', $reason === 'insufficient_scope' ? 'orders:read' : null, $ip, $jti]);
    }

    public function testAuditPagesWithFiltersKeptInTheUrl(): void
    {
        for ($i = 0; $i < 60; $i++) {
            self::audit('client_updated', 'app-a', null, 'change ' . $i, 60 + $i, 'root');
        }
        self::audit('key_generated', null, null, 'kid=k-1', 30, 'root');
        self::audit('token_denied', 'app-a', '10.2.3.4', 'invalid_client:wrong_secret', 20);
        $http = $this->viewer();

        $p1 = $http->get('/audit?client=app-a&per=25');
        $this->assertSame(200, $p1->status);
        $this->assertStringContainsString('62 event(s) match.', $p1->body);
        $this->assertSame(25, substr_count($p1->body, '<td data-label="When (UTC)"'));
        $this->assertStringContainsString('Page 1 of 3', $p1->body);
        $this->assertStringContainsString('aria-current="page">1</span>', $p1->body);
        $this->assertMatchesRegularExpression('#href="/audit\?client=app-a&amp;from=[0-9-]+&amp;to=[0-9-]+&amp;per=25&amp;page=2"#', $p1->body, 'page links keep the filters, dates and page size');
        // newest first
        $all = $http->get('/audit');
        $this->assertLessThan(strpos($all->body, 'kid=k-1'), strpos($all->body, 'invalid_client:wrong_secret'));
        $this->assertLessThan(strpos($all->body, 'change 0<'), strpos($all->body, 'kid=k-1'));
        $p3 = $http->get('/audit?client=app-a&per=25&page=3');
        $this->assertSame(12, substr_count($p3->body, '<td data-label="When (UTC)"'));
        $this->assertStringContainsString('rel="prev"', $p3->body);
        $this->assertStringNotContainsString('rel="next"', $p3->body);

        $f = $http->get('/audit?event=client_updated&q=change+5&per=100');
        $this->assertStringContainsString('11 event(s) match.', $f->body, 'change 5 and change 50..59');
        $this->assertStringContainsString('<option value="client_updated" selected>', $f->body);
        $ip = $http->get('/audit?ip=10.2.3.4');
        $this->assertStringContainsString('1 event(s) match.', $ip->body);
        $old = $http->get('/audit?from=2001-01-01&to=2001-01-02');
        $this->assertStringContainsString('Nothing matches these filters.', $old->body);
        // Unknown values are ignored, injection is a plain value.
        foreach (['/audit?event=x%27+OR+1%3D1', '/audit?per=7&page=-3', '/audit?q=%25', "/audit?client=' OR 1=1 -- "] as $u) {
            $this->assertSame(200, $http->get(str_replace(' ', '+', $u))->status, $u);
        }
        $this->assertStringContainsString('Nothing matches these filters.', $http->get('/audit?q=%25%25zz')->body);
        $this->assertStringContainsString('62 event(s) match.', $http->get('/audit?client=app-a&per=7')->body, 'a bad page size falls back to 50');
        $this->assertSame(50, substr_count($http->get('/audit?client=app-a&per=7')->body, '<td data-label="When (UTC)"'));
    }

    public function testDenialsPageFiltersGroupsAndEscapes(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::denial('orders/item/view', 'insufficient_scope', 'app-a', '10.0.0.' . ($i % 3), 100 + $i, 'jti' . $i);
        }
        self::denial('orders/list', 'missing_token', null, '10.9.9.9', 50);
        self::denial('billing/<x>', 'token_expired', null, null, 40);
        $http = $this->viewer();
        $page = $http->get('/denials');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('class="dropdown-item active" aria-current="page" href="/denials"', $page->body);
        $this->assertStringContainsString('32 denied request(s) match.', $page->body);
        $this->assertStringContainsString('<h2>By route</h2>', $page->body);
        $this->assertStringContainsString('href="/denials?route=orders%2Fitem%2Fview&amp;from=', $page->body);
        $this->assertStringContainsString('billing/&lt;x&gt;', $page->body);
        $this->assertStringNotContainsString('billing/<x>', $page->body);
        $this->assertStringContainsString('(no valid token)', $page->body);

        $this->assertStringContainsString('30 denied request(s) match.', $http->get('/denials?client=app-a')->body);
        $this->assertStringContainsString('1 denied request(s) match.', $http->get('/denials?reason=missing_token')->body);
        $this->assertStringContainsString('31 denied request(s) match.', $http->get('/denials?route=orders/')->body);
        $this->assertStringContainsString('1 denied request(s) match.', $http->get('/denials?ip=10.9.9.9')->body);
        $p2 = $http->get('/denials?client=app-a&per=25&page=2');
        $this->assertSame(5, substr_count($p2->body, '<td data-label="When (UTC)"'));
        $this->assertMatchesRegularExpression('#href="/denials\?client=app-a&amp;from=[0-9-]+&amp;to=[0-9-]+&amp;per=25&amp;page=1"#', $p2->body);
        $this->assertStringContainsString('32 denied request(s) match.', $http->get('/denials?reason=because')->body, 'unknown reason ignored');

        // The client page links here.
        $this->assertStringContainsString('href="/denials?client=app-a"', $http->get('/clients/app-a')->body);
    }

    public function testDashboardRangeTrendAndUnauthorizedPanel(): void
    {
        // Current 7 days: 4 wrong-secret, 1 forbidden, 2 API denials. Previous 7 days: 2 wrong-secret.
        foreach ([3600, 7200, 9000, 86400 * 2] as $ago) {
            self::audit('token_denied', 'app-a', '10.6.6.6', 'invalid_client:wrong_secret', $ago);
        }
        self::audit('admin_forbidden', null, null, 'ip=10.7.7.7 POST /admins/role', 600, 'watcher');
        foreach ([86400 * 8, 86400 * 9] as $ago) {
            self::audit('token_denied', 'app-a', '10.6.6.6', 'invalid_client:wrong_secret', $ago);
        }
        self::denial('orders/item/view', 'insufficient_scope', 'app-a', '10.0.0.1', 300);
        self::denial('orders/item/view', 'missing_token', null, '10.0.0.2', 400);
        $http = $this->viewer();

        $home = $http->get('/');
        $this->assertSame(200, $home->status);
        $this->assertStringContainsString('<a href="/" aria-current="true">Last 7 days</a>', $home->body);
        $this->assertStringContainsString('up 100% vs previous 7 days', $home->body, 'denied 4 vs 2');
        $this->assertStringContainsString('Unauthorized attempts', $home->body);
        $this->assertMatchesRegularExpression('#Token requests with wrong or unknown credentials</a><span class="n">4</span>#', $home->body);
        $this->assertMatchesRegularExpression('#Dashboard actions without permission</a><span class="n">1</span>#', $home->body);
        $this->assertMatchesRegularExpression('#API requests denied by the guards</a><span class="n">2</span>#', $home->body);
        $this->assertStringContainsString('/failures?ip=10.6.6.6&amp;from=', $home->body, 'top IPs link to the filtered failures');
        $this->assertStringContainsString('/failures?client=app-a&amp;from=', $home->body);
        $this->assertStringContainsString('/denials?client=app-a&amp;from=', $home->body);

        $day = $http->get('/?range=24h');
        $this->assertStringContainsString('aria-current="true">Last 24 hours</a>', $day->body);
        $this->assertStringContainsString('per hour, last 24 hours', $day->body);
        $this->assertMatchesRegularExpression('#Token requests with wrong or unknown credentials</a><span class="n">3</span>#', $day->body);
        $this->assertStringContainsString('new vs previous 24 hours', $day->body, 'nothing in the 24 hours before');
        $month = $http->get('/?range=30d');
        $this->assertMatchesRegularExpression('#Token requests with wrong or unknown credentials</a><span class="n">6</span>#', $month->body);
        $this->assertSame(200, $http->get('/?range=forever')->status);

        // Arabic strings for the new parts.
        $http->get('/lang/ar?r=/');
        $ar = $http->get('/');
        $this->assertStringContainsString('محاولات دون صلاحية', $ar->body);
        $this->assertStringContainsString('وصول مرفوض (API)', $ar->body);
    }

    public function testTokensAndFailuresUseTheSharedPager(): void
    {
        $pdo = TestEnv::pdo();
        for ($i = 0; $i < 30; $i++) {
            $pdo->exec("INSERT INTO issued_tokens (jti, client_id, scope, issued_at, expires_at) VALUES ('t{$i}', 'app-a', 'orders:read', " . (time() - 100 - $i) . ', ' . (time() + 500) . ')');
            self::audit('token_denied', 'app-a', '10.1.1.1', 'invalid_scope:scope_not_allowed', 100 + $i);
        }
        $http = $this->viewer();
        $t = $http->get('/tokens?per=25&page=2');
        $this->assertStringContainsString('Page 2 of 2', $t->body);
        $this->assertStringContainsString('<input type="hidden" name="per" value="25">', $t->body);
        $f = $http->get('/failures?per=25');
        $this->assertStringContainsString('href="/failures?', $f->body);
        $this->assertStringContainsString('per=25&amp;page=2"', $f->body);
        $this->assertStringContainsString('Per page', $f->body);
    }
}
