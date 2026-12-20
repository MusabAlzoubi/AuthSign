<?php

declare(strict_types=1);

namespace api\tests\functional;

use AuthSign\Client\Http\CurlHttpClient;
use AuthSign\Client\TokenProvider;
use AuthSign\Guard\DenyReporter;
use AuthSign\Guard\GuardResult;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/** POST /guard/events over real HTTP: auth, scope, validation, limits, what is stored. */
final class GuardEventsTest extends TestCase
{
    private static HttpServer $server;
    private static HttpClient $http;
    private static string $gwSecret;
    private static string $plainSecret;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        self::$gwSecret = TestEnv::seedClient('gateway', [DenyReporter::SCOPE]);
        self::$plainSecret = TestEnv::seedClient('plain-app', ['orders:read']);
        self::$server = HttpServer::app('api', TestEnv::serverEnv([
            'AUTH_CACHE_DIR' => TestEnv::newDir('cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('rt'),
            'AUTH_GUARD_EVENTS_RL' => '8',
        ]));
        self::$http = new HttpClient(self::$server->base);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    private static function token(string $id, string $secret, string $scope = ''): string
    {
        $r = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials'] + ($scope !== '' ? ['scope' => $scope] : []), ['Authorization' => 'Basic ' . base64_encode($id . ':' . $secret)]);

        return (string) $r->json()['access_token'];
    }

    private static function send(?string $token, $body, string $type = 'application/json')
    {
        $headers = ['Content-Type' => $type];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return self::$http->request('POST', '/guard/events', is_string($body) ? $body : json_encode($body), $headers);
    }

    private static function event(array $over = []): array
    {
        return array_merge(['at' => time() - 3, 'client_id' => 'caller-app', 'reason' => 'insufficient_scope', 'route' => 'orders/item/update', 'method' => 'POST', 'required_scope' => 'orders:write', 'ip' => '10.0.0.7', 'jti' => 'abc_DEF-123'], $over);
    }

    private static function rows(): array
    {
        return TestEnv::pdo()->query('SELECT * FROM guard_denials ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testAuthAndScopeAreRequired(): void
    {
        TestEnv::pdo()->exec('DELETE FROM guard_denials');
        $body = ['events' => [self::event()]];
        $r = self::send(null, $body);
        $this->assertSame(401, $r->status);
        $this->assertSame('Bearer error="invalid_token"', $r->header('WWW-Authenticate'));
        $this->assertSame(401, self::send('not.a.token', $body)->status);
        $plain = self::send(self::token('plain-app', self::$plainSecret), $body);
        $this->assertSame(403, $plain->status);
        $this->assertStringContainsString('insufficient_scope', (string) $plain->header('WWW-Authenticate'));
        $this->assertSame([], self::rows());
        // The refused attempts are on the Failures page (audit_log), without the token.
        $audit = TestEnv::pdo()->query("SELECT client_id, reason FROM audit_log WHERE event = 'guard_events_denied' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([
            ['client_id' => null, 'reason' => 'invalid_token:missing_token'],
            ['client_id' => null, 'reason' => 'invalid_token:token_invalid'],
            ['client_id' => 'plain-app', 'reason' => 'insufficient_scope:scope_missing'],
        ], $audit);
        // The GET verb is not routed.
        $this->assertSame(404, self::$http->get('/guard/events')->status);
    }

    public function testAcceptedBatchStoresOnlyTheListedFields(): void
    {
        TestEnv::pdo()->exec('DELETE FROM guard_denials');
        $tok = self::token('gateway', self::$gwSecret);
        $r = self::send($tok, ['api' => 'example-api', 'api_version' => 'v2', 'dropped' => 3, 'events' => [self::event(), self::event(['client_id' => null, 'jti' => null, 'reason' => 'missing_token', 'required_scope' => null])]]);
        $this->assertSame(202, $r->status, $r->body);
        $this->assertSame(['accepted' => 2], $r->json());
        $rows = self::rows();
        $this->assertCount(2, $rows);
        $this->assertSame(['id', 'at', 'received_at', 'reporter', 'api', 'api_version', 'client_id', 'reason', 'route', 'method', 'required_scope', 'ip', 'jti'], array_keys($rows[0]));
        $this->assertSame('gateway', $rows[0]['reporter']);
        $this->assertSame('example-api', $rows[0]['api']);
        $this->assertSame('orders/item/update', $rows[0]['route']);
        $this->assertNull($rows[1]['client_id']);
        $this->assertStringNotContainsString($tok, json_encode($rows));
        $this->assertSame('dropped=3 api=example-api', TestEnv::pdo()->query("SELECT reason FROM audit_log WHERE event = 'guard_events_dropped'")->fetchColumn());
    }

    public function testInvalidBatchesAreRejectedWhole(): void
    {
        TestEnv::pdo()->exec('DELETE FROM guard_denials');
        $tok = self::token('gateway-v', TestEnv::seedClient('gateway-v', [DenyReporter::SCOPE]));
        foreach ([
            ['events' => [self::event(['authorization' => 'Bearer x'])]],
            ['events' => [self::event(), self::event(['route' => 'orders/item?id=1'])]],
            ['events' => array_fill(0, 101, self::event())],
            ['events' => [self::event()], 'headers' => []],
            'not json',
        ] as $i => $body) {
            $this->assertSame(400, self::send($tok, $body)->status, (string) $i);
        }
        $this->assertSame(415, self::send($tok, ['events' => [self::event()]], 'application/x-www-form-urlencoded')->status);
        $this->assertSame(413, self::send($tok, str_repeat(' ', 70000))->status);
        $this->assertSame([], self::rows());
    }

    public function testPerClientRateLimit(): void
    {
        $tok = self::token('gateway-b', TestEnv::seedClient('gateway-b', [DenyReporter::SCOPE]));
        if (time() % 60 >= 52) {
            sleep(61 - time() % 60); // stay inside one limiter window
        }
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $codes[] = self::send($tok, ['events' => [self::event()]])->status;
        }
        $this->assertSame([202, 202, 202, 202, 202, 202, 202, 202, 429, 429], $codes);
    }

    public function testTheCoreReporterTalksToTheRealEndpoint(): void
    {
        TestEnv::pdo()->exec('DELETE FROM guard_denials');
        $secret = TestEnv::seedClient('gateway-c', [DenyReporter::SCOPE]);
        $tokens = new class (self::token('gateway-c', $secret)) implements TokenProvider {
            private string $t;

            public function __construct(string $t)
            {
                $this->t = $t;
            }

            public function token(?string $scope = null): string
            {
                return $this->t;
            }

            public function forget(?string $scope = null): void
            {
            }
        };
        $reporter = new DenyReporter(new CurlHttpClient(true), self::$server->base . '/guard/events', $tokens, null, ['autoFlush' => false, 'api' => 'example-api', 'apiVersion' => 'v1']);
        $reporter->report(GuardResult::deny(401, 'invalid_request', 'x')->withReason('missing_token'), 'orders/item/view', 'GET', '10.1.1.1');
        $this->assertTrue($reporter->flush());
        $this->assertSame(['orders/item/view'], array_column(self::rows(), 'route'));

        // An issuer that does not answer: the reporter gives up quickly and says so.
        $dead = new DenyReporter(new CurlHttpClient(true), 'http://127.0.0.1:9/guard/events', $tokens, null, ['autoFlush' => false, 'timeout' => 1]);
        $dead->report(GuardResult::deny(401, 'invalid_request', 'x')->withReason('missing_token'), 'orders/item/view', 'GET', null);
        $t = microtime(true);
        $this->assertFalse($dead->flush());
        $this->assertLessThan(2.0, microtime(true) - $t);
        $this->assertSame(1, $dead->dropped());
    }
}
