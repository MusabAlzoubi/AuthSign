<?php

declare(strict_types=1);

namespace backend\controllers;

use backend\components\SecurityHeaders;
use backend\components\Ui;
use Yii;
use yii\base\UserException;
use yii\web\Controller;
use yii\web\HttpException;

/**
 * Dashboard error page. Never shows internal detail: an unexpected exception (a
 * store that refuses its state dir, a database outage, a failed write while
 * auditing a login — QA-AS-04) is a plain "Internal error" page, logged by class.
 */
final class SiteController extends Controller
{
    public $enableCsrfValidation = false;
    public $layout = 'blank';

    public function actionError(): string
    {
        $response = Yii::$app->getResponse();
        SecurityHeaders::apply($response);
        $e = Yii::$app->getErrorHandler()->exception;
        $status = $e instanceof HttpException ? $e->statusCode : 500;
        $response->statusCode = $status;
        if ($status >= 500) {
            error_log('AuthSign admin: ' . ($e !== null ? get_class($e) : 'error'));
        }
        $messages = [
            400 => Ui::t('The form has expired or was not sent from this page. Go back, reload and try again.'),
            403 => Ui::t('You do not have permission to do that.'),
            404 => Ui::t('Page not found.'),
        ];
        $message = $messages[$status] ?? Ui::t('Internal error.');
        if (($status === 403 || $status === 404) && $e instanceof UserException && $e->getMessage() !== '') {
            $message = $e->getMessage();
        }

        return $this->render('error', ['status' => $status, 'message' => $message]);
    }
}
