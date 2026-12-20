<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\Http\HttpResponse;
use AuthSign\Guard\JwksProvider;
use AuthSign\Guard\ResourceGuard;
use AuthSign\Guard\RevocationList;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Support\FixedClock;

const G_ISS = 'https://auth.hakeem.internal';
const G_AUD = 'hakeem-api';

/** HTTP double that serves fixed JSON per URL substring. */
final class RouteHttp implements HttpClient
{
    /** @var array<string,string> url-substring => json body */
    public array $routes = [];

    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        foreach ($this->routes as $needle => $body) {
            if (strpos($url, $needle) !== false) {
                return new HttpResponse(200, $body);
            }
        }
        return new HttpResponse(404, '{}');
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        return $this->get($url, $headers, $timeoutSeconds);
    }
}

/** @return array{0:ResourceGuard,1:TokenBuilder,2:FixedClock,3:KeyPair,4:RouteHttp} */
function guard_setup(array $publicRoutes = ['site/*'], array $revocations = []): array
{
    $key = KeyPair::generate('key-1');
    $clock = new FixedClock(1_800_000_000);

    $http = new RouteHttp();
    $http->routes['jwks'] = (new Jwks([$key]))->toJson();
    $http->routes['revocations'] = json_encode(['revocations' => (object) $revocations]);

    $cache = new ArrayCache($clock);
    $jwksProvider = new JwksProvider($http, $cache, 'https://auth/jwks.json', 600, 86400, 60, 3, $clock);
    $revList = new RevocationList($http, $cache, 'https://auth/revocations', 60, 3, $clock);

    $guard = new ResourceGuard($jwksProvider, $revList, new ScopeMapper(), G_ISS, G_AUD, $publicRoutes, 30, $clock);

    return [$guard, new TokenBuilder($key, $clock), $clock, $key, $http];
}

test('a public route is allowed with no token', function (): void {
    [$guard] = guard_setup(['site/*', 'base/base/error']);
    $r = $guard->check('site/login', 'GET', null);
    assertTrue($r->allowed());
});

test('a protected route with no token is 401 invalid_request', function (): void {
    [$guard] = guard_setup();
    $r = $guard->check('pharmacy/get-list', 'GET', null);
    assertFalse($r->allowed());
    assertSame(401, $r->status());
    assertSame('invalid_request', $r->error());
    assertTrue(strpos((string) $r->wwwAuthenticate(), 'Bearer error="invalid_request"') === 0);
});

test('a valid token with the right scope is allowed and exposes claims', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'my-hakeem-web', 'pharmacy:read', 600);
    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt);
    assertTrue($r->allowed());
    assertSame('my-hakeem-web', $r->claims()->clientId());
});

test('a GET needs module:read; write-scope also works', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'c', 'pharmacy:write', 600);
    assertTrue($guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt)->allowed(), 'write implies read');
});

test('a POST needs module:write; read-only scope is 403 insufficient_scope', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'c', 'pharmacy:read', 600);
    $r = $guard->check('pharmacy/create', 'POST', 'Bearer ' . $jwt);
    assertFalse($r->allowed());
    assertSame(403, $r->status());
    assertSame('insufficient_scope', $r->error());
});

test('a token for another module is 403 on this one', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'c', 'lab:read', 600);
    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt);
    assertSame(403, $r->status());
});

test('an expired token is 401 invalid_token', function (): void {
    [$guard, $builder, $clock] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'c', 'pharmacy:read', 600);
    $clock->set(1_800_000_000 + 600 + 31);
    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt);
    assertSame(401, $r->status());
    assertSame('invalid_token', $r->error());
});

test('a garbage token is 401 invalid_token', function (): void {
    [$guard] = guard_setup();
    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer not-a-jwt');
    assertSame(401, $r->status());
    assertSame('invalid_token', $r->error());
});

test('a non-Bearer header is treated as no token', function (): void {
    [$guard] = guard_setup();
    $r = $guard->check('pharmacy/get-list', 'GET', 'Basic abc');
    assertSame(401, $r->status());
    assertSame('invalid_request', $r->error());
});

test('a revoked client is 401 invalid_token', function (): void {
    // revoke anything issued at or before now+10
    [$guard, $builder, $clock] = guard_setup(['site/*'], ['my-hakeem-web' => 1_800_000_010]);
    $jwt = $builder->issue(G_ISS, G_AUD, 'my-hakeem-web', 'pharmacy:read', 600); // iat = now = 1_800_000_000
    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt);
    assertSame(401, $r->status());
    assertSame('invalid_token', $r->error());
});

test('a client revoked before this token stays valid', function (): void {
    // revoke anything issued at or before now-10; this token is newer
    [$guard, $builder] = guard_setup(['site/*'], ['my-hakeem-web' => 1_799_999_990]);
    $jwt = $builder->issue(G_ISS, G_AUD, 'my-hakeem-web', 'pharmacy:read', 600);
    assertTrue($guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt)->allowed());
});

test('after key rotation the guard refetches JWKS and accepts the new key', function (): void {
    // Start with key-1 trusted; issue with a rotated key-2 the guard has not seen yet.
    [$guard, , $clock, , $http] = guard_setup();
    $rotated = KeyPair::generate('key-2');
    $builder2 = new TokenBuilder($rotated, $clock);
    $jwt = $builder2->issue(G_ISS, G_AUD, 'c', 'pharmacy:read', 600);

    // Publish the new JWKS at the issuer; the guard's cached copy still only has key-1.
    $http->routes['jwks'] = (new Jwks([$rotated]))->toJson();

    $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $jwt);
    assertTrue($r->allowed(), 'guard refreshed JWKS on unknown kid and accepted the token');
});

test('an endpoint scope allows exactly its route, for any verb; other routes of the module are 403', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = 'Bearer ' . $builder->issue(G_ISS, G_AUD, 'c', 'orders/item/remove-item', 600);
    assertTrue($guard->check('orders/item/remove-item', 'GET', $jwt)->allowed());
    assertTrue($guard->check('orders/item/remove-item', 'POST', $jwt)->allowed(), 'any verb of that action');
    assertSame(403, $guard->check('orders/item/view', 'GET', $jwt)->status());
    assertSame(403, $guard->check('orders/item/remove-item-all', 'POST', $jwt)->status());
    assertSame(403, $guard->check('orders', 'GET', $jwt)->status());
});

test('an endpoint scope works on an overridden route; signature and revocation checks still come first', function (): void {
    $key = KeyPair::generate('key-1');
    $clock = new FixedClock(1_800_000_000);
    $http = new RouteHttp();
    $http->routes['jwks'] = (new Jwks([$key]))->toJson();
    $http->routes['revocations'] = json_encode(['revocations' => ['revoked-client' => 1_900_000_000]]);
    $cache = new ArrayCache($clock);
    $guard = new ResourceGuard(
        new JwksProvider($http, $cache, 'https://auth/jwks.json', 600, 86400, 60, 3, $clock),
        new RevocationList($http, $cache, 'https://auth/revocations', 60, 3, $clock),
        new ScopeMapper(['orders/item/remove-item' => 'orders:write']),
        G_ISS,
        G_AUD,
        [],
        30,
        $clock
    );
    $b = new TokenBuilder($key, $clock);
    assertSame(403, $guard->check('orders/item/remove-item', 'GET', 'Bearer ' . $b->issue(G_ISS, G_AUD, 'c', 'orders:read', 600))->status());
    assertTrue($guard->check('orders/item/remove-item', 'GET', 'Bearer ' . $b->issue(G_ISS, G_AUD, 'c', 'orders:read orders/item/remove-item', 600))->allowed());
    assertSame(401, $guard->check('orders/item/remove-item', 'GET', 'Bearer ' . $b->issue(G_ISS, G_AUD, 'revoked-client', 'orders/item/remove-item', 600))->status());
    $other = new TokenBuilder(KeyPair::generate('key-1'), $clock);
    assertSame(401, $guard->check('orders/item/remove-item', 'GET', 'Bearer ' . $other->issue(G_ISS, G_AUD, 'c', 'orders/item/remove-item', 600))->status(), 'a forged signature');
});
