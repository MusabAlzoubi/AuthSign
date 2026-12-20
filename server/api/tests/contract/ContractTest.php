<?php

declare(strict_types=1);

namespace api\tests\contract;

use common\tests\_support\HttpClient;
use common\tests\_support\HttpResponse;
use common\tests\_support\HttpServer;
use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/**
 * The issuer's HTTP contract, pinned by golden fixtures (api/tests/contract/_data/).
 *
 * The fixtures were recorded from the legacy front controller public/index.php, the
 * reference that api/ replaced. The same scripted requests run against the Yii2 api
 * app under `php -S` (MySQL test database, throwaway signing key, fresh counter
 * directory) and every response must match its fixture: status, every header (name
 * case included; only Date, and the Host line that php -S echoes, excluded), and the
 * body. Run-specific parts are normalised the same way on both sides: a token's jti
 * and iat/exp (kept as exp−iat), the test key's kid and EC coordinates, revocation
 * timestamps, the PHP version in X-Powered-By, and Retry-After (checked to be inside
 * the window instead).
 *
 * An intended contract change = re-record (AUTH_CONTRACT_RECORD=1) and review the
 * fixture diff in the same commit.
 */
final class ContractTest extends TestCase
{
    /** @var array<string,string> */
    private static array $secrets = [];

    public static function setUpBeforeClass(): void
    {
        TestEnv::wipe();
        TestEnv::seedActiveKey();
        self::$secrets['app-one'] = TestEnv::seedClient('app-one', ['hakeemi:read', 'hakeemi:write', 'certificate:read']);
        self::$secrets['victim-app'] = TestEnv::seedClient('victim-app');
        TestEnv::seedClient('app-off');
        TestEnv::service()->setEnabled('app-off', false, 'test');
        // Fixed-window limits must not roll over in the middle of a comparison.
        $left = 3600 - (time() % 3600);
        if ($left < 120) {
            sleep($left + 1);
        }
    }

    /** @return array<string,string> */
    private static function env(array $extra = []): array
    {
        return TestEnv::serverEnv($extra + [
            'AUTH_RL_WINDOW' => '3600',
            'AUTH_RL_IP' => '70',
            'AUTH_RL_CLIENT' => '12',
            'AUTH_RL_CLIENT_FAIL' => '3',
        ]);
    }

    private static function basic(string $id, string $secret): array
    {
        return ['Authorization' => 'Basic ' . base64_encode($id . ':' . $secret)];
    }

    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    /**
     * The script: [name, method, path, body|callable(ctx):string|null, headers]. Order
     * matters (the limits count across steps), and it is the same for both servers.
     *
     * @return array<int,array{0:string,1:string,2:string,3:mixed,4:array<string,string>}>
     */
    private static function script(): array
    {
        $one = self::basic('app-one', self::$secrets['app-one']);
        $victim = self::$secrets['victim-app'];
        $tok = 'grant_type=client_credentials';
        $s = [
            ['jwks', 'GET', '/.well-known/jwks.json', null, []],
            ['jwks with query', 'GET', '/.well-known/jwks.json?x=1&y[]=2', null, []],
            ['metadata', 'GET', '/.well-known/oauth-authorization-server', null, []],
            ['revocations', 'GET', '/oauth/revocations', null, []],
            ['root', 'GET', '/', null, []],
            ['unknown', 'GET', '/nope', null, []],
            ['index.php alone', 'GET', '/index.php', null, []],
            ['token via GET', 'GET', '/oauth/token', null, []],
            ['token via PUT', 'PUT', '/oauth/token', $tok, self::FORM],
            ['token via DELETE', 'DELETE', '/oauth/token', null, []],
            ['yii route syntax', 'GET', '/?r=oauth/jwks', null, []],
            ['yii controller path', 'GET', '/oauth/jwks', null, []],
            ['yii error route', 'GET', '/site/error', null, []],
            ['encoded path', 'POST', '/oauth/%74oken', $tok, self::FORM + $one],
            ['token basic', 'POST', '/oauth/token', $tok, self::FORM + $one],
            ['token post auth + scope', 'POST', '/oauth/token', $tok . '&client_id=app-one&client_secret=' . rawurlencode(self::$secrets['app-one']) . '&scope=hakeemi%3Aread+other%3Awrite', self::FORM],
            ['token basic wins over post', 'POST', '/oauth/token', $tok . '&client_id=app-one&client_secret=wrong', self::FORM + $one],
            ['invalid scope', 'POST', '/oauth/token', $tok . '&scope=other%3Aread', self::FORM + $one],
            ['unsupported grant', 'POST', '/oauth/token', 'grant_type=password', self::FORM + $one],
            ['no grant', 'POST', '/oauth/token', '', self::FORM + $one],
            ['no credentials', 'POST', '/oauth/token', $tok, self::FORM],
            ['basic not base64', 'POST', '/oauth/token', $tok, self::FORM + ['Authorization' => 'Basic %%%']],
            ['basic without colon', 'POST', '/oauth/token', $tok, self::FORM + ['Authorization' => 'Basic ' . base64_encode('app-one')]],
            ['basic empty secret', 'POST', '/oauth/token', $tok, self::FORM + ['Authorization' => 'Basic ' . base64_encode('app-one:')]],
            ['bearer scheme', 'POST', '/oauth/token', $tok, self::FORM + ['Authorization' => 'Bearer abc']],
            ['disabled client', 'POST', '/oauth/token', $tok, self::FORM + self::basic('app-off', 'whatever')],
            ['unknown client', 'POST', '/oauth/token', $tok, self::FORM + self::basic('ghost', 'whatever')],
            ['json body', 'POST', '/oauth/token', '{"grant_type":"client_credentials"}', ['Content-Type' => 'application/json'] + $one],
            ['trailing slash', 'POST', '/oauth/token/', $tok, self::FORM + $one],
            ['many trailing slashes', 'POST', '/oauth/token///', $tok, self::FORM + $one],
            ['index.php prefix', 'POST', '/index.php/oauth/token', $tok, self::FORM + $one],
            ['deep index.php prefix', 'POST', '/a/b/index.php/oauth/token', $tok, self::FORM + $one],
            ['double leading slash', 'POST', '//oauth/token', $tok, self::FORM + $one],
            ['_method field + override header', 'POST', '/oauth/token', $tok . '&_method=GET', self::FORM + $one + ['X-HTTP-Method-Override' => 'GET']],
            ['POST to GET endpoint + override', 'POST', '/.well-known/jwks.json', '_method=GET', self::FORM + ['X-HTTP-Method-Override' => 'GET']],
            ['introspect valid', 'POST', '/oauth/introspect', static function (array $ctx): string { return 'token=' . rawurlencode($ctx['token']); }, self::FORM + $one],
            ['introspect garbage', 'POST', '/oauth/introspect', 'token=abc.def.ghi', self::FORM + $one],
            ['introspect empty', 'POST', '/oauth/introspect', '', self::FORM + $one],
            ['introspect unauthenticated', 'POST', '/oauth/introspect', 'token=x', self::FORM],
            ['introspect wrong secret', 'POST', '/oauth/introspect', 'token=x', self::FORM + self::basic('app-one', 'nope')],
            ['introspect via GET', 'GET', '/oauth/introspect', null, []],
            // Malformed input (QA-SV-04): array-valued fields, empty/odd bodies, oversized fields.
            ['grant_type array', 'POST', '/oauth/token', 'grant_type[]=client_credentials', self::FORM + $one],
            ['credentials as arrays', 'POST', '/oauth/token', $tok . '&client_id[]=app-one&client_secret[]=' . rawurlencode(self::$secrets['app-one']), self::FORM],
            ['credentials as keyed arrays', 'POST', '/oauth/token', $tok . '&client_id[a]=app-one&client_secret[b][c]=x', self::FORM],
            ['scope array', 'POST', '/oauth/token', $tok . '&scope[]=hakeemi%3Aread', self::FORM + $one],
            ['introspect token array', 'POST', '/oauth/introspect', 'token[]=abc', self::FORM + $one],
            ['introspect caller as arrays', 'POST', '/oauth/introspect', 'token=x&client_id[]=app-one&client_secret[]=y', self::FORM],
            ['empty body, no content type', 'POST', '/oauth/token', '', $one],
            ['form body as text/plain', 'POST', '/oauth/token', $tok, ['Content-Type' => 'text/plain'] + $one],
            ['multipart content type, form body', 'POST', '/oauth/token', $tok, ['Content-Type' => 'multipart/form-data; boundary=x'] + $one],
            ['oversized client_id', 'POST', '/oauth/token', $tok . '&client_id=' . str_repeat('a', 20000) . '&client_secret=x', self::FORM],
            ['oversized scope', 'POST', '/oauth/token', $tok . '&scope=' . str_repeat('s', 20000), self::FORM + $one],
        ];
        // Failure-only per-client limit (3): 401, 401, 401, then 429 — case variants share it.
        foreach (['victim-app', 'Victim-App', ' victim-app', 'victim-app'] as $i => $id) {
            $s[] = ["victim failure {$i}", 'POST', '/oauth/token', $tok, self::FORM + self::basic($id, 'guess' . $i)];
        }
        $s[] = ['victim correct secret after failures', 'POST', '/oauth/token', $tok, self::FORM + self::basic('victim-app', $victim)];
        // Issued-per-client cap (12) for app-one.
        for ($i = 0; $i < 6; $i++) {
            $s[] = ["app-one issue {$i}", 'POST', '/oauth/token', $tok, self::FORM + $one];
        }
        // Per-IP cap (70 counted requests): run past it with distinct unknown ids.
        for ($i = 0; $i < 40; $i++) {
            $s[] = ["ip budget {$i}", 'POST', '/oauth/token', $tok, self::FORM + self::basic('nobody-' . $i, 'x')];
        }
        $s[] = ['introspect over ip limit', 'POST', '/oauth/introspect', 'token=x', self::FORM + $one];
        $s[] = ['jwks still served over ip limit', 'GET', '/.well-known/jwks.json', null, []];

        return $s;
    }

    /** @return array<int,array{name:string,status:int,headers:array,body:mixed}> */
    private static function play(HttpServer $server): array
    {
        $http = new HttpClient($server->base);
        $ctx = ['token' => ''];
        $out = [];
        foreach (self::script() as [$name, $method, $path, $body, $headers]) {
            if (is_callable($body)) {
                $body = $body($ctx);
            }
            $r = $http->request($method, $path, $body, $headers, false);
            $json = json_decode($r->body, true);
            if (is_array($json) && isset($json['access_token']) && $ctx['token'] === '') {
                $ctx['token'] = (string) $json['access_token'];
            }
            $out[] = ['name' => $name, 'status' => $r->status, 'headers' => self::headers($r), 'body' => self::normaliseBody($r->body)];
        }

        return $out;
    }

    /** @return array<int,string> "Name: value" lines, Date dropped, Retry-After kept for the tolerance check */
    private static function headers(HttpResponse $r): array
    {
        $lines = [];
        foreach ($r->headers as [$k, $v]) {
            // Date: time of day. Host: php -S echoes the request's host:port (differs per server).
            if (strcasecmp($k, 'Date') === 0 || strcasecmp($k, 'Host') === 0) {
                continue;
            }
            $lines[] = $k . ': ' . $v;
        }
        sort($lines);

        return $lines;
    }

    /** @return mixed */
    private static function normaliseBody(string $body)
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return ['raw' => $body];
        }
        if (isset($json['access_token'])) {
            $parts = explode('.', (string) $json['access_token']);
            $header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
            $payload = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
            $json['access_token'] = ['header' => $header, 'payload' => self::normaliseClaims((array) $payload), 'segments' => count($parts), 'sig_len' => strlen($parts[2] ?? '')];
        }
        if (($json['active'] ?? null) === true) {
            $json = self::normaliseClaims($json);
        }

        return $json;
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private static function normaliseClaims(array $c): array
    {
        if (isset($c['iat'], $c['exp'])) {
            $c['exp'] = 'iat+' . ((int) $c['exp'] - (int) $c['iat']);
            $c['iat'] = 'IAT';
        }
        if (isset($c['nbf'])) {
            $c['nbf'] = 'NBF';
        }
        if (isset($c['jti'])) {
            $c['jti'] = 'JTI(' . strlen((string) $c['jti']) . ')';
        }
        ksort($c);

        return $c;
    }

    private const DATA = __DIR__ . '/_data';

    private static function recording(): bool
    {
        return getenv('AUTH_CONTRACT_RECORD') === '1';
    }

    /**
     * The fixture form of recorded rows: run-specific values replaced by stable
     * placeholders (same rules for the fixture and for the server under test).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function canonical(array $rows): array
    {
        $kid = TestEnv::key()->kid();
        $walk = static function ($v, ?string $key = null, bool $inJwk = false, bool $inRevocations = false) use (&$walk, $kid) {
            if (is_array($v)) {
                $jwk = isset($v['kty']);
                $out = [];
                foreach ($v as $k => $item) {
                    $out[$k] = $walk($item, (string) $k, $jwk, $inRevocations || $k === 'revocations');
                }

                return $out;
            }
            if ($v === $kid) {
                return '{test-kid}';
            }
            if ($inJwk && ($key === 'x' || $key === 'y') && is_string($v)) {
                return '{ec-' . $key . ':' . strlen($v) . '}';
            }
            if ($inRevocations && is_int($v)) {
                return '{timestamp}';
            }

            return $v;
        };
        foreach ($rows as $i => $row) {
            $rows[$i]['headers'] = array_map(static function (string $line): string {
                if (strncasecmp($line, 'Retry-After: ', 13) === 0) {
                    return 'Retry-After: {1..window}';
                }
                if (strncasecmp($line, 'X-Powered-By: PHP/', 18) === 0) {
                    return substr($line, 0, 18) . '{version}';
                }

                return $line;
            }, $row['headers']);
            $rows[$i]['body'] = $walk($row['body']);
        }

        return $rows;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function writeFixture(string $name, array $rows): void
    {
        if (!is_dir(self::DATA)) {
            mkdir(self::DATA, 0775, true);
        }
        file_put_contents(self::DATA . "/{$name}.json", json_encode(self::canonical($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @return array<int,array<string,mixed>> */
    private function fixture(string $name): array
    {
        $file = self::DATA . "/{$name}.json";
        $this->assertFileExists($file, 'golden fixture missing: record it with AUTH_CONTRACT_RECORD=1');

        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int,array<string,mixed>> $expected fixture rows
     * @param array<int,array<string,mixed>> $actual   raw rows from the server under test
     */
    private function compare(array $expected, array $actual, string $who): void
    {
        $this->assertCount(count($expected), $actual, "{$who}: number of responses");
        foreach ($actual as $row) {
            foreach (preg_grep('/^Retry-After: /i', $row['headers']) as $line) {
                $v = (int) substr((string) $line, 13);
                $this->assertTrue($v >= 1 && $v <= 3600, "{$who} [" . ($row['name'] ?? '?') . "] Retry-After {$v} in window");
            }
        }
        $actual = self::canonical($actual);
        foreach ($expected as $i => $want) {
            $got = $actual[$i];
            $name = $want['name'] ?? (string) $i;
            $this->assertSame($want['status'], $got['status'], "{$who} [{$name}] status");
            $this->assertSame($want['headers'], $got['headers'], "{$who} [{$name}] headers");
            $this->assertSame($want['body'], $got['body'], "{$who} [{$name}] body");
        }
    }

    private static function legacyServer(array $env): HttpServer
    {
        return HttpServer::legacyIssuer($env + ['AUTH_CACHE_DIR' => TestEnv::newDir('legacy-cache')]);
    }

    private static function apiServer(array $env): HttpServer
    {
        return HttpServer::app('api', $env + ['AUTH_CACHE_DIR' => TestEnv::newDir('yii-cache'), 'AUTH_API_RUNTIME' => TestEnv::newDir('rt')]);
    }

    /** @return array<int,array<string,mixed>> */
    private static function playOn(HttpServer $server): array
    {
        $rows = self::play($server);
        $server->stop();

        return $rows;
    }

    public function testFullScriptMatchesTheGoldenFixture(): void
    {
        if (self::recording()) {
            self::writeFixture('script', self::playOn(self::legacyServer(self::env())));
        }
        $expected = $this->fixture('script');

        // The fixture really exercises the interesting outcomes (guards against a vacuous pass).
        $statuses = array_count_values(array_column($expected, 'status'));
        foreach ([200, 400, 401, 404, 429] as $code) {
            $this->assertArrayHasKey($code, $statuses, "script produced a {$code}");
        }
        $byName = array_column($expected, null, 'name');
        $this->assertSame(429, $byName['victim failure 3']['status']);
        $this->assertSame(200, $byName['victim correct secret after failures']['status']);
        $this->assertTrue($byName['introspect valid']['body']['active']);
        $this->assertSame(429, $byName['introspect over ip limit']['status']);
        $this->assertArrayNotHasKey(500, $statuses, 'malformed input is never a 500 (QA-SV-04)');
        foreach (['grant_type array' => 400, 'credentials as arrays' => 401, 'credentials as keyed arrays' => 401,
                  'scope array' => 400, 'introspect token array' => 200, 'introspect caller as arrays' => 401] as $case => $code) {
            $this->assertSame($code, $byName[$case]['status'], $case);
        }
        $this->assertFalse($byName['introspect token array']['body']['active']);

        // The legacy reference still matches its own recording (until it is removed).
        $this->compare($expected, self::playOn(self::legacyServer(self::env())), 'legacy');
        $this->compare($expected, self::playOn(self::apiServer(self::env())), 'api');
        fwrite(STDERR, sprintf("\n  contract: %d requests compared with the golden fixture, all identical (statuses: %s)\n", count($expected), json_encode($statuses)));
    }

    /** @return array<string,array{0:string,1:array<string,string>}> */
    public function brokenConfigs(): array
    {
        return [
            'database password wrong' => ['db-password-wrong', ['AUTH_DB_PASSWORD' => 'definitely-wrong-password-123']],
            'database unreachable' => ['db-unreachable', ['AUTH_DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=x']],
            'issuer url missing' => ['issuer-url-missing', ['AUTH_ISSUER_URL' => '']],
            'signing key unusable' => ['signing-key-unusable', ['AUTH_SIGNING_KEY' => "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n"]],
            'signing kid retired in store' => ['signing-kid-not-in-store', ['AUTH_SIGNING_KID' => 'not-in-store']],
        ];
    }

    /** @dataProvider brokenConfigs */
    public function testStartupFailuresMatchTheGoldenFixtureAndLeakNothing(string $fixture, array $override): void
    {
        $env = array_merge(self::env(), $override);
        $servers = ['legacy' => self::legacyServer($env), 'api' => self::apiServer($env)];
        $results = [];
        foreach ($servers as $which => $server) {
            $http = new HttpClient($server->base);
            $rows = [];
            foreach ([['GET', '/.well-known/jwks.json', null], ['POST', '/oauth/token', 'grant_type=client_credentials'], ['GET', '/nope', null]] as [$m, $p, $b]) {
                $r = $http->request($m, $p, $b, self::FORM + self::basic('app-one', self::$secrets['app-one']), false);
                $rows[] = ['name' => "{$m} {$p}", 'status' => $r->status, 'headers' => self::headers($r), 'body' => self::normaliseBody($r->body)];
                foreach ([(string) getenv('AUTH_TEST_DB_PASSWORD'), 'definitely-wrong-password-123', 'PRIVATE KEY', 'SQLSTATE', '#0 '] as $secret) {
                    $this->assertStringNotContainsString($secret, $r->body, "{$which} {$p} body leaks");
                }
            }
            $results[$which] = $rows;
            $server->stop();
            foreach ([(string) getenv('AUTH_TEST_DB_PASSWORD'), 'definitely-wrong-password-123', 'PRIVATE KEY'] as $secret) {
                $this->assertStringNotContainsString($secret, $server->logContents(), "{$which} log leaks");
            }
        }
        $name = 'startup-' . $fixture;
        if (self::recording()) {
            self::writeFixture($name, $results['legacy']);
        }
        $expected = $this->fixture($name);
        foreach ($results as $which => $rows) {
            $this->compare($expected, $rows, $which);
        }
    }
}
