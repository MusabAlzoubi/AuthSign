<?php

/**
 * PHPUnit bootstrap for every app's tests (Web_Code/AuthSign/phpunit.xml.dist).
 *
 * Needs a MySQL test database (it is wiped!) and optionally Redis, from the real
 * environment or Web_Code/AuthSign/.env:
 *   AUTH_TEST_DB_DSN, AUTH_TEST_DB_USER, AUTH_TEST_DB_PASSWORD
 *   AUTH_TEST_REDIS_HOST [, AUTH_TEST_REDIS_PORT]   (Redis-backed tests are skipped without it)
 * Web_Code/AuthSign/tests/run-docker.sh provides both and runs the suites on PHP 7.4 and 8.4.
 */

ini_set('zend.exception_ignore_args', '1');
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'test');

require __DIR__ . '/../../vendor/autoload.php';
// Web_Code/AuthSign/.env may hold the AUTH_TEST_* settings. The servers and commands
// under test never read it: TestEnv::serverEnv() gives them AUTH_ENV_FILE=none.
require __DIR__ . '/../config/env.php';
require __DIR__ . '/../../vendor/yiisoft/yii2/Yii.php';
require __DIR__ . '/../config/bootstrap.php';

foreach (['/../../yii', '/../../api/web/index.php', '/../../backend/web/index.php', '/../config/main-local.php'] as $generated) {
    if (!is_file(__DIR__ . $generated)) {
        fwrite(STDERR, "Run ./init --env=Development --overwrite=All first (missing {$generated}).\n");
        exit(2);
    }
}

// Bring the test database to the current schema (through the real console command).
if ((string) \common\components\Env::raw('AUTH_TEST_DB_DSN') !== '') {
    \common\tests\_support\Console::migrate();
}

// Servers stopped by their destructor cannot fail a test: fail the run instead.
register_shutdown_function(static function (): void {
    if (\common\tests\_support\HttpServer::$problems !== []) {
        fwrite(STDERR, "\nFAILED: servers under test logged PHP errors:\n  " . implode("\n  ", array_unique(\common\tests\_support\HttpServer::$problems)) . "\n");
        exit(1);
    }
});
