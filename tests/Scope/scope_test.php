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

test('endpoint scope grammar: route keys with at least one slash, lowercase, bounded', function (): void {
    foreach (['orders/item/remove-item', 'a/b', 'mod_1/ctl-2/act_3', 'a/b/c/d/e/f/g'] as $ok) {
        assertTrue(Scope::isEndpoint($ok), $ok);
        assertTrue(Scope::isValid($ok), $ok);
    }
    foreach (['orders', 'orders/', '/orders/x', 'a//b', 'Orders/Item/x', 'a/b:read', 'a/b c', 'a/../b', 'a/b.c', 'a/<b>', '', 'a/' . str_repeat('b', 189)] as $bad) {
        assertFalse(Scope::isEndpoint($bad), $bad);
    }
    assertTrue(Scope::isEndpoint('a/' . str_repeat('b', 188)), '190 chars');
    assertTrue(Scope::isModule('orders:write'));
    assertFalse(Scope::isModule('orders/item/remove-item'));
    assertFalse(Scope::isValid('orders:admin'));
    assertSame('orders/item/remove-item', Scope::endpointFor('/Orders/Item/Remove-Item/'));
    assertSame(null, Scope::endpointFor('orders'));
    assertSame(['orders/item/remove-item'], Scope::fromString('orders:read orders/item/remove-item')->endpoints());
});

test('endpoint scope grants exactly its route (any verb), never the module or a prefix', function (): void {
    $s = Scope::fromString('orders/item/remove-item');
    assertTrue($s->grantsRoute('orders:write', 'orders/item/remove-item'));
    assertTrue($s->grantsRoute('orders:read', 'orders/item/remove-item'));
    assertTrue($s->grantsRoute('orders:write', '/Orders/Item/Remove-Item'), 'the route is compared lowercased');
    assertFalse($s->grantsRoute('orders:read', 'orders/item/view'), 'another route of the same module');
    assertFalse($s->grantsRoute('orders:read', 'orders/item/remove-item-all'), 'no prefix match');
    assertFalse($s->grantsRoute('orders:read', 'orders/item/remove-item/x'), 'no prefix match');
    assertFalse($s->grants('orders:read'), 'an endpoint scope is not a module scope');
    assertFalse(Scope::fromString('orders/item')->grantsRoute('orders:read', 'orders/item/view'), 'a shorter route is not a wildcard');
    assertFalse(Scope::fromString('Orders/Item/Remove-Item')->grantsRoute('orders:read', 'orders/item/remove-item'), 'scopes are issued lowercase; others never match');
    assertFalse(Scope::fromString('')->grantsRoute('orders:read', 'orders/item/remove-item'), 'deny by default');
    assertTrue(Scope::fromString('')->grantsRoute('', ''), 'a route that requires nothing stays open');
});

test('module scopes keep their rule under grantsRoute; override routes accept the endpoint scope', function (): void {
    $m = Scope::fromString('orders:write');
    assertTrue($m->grantsRoute('orders:read', 'orders/item/view'));
    assertTrue($m->grantsRoute('orders:write', 'orders/item/remove-item'));
    assertFalse(Scope::fromString('orders:read')->grantsRoute('orders:write', 'orders/item/remove-item'));
    // An override says orders/item/remove-item needs orders:write even on GET.
    $mapper = new \AuthSign\Scope\ScopeMapper(['orders/item/remove-item' => 'orders:write']);
    $required = $mapper->required('orders/item/remove-item', 'GET');
    assertSame('orders:write', $required);
    assertFalse(Scope::fromString('orders:read')->grantsRoute($required, 'orders/item/remove-item'));
    assertTrue(Scope::fromString('orders:read orders/item/remove-item')->grantsRoute($required, 'orders/item/remove-item'));
});
