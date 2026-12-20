<?php

declare(strict_types=1);

namespace console\controllers;

use AuthSign\Admin\AdminRoles;
use common\components\AuthSign;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * First-install seeder: the two starting dashboard accounts, one admin and one viewer.
 *
 *   ./yii seeder/admins [--admin=admin] [--viewer=viewer]
 *
 * Safe to run again: an account that already exists is left untouched (never reset,
 * never deleted, nothing truncated). Passwords come from SEED_ADMIN_PASSWORD and
 * SEED_VIEWER_PASSWORD (at least 12 characters). When a variable is not set, a random
 * password is generated and printed ONCE on this terminal, for the operator to hand over
 * and change; it is never written to a file or the audit log. No default passwords exist.
 */
final class SeederController extends Controller
{
    /** @var string username of the admin account */
    public $admin = 'admin';

    /** @var string username of the viewer (read-only) account */
    public $viewer = 'viewer';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'admins' ? ['admin', 'viewer'] : []);
    }

    public function actionAdmins(): int
    {
        $plan = [
            [(string) $this->admin, AdminRoles::ADMIN, 'SEED_ADMIN_PASSWORD'],
            [(string) $this->viewer, AdminRoles::VIEWER, 'SEED_VIEWER_PASSWORD'],
        ];
        foreach ($plan as [$username, , $var]) {
            if (preg_match('/^[\x21-\x7e]{1,190}$/', $username) !== 1) {
                $this->stderr("Username '{$username}': 1–190 printable characters, no spaces.\n");

                return ExitCode::USAGE;
            }
            $given = getenv($var);
            if ($given !== false && $given !== '' && strlen($given) < 12) {
                $this->stderr("{$var} must be at least 12 characters.\n");

                return ExitCode::USAGE;
            }
        }
        if ($plan[0][0] === $plan[1][0]) {
            $this->stderr("--admin and --viewer must be different usernames.\n");

            return ExitCode::USAGE;
        }

        $store = $this->authsign()->adminStore();
        $printed = false;
        foreach ($plan as [$username, $role, $var]) {
            if ($store->findAdmin($username) !== null) {
                $this->stdout("'{$username}' already exists: left unchanged.\n");
                continue;
            }
            $given = getenv($var);
            $password = ($given !== false && $given !== '') ? $given : self::randomPassword();
            $store->upsertAdmin($username, password_hash($password, PASSWORD_DEFAULT), true);
            $store->setRole($username, $role);
            $store->audit('admin_created', 'seeder', null, $username . ' role=' . $role);
            if ($given !== false && $given !== '') {
                $this->stdout("'{$username}' created (role: {$role}), password from {$var}.\n");
            } else {
                $this->stdout("'{$username}' created (role: {$role}), password: {$password}\n");
                $printed = true;
            }
        }
        if ($printed) {
            $this->stdout("Shown once and not stored anywhere else: hand it over securely and change it (./yii admin/add <user>).\n");
        }

        return ExitCode::OK;
    }

    /** 20 characters from an unambiguous alphabet (≈ 115 bits). */
    private static function randomPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 20; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    private function authsign(): AuthSign
    {
        return Yii::$app->get('authsign');
    }
}
