<?php

declare(strict_types=1);

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\Http\HttpResponse;
use AuthSign\Guard\JwksProvider;
use AuthSign\Guard\ResourceGuard;
use AuthSign\Guard\RevocationList;
use AuthSign\Guard\RevocationUnavailableException;
use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Issuer;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Support\FixedClock;

/** HTTP double whose behaviour can be switched: serve a body, return a status, or throw. Counts calls. */
final class SwitchHttp implements HttpClient
{
    /** @var array<string,string> url-substring => body */
    public array $routes = [];
    /** @var string ok|error|throw */
    public string $mode = 'ok';
    public int $calls = 0;
    /** @var array<string,int> url-substring => calls */
    public array $callsByRoute = [];

    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        $this->calls++;
        foreach ($this->routes as $needle => $body) {
            if (strpos($url, $needle) !== false) {
                $this->callsByRoute[$needle] = ($this->callsByRoute[$needle] ?? 0) + 1;
                if ($this->mode === 'throw') {
                    throw new RuntimeException('connection refused');
                }
                if ($this->mode === 'error') {
                    return new HttpResponse(500, 'oops');
                }

                return new HttpResponse(200, $body);
            }
        }

        return new HttpResponse(404, '{}');
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        return $this->get($url, $headers, $timeoutSeconds);
    }
}

/** @return array{0:RevocationList,1:SwitchHttp,2:FixedClock} */
function revlist_setup(array $revocations): array
{
    $clock = new FixedClock(1_800_000_000);
    $http = new SwitchHttp();
    $http->routes['revocations'] = json_encode(['revocations' => $revocations]);
    $list = new RevocationList($http, new ArrayCache($clock), 'https://auth/oauth/revocations', 60, 3, $clock);

    return [$list, $http, $clock];
}

test('revocation: a revoked client stays revoked after the issuer goes down (AS-01)', function (): void {
    [$list, $http, $clock] = revlist_setup(['app1' => 1_800_000_000]);
    assertTrue($list->isRevoked('app1', 1_799_999_000));

    foreach (['throw', 'error'] as $mode) {
        $http->mode = $mode;
        $clock->advance(61); // fresh copy expired
        assertTrue($list->isRevoked('app1', 1_799_999_000), "still revoked when fetch fails ({$mode})");
    }
});

test('revocation: a failed fetch is retried at most once per retry window', function (): void {
    [$list, $http, $clock] = revlist_setup(['app1' => 1_800_000_000]);
    $list->isRevoked('app1', 1);
    $http->mode = 'throw';
    $clock->advance(61);
    $before = $http->calls;
    for ($i = 0; $i < 50; $i++) {
        $list->isRevoked('app1', 1);
    }
    assertSame($before + 1, $http->calls);
});

test('revocation: no last-known-good copy + fetch failure fails closed', function (): void {
    [$list, $http] = revlist_setup(['app1' => 1_800_000_000]);
    $http->mode = 'throw';
    assertThrows(RevocationUnavailableException::class, static function () use ($list): void {
        $list->isRevoked('other', 1);
    });
    // and a garbage 200 body is a failure too, not "nothing revoked"
    [$list2, $http2] = revlist_setup([]);
    $http2->routes['revocations'] = 'not json';
    assertThrows(RevocationUnavailableException::class, static function () use ($list2): void {
        $list2->isRevoked('other', 1);
    });
});

test('revocation: a 200 with a non-revocation JSON body never clears the list (QA-AS-01)', function (): void {
    foreach (['{"error":"maintenance"}', '[]', '{}', '{"revocations":"x"}', '{"revocations":{"app1":"soon"}}', '{"app1":1}'] as $body) {
        [$list, $http, $clock] = revlist_setup(['app1' => 1_800_000_000]);
        assertTrue($list->isRevoked('app1', 1_799_999_000), 'revoked with a good list');
        $http->routes['revocations'] = $body;
        $clock->advance(61); // fresh copy expired, refetch returns the bad body
        assertTrue($list->isRevoked('app1', 1_799_999_000), "last-known-good kept for body {$body}");
        // and with no last-known-good copy the bad body fails closed
        [$cold, $coldHttp] = revlist_setup([]);
        $coldHttp->routes['revocations'] = $body;
        assertThrows(RevocationUnavailableException::class, static function () use ($cold): void {
            $cold->isRevoked('app1', 1);
        });
    }
});

test('revocation: an empty URL is refused; disabled() is the explicit opt-out', function (): void {
    assertThrows(InvalidArgumentException::class, static function (): void {
        new RevocationList(new SwitchHttp(), new ArrayCache(), '');
    });
    $off = RevocationList::disabled();
    assertTrue($off->isDisabled());
    assertFalse($off->isRevoked('any', 1));
});

test('guard: unknown revocation status is 503, never allow', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $key = KeyPair::generate('key-1');
    $http = new SwitchHttp();
    $http->routes['jwks'] = (new Jwks([$key]))->toJson();
    $http->routes['revocations'] = '{"revocations":{}}';
    $cache = new ArrayCache($clock);
    $jwks = new JwksProvider($http, $cache, 'https://auth/jwks.json', 600, 86400, 60, 3, $clock);
    $jwks->current(); // warm the JWKS
    $http->mode = 'throw';
    $guard = new ResourceGuard($jwks, new RevocationList($http, $cache, 'https://auth/revocations', 60, 3, $clock), new ScopeMapper(), G_ISS, G_AUD, [], 30, $clock);
    $jwt = (new TokenBuilder($key, $clock))->issue(G_ISS, G_AUD, 'c', 'pharmacy:read', 600);

    $r = $guard->check('pharmacy/list', 'GET', 'Bearer ' . $jwt);
    assertSame(503, $r->status());
    assertSame('temporarily_unavailable', $r->error());
});

test('introspection and guard agree: iat == revoked_before is revoked (AS-14/SEC-22)', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock);
    $key = KeyPair::generate('k');
    $issuer = new Issuer($store, new ArrayKeyStore($key), G_ISS, G_AUD, 600, 3600, $clock);
    $secret = $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    $token = $issuer->issueToken('cli', $secret, ['grant_type' => 'client_credentials'])['access_token'];
    $svc->revokeTokens('cli', 'admin'); // same second as iat
    assertFalse($issuer->introspect($token)['active']);

    [$list] = revlist_setup($store->revocations());
    assertTrue($list->isRevoked('cli', $clock->now()));
});

test('disabling a client revokes its existing tokens (AS-05)', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock);
    $issuer = new Issuer($store, new ArrayKeyStore(KeyPair::generate('k')), G_ISS, G_AUD, 600, 3600, $clock);
    $secret = $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');
    $token = $issuer->issueToken('cli', $secret, ['grant_type' => 'client_credentials'])['access_token'];
    $clock->advance(5);
    $svc->setEnabled('cli', false, 'admin');
    assertSame($clock->now(), $store->revocations()['cli']);
    assertFalse($issuer->introspect($token)['active']);
});

test('deleting a client cannot erase its revocation while its tokens may live (AS-05)', function (): void {
    $clock = new FixedClock(1_800_000_000);
    $store = new ArrayAdminStore($clock);
    $svc = new AdminService($store, $clock, 3600);
    $svc->createClient('cli', 'C', null, ['a:read'], 600, 'admin');

    // enabled client: refused
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->deleteClient('cli', 'admin');
    });
    $svc->setEnabled('cli', false, 'admin');
    // disabled but tokens may still be valid: refused, revocation kept
    $clock->advance(3600);
    assertThrows(AdminException::class, static function () use ($svc): void {
        $svc->deleteClient('cli', 'admin');
    });
    assertTrue(isset($store->revocations()['cli']));
    // after max TTL + leeway: allowed
    $clock->advance(AdminService::LEEWAY);
    $svc->deleteClient('cli', 'admin');
    assertFalse($store->clientExists('cli'));
});
