<?php

declare(strict_types=1);

namespace backend\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpResponse;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

abstract class DashboardTestCase extends TestCase
{
    protected const ADMIN_PW = 'admin-password-123456';
    protected const VIEWER_PW = 'viewer-password-123456';

    /** Start a dashboard node (file sessions in its own runtime dir unless Redis is passed). */
    protected static function node(array $env = []): HttpServer
    {
        $runtime = TestEnv::newDir('backend-rt');

        return HttpServer::app('backend', TestEnv::serverEnv($env + [
            'AUTH_BACKEND_RUNTIME' => $runtime,
            'AUTH_CACHE_DIR' => $runtime . '/cache',
        ]));
    }

    /** The node's PHP file-session files. @return string[] */
    protected static function sessionFiles(HttpServer $server): array
    {
        return glob($server->env['AUTH_BACKEND_RUNTIME'] . '/sessions/sess_*') ?: [];
    }

    protected function login(HttpClient $http, string $user, string $password): HttpResponse
    {
        $page = $http->get('/login');
        $this->assertSame(200, $page->status, $page->body);

        return $http->post('/login', ['_csrf-backend' => $page->csrf(), 'username' => $user, 'password' => $password]);
    }

    /** POST a form found on $page (the CSRF token is taken from it). */
    protected function submit(HttpClient $http, HttpResponse $page, string $path, array $fields = []): HttpResponse
    {
        return $http->post($path, ['_csrf-backend' => $page->csrf()] + $fields);
    }

    protected function assertSeeOther(HttpResponse $r, string $path): void
    {
        $this->assertSame(303, $r->status, $r->body);
        $this->assertSame($path, $r->header('Location'));
    }

    /** The page content without the layout (navbar, footer). */
    protected static function mainOf(string $html): string
    {
        $start = strpos($html, '<main');
        $end = strrpos($html, '</main>');

        return $start === false || $end === false ? $html : substr($html, $start, $end - $start);
    }

    protected static function flashText(HttpResponse $r): string
    {
        // backend\widgets\Alert: <div class="alert alert-… as-flash"><svg…/><span>message</span><button…></button></div>
        preg_match_all('#<div class="alert alert-(?:success|danger) as-flash"[^>]*>.*?<span>(.*?)</span>#s', $r->body, $m);

        return html_entity_decode(implode(' | ', $m[1]), ENT_QUOTES);
    }
}
