<?php

declare(strict_types=1);

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Admin\StoreKeyStore;
use AuthSign\Issuer\Issuer;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\FixedClock;

/** @return array{0:AdminService,1:ArrayAdminStore,2:FixedClock,3:string,4:array{kid:string,private_pem:string}} */
function keys_setup(?string $signingKidKnownToAdmin = null): array
{
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock, 3600, $signingKidKnownToAdmin);
    $k1 = $svc->generateKey('admin');
    $svc->activateKey($k1['kid'], 'admin');
    $secret = $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');

    return [$svc, $store, $clock, $secret, $k1];
}

function keys_issuer(ArrayAdminStore $store, array $key, FixedClock $clock): Issuer
{
    return new Issuer($store, new StoreKeyStore($store, $key['private_pem'], $key['kid'], 3660, $clock), A_ISS, A_AUD, 600, 3600, $clock);
}

/** @return string[] */
function published_kids(Issuer $issuer): array
{
    $kids = array_map(static function (array $jwk): string {
        return (string) $jwk['kid'];
    }, $issuer->jwks()['keys']);
    sort($kids);

    return $kids;
}

test('keys: the retired key stays published for the grace window, then drops out (AS-03)', function (): void {
    [$svc, $store, $clock, $secret, $k1] = keys_setup();
    $old = keys_issuer($store, $k1, $clock);
    $token = $old->issueToken('cli', $secret, ['grant_type' => 'client_credentials'])['access_token'];

    // Rotate: new key deployed to the issuer env, then activated.
    $k2 = $svc->generateKey('admin');
    $svc->activateKey($k2['kid'], 'admin');
    $new = keys_issuer($store, $k2, $clock);
    $clock->advance(1);

    $expect = [$k1['kid'], $k2['kid']];
    sort($expect);
    assertSame($expect, published_kids($new));
    assertTrue($new->introspect($token)['active'], 'token signed by the retired key still verifies');

    $clock->advance(3660);
    assertSame([$k2['kid']], published_kids($new));
});

test('keys: activating before the env is switched never publishes unverifiable tokens (P7)', function (): void {
    [$svc, $store, $clock, $secret, $k1] = keys_setup();
    $k2 = $svc->generateKey('admin');
    $svc->activateKey($k2['kid'], 'admin'); // admin does not know the signing kid → allowed
    $issuer = keys_issuer($store, $k1, $clock); // env still k1
    // k1 is retired: the issuer refuses to sign rather than mint tokens that drop out of JWKS
    assertThrows(JwtException::class, static function () use ($issuer, $secret): void {
        $issuer->issueToken('cli', $secret, ['grant_type' => 'client_credentials']);
    });
    assertTrue(in_array($k1['kid'], published_kids($issuer), true), 'k1 still published within its grace');
});

test('keys: with the signing kid known, unsafe key actions are refused with a clear message', function (): void {
    [$svc, $store, $clock, , $k1] = keys_setup();
    $svc2 = new AdminService($store, $clock, 3600, $k1['kid']);
    $k2 = $svc2->generateKey('admin');

    foreach ([
        static function () use ($svc2, $k2): void { $svc2->activateKey($k2['kid'], 'admin'); },  // not deployed yet
        static function () use ($svc2, $k1): void { $svc2->retireKey($k1['kid'], 'admin'); },
        static function () use ($svc2, $k1): void { $svc2->deleteKey($k1['kid'], 'admin'); },
        static function () use ($svc2, $k1): void { $svc2->deleteKey($k1['kid'], 'admin', true); },
        static function () use ($svc2): void { $svc2->retireKey('nope', 'admin'); },
        static function () use ($svc2): void { $svc2->deleteKey('nope', 'admin'); },
    ] as $i => $action) {
        assertThrows(AdminException::class, $action, "action #{$i}");
    }

    // After deploying k2 (signing kid = k2): activate k2, then k1 is retired but inside its grace.
    $svc3 = new AdminService($store, $clock, 3600, $k2['kid']);
    $svc3->activateKey($k2['kid'], 'admin');
    assertThrows(AdminException::class, static function () use ($svc3, $k1): void {
        $svc3->deleteKey($k1['kid'], 'admin');
    });
    $clock->advance($svc3->retiredKeyGrace());
    $svc3->deleteKey($k1['kid'], 'admin');
    assertSame(1, count($store->listKeys()));
});

test('keys: the active key cannot be retired; a compromised retired key can be deleted at once', function (): void {
    [$svc, $store, $clock, , $k1] = keys_setup();
    assertThrows(AdminException::class, static function () use ($svc, $k1): void {
        $svc->retireKey($k1['kid'], 'admin');
    });
    $k2 = $svc->generateKey('admin');
    $svc->activateKey($k2['kid'], 'admin');
    $svc->deleteKey($k1['kid'], 'admin', true);
    $issuer = keys_issuer($store, $k2, $clock);
    assertSame([$k2['kid']], published_kids($issuer));
});

test('keys: withdrawing every key does not re-publish the env key (SEC-21)', function (): void {
    [, $store, $clock, $secret, $k1] = keys_setup();
    $store->setKeyStatus($k1['kid'], 'retired');
    $clock->advance(3660);
    $issuer = keys_issuer($store, $k1, $clock);
    assertSame([], published_kids($issuer));
    assertThrows(JwtException::class, static function () use ($issuer, $secret): void {
        $issuer->issueToken('cli', $secret, ['grant_type' => 'client_credentials']);
    });
});

test('keys: with no key rows at all the env key is published (bootstrap)', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $key = KeyPair::generate('boot');
    $ks = new StoreKeyStore($store, $key->privatePem(), 'boot', 3660, $clock);
    assertSame(['boot'], $ks->jwks()->kids());
    assertSame('boot', $ks->signingKey()->kid());
});

test('keys: one malformed key row does not sink the published set (AS-15)', function (): void {
    [, $store, $clock, , $k1] = keys_setup();
    $store->addKey('broken', '{"kty":"EC","crv":"P-256","x":"AAAA","y":"AAAA"}', 'next');
    $issuer = keys_issuer($store, $k1, $clock);
    assertSame([$k1['kid']], published_kids($issuer));
});
