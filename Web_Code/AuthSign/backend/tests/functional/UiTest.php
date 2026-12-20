<?php

declare(strict_types=1);

namespace backend\tests\functional;

use backend\assets\BootstrapAsset;
use common\tests\_support\HttpClient;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;

/**
 * The Bootstrap re-skin keeps the CSP promises: every page (Arabic and English) has
 * no inline script or style, no on* handler, only same-origin assets, the right
 * Bootstrap build for the direction, and no logo. Assets are served by version path.
 */
final class UiTest extends DashboardTestCase
{
    private static HttpServer $node;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedClient('ui-app', ['orders:read']);
        self::$node = self::node(['AUTH_ADMIN_LOGIN_LIMIT' => '1000']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$node->stop();
    }

    private const PAGES = ['/', '/clients', '/clients/new', '/clients/ui-app', '/tokens', '/failures', '/denials', '/audit',
        '/admins', '/scopes', '/scopes/import', '/scopes/overrides', '/keys', '/no-such-page'];

    /** @return array<string,array{0:string}> */
    public function languages(): array
    {
        return ['arabic' => ['ar'], 'english' => ['en']];
    }

    /** @dataProvider languages */
    public function testEveryPageIsCspCleanAndUsesTheBootstrapBuildForItsDirection(string $lang): void
    {
        $http = new HttpClient(self::$node->base);
        $http->get('/lang/' . $lang . '?r=/login');
        $pages = ['/login' => $http->get('/login')];
        $this->assertSeeOther($this->login($http, 'root', self::ADMIN_PW), '/');
        foreach (self::PAGES as $path) {
            $pages[$path] = $http->get($path);
        }
        $css = '/' . BootstrapAsset::DIR . '/css/bootstrap' . ($lang === 'ar' ? '.rtl' : '') . '.min.css';
        foreach ($pages as $path => $r) {
            $html = $r->body;
            $this->assertSame($path === '/no-such-page' ? 404 : 200, $r->status, $path);
            $this->assertStringContainsString('<html lang="' . $lang . '" dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '">', $html, $path);
            $this->assertStringContainsString('<link rel="stylesheet" href="' . $css . '">', $html, $path);
            $this->assertSame(0, preg_match('#<script(?![^>]*\ssrc=)[^>]*>#i', $html), "{$path}: inline script");
            $this->assertSame(0, preg_match('#\sstyle=#i', $html), "{$path}: inline style");
            $this->assertSame(0, preg_match('#<style\b#i', $html), "{$path}: style element");
            $this->assertSame(0, preg_match('#\son[a-z]+\s*=#i', $html), "{$path}: event handler attribute");
            $this->assertSame(0, preg_match('#(?:src|href|action)="(?:https?:)?//#i', $html), "{$path}: off-origin URL");
            $this->assertSame(0, preg_match('#<img\b#i', $html), "{$path}: no images (no logos)");
            $this->assertStringContainsString('AuthSign', $html);
        }
    }

    public function testAssetsAreServedFromVersionedPaths(): void
    {
        $http = new HttpClient(self::$node->base);
        foreach (['/' . BootstrapAsset::DIR . '/css/bootstrap.min.css', '/' . BootstrapAsset::DIR . '/css/bootstrap.rtl.min.css',
                  '/css/tokens.css', '/css/fonts.css', '/css/admin.css', '/js/admin.js', '/js/scope-picker.js',
                  '/fonts/roboto/Roboto-Regular.woff2', '/fonts/almarai/Almarai-Regular.woff2',
                  '/fonts/material-symbols/MaterialSymbolsOutlined-authsign.woff2'] as $path) {
            $r = $http->get($path);
            $this->assertSame(200, $r->status, $path);
        }
        $this->assertStringContainsString('Bootstrap  v' . BootstrapAsset::VERSION, $http->get('/' . BootstrapAsset::DIR . '/css/bootstrap.min.css')->body);
        // Every font file the stylesheet names exists, and ships with its licence.
        preg_match_all('#url\(\.\./(fonts/[^)]+)\)#', $http->get('/css/fonts.css')->body, $m);
        $this->assertNotEmpty($m[1]);
        $web = dirname(__DIR__, 2) . '/web/';
        foreach ($m[1] as $font) {
            $this->assertFileExists($web . $font);
            $this->assertNotEmpty(glob(dirname($web . $font) . '/{LICENSE,OFL}.txt', GLOB_BRACE), $font . ' licence');
        }
    }

    public function testInstalledBootstrapIsThePinnedVersion(): void
    {
        $package = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/vendor/twbs/bootstrap/package.json'), true);
        $this->assertSame(BootstrapAsset::VERSION, $package['version']);
        $this->assertFileEquals(dirname(__DIR__, 3) . '/vendor/twbs/bootstrap/dist/css/bootstrap.rtl.min.css', dirname(__DIR__, 2) . '/web/' . BootstrapAsset::DIR . '/css/bootstrap.rtl.min.css');
    }
}
