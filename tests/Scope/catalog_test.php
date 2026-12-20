<?php

declare(strict_types=1);

use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Scope\Catalog\ArrayScopeCatalogStore;
use AuthSign\Scope\Catalog\CatalogImportException;
use AuthSign\Scope\Catalog\FileScopeCatalogStore;
use AuthSign\Scope\Catalog\OpenApiCatalogParser;
use AuthSign\Scope\Catalog\ScopeCatalog;
use AuthSign\Scope\Catalog\ScopeCatalogService;
use AuthSign\Scope\Scope;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Support\FixedClock;

function catalogFixture(): string
{
    return (string) file_get_contents(__DIR__ . '/fixtures/openapi-catalog.json');
}

/** @return array<string,array<string,mixed>> */
function catalogModules(array $modules): array
{
    $out = [];
    foreach ($modules as $m) {
        $out[$m['module']] = $m;
    }

    return $out;
}

test('catalog parser: modules follow the ScopeMapper rule and endpoints carry the required scope', function (): void {
    $r = (new OpenApiCatalogParser())->parseJson(catalogFixture());
    $m = catalogModules($r->modules());
    assertSame(['booking', 'customer', 'login', 'orders', 'shop', 'stock', 'storeregister'], array_keys($m));
    assertSame('Orders', $m['orders']['name']);
    assertSame('Orders, carts and shipments', $m['orders']['description']);
    assertSame('Booking', $m['booking']['name'], 'a tag equal to the module wins');
    assertSame('STOCK', $m['stock']['name'], 'a tag equal to the module in another case');
    assertSame('StoreRegister', $m['storeregister']['name'], 'no matching tag: the path spelling');

    $orders = $m['orders']['endpoints'];
    assertSame(3, count($orders), 'v1 + v1_0_1 kept, the case alias skipped');
    $byPath = [];
    foreach ($orders as $e) {
        $byPath[$e['method'] . ' ' . $e['path']] = $e;
    }
    assertSame('orders:read', $byPath['GET /v1/index.php/Orders/getPendingItems']['scope']);
    assertSame('orders:write', $byPath['POST /v1/index.php/Orders/removeItem']['scope']);
    assertTrue($byPath['POST /v1/index.php/Orders/removeItem']['deprecated']);
    assertSame('v1_0_1', $byPath['GET /v1_0_1/index.php/Orders/getPendingItems']['version']);

    $stock = [];
    foreach ($m['stock']['endpoints'] as $e) {
        $stock[$e['method']] = $e['scope'];
    }
    ksort($stock);
    assertSame(['DELETE' => 'stock:write', 'GET' => 'stock:read', 'PATCH' => 'stock:write'], $stock);
    foreach ($m['login']['endpoints'] as $e) {
        assertSame('login:read', $e['scope'], 'HEAD/OPTIONS are read');
    }
    assertSame('/Shop/list', $m['shop']['endpoints'][0]['path']);
    assertSame('', $m['shop']['endpoints'][0]['version']);
    assertSame('v3', $m['customer']['endpoints'][0]['version']);
    assertSame(13, $r->endpointCount());
    assertSame(['' => 1, 'v1' => 8, 'v1_0_1' => 1, 'v2' => 2, 'v3' => 1], $r->versions());
});

test('catalog parser: odd paths are skipped or flagged, never imported silently', function (): void {
    $r = (new OpenApiCatalogParser())->parseJson(catalogFixture());
    $reasons = [];
    foreach ($r->skipped() as $s) {
        $reasons[$s['path']] = $s['reason'];
    }
    assertSame('duplicate of GET /v1/index.php/Orders/getPendingItems', $reasons['/v1/index.php/orders/getPendingItems']);
    assertSame('module segment is not a valid scope module', $reasons['/v1/index.php/{module}/x']);
    assertSame('path has a dot segment', $reasons['/v1/index.php/Base/../etc']);
    assertSame('path does not start with "/"', $reasons['relative/path']);
    assertSame('no HTTP operations', $reasons['/v1/index.php/Base/onlyParameters']);
    assertSame('operation is not an object', $reasons['/v1/index.php/Base/badOperation']);
    assertSame('path has unexpected characters', $reasons['/v1/index.php/Base/<script>']);
    assertSame(7, $r->skippedCount());

    $warn = [];
    foreach ($r->warnings() as $w) {
        $warn[] = $w['path'] . ' ' . $w['reason'];
    }
    assertTrue(in_array('/v1/index.php/StoreRegister no action after the module', $warn, true));
    assertTrue(in_array('/v1/index.php/Stock/getLevels no tags', $warn, true));
});

test('catalog parser: untrusted text is kept as short plain text (no control or bidi characters)', function (): void {
    $m = catalogModules((new OpenApiCatalogParser())->parseJson(catalogFixture())->modules());
    $sick = $m['booking']['endpoints'][0];
    assertSame('<img src=x onerror=alert(1)> Add a booking', $sick['summary'], 'stored as text; the views escape it');
    assertTrue(mb_strlen($sick['description']) <= 500);
    assertSame('…', mb_substr($sick['description'], -1), 'a long description is cut');
    assertSame("<script>alert('tag')</script>", $m['booking']['description']);
    foreach ($m['stock']['endpoints'] as $e) {
        if ($e['method'] === 'GET') {
            assertSame('Stock levels gnp.exe with spaces', $e['summary']);
        }
    }
    $huge = str_repeat('<b>x</b>', 50000);
    $doc = ['openapi' => '3.0.3', 'paths' => ['/v1/index.php/A/b' => ['get' => ['summary' => $huge, 'tags' => [$huge, 'a', 'b', 'c', 'd', 'e', 'f']]]]];
    $e = (new OpenApiCatalogParser())->parse($doc)->modules()[0]['endpoints'][0];
    assertSame(200, mb_strlen($e['summary']));
    assertSame(5, count($e['tags']));
    assertSame(60, mb_strlen($e['tags'][0]));
});

test('catalog parser: refuses what is not a usable OpenAPI document', function (): void {
    $p = new OpenApiCatalogParser(null, 4096, 16);
    $cases = [
        '' => 'The file is empty.',
        '{not json' => 'The file is not valid JSON.',
        '"a string"' => 'The file is not an OpenAPI document (expected a JSON object).',
        '{"paths":{}}' => 'The file is not an OpenAPI 3.x or Swagger 2.0 document (no "openapi"/"swagger" version).',
        '{"openapi":"3.0.0","paths":["/a"]}' => 'The document has no "paths" object.',
        '{"openapi":"3.0.0"}' => 'The document has no "paths" object.',
        '{"openapi":"3.0.0","paths":{"relative":{"get":{}}}}' => 'No usable operations were found in the document.',
        str_repeat('[', 40) . str_repeat(']', 40) => 'The JSON is nested too deeply (limit 16 levels).',
        '{"openapi":"3.0.0","x":"' . str_repeat('a', 5000) . '"}' => 'The file is too large (limit 4 KB).',
    ];
    foreach ($cases as $json => $message) {
        try {
            $p->parseJson((string) $json);
            throw new \RuntimeException('expected a CatalogImportException for ' . substr((string) $json, 0, 30));
        } catch (CatalogImportException $e) {
            assertSame($message, $e->getMessage());
        }
    }
    $many = ['openapi' => '3.0.0', 'paths' => []];
    for ($i = 0; $i < 6; $i++) {
        $many['paths']['/v1/index.php/m' . $i . '/a'] = ['get' => []];
    }
    assertThrows(CatalogImportException::class, function () use ($many): void {
        (new OpenApiCatalogParser(null, 4096, 16, 5))->parse($many);
    }, 'endpoint limit');
    assertThrows(CatalogImportException::class, function () use ($many): void {
        (new OpenApiCatalogParser(null, 4096, 16, 100, 3))->parse($many);
    }, 'module limit');
    assertSame(1, count((new OpenApiCatalogParser())->parse(['swagger' => '2.0', 'paths' => ['/a/b' => ['get' => []]]])->modules()), 'Swagger 2.0 accepted');
});

test('catalog parser: per-route ScopeMapper overrides are honoured', function (): void {
    $p = new OpenApiCatalogParser(new ScopeMapper(['orders/getpendingitems' => 'orders:write']));
    $m = catalogModules($p->parseJson(catalogFixture())->modules());
    foreach ($m['orders']['endpoints'] as $e) {
        if ($e['path'] === '/v1/index.php/Orders/getPendingItems') {
            assertSame('orders:write', $e['scope']);
        }
    }
});

test('scope catalog: coverage follows Scope::grants (write implies read) and reports unknown modules', function (): void {
    $catalog = new ScopeCatalog((new OpenApiCatalogParser())->parseJson(catalogFixture())->modules());
    $cov = $catalog->coverage(Scope::fromArray(['orders:write', 'stock:read', 'ghost:read']));
    assertSame(['orders', 'stock'], array_keys($cov['modules']));
    assertSame(3 + 1, $cov['endpoints'], 'all 3 Orders endpoints (write implies read) + the stock GET');
    assertSame(['ghost:read'], $cov['unknown']);
    assertTrue($catalog->knows('booking:write'));
    assertFalse($catalog->knows('nope:read'));
    assertSame(['v1', 'v1_0_1', 'v2', 'v3'], $catalog->versions());
    assertSame(['GET' => 2, 'POST' => 1], ScopeCatalog::methodCounts($catalog->module('orders')));
});

test('scope catalog stores: array and file round-trip; a planted file is refused', function (): void {
    $modules = (new OpenApiCatalogParser())->parseJson(catalogFixture())->modules();
    $array = new ArrayScopeCatalogStore();
    assertTrue($array->load()->isEmpty());
    $array->replace($modules, 'upload:fixture.json', 1700000000);
    assertSame(13, $array->load()->endpointCount());
    assertSame('upload:fixture.json', $array->load()->source());
    assertSame(1700000000, $array->load()->importedAt());

    $dir = sys_get_temp_dir() . '/authsign-catalog-' . bin2hex(random_bytes(4));
    $file = new FileScopeCatalogStore($dir . '/catalog.json');
    assertTrue($file->load()->isEmpty());
    $file->replace($modules, 'console:fixture.json', 1700000001);
    assertSame(0600, fileperms($dir . '/catalog.json') & 0777);
    $again = (new FileScopeCatalogStore($dir . '/catalog.json'))->load();
    assertSame($array->load()->modules(), $again->modules());
    assertSame(1700000001, $again->importedAt());

    file_put_contents($dir . '/catalog.json', '{"modules":[{"module":"x","endpoints":"nope"},{"module":"y","endpoints":[{"method":"get","path":"/y/a","scope":"y:read"},"junk"]}]}');
    $odd = (new FileScopeCatalogStore($dir . '/catalog.json'))->load();
    assertSame(['y'], array_column($odd->modules(), 'module'), 'malformed rows are dropped');
    assertSame('GET', $odd->module('y')['endpoints'][0]['method']);

    chmod($dir . '/catalog.json', 0666);
    assertThrows(\RuntimeException::class, function () use ($dir): void {
        new FileScopeCatalogStore($dir . '/catalog.json');
    }, 'world-writable file refused (SEC-14)');
    @unlink($dir . '/catalog.json');
    @rmdir($dir);
});

test('scope catalog service: import replaces the catalog, reports changes and is audited', function (): void {
    $admin = new ArrayAdminStore();
    $admin->upsertClient('web', 'Web', null, ['orders:read', 'ghost:write'], 600, true);
    $store = new ArrayScopeCatalogStore();
    $store->replace([['module' => 'old', 'name' => 'Old', 'endpoints' => []]], 'x', 1);
    $service = new ScopeCatalogService($store, $admin, null, new FixedClock(1700000500));

    $report = $service->import(catalogFixture(), 'upload:https://user:pw@example.test/swagger.json?token=abc', 'alice');
    assertSame('upload:https://example.test/swagger.json', $report['source'], 'no credentials or query in the label');
    assertSame(7, $report['modules']);
    assertSame(13, $report['endpoints']);
    assertSame(7, $report['skipped_count']);
    assertSame(['old'], $report['removed']);
    assertSame(7, count($report['added']));
    assertSame(['web' => ['ghost:write']], $report['clients_outside']);
    assertSame(1700000500, $service->catalog()->importedAt());

    $audit = $admin->recentAudit(1)[0];
    assertSame('scope_catalog_imported', $audit['event']);
    assertSame('alice', $audit['actor']);
    assertSame('upload:https://example.test/swagger.json modules=7 endpoints=13 skipped=7', $audit['reason']);

    assertThrows(CatalogImportException::class, function () use ($service): void {
        $service->import('{"openapi":"3.0.0","paths":{}}', 'bad', 'alice');
    });
    assertSame(7, count($service->catalog()->modules()), 'a failed import changes nothing');
    $rows = $admin->recentAudit(10);
    assertSame(['scope_catalog_import_refused', 'scope_catalog_imported'], array_column($rows, 'event'), 'refused imports are audited too (QA-SP-06)');
    assertSame('bad No usable operations were found in the document.', $rows[0]['reason']);
});

test('catalog source label: credentials are removed before truncation, up to the last @ (QA-SP-03)', function (): void {
    $long = 'url:https://svc:' . str_repeat('p', 130) . '@host.example/swagger.json';
    $label = ScopeCatalogService::source($long);
    assertSame('url:https://host.example/swagger.json', $label);
    assertFalse(strpos($label, 'ppp') !== false);
    assertSame('url:https://host/x', ScopeCatalogService::source('url:https://user:pa@ss@host/x'));
    assertSame('url:https://host/x', ScopeCatalogService::source('url:https://user:pa@ss@host/x?token=s3cret#frag'));
    assertSame('upload:a@b.json', ScopeCatalogService::source('upload:a@b.json'), 'an @ outside a URL authority stays');

    $admin = new ArrayAdminStore();
    $svc = new ScopeCatalogService(new ArrayScopeCatalogStore(), $admin);
    $svc->import(catalogFixture(), $long, 'ops');
    assertFalse(strpos((string) $admin->recentAudit(1)[0]['reason'], 'ppp') !== false, 'nothing of the password in the audit log');
});

test('catalog parser: hostile files within the size limit are refused, not fatal, at memory_limit=128M (QA-SP-04)', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-mem-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    $script = $dir . '/parse.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/autoload.php', true) . ';'
        . ' $p = new AuthSign\Scope\Catalog\OpenApiCatalogParser();'
        . ' try { $r = $p->parseJson((string) file_get_contents($argv[1])); echo "OK ", $r->endpointCount(); }'
        . ' catch (AuthSign\Scope\Catalog\CatalogImportException $e) { echo "REFUSED ", $e->getMessage(); }'
        . ' echo " peak=", round(memory_get_peak_usage(true) / 1048576), "M";');
    $paths = [];
    for ($i = 0; $i < 25000; $i++) {
        $paths[] = '"/a' . $i . '":{}';
    }
    $mods = [];
    for ($i = 0; $i < 19000; $i++) {
        $mods[] = '"/v1/index.php/m' . $i . '/a":{"get":{}}';
    }
    $limit = 3145728;
    $cases = [
        'numbers' => ['[' . rtrim(str_repeat('1,', intdiv($limit, 2) - 2), ',') . ']', 'REFUSED The JSON has too many values'],
        'arrays' => [str_repeat('[]', intdiv($limit, 2) - 1), 'REFUSED The JSON has too many objects or arrays'],
        'paths' => ['{"openapi":"3.0.0","paths":{' . implode(',', $paths) . '}}', 'REFUSED Too many paths'],
        'modules' => ['{"openapi":"3.0.0","paths":{' . implode(',', $mods) . '}}', 'REFUSED Too many modules'],
        'one huge string' => ['{"openapi":"3.0.0","paths":{"/a/b":{"get":{"summary":"' . str_repeat('x', $limit - 100) . '"}}}}', 'OK 1'],
    ];
    foreach ($cases as $name => [$json, $expect]) {
        assertTrue(strlen($json) <= $limit, $name . ' fits the size limit');
        file_put_contents($dir . '/in.json', $json);
        $out = (string) shell_exec('XDEBUG_MODE=off ' . escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg($script) . ' ' . escapeshellarg($dir . '/in.json') . ' 2>&1');
        assertTrue(strpos($out, $expect) !== false && stripos($out, 'fatal') === false, $name . ': ' . substr($out, 0, 300));
    }
    foreach (glob($dir . '/*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($dir);
});

test('catalog stores: the in-transaction callback (audit row) failing leaves the catalog unchanged (QA-SP-06)', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-tx-' . bin2hex(random_bytes(4));
    foreach ([new ArrayScopeCatalogStore(), new FileScopeCatalogStore($dir . '/c.json')] as $store) {
        $store->replace([['module' => 'old', 'name' => 'Old', 'endpoints' => []]], 'first', 1);
        assertThrows(\RuntimeException::class, static function () use ($store): void {
            $store->replace([['module' => 'new', 'name' => 'New', 'endpoints' => []]], 'second', 2, static function (): void {
                throw new \RuntimeException('audit failed');
            });
        });
        assertSame(['old'], array_column($store->load()->modules(), 'module'), get_class($store));
        $called = false;
        $store->replace([['module' => 'new', 'name' => 'New', 'endpoints' => []]], 'third', 3, static function () use (&$called): void {
            $called = true;
        });
        assertTrue($called);
        assertSame(['new'], array_column($store->load()->modules(), 'module'));
    }
    assertSame([], glob($dir . '/*.tmp') ?: [], 'no temp file left behind');
    @unlink($dir . '/c.json');
    @rmdir($dir);
});
