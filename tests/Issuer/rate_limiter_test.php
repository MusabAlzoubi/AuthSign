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
