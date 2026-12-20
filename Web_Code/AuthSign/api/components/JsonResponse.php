<?php

declare(strict_types=1);

namespace api\components;

use yii\web\Response;

/**
 * Writes an issuer response exactly like the legacy issuer: plain json_encode()
 * (escaped slashes, as before — not Yii's JSON formatter), the same Content-Type
 * spelling, and the same cache/sniffing headers on every response.
 */
final class JsonResponse
{
    /**
     * @param array<string,mixed>  $data
     * @param array<string,string> $headers extra headers (WWW-Authenticate, Retry-After)
     */
    public static function send(Response $response, int $status, array $data, array $headers = []): Response
    {
        $response->format = Response::FORMAT_RAW;
        $response->statusCode = $status;
        $h = $response->getHeaders();
        $h->set('Content-Type', 'application/json; charset=utf-8');
        $h->set('Cache-Control', 'no-store');
        $h->set('Pragma', 'no-cache');
        $h->set('X-Content-Type-Options', 'nosniff');
        foreach ($headers as $name => $value) {
            $h->set($name, $value);
        }
        $response->content = (string) json_encode($data);

        return $response;
    }

    /** The unknown-endpoint body (also for an internal endpoint asked from outside AUTH_INTERNAL_CIDRS). */
    public static function notFound(Response $response): Response
    {
        return self::send($response, 404, ['error' => 'not_found', 'error_description' => 'Unknown endpoint.']);
    }

    /** The generic 500 body: no internal detail, nothing secret. */
    public static function serverError(Response $response): Response
    {
        return self::send($response, 500, ['error' => 'server_error', 'error_description' => 'Internal error.']);
    }
}
