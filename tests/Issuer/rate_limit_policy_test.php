<?php

declare(strict_types=1);

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\TokenEndpoint;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\ClientIp;
use AuthSign\Support\FixedClock;

/** @return array{0:TokenEndpoint,1:string,2:AdminService,3:FixedClock,4:Issuer} */
function endpoint_setup(int $ipLimit = 1000, int $issued = 60, int $failed = 5): array
{
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock);
    $secret = $svc->createClient('victim-app', 'V', null, ['a:read'], 600, 'admin');
    $issuer = new Issuer($store, new ArrayKeyStore(KeyPair::generate('k')), A_ISS, A_AUD, 600, 3600, $clock);
    $cache = new ArrayCache($clock);
    $endpoint = new TokenEndpoint(
        $issuer,
        new RateLimiter($cache, $ipLimit, 60, $clock, 'ip.'),
        new RateLimiter($cache, $issued, 60, $clock, 'ok.'),
        new RateLimiter($cache, $failed, 60, $clock, 'fail.')
    );

    return [$endpoint, $secret, $svc, $clock, $issuer];
}

function oauth_error(callable $fn): string
{
    try {
        $fn();
    } catch (OAuthException $e) {
        return $e->error() . '/' . $e->status();
    }

    return 'none';
}

test('limits: attacker failures never block the correct secret', function (): void {
    [$endpoint, $secret] = endpoint_setup();
    $grant = ['grant_type' => 'client_credentials'];
    $codes = [];
    for ($i = 0; $i < 60; $i++) {
        $id = $i % 2 === 0 ? 'victim-app' : 'Victim-App '; // case/space variants share one bucket
        $codes[] = oauth_error(static function () use ($endpoint, $id, $grant): void {
            $endpoint->token('10.0.0.66', $id, 'wrong', $grant);
        });
    }
    assertSame('invalid_client/401', $codes[4], '5th failure still a plain 401');
    assertSame('temporarily_unavailable/429', $codes[5], 'over the failure limit → 429, for both id spellings');
    assertSame('temporarily_unavailable/429', $codes[6]);

    $resp = $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    assertSame('Bearer', $resp['token_type'], 'the real client still gets its token');
});

test('limits: issuance per authenticated client is capped (runaway client)', function (): void {
    [$endpoint, $secret] = endpoint_setup(1000, 3);
    $grant = ['grant_type' => 'client_credentials'];
    for ($i = 0; $i < 3; $i++) {
        $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    }
    assertSame('temporarily_unavailable/429', oauth_error(static function () use ($endpoint, $secret, $grant): void {
        $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    }));
});

test('limits: per-IP limit applies before authentication', function (): void {
    [$endpoint, $secret] = endpoint_setup(2);
    $grant = ['grant_type' => 'client_credentials'];
    $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    assertSame('temporarily_unavailable/429', oauth_error(static function () use ($endpoint, $secret, $grant): void {
        $endpoint->token('10.0.0.7', 'victim-app', $secret, $grant);
    }));
    assertSame('Bearer', $endpoint->token('10.0.0.8', 'victim-app', $secret, $grant)['token_type']);
});

test('client ip: XFF only believed from trusted proxies; rightmost untrusted hop wins', function (): void {
    $server = ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.1.2.2'];
    assertSame('10.1.2.3', ClientIp::resolve($server), 'default: trust none');
    assertSame('10.1.2.3', ClientIp::resolve($server, ['192.168.0.0/16']), 'REMOTE_ADDR not a proxy');
    assertSame('198.51.100.7', ClientIp::resolve($server, ['10.0.0.0/8']), 'spoofed leftmost hop ignored');
    assertSame('10.1.2.3', ClientIp::resolve(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => 'junk'], ['10.0.0.0/8']));
    assertSame('2001:db8::5', ClientIp::resolve(['REMOTE_ADDR' => '2001:db8:ffff::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8::5'], ['2001:db8:ffff::/48']));
    assertSame(['10.0.0.1', '10.2.0.0/16'], ClientIp::parseList(' 10.0.0.1, ,10.2.0.0/16 '));
});

test('client ip: IPv4-mapped and non-canonical forms are normalised; a malformed prefix trusts nobody', function (): void {
    // A dual-stack listener reports an IPv4 proxy as ::ffff:a.b.c.d: it is still the proxy.
    $mapped = ['REMOTE_ADDR' => '::ffff:10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'];
    assertSame('198.51.100.7', ClientIp::resolve($mapped, ['10.0.0.5']));
    assertSame('10.0.0.5', ClientIp::resolve(['REMOTE_ADDR' => '::FFFF:10.0.0.5']), 'one bucket per address');
    assertSame('198.51.100.7', ClientIp::resolve(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '::ffff:198.51.100.7'], ['10.0.0.5']));
    assertSame('2001:db8::1', ClientIp::resolve(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '2001:0DB8:0000::1'], ['10.0.0.5']));
    // "10.0.0.0/" or "10.0.0.0/x" must not become /0 (trust every address).
    $spoof = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
    foreach (['10.0.0.0/', '10.0.0.0/x', '0.0.0.0/ 0x'] as $typo) {
        assertSame('203.0.113.9', ClientIp::resolve($spoof, [$typo]), $typo);
    }
    assertTrue(ClientIp::inRanges('::ffff:10.1.2.3', ['10.0.0.0/8']));
    assertFalse(ClientIp::inRanges('junk', ['0.0.0.0/0']));
    assertFalse(ClientIp::inRanges('11.1.2.3', ['10.0.0.0/8']));
});

test('file cache: increment is atomic across processes', function (): void {
    if (!function_exists('proc_open')) {
        return;
    }
    $dir = sys_get_temp_dir() . '/authsign-rl-race-' . bin2hex(random_bytes(4));
    $script = $dir . '.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
        . '$l = new AuthSign\Issuer\RateLimiter(new AuthSign\Client\Cache\FileCache($argv[1]), 50, 3600);'
        . '$ok = 0; for ($i = 0; $i < 20; $i++) { $ok += $l->hit("same-id") ? 1 : 0; } echo $ok;');
    $procs = [];
    for ($p = 0; $p < 8; $p++) {
        $procs[] = proc_open([PHP_BINARY, $script, $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outs[] = $pipes[1];
    }
    $allowed = 0;
    foreach ($procs as $i => $proc) {
        $allowed += (int) stream_get_contents($outs[$i]);
        proc_close($proc);
    }
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
    @unlink($script);
    assertSame(50, $allowed, '8 procs x 20 hits, limit 50');
});

test('secret rotation gives the old secret an expiry', function (): void {
    [, $secret, $svc, $clock, $issuer] = endpoint_setup();
    $grant = ['grant_type' => 'client_credentials'];
    $new = $svc->rotateSecret('victim-app', 'admin', 3600);
    $clock->advance(3599);
    assertSame('Bearer', $issuer->issueToken('victim-app', $secret, $grant)['token_type'], 'old valid during grace');
    $clock->advance(1);
    assertSame('invalid_client/401', oauth_error(static function () use ($issuer, $secret, $grant): void {
        $issuer->issueToken('victim-app', $secret, $grant);
    }));
    assertSame('Bearer', $issuer->issueToken('victim-app', $new, $grant)['token_type']);
});

test('security log: issue, deny and rate-limit events, never secrets or tokens', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $secret = (new AdminService($store, $clock))->createClient('app', 'A', null, ['a:read'], 600, 'admin');
    $issuer = new Issuer($store, new ArrayKeyStore(KeyPair::generate('k')), A_ISS, A_AUD, 600, 3600, $clock);
    $cache = new ArrayCache($clock);
    $events = [];
    $endpoint = new TokenEndpoint(
        $issuer,
        new RateLimiter($cache, 100, 60, $clock, 'ip.'),
        new RateLimiter($cache, 100, 60, $clock, 'ok.'),
        new RateLimiter($cache, 1, 60, $clock, 'fail.'),
        static function (string $event, array $context) use (&$events): void {
            $events[] = [$event, $context];
        }
    );
    $grant = ['grant_type' => 'client_credentials'];
    $token = $endpoint->token('10.0.0.1', 'app', $secret, $grant)['access_token'];
    oauth_error(static function () use ($endpoint, $grant): void { $endpoint->token('10.0.0.2', 'app', 'bad-secret-value', $grant); });
    oauth_error(static function () use ($endpoint, $grant): void { $endpoint->token('10.0.0.2', 'app', 'bad-secret-value', $grant); });

    $names = array_column($events, 0);
    assertSame(['token_issued', 'token_denied', 'token_denied', 'rate_limited'], $names);
    assertSame('app', $events[0][1]['client_id']);
    assertTrue(is_string($events[0][1]['jti']) && $events[0][1]['jti'] !== '');
    assertSame('invalid_client', $events[1][1]['error']);
    $dump = json_encode($events);
    assertFalse(strpos($dump, $secret) !== false, 'secret not logged');
    assertFalse(strpos($dump, 'bad-secret-value') !== false, 'attempted secret not logged');
    assertFalse(strpos($dump, $token) !== false, 'token not logged');
});
