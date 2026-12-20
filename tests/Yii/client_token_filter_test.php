<?php

declare(strict_types=1);

use AuthSign\Yii\ClientTokenFilter;
use yii\base\InvalidConfigException;

if (!class_exists(\yii\base\ActionFilter::class)) {
    require_once __DIR__ . '/stubs.php';
}

/** @param array<string,mixed> $extra */
function ctf_config(array $extra = []): array
{
    return array_merge([
        'issuer' => 'https://auth.hakeem.internal',
        'audience' => 'hakeem-api',
        'jwksUrl' => 'https://auth.hakeem.internal/.well-known/jwks.json',
        'revocationsUrl' => 'https://auth.hakeem.internal/oauth/revocations',
        'mode' => 'enforce',
    ], $extra);
}

test('filter: enforce mode without revocationsUrl is a config error (AS-02)', function (): void {
    $config = ctf_config();
    unset($config['revocationsUrl']);
    assertThrows(InvalidConfigException::class, static function () use ($config): void {
        new ClientTokenFilter($config);
    });
});

test('filter: revocation => false is an explicit opt-out', function (): void {
    $config = ctf_config(['revocation' => false]);
    unset($config['revocationsUrl']);
    $filter = new ClientTokenFilter($config);
    assertFalse($filter->revocation);
});

test('filter: report mode without revocationsUrl starts but logs a warning', function (): void {
    Yii::$logs = [];
    $config = ctf_config(['mode' => 'report']);
    unset($config['revocationsUrl']);
    new ClientTokenFilter($config);
    assertSame(1, count(Yii::$logs));
    assertTrue(strpos(Yii::$logs[0][1], 'revocationsUrl') !== false);
});

/** A Yii app double with request/response/params, and a filter wired to a test guard. */
function ctf_run(string $realMethod, array $headers, string $route, ?\AuthSign\Guard\ResourceGuard $guard, string $mode = 'enforce'): array
{
    $request = new \yii\web\Request();
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }
    // What Yii would report: the override wins (that is the SEC-06 problem).
    $request->method = isset($headers['X-Http-Method-Override']) ? strtoupper($headers['X-Http-Method-Override']) : $realMethod;
    Yii::$app = (object) ['request' => $request, 'response' => new \yii\web\Response(), 'params' => []];
    $_SERVER['REQUEST_METHOD'] = $realMethod;

    $filter = new ClientTokenFilter(ctf_config(['mode' => $mode]));
    $prop = new ReflectionProperty(ClientTokenFilter::class, 'guard');
    $prop->setAccessible(true);
    $prop->setValue($filter, $guard);

    $action = new class ($route) {
        private string $route;

        public function __construct(string $route)
        {
            $this->route = $route;
        }

        public function getUniqueId(): string
        {
            return $this->route;
        }
    };
    $allowed = $filter->beforeAction($action);
    unset($_SERVER['REQUEST_METHOD']);

    return [$allowed, Yii::$app->response->statusCode];
}

test('filter: X-Http-Method-Override cannot downgrade a write to a read scope (SEC-06)', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'reporting', 'pharmacy:read', 600);

    [$ok] = ctf_run('GET', ['X-Client-Token' => 'Bearer ' . $jwt], 'pharmacy/list', $guard);
    assertTrue($ok, 'a plain GET with a read scope passes');

    [$ok, $status] = ctf_run('POST', ['X-Client-Token' => 'Bearer ' . $jwt, 'X-Http-Method-Override' => 'GET'], 'pharmacy/update', $guard);
    assertFalse($ok);
    assertSame(403, $status);

    [$ok, $status] = ctf_run('GET', ['X-Client-Token' => 'Bearer ' . $jwt, 'X-Http-Method-Override' => 'DELETE'], 'pharmacy/update', $guard);
    assertFalse($ok, 'an override to a write verb needs the write scope too');
    assertSame(403, $status);
});

test('filter: a guard exception is a 503 in enforce mode and passes in report mode (AS-12)', function (): void {
    $broken = (new ReflectionClass(\AuthSign\Guard\ResourceGuard::class))->newInstanceWithoutConstructor(); // check() will throw (uninitialised)
    [$ok, $status] = ctf_run('GET', ['X-Client-Token' => 'Bearer x.y.z'], 'pharmacy/list', $broken, 'enforce');
    assertFalse($ok);
    assertSame(503, $status);

    [$ok] = ctf_run('GET', ['X-Client-Token' => 'Bearer x.y.z'], 'pharmacy/list', $broken, 'report');
    assertTrue($ok);
});

test('filter: enforce-mode rejections are logged with route, status and unverified client id (SEC-13)', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'reporting', 'pharmacy:read', 600);
    Yii::$logs = [];
    ctf_run('POST', ['X-Client-Token' => 'Bearer ' . $jwt], 'pharmacy/update', $guard);
    assertSame(1, count(Yii::$logs));
    $line = Yii::$logs[0][1];
    assertTrue(strpos($line, '"event":"guard_denied"') !== false);
    assertTrue(strpos($line, '"route":"pharmacy/update"') !== false);
    assertTrue(strpos($line, '"status":403') !== false);
    assertTrue(strpos($line, '"unverified_client_id":"reporting"') !== false);
    assertFalse(strpos($line, $jwt) !== false, 'token never logged');
});

test('filter: scope overrides from a JSON file, inline map on top; a bad file is a config error (OBS-SP-01)', function (): void {
    $file = sys_get_temp_dir() . '/authsign-ovr-' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($file, '{"Orders/Item/remove-item": "orders:write", "claim/order/cancel-order": "claim:write"}');
    $filter = new ClientTokenFilter(ctf_config([
        'scopeOverridesFile' => $file,
        'scopeOverrides' => ['claim/order/cancel-order' => 'claim:read', 'x/y/z' => 'x:write'],
    ]));
    assertSame(['claim/order/cancel-order' => 'claim:read', 'orders/item/remove-item' => 'orders:write', 'x/y/z' => 'x:write'], $filter->overrides());
    $mapper = new \AuthSign\Scope\ScopeMapper($filter->overrides());
    assertSame('orders:write', $mapper->required('orders/item/remove-item', 'GET'), 'the guard sees the Yii route (uniqueId)');
    assertSame('orders:read', $mapper->required('orders/item/get-pending-items', 'GET'));

    foreach (['["a"]', '{"a/b": "nope"}', '{"bad route!": "a:read"}', 'not json'] as $bad) {
        file_put_contents($file, $bad);
        assertThrows(InvalidConfigException::class, static function () use ($file): void {
            new ClientTokenFilter(ctf_config(['scopeOverridesFile' => $file]));
        }, $bad);
    }
    unlink($file);
    assertThrows(InvalidConfigException::class, static function () use ($file): void {
        new ClientTokenFilter(ctf_config(['scopeOverridesFile' => $file]));
    }, 'missing file');
});
