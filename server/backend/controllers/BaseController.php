<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\AdminService;
use backend\components\SecurityHeaders;
use backend\components\Ui;
use common\components\AuthSign;
use Yii;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Every dashboard request: security headers, CSRF (Yii, session-stored token),
 * then the session rules of the core SessionPolicy, re-checked on EVERY request —
 * the account must still exist and be enabled, idle timeout AUTH_ADMIN_IDLE,
 * absolute timeout AUTH_ADMIN_ABSOLUTE (AS-11). Then the role: a viewer may only
 * read (GET); every POST except sign-out needs the admin role.
 */
abstract class BaseController extends Controller
{
    public $layout = 'main';

    /** @var string[] actions reachable without a signed-in session */
    protected array $publicActions = [];

    protected ?string $me = null;
    protected string $role = AdminRoles::VIEWER;

    public function beforeAction($action)
    {
        SecurityHeaders::apply(Yii::$app->getResponse());
        if (!parent::beforeAction($action)) { // CSRF check on POST
            return false;
        }
        if (in_array($action->id, $this->publicActions, true)) {
            $this->loadSession();

            return true;
        }
        if (!$this->loadSession()) {
            $this->seeOther('/login');

            return false;
        }
        if ($this->role !== AdminRoles::ADMIN && $this->request->getMethod() !== 'GET') {
            throw new ForbiddenHttpException(Ui::t('Your account is read-only (viewer).'));
        }

        return true;
    }

    /** Validate the session; sets $me and $role. */
    protected function loadSession(): bool
    {
        $session = Yii::$app->getSession();
        $session->open();
        $hadLogin = isset($_SESSION['admin']);
        $account = $hadLogin ? $this->authsign()->adminStore()->findAdmin((string) $_SESSION['admin']) : null;
        $valid = $this->authsign()->sessionPolicy()->check($_SESSION, $account, time());
        if ($hadLogin && !$valid) {
            $session->addFlash('err', Ui::t('Your session has ended. Please sign in again.'));
        }
        if (!$valid) {
            $this->me = null;

            return false;
        }
        $this->me = (string) $_SESSION['admin'];
        $this->role = $this->authsign()->adminStore()->roleOf($this->me);

        return true;
    }

    public function canWrite(): bool
    {
        return $this->role === AdminRoles::ADMIN;
    }

    public function me(): ?string
    {
        return $this->me;
    }

    public function role(): string
    {
        return $this->role;
    }

    /** 303 to a dashboard path, as a relative Location (never built from the Host header). */
    protected function seeOther(string $path): Response
    {
        $response = Yii::$app->getResponse();
        $response->statusCode = 303;
        $response->getHeaders()->set('Location', Ui::url($path));
        $response->content = '';
        $response->format = Response::FORMAT_RAW;

        return $response;
    }

    protected function flash(string $type, string $message): void
    {
        Yii::$app->getSession()->addFlash($type, $message);
    }

    protected function authsign(): AuthSign
    {
        return Yii::$app->get('authsign');
    }

    protected function service(): AdminService
    {
        return $this->authsign()->adminService();
    }

    /** @return string[] scopes typed space/newline separated */
    protected static function scopes(string $raw): array
    {
        return preg_split('/\s+/', trim($raw)) ?: [];
    }
}
