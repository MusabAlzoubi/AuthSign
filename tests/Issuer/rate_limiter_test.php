<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Support\FixedClock;

test('rate limiter allows up to the limit, then blocks', function (): void {
    $limiter = new RateLimiter(new ArrayCache(), 3, 60, new FixedClock(1_000_000));

    assertTrue($limiter->hit('client-a'));
    assertTrue($limiter->hit('client-a'));
    assertTrue($limiter->hit('client-a'));
    assertFalse($limiter->hit('client-a')); // 4th in the window is blocked
});

test('rate limiter counts each id independently', function (): void {
    $limiter = new RateLimiter(new ArrayCache(), 1, 60, new FixedClock(1_000_000));

    assertTrue($limiter->hit('a'));
    assertFalse($limiter->hit('a'));
    assertTrue($limiter->hit('b')); // b has its own budget
});

test('rate limiter resets when the window rolls over', function (): void {
    $clock = new FixedClock(1_000_000);
    $limiter = new RateLimiter(new ArrayCache(), 1, 60, $clock);

    assertTrue($limiter->hit('a'));
    assertFalse($limiter->hit('a'));

    $clock->set(1_000_060); // next 60s bucket
    assertTrue($limiter->hit('a'));
});

test('retryAfter is within the window', function (): void {
    $limiter = new RateLimiter(new ArrayCache(), 1, 60, new FixedClock(1_000_025));
    $after = $limiter->retryAfter();
    assertTrue($after >= 1 && $after <= 60);
});

test('rate limiter exceeded() only reads: count failures by checking first, then hitting (QA-SV-06)', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-rl-peek-' . bin2hex(random_bytes(4));
    $clock = new FixedClock(1_000_000);
    foreach (['array' => new ArrayCache(), 'file' => new \AuthSign\Client\Cache\FileCache($dir)] as $kind => $cache) {
        $limiter = new RateLimiter($cache, 2, 60, $clock, 'peek.');
        assertFalse($limiter->exceeded('bob'), $kind);
        assertFalse($limiter->exceeded('bob'), "{$kind}: reading does not count");
        $limiter->hit('bob');
        assertFalse($limiter->exceeded('bob'), $kind);
        $limiter->hit('bob');
        assertTrue($limiter->exceeded('bob'), "{$kind}: at the limit");
        assertFalse($limiter->exceeded('alice'), "{$kind}: per id");
        $clock->set(1_000_060);
        assertFalse($limiter->exceeded('bob'), "{$kind}: bounded by the window");
        $clock->set(1_000_000);
    }
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
