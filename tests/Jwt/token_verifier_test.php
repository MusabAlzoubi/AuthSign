<?php

declare(strict_types=1);

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Exception\ExpiredTokenException;
use AuthSign\Jwt\Exception\InvalidTokenException;
use AuthSign\Jwt\Exception\SignatureException;
use AuthSign\Jwt\Exception\UnknownKeyException;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Support\Base64Url;
use AuthSign\Support\FixedClock;

const ISSUER = 'https://auth.hakeem.internal';
const AUDIENCE = 'hakeem-api';

/** @return array{0:KeyPair,1:TokenBuilder,2:FixedClock} */
function vt_setup(): array
{
    $key = KeyPair::generate('key-1');
    $clock = new FixedClock(1_800_000_000);
    return [$key, new TokenBuilder($key, $clock), $clock];
}

function vt_verifier(KeyPair $key, FixedClock $clock): TokenVerifier
{
    return new TokenVerifier(new Jwks([$key]), ISSUER, AUDIENCE, 30, $clock);
}

test('a freshly issued token verifies and exposes its claims', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, AUDIENCE, 'my-hakeem-web', 'hakeemi:read certificate:write', 600);

    $claims = vt_verifier($key, $clock)->verify($jwt);
    assertSame('my-hakeem-web', $claims->clientId());
    assertSame(ISSUER, $claims->issuer());
    assertTrue($claims->scope()->grants('hakeemi:read'));
    assertTrue($claims->scope()->grants('certificate:read'), 'write implies read');
    assertFalse($claims->scope()->grants('pharmacy:read'));
});

test('an expired token is rejected', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, AUDIENCE, 'c', 'hakeemi:read', 600);
    $clock->set(1_800_000_000 + 600 + 31); // past exp + leeway
    assertThrows(ExpiredTokenException::class, static function () use ($key, $clock, $jwt): void {
        vt_verifier($key, $clock)->verify($jwt);
    });
});

test('a token within the expiry leeway still verifies', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, AUDIENCE, 'c', 'hakeemi:read', 600);
    $clock->set(1_800_000_000 + 600 + 10); // within 30s leeway
    $claims = vt_verifier($key, $clock)->verify($jwt);
    assertSame('c', $claims->clientId());
});

test('the wrong audience is rejected', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, 'some-other-api', 'c', 'hakeemi:read', 600);
    assertThrows(InvalidTokenException::class, static function () use ($key, $clock, $jwt): void {
        vt_verifier($key, $clock)->verify($jwt);
    });
});

test('an untrusted issuer is rejected', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue('https://evil.example', AUDIENCE, 'c', 'hakeemi:read', 600);
    assertThrows(InvalidTokenException::class, static function () use ($key, $clock, $jwt): void {
        vt_verifier($key, $clock)->verify($jwt);
    });
});

test('a token signed by a different key fails signature verification', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, AUDIENCE, 'c', 'hakeemi:read', 600);

    // Verifier trusts a different key under the same kid.
    $impostor = KeyPair::generate('key-1');
    $verifier = new TokenVerifier(new Jwks([$impostor]), ISSUER, AUDIENCE, 30, $clock);
    assertThrows(SignatureException::class, static function () use ($verifier, $jwt): void {
        $verifier->verify($jwt);
    });
});

test('an unknown kid raises UnknownKeyException so the guard can refetch', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $jwt = $builder->issue(ISSUER, AUDIENCE, 'c', 'hakeemi:read', 600);

    $other = KeyPair::generate('key-2');
    $verifier = new TokenVerifier(new Jwks([$other]), ISSUER, AUDIENCE, 30, $clock);
    assertThrows(UnknownKeyException::class, static function () use ($verifier, $jwt): void {
        $verifier->verify($jwt);
    });
});

test('alg=none and alg confusion are rejected without checking a signature', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $verifier = vt_verifier($key, $clock);

    $forge = static function (array $header, array $payload): string {
        return Base64Url::encode(json_encode($header))
            . '.' . Base64Url::encode(json_encode($payload))
            . '.';
    };
    $payload = ['iss' => ISSUER, 'aud' => AUDIENCE, 'exp' => 1_800_000_600];

    foreach (['none', 'HS256', 'RS256'] as $alg) {
        $jwt = $forge(['alg' => $alg, 'typ' => 'at+jwt', 'kid' => 'key-1'], $payload) . 'AAAA';
        assertThrows(InvalidTokenException::class, static function () use ($verifier, $jwt): void {
            $verifier->verify($jwt);
        }, "alg={$alg}");
    }
});

test('a token missing the at+jwt type is rejected', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $verifier = vt_verifier($key, $clock);

    // Hand-build a correctly signed token but with typ=JWT instead of at+jwt.
    $header = ['alg' => 'ES256', 'typ' => 'JWT', 'kid' => 'key-1'];
    $payload = ['iss' => ISSUER, 'aud' => AUDIENCE, 'exp' => 1_800_000_600, 'nbf' => 1_800_000_000];
    $input = Base64Url::encode(json_encode($header)) . '.' . Base64Url::encode(json_encode($payload));
    $sig = Es256::sign($input, $key->privateKey());
    $jwt = $input . '.' . Base64Url::encode($sig);

    assertThrows(InvalidTokenException::class, static function () use ($verifier, $jwt): void {
        $verifier->verify($jwt);
    });
});

test('a malformed token is rejected', function (): void {
    [$key, $builder, $clock] = vt_setup();
    $verifier = vt_verifier($key, $clock);
    foreach (['', 'a.b', 'a.b.c.d', 'only-one-part', '..'] as $bad) {
        assertThrows(InvalidTokenException::class, static function () use ($verifier, $bad): void {
            $verifier->verify($bad);
        }, "input: '{$bad}'");
    }
});
