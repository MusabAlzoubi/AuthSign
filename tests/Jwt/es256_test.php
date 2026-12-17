<?php

declare(strict_types=1);

use AuthSign\Jwt\Algorithm\Es256;
use AuthSign\Jwt\Exception\SignatureException;
use AuthSign\Jwt\KeyPair;

test('es256 signs and verifies, with a fixed 64-byte signature', function (): void {
    $key = KeyPair::generate();
    $message = 'eyJhbGciOiJFUzI1NiJ9.eyJzdWIiOiJteS1oYWtlZW0ifQ';

    $signature = Es256::sign($message, $key->privateKey());
    assertSame(64, strlen($signature), 'raw R||S is 64 bytes');
    assertTrue(Es256::verify($message, $signature, $key->publicKey()));
});

test('es256 rejects a tampered message', function (): void {
    $key = KeyPair::generate();
    $signature = Es256::sign('original', $key->privateKey());
    assertFalse(Es256::verify('tampered', $signature, $key->publicKey()));
});

test('es256 rejects a signature from another key', function (): void {
    $signer = KeyPair::generate();
    $other = KeyPair::generate();
    $signature = Es256::sign('msg', $signer->privateKey());
    assertFalse(Es256::verify('msg', $signature, $other->publicKey()));
});

test('es256 rejects a wrong-length signature', function (): void {
    $key = KeyPair::generate();
    assertThrows(SignatureException::class, static function () use ($key): void {
        Es256::verify('msg', str_repeat("\x01", 63), $key->publicKey());
    });
});

test('es256 survives many random sign/verify cycles (padding edge cases)', function (): void {
    $key = KeyPair::generate();
    for ($i = 0; $i < 50; $i++) {
        $message = bin2hex(random_bytes(8));
        $signature = Es256::sign($message, $key->privateKey());
        assertSame(64, strlen($signature));
        assertTrue(Es256::verify($message, $signature, $key->publicKey()), "cycle {$i}");
    }
});
