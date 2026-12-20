<?php

declare(strict_types=1);

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Issuer;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\FixedClock;

const A_ISS = 'https://auth.hakeem.internal';
const A_AUD = 'hakeem-api';

/** @return array{0:AdminService,1:ArrayAdminStore,2:Issuer,3:FixedClock} */
function admin_setup(): array
{
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock);
    $issuer = new Issuer($store, new ArrayKeyStore(KeyPair::generate('key-1')), A_ISS, A_AUD, 600, 3600, $clock);

    return [$svc, $store, $issuer, $clock];
}

test('creating a client returns a secret the issuer accepts', function (): void {
    [$svc, , $issuer] = admin_setup();
    $secret = $svc->createClient('my-hakeem-web', 'My Hakeem Web', 'web team', ['hakeemi:read', 'hakeemi:write'], 600, 'admin');

    $resp = $issuer->issueToken('my-hakeem-web', $secret, ['grant_type' => 'client_credentials']);
    assertSame('Bearer', $resp['token_type']);
    assertSame('hakeemi:read hakeemi:write', $resp['scope']);
});

test('duplicate client id is refused', function (): void {
    [$svc] = admin_setup();
    $svc->createClient('dup', 'Dup', null, ['a:read'], 600, 'admin');
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->createClient('dup', 'Dup2', null, ['a:read'], 600, 'admin');
    });
});

test('invalid id, scope and ttl are rejected', function (): void {
    [$svc] = admin_setup();
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->createClient('BAD ID', 'x', null, ['a:read'], 600, 'admin');
    });
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->createClient('ok-id', 'x', null, ['not-a-scope'], 600, 'admin');
    });
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->createClient('ok-id2', 'x', null, ['a:read'], 5, 'admin');
    });
});

test('rotating a secret keeps the old one until it is removed', function (): void {
    [$svc, $store, $issuer] = admin_setup();
    $old = $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    $new = $svc->rotateSecret('cli', 'admin');

    // Both valid during rotation.
    assertSame('Bearer', $issuer->issueToken('cli', $old, ['grant_type' => 'client_credentials'])['token_type']);
    assertSame('Bearer', $issuer->issueToken('cli', $new, ['grant_type' => 'client_credentials'])['token_type']);

    // Remove the initial secret → only the new one works.
    $secrets = $store->listSecrets('cli');
    $initial = null;
    foreach ($secrets as $s) {
        if ($s['label'] === 'initial') {
            $initial = $s['id'];
        }
    }
    assertTrue($initial !== null);
    $svc->deleteSecret('cli', (string) $initial, 'admin');

    $still = $issuer->issueToken('cli', $new, ['grant_type' => 'client_credentials']);
    assertSame('Bearer', $still['token_type']);
    try {
        $issuer->issueToken('cli', $old, ['grant_type' => 'client_credentials']);
        throw new RuntimeException('old secret should be rejected');
    } catch (\AuthSign\Issuer\Exception\OAuthException $e) {
        assertSame('invalid_client', $e->error());
    }
});

test('revoking tokens is reflected in the issuer revocation list', function (): void {
    [$svc, $store, , $clock] = admin_setup();
    $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    assertSame([], $store->revocations());

    $svc->revokeTokens('cli', 'admin');
    assertSame($clock->now(), $store->revocations()['cli']);

    $svc->clearRevocation('cli', 'admin');
    assertSame([], $store->revocations());
});

test('disabling a client makes the issuer refuse it', function (): void {
    [$svc, , $issuer] = admin_setup();
    $secret = $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    $svc->setEnabled('cli', false, 'admin');

    assertThrows(\AuthSign\Issuer\Exception\OAuthException::class, static function () use ($issuer, $secret): void {
        $issuer->issueToken('cli', $secret, ['grant_type' => 'client_credentials']);
    });
});

test('key lifecycle: generate stores a next key and returns a private pem; activate promotes it', function (): void {
    [$svc, $store] = admin_setup();
    $res = $svc->generateKey('admin');
    assertTrue(strpos($res['private_pem'], 'BEGIN') !== false);

    $keys = $store->listKeys();
    assertSame(1, count($keys));
    assertSame('next', $keys[0]['status']);

    // A second key, then activate the first.
    $res2 = $svc->generateKey('admin');
    $svc->activateKey($res['kid'], 'admin');
    $svc->activateKey($res2['kid'], 'admin'); // should demote the first to retired

    $byKid = [];
    foreach ($store->listKeys() as $k) {
        $byKid[$k['kid']] = $k['status'];
    }
    assertSame('retired', $byKid[$res['kid']]);
    assertSame('active', $byKid[$res2['kid']]);
});

test('activating an unknown key throws', function (): void {
    [$svc] = admin_setup();
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->activateKey('nope', 'admin');
    });
});

test('every change is written to the audit log', function (): void {
    [$svc, $store] = admin_setup();
    $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    $svc->rotateSecret('cli', 'admin');
    $svc->revokeTokens('cli', 'admin');

    $events = array_map(static function (array $r): string {
        return (string) $r['event'];
    }, $store->recentAudit(10));

    assertTrue(in_array('client_created', $events, true));
    assertTrue(in_array('secret_rotated', $events, true));
    assertTrue(in_array('tokens_revoked', $events, true));
});

test('admin accounts verify by password hash', function (): void {
    [, $store] = admin_setup();
    $store->upsertAdmin('root', password_hash('s3cret!', PASSWORD_DEFAULT), true);

    $admin = $store->findAdmin('root');
    assertTrue($admin !== null);
    assertTrue($admin->verify('s3cret!'));
    assertFalse($admin->verify('wrong'));
    assertFalse($store->findAdmin('ghost') !== null);
});

test('client TTL is validated against the issuer max TTL, not a separate 24h limit (AS-17)', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $svc = new AdminService(new ArrayAdminStore($clock), $clock, 3600);
    $svc->createClient('ok-ttl', 'x', null, ['a:read'], 3600, 'admin');
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->createClient('too-long', 'x', null, ['a:read'], 3601, 'admin');
    });
});

test('admin: scopes are normalised and capped at MAX_SCOPES', function (): void {
    $svc = new \AuthSign\Admin\AdminService(new \AuthSign\Admin\ArrayAdminStore());
    $svc->createClient('capped', 'Capped', null, [' Orders:Read ', 'orders:read', 'lab:write'], 600, 't');
    assertSame(['lab:write', 'orders:read'], $svc->clientDetail('capped')['scopes']);
    $many = array_map(static function (int $i): string {
        return "m{$i}:read";
    }, range(1, \AuthSign\Admin\AdminService::MAX_SCOPES + 1));
    assertThrows(\AuthSign\Admin\Exception\AdminException::class, function () use ($svc, $many): void {
        $svc->updateClient('capped', 'Capped', null, $many, 600, 't');
    });
    $svc->updateClient('capped', 'Capped', null, array_slice($many, 0, \AuthSign\Admin\AdminService::MAX_SCOPES), 600, 't');
    assertSame(\AuthSign\Admin\AdminService::MAX_SCOPES, count($svc->clientDetail('capped')['scopes']));
});

test('admin: endpoint scopes are accepted, lowercased and validated; the joined list is capped', function (): void {
    $svc = new \AuthSign\Admin\AdminService(new \AuthSign\Admin\ArrayAdminStore());
    $svc->createClient('one-ep', 'One', null, [' Orders/Item/Remove-Item ', 'orders/item/remove-item', 'stock:read'], 600, 't');
    assertSame(['orders/item/remove-item', 'stock:read'], $svc->clientDetail('one-ep')['scopes']);
    foreach (['orders/', 'a//b', 'a/b:read', 'a/b.c', '/a/b', 'a/' . str_repeat('b', 189)] as $bad) {
        assertThrows(\AuthSign\Admin\Exception\AdminException::class, function () use ($svc, $bad): void {
            $svc->updateClient('one-ep', 'One', null, [$bad], 600, 't');
        }, $bad);
    }
    $long = array_map(static function (int $i): string {
        return 'module-' . $i . '/controller/' . str_repeat('a', 150);
    }, range(1, 30));
    try {
        $svc->updateClient('one-ep', 'One', null, $long, 600, 't');
        throw new \RuntimeException('expected the length cap');
    } catch (\AuthSign\Admin\Exception\AdminException $e) {
        assertTrue(strpos($e->getMessage(), 'the limit is ' . \AuthSign\Admin\AdminService::MAX_SCOPE_CHARS) !== false, $e->getMessage());
    }
    assertSame(['orders/item/remove-item', 'stock:read'], $svc->clientDetail('one-ep')['scopes'], 'unchanged');
});
