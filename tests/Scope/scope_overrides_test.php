<?php

declare(strict_types=1);

use AuthSign\Scope\ScopeOverrides;

test('scope overrides: routes are Yii routes, normalised; export as PHP and JSON round-trips', function (): void {
    assertSame('orders/item/remove-item', ScopeOverrides::route(' /Orders/Item/remove-item/ '));
    foreach (['', 'orders item', '../x', 'a//b', '<script>', str_repeat('a', 191), 'a/b/c/d/e/f/g'] as $bad) {
        assertThrows(\InvalidArgumentException::class, static function () use ($bad): void {
            ScopeOverrides::route($bad);
        }, $bad);
    }
    $map = ['claim/order/cancel-order' => 'claim:write', 'orders/item/remove-item' => 'Orders:Write'];
    $json = ScopeOverrides::toJson($map);
    assertSame(['claim/order/cancel-order' => 'claim:write', 'orders/item/remove-item' => 'orders:write'], ScopeOverrides::fromJson($json));
    $php = ScopeOverrides::toPhp($map);
    $file = sys_get_temp_dir() . '/authsign-ovr-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($file, $php);
    assertSame(ScopeOverrides::fromJson($json), require $file, 'the PHP export is a valid config array');
    unlink($file);
    assertSame("{}\n", ScopeOverrides::toJson([]));
    assertThrows(\InvalidArgumentException::class, static function (): void {
        ScopeOverrides::toPhp(["a/b'];system('id');//" => 'a:read']);
    }, 'nothing unvalidated reaches the PHP export');
});
