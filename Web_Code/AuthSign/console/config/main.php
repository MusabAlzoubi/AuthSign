<?php

/** console — migrations and operator commands (./yii help). */

use common\components\Env;

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php'
);

return [
    'id' => 'authsign-console',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'controllerNamespace' => 'console\controllers',
    'runtimePath' => Env::get('AUTH_CONSOLE_RUNTIME', dirname(__DIR__) . '/runtime'),
    'controllerMap' => [
        'migrate' => [
            'class' => \yii\console\controllers\MigrateController::class,
            'migrationPath' => '@console/migrations',
            // Own history table, so a database shared with another Yii app is not confused.
            'migrationTable' => '{{%authsign_migration}}',
            'templateFile' => '@yii/views/migration.php',
        ],
    ],
    'params' => $params,
];
