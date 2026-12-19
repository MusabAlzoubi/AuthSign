<?php

declare(strict_types=1);

namespace AuthSign\Admin\Http;

use AuthSign\Admin\AdminAccount;

/**
 * Admin session lifetime rules (AS-11). A session is valid only while:
 *   - the account still exists and is enabled (re-checked on EVERY request, so
 *     disabling an admin ends their sessions at once);
 *   - it has been used within the idle timeout (default 15 min);
 *   - it is younger than the absolute timeout (default 8 h);
 *   - the account's password hash is the one it signed in with, when start() was
 *     given the account: a password reset ends every other session (QA-SV-05).
 * Works on the session array passed in (normally $_SESSION), so it is testable.
 */
final class SessionPolicy
{
    private int $idle;
    private int $absolute;

    public function __construct(int $idleSeconds = 900, int $absoluteSeconds = 28800)
    {
        $this->idle = max(60, $idleSeconds);
        $this->absolute = max($this->idle, $absoluteSeconds);
    }

    /**
     * Record a fresh login (call after session_regenerate_id(true)). Pass the
     * account to bind the session to its current password hash.
     */
    public function start(array &$session, string $username, int $now, ?AdminAccount $account = null): void
    {
        $session['admin'] = $username;
        $session['_login_at'] = $now;
        $session['_seen_at'] = $now;
        unset($session['_cred']);
        if ($account !== null) {
            $session['_cred'] = self::credential($account);
        }
    }

    /** A digest of the account's password hash (the hash itself never enters the session). */
    public static function credential(AdminAccount $account): string
    {
        return hash('sha256', 'authsign.admin.session|' . $account->username() . '|' . $account->passwordHash());
    }

    /**
     * Is the session still a valid login? On false the login keys are removed;
     * on true the idle clock is reset.
     */
    public function check(array &$session, ?AdminAccount $account, int $now): bool
    {
        if (!isset($session['admin'])) {
            return false;
        }

        $loginAt = (int) ($session['_login_at'] ?? 0);
        $seenAt = (int) ($session['_seen_at'] ?? 0);
        $valid = $account !== null
            && $account->isEnabled()
            && $account->username() === $session['admin']
            && $now - $loginAt <= $this->absolute
            && $now - $seenAt <= $this->idle
            && (!isset($session['_cred']) || hash_equals((string) $session['_cred'], self::credential($account)));

        if (!$valid) {
            unset($session['admin'], $session['_login_at'], $session['_seen_at'], $session['_cred']);

            return false;
        }

        $session['_seen_at'] = $now;

        return true;
    }
}
