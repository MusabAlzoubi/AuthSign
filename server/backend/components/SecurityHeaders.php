<?php

declare(strict_types=1);

namespace backend\components;

use yii\web\Response;

/**
 * Headers on every dashboard response (pages, redirects and error pages). The CSP
 * allows same-origin stylesheet and script files only: no inline script or style,
 * no framing, forms post back to this origin only.
 */
final class SecurityHeaders
{
    public const CSP = "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; "
        . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'";

    public static function apply(Response $response): void
    {
        $h = $response->getHeaders();
        $h->set('X-Frame-Options', 'DENY');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'same-origin');
        $h->set('Cache-Control', 'no-store');
        $h->set('Pragma', 'no-cache');
        $h->set('Content-Security-Policy', self::CSP);
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }
}
