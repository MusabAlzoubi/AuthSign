<?php

declare(strict_types=1);

namespace api\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * Limits of the core TokenEndpoint as wired by the api app: per IP, failure-only
 * per client id, issued-per-client; trusted proxies; shared Redis counters across
 * two nodes; Redis down → degraded to per-node counters, never open.
 */
final class RateLimitTest extends TestCase
{
    private static string $secret;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        self::$secret = TestEnv::seedClient('victim-app');
    }

    private static function server(array $env): HttpServer
    {
        return HttpServer::app('api', TestEnv::serverEnv($env + [
            'AUTH_CACHE_DIR' => TestEnv::newDir('cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('rt'),
            'AUTH_RL_WINDOW' => '3600',
        ]));
    }

    private static function token(HttpClient $http, string $secret, array $headers = []): \common\tests\_support\HttpResponse
    {
        return $http->post('/oauth/token', ['grant_type' => 'client_credentials'], $headers + ['Authorization' => 'Basic ' . base64_encode('victim-app:' . $secret)]);
    }

    public function testPerIpLimitAnswers429WithRetryAfter(): void
    {
        $server = self::server(['AUTH_RL_IP' => '5']);
        $http = new HttpClient($server->base);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(200, self::token($http, self::$secret)->status);
        }
        $r = self::token($http, self::$secret);
        $this->assertSame(429, $r->status);
        $this->assertSame(['error' => 'temporarily_unavailable', 'error_description' => 'Too many requests; slow down.'], $r->json());
        $retry = (int) $r->header('Retry-After');
        $this->assertTrue($retry >= 1 && $retry <= 3600, 'Retry-After within the window');
        $this->assertSame('no-store', $r->header('Cache-Control'));
        $this->assertMatchesRegularExpression('/"event":"rate_limited","at":"[^"]+","limit":"ip"/', $server->logContents());
    }

    public function testFailureOnlyClientLimitNeverBlocksTheCorrectSecret(): void
    {
        $server = self::server(['AUTH_RL_CLIENT_FAIL' => '3']);
        $http = new HttpClient($server->base);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(401, self::token($http, 'guess-' . $i)->status);
        }
        // Case variants share the bucket (SEC-12).
        $r = $http->post('/oauth/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Basic ' . base64_encode('Victim-App :nope')]);
        $this->assertSame(429, $r->status);
        $this->assertSame(429, self::token($http, 'guess-x')->status);
        $this->assertSame(200, self::token($http, self::$secret)->status, 'a correct secret is never blocked by failures');
    }

    public function testIssuedTokensPerClientAreCapped(): void
    {
        $server = self::server(['AUTH_RL_CLIENT' => '2']);
        $http = new HttpClient($server->base);
        $this->assertSame(200, self::token($http, self::$secret)->status);
        $this->assertSame(200, self::token($http, self::$secret)->status);
        $this->assertSame(429, self::token($http, self::$secret)->status);
    }

    public function testForwardedForIsTrustedOnlyFromConfiguredProxies(): void
    {
        $untrusted = self::server(['AUTH_RL_IP' => '2']);
        $http = new HttpClient($untrusted->base);
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $i => $ip) {
            $r = self::token($http, self::$secret, ['X-Forwarded-For' => $ip]);
            $this->assertSame($i < 2 ? 200 : 429, $r->status, 'spoofed X-Forwarded-For is ignored');
        }

        $trusted = self::server(['AUTH_RL_IP' => '2', 'AUTH_TRUSTED_PROXIES' => '127.0.0.1/32']);
        $http = new HttpClient($trusted->base);
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.1', '10.0.0.1'] as $i => $ip) {
            $r = self::token($http, self::$secret, ['X-Forwarded-For' => '203.0.113.9, ' . $ip]);
            $this->assertSame($i < 4 ? 200 : 429, $r->status, "request {$i} from {$ip} (rightmost untrusted hop)");
        }
        $this->assertStringContainsString('"ip":"10.0.0.3"', $trusted->logContents());
    }

    public function testRedisCountersAreSharedAcrossTwoNodes(): void
    {
        if (TestEnv::redisHost() === null) {
            $this->markTestSkipped('AUTH_TEST_REDIS_HOST not set');
        }
        $prefix = 'authsign-test-' . bin2hex(random_bytes(4)) . ':';
        $env = TestEnv::redisEnv($prefix) + ['AUTH_RL_IP' => '6'];
        $nodeA = self::server($env);
        $nodeB = self::server($env);
        $a = new HttpClient($nodeA->base);
        $b = new HttpClient($nodeB->base);
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = self::token($i % 2 === 0 ? $a : $b, self::$secret)->status;
        }
        $this->assertSame([200, 200, 200, 200, 200, 200, 429, 429, 429, 429], $codes, 'one limit for the cluster, not one per node');
    }

    public function testRedisDownDegradesToPerNodeLimitsNeverOpen(): void
    {
        // A port nothing listens on: every Redis call fails at once.
        $server = self::server(['AUTH_REDIS_HOST' => '127.0.0.1', 'AUTH_REDIS_PORT' => '1', 'AUTH_RL_IP' => '3']);
        $http = new HttpClient($server->base);
        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = self::token($http, self::$secret)->status;
        }
        $this->assertSame([200, 200, 200, 429], $codes, 'tokens still issued; limits still enforced locally');
        $this->assertSame(1, substr_count($server->logContents(), 'counter_store_degraded'), 'outage logged once per retry period');
    }
}
