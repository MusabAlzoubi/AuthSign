<?php

declare(strict_types=1);

namespace backend\tests\functional;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpResponse;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;

/** Scope catalog: import (role, CSRF, limits), browsing, escaping, and the picker's values on save. */
final class ScopeCatalogTest extends DashboardTestCase
{
    private const MAX_BYTES = 16384;

    private static HttpServer $node;

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        TestEnv::seedAdmin('root', self::ADMIN_PW);
        TestEnv::seedAdmin('ro', self::VIEWER_PW, 'viewer');
        self::$node = self::node(['AUTH_ADMIN_LOGIN_LIMIT' => '1000', 'AUTH_SCOPE_CATALOG_MAX_BYTES' => (string) self::MAX_BYTES]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$node->stop();
    }

    private function as(string $user, string $password): HttpClient
    {
        $http = new HttpClient(self::$node->base);
        $this->assertSeeOther($this->login($http, $user, $password), '/');

        return $http;
    }

    private static function fixture(): string
    {
        return (string) file_get_contents(TestEnv::repo() . '/tests/Scope/fixtures/openapi-catalog.json');
    }

    private function import(HttpClient $http, string $content, string $name = 'swagger.json'): HttpResponse
    {
        $form = $http->get('/scopes/import');
        $this->assertSame(200, $form->status, $form->body);

        return $http->upload('/scopes/import', ['_csrf-backend' => $form->csrf()], 'catalog', $name, $content);
    }

    private static function catalogRows(): int
    {
        return (int) TestEnv::pdo()->query('SELECT COUNT(*) FROM scope_catalog')->fetchColumn();
    }

    public function testEmptyCatalogKeepsThePlainScopesField(): void
    {
        TestEnv::pdo()->exec('DELETE FROM scope_catalog');
        $http = $this->as('root', self::ADMIN_PW);
        $page = $http->get('/clients/new');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('<textarea class="form-control" id="scopes" name="scopes"', $page->body);
        $this->assertStringNotContainsString('sc-picker', $page->body);
        $this->assertStringContainsString('Import a scope catalog to pick scopes from a list.', $page->body);
        $this->assertStringContainsString('The scope catalog is empty.', $http->get('/scopes')->body);
    }

    public function testImportIsAdminOnlyAndNeedsCsrf(): void
    {
        $viewer = $this->as('ro', self::VIEWER_PW);
        $this->assertSame(403, $viewer->get('/scopes/import')->status, 'the form is admin only');
        $page = $viewer->get('/scopes');
        $this->assertSame(200, $page->status, 'viewers can browse');
        $this->assertStringNotContainsString('/scopes/import', $page->body, 'no import link for viewers');
        $r = $viewer->upload('/scopes/import', ['_csrf-backend' => $page->csrf()], 'catalog', 'x.json', self::fixture());
        $this->assertSame(403, $r->status);

        $admin = $this->as('root', self::ADMIN_PW);
        $admin->get('/scopes/import');
        $r = $admin->upload('/scopes/import', [], 'catalog', 'x.json', self::fixture());
        $this->assertSame(400, $r->status, 'no CSRF token');
        $r = $admin->upload('/scopes/import', ['_csrf-backend' => 'forged'], 'catalog', 'x.json', self::fixture());
        $this->assertSame(400, $r->status, 'wrong CSRF token');
        $this->assertSame(0, (int) TestEnv::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE event = 'scope_catalog_imported'")->fetchColumn());
    }

    public function testBadFilesAreRefusedAndChangeNothing(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $this->assertSeeOther($this->import($admin, self::fixture()), '/scopes/import');
        $admin->get('/scopes/import');
        $before = self::catalogRows();
        $this->assertSame(7, $before);

        $cases = [
            '{"openapi": "3.0.0", "paths": ' => 'Not imported: The file is not valid JSON.',
            str_repeat('[', 100) . str_repeat(']', 100) => 'The JSON is nested too deeply',
            '{"openapi":"3.0.0","x":"' . str_repeat('a', self::MAX_BYTES) . '"}' => 'The file is too large (limit 16 KB).',
            '{"info":{},"paths":{}}' => 'not an OpenAPI 3.x or Swagger 2.0 document',
            '{"openapi":"3.0.0","paths":{"/<script>alert(1)</script>":{"get":{}}}}' => 'No usable operations were found in the document.',
            '' => 'The file is empty.',
        ];
        foreach ($cases as $content => $message) {
            $r = $this->import($admin, (string) $content);
            $this->assertSeeOther($r, '/scopes/import');
            $page = $admin->get('/scopes/import');
            $this->assertStringContainsString($message, self::flashText($page), substr((string) $content, 0, 40));
            $this->assertStringNotContainsString('<script>alert(1)', $page->body);
        }
        $form = $admin->get('/scopes/import');
        $r = $admin->post('/scopes/import', ['_csrf-backend' => $form->csrf()]);
        $this->assertSeeOther($r, '/scopes/import');
        $this->assertStringContainsString('Choose an OpenAPI JSON file to import.', self::flashText($admin->get('/scopes/import')));
        $this->assertSame($before, self::catalogRows(), 'refused imports change nothing');
        $refused = TestEnv::pdo()->query("SELECT actor, reason FROM audit_log WHERE event = 'scope_catalog_import_refused' ORDER BY id")->fetchAll();
        $this->assertCount(count($cases), $refused, 'every refused file is audited (QA-SP-06); an empty form is not');
        $this->assertSame('root', $refused[0]['actor']);
        $this->assertSame('upload:swagger.json The file is not valid JSON.', $refused[0]['reason']);
    }

    public function testImportShowsAReportAndIsAudited(): void
    {
        TestEnv::seedClient('outside-app', ['orders:read', 'ghost:write']);
        $admin = $this->as('root', self::ADMIN_PW);
        $r = $this->import($admin, self::fixture(), '../../evil name<b>.json');
        $this->assertSeeOther($r, '/scopes/import');
        $page = $admin->get('/scopes/import');
        $this->assertStringContainsString('Scope catalog imported: 7 modules, 13 endpoints.', self::flashText($page));
        $this->assertStringContainsString('Import report', $page->body);
        $this->assertStringContainsString('upload:evil_name_b_.json', $page->body, 'the file name is reduced to safe characters');
        $this->assertStringContainsString('duplicate of GET /v1/index.php/Orders/getPendingItems', $page->body);
        $this->assertStringContainsString('/v1/index.php/Base/&lt;script&gt;', $page->body, 'skipped paths are escaped');
        $this->assertStringContainsString('outside-app', $page->body, 'clients with scopes outside the catalog are listed');
        $this->assertStringContainsString('ghost:write', $page->body);
        $this->assertStringNotContainsString('Import report', $admin->get('/scopes/import')->body, 'the report is shown once');

        $row = TestEnv::pdo()->query("SELECT actor, reason FROM audit_log WHERE event = 'scope_catalog_imported' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('root', $row['actor']);
        $this->assertSame('upload:evil_name_b_.json modules=7 endpoints=13 skipped=7', $row['reason']);
    }

    public function testCatalogValuesAreAlwaysEscaped(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $this->assertSeeOther($this->import($admin, self::fixture()), '/scopes/import');
        foreach (['/scopes', '/clients/new', '/clients/outside-app'] as $path) {
            $page = $admin->get($path);
            $this->assertSame(200, $page->status, $path);
            $this->assertStringNotContainsString('<img src=x', $page->body, $path);
            $this->assertStringNotContainsString("<script>alert('tag')", $page->body, $path);
            $this->assertStringNotContainsString("<script>document.body", $page->body, $path);
            $this->assertStringNotContainsString('<b>bold</b>', $page->body, $path);
            $this->assertStringNotContainsString('<script>', $page->body, 'no inline script anywhere: ' . $path);
            $this->assertSame(
                "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
                $page->header('Content-Security-Policy'),
                $path
            );
        }
        $page = $admin->get('/scopes');
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; Add a booking', $page->body);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;tag&#039;)&lt;/script&gt;', $page->body);
        $this->assertStringContainsString('data-scope="booking:write"', $page->body);
        $this->assertStringContainsString('<script src="/js/scope-picker.js" defer></script>', $page->body);
        $this->assertStringNotContainsString("\u{202E}", $page->body, 'bidi overrides removed');
        $js = (string) file_get_contents(TestEnv::root() . '/backend/web/js/scope-picker.js');
        $this->assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML|document\.write|eval\(/', $js, 'the picker never parses HTML');
        $this->assertDoesNotMatchRegularExpression('/(sel|known)\s*=\s*\{\}/', $js, 'lookup maps have no prototype (QA-SP-05)');
        $this->assertSame(1, substr_count($js, 'Object.create(null)'), 'one prototype-free map factory, dict()');
        $this->assertDoesNotMatchRegularExpression('/=\s*\{\s*\}/', $js, 'no plain-object maps');
        foreach (['sel', 'known', 'epRows', 'mods'] as $map) {
            $this->assertStringContainsString('this.' . $map . ' = dict();', $js, $map);
        }
    }

    public function testViewerBrowsesReadOnly(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $this->assertSeeOther($this->import($admin, self::fixture()), '/scopes/import');
        $viewer = $this->as('ro', self::VIEWER_PW);
        $page = $viewer->get('/scopes');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('/<wbr>v1/<wbr>index.php/<wbr>Orders/<wbr>getPendingItems', $page->body);
        $this->assertStringNotContainsString('type="checkbox"', self::mainOf($page->body), 'no toggles on the catalog page');
        $client = $viewer->get('/clients/outside-app');
        $this->assertSame(200, $client->status);
        $this->assertStringContainsString('What this client can reach', $client->body);
        $this->assertStringNotContainsString('sc-picker', $client->body, 'viewers get no picker');
        $this->assertStringNotContainsString('<textarea', $client->body);
    }

    public function testClientSaveWithPickerValues(): void
    {
        $admin = $this->as('root', self::ADMIN_PW);
        $this->assertSeeOther($this->import($admin, self::fixture()), '/scopes/import');
        $form = $admin->get('/clients/new');
        $this->assertStringContainsString('class="sc-picker" hidden', $form->body);
        $this->assertStringContainsString('<textarea class="form-control" id="scopes" name="scopes"', $form->body, 'the textarea stays the form field (no-JS fallback)');
        $this->assertStringContainsString('data-max="200"', $form->body);

        // What the picker writes into the textarea: catalog scopes, write+read, a custom scope.
        $r = $this->submit($admin, $form, '/clients', [
            'id' => 'picked-app', 'name' => 'Picked', 'owner' => '', 'token_ttl' => '600',
            'scopes' => "orders:read orders:write stock:read legacy:read\nSTOCK:READ",
        ]);
        $this->assertSame(303, $r->status, $r->body);
        $scopes = (string) TestEnv::pdo()->query("SELECT allowed_scopes FROM clients WHERE id = 'picked-app'")->fetchColumn();
        $this->assertSame('legacy:read orders:read orders:write stock:read', $scopes, 'normalised, de-duplicated, out-of-catalog kept');

        $page = $admin->get('/clients/picked-app');
        $this->assertStringContainsString('covered by the saved scopes (4 endpoints in 2 modules)', $page->body);
        $this->assertStringContainsString('Scopes not in the catalog (kept as they are):', $page->body);
        $this->assertMatchesRegularExpression('#<code class="chip warn">legacy:read</code>#', $page->body);
        $this->assertMatchesRegularExpression('#<input type="checkbox" data-scope="orders:read" checked disabled>#', $page->body, 'read shown as implied by write');
        $this->assertMatchesRegularExpression('#<input type="checkbox" data-scope="orders:write" checked>#', $page->body);
        $this->assertMatchesRegularExpression('#<li class="op m-get on nolink" dir="ltr" data-scope="stock:read"#', $page->body);
        $this->assertMatchesRegularExpression('#<li class="op m-delete nolink" dir="ltr" data-scope="stock:write"#', $page->body, 'not covered');

        // The server stays authoritative.
        foreach ([
            'orders:read bad' => "Invalid scope 'bad'.",
            'orders:admin' => "Invalid scope 'orders:admin'.",
            '<script>:read' => "Invalid scope '<script>:read'.",
            implode(' ', array_map(static function (int $i): string { return "m{$i}:read"; }, range(1, 201))) => 'Too many scopes (201); the limit is 200.',
            '' => 'At least one scope',
        ] as $value => $message) {
            $page = $admin->get('/clients/picked-app');
            $r = $this->submit($admin, $page, '/clients/picked-app', ['name' => 'Picked', 'owner' => '', 'token_ttl' => '600', 'scopes' => (string) $value]);
            $this->assertSeeOther($r, '/clients/picked-app');
            $after = $admin->get('/clients/picked-app');
            $this->assertStringContainsString($message, self::flashText($after), (string) $value);
            $this->assertStringNotContainsString('<script>:read', $after->body);
        }
        $this->assertSame('legacy:read orders:read orders:write stock:read', (string) TestEnv::pdo()->query("SELECT allowed_scopes FROM clients WHERE id = 'picked-app'")->fetchColumn(), 'unchanged');
    }
}
