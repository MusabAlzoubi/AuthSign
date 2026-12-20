<?php

declare(strict_types=1);

namespace backend\controllers;

use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\AdminService;
use AuthSign\Scope\Catalog\ScopeCatalog;
use AuthSign\Scope\Scope;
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
            $this->auditForbidden();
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
        $role = $this->authsign()->adminStore()->roleOf((string) $_SESSION['admin']);
        // A role change ends the account's open sessions (like a password reset or a
        // disable): the session is bound to the role it signed in with.
        if (isset($_SESSION['_role']) && $_SESSION['_role'] !== $role) {
            unset($_SESSION['admin'], $_SESSION['_login_at'], $_SESSION['_seen_at'], $_SESSION['_cred'], $_SESSION['_role']);
            $session->addFlash('err', Ui::t('Your session has ended. Please sign in again.'));
            $this->me = null;

            return false;
        }
        $this->me = (string) $_SESSION['admin'];
        $this->role = $role;

        return true;
    }

    public function canWrite(): bool
    {
        return $this->role === AdminRoles::ADMIN;
    }

    /** For GET pages that only admins may open (forms that lead to a change). */
    protected function requireAdmin(): void
    {
        if (!$this->canWrite()) {
            $this->auditForbidden();
            throw new ForbiddenHttpException(Ui::t('Your account is read-only (viewer).'));
        }
    }

    /**
     * A signed-in viewer tried an admin-only page or action: record it (shown on the
     * Failures page and the dashboard as an attempt without permission).
     */
    private function auditForbidden(): void
    {
        try {
            $route = $this->request->getMethod() . ' ' . substr((string) parse_url((string) $this->request->getUrl(), PHP_URL_PATH), 0, 120);
            $this->authsign()->adminStore()->audit('admin_forbidden', $this->me, null, mb_substr('ip=' . $this->authsign()->clientIp() . ' ' . $route, 0, 190));
        } catch (\Throwable $e) {
            Yii::warning('forbidden attempt not audited: ' . get_class($e), __METHOD__);
        }
    }

    /**
     * The imported scope catalog, or an empty one when it cannot be read (e.g. migration
     * 005 not applied yet): the client pages then fall back to the plain scopes field.
     */
    protected function catalog(): ScopeCatalog
    {
        try {
            return $this->authsign()->scopeCatalogService()->catalog();
        } catch (\Throwable $e) {
            Yii::warning('scope catalog unavailable: ' . get_class($e), __METHOD__);

            return ScopeCatalog::empty();
        }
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

    /**
     * @return string[] scopes typed (or set by the scope picker) space/newline separated,
     *   de-duplicated; AdminService validates and normalises them (pattern, count, case)
     */
    protected static function scopes(string $raw): array
    {
        return Scope::fromString($raw)->toArray();
    }
}
