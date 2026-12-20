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
    foreach (['removeItem', 'cancelOrder', 'multipleCancel', 'radiologyOrderStatusChange', 'undoCheckIn', 'markNoShow', 'dischargeTransferFacility', 'SaveNoteImage', 'SendSmsRad', 'SignAnesthesiaReport', 'remove-item', 'save_item'] as $w) {
        assertTrue(WriteVerbs::suspect($w), $w);
    }
    foreach (['getSettings', 'getAddress', 'getCancellationReason', 'getDischargeTypeList', 'IsTiuUserCoSign', 'providerList', 'getPendingOrders', 'menuCheck', ''] as $r) {
        assertFalse(WriteVerbs::suspect($r), $r);
    }
    assertSame(['get', 'sms', 'list'], WriteVerbs::words('getSMSList'));
});

test('route map: URL rules are read as text (never executed), params and bad routes skipped', function (): void {
    $r = UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures/hakeem-api');
    assertSame(3, $r['files'], 'only <vN…>/modules/*/config/main.php');
    assertSame(2, $r['skipped'], '<id> pattern and an invalid route');
    $index = UrlRuleRouteMap::index($r['rows']);
    assertSame('orders/item/remove-item', UrlRuleRouteMap::resolve($index, 'v1', 'GET', 'orders/removeItem'));
    assertSame('orders/item/remove-item', UrlRuleRouteMap::resolve($index, 'v1_0_1', 'GET', '/orders/removeItem'));
    assertSame('adt/movement/save-movement', UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'ADT/saveMovment'), 'URL spelling ≠ action id');
    assertSame('adt/main/both', UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'ADT/both'), 'GET,POST rules');
    assertSame(null, UrlRuleRouteMap::resolve($index, 'v1', 'POST', 'orders/removeItem'), 'verb matters');
    assertSame(null, UrlRuleRouteMap::resolve($index, 'v2', 'GET', 'orders/removeItem'), 'version matters');
    foreach ($r['rows'] as $row) {
        assertFalse(strpos(implode(' ', $row), 'fixture-not-a-secret') !== false, 'only rule lines are kept');
    }
    assertThrows(\RuntimeException::class, static function (): void {
        UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures');
    }, 'no config files');
});

test('catalog + overrides: the catalog shows what the guard will require (QA-SP-01, OBS-SP-01)', function (): void {
    [$svc, $admin] = overrideService();
    $e = overrideEndpoints($svc);
    assertTrue($e['GET /v1/index.php/orders/removeItem']['suspect'], 'suspect even before the route map');
    assertSame(null, $e['GET /v1/index.php/orders/removeItem']['route']);
    assertFalse($e['GET /v1/index.php/ADT/getSettings']['suspect']);
    assertFalse($e['POST /v1/index.php/ADT/saveMovment']['suspect'], 'only GET/HEAD/OPTIONS');

    $map = UrlRuleRouteMap::fromDirectory(__DIR__ . '/fixtures/hakeem-api');
    $rep = $svc->importRouteMap($map['rows'], 'console:hakeem-api', 'ops');
    assertSame(['rules' => 10, 'endpoints' => 9, 'linked' => 8], $rep);
    $e = overrideEndpoints($svc);
    assertSame('integration/patient/delete-patient-link', $e['GET /v1/index.php/patients/deletePatientLink']['route']);
    assertSame('integration:read', $e['GET /v1/index.php/patients/deletePatientLink']['scope'], 'the guard uses the route module, not the URL module');

    $sug = $svc->suggestions();
    $routes = array_column($sug, 'route');
    assertSame([null, 'orders/item/remove-item', 'adt/discharge/discharge-transfer-facility', 'adt/order/cancel-order', 'integration/patient/delete-patient-link'], array_merge(array_filter($routes, 'is_null'), array_values(array_filter($routes))));
    foreach ($sug as $s) {
        if ($s['route'] === 'orders/item/remove-item') {
            assertSame(['/v1/index.php/orders/removeItem', '/v1_0_1/index.php/orders/removeItem'], $s['paths'], 'one suggestion per guard route');
            assertSame('adt:write', $s['suggested']);
        }
    }

    // Accept: only current suggestions, scope computed by the server; never automatic.
    assertSame(1, $svc->acceptSuggestions(['orders/item/remove-item', 'adt/main/get-settings', 'bad route!'], true, 'alice'));
    assertSame(1, $svc->acceptSuggestions(['adt/discharge/discharge-transfer-facility'], false, 'alice'));
    $e = overrideEndpoints($svc);
    foreach (['GET /v1/index.php/orders/removeItem', 'GET /v1_0_1/index.php/orders/removeItem'] as $k) {
        assertSame('adt:write', $e[$k]['scope']);
        assertSame('adt:write', $e[$k]['override']);
        assertFalse($e[$k]['suspect']);
    }
    assertTrue($e['GET /v1/index.php/ADT/dischargeTransferFacility']['reviewed']);
    assertSame('adt:read', $e['GET /v1/index.php/ADT/dischargeTransferFacility']['scope'], 'reviewed keeps the verb rule');
    assertSame(['orders/item/remove-item' => 'adt:write'], $svc->exportOverrides(), 'reviewed rows are not exported');

    $cov = $svc->catalog()->coverage(Scope::fromArray(['adt:read']));
    assertSame(5, $cov['endpoints'], 'adt:read no longer covers the two removeItem GETs');

    $svc->setOverride('/Claim/Order/Cancel-Order/', 'CLAIM:WRITE', "<b>manual</b>\u{202E}", 'bob');
    $o = $svc->overrides()['claim/order/cancel-order'];
    assertSame('claim:write', $o['scope']);
    assertSame('<b>manual</b>', $o['reason'], 'cleaned text (escaped by the views)');
    assertThrows(\InvalidArgumentException::class, static function () use ($svc): void {
        $svc->setOverride('adt/x', 'adt:admin', '', 'bob');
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
