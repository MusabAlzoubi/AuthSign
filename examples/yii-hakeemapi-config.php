<?php
/**
 * Example: protecting Hakeem API with AuthSign, in a base controller's behaviors().
 * Replaces the per-request HTTP call to the old auth server.
 */
return [
    'clientAuth' => [
        'class'          => \AuthSign\Yii\ClientTokenFilter::class,
        'issuer'         => 'https://auth.hakeem.internal',
        'audience'       => 'hakeem-api',
        'jwksUrl'        => 'https://auth.hakeem.internal/.well-known/jwks.json',
        'revocationsUrl' => 'https://auth.hakeem.internal/oauth/revocations',
        'public'         => ['site/*', 'base/base/error', 'genericauth/*'],
        // Accept the old header names while projects migrate, then remove:
        'legacyHeaders'  => ['webauthorization', 'web_authorization'],
        // Per-action scope overrides, when the verb rule is not enough:
        'scopeOverrides' => [
            // 'administrative/get-list-of-scope' => 'administrative:read',
        ],
        'cache'          => 'cache',
        // off | report | enforce  — start in 'report' during migration.
        'mode'           => getenv('AUTH_MODE') ?: 'enforce',
    ],
];
