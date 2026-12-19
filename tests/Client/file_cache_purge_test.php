<?php

declare(strict_types=1);

use AuthSign\Client\Cache\FileCache;
use AuthSign\Issuer\RateLimiter;

test('file cache: purgeExpired removes expired counters and stale temp files, keeps live ones (QA-AS-03)', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-purge-' . bin2hex(random_bytes(4));
    $cache = new FileCache($dir);
    try {
        $cache->increment('live-counter', 600);
        $cache->set('live-value', 'x', 600);
        $cache->set('forever', 'y', 0);
        $cache->increment('old-counter', 600);
        $cache->set('old-value', 'z', 600);
        // Age the two "old" entries by rewriting their expiry line into the past.
        foreach (['old-counter', 'old-value'] as $key) {
            $file = $dir . '/' . sha1($key) . '.cache';
            $raw = (string) file_get_contents($file);
            file_put_contents($file, (time() - 5) . substr($raw, strpos($raw, "\n")));
        }
        touch($dir . '/stale.tmp', time() - 3600);
        touch($dir . '/fresh.tmp');

        assertSame(3, $cache->purgeExpired());
        assertSame(1, $cache->increment('live-counter', 600) - 1);
        assertSame('x', $cache->get('live-value'));
        assertSame('y', $cache->get('forever'));
        assertSame(null, $cache->get('old-value'));
        assertTrue(is_file($dir . '/fresh.tmp'));
        assertFalse(is_file($dir . '/stale.tmp'));
        assertSame(0, $cache->purgeExpired());
    } finally {
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
});

test('file cache: purging between windows does not change rate-limit decisions', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-purge-' . bin2hex(random_bytes(4));
    $cache = new FileCache($dir);
    try {
        $limiter = new RateLimiter($cache, 3, 600, null, 't.');
        assertTrue($limiter->hit('a'));
        assertTrue($limiter->hit('a'));
        $cache->purgeExpired(); // nothing is expired yet
        assertTrue($limiter->hit('a'));
        assertFalse($limiter->hit('a'));
    } finally {
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
});
