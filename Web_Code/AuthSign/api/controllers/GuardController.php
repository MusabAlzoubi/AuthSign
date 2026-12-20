<?php

declare(strict_types=1);

namespace api\controllers;

use api\components\IssuerBootstrap;
use api\components\JsonResponse;
use AuthSign\Guard\DenyReporter;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\GuardEventIntake;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 *   POST /guard/events   denials reported by API guards (DenyReporter, opt-in)
 *
 * Authenticated by a Bearer token from this issuer with the scope
 * authsign/guard/report; validation and limits live in the core
 * ({@see GuardEventIntake}). Internal network only, like /oauth/revocations
 * (AUTH_INTERNAL_CIDRS, when set, answers 404 to anyone else).
 * Not part of the legacy issuer contract (api/tests/contract/_data).
 */
final class GuardController extends Controller
{
    public $enableCsrfValidation = false;

    public function beforeAction($action)
    {
        return IssuerBootstrap::run() && parent::beforeAction($action);
    }

    public function actionEvents(): Response
    {
        $response = Yii::$app->getResponse();
        /** @var \common\components\AuthSign $authsign */
        $authsign = Yii::$app->get('authsign');
        if (!$authsign->isInternalCaller()) {
            return JsonResponse::notFound($response);
        }
        try {
            $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($length > GuardEventIntake::MAX_BODY) {
                throw (new OAuthException('invalid_request', 'The batch is too large.', 413))->because('too_large');
            }
            // Read at most one byte past the limit: a missing or false Content-Length
            // cannot make the issuer buffer a large body.
            $in = fopen('php://input', 'rb');
            $body = $in !== false ? (string) stream_get_contents($in, GuardEventIntake::MAX_BODY + 1) : '';
            $result = $authsign->guardEventIntake()->accept(
                $authsign->clientIp(),
                Yii::$app->request->headers->get('Authorization'),
                (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
                $body
            );

            return JsonResponse::send($response, 202, $result);
        } catch (OAuthException $e) {
            $headers = [];
            if ($e->status() === 401) {
                $headers['WWW-Authenticate'] = 'Bearer error="invalid_token"';
            } elseif ($e->status() === 403) {
                $headers['WWW-Authenticate'] = 'Bearer error="insufficient_scope", scope="' . DenyReporter::SCOPE . '"';
            } elseif ($e->status() === 429) {
                $headers['Retry-After'] = '60';
            }

            return JsonResponse::send($response, $e->status(), $e->toArray(), $headers);
        } catch (\Throwable $e) {
            error_log('AuthSign guard events: ' . get_class($e));

            return JsonResponse::serverError($response);
        }
    }
}
