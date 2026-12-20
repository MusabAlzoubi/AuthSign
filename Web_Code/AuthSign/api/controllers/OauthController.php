<?php

declare(strict_types=1);

namespace api\controllers;

use api\components\IssuerBootstrap;
use api\components\JsonResponse;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\FormFields;
use AuthSign\Jwt\Exception\JwtException;
use common\components\ClientCredentials;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * The issuer endpoints. Each action maps the HTTP request onto the AuthSign core
 * (TokenEndpoint / Issuer) exactly as the legacy issuer does; no security decision
 * is made here.
 *
 *   POST /oauth/token                          client_credentials grant
 *   POST /oauth/introspect                     RFC 7662 (caller authenticates as a client)
 *   GET  /.well-known/jwks.json
 *   GET  /.well-known/oauth-authorization-server
 *   GET  /oauth/revocations                    internal network only (restrict at the LB,
 *                                              and/or AUTH_INTERNAL_CIDRS: 404 to anyone else)
 */
final class OauthController extends Controller
{
    public $enableCsrfValidation = false;

    public function beforeAction($action)
    {
        return IssuerBootstrap::run() && parent::beforeAction($action);
    }

    public function actionToken(): Response
    {
        return $this->handle(function (): array {
            [$clientId, $clientSecret] = ClientCredentials::resolve($_SERVER, $_POST);

            return $this->authsign()->tokenEndpoint()->token($this->authsign()->clientIp(), $clientId, $clientSecret, FormFields::normalise($_POST));
        });
    }

    public function actionIntrospect(): Response
    {
        return $this->handle(function (): array {
            [$callerId, $callerSecret] = ClientCredentials::resolve($_SERVER, $_POST);

            return $this->authsign()->tokenEndpoint()->introspect($this->authsign()->clientIp(), $callerId, $callerSecret, FormFields::value($_POST['token'] ?? ''));
        });
    }

    public function actionJwks(): Response
    {
        return $this->handle(function (): array {
            return $this->authsign()->issuer()->jwks();
        });
    }

    public function actionMetadata(): Response
    {
        return $this->handle(function (): array {
            return $this->authsign()->issuer()->metadata();
        });
    }

    public function actionRevocations(): Response
    {
        if (!$this->authsign()->isInternalCaller()) {
            return JsonResponse::notFound(Yii::$app->getResponse());
        }

        return $this->handle(function (): array {
            return $this->authsign()->issuer()->revocations();
        });
    }

    /** The error mapping of the legacy issuer's try/catch. */
    private function handle(callable $fn): Response
    {
        $response = Yii::$app->getResponse();
        try {
            return JsonResponse::send($response, 200, $fn());
        } catch (OAuthException $e) {
            $headers = [];
            if ($e->error() === 'invalid_client') {
                $headers['WWW-Authenticate'] = 'Basic realm="authsign"';
            }
            if ($e->status() === 429) {
                $headers['Retry-After'] = (string) $this->authsign()->tokenEndpoint()->retryAfter();
            }

            return JsonResponse::send($response, $e->status(), $e->toArray(), $headers);
        } catch (\Throwable $e) {
            // Operators need e.g. "signing key is retired" (our own JwtException message);
            // anything else is logged by class only (messages/traces may hold DB detail).
            error_log('AuthSign issuer: ' . get_class($e) . ($e instanceof JwtException ? ': ' . $e->getMessage() : ''));

            return JsonResponse::serverError($response);
        }
    }

    private function authsign(): \common\components\AuthSign
    {
        return Yii::$app->get('authsign');
    }
}
