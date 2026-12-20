<?php

declare(strict_types=1);

namespace api\controllers;

use api\components\IssuerBootstrap;
use api\components\JsonResponse;
use Yii;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Error action of the api app. An unknown path or a wrong method is answered like
 * the legacy issuer: after the issuer bootstrap (so broken config is a 500 here
 * too), 404 {"error":"not_found","error_description":"Unknown endpoint."}.
 * Anything else is the generic 500 JSON — never a Yii error page or a trace.
 */
final class SiteController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionError(): Response
    {
        $response = Yii::$app->getResponse();
        $exception = Yii::$app->getErrorHandler()->exception;
        if ($exception instanceof NotFoundHttpException) {
            if (!IssuerBootstrap::run()) {
                return $response;
            }

            return JsonResponse::send($response, 404, ['error' => 'not_found', 'error_description' => 'Unknown endpoint.']);
        }
        if ($exception !== null) {
            error_log('AuthSign issuer: ' . get_class($exception));
        }

        return JsonResponse::serverError($response);
    }
}
