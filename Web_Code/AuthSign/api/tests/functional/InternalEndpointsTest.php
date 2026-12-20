<?php

declare(strict_types=1);

namespace api\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * AUTH_INTERNAL_CIDRS: the internal-only endpoints (GET /oauth/revocations, POST
 * /guard/events) answer 404 to callers outside those ranges, for every URL spelling
 * the issuer routes (trailing slashes, an /index.php prefix), so a load-balancer path
 * rule is not the only control. Unset (the default), nothing changes.
 */
final class InternalEndpointsTest extends TestCase
{
    private const NOT_FOUND = ['error' => 'not_found', 'error_description' => 'Unknown endpoint.'];
    private const SPELLINGS = ['/oauth/revocations', '/oauth/revocations/', '/oauth/revocations//', '/index.php/oauth/revocations', '/a/b/index.php/oauth/revocations'];

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedClient('app-one');
    }

    private static function server(array $env): HttpServer
    {
        return HttpServer::app('api', TestEnv::serverEnv($env + [
            'AUTH_CACHE_DIR' => TestEnv::newDir('cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('rt'),
        ]));
    }

    public function testOutsideTheInternalRangesEveryInternalEndpointIs404(): void
    {
        $server = self::server(['AUTH_INTERNAL_CIDRS' => '192.0.2.0/24']);
        try {
            $http = new HttpClient($server->base);
            foreach (self::SPELLINGS as $p) {
                $r = $http->get($p);
                $this->assertSame(404, $r->status, $p);
                $this->assertSame(self::NOT_FOUND, $r->json(), $p);
            }
            $r = $http->request('POST', '/x/index.php/guard/events/', '{"events":[]}', ['Content-Type' => 'application/json']);
            $this->assertSame(404, $r->status);
            $this->assertSame(self::NOT_FOUND, $r->json());
            // The public endpoints are not affected.
            $this->assertSame(200, $http->get('/.well-known/jwks.json')->status);
        } finally {
            $server->stop();
        }
    }

    public function testInsideTheRangesDirectlyOrThroughATrustedProxy(): void
    {
        $server = self::server(['AUTH_INTERNAL_CIDRS' => '127.0.0.0/8']);
        try {
            $http = new HttpClient($server->base);
            foreach (self::SPELLINGS as $p) {
                $this->assertSame(200, $http->get($p)->status, $p);
            }
            $this->assertSame(401, $http->request('POST', '/guard/events', '{}', ['Content-Type' => 'application/json'])->status, 'then the reporting token decides');
        } finally {
            $server->stop();
        }

        // Behind the load balancer the caller's IP comes from X-Forwarded-For (trusted proxy only).
        $server = self::server(['AUTH_INTERNAL_CIDRS' => '10.0.0.0/8', 'AUTH_TRUSTED_PROXIES' => '127.0.0.1']);
        try {
            $http = new HttpClient($server->base);
            $this->assertSame(200, $http->get('/oauth/revocations', ['X-Forwarded-For' => '10.1.2.3'])->status);
            $this->assertSame(404, $http->get('/oauth/revocations', ['X-Forwarded-For' => '203.0.113.9'])->status);
            $this->assertSame(404, $http->get('/oauth/revocations', ['X-Forwarded-For' => '10.1.2.3, 203.0.113.9'])->status, 'a spoofed left hop does not help');
            $this->assertSame(404, $http->get('/oauth/revocations')->status, 'the proxy itself is not internal here');
        } finally {
            $server->stop();
        }
    }
}
