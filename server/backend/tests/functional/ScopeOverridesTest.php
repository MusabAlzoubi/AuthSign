<?php

declare(strict_types=1);

namespace backend\tests\functional;

use common\tests\_support\Console;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;

/** Route overrides (OBS-SP-01, QA-SP-01): suggestions, accept, manual edit, export, badges, roles. */
final class ScopeOverridesTest extends DashboardTestCase
{
    private static HttpServer $node;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('ro', self::VIEWER_PW, 'viewer');
        $fixtures = TestEnv::repo() . '/tests/Scope/fixtures';
        Console::run(['scope-catalog/import', $fixtures . '/openapi-overrides.json']);
        Console::run(['scope-catalog/routes', $fixtures . '/sample-api']);
        self::$node = self::node(['AUTH_ADMIN_LOGIN_LIMIT' => '1000']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$node->stop();
    }

    private function as(string $user, string $password): HttpClient
    {
        $http = new HttpClient(self::$node->base);
        $this->assertSeeOther($this->login($http, $user, $password), '/');

        return $http;
    }

    /** @return array<string,array<string,mixed>> */
    private static function overrides(): array
    {
        return (new \AuthSign\Scope\Catalog\PdoScopeCatalogStore(TestEnv::pdo()))->overrides();
    }

    public function testViewerSeesOverridesReadOnly(): void
    {
        $viewer = $this->as('ro', self::VIEWER_PW);
        $page = $viewer->get('/scopes/overrides');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('orders/item/remove-item', $page->body);
        $this->assertStringNotContainsString('name="routes[]"', $page->body, 'no accept controls for viewers');
        $this->assertStringNotContainsString('/scopes/overrides/delete', $page->body);
        $r = $this->submit($viewer, $page, '/scopes/overrides/accept', ['routes' => ['orders/item/remove-item'], 'as' => 'write']);
        $this->assertSame(403, $r->status);
        $r = $this->submit($viewer, $page, '/scopes/overrides', ['route' => 'a/b/c', 'scope' => 'a:write']);
        $this->assertSame(403, $r->status);
        $this->assertSame([], self::overrides());
    }

    public function testSuggestionsAreShownAndBadgedButNeverApplied(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $page = $admin->get('/scopes/overrides');
        $this->assertStringContainsString('value="orders/item/remove-item"', $page->body);
        $this->assertStringContainsString('route unknown', $page->body, '/Orders/removeUnmapped has no URL rule');
        $this->assertStringNotContainsString('get-settings', $page->body, 'getSettings is not a suggestion');
        $catalog = $admin->get('/scopes');
        $this->assertSame(6, substr_count($catalog->body, 'class="bdg sus"'), 'removeItem ×2, closeOrder, stockTransferWarehouse, removeUnmapped, deleteCustomerLink');
        $this->assertStringContainsString('title="Guard route: orders/item/remove-item"', $catalog->body);
        $this->assertStringContainsString('data-scope="integration:read"', $catalog->body, 'the route module (integration), not the URL module (customers)');
        $this->assertSame([], self::overrides(), 'nothing applied by looking');
        $this->assertSame(400, $admin->post('/scopes/overrides/accept', ['routes' => ['orders/item/remove-item'], 'as' => 'write'])->status, 'CSRF');
    }

    public function testAcceptOneThenBulkAndExport(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $page = $admin->get('/scopes/overrides');
        // One by one, with a forged scope field that must be ignored (the server computes it).
        $r = $this->submit($admin, $page, '/scopes/overrides/accept', ['routes' => ['orders/item/remove-item'], 'as' => 'write', 'scope' => 'orders:read']);
        $this->assertSeeOther($r, '/scopes/overrides');
        $this->assertSame('orders:write', self::overrides()['orders/item/remove-item']['scope']);
        $this->assertStringContainsString('1 route(s) now require write.', self::flashText($admin->get('/scopes/overrides')));

        // Bulk: a non-suggested route in the list is ignored.
        $page = $admin->get('/scopes/overrides');
        $r = $this->submit($admin, $page, '/scopes/overrides/accept', [
            'routes' => ['orders/order/close-order', 'integration/customer/delete-customer-link', 'orders/main/get-settings', '../x'],
            'as' => 'write',
        ]);
        $this->assertSeeOther($r, '/scopes/overrides');
        $page = $admin->get('/scopes/overrides');
        $this->assertStringContainsString('2 route(s) now require write.', self::flashText($page));
        $page = $admin->get('/scopes/overrides');
        $this->assertSeeOther($this->submit($admin, $page, '/scopes/overrides/accept', ['routes' => ['orders/stock/stock-transfer-warehouse'], 'as' => 'reviewed']), '/scopes/overrides');
        $o = self::overrides();
        $this->assertSame(['integration/customer/delete-customer-link', 'orders/item/remove-item', 'orders/order/close-order', 'orders/stock/stock-transfer-warehouse'], array_keys($o));
        $this->assertNull($o['orders/stock/stock-transfer-warehouse']['scope']);
        $this->assertSame('integration:write', $o['integration/customer/delete-customer-link']['scope']);

        $page = $admin->get('/scopes/overrides');
        $this->assertStringContainsString('    &#039;orders/item/remove-item&#039; =&gt; &#039;orders:write&#039;,', $page->body, 'PHP export');
        $this->assertStringContainsString('&quot;orders/order/close-order&quot;: &quot;orders:write&quot;', $page->body, 'JSON export');
        $this->assertStringNotContainsString('stock-transfer-warehouse&#039; =&gt;', $page->body, 'reviewed rows are not exported');
        $this->assertStringContainsString('data-copy="ovr-php"', $page->body);

        $catalog = $admin->get('/scopes');
        $this->assertSame(1, substr_count($catalog->body, 'class="bdg sus"'), 'only removeUnmapped is left');
        $this->assertSame(4, substr_count($catalog->body, 'class="bdg ovr"'), 'removeItem ×2, closeOrder, deleteCustomerLink');
        $this->assertMatchesRegularExpression('#data-scope="orders:write"[^>]*><span class="mb">GET</span><code class="p" title="Guard route: orders/item/remove-item"#', $catalog->body);

        $events = TestEnv::pdo()->query("SELECT event, actor, reason FROM audit_log WHERE event LIKE 'scope_override%' ORDER BY id")->fetchAll();
        $this->assertSame(['scope_override_set', 'scope_override_set', 'scope_override_set', 'scope_override_reviewed'], array_column($events, 'event'));
        $this->assertSame('root', $events[0]['actor']);
        $this->assertSame('orders/item/remove-item => orders:write', $events[0]['reason']);
    }

    public function testClientCoverageFollowsOverrides(): void
    {
        TestEnv::seedClient('reader', ['orders:read']);
        $admin = $this->as('root', self::ADMIN_PW);
        $page = $admin->get('/clients/reader');
        $this->assertStringContainsString('(4 endpoints in 1 modules)', $page->body, 'orders:read no longer covers removeItem ×2 or closeOrder');
    }

    public function testManualOverrideEditAndRemove(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $page = $admin->get('/scopes/overrides');
        $r = $this->submit($admin, $page, '/scopes/overrides', ['route' => ' /Claim/Orders/Sign-Order ', 'scope' => 'claim:write', 'reason' => '<img src=x onerror=alert(1)>']);
        $this->assertSeeOther($r, '/scopes/overrides');
        $page = $admin->get('/scopes/overrides');
        $this->assertStringContainsString('<code>claim/orders/sign-order</code>', $page->body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $page->body);
        $this->assertStringNotContainsString('<img src=x', $page->body);
        foreach ([['route' => 'bad route', 'scope' => 'a:write'], ['route' => 'a/b', 'scope' => 'a:admin']] as $bad) {
            $page = $admin->get('/scopes/overrides');
            $this->assertSeeOther($this->submit($admin, $page, '/scopes/overrides', $bad), '/scopes/overrides');
            $this->assertNotSame('', self::flashText($admin->get('/scopes/overrides')));
        }
        $this->assertArrayNotHasKey('a/b', self::overrides());
        $page = $admin->get('/scopes/overrides');
        $this->assertSeeOther($this->submit($admin, $page, '/scopes/overrides/delete', ['route' => 'claim/orders/sign-order']), '/scopes/overrides');
        $this->assertArrayNotHasKey('claim/orders/sign-order', self::overrides());
        $this->assertSame('1', (string) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'scope_override_removed'")->fetchColumn());
    }
}
