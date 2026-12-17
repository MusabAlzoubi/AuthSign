<?php

declare(strict_types=1);

use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Client;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\Repository\ArrayClientRepository;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\FixedClock;

const X_ISS = 'https://auth.hakeem.internal';
const X_AUD = 'hakeem-api';
const X_SECRET = 'super-secret-value';

/** @return array{0:Issuer,1:FixedClock,2:ArrayClientRepository} */
function introspect_setup(?int $revokedBefore = null): array
{
    $key = KeyPair::generate('key-1');
    $clock = new FixedClock(1_800_000_000);
    $repo = new ArrayClientRepository();
    $repo->add(
        new Client('my-hakeem-web', ['hakeemi:read', 'hakeemi:write'], 600, true, $revokedBefore),
        [Secret::hash(X_SECRET)]
    );
    $issuer = new Issuer($repo, new ArrayKeyStore($key), X_ISS, X_AUD, 600, 3600, $clock);

    return [$issuer, $clock, $repo];
}

test('introspect reports a freshly issued token as active with its metadata', function (): void {
    [$issuer] = introspect_setup();
    $token = $issuer->issueToken('my-hakeem-web', X_SECRET, ['grant_type' => 'client_credentials'])['access_token'];

    $info = $issuer->introspect($token);
    assertTrue($info['active']);
    assertSame('my-hakeem-web', $info['client_id']);
    assertSame('Bearer', $info['token_type']);
    assertSame('hakeemi:read hakeemi:write', $info['scope']);
    assertSame(X_ISS, $info['iss']);
    assertSame(X_AUD, $info['aud']);
});

test('introspect returns active:false for a garbage token', function (): void {
    [$issuer] = introspect_setup();
    assertFalse($issuer->introspect('not.a.jwt')['active']);
    assertFalse($issuer->introspect('')['active']);
    assertFalse($issuer->introspect('a.b.c')['active']);
});

test('introspect returns active:false for an expired token', function (): void {
    [$issuer, $clock] = introspect_setup();
    $token = $issuer->issueToken('my-hakeem-web', X_SECRET, ['grant_type' => 'client_credentials'])['access_token'];

    $clock->set(1_800_000_000 + 10_000); // well past the 600s TTL + leeway
    assertFalse($issuer->introspect($token)['active']);
});

test('introspect returns active:false for a tampered token', function (): void {
    [$issuer] = introspect_setup();
    $token = $issuer->issueToken('my-hakeem-web', X_SECRET, ['grant_type' => 'client_credentials'])['access_token'];

    // Flip the last character of the payload segment.
    $parts = explode('.', $token);
    $parts[1] = substr($parts[1], 0, -1) . ($parts[1][strlen($parts[1]) - 1] === 'A' ? 'B' : 'A');
    assertFalse($issuer->introspect(implode('.', $parts))['active']);
});

test('introspect honours the revocation list', function (): void {
    // Revoke everything issued before now+1: the fresh token's iat is < that.
    [$issuer] = introspect_setup(1_800_000_001);
    $token = $issuer->issueToken('my-hakeem-web', X_SECRET, ['grant_type' => 'client_credentials'])['access_token'];

    assertFalse($issuer->introspect($token)['active']);
});

test('verifyClient authenticates a client without issuing', function (): void {
    [$issuer] = introspect_setup();
    assertTrue($issuer->verifyClient('my-hakeem-web', X_SECRET));
    assertFalse($issuer->verifyClient('my-hakeem-web', 'wrong'));
    assertFalse($issuer->verifyClient('ghost', X_SECRET));
    assertFalse($issuer->verifyClient('', ''));
});
