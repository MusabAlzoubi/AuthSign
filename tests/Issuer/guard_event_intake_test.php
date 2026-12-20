<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Client;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Issuer\GuardEventIntake;
use AuthSign\Issuer\GuardEventStore;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\RateLimiter;
use AuthSign\Issuer\Repository\ArrayClientRepository;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\KeyPair;
use AuthSign\Support\FixedClock;

final class MemoryGuardEvents implements GuardEventStore
{
    /** @var list<array<string,mixed>> */
    public array $rows = [];

    public function store(string $reporter, string $api, string $apiVersion, int $receivedAt, array $events): void
    {
        foreach ($events as $e) {
            $this->rows[] = ['reporter' => $reporter, 'api' => $api, 'api_version' => $apiVersion, 'received_at' => $receivedAt] + $e;
        }
    }

    public function purge(int $before, int $batch = 5000): int
    {
        return 0;
    }
}

/** @return array{0:GuardEventIntake,1:MemoryGuardEvents,2:Issuer,3:ArrayClientRepository,4:array} */
function intake_setup(int $limit = 100): array
{
    $clock = new FixedClock(1_800_000_000);
    $repo = new ArrayClientRepository();
    $repo->add(new Client('gateway', ['authsign/guard/report'], 600), [Secret::hash('gw-secret-value')]);
    $repo->add(new Client('plain', ['orders:read'], 600), [Secret::hash('plain-secret-value')]);
    $issuer = new Issuer($repo, new ArrayKeyStore(KeyPair::generate('k1')), 'https://auth.example.internal', 'example-api', 600, 3600, $clock);
    $store = new MemoryGuardEvents();
    $log = new ArrayObject();
    $intake = new GuardEventIntake($issuer, $repo, $store, new RateLimiter(new ArrayCache($clock), $limit, 60, $clock, 'gd.'), static function (string $e, array $c) use ($log): void {
        $log[] = [$e, $c];
    }, $clock);

    return [$intake, $store, $issuer, $repo, $log];
}

function intake_token(Issuer $issuer, string $id, string $secret): string
{
    return $issuer->issueToken($id, $secret, ['grant_type' => 'client_credentials'])['access_token'];
}

function intake_event(array $over = []): array
{
    return array_merge(['at' => 1_800_000_000 - 5, 'client_id' => 'caller-app', 'reason' => 'insufficient_scope', 'route' => 'orders/item/update', 'method' => 'POST', 'required_scope' => 'orders:write', 'ip' => '10.0.0.7', 'jti' => 'abc_DEF-123'], $over);
}

function intake_status(callable $fn): string
{
    try {
        $fn();
    } catch (OAuthException $e) {
        return $e->status() . ' ' . $e->error();
    }

    return 'ok';
}

test('guard events: a reporting token with the scope stores exactly the listed fields', function (): void {
    [$intake, $store, $issuer] = intake_setup();
    $tok = intake_token($issuer, 'gateway', 'gw-secret-value');
    $body = json_encode(['api' => 'example-api', 'api_version' => 'v1', 'dropped' => 0, 'events' => [intake_event(), intake_event(['client_id' => null, 'jti' => null, 'reason' => 'missing_token', 'required_scope' => null, 'ip' => null])]]);
    assertSame(['accepted' => 2], $intake->accept('10.9.9.9', 'Bearer ' . $tok, 'application/json; charset=utf-8', $body));
    assertSame(2, count($store->rows));
    assertSame('gateway', $store->rows[0]['reporter']);
    assertSame(['reporter', 'api', 'api_version', 'received_at', 'at', 'client_id', 'reason', 'route', 'method', 'required_scope', 'ip', 'jti'], array_keys($store->rows[0]));
    assertSame(null, $store->rows[1]['client_id']);
});

test('guard events: no token, a bad token, a token without the scope or of a disabled client are refused', function (): void {
    [$intake, $store, $issuer, $repo, $log] = intake_setup();
    $body = json_encode(['events' => [intake_event()]]);
    assertSame('401 invalid_token', intake_status(fn () => $intake->accept('1.1.1.1', null, 'application/json', $body)));
    assertSame('401 invalid_token', intake_status(fn () => $intake->accept('1.1.1.1', 'Bearer a.b.c', 'application/json', $body)));
    assertSame('401 invalid_token', intake_status(fn () => $intake->accept('1.1.1.1', 'Basic Z3c6eA==', 'application/json', $body)));
    $plain = intake_token($issuer, 'plain', 'plain-secret-value');
    assertSame('403 insufficient_scope', intake_status(fn () => $intake->accept('1.1.1.1', 'Bearer ' . $plain, 'application/json', $body)));
    $tok = intake_token($issuer, 'gateway', 'gw-secret-value');
    $repo->add(new Client('gateway', ['authsign/guard/report'], 600, false), [Secret::hash('gw-secret-value')]);
    assertSame('401 invalid_token', intake_status(fn () => $intake->accept('1.1.1.1', 'Bearer ' . $tok, 'application/json', $body)));
    assertSame([], $store->rows);
    assertSame(5, count($log));
    assertSame('guard_events_denied', $log[0][0]);
});

test('guard events: strict validation rejects the whole batch', function (): void {
    [$intake, $store, $issuer] = intake_setup(1000);
    $tok = 'Bearer ' . intake_token($issuer, 'gateway', 'gw-secret-value');
    $bad = [
        'not json' => 'nope',
        'a list' => '[1,2]',
        'unknown envelope key' => json_encode(['events' => [intake_event()], 'headers' => ['x' => 'y']]),
        'no events' => json_encode(['events' => []]),
        'too many' => json_encode(['events' => array_fill(0, 101, intake_event())]),
        'token field' => json_encode(['events' => [intake_event(['token' => 'eyJ.x.y'])]]),
        'authorization field' => json_encode(['events' => [intake_event(['authorization' => 'Bearer x'])]]),
        'body field' => json_encode(['events' => [intake_event(['body' => '{}'])]]),
        'url with query' => json_encode(['events' => [intake_event(['route' => 'orders/item?id=5'])]]),
        'route with spaces' => json_encode(['events' => [intake_event(['route' => 'orders item'])]]),
        'unknown reason' => json_encode(['events' => [intake_event(['reason' => 'because'])]]),
        'bad method' => json_encode(['events' => [intake_event(['method' => 'TRACE'])]]),
        'bad ip' => json_encode(['events' => [intake_event(['ip' => '10.0.0.999'])]]),
        'bad jti' => json_encode(['events' => [intake_event(['jti' => str_repeat('a', 65)])]]),
        'bad scope' => json_encode(['events' => [intake_event(['required_scope' => 'Orders Write'])]]),
        'bad client' => json_encode(['events' => [intake_event(['client_id' => '<b>x</b>'])]]),
        'too old' => json_encode(['events' => [intake_event(['at' => 1_800_000_000 - 2 * 86400])]]),
        'in the future' => json_encode(['events' => [intake_event(['at' => 1_800_000_000 + 3600])]]),
        'at as string' => json_encode(['events' => [intake_event(['at' => '1800000000'])]]),
        'missing route' => json_encode(['events' => [array_diff_key(intake_event(), ['route' => 1])]]),
        'nested value' => json_encode(['events' => [intake_event(['client_id' => ['a' => ['b' => 1]]])]]),
        'negative dropped' => json_encode(['dropped' => -1, 'events' => [intake_event()]]),
        'bad api' => json_encode(['api' => 'a b', 'events' => [intake_event()]]),
    ];
    foreach ($bad as $name => $body) {
        assertSame('400 invalid_request', intake_status(fn () => $intake->accept('1.1.1.1', $tok, 'application/json', $body)), $name);
    }
    assertSame('415 invalid_request', intake_status(fn () => $intake->accept('1.1.1.1', $tok, 'text/plain', json_encode(['events' => [intake_event()]]))));
    assertSame('413 invalid_request', intake_status(fn () => $intake->accept('1.1.1.1', $tok, 'application/json', str_repeat(' ', GuardEventIntake::MAX_BODY + 1))));
    assertSame([], $store->rows);
});

test('guard events: per-client rate limit and the dropped counter is logged', function (): void {
    [$intake, $store, $issuer, , $log] = intake_setup(2);
    $tok = 'Bearer ' . intake_token($issuer, 'gateway', 'gw-secret-value');
    $body = json_encode(['dropped' => 7, 'events' => [intake_event()]]);
    $intake->accept('1.1.1.1', $tok, 'application/json', $body);
    $intake->accept('1.1.1.1', $tok, 'application/json', $body);
    assertSame('429 temporarily_unavailable', intake_status(fn () => $intake->accept('1.1.1.1', $tok, 'application/json', $body)));
    assertSame(2, count($store->rows));
    $dropped = array_values(array_filter((array) $log, static fn ($l) => $l[0] === 'guard_events_dropped'));
    assertSame(7, $dropped[0][1]['dropped']);
});
