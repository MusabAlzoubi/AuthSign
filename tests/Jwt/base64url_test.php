<?php

declare(strict_types=1);

use AuthSign\Jwt\Exception\JwtException;
use AuthSign\Support\Base64Url;

test('base64url round-trips arbitrary bytes', function (): void {
    foreach (['', 'a', 'ab', 'abc', "\x00\xff\x10", random_bytes(33)] as $raw) {
        $encoded = Base64Url::encode($raw);
        assertFalse(strpos($encoded, '=') !== false, 'no padding');
        assertFalse(strpos($encoded, '+') !== false, 'url-safe');
        assertFalse(strpos($encoded, '/') !== false, 'url-safe');
        assertSame($raw, Base64Url::decode($encoded));
    }
});

test('base64url rejects out-of-alphabet input', function (): void {
    assertThrows(JwtException::class, static function (): void {
        Base64Url::decode('abc$def');
    });
});
