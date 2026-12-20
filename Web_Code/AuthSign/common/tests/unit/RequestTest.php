<?php

declare(strict_types=1);

namespace common\tests\unit;

use common\components\ClientCredentials;
use common\components\Env;
use common\components\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    /**
     * The exact path normalisation of the removed legacy front controller
     * (public/index.php), kept here as the reference; the end-to-end contract is
     * pinned by api/tests/contract/_data.
     */
    private static function legacy(string $uri): string
    {
        $path = rtrim(parse_url($uri, PHP_URL_PATH) ?: '/', '/');

        return '/' . ltrim(preg_replace('#^.*/index\.php#', '', $path) ?: $path, '/');
    }

    public function testPathNormalisationMatchesPublicIndexPhp(): void
    {
        $uris = ['/', '', '/oauth/token', '/oauth/token/', '/oauth/token///', '//oauth/token', '/index.php', '/index.php/',
            '/index.php/oauth/token', '/x/y/index.php/oauth/token', '/oauth/%74oken', '/oauth/token?a=b', '/a//b', '/.well-known/jwks.json',
            '/index.php?r=oauth/token', '/index.phpx/oauth/token', 'http://evil/oauth/token', '/%2e%2e/oauth/token', "/oauth/token\0"];
        foreach ($uris as $uri) {
            $this->assertSame(self::legacy($uri), Request::legacyPath($uri), $uri);
        }
    }

    public function testMethodIsTheTransportMethodOnly(): void
    {
        $saved = [$_SERVER, $_POST];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'GET';
        $_POST['_method'] = 'GET';
        $this->assertSame('POST', (new Request())->getMethod());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'DELETE';
        $this->assertSame('GET', (new Request())->getMethod());
        unset($_SERVER['REQUEST_METHOD']);
        $this->assertSame('GET', (new Request())->getMethod());
        [$_SERVER, $_POST] = $saved;
    }

    public function testClientCredentialsMatchTheLegacyResolver(): void
    {
        $this->assertSame(['id', 'pw'], ClientCredentials::resolve(['PHP_AUTH_USER' => 'id', 'PHP_AUTH_PW' => 'pw'], ['client_id' => 'x']));
        $this->assertSame(['id', ''], ClientCredentials::resolve(['PHP_AUTH_USER' => 'id'], []));
        $this->assertSame(['id', 'p:w'], ClientCredentials::resolve(['HTTP_AUTHORIZATION' => 'basic ' . base64_encode('id:p:w')], []));
        $this->assertSame(['a', 'b'], ClientCredentials::resolve(['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('nocolon')], ['client_id' => 'a', 'client_secret' => 'b']));
        $this->assertSame(['a', 'b'], ClientCredentials::resolve(['HTTP_AUTHORIZATION' => 'Basic %%%'], ['client_id' => 'a', 'client_secret' => 'b']));
        $this->assertSame(['', ''], ClientCredentials::resolve(['HTTP_AUTHORIZATION' => 'Bearer x'], []));
    }

    public function testEnvHelpers(): void
    {
        putenv('AUTH_T_INT=0');
        $this->assertSame(7, Env::int('AUTH_T_INT', 7), '"0" means default, like the legacy (int)(getenv() ?: d)');
        putenv('AUTH_T_INT=42');
        $this->assertSame(42, Env::int('AUTH_T_INT', 7));
        putenv('AUTH_T_INT');
        putenv('AUTH_TRUSTED_PROXIES= 10.0.0.0/8, ,192.168.1.10 ');
        $this->assertSame(['10.0.0.0/8' => ['X-Forwarded-For', 'X-Forwarded-Proto'], '192.168.1.10' => ['X-Forwarded-For', 'X-Forwarded-Proto']], Env::trustedHosts());
        putenv('AUTH_TRUSTED_PROXIES');
        $this->assertSame([], Env::trustedHosts());
        putenv('AUTH_ADMIN_BASE=/x/');
        $this->assertSame('/x', Env::adminBase());
        putenv('AUTH_ADMIN_BASE=javascript:alert(1)');
        try {
            Env::adminBase();
            $this->fail('invalid base accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('AUTH_ADMIN_BASE', $e->getMessage());
        } finally {
            putenv('AUTH_ADMIN_BASE');
        }
    }
}
