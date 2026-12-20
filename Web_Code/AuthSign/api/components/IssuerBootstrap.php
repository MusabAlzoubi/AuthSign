<?php

declare(strict_types=1);

namespace api\components;

use Yii;

/**
 * Build the issuer and its rate limiters before routing, like the legacy issuer
 * does on every request (so a broken configuration answers 500 on every path,
 * unknown paths included), with the same log lines.
 */
final class IssuerBootstrap
{
    /** @return bool false when the response has been set to the 500 error */
    public static function run(): bool
    {
        $authsign = Yii::$app->get('authsign');
        try {
            $authsign->issuer();
        } catch (\Throwable $e) {
            // Our own messages only: never the PDO message, a trace, or a config value (AS-22).
            error_log('AuthSign issuer: startup failed: ' . ($e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage() : get_class($e)));
            JsonResponse::serverError(Yii::$app->getResponse());

            return false;
        }
        try {
            $authsign->tokenEndpoint();
        } catch (\RuntimeException $e) {
            error_log('AuthSign issuer: ' . $e->getMessage());
            JsonResponse::serverError(Yii::$app->getResponse());

            return false;
        }

        return true;
    }
}
