<?php

declare(strict_types=1);

namespace api\tests\functional;

use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\TokenVerifier;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Every issuer endpoint and error path, over real HTTP (api/web under php -S). */
final class OauthEndpointsTest extends TestCase
{
    private static HttpServer $server;
    private static HttpClient $http;
    private static string $secret;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        self::$secret = TestEnv::seedClient('app-one', ['hakeemi:read', 'hakeemi:write', 'certificate:read']);
        $off = TestEnv::seedClient('app-off');
        TestEnv::service()->setEnabled('app-off', false, 'test');
        unset($off);
        self::$server = HttpServer::app('api', TestEnv::serverEnv([
            'AUTH_CACHE_DIR' => TestEnv::newDir('cache'),
            'AUTH_API_RUNTIME' => TestEnv::newDir('rt'),
        ]));
        self::$http = new HttpClient(self::$server->base);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    private static function basic(string $id, string $secret): array
    {
        return ['Authorization' => 'Basic ' . base64_encode($id . ':' . $secret)];
    }

    private function assertIssuerHeaders($r): void
    {
        $this->assertSame('application/json; charset=utf-8', $r->header('Content-Type'));
        $this->assertSame('no-store', $r->header('Cache-Control'));
        $this->assertSame('no-cache', $r->header('Pragma'));
        $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        $this->assertSame([], $r->all('Set-Cookie'), 'the api never sets cookies (no session)');
    }

    public function testTokenWithBasicAuthVerifiesAgainstPublishedJwks(): void
    {
        $r = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials'], self::basic('app-one', self::$secret));
        $this->assertSame(200, $r->status, $r->body);
        $this->assertIssuerHeaders($r);
        $body = $r->json();
        $this->assertSame('Bearer', $body['token_type']);
        $this->assertSame(600, $body['expires_in']);
        $this->assertSame('certificate:read hakeemi:read hakeemi:write', $body['scope']);

        $jwks = self::$http->get('/.well-known/jwks.json');
        $this->assertSame(200, $jwks->status);
        $this->assertIssuerHeaders($jwks);
        $claims = (new TokenVerifier(Jwks::fromJson($jwks->body), 'https://auth.test.invalid', 'hakeem-api'))->verify($body['access_token']);
        $this->assertSame('app-one', $claims->clientId());
    }

    public function testTokenWithClientSecretPostAndScopeNarrowing(): void
    {
        $r = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => 'app-one', 'client_secret' => self::$secret, 'scope' => 'hakeemi:read nope:write']);
        $this->assertSame(200, $r->status, $r->body);
        $this->assertSame('hakeemi:read', $r->json()['scope']);
    }

    public function testErrorsMatchRfc6749(): void
    {
        $cases = [
            [['grant_type' => 'password'], self::basic('app-one', self::$secret), 400, 'unsupported_grant_type'],
            [['grant_type' => 'client_credentials', 'scope' => 'other:read'], self::basic('app-one', self::$secret), 400, 'invalid_scope'],
            [['grant_type' => 'client_credentials'], [], 401, 'invalid_client'],
            [['grant_type' => 'client_credentials'], self::basic('app-one', 'wrong'), 401, 'invalid_client'],
            [['grant_type' => 'client_credentials'], self::basic('app-off', 'anything'), 401, 'invalid_client'],
            [['grant_type' => 'client_credentials'], ['Authorization' => 'Basic !!!notbase64'], 401, 'invalid_client'],
        ];
        foreach ($cases as $i => [$form, $headers, $status, $error]) {
            $r = self::$http->post('/oauth/token', $form, $headers);
            $this->assertSame($status, $r->status, "case {$i}: {$r->body}");
            $this->assertSame($error, $r->json()['error'], "case {$i}");
            $this->assertIssuerHeaders($r);
            $this->assertSame($error === 'invalid_client' ? 'Basic realm="authsign"' : null, $r->header('WWW-Authenticate'), "case {$i}");
            if ($error === 'invalid_client') {
                $this->assertContains('WWW-Authenticate', array_column($r->headers, 0), 'header name case kept');
            }
        }
    }

    public function testUnknownPathsWrongMethodsAndOverridesAre404Json(): void
    {
        $notFound = ['error' => 'not_found', 'error_description' => 'Unknown endpoint.'];
        foreach ([['GET', '/oauth/token'], ['PUT', '/oauth/token'], ['GET', '/'], ['GET', '/nope'], ['GET', '/oauth/%74oken'],
                  ['GET', '/?r=oauth/jwks'], ['GET', '/oauth/oauth/jwks'], ['GET', '/site/error'], ['POST', '/.well-known/jwks.json'],
                  ['GET', '/index.php'], ['DELETE', '/oauth/revocations']] as [$m, $p]) {
            $r = self::$http->request($m, $p, $m === 'POST' ? 'x=1' : null);
            $this->assertSame(404, $r->status, "{$m} {$p}");
            $this->assertSame($notFound, $r->json(), "{$m} {$p}");
            $this->assertIssuerHeaders($r);
        }
        // The real transport method decides: a body _method or an override header changes nothing.
        $r = self::$http->request('POST', '/.well-known/jwks.json', '_method=GET', ['X-HTTP-Method-Override' => 'GET', 'Content-Type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(404, $r->status);
        $r = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials', '_method' => 'GET'], self::basic('app-one', self::$secret) + ['X-HTTP-Method-Override' => 'GET']);
        $this->assertSame(200, $r->status);
    }

    public function testLegacyPathNormalisation(): void
    {
        foreach (['/oauth/token/', '/index.php/oauth/token', '/oauth/token///'] as $p) {
            $r = self::$http->post($p, ['grant_type' => 'client_credentials'], self::basic('app-one', self::$secret));
            $this->assertSame(200, $r->status, $p);
        }
        $this->assertSame(200, self::$http->get('/.well-known/jwks.json?x=1')->status);
    }

    public function testMetadataAndRevocations(): void
    {
        $meta = self::$http->get('/.well-known/oauth-authorization-server');
        $this->assertSame(200, $meta->status);
        $this->assertSame('https://auth.test.invalid/oauth/token', $meta->json()['token_endpoint']);
        $this->assertStringContainsString('https:\/\/auth.test.invalid', $meta->body, 'plain json_encode (escaped slashes) like the legacy issuer');

        $rev = self::$http->get('/oauth/revocations');
        $this->assertSame(200, $rev->status);
        $this->assertArrayHasKey('app-off', $rev->json()['revocations'], 'disabling revokes');
    }

    public function testEndpointScopeIsIssuedAndIntrospected(): void
    {
        $secret = TestEnv::seedClient('app-endpoint', ['orders/item/remove-item', 'stock:read']);
        $r = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials', 'scope' => 'orders/item/remove-item orders/item'], self::basic('app-endpoint', $secret));
        $this->assertSame(200, $r->status, $r->body);
        $this->assertSame('orders/item/remove-item', $r->json()['scope'], 'exact intersection, no prefix');
        $jwks = Jwks::fromJson(self::$http->get('/.well-known/jwks.json')->body);
        $claims = (new TokenVerifier($jwks, 'https://auth.test.invalid', 'hakeem-api'))->verify($r->json()['access_token']);
        $this->assertTrue($claims->scope()->grantsRoute('orders:write', 'orders/item/remove-item'));
        $this->assertFalse($claims->scope()->grantsRoute('orders:read', 'orders/item/view'));
        $i = self::$http->post('/oauth/introspect', ['token' => $r->json()['access_token']], self::basic('app-endpoint', $secret));
        $this->assertSame('orders/item/remove-item', $i->json()['scope']);
    }

    public function testIntrospection(): void
    {
        $token = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials'], self::basic('app-one', self::$secret))->json()['access_token'];
        $r = self::$http->post('/oauth/introspect', ['token' => $token], self::basic('app-one', self::$secret));
        $this->assertSame(200, $r->status);
        $this->assertTrue($r->json()['active']);
        $this->assertSame('app-one', $r->json()['client_id']);

        $this->assertSame(['active' => false], self::$http->post('/oauth/introspect', ['token' => 'garbage'], self::basic('app-one', self::$secret))->json());
        $this->assertSame(['active' => false], self::$http->post('/oauth/introspect', ['token' => ''], self::basic('app-one', self::$secret))->json());

        $denied = self::$http->post('/oauth/introspect', ['token' => $token]);
        $this->assertSame(401, $denied->status);
        $this->assertSame('Basic realm="authsign"', $denied->header('WWW-Authenticate'));

        sleep(1);
        TestEnv::service()->revokeTokens('app-one', 'test');
        $this->assertSame(['active' => false], self::$http->post('/oauth/introspect', ['token' => $token], self::basic('app-one', self::$secret))->json());
        TestEnv::service()->clearRevocation('app-one', 'test');
    }

    public function testSecurityLogLinesNeverHoldSecrets(): void
    {
        self::$http->post('/oauth/token', ['grant_type' => 'client_credentials'], self::basic('app-one', 'attempted-secret-xyz'));
        $ok = self::$http->post('/oauth/token', ['grant_type' => 'client_credentials'], self::basic('app-one', self::$secret))->json();
        $log = self::$server->logContents();
        $this->assertStringContainsString('authsign.security {"event":"token_denied"', $log);
        $this->assertStringContainsString('"event":"token_issued"', $log);
        $this->assertStringNotContainsString('attempted-secret-xyz', $log);
        $this->assertStringNotContainsString(self::$secret, $log);
        $this->assertStringNotContainsString($ok['access_token'], $log);
    }
}
