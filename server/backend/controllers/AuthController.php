<?php

declare(strict_types=1);

namespace backend\controllers;

use backend\components\Bootstrap;
use backend\components\Ui;
use Yii;
use yii\web\Cookie;
use yii\web\Response;

/** Sign-in, sign-out and the language switch. */
final class AuthController extends BaseController
{
    protected array $publicActions = ['login', 'logout', 'lang'];

    /** Same cost as a real check for an unknown user, so timing does not reveal usernames. */
    private const DUMMY_HASH = '$2y$10$MhDrEGyjZ/NOv2vIQ8dbc.Ae8CLF/5PWyJtZiqCwgGgl3C.I/pgSC';

    public function actionLogin()
    {
        if ($this->request->getMethod() !== 'POST') {
            if ($this->me !== null) {
                return $this->seeOther('/');
            }
            $this->layout = 'main';

            return $this->render('login');
        }

        $store = $this->authsign()->adminStore();
        $ip = $this->authsign()->clientIp();
        $username = (string) $this->request->post('username', '');
        $password = (string) $this->request->post('password', '');
        $label = substr((string) preg_replace('/[^\x21-\x7e]/', '?', $username), 0, 190);

        // Brute-force guard: sign-in attempts per client IP, on the shared counters.
        if (!$this->authsign()->loginLimiter()->hit($ip)) {
            $store->audit('admin_login_rate_limited', '(not checked)', null, 'ip=' . $ip); // SEC-13
            $this->flash('err', Ui::t('Too many attempts. Wait a few minutes and try again.'));

            return $this->seeOther('/login');
        }

        $account = $store->findAdmin($username);
        if ($account === null) {
            password_verify($password, self::DUMMY_HASH);
        } elseif ($account->verify($password)) {
            $session = Yii::$app->getSession();
            $session->regenerateID(true);            // new session id on login (fixation)
            $this->request->getCsrfToken(true);      // and a new CSRF token
            unset($_SESSION['_reveal']);
            $this->authsign()->sessionPolicy()->start($_SESSION, $account->username(), time());
            $store->audit('admin_login', $account->username(), null, 'ip=' . $ip);

            return $this->seeOther('/');
        }
        // Record the username only when it is a real account: people sometimes type
        // their password into the username field (QA-AS-10).
        $store->audit('admin_login_failed', $account !== null ? $label : '(unknown user)', null, 'ip=' . $ip);
        $this->flash('err', Ui::t('Invalid username or password.'));

        return $this->seeOther('/login');
    }

    public function actionLogout(): Response
    {
        $session = Yii::$app->getSession();
        $session->open();
        $_SESSION = [];
        $session->destroy();

        return $this->seeOther('/login');
    }

    /** GET /lang/ar|en — remember the UI language, then go back to a local page. */
    public function actionLang(string $code): Response
    {
        Yii::$app->getResponse()->getCookies()->add(new Cookie([
            'name' => Bootstrap::LANG_COOKIE,
            'value' => $code,
            'httpOnly' => true,
            'sameSite' => Cookie::SAME_SITE_LAX,
            'secure' => (bool) (Yii::$app->getSession()->getCookieParams()['secure'] ?? false),
            'expire' => time() + 365 * 86400,
            'path' => Ui::url('/') ,
        ]));
        $back = (string) $this->request->get('r', '/');
        // Only a local dashboard path: no scheme, no host, no "//" (open redirect).
        if (preg_match('#^/(?!/)[A-Za-z0-9._~%/-]*$#', $back) !== 1) {
            $back = '/';
        }

        return $this->seeOther($back);
    }
}
