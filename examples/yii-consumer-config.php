<?php
/**
 * Example: wiring AuthSign into a consumer project (a portal / My Hakeem).
 * Drop the component into common/config/main.php, then send the token on each call.
 */
return [
    'components' => [
        'authSign' => [
            'class'        => \AuthSign\Yii\AuthClient::class,
            'tokenUrl'     => getenv('AUTH_TOKEN_URL'),      // https://auth.hakeem.internal/oauth/token
            'clientId'     => getenv('AUTH_CLIENT_ID'),
            'clientSecret' => getenv('AUTH_CLIENT_SECRET'),  // from env, never in git
            'scope'        => 'hakeemi:read hakeemi:write certificate:read',
            'cache'        => 'cache',   // FileCache / ApcuCache / RedisCache
            'mutex'        => 'mutex',   // optional: single-flight refresh across workers
            'refreshSkew'  => 60,
            'timeout'      => 3,
        ],
    ],
];

/*
 * In your API client (replacing TokenManagement), add one header:
 *
 *   $headers['X-Client-Token'] = 'Bearer ' . Yii::$app->authSign->token();
 *
 * On a 401 invalid_token from the API, drop the cached token and retry once:
 *
 *   Yii::$app->authSign->forget();
 */
