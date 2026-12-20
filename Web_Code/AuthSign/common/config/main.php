<?php

/**
 * Shared by api, backend and console. Every value comes from the environment
 * (real variables, or Web_Code/AuthSign/.env; see .env.example): nothing secret is
 * written into a config file.
 */

use common\components\Env;

$config = [
    'vendorPath' => dirname(dirname(__DIR__)) . '/vendor',
    'sourceLanguage' => 'en',
    'components' => [
        // Used by the console migrations. The api/backend apps open their own PDO through
        // the authsign component with the same AUTH_DB_* variables.
        'db' => [
            'class' => \yii\db\Connection::class,
            'dsn' => (string) Env::get('AUTH_DB_DSN', ''),
            'username' => (string) Env::get('AUTH_DB_USER', ''),
            'password' => (string) Env::get('AUTH_DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'attributes' => [PDO::ATTR_EMULATE_PREPARES => false],
        ],
        // AuthSign core wiring: Issuer, TokenEndpoint, rate limiters, admin store/service.
        'authsign' => [
            'class' => \common\components\AuthSign::class,
        ],
        'log' => [
            'traceLevel' => 0,
            'targets' => [
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                    // Never dump $_POST / $_SERVER / $_SESSION / $_COOKIE into logs: they hold
                    // client secrets, Basic credentials, admin passwords and session ids.
                    'logVars' => [],
                    // Yii's default prefix contains the session id: never write it to a log file.
                    'prefix' => static function (): string {
                        return '';
                    },
                    'except' => ['yii\web\HttpException:404', 'yii\web\HttpException:400', 'yii\web\HttpException:403'],
                ],
            ],
        ],
    ],
];

if (Env::redisEnabled()) {
    // Shared rate-limit counters (api + backend) and dashboard sessions (backend).
    $config['components']['redis'] = [
        'class' => \yii\redis\Connection::class,
        'hostname' => (string) Env::get('AUTH_REDIS_HOST'),
        'port' => Env::int('AUTH_REDIS_PORT', 6379),
        'password' => Env::get('AUTH_REDIS_PASSWORD'),
        'database' => Env::int('AUTH_REDIS_DB', 0),
        // Fail fast: a dead Redis must not stall requests (counters then degrade to per node).
        'connectionTimeout' => (float) Env::get('AUTH_REDIS_TIMEOUT', '1'),
        'dataTimeout' => (float) Env::get('AUTH_REDIS_TIMEOUT', '1'),
        'retries' => 0,
    ];
}

return $config;
