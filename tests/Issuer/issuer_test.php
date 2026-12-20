<?php

declare(strict_types=1);

use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Client;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\Repository\ArrayClientRepository;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Support\FixedClock;

const I_ISS = 'https://auth.hakeem.internal';
const I_AUD = 'hakeem-api';
const I_SECRET = 'super-secret-value';

/** @return array{0:Issuer,1:KeyPair,2:FixedClock,3:ArrayClientRepository} */
function issuer_setup(array $allowed = ['hakeemi:read', 'hakeemi:write', 'certificate:read'], int $ttl = 600, bool $enabled = true, ?int $revokedBefore = null): array
{
    $key = KeyPair::generate('key-1');
    $clock = new FixedClock(1_800_000_000);

    $repo = new ArrayClientRepository();
    $repo->add(new Client('my-hakeem-web', $allowed, $ttl, $enabled, $revokedBefore), [Secret::hash(I_SECRET)]);

    $issuer = new Issuer($repo, new ArrayKeyStore($key), I_ISS, I_AUD, 600, 3600, $clock);

    return [$issuer, $key, $clock, $repo];
}

test('issues a token that the verifier accepts end to end', function (): void {
    [$issuer, $key, $clock] = issuer_setup();
    $response = $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials']);

    assertSame('Bearer', $response['token_type']);
    assertSame(600, $response['expires_in']);

    $verifier = new TokenVerifier(new Jwks([$key]), I_ISS, I_AUD, 30, $clock);
    $claims = $verifier->verify($response['access_token']);
    assertSame('my-hakeem-web', $claims->clientId());
});

test('no requested scope grants all allowed scopes', function (): void {
    [$issuer] = issuer_setup();
    $response = $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials']);
    assertSame('hakeemi:read hakeemi:write certificate:read', $response['scope']);
});

test('requested scope is clamped to what the client is allowed', function (): void {
    [$issuer] = issuer_setup();
    $response = $issuer->issueToken('my-hakeem-web', I_SECRET, [
        'grant_type' => 'client_credentials',
        'scope' => 'hakeemi:read pharmacy:write', // pharmacy not allowed
    ]);
    assertSame('hakeemi:read', $response['scope']);
});

test('requesting only disallowed scopes is invalid_scope', function (): void {
    [$issuer] = issuer_setup();
    assertThrows(OAuthException::class, static function () use ($issuer): void {
        $issuer->issueToken('my-hakeem-web', I_SECRET, [
            'grant_type' => 'client_credentials',
            'scope' => 'pharmacy:write',
        ]);
    });
});

test('a wrong secret is invalid_client (401)', function (): void {
    [$issuer] = issuer_setup();
    try {
        $issuer->issueToken('my-hakeem-web', 'wrong', ['grant_type' => 'client_credentials']);
        throw new RuntimeException('should have thrown');
    } catch (OAuthException $e) {
        assertSame('invalid_client', $e->error());
        assertSame(401, $e->status());
    }
});

test('an unknown client is invalid_client', function (): void {
    [$issuer] = issuer_setup();
    assertThrows(OAuthException::class, static function () use ($issuer): void {
        $issuer->issueToken('ghost', I_SECRET, ['grant_type' => 'client_credentials']);
    });
});

test('a disabled client is refused', function (): void {
    [$issuer] = issuer_setup(['hakeemi:read'], 600, false);
    assertThrows(OAuthException::class, static function () use ($issuer): void {
        $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials']);
    });
});

test('an unsupported grant type is rejected', function (): void {
    [$issuer] = issuer_setup();
    try {
        $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'password']);
        throw new RuntimeException('should have thrown');
    } catch (OAuthException $e) {
        assertSame('unsupported_grant_type', $e->error());
    }
});

test('token TTL is clamped to the maximum', function (): void {
    [, , $clock] = issuer_setup();
    $repo = new ArrayClientRepository();
    $repo->add(new Client('c', ['a:read'], 99999), [Secret::hash(I_SECRET)]); // ttl above max
    $key = KeyPair::generate('k');
    $issuer = new Issuer($repo, new ArrayKeyStore($key), I_ISS, I_AUD, 600, 3600, $clock);

    $response = $issuer->issueToken('c', I_SECRET, ['grant_type' => 'client_credentials']);
    assertSame(3600, $response['expires_in']);
});

test('two active secrets both work (rotation)', function (): void {
    $key = KeyPair::generate('k');
    $clock = new FixedClock(1_800_000_000);
    $repo = new ArrayClientRepository();
    $repo->add(new Client('c', ['a:read'], 600), [Secret::hash('old-secret'), Secret::hash('new-secret')]);
    $issuer = new Issuer($repo, new ArrayKeyStore($key), I_ISS, I_AUD, 600, 3600, $clock);

    assertSame('Bearer', $issuer->issueToken('c', 'old-secret', ['grant_type' => 'client_credentials'])['token_type']);
    assertSame('Bearer', $issuer->issueToken('c', 'new-secret', ['grant_type' => 'client_credentials'])['token_type']);
});

test('jwks and revocations expose the right shape', function (): void {
    [$issuer, , , $repo] = issuer_setup(['a:read'], 600, true, 1_799_999_000);
    $jwks = $issuer->jwks();
    assertSame('key-1', $jwks['keys'][0]['kid']);

    $rev = $issuer->revocations();
    assertSame(1_799_999_000, $rev['revocations']['my-hakeem-web']);
});

test('generated secrets are unique and verify against their own hash', function (): void {
    $a = Secret::generate();
    $b = Secret::generate();
    assertFalse($a === $b);
    assertTrue(Secret::verify($a, [Secret::hash($a)]));
    assertFalse(Secret::verify($a, [Secret::hash($b)]));
});

test('endpoint scopes are issued as they are and clamped by exact intersection', function (): void {
    [$issuer] = issuer_setup(['orders:read', 'orders/item/remove-item']);
    $all = $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials']);
    assertSame('orders:read orders/item/remove-item', $all['scope']);
    $one = $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials', 'scope' => 'orders/item/remove-item orders/item/view']);
    assertSame('orders/item/remove-item', $one['scope'], 'not granted: another route of the module');
    assertThrows(OAuthException::class, static function () use ($issuer): void {
        $issuer->issueToken('my-hakeem-web', I_SECRET, ['grant_type' => 'client_credentials', 'scope' => 'orders/item']);
    }, 'no prefix match at issue time');
});
