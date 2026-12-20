<?php

declare(strict_types=1);

use AuthSign\Admin\AdminUsers;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Admin\FileAdminStore;
use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Support\FixedClock;

function users_setup(): array
{
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $store->upsertAdmin('root', password_hash('root-password-1234', PASSWORD_DEFAULT), true);

    return [$store, new AdminUsers($store), $clock];
}

test('admin users: create with a generated or a given password, audited, never logged', function (): void {
    [$store, $users] = users_setup();
    $pw = $users->create('ops', 'viewer', 'root');
    assertSame(20, strlen($pw));
    assertTrue($store->findAdmin('ops')->verify($pw));
    assertSame('viewer', $store->roleOf('ops'));
    $users->create('dev', 'admin', 'root', 'a-chosen-password');
    assertTrue($store->findAdmin('dev')->verify('a-chosen-password'));
    assertThrows(AdminException::class, function () use ($users): void { $users->create('weak', 'admin', 'root', 'short'); });
    assertThrows(AdminException::class, function () use ($users): void { $users->create('ops', 'admin', 'root'); });
    assertThrows(AdminException::class, function () use ($users): void { $users->create('has space', 'admin', 'root'); });
    assertThrows(AdminException::class, function () use ($users): void { $users->create('x', 'root', 'root'); });
    foreach ($store->recentAudit(10) as $row) {
        assertFalse(strpos((string) $row['reason'], $pw) !== false, 'no password in the audit log');
    }
    assertSame(['admin_created', 'admin_created'], array_column($store->recentAudit(2), 'event'));
    assertSame(['dev', 'ops', 'root'], array_column($users->list(), 'username'));
});

test('admin users: last admin and self protection', function (): void {
    [$store, $users] = users_setup();
    $users->create('ops', 'viewer', 'root');
    assertThrows(AdminException::class, function () use ($users): void { $users->setRole('root', 'viewer', 'ops'); }, 'last admin cannot be demoted');
    assertThrows(AdminException::class, function () use ($users): void { $users->setEnabled('root', false, 'ops'); }, 'last admin cannot be disabled');
    assertThrows(AdminException::class, function () use ($users): void { $users->setRole('root', 'viewer', 'root'); }, 'not your own role');
    assertThrows(AdminException::class, function () use ($users): void { $users->setEnabled('root', false, 'root'); });
    assertThrows(AdminException::class, function () use ($users): void { $users->resetPassword('root', 'root'); });
    $users->setRole('ops', 'admin', 'root');
    $users->setRole('root', 'viewer', 'ops'); // now there are two admins
    assertSame('viewer', $store->roleOf('root'));
    assertThrows(AdminException::class, function () use ($users): void { $users->setEnabled('ops', false, 'root'); }, 'ops is now the last admin');
    // A disabled admin does not count.
    $users->setRole('root', 'admin', 'ops');
    $users->setEnabled('root', false, 'ops');
    assertThrows(AdminException::class, function () use ($users): void { $users->setRole('ops', 'viewer', 'root'); });
    assertThrows(AdminException::class, function () use ($users): void { $users->setRole('ghost', 'viewer', 'root'); });
});

test('admin users: reset password changes the hash (sessions end) and keeps role and state', function (): void {
    [$store, $users] = users_setup();
    $users->create('ops', 'viewer', 'root', 'first-password-xx');
    $users->setEnabled('ops', false, 'root');
    $pw = $users->resetPassword('ops', 'root');
    $acc = $store->findAdmin('ops');
    assertFalse($acc->isEnabled());
    assertTrue(password_verify($pw, $acc->passwordHash()));
    assertSame('viewer', $store->roleOf('ops'));
    assertSame('admin_password_reset', $store->recentAudit(1)[0]['event']);
});

test('admin users: last login and the file store keep the directory', function (): void {
    $dir = sys_get_temp_dir() . '/authsign-users-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700);
    $file = $dir . '/admin.json';
    $store = new FileAdminStore($file, new FixedClock(1_800_000_000));
    $store->upsertAdmin('a', password_hash('x', PASSWORD_DEFAULT), true);
    $store->recordLogin('a', 1_800_000_100);
    $again = new FileAdminStore($file);
    $row = $again->listAdmins()[0];
    assertSame(1_800_000_000, $row['created_at']);
    assertSame(1_800_000_100, $row['last_login_at']);
    @unlink($file);
    @rmdir($dir);
});

test('rate limiter: reset() unlocks the current window', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $rl = new RateLimiter(new ArrayCache($clock), 2, 900, $clock, 'u.');
    $rl->hit('bob');
    $rl->hit('bob');
    assertTrue($rl->exceeded('bob'));
    assertTrue($rl->reset('bob'));
    assertFalse($rl->exceeded('bob'));
});
