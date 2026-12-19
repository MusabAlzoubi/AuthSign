<?php

declare(strict_types=1);

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Exception\InvalidTokenException;
use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Jwt\Exception\SignatureException;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Support\Base64Url;
use AuthSign\Support\FixedClock;

const P256_N = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';
const P256_HALF_N = '7fffffff800000007fffffffffffffffde737d56d38bcf4279dce5617e3192a8';

/** n - s for a 32-byte big-endian s (bcmath-free, test-only). */
function p256_negate(string $s): string
{
    $n = hex2bin(P256_N);
    $out = '';
    $borrow = 0;
    for ($i = 31; $i >= 0; $i--) {
        $d = ord($n[$i]) - ord($s[$i]) - $borrow;
        $borrow = $d < 0 ? 1 : 0;
        $out = chr($d + ($borrow << 8)) . $out;
    }

    return $out;
}

test('es256: sign() always produces low-S signatures that verify', function (): void {
    $key = KeyPair::generate('k');
    for ($i = 0; $i < 40; $i++) {
        $sig = Es256::sign("msg {$i}", $key->privateKey());
        assertTrue(strcmp(substr($sig, 32), hex2bin(P256_HALF_N)) <= 0, 'low S');
        assertTrue(Es256::verify("msg {$i}", $sig, $key->publicKey()));
    }
});

test('es256: the high-S twin (r, n-s) of a valid signature is rejected (AS-07 P1)', function (): void {
    $key = KeyPair::generate('k');
    $sig = Es256::sign('m', $key->privateKey());
    $twin = substr($sig, 0, 32) . p256_negate(substr($sig, 32));
    assertThrows(SignatureException::class, static function () use ($twin, $key): void {
        Es256::verify('m', $twin, $key->publicKey());
    });
});

test('es256: Wycheproof-style edge vectors are rejected', function (): void {
    $key = KeyPair::generate('k');
    $sig = Es256::sign('m', $key->privateKey());
    $r = substr($sig, 0, 32);
    $s = substr($sig, 32);
    $zero = str_repeat("\x00", 32);
    $n = hex2bin(P256_N);
    $nPlus1 = substr($n, 0, 31) . chr(ord($n[31]) + 1);
    $max = str_repeat("\xff", 32);
    $vectors = [
        'r = 0' => $zero . $s,
        's = 0' => $r . $zero,
        'r = s = 0' => $zero . $zero,
        'r = n' => $n . $s,
        's = n' => $r . $n,
        'r = n + 1' => $nPlus1 . $s,
        'r = 2^256 - 1' => $max . $s,
        's = 2^256 - 1' => $r . $max,
        's = n/2 + 1 (high)' => $r . substr(hex2bin(P256_HALF_N), 0, 31) . chr(ord(hex2bin(P256_HALF_N)[31]) + 1),
        '63 bytes' => substr($sig, 0, 63),
        '65 bytes' => $sig . "\x00",
        'empty' => '',
    ];
    foreach ($vectors as $name => $bad) {
        $result = null;
        try {
            $result = Es256::verify('m', $bad, $key->publicKey());
        } catch (SignatureException $e) {
            $result = false;
        }
        assertFalse($result, $name);
    }
});

test('base64url: non-canonical trailing bits are rejected (AS-07 P2)', function (): void {
    assertSame('f', Base64Url::decode('Zg'));
    assertThrows(JwtException::class, static function (): void {
        Base64Url::decode('Zh'); // same byte, non-zero unused bits
    });
    assertThrows(JwtException::class, static function (): void {
        Base64Url::decode('Z'); // impossible length
    });
});

test('token: a bit-flipped (non-canonical) signature string is rejected', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $key = KeyPair::generate('k');
    $jwt = (new TokenBuilder($key, $clock))->issue('iss', 'aud', 'c', 'a:read', 600);
    [$h, $p, $sig] = explode('.', $jwt);
    // 64 bytes → 86 chars; the last char carries 4 unused bits.
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    $last = strpos($alphabet, substr($sig, -1));
    $variant = substr($sig, 0, -1) . $alphabet[$last ^ 1];
    $verifier = new TokenVerifier(new Jwks([$key]), 'iss', 'aud', 30, $clock);
    assertSame('c', $verifier->verify($jwt)->clientId());
    assertThrows(InvalidTokenException::class, static function () use ($verifier, $h, $p, $variant): void {
        $verifier->verify("{$h}.{$p}.{$variant}");
    });
});

test('guard: malformed tokens are 401 invalid_token, never 503 (AS-10 P9)', function (): void {
    [$guard] = guard_setup();
    foreach (['a*b.c.d', 'eyJ.eyJ.***', 'e30.e30.e30', "\x00.\x01.\x02", 'a.b.c'] as $bad) {
        $r = $guard->check('pharmacy/get-list', 'GET', 'Bearer ' . $bad);
        assertSame(401, $r->status(), "for {$bad}");
        assertSame('invalid_token', $r->error());
    }
});
