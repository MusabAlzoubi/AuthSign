<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Client\CachingTokenClient;
use AuthSign\Client\Exception\TokenRequestException;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\Http\HttpResponse;
use AuthSign\Client\Lock;
use AuthSign\Support\FixedClock;

/** A scripted HTTP transport that counts calls and records the last request. */
final class FakeHttp implements HttpClient
{
    /** @var HttpResponse[] */
    public array $queue = [];
    public int $calls = 0;
    public string $lastBody = '';
    /** @var array<string,string> */
    public array $lastHeaders = [];

    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        return $this->post($url, '', $headers, $timeoutSeconds);
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        $this->calls++;
        $this->lastBody = $body;
        $this->lastHeaders = $headers;
        if ($this->queue === []) {
            return new HttpResponse(500, '{}');
        }

        return array_shift($this->queue);
    }
}

/** A lock that records how often it was taken, to prove single-flight. */
final class SpyLock implements Lock
{
    public int $acquired = 0;
    public int $released = 0;

    public function acquire(string $key, int $timeoutSeconds): bool
    {
        $this->acquired++;
        return true;
    }

    public function release(string $key): void
    {
        $this->released++;
    }
}

function tokenBody(string $token, int $expiresIn): HttpResponse
{
    return new HttpResponse(200, json_encode([
        'access_token' => $token,
        'token_type' => 'Bearer',
        'expires_in' => $expiresIn,
        'scope' => 'hakeemi:read',
    ]));
}

test('first call fetches, second call is served from cache', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('TOKEN-1', 600);
    $clock = new FixedClock(1_000_000);
    $client = new CachingTokenClient($http, new ArrayCache($clock), 'https://auth/token', 'cid', 'secret', 'hakeemi:read', 60, 3, null, $clock);

    assertSame('TOKEN-1', $client->token());
    assertSame('TOKEN-1', $client->token());
    assertSame(1, $http->calls, 'second call hit the cache, not the network');
});

test('sends client_credentials with Basic auth and the scope', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('T', 600);
    $client = new CachingTokenClient($http, new ArrayCache(), 'https://auth/token', 'my-id', 'my-secret', 'hakeemi:read certificate:read');

    $client->token();
    assertTrue(strpos($http->lastBody, 'grant_type=client_credentials') !== false);
    assertTrue(strpos($http->lastBody, 'scope=') !== false);
    assertSame('Basic ' . base64_encode('my-id:my-secret'), $http->lastHeaders['Authorization']);
});

test('renews shortly before expiry (refreshSkew)', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('OLD', 600);
    $http->queue[] = tokenBody('NEW', 600);
    $clock = new FixedClock(1_000_000);
    $client = new CachingTokenClient($http, new ArrayCache($clock), 'https://auth/token', 'cid', 'secret', '', 60, 3, null, $clock);

    assertSame('OLD', $client->token());
    $clock->set(1_000_000 + 600 - 59); // inside the 60s refresh window
    assertSame('NEW', $client->token());
    assertSame(2, $http->calls);
});

test('a still-fresh token is not renewed', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('ONLY', 600);
    $clock = new FixedClock(1_000_000);
    $client = new CachingTokenClient($http, new ArrayCache($clock), 'https://auth/token', 'cid', 'secret', '', 60, 3, null, $clock);

    assertSame('ONLY', $client->token());
    $clock->set(1_000_000 + 500); // well before the refresh window
    assertSame('ONLY', $client->token());
    assertSame(1, $http->calls);
});

test('forget() forces a fresh fetch', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('A', 600);
    $http->queue[] = tokenBody('B', 600);
    $client = new CachingTokenClient($http, new ArrayCache(), 'https://auth/token', 'cid', 'secret');

    assertSame('A', $client->token());
    $client->forget();
    assertSame('B', $client->token());
    assertSame(2, $http->calls);
});

test('the lock is taken only when a refresh is needed', function (): void {
    $http = new FakeHttp();
    $http->queue[] = tokenBody('T', 600);
    $lock = new SpyLock();
    $clock = new FixedClock(1_000_000);
    $client = new CachingTokenClient($http, new ArrayCache($clock), 'https://auth/token', 'cid', 'secret', '', 60, 3, $lock, $clock);

    $client->token();          // fetch -> lock taken once
    $client->token();          // cache hit -> no lock
    assertSame(1, $lock->acquired);
    assertSame(1, $lock->released);
});

test('an error response raises TokenRequestException', function (): void {
    $http = new FakeHttp();
    $http->queue[] = new HttpResponse(401, '{"error":"invalid_client"}');
    $client = new CachingTokenClient($http, new ArrayCache(), 'https://auth/token', 'cid', 'bad');

    assertThrows(TokenRequestException::class, static function () use ($client): void {
        $client->token();
    });
});

test('a malformed token body raises TokenRequestException', function (): void {
    $http = new FakeHttp();
    $http->queue[] = new HttpResponse(200, '{"not":"a token"}');
    $client = new CachingTokenClient($http, new ArrayCache(), 'https://auth/token', 'cid', 'secret');

    assertThrows(TokenRequestException::class, static function () use ($client): void {
        $client->token();
    });
});
