<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\AdminLogin;
use backend\components\LanguageSelector;
use common\components\AuthSign;
use backend\components\Ui;
use Yii;
use yii\web\Cookie;
use yii\web\Response;

/** Sign-in, sign-out and the language switch. */
final class AuthController extends BaseController
{
    protected array $publicActions = ['login', 'logout', 'lang'];

    public function actionLogin()
    {
        if ($this->request->getMethod() !== 'POST') {
            if ($this->me !== null) {
                return $this->seeOther('/');
            }
            $this->layout = 'blank';

            return $this->render('login');
        }

        $store = $this->authsign()->adminStore();
        $ip = $this->authsign()->clientIp();
        $username = $this->request->post('username', '');
        $username = is_string($username) ? $username : '';
        $password = $this->request->post('password', '');
        $password = is_string($password) ? $password : '';
        $label = substr((string) preg_replace('/[^\x21-\x7e]/', '?', $username), 0, 190);

        // Brute-force guard: sign-in attempts per client IP, on the shared counters.
        if (!$this->authsign()->loginLimiter()->hit($ip)) {
            $this->auditLimited($store, 'ip=' . $ip);
            $this->flash('err', Ui::t('Too many attempts. Wait a few minutes and try again.'));

            return $this->seeOther('/login');
        }

        // And failed attempts per username, from any IP. Keyed on the typed
        // name whether or not the account exists, so it reveals nothing.
        $userLimiter = $this->authsign()->loginUserLimiter();
        $userKey = AuthSign::loginUserKey($username);
        if ($userLimiter->exceeded($userKey)) {
            $this->auditLimited($store, 'ip=' . $ip . ' per-username');
            $this->flash('err', Ui::t('Too many attempts. Wait a few minutes and try again.'));

            return $this->seeOther('/login');
        }

        // One full-cost password operation on every path.
        $account = (new AdminLogin($store))->attempt($username, $password);
        if ($account !== null) {
            $session = Yii::$app->getSession();
            $session->regenerateID(true);            // new session id on login (fixation)
            $this->request->getCsrfToken(true);      // and a new CSRF token
            unset($_SESSION['_reveal']);
            $this->authsign()->sessionPolicy()->start($_SESSION, $account->username(), time(), $account);            $_SESSION['_role'] = $store->roleOf($account->username()); // a role change ends the session
            $store->audit('admin_login', $account->username(), null, 'ip=' . $ip);
            if ($store instanceof \AuthSign\Admin\AdminDirectory) {
                try {
                    $store->recordLogin($account->username(), time());
                } catch (\Throwable $e) {
                    \Yii::warning('last sign-in not recorded: ' . get_class($e), __METHOD__); // e.g. migration 007 not applied
                }
            }

            return $this->seeOther('/');
        }
        $userLimiter->hit($userKey); // failures only
        // Record the username only when it is a real account: people sometimes type
        // their password into the username field.
        $known = $username !== '' && $store->findAdmin($username) !== null;
        $store->audit('admin_login_failed', $known ? $label : '(unknown user)', null, 'ip=' . $ip);
        $this->flash('err', Ui::t('Invalid username or password.'));

        return $this->seeOther('/login');
    }

    /**
     * One admin_login_rate_limited row per IP and kind per window: a blocked flood
     * must not turn into one audit row per request.
     */
    private function auditLimited(\AuthSign\Admin\AdminStore $store, string $reason): void
    {
        if ($this->authsign()->loginAuditLimiter()->hit($reason)) {
            $store->audit('admin_login_rate_limited', '(not checked)', null, $reason);
        }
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
            'name' => LanguageSelector::LANG_COOKIE,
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
