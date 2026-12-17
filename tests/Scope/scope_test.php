<?php

declare(strict_types=1);

use AuthSign\Scope\Scope;

test('scope parses and matches, deny-by-default', function (): void {
    $scope = Scope::fromString('hakeemi:read certificate:write');
    assertTrue($scope->grants('hakeemi:read'));
    assertTrue($scope->grants('certificate:write'));
    assertFalse($scope->grants('pharmacy:read'));
    assertFalse($scope->grants('hakeemi:write'), 'read does not imply write');
});

test('an empty scope grants nothing concrete but an empty requirement is open', function (): void {
    $empty = Scope::fromString('   ');
    assertTrue($empty->isEmpty());
    assertFalse($empty->grants('hakeemi:read'));
    assertTrue($empty->grants(''), 'a route requiring no scope is allowed');
});

test('write implies read for the same module only', function (): void {
    $scope = Scope::fromString('pharmacy:write');
    assertTrue($scope->grants('pharmacy:read'));
    assertFalse($scope->grants('lab:read'));
});

test('scope normalises duplicates and whitespace', function (): void {
    $scope = Scope::fromString("  a:read   a:read   b:write ");
    assertSame(['a:read', 'b:write'], $scope->toArray());
    assertSame('a:read b:write', (string) $scope);
});

test('intersect clamps a request to what is allowed', function (): void {
    $requested = Scope::fromString('a:read b:write c:read');
    $allowed = Scope::fromString('a:read c:read');
    assertSame(['a:read', 'c:read'], $requested->intersect($allowed)->toArray());
});
