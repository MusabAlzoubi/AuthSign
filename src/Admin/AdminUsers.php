<?php

declare(strict_types=1);

namespace AuthSign\Admin;

use AuthSign\Admin\Exception\AdminException;

/**
 * Dashboard account management (the "Admin users" page): create, change role,
 * disable/enable and reset password, with the rules that keep the dashboard
 * administrable:
 *
 *   - nobody changes their own role, disables or resets themselves here (use the
 *     console), so an admin cannot lock themselves out by mistake;
 *   - the last enabled admin can be neither demoted nor disabled;
 *   - passwords: at least 12 characters (the console's policy), or generated
 *     (20 random characters) and returned ONCE for the reveal-once page;
 *   - every change is audited (actor = the signed-in admin, reason = the account).
 *
 * Existing sessions of the account end at their next request after a password reset
 * or a disable (SessionPolicy) and after a role change (the dashboard
 * binds the session to the role it signed in with).
 */
final class AdminUsers
{
    public const MIN_PASSWORD = 12;
    public const MAX_PASSWORD = 1024;

    /** @var AdminStore&AdminRoles&AdminDirectory */
    private $store;

    /** @param AdminStore&AdminRoles&AdminDirectory $store */
    public function __construct($store)
    {
        if (!$store instanceof AdminStore || !$store instanceof AdminRoles || !$store instanceof AdminDirectory) {
            throw new \InvalidArgumentException('AdminUsers needs a store with roles and a directory.');
        }
        $this->store = $store;
    }

    /** @return array<int,array<string,mixed>> */
    public function list(): array
    {
        return $this->store->listAdmins();
    }

    public static function validUsername(string $username): bool
    {
        return preg_match('/^[\x21-\x7e]{1,190}$/', $username) === 1;
    }

    /**
     * @return string the password (the one given, or a generated one): show it once
     * @throws AdminException
     */
    public function create(string $username, string $role, string $actor, ?string $password = null): string
    {
        $username = trim($username);
        if (!self::validUsername($username)) {
            throw new AdminException('Username: 1–190 printable characters, no spaces.');
        }
        if ($this->store->findAdmin($username) !== null) {
            throw new AdminException("An account named '{$username}' already exists.");
        }
        $this->checkRole($role);
        $password = $this->password($password);
        $this->store->upsertAdmin($username, password_hash($password, PASSWORD_DEFAULT), true);
        $this->store->setRole($username, $role);
        $this->store->audit('admin_created', $actor, null, $username . ' role=' . $role);

        return $password;
    }

    public function setRole(string $username, string $role, string $actor): void
    {
        $account = $this->mustFind($username);
        $username = $account->username();
        $this->checkRole($role);
        $this->notSelf($username, $actor);
        $current = $this->store->roleOf($username);
        if ($current === $role) {
            return;
        }
        if ($current === AdminRoles::ADMIN && $account->isEnabled() && $this->enabledAdmins() <= 1) {
            throw new AdminException('This is the last enabled admin; it cannot be demoted.');
        }
        $this->store->setRole($username, $role);
        $this->store->audit('admin_role_changed', $actor, null, $username . ' role=' . $role);
    }

    public function setEnabled(string $username, bool $enabled, string $actor): void
    {
        $account = $this->mustFind($username);
        $username = $account->username();
        $this->notSelf($username, $actor);
        if ($account->isEnabled() === $enabled) {
            return;
        }
        if (!$enabled && $this->store->roleOf($username) === AdminRoles::ADMIN && $this->enabledAdmins() <= 1) {
            throw new AdminException('This is the last enabled admin; it cannot be disabled.');
        }
        $this->store->upsertAdmin($username, $account->passwordHash(), $enabled);
        $this->store->audit($enabled ? 'admin_enabled' : 'admin_disabled', $actor, null, $username);
    }

    /** @return string the new password (given or generated): show it once */
    public function resetPassword(string $username, string $actor, ?string $password = null): string
    {
        $account = $this->mustFind($username);
        $username = $account->username();
        $this->notSelf($username, $actor);
        $password = $this->password($password);
        $this->store->upsertAdmin($username, password_hash($password, PASSWORD_DEFAULT), $account->isEnabled());
        $this->store->audit('admin_password_reset', $actor, null, $username);

        return $password;
    }

    /** Record an unlock (the counter itself lives in the dashboard's rate-limit store). */
    public function auditUnlock(string $username, string $actor): void
    {
        $username = $this->mustFind($username)->username();
        $this->store->audit('admin_unlocked', $actor, null, $username);
    }

    public static function generatePassword(): string
    {
        // 120 random bits, 20 characters, no look-alike or URL-unsafe characters.
        return rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=');
    }

    private function password(?string $password): string
    {
        if ($password === null || $password === '') {
            return self::generatePassword();
        }
        if (strlen($password) < self::MIN_PASSWORD || strlen($password) > self::MAX_PASSWORD) {
            throw new AdminException(sprintf('Password must be at least %d characters.', self::MIN_PASSWORD));
        }

        return $password;
    }

    private function enabledAdmins(): int
    {
        $n = 0;
        foreach ($this->store->listAdmins() as $row) {
            if ($row['enabled'] && $row['role'] === AdminRoles::ADMIN) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The account by name. Callers continue with its stored spelling: a store may match
     * names case-insensitively (MySQL collation), and the self-change rule compares the
     * stored name with the signed-in one.
     */
    private function mustFind(string $username): AdminAccount
    {
        $account = $this->store->findAdmin($username);
        if ($account === null) {
            throw new AdminException("Unknown account '{$username}'.");
        }

        return $account;
    }

    private function checkRole(string $role): void
    {
        if (!in_array($role, AdminRoles::ALL, true)) {
            throw new AdminException('Role must be admin or viewer.');
        }
    }

    private function notSelf(string $username, string $actor): void
    {
        if ($username === $actor) {
            throw new AdminException('You cannot change your own account here. Ask another admin, or use the console (./yii admin/…).');
        }
    }
}
