<?php

declare(strict_types=1);

use AuthSign\Admin\AdminLogin;
use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\ArrayAdminStore;

/** CPU time of $fn in seconds (best of $n). */
function admin_login_time(callable $fn, int $n = 3): float
{
    // CPU time of this process, not wall-clock: password hashing is CPU-bound, and
    // wall-clock also counts time spent waiting for a core, which made the
    // comparison flaky whenever other processes loaded the machine.
    $cpu = static function (): float {
        $u = getrusage();
        return $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
    };
    $best = INF;
    for ($i = 0; $i < $n; $i++) {
        $t = $cpu();
        $fn();
        $best = min($best, $cpu() - $t);
    }

    return $best;
}

test('admin login: right password signs in; wrong, empty, disabled and unknown do not (QA-SV-01)', function (): void {
    $store = new ArrayAdminStore();
    $store->upsertAdmin('root', password_hash('right-password-1', PASSWORD_DEFAULT), true);
    $store->upsertAdmin('off', password_hash('right-password-1', PASSWORD_DEFAULT), false);
    $login = new AdminLogin($store);

    assertSame('root', $login->attempt('root', 'right-password-1')->username());
    assertSame(null, $login->attempt('root', 'wrong-password'));
    assertSame(null, $login->attempt('root', ''));
    assertSame(null, $login->attempt('off', 'right-password-1'), 'disabled');
    assertSame(null, $login->attempt('ghost', 'right-password-1'));
    assertSame(null, $login->attempt('', ''));
});

test('admin login: every failure path costs one full password operation (QA-SV-01)', function (): void {
    $store = new ArrayAdminStore();
    $store->upsertAdmin('root', password_hash('right-password-1', PASSWORD_DEFAULT), true);
    $store->upsertAdmin('off', password_hash('right-password-1', PASSWORD_DEFAULT), false);
    $login = new AdminLogin($store);

    $wrong = function () use ($login) { $login->attempt('root', 'wrong-password'); };
    $cases = [
        'unknown user' => function () use ($login) { $login->attempt('ghost', 'wrong-password'); },
        'empty username' => function () use ($login) { $login->attempt('', ''); },
        'empty password' => function () use ($login) { $login->attempt('root', ''); },
        'disabled account' => function () use ($login) { $login->attempt('off', 'wrong-password'); },
    ];
    // Interleave reference and case so that CPU contention from other processes
    // hits both alike; compare the fastest of each (the least disturbed run).
    // A single back-to-back measurement was flaky under parallel load.
    foreach ($cases as $name => $fn) {
        $ref = INF;
        $t = INF;
        for ($i = 0; $i < 5; $i++) {
            $ref = min($ref, admin_login_time($wrong, 1));
            $t = min($t, admin_login_time($fn, 1));
        }
        assertTrue($t > $ref * 0.6 && $t < $ref * 1.6, sprintf('%s took %.3fs vs wrong password %.3fs', $name, $t, $ref));
    }
});

test('admin login: an old-cost hash is upgraded on sign-in; role and other accounts are untouched', function (): void {
    $store = new ArrayAdminStore();
    $old = password_hash('right-password-1', PASSWORD_BCRYPT, ['cost' => 4]);
    $store->upsertAdmin('root', $old, true);
    $store->setRole('root', AdminRoles::VIEWER);
    $login = new AdminLogin($store);

    assertSame(null, $login->attempt('root', 'wrong-password'));
    assertSame($old, $store->findAdmin('root')->passwordHash(), 'a failed attempt changes nothing');

    $account = $login->attempt('root', 'right-password-1');
    $stored = $store->findAdmin('root')->passwordHash();
    assertTrue($stored !== $old && !password_needs_rehash($stored, PASSWORD_DEFAULT), 'rehashed at the default cost');
    assertSame($stored, $account->passwordHash(), 'the returned account carries the current hash');
    assertSame(AdminRoles::VIEWER, $store->roleOf('root'));
    assertTrue(password_verify('right-password-1', $stored));
});
