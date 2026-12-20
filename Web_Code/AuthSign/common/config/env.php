<?php

/**
 * Loads Web_Code/AuthSign/.env, if there is one. Required by every entry point
 * (api/web/index.php, backend/web/index.php, ./yii, the tests bootstrap) right after
 * vendor/autoload.php, before anything reads configuration.
 *
 * - Values go to $_ENV only: never putenv() and never $_SERVER, so they cannot leak
 *   through $_SERVER dumps or into child processes.
 * - Real environment variables always win: common\components\Env reads getenv()
 *   first and falls back to $_ENV, and the loader is immutable (it never replaces a
 *   value already in $_ENV).
 * - A missing .env is fine (production may set real environment variables instead).
 * - AUTH_ENV_FILE (real environment only) points at another file; AUTH_ENV_FILE=none
 *   disables the file (the tests start servers with it, so a developer's .env cannot
 *   leak into them).
 */

$authsignEnvFile = getenv('AUTH_ENV_FILE');
if ($authsignEnvFile !== 'none') {
    $authsignEnvFile = ($authsignEnvFile === false || $authsignEnvFile === '') ? dirname(__DIR__, 2) . '/.env' : $authsignEnvFile;
    $authsignEnvRepository = \Dotenv\Repository\RepositoryBuilder::createWithNoAdapters()
        ->addAdapter(\Dotenv\Repository\Adapter\EnvConstAdapter::class)
        ->immutable()
        ->make();
    \Dotenv\Dotenv::create($authsignEnvRepository, dirname($authsignEnvFile), basename($authsignEnvFile))->safeLoad();
    unset($authsignEnvRepository);
}
unset($authsignEnvFile);
