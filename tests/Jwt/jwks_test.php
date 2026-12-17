<?php

declare(strict_types=1);

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;

test('a key exports to JWK and rebuilds from coordinates, verifying the same signature', function (): void {
    $key = KeyPair::generate('key-1');
    $signature = Es256::sign('payload', $key->privateKey());

    $jwk = $key->toPublicJwk();
    assertSame('EC', $jwk['kty']);
    assertSame('P-256', $jwk['crv']);
    assertSame('key-1', $jwk['kid']);

    // Rebuild a public-only key from the published x/y and verify with it.
    $json = (new Jwks([$key]))->toJson();
    $parsed = Jwks::fromJson($json);
    $rebuilt = $parsed->get('key-1');

    assertTrue($rebuilt !== null, 'kid found in parsed JWKS');
    assertTrue(Es256::verify('payload', $signature, $rebuilt->publicKey()), 'rebuilt key verifies');
});

test('JWKS lookup is by kid and reports known kids', function (): void {
    $a = KeyPair::generate('a');
    $b = KeyPair::generate('b');
    $set = new Jwks([$a, $b]);

    assertTrue($set->has('a'));
    assertTrue($set->has('b'));
    assertFalse($set->has('c'));
    assertSame(['a', 'b'], $set->kids());
    assertTrue($set->get('c') === null);
});

test('JWKS parsing skips unusable keys but keeps EC P-256 ones', function (): void {
    $good = KeyPair::generate('good')->toPublicJwk();
    $json = json_encode(['keys' => [
        ['kty' => 'RSA', 'kid' => 'rsa'],              // skipped: wrong kty
        ['kty' => 'EC', 'crv' => 'P-384', 'kid' => 'big'], // skipped: wrong curve
        $good,
    ]]);

    $set = Jwks::fromJson($json);
    assertSame(['good'], $set->kids());
});
