<?php

declare(strict_types=1);

use AuthSign\Client\Cache\ArrayCache;
use AuthSign\Client\Http\HttpClient;
use AuthSign\Client\Http\HttpResponse;
use AuthSign\Client\TokenProvider;
use AuthSign\Guard\DenyReporter;
use AuthSign\Guard\GuardResult;
use AuthSign\Support\FixedClock;

/** The issuer's /guard/events as seen by the reporter: records posts, can be down or slow. */
final class DenySink implements HttpClient
{
    /** @var list<array{url:string,body:array,headers:array,timeout:int}> */
    public array $posts = [];
    public string $mode = 'ok'; // ok | down | throw | slow | 401
    public float $slowSeconds = 0.0;

    public function get(string $url, array $headers, int $timeoutSeconds): HttpResponse
    {
        return new HttpResponse(404, '{}');
    }

    public function post(string $url, string $body, array $headers, int $timeoutSeconds): HttpResponse
    {
        $this->posts[] = ['url' => $url, 'body' => json_decode($body, true), 'headers' => $headers, 'timeout' => $timeoutSeconds];
        if ($this->mode === 'throw') {
            throw new \RuntimeException('connection refused');
        }
        if ($this->mode === 'slow') {
            usleep((int) ($this->slowSeconds * 1e6));
            throw new \RuntimeException('timed out');
        }
        if ($this->mode === 'down') {
            return new HttpResponse(503, '{}');
        }
        if ($this->mode === '401') {
            return new HttpResponse(401, '{}');
        }

        return new HttpResponse(202, '{"accepted":1}');
    }
}

final class DenyTokens implements TokenProvider
{
    public array $asked = [];
    public int $forgotten = 0;
    public bool $fail = false;

    public function token(?string $scope = null): string
    {
        $this->asked[] = $scope;
        if ($this->fail) {
            throw new \RuntimeException('issuer down');
        }

        return 'reporter-token';
    }

    public function forget(?string $scope = null): void
    {
        $this->forgotten++;
    }
}

/** @return array{0:DenyReporter,1:DenySink,2:DenyTokens,3:ArrayCache,4:FixedClock} */
function deny_reporter(array $options = []): array
{
    $clock = new FixedClock(1_800_000_000);
    $cache = new ArrayCache($clock);
    $sink = new DenySink();
    $tokens = new DenyTokens();
    $reporter = new DenyReporter($sink, 'https://auth/guard/events', $tokens, $cache, $options + ['autoFlush' => false, 'api' => 'example-api', 'apiVersion' => 'v1'], $clock);

    return [$reporter, $sink, $tokens, $cache, $clock];
}

test('deny reporter: events carry only the allowed fields, client/jti only from a verified token', function (): void {
    [$guard, $builder] = guard_setup();
    [$reporter, $sink, $tokens] = deny_reporter();
    $guard->setDenyReporter($reporter);
    $jwt = $builder->issue(G_ISS, G_AUD, 'reporting', 'pharmacy:read', 600);

    $r1 = $guard->check('pharmacy/update', 'POST', 'Bearer ' . $jwt, '10.1.2.3');        // verified, wrong scope
    $r2 = $guard->check('pharmacy/list?id=123&name=x', 'GET', 'Bearer not.a.token', 'junk'); // unverified
    $r3 = $guard->check('pharmacy/list', 'GET', null, '10.1.2.4');                          // no token
    $ok = $guard->check('pharmacy/list', 'GET', 'Bearer ' . $jwt, '10.1.2.5');               // allowed: not reported
    assertSame([403, 401, 401], [$r1->status(), $r2->status(), $r3->status()]);
    assertTrue($ok->allowed());
    assertSame(3, $reporter->pending());
    assertSame([], $sink->posts, 'nothing is sent during the request');

    assertTrue($reporter->flush());
    assertSame(1, count($sink->posts));
    $post = $sink->posts[0];
    assertSame(['reporter-token' => true], ['reporter-token' => strpos($post['headers']['Authorization'], 'reporter-token') !== false]);
    assertSame([DenyReporter::SCOPE], $tokens->asked);
    assertSame(1, $post['timeout']);
    assertSame(['api', 'api_version', 'dropped', 'events'], array_keys($post['body']));
    assertSame('example-api', $post['body']['api']);
    $e = $post['body']['events'];
    assertSame(['at', 'client_id', 'reason', 'route', 'method', 'required_scope', 'ip', 'jti'], array_keys($e[0]));
    assertSame('reporting', $e[0]['client_id']);
    assertSame('insufficient_scope', $e[0]['reason']);
    assertSame('pharmacy:write', $e[0]['required_scope']);
    assertSame('10.1.2.3', $e[0]['ip']);
    assertTrue(is_string($e[0]['jti']) && $e[0]['jti'] !== '');
    // Unverified token: no client id, no jti, no query string, no invalid IP.
    assertSame(null, $e[1]['client_id']);
    assertSame(null, $e[1]['jti']);
    assertSame('token_invalid', $e[1]['reason']);
    assertSame('pharmacy/list', $e[1]['route']);
    assertSame(null, $e[1]['ip']);
    assertSame('missing_token', $e[2]['reason']);
    $raw = json_encode($post['body']);
    assertFalse(strpos($raw, $jwt) !== false, 'the token is never sent');
    assertFalse(strpos($raw, 'not.a.token') !== false);
    assertFalse(strpos($raw, 'id=123') !== false);
    assertSame(0, $reporter->pending());
});

test('deny reporter: an issuer that is down, throws or is slow never changes the decision', function (): void {
    foreach (['down', 'throw', 'slow', '401'] as $mode) {
        [$guard, $builder] = guard_setup();
        [$reporter, $sink, $tokens] = deny_reporter();
        $sink->mode = $mode;
        $sink->slowSeconds = 0.05;
        $guard->setDenyReporter($reporter);
        $jwt = $builder->issue(G_ISS, G_AUD, 'reporting', 'pharmacy:read', 600);
        assertSame(403, $guard->check('pharmacy/update', 'POST', 'Bearer ' . $jwt, '10.0.0.1')->status(), $mode);
        assertTrue($guard->check('pharmacy/list', 'GET', 'Bearer ' . $jwt, '10.0.0.1')->allowed(), $mode);
        assertFalse($reporter->flush(), $mode);
        assertSame(1, $reporter->dropped(), $mode);
        assertSame(403, $guard->check('pharmacy/update', 'POST', 'Bearer ' . $jwt, '10.0.0.1')->status(), $mode);
    }
    // A token provider that throws is the same: dropped, decision unchanged.
    [$guard] = guard_setup();
    [$reporter, , $tokens] = deny_reporter();
    $tokens->fail = true;
    $guard->setDenyReporter($reporter);
    assertSame(401, $guard->check('pharmacy/list', 'GET', null, null)->status());
    assertFalse($reporter->flush());
    assertSame(1, $reporter->dropped());
});

test('deny reporter: after a failed send it backs off instead of calling a dead issuer per request', function (): void {
    [$reporter, $sink, , , $clock] = deny_reporter(['backoff' => 30]);
    $deny = GuardResult::deny(401, 'invalid_request', 'x')->withReason('missing_token');
    $sink->mode = 'throw';
    $reporter->report($deny, 'a/b', 'GET', null);
    $reporter->flush();
    $sink->mode = 'ok';
    $reporter->report($deny, 'a/b', 'GET', null);
    assertFalse($reporter->flush());
    assertSame(1, count($sink->posts), 'no call while backing off');
    $clock->advance(31);
    $reporter->report($deny, 'a/b', 'GET', null);
    assertTrue($reporter->flush());
    assertSame(2, count($sink->posts));
    assertSame(2, $sink->posts[1]['body']['dropped'], 'the dropped count travels with the next batch');
    $reporter->report($deny, 'a/b', 'GET', null);
    $reporter->flush();
    assertSame(0, $sink->posts[2]['body']['dropped']);
});

test('deny reporter: per-request batch cap and per-minute rate cap drop with a counter', function (): void {
    [$reporter, $sink, , $cache, $clock] = deny_reporter(['maxBatch' => 3, 'maxPerMinute' => 5]);
    $deny = GuardResult::deny(401, 'invalid_request', 'x')->withReason('missing_token');
    for ($i = 0; $i < 10; $i++) {
        $reporter->report($deny, 'a/b', 'GET', null);
    }
    assertSame(3, $reporter->pending());
    assertSame(7, $reporter->dropped());
    $reporter->flush();
    for ($i = 0; $i < 10; $i++) {
        $reporter->report($deny, 'a/b', 'GET', null);
    }
    assertSame(2, $reporter->pending(), 'only 5 per minute in total');
    $clock->advance(60);
    $reporter->flush();
    $reporter->report($deny, 'a/b', 'GET', null);
    assertSame(1, $reporter->pending(), 'a new window');
    // allowed results are ignored; unknown reasons are normalised
    $reporter->report(GuardResult::allow(), 'a/b', 'GET', null);
    $reporter->report(GuardResult::deny(400, 'x', 'y')->withReason('<script>'), 'a/b', 'GET', null);
    assertSame(2, $reporter->pending());
    $reporter->flush();
    $last = end($sink->posts)['body']['events'];
    assertSame('guard_error', $last[1]['reason']);
    assertTrue(DenyReporter::MAX_BATCH <= 100);
});

test('deny reporter: route keys never carry a query string or odd characters', function (): void {
    assertSame('orders/item/view', DenyReporter::routeKey('Orders/Item/View?id=5#x'));
    assertSame('a/bx', DenyReporter::routeKey("a/b\n<x>"), 'stripped, not kept');
    assertSame(190, strlen(DenyReporter::routeKey(str_repeat('a', 500))));
});

test('filter: denyReporter is off by default and, when set, reports without changing the answer', function (): void {
    [$guard, $builder] = guard_setup();
    $jwt = $builder->issue(G_ISS, G_AUD, 'reporting', 'pharmacy:read', 600);
    // off by default
    $filter = new \AuthSign\Yii\ClientTokenFilter(ctf_config());
    assertSame(null, $filter->denyReporter);

    [$reporter, $sink] = deny_reporter();
    $sink->mode = 'throw';
    $guard->setDenyReporter($reporter);
    [$ok, $status] = ctf_run('POST', ['X-Client-Token' => 'Bearer ' . $jwt], 'pharmacy/update', $guard);
    assertFalse($ok);
    assertSame(403, $status);
    assertSame(1, $reporter->pending());
    $reporter->flush();
    [$ok] = ctf_run('GET', ['X-Client-Token' => 'Bearer ' . $jwt], 'pharmacy/list', $guard);
    assertTrue($ok);

    // config validation
    assertThrows(\yii\base\InvalidConfigException::class, static function (): void {
        new \AuthSign\Yii\ClientTokenFilter(ctf_config(['denyReporter' => ['url' => 'https://auth/guard/events']]));
    });
    assertThrows(\yii\base\InvalidConfigException::class, static function (): void {
        new \AuthSign\Yii\ClientTokenFilter(ctf_config(['denyReporter' => ['url' => 'http://auth/guard/events', 'tokenProvider' => new DenyTokens()]]));
    });
});
