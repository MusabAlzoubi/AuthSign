<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Guard\JwksProvider;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\FixedClock;

/** @return array{0:JwksProvider,1:SwitchHttp,2:FixedClock} */
function jwksp_setup(): array
{
    $clock = new FixedClock(1_800_000_000);
    $http = new SwitchHttp();
    $http->routes['jwks'] = (new Jwks([KeyPair::generate('k1')]))->toJson();
    $provider = new JwksProvider($http, new ArrayCache($clock), 'https://auth/jwks.json', 600, 86400, 60, 3, $clock);

    return [$provider, $http, $clock];
}

test('jwks: during an issuer outage, at most one fetch per throttle window (AS-04)', function (): void {
    [$provider, $http, $clock] = jwksp_setup();
    $provider->current();
    $http->mode = 'throw';
    $clock->advance(601); // fresh copy expired

    $before = $http->calls;
    for ($i = 0; $i < 100; $i++) {
        assertSame(['k1'], $provider->current()->kids());
        $provider->refresh(); // unknown-kid path must not bypass the backoff either
    }
    assertSame($before + 1, $http->calls, '100 verifies → 1 attempt');

    $clock->advance(60); // next window: one more attempt
    $provider->current();
    assertSame($before + 2, $http->calls);

    $http->mode = 'ok'; // issuer back
    $clock->advance(60);
    $provider->current();
    $provider->current();
    assertSame($before + 3, $http->calls, 'recovered: fresh copy cached again');
});

test('jwks: outage with no cached copy fails closed, still without hammering', function (): void {
    [$provider, $http] = jwksp_setup();
    $http->mode = 'error';
    for ($i = 0; $i < 10; $i++) {
        assertThrows(JwtException::class, static function () use ($provider): void {
            $provider->current();
        });
    }
    assertSame(1, $http->calls);
});

test('jwks: the parsed key set is memoised per process (PERF-01)', function (): void {
    [$provider] = jwksp_setup();
    assertTrue($provider->current() === $provider->current());
});

test('jwks: one malformed key and a duplicate kid do not sink the set (AS-15)', function (): void {
    $good = KeyPair::generate('good');
    $other = KeyPair::generate('other');
    $doc = ['keys' => [
        ['kty' => 'EC', 'crv' => 'P-256', 'kid' => 'offcurve', 'x' => 'AQ', 'y' => 'AQ'],
        ['kty' => 'EC', 'crv' => 'P-256', 'kid' => 'badb64', 'x' => '***', 'y' => 'AQ'],
        $good->toPublicJwk(),
        array_merge($other->toPublicJwk(), ['kid' => 'good']), // duplicate kid
    ]];
    $set = Jwks::fromJson(json_encode($doc));
    assertTrue($set->get('offcurve') === null, 'off-curve point is unusable, not fatal');
    assertFalse($set->has('badb64'));
    assertSame($good->toPublicJwk()['x'], $set->get('good')->toPublicJwk()['x'], 'first kid wins');
});
