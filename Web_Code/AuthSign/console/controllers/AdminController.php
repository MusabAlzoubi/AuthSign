<?php

declare(strict_types=1);

namespace console\controllers;

use AuthSign\Admin\AdminRoles;
use common\components\AuthSign;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Dashboard accounts (replaced the former bin/authsign-admin add-admin).
 *
 *   ./yii admin/add <username> [--role=admin|viewer]   create, or reset the password
 *       A new account is an admin unless --role says otherwise. A reset keeps the
 *       account's role and enabled state unless --role is given (QA-SV-02).
 *   ./yii admin/role <username> <admin|viewer>
 *   ./yii admin/disable <username>                     ends their sessions at the next request
 *   ./yii admin/enable <username>
 *   ./yii admin/unlock <username>                      clear the failed sign-in lock (per-username limit)
 *
 * The password comes from ADMIN_PASSWORD, or is read from stdin (not echoed on a
 * terminal). It is never printed or logged; only its password_hash() is stored.
 */
final class AdminController extends Controller
{
    /** @var string|null role for admin/add: admin (full access) or viewer (read-only); unset keeps the current role */
    public $role;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'add' ? ['role'] : []);
    }

    public function actionAdd(string $username): int
    {
        if (!self::validUsername($username)) {
            $this->stderr("Username: 1–190 printable characters, no spaces.\n");

            return ExitCode::USAGE;
        }
        if ($this->role !== null && !in_array($this->role, AdminRoles::ALL, true)) {
            $this->stderr("--role must be admin or viewer.\n");

            return ExitCode::USAGE;
        }
        $password = getenv('ADMIN_PASSWORD');
        if ($password === false || $password === '') {
            $password = $this->readPassword("Password for {$username}: ");
        }
        if (strlen($password) < 12) {
            $this->stderr("Password must be at least 12 characters.\n");

            return ExitCode::USAGE;
        }
        $store = $this->authsign()->adminStore();
        $existing = $store->findAdmin($username);
        $role = $this->role ?? ($existing !== null ? $store->roleOf($username) : AdminRoles::ADMIN);
        $enabled = $existing === null || $existing->isEnabled();
        $store->upsertAdmin($username, password_hash($password, PASSWORD_DEFAULT), $enabled);
        $store->setRole($username, $role);
        $state = $enabled ? '' : ', disabled: run admin/enable to allow sign-in';
        $store->audit($existing === null ? 'admin_created' : 'admin_password_reset', 'console', null, $username . ' role=' . $role);
        $this->stdout(($existing === null ? "Admin '{$username}' created" : "Password for '{$username}' reset") . " (role: {$role}{$state}).\n");

        return ExitCode::OK;
    }

    public function actionRole(string $username, string $role): int
    {
        $store = $this->authsign()->adminStore();
        try {
            $store->setRole($username, $role);
        } catch (\InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");

            return ExitCode::USAGE;
        }
        $store->audit('admin_role_changed', 'console', null, $username . ' role=' . $role);
        $this->stdout("Admin '{$username}' is now {$role}.\n");

        return ExitCode::OK;
    }

    public function actionDisable(string $username): int
    {
        return $this->setEnabled($username, false);
    }

    public function actionEnable(string $username): int
    {
        return $this->setEnabled($username, true);
    }

    /**
     * Clear the per-username sign-in lock (AUTH_ADMIN_USER_LOGIN_*) for the current
     * window, e.g. when someone keeps the real admin locked out by guessing.
     */
    public function actionUnlock(string $username): int
    {
        $store = $this->authsign()->adminStore();
        if ($store->findAdmin($username) === null) {
            $this->stderr("Unknown admin '{$username}'.\n");

            return ExitCode::DATAERR;
        }
        $limiter = $this->authsign()->loginUserLimiter();
        $key = AuthSign::loginUserKey($username);
        $was = $limiter->exceeded($key);
        if (!$limiter->reset($key)) {
            $this->stderr("The counter store refused the reset; try again.\n");

            return ExitCode::IOERR;
        }
        $store->audit('admin_unlocked', 'console', null, $username);
        $this->stdout("Sign-in for '{$username}' unlocked" . ($was ? '' : ' (it was not locked)') . ".\n");

        return ExitCode::OK;
    }

    private function setEnabled(string $username, bool $enabled): int
    {
        $store = $this->authsign()->adminStore();
        $account = $store->findAdmin($username);
        if ($account === null) {
            $this->stderr("Unknown admin '{$username}'.\n");

            return ExitCode::DATAERR;
        }
        $store->upsertAdmin($username, $account->passwordHash(), $enabled);
        $store->audit($enabled ? 'admin_enabled' : 'admin_disabled', 'console', null, $username);
        $this->stdout("Admin '{$username}' " . ($enabled ? 'enabled' : 'disabled') . ".\n");

        return ExitCode::OK;
    }

    private function readPassword(string $prompt): string
    {
        $this->stdout($prompt);
        $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
        if ($tty) {
            @shell_exec('stty -echo');
        }
        $line = fgets(STDIN);
        if ($tty) {
            @shell_exec('stty echo');
            $this->stdout("\n");
        }

        return rtrim((string) $line, "\r\n");
    }

    private static function validUsername(string $username): bool
    {
        return preg_match('/^[\x21-\x7e]{1,190}$/', $username) === 1;
    }

    private function authsign(): AuthSign
    {
        return Yii::$app->get('authsign');
    }
}
