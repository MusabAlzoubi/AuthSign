<?php

declare(strict_types=1);

namespace api\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * A broken configuration answers a generic 500 and never shows a config value
 * — also with the most careless php.ini (display_errors on, exception
 * arguments kept in traces). Ported from the legacy front controller's tests.
 */
final class StartupErrorsTest extends TestCase
{
    private const GENERIC = '{"error":"server_error","error_description":"Internal error."}';

    /** php.ini as careless as it gets: errors shown, call arguments kept in traces. */
    private const CARELESS_INI = ['display_errors' => '1', 'zend.exception_ignore_args' => '0'];

    /** @param array<string,string> $env @return array{0:array<int,\common\tests\_support\HttpResponse>,1:string} */
    private static function hit(array $env): array
    {
        $server = HttpServer::app('api', $env + [
            'PATH' => (string) getenv('PATH'),
            'XDEBUG_MODE' => 'off',
            'AUTH_CACHE_DIR' => TestEnv::newDir('cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('rt'),
        ], self::CARELESS_INI);
        $http = new HttpClient($server->base);
        $responses = [
            $http->request('GET', '/.well-known/jwks.json', null, [], false),
            $http->request('POST', '/oauth/token', 'grant_type=client_credentials', ['Content-Type' => 'application/x-www-form-urlencoded', 'Authorization' => 'Basic ' . base64_encode('app:secret')], false),
            $http->request('GET', '/nope', null, [], false),
        ];
        $server->stop();

        return [$responses, $server->logContents()];
    }

    public function testDatabaseErrorNeverExposesTheDsnUserOrPassword(): void
    {
        $marker = 'pw-' . bin2hex(random_bytes(6));
        [$responses, $log] = self::hit(TestEnv::serverEnv([
            'AUTH_DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=probe_db_name',
            'AUTH_DB_USER' => 'probe_user_name',
            'AUTH_DB_PASSWORD' => $marker,
        ]));
        foreach ($responses as $r) {
            $this->assertSame(500, $r->status);
            $this->assertSame(self::GENERIC, $r->body);
            foreach ([$marker, 'probe_db_name', 'probe_user_name', 'Stack trace', 'SQLSTATE', 'PRIVATE KEY'] as $leak) {
                $this->assertStringNotContainsString($leak, $r->body, "response shows {$leak}");
            }
        }
        foreach ([$marker, 'probe_db_name', 'probe_user_name', 'PRIVATE KEY'] as $leak) {
            $this->assertStringNotContainsString($leak, $log, "log shows {$leak}");
        }
        $this->assertStringContainsString('AuthSign issuer: startup failed: Database connection failed.', $log);
    }

    public function testMissingConfigAnswersAGenericErrorAndNamesItInTheLogOnly(): void
    {
        // Only what the app needs to boot at all; the issuer settings are missing.
        // AUTH_ENV_FILE=none: a developer's local .env must not fill the missing settings in.
        [$responses, $log] = self::hit(['AUTH_SERVER_COOKIE_KEY' => 'test-cookie-key-' . str_repeat('x', 32), 'AUTH_ENV_FILE' => 'none']);
        foreach ($responses as $r) {
            $this->assertSame(500, $r->status);
            $this->assertSame(self::GENERIC, $r->body);
            $this->assertStringNotContainsString('AUTH_', $r->body, 'config name not in the body');
        }
        $this->assertStringContainsString('Missing config: AUTH_DB_DSN', $log, 'the operator sees which setting is missing');
    }
}
