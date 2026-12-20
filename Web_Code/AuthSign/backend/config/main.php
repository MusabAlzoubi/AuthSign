<?php

/**
 * backend — the AuthSign admin dashboard. Serve backend/web on an INTERNAL-ONLY
 * vhost / port (never through the public load balancer).
 */

use common\components\Env;

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php'
);

$base = Env::adminBase();
$idle = max(60, Env::int('AUTH_ADMIN_IDLE', 900));
$sessionCommon = [
    'name' => 'authsign_admin',
    'useStrictMode' => true,          // reject planted/unknown session ids (QA-AS-11)
    'timeout' => $idle + 60,          // store TTL; SessionPolicy enforces idle/absolute itself
    'cookieParams' => [
        'lifetime' => 0,
        'path' => $base === '' ? '/' : $base,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => false,            // decided per request in backend\components\LanguageSelector
    ],
];

$runtime = Env::get('AUTH_BACKEND_RUNTIME', dirname(__DIR__) . '/runtime');
$sessionDir = $runtime . '/sessions';
if (!Env::redisEnabled() && !is_dir($sessionDir)) {
    @mkdir($sessionDir, 0700, true); // node-local file sessions (single node only)
}

$id = '[^/]+';

return [
    'id' => 'authsign-backend',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'backend\controllers',
    'bootstrap' => ['log'],
    'runtimePath' => $runtime,
    'language' => 'ar',
    'on beforeRequest' => [\backend\components\LanguageSelector::class, 'beforeRequest'],
    'components' => [
        'request' => [
            'class' => \common\components\Request::class,
            // Shared by every dashboard node; required (the app refuses to start without it).
            'cookieValidationKey' => (string) Env::get('AUTH_SERVER_COOKIE_KEY', ''),
            // Routing never depends on SCRIPT_NAME (differs between Apache, nginx+FPM, php -S).
            'scriptUrl' => '/index.php',
            'baseUrl' => $base,
            'stripPrefix' => $base,
            'csrfParam' => '_csrf-backend',
            'enableCsrfValidation' => true,
            'enableCsrfCookie' => false,   // CSRF token lives in the (server-side) session
            'parsers' => [],
            'trustedHosts' => Env::trustedHosts(),
            'ipHeaders' => ['X-Forwarded-For'],
        ],
        'response' => [
            'class' => \common\components\Response::class,
        ],
        'session' => Env::redisEnabled()
            ? array_merge($sessionCommon, [
                // Shared by every dashboard node (multi-server).
                'class' => \yii\redis\Session::class,
                'redis' => 'redis',
                'keyPrefix' => Env::get('AUTH_REDIS_PREFIX', 'authsign:') . 'sess:',
            ])
            : array_merge($sessionCommon, [
                'class' => \yii\web\Session::class,
                'savePath' => $sessionDir,
            ]),
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => true,
            'normalizer' => false,
            'cache' => false,
            'rules' => [
                'GET login' => 'auth/login',
                'POST login' => 'auth/login',
                'POST logout' => 'auth/logout',
                'GET lang/<code:ar|en>' => 'auth/lang',
                'GET ' => 'dashboard/index',
                'GET clients' => 'clients/index',
                'GET clients/new' => 'clients/new',
                'POST clients' => 'clients/create',
                "GET clients/<id:{$id}>" => 'clients/view',
                "POST clients/<id:{$id}>" => 'clients/update',
                "POST clients/<id:{$id}>/<op:enable|disable|revoke|clear-revocation|delete>" => 'clients/op',
                "POST clients/<id:{$id}>/rotate-secret" => 'clients/rotate',
                "POST clients/<id:{$id}>/secrets/<sid:{$id}>/delete" => 'clients/delete-secret',
                'GET keys' => 'keys/index',
                'POST keys/generate' => 'keys/generate',
                "POST keys/<kid:{$id}>/<op:activate|retire|delete>" => 'keys/op',
                'GET scopes' => 'scopes/index',
                'GET scopes/import' => 'scopes/import-form',
                'POST scopes/import' => 'scopes/import',
                'GET scopes/overrides' => 'scopes/overrides',
                'POST scopes/overrides' => 'scopes/override-set',
                'POST scopes/overrides/delete' => 'scopes/override-delete',
                'POST scopes/overrides/accept' => 'scopes/override-accept',
                'GET audit' => 'audit/index',
                'GET tokens' => 'tokens/index',
                'GET tokens/export' => 'tokens/export',
                'GET tokens/<jti:[A-Za-z0-9_-]{1,64}>' => 'tokens/view',
                'POST tokens/<jti:[A-Za-z0-9_-]{1,64}>/revoke' => 'tokens/revoke',
                'GET failures' => 'failures/index',
                'GET denials' => 'denials/index',
                'GET admins' => 'admins/index',
                'POST admins' => 'admins/create',
                'POST admins/<op:role|enable|disable|reset-password|unlock>' => 'admins/op',
                'GET reveal/<rid:[a-f0-9]{32}>' => 'reveal/view',
            ],
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'i18n' => [
            'translations' => [
                'admin*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@backend/messages',
                    'sourceLanguage' => 'en',
                ],
            ],
        ],
    ],
    'params' => $params,
];
