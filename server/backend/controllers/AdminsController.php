<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\Exception\AdminException;
use backend\components\CoreMessages;
use backend\components\Reveal;
use backend\components\Ui;
use common\components\AuthSign;
use yii\web\Response;

/**
 * Dashboard accounts (admin role only; viewers get 403): list with role, last sign-in
 * and lock state; create; change role; disable/enable; reset password; unlock. A
 * generated password is shown once through the reveal-once page. Every action is POST +
 * CSRF and audited; the rules (no self-change, never lose the last admin) are in
 * AuthSign\Admin\AdminUsers. There is no "delete": disable keeps the audit trail readable.
 */
final class AdminsController extends BaseController
{
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireAdmin();

        return true;
    }

    public function actionIndex(): string
    {
        $limiter = $this->authsign()->loginUserLimiter();
        $rows = [];
        foreach ($this->authsign()->adminUsers()->list() as $row) {
            $row['locked'] = $limiter->exceeded(AuthSign::loginUserKey((string) $row['username']));
            $rows[] = $row;
        }

        return $this->render('index', ['rows' => $rows, 'me' => (string) $this->me]);
    }

    public function actionCreate(): Response
    {
        $username = (string) $this->request->post('username', '');
        $role = (string) $this->request->post('role', 'viewer');
        $mode = (string) $this->request->post('mode', 'generate');
        $password = $mode === 'set' ? (string) $this->request->post('password', '') : null;
        if ($mode === 'set' && $password === '') {
            $this->flash('err', Ui::t('Type a password, or choose "Generate".'));

            return $this->seeOther('/admins');
        }
        try {
            $pw = $this->authsign()->adminUsers()->create($username, $role, (string) $this->me, $password);
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));

            return $this->seeOther('/admins');
        }
        $this->flash('ok', Ui::t("Account '{u}' created.", ['u' => trim($username)]));
        if ($password !== null) {
            return $this->seeOther('/admins');
        }

        return $this->seeOther('/reveal/' . Reveal::put([
            'label' => Ui::t('Password for {u}', ['u' => trim($username)]),
            'note' => Ui::t('Give it to the person over a safe channel. Shown once.'),
            'value' => $pw,
            'back' => '/admins',
        ]));
    }

    public function actionOp(string $op): Response
    {
        $username = (string) $this->request->post('username', '');
        $users = $this->authsign()->adminUsers();
        $me = (string) $this->me;
        try {
            switch ($op) {
                case 'role':
                    $users->setRole($username, (string) $this->request->post('role', ''), $me);
                    $this->flash('ok', Ui::t("Role of '{u}' changed. Their open sessions have ended.", ['u' => $username]));
                    break;
                case 'disable':
                    $users->setEnabled($username, false, $me);
                    $this->flash('ok', Ui::t("Account '{u}' disabled. Their open sessions have ended.", ['u' => $username]));
                    break;
                case 'enable':
                    $users->setEnabled($username, true, $me);
                    $this->flash('ok', Ui::t("Account '{u}' enabled.", ['u' => $username]));
                    break;
                case 'unlock':
                    $users->auditUnlock($username, $me);
                    $this->authsign()->loginUserLimiter()->reset(AuthSign::loginUserKey($username));
                    $this->flash('ok', Ui::t("Sign-in for '{u}' unlocked.", ['u' => $username]));
                    break;
                case 'reset-password':
                    $set = (string) $this->request->post('password', '');
                    $pw = $users->resetPassword($username, $me, $set === '' ? null : $set);
                    $this->flash('ok', Ui::t("Password of '{u}' reset. Their open sessions have ended.", ['u' => $username]));
                    if ($set !== '') {
                        break;
                    }

                    return $this->seeOther('/reveal/' . Reveal::put([
                        'label' => Ui::t('Password for {u}', ['u' => $username]),
                        'note' => Ui::t('Give it to the person over a safe channel. Shown once.'),
                        'value' => $pw,
                        'back' => '/admins',
                    ]));
            }
        } catch (AdminException $e) {
            $this->flash('err', CoreMessages::translate($e->getMessage()));
        }

        return $this->seeOther('/admins');
    }
}
