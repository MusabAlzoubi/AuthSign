<?php

/**
 * api — the OAuth2 issuer (machine clients). Its web root (api/web) is the ONLY
 * one to expose through the public load balancer. The HTTP contract is identical
 * to the legacy issuer (pinned by the golden fixtures in api/tests/contract/_data).
 */

use common\components\Env;

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php'
);

return [
    'id' => 'authsign-api',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'api\controllers',
    'bootstrap' => ['log'],
    'runtimePath' => Env::get('AUTH_API_RUNTIME', dirname(__DIR__) . '/runtime'),
    'components' => [
        'request' => [
            'class' => \common\components\Request::class,
            // Routing never depends on SCRIPT_NAME (differs between Apache, nginx+FPM, php -S).
            'scriptUrl' => '/index.php',
            'baseUrl' => '',
            // Machine clients: no cookies, no sessions, no CSRF (they authenticate per request).
            'enableCookieValidation' => false,
            'enableCsrfValidation' => false,
            'enableCsrfCookie' => false,
            'parsers' => [],
            'trustedHosts' => Env::trustedHosts(),
            'ipHeaders' => ['X-Forwarded-For'],
        ],
        'response' => [
            'class' => \common\components\Response::class,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => true, // no default controller/action routes, no ?r=
            'normalizer' => false,
            'cache' => false,         // the path is already normalised like the legacy issuer
            'rules' => [
                'POST oauth/token' => 'oauth/token',
                'POST oauth/introspect' => 'oauth/introspect',
                'GET .well-known/jwks.json' => 'oauth/jwks',
                'GET .well-known/oauth-authorization-server' => 'oauth/metadata',
                'GET oauth/revocations' => 'oauth/revocations',
                'POST guard/events' => 'guard/events',
            ],
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
    ],
    'params' => $params,
];
