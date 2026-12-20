<?php

declare(strict_types=1);

use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Admin\TokenAdmin;
use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Guard\JwksProvider;
use AuthSign\Guard\ResourceGuard;
use AuthSign\Guard\RevocationList;
use AuthSign\Guard\RevocationUnavailableException;
use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Client;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\Repository\ArrayClientRepository;
use AuthSign\Issuer\Repository\ArrayIssuedTokenStore;
use AuthSign\Issuer\Secret;
use AuthSign\Issuer\TokenEndpoint;
use AuthSign\Jwt\KeyPair;
use AuthSign\Scope\ScopeMapper;
use AuthSign\Support\FixedClock;

/**
 * Per-token (jti) revocation, end to end: issue → record → revoke in the dashboard
 * core → the guard denies after its next refresh → introspection says inactive.
 */
function jti_setup(int $cap = 1000): array
{
    $clock = new FixedClock(1_800_000_000);
    $key = KeyPair::generate('k-jti');
    $repo = new ArrayClientRepository();
    $repo->add(new Client('app-a', ['adt:read'], 600, true, null), [Secret::hash('secret-a-123456')]);
    $repo->add(new Client('app-b', ['adt:read'], 600, true, null), [Secret::hash('secret-b-123456')]);
    $tokens = new ArrayIssuedTokenStore();
    $issuer = new Issuer($repo, new ArrayKeyStore($key), 'https://iss', 'aud', 600, 3600, $clock, $tokens);
    $cache = new ArrayCache($clock);
    $endpoint = new TokenEndpoint(
        $issuer,
        new RateLimiter($cache, 1000, 60, $clock, 'ip.'),
        new RateLimiter($cache, 1000, 60, $clock, 'ok.'),
        new RateLimiter($cache, 1000, 60, $clock, 'f.'),
        null,
        $tokens
    );
    $http = new SwitchHttp();
    $http->routes['jwks'] = json_encode($issuer->jwks());
    $http->routes['revocations'] = json_encode($issuer->revocations());
    $gcache = new ArrayCache($clock);
    $guard = new ResourceGuard(
        new JwksProvider($http, $gcache, 'https://iss/jwks', 300, 86400, 60, 3, $clock),
        new RevocationList($http, $gcache, 'https://iss/revocations', 60, 3, $clock),
        new ScopeMapper(),
        'https://iss',
        'aud',
        [],
        30,
        $clock
    );
    $audit = new ArrayAdminStore($clock);
    $admin = new TokenAdmin($tokens, $audit, $cap, $clock);

    return compact('clock', 'issuer', 'endpoint', 'tokens', 'http', 'guard', 'admin', 'audit');
}

function jti_of(string $token): string
{
    return (string) json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true)['jti'];
}

test('jti revocation: issue → revoke → guard denies after refresh → introspection inactive', function (): void {
    $s = jti_setup();
    $t1 = $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token'];
    $t2 = $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token'];
    $row = $s['tokens']->findToken(jti_of($t1));
    assertSame('app-a', $row['client_id']);
    assertSame('adt:read', $row['scope']);
    assertSame('10.0.0.1', $row['ip']);
    assertSame(1_800_000_000 + 600, $row['expires_at']);
    foreach ($s['tokens']->all() as $r) {
        assertFalse(strpos(json_encode($r), $t1) !== false, 'the token string is never stored');
    }

    assertTrue($s['guard']->check('adt/admission/list', 'GET', 'Bearer ' . $t1)->allowed());
    $s['admin']->revoke(jti_of($t1), 'alice', 'laptop stolen');
    assertSame(['alice'], array_column(array_filter($s['audit']->recentAudit(5), static function ($r) { return $r['event'] === 'token_revoked'; }), 'actor'));
    assertFalse($s['issuer']->introspect($t1)['active'], 'introspection: inactive at once');
    assertTrue($s['issuer']->introspect($t2)['active'], 'other tokens of the client stay valid');

    // The issuer publishes it; the guard still has its cached copy until the poll interval.
    $doc = $s['issuer']->revocations();
    assertSame([jti_of($t1) => 1_800_000_600], $doc['revoked_jtis']);
    $s['http']->routes['revocations'] = json_encode($doc);
    assertTrue($s['guard']->check('adt/admission/list', 'GET', 'Bearer ' . $t1)->allowed(), 'cached for ≤ 60 s');
    $s['clock']->advance(61);
    $r = $s['guard']->check('adt/admission/list', 'GET', 'Bearer ' . $t1);
    assertFalse($r->allowed());
    assertSame(401, $r->status());
    assertTrue($s['guard']->check('adt/admission/list', 'GET', 'Bearer ' . $t2)->allowed());

    // Once the token has expired it leaves the published list.
    $s['clock']->advance(700);
    assertSame([], $s['issuer']->revocations()['revoked_jtis']);
});

test('jti revocation: a write failure issues no token (fail closed)', function (): void {
    $s = jti_setup();
    $s['tokens']->failWrites = true;
    assertThrows(\RuntimeException::class, function () use ($s): void {
        $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials']);
    });
    assertSame([], $s['tokens']->all());
});

test('jti revocation: reason required, unknown/expired/already revoked refused', function (): void {
    $s = jti_setup();
    $t = $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token'];
    assertThrows(AdminException::class, function () use ($s, $t): void { $s['admin']->revoke(jti_of($t), 'alice', '   '); });
    assertThrows(AdminException::class, function () use ($s): void { $s['admin']->revoke('nope', 'alice', 'x'); });
    assertThrows(AdminException::class, function () use ($s): void { $s['admin']->revoke("' OR 1=1 --", 'alice', 'x'); });
    $s['admin']->revoke(jti_of($t), 'alice', 'x');
    assertThrows(AdminException::class, function () use ($s, $t): void { $s['admin']->revoke(jti_of($t), 'alice', 'again'); });
    $t2 = $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token'];
    $s['clock']->advance(601);
    assertThrows(AdminException::class, function () use ($s, $t2): void { $s['admin']->revoke(jti_of($t2), 'alice', 'late'); });
});

test('jti revocation: the denylist cap refuses further revokes and drops nothing', function (): void {
    $s = jti_setup(2);
    $jtis = [];
    for ($i = 0; $i < 3; $i++) {
        $jtis[] = jti_of($s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token']);
    }
    $s['admin']->revoke($jtis[0], 'alice', 'r');
    $s['admin']->revoke($jtis[1], 'alice', 'r');
    try {
        $s['admin']->revoke($jtis[2], 'alice', 'r');
        throw new RuntimeException('expected the cap to refuse');
    } catch (AdminException $e) {
        assertTrue(strpos($e->getMessage(), 'Revoke all tokens of the client instead') !== false, $e->getMessage());
    }
    assertSame(2, count($s['issuer']->revocations()['revoked_jtis']), 'nothing dropped, nothing added');
    assertFalse($s['tokens']->isRevoked($jtis[2]));
    // When revoked tokens expire, room frees up.
    $s['clock']->advance(601);
    $t = $s['endpoint']->token('10.0.0.1', 'app-a', 'secret-a-123456', ['grant_type' => 'client_credentials'])['access_token'];
    $s['admin']->revoke(jti_of($t), 'alice', 'r');
    assertSame(5000, TokenAdmin::clampCap(999999));
});

test('jti revocation: old-format documents and caches still work; bad jti lists are a failed fetch', function (): void {
    [$list, $http, $clock] = revlist_setup(['app1' => 1_800_000_000]);
    assertTrue($list->isRevoked('app1', 1_799_999_000, 'any'));
    assertFalse($list->isJtiRevoked('any'), 'no revoked_jtis field: nothing revoked by jti');

    // A copy cached by the previous version (a bare client map) is still honoured.
    $clock2 = new FixedClock(1_800_000_000);
    $cache = new ArrayCache($clock2);
    $cache->set('authsign.revocations.stale', ['app9' => 1_800_000_000], 3600);
    $http2 = new SwitchHttp();
    $http2->mode = 'throw';
    $http2->routes['revocations'] = '{}';
    $old = new RevocationList($http2, $cache, 'https://auth/oauth/revocations', 60, 3, $clock2);
    assertTrue($old->isRevoked('app9', 1_799_000_000, 'x'));

    foreach ([
        ['revocations' => [], 'revoked_jtis' => 'nope'],
        ['revocations' => [], 'revoked_jtis' => ['j1' => 'soon']],
        ['revocations' => [], 'revoked_jtis' => [str_repeat('a', 65) => 1]],
        ['revocations' => [], 'revoked_jtis' => array_fill_keys(array_map(static function ($i) { return 'j' . $i; }, range(1, RevocationList::MAX_JTIS + 1)), 1)],
    ] as $bad) {
        $h = new SwitchHttp();
        $h->routes['revocations'] = json_encode($bad);
        $l = new RevocationList($h, new ArrayCache(new FixedClock(1)), 'https://auth/oauth/revocations', 60, 3, new FixedClock(1));
        assertThrows(RevocationUnavailableException::class, function () use ($l): void { $l->isJtiRevoked('j1'); }, 'fail closed');
    }
    // An empty list may be [] or {}; an all-digit jti works.
    $h = new SwitchHttp();
    $h->routes['revocations'] = '{"revocations":[],"revoked_jtis":{"12345":1800000600}}';
    $l = new RevocationList($h, new ArrayCache(new FixedClock(1)), 'https://auth/oauth/revocations', 60, 3, new FixedClock(1));
    assertTrue($l->isJtiRevoked('12345'));
    assertFalse($l->isJtiRevoked('123456'));
});

test('jti revocation: an issuer without a token store keeps the old document exactly', function (): void {
    $repo = new ArrayClientRepository();
    $repo->add(new Client('app-a', ['adt:read'], 600, true, 5), []);
    $issuer = new Issuer($repo, new ArrayKeyStore(KeyPair::generate('k')), 'https://iss', 'aud');
    assertSame(['revocations' => ['app-a' => 5]], $issuer->revocations());
});
