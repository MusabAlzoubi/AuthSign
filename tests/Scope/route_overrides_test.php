<?php

declare(strict_types=1);

use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Scope\Catalog\ArrayScopeCatalogStore;
use AuthSign\Scope\Catalog\FileScopeCatalogStore;
use AuthSign\Scope\Catalog\ScopeCatalogService;
use AuthSign\Scope\Catalog\UrlRuleRouteMap;
use AuthSign\Scope\Catalog\WriteVerbs;
use AuthSign\Scope\Scope;
use AuthSign\Support\FixedClock;

/** @return array{0:ScopeCatalogService,1:ArrayAdminStore,2:ArrayScopeCatalogStore} */
function overrideService(): array
{
    $admin = new ArrayAdminStore();
    $store = new ArrayScopeCatalogStore();
    $svc = new ScopeCatalogService($store, $admin, null, new FixedClock(1700000000));
    $svc->import((string) file_get_contents(__DIR__ . '/fixtures/openapi-overrides.json'), 'fixture', 'alice');

    return [$svc, $admin, $store];
}

/** @return array<string,array<string,mixed>> "METHOD path" => endpoint */
function overrideEndpoints(ScopeCatalogService $svc): array
{
    $out = [];
    foreach ($svc->catalog()->modules() as $m) {
        foreach ($m['endpoints'] as $e) {
            $out[$e['method'] . ' ' . $e['path']] = $e;
        }
    }

    return $out;
}

test('write verbs: GET names that look like writes, without false hits like getSettings', function (): void {
    foreach (['removeItem', 'closeOrder', 'multipleCancel', 'shipmentStatusChange', 'undoCheckout', 'markShipped', 'stockTransferWarehouse', 'SaveProfileImage', 'SendSmsReceipt', 'SignDeliveryReport', 'remove-item', 'save_item'] as $w) {
        assertTrue(WriteVerbs::suspect($w), $w);
    }
    foreach (['getSettings', 'getAddress', 'getCancellationReason', 'getShippingTypeList', 'IsUserCoSign', 'supplierList', 'getPendingItems', 'menuCheck', ''] as $r) {
        assertFalse(WriteVerbs::suspect($r), $r);
    }
    assertSame(['get', 'sms', 'list'], WriteVerbs::words('getSMSList'));
});

test('route map: URL rules are read as text (never executed), params and bad routes skipped', function (): void {
    $r = UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures/sample-api');
    assertSame(3, $r['files'], 'only <vN…>/modules/*/config/main.php');
    assertSame(2, $r['skipped'], '<id> pattern and an invalid route');
    $index = UrlRuleRouteMap::index($r['rows']);
    assertSame('orders/item/remove-item', UrlRuleRouteMap::resolve($index, 'v1', 'GET', 'Orders/removeItem'));
    assertSame('orders/item/remove-item', UrlRuleRouteMap::resolve($index, 'v1_0_1', 'GET', '/Orders/removeItem'));
    assertSame('orders/shipment/save-shipment', UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'Orders/saveShipment'), 'URL spelling ≠ action id');
    assertSame('orders/main/both', UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'Orders/both'), 'GET,POST rules');
    assertSame(null, UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'Orders/removeItem'), 'verb matters');
    assertSame(null, UrlRuleRouteMap::resolve($index, 'v2', 'GET', 'Orders/removeItem'), 'version matters');
    foreach ($r['rows'] as $row) {
        assertFalse(strpos(implode(' ', $row), 'fixture-not-a-secret') !== false, 'only rule lines are kept');
    }
    assertThrows(\RuntimeException::class, static function (): void {
        UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures');
    }, 'no config files');
});

test('catalog + overrides: the catalog shows what the guard will require', function (): void {
    [$svc, $admin] = overrideService();
    $e = overrideEndpoints($svc);
    assertTrue($e['GET /v1/index.php/Orders/removeItem']['suspect'], 'suspect even before the route map');
    assertSame(null, $e['GET /v1/index.php/Orders/removeItem']['route']);
    assertFalse($e['GET /v1/index.php/Orders/getSettings']['suspect']);
    assertFalse($e['POST /v1/index.php/Orders/saveShipment']['suspect'], 'only GET/HEAD/OPTIONS');

    $map = UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures/sample-api');
    $rep = $svc->importRouteMap($map['rows'], 'console:sample-api', 'ops');
    assertSame(['rules' => 10, 'endpoints' => 9, 'linked' => 8, 'rules_only' => 2], $rep);
    $e = overrideEndpoints($svc);
    $fromRules = [];
    foreach ($e as $k => $row) {
        if (($row['source'] ?? '') === 'rules') {
            $fromRules[$k] = $row['route'] . ' ' . $row['scope'];
        }
    }
    assertSame([
        'GET /v1/index.php/Orders/both' => 'orders/main/both orders:read',
        'POST /v1/index.php/Orders/both' => 'orders/main/both orders:write',
    ], $fromRules, 'URL rules the OpenAPI document does not list are in the catalog too');
    assertSame('integration/customer/delete-customer-link', $e['GET /v1/index.php/customers/deleteCustomerLink']['route']);
    assertSame('integration:read', $e['GET /v1/index.php/customers/deleteCustomerLink']['scope'], 'the guard uses the route module, not the URL module');

    $sug = $svc->suggestions();
    $routes = array_column($sug, 'route');
    assertSame([null, 'integration/customer/delete-customer-link', 'orders/item/remove-item', 'orders/order/close-order', 'orders/stock/stock-transfer-warehouse'], array_merge(array_filter($routes, 'is_null'), array_values(array_filter($routes))));
    foreach ($sug as $s) {
        if ($s['route'] === 'orders/item/remove-item') {
            assertSame(['/v1/index.php/Orders/removeItem', '/v1_0_1/index.php/Orders/removeItem'], $s['paths'], 'one suggestion per guard route');
            assertSame('orders:write', $s['suggested']);
        }
    }

    // Accept: only current suggestions, scope computed by the server; never automatic.
    assertSame(1, $svc->acceptSuggestions(['orders/item/remove-item', 'orders/main/get-settings', 'bad route!'], true, 'alice'));
    assertSame(1, $svc->acceptSuggestions(['orders/stock/stock-transfer-warehouse'], false, 'alice'));
    $e = overrideEndpoints($svc);
    foreach (['GET /v1/index.php/Orders/removeItem', 'GET /v1_0_1/index.php/Orders/removeItem'] as $k) {
        assertSame('orders:write', $e[$k]['scope']);
        assertSame('orders:write', $e[$k]['override']);
        assertFalse($e[$k]['suspect']);
    }
    assertTrue($e['GET /v1/index.php/Orders/stockTransferWarehouse']['reviewed']);
    assertSame('orders:read', $e['GET /v1/index.php/Orders/stockTransferWarehouse']['scope'], 'reviewed keeps the verb rule');
    assertSame(['orders/item/remove-item' => 'orders:write'], $svc->exportOverrides(), 'reviewed rows are not exported');

    $cov = $svc->catalog()->coverage(Scope::fromArray(['orders:read']));
    assertSame(6, $cov['endpoints'], 'orders:read no longer covers the two removeItem GETs (GET Orders/both, from the URL rules, is counted)');

    $svc->setOverride('/Claim/Order/Cancel-Order/', 'CLAIM:WRITE', "<b>manual</b>\u{202E}", 'bob');
    $o = $svc->overrides()['claim/order/cancel-order'];
    assertSame('claim:write', $o['scope']);
    assertSame('<b>manual</b>', $o['reason'], 'cleaned text (escaped by the views)');
    assertThrows(\InvalidArgumentException::class, static function () use ($svc): void {
        $svc->setOverride('orders/x', 'orders:admin', '', 'bob');
    });
    $svc->removeOverride('claim/order/cancel-order', 'bob');
    assertThrows(\InvalidArgumentException::class, static function () use ($svc): void {
        $svc->removeOverride('claim/order/cancel-order', 'bob');
    });
    $events = array_column($admin->recentAudit(20), 'event');
    foreach (['scope_routes_imported', 'scope_override_set', 'scope_override_reviewed', 'scope_override_removed'] as $ev) {
        assertTrue(in_array($ev, $events, true), $ev);
    }
});

test('catalog stores keep the route map and overrides (array, file); a catalog import keeps them', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-ovr-' . bin2hex(random_bytes(4));
    $file = new FileScopeCatalogStore($dir . '/c.json');
    $file->replaceRouteMap([['version' => 'v1', 'verb' => 'GET', 'pattern' => 'A/b', 'route' => 'a/x/b']]);
    $file->putOverride('a/x/b', 'a:write', 'why', 'alice', 5);
    $file->putOverride('a/x/c', null, 'reviewed', 'alice', 6);
    $file->replace([['module' => 'a', 'name' => 'A', 'endpoints' => []]], 's', 7);
    $again = new FileScopeCatalogStore($dir . '/c.json');
    assertSame('a/x/b', $again->routeMap()[0]['route']);
    assertSame(['a/x/b', 'a/x/c'], array_keys($again->overrides()));
    assertSame(null, $again->overrides()['a/x/c']['scope']);
    $again->deleteOverride('a/x/b');
    assertSame(['a/x/c'], array_keys((new FileScopeCatalogStore($dir . '/c.json'))->overrides()));
    @unlink($dir . '/c.json');
    @rmdir($dir);
});

test('catalog: endpoint scopes cover exactly the endpoints of their linked route (all versions)', function (): void {
    [$svc] = overrideService();
    $map = UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures/sample-api');
    $svc->importRouteMap($map['rows'], 'console:sample-api', 'ops');
    $catalog = $svc->catalog();
    $e = overrideEndpoints($svc);
    assertSame('orders/item/remove-item', \AuthSign\Scope\Catalog\ScopeCatalog::endpointScope($e['GET /v1/index.php/Orders/removeItem']));
    assertSame(null, \AuthSign\Scope\Catalog\ScopeCatalog::endpointScope($e['GET /v1/index.php/Orders/removeUnmapped']), 'no URL rule, no endpoint scope');

    $cov = $catalog->coverage(Scope::fromArray(['orders/item/remove-item', 'ghost/x/y']));
    assertSame(2, $cov['endpoints'], 'v1 + v1_0_1 share the route');
    assertSame(['orders'], array_keys($cov['modules']));
    assertSame(['ghost/x/y'], $cov['unknown'], 'a valid endpoint scope whose route is not in the catalog');
    assertTrue($catalog->knows('orders/item/remove-item'));
    assertFalse($catalog->knows('orders/item'));

    // With an override the GET needs orders:write; orders:read + the endpoint scope still reaches it.
    $svc->setOverride('orders/item/remove-item', 'orders:write', 'test', 'alice');
    $cov = $svc->catalog()->coverage(Scope::fromArray(['orders:read', 'orders/item/remove-item']));
    $read = $svc->catalog()->coverage(Scope::fromArray(['orders:read']));
    assertSame($read['endpoints'] + 2, $cov['endpoints']);
});
