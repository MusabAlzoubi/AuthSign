<?php

declare(strict_types=1);

use AuthSign\Admin\AdminAccount;
use AuthSign\Admin\Http\SessionPolicy;

test('admin session: valid while enabled and within idle/absolute limits (AS-11)', function (): void {
    $policy = new SessionPolicy(900, 28800);
    $account = new AdminAccount('root', 'x', true);
    $session = [];
    $policy->start($session, 'root', 1000);

    assertTrue($policy->check($session, $account, 1000 + 899));
    assertTrue($policy->check($session, $account, 1000 + 899 + 899), 'activity resets the idle clock');
});

test('admin session: a disabled or deleted account ends the session at once', function (): void {
    $policy = new SessionPolicy();
    $session = [];
    $policy->start($session, 'root', 1000);
    assertFalse($policy->check($session, new AdminAccount('root', 'x', false), 1001));
    assertFalse(isset($session['admin']), 'login keys cleared');

    $policy->start($session, 'root', 1000);
    assertFalse($policy->check($session, null, 1001));
});

test('admin session: idle and absolute timeouts', function (): void {
    $policy = new SessionPolicy(900, 3600);
    $account = new AdminAccount('root', 'x', true);

    $session = [];
    $policy->start($session, 'root', 1000);
    assertFalse($policy->check($session, $account, 1000 + 901), 'idle');

    $session = [];
    $policy->start($session, 'root', 1000);
    for ($t = 1000 + 600; $t <= 1000 + 3600; $t += 600) {
        assertTrue($policy->check($session, $account, $t));
    }
    assertFalse($policy->check($session, $account, 1000 + 3601), 'absolute, despite activity');
});

test('admin session: a password change ends sessions bound to the old password (QA-SV-05)', function (): void {
    $policy = new SessionPolicy();
    $old = new AdminAccount('root', password_hash('old-password-1', PASSWORD_BCRYPT, ['cost' => 4]), true);
    $new = new AdminAccount('root', password_hash('new-password-1', PASSWORD_BCRYPT, ['cost' => 4]), true);

    $session = [];
    $policy->start($session, 'root', 1000, $old);
    assertTrue($policy->check($session, $old, 1001));
    assertFalse(strpos(serialize($session), $old->passwordHash()) !== false, 'the hash itself is not stored');
    assertFalse($policy->check($session, $new, 1002), 'reset password ends the session');
    assertFalse(isset($session['admin']) || isset($session['_cred']), 'login keys cleared');

    $session = [];
    $policy->start($session, 'root', 1000, $new);
    assertTrue($policy->check($session, $new, 1001), 'a new login with the new password works');

    $legacy = [];
    $policy->start($legacy, 'root', 1000);
    assertTrue($policy->check($legacy, $new, 1001), 'start() without an account keeps the old behaviour (BC)');
});
