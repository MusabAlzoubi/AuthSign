<?php

declare(strict_types=1);

use AuthSign\Admin\AdminService;
use AuthSign\Admin\FileAdminStore;
use AuthSign\Client\Cache\FileCache;
use AuthSign\Support\FixedClock;

function state_tmpdir(): string
{
    $dir = sys_get_temp_dir() . '/authsign-state-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);

    return $dir;
}

test('state: a planted, world-writable admin store file is refused (SEC-14)', function (): void {
    $dir = state_tmpdir();
    file_put_contents($dir . '/store.json', '{"admins":{}}');
    chmod($dir . '/store.json', 0666);
    try {
        assertThrows(RuntimeException::class, static function () use ($dir): void {
            new FileAdminStore($dir . '/store.json');
        });
    } finally {
        rm_tree($dir);
    }
});

test('state: a group/world-writable cache directory is refused (SEC-14)', function (): void {
    $dir = state_tmpdir();
    chmod($dir, 0777);
    try {
        assertThrows(RuntimeException::class, static function () use ($dir): void {
            new FileCache($dir);
        });
    } finally {
        rm_tree($dir);
    }
});

test('state: a failed admin-store write throws instead of reporting success (SEC-14)', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        return; // root ignores directory permissions
    }
    $dir = state_tmpdir();
    $clock = new FixedClock(1_800_000_000);
    $store = new FileAdminStore($dir . '/store.json', $clock);
    $svc = new AdminService($store, $clock);
    $svc->createClient('app3', 'A', null, ['a:read'], 600, 'admin');
    chmod($dir, 0500); // read-only: the next write fails
    try {
        assertThrows(RuntimeException::class, static function () use ($svc): void {
            $svc->revokeTokens('app3', 'admin');
        });
    } finally {
        chmod($dir, 0700);
        rm_tree($dir);
    }
});

test('file cache: never instantiates objects from cache files (AS-16)', function (): void {
    $dir = state_tmpdir();
    try {
        $cache = new FileCache($dir);
        $cache->set('k', ['a' => 1], 60);
        assertSame(['a' => 1], $cache->get('k'));
        file_put_contents($dir . '/' . sha1('evil') . '.cache', '0' . "\n" . serialize(new ArrayObject([1])));
        $value = $cache->get('evil');
        assertFalse($value instanceof ArrayObject);
    } finally {
        rm_tree($dir);
    }
});
