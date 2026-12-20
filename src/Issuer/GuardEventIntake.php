<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

use AuthSign\Guard\DenyReporter;
use AuthSign\Issuer\Exception\OAuthException;
use AuthSign\Scope\Scope;
use AuthSign\Support\Clock;
use AuthSign\Support\SystemClock;

/**
 * POST /guard/events: accepts a batch of denials from an API guard's DenyReporter.
 *
 * The caller authenticates with a Bearer token from THIS issuer that is active
 * (signature, audience, expiry, client and per-token revocation, as introspection),
 * whose client is enabled and that carries the scope DenyReporter::SCOPE. Requests
 * are rate limited per reporting client. The body is validated strictly: unknown
 * keys, extra fields or a bad value reject the whole batch, so nothing that is not
 * on the list (a token, a header, a URL with a query string, a body) is ever stored.
 */
final class GuardEventIntake
{
    public const MAX_BODY = 65536;
    public const MAX_EVENTS = DenyReporter::MAX_BATCH;
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
    /** How far back an event may be dated (a guard that buffered through an outage). */
    public const MAX_AGE = 86400;

    private const ENVELOPE = ['api', 'api_version', 'dropped', 'events'];
    private const FIELDS = ['at', 'client_id', 'reason', 'route', 'method', 'required_scope', 'ip', 'jti'];

    private Issuer $issuer;
    private ClientRepository $clients;
    private GuardEventStore $store;
    private RateLimiter $limiter;
    /** @var callable(string,array<string,mixed>):void */
    private $events;
    private Clock $clock;
    private ?RateLimiter $ipLimiter;

    public function __construct(Issuer $issuer, ClientRepository $clients, GuardEventStore $store, RateLimiter $limiter, ?callable $events = null, ?Clock $clock = null, ?RateLimiter $ipLimiter = null)
    {
        $this->ipLimiter = $ipLimiter;
        $this->issuer = $issuer;
        $this->clients = $clients;
        $this->store = $store;
        $this->limiter = $limiter;
        $this->events = $events ?? static function (): void {
        };
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @return array{accepted:int}
     * @throws OAuthException 400 invalid_request, 401 invalid_token, 403 insufficient_scope, 413, 415, 429
     */
    public function accept(string $ip, ?string $authorization, string $contentType, string $body): array
    {
        if ($this->ipLimiter !== null && !$this->ipLimiter->hit($ip)) {
            ($this->events)('rate_limited', ['ip' => $ip, 'limit' => 'guard_events_ip']);
            throw OAuthException::tooManyRequests();
        }
        $reporter = $this->authenticate($ip, $authorization);
        if (!$this->limiter->hit($reporter)) {
            ($this->events)('rate_limited', ['client_id' => $reporter, 'ip' => $ip, 'limit' => 'guard_events']);
            throw OAuthException::tooManyRequests();
        }
        if (strlen($body) > self::MAX_BODY) {
            throw (new OAuthException('invalid_request', 'The batch is too large.', 413))->because('too_large');
        }
        if (strtolower(trim(explode(';', $contentType)[0])) !== 'application/json') {
            throw (new OAuthException('invalid_request', 'Send application/json.', 415))->because('content_type');
        }
        [$api, $version, $dropped, $events] = $this->validate($body);

        $this->store->store($reporter, $api, $version, $this->clock->now(), $events);
        if ($dropped > 0) {
            ($this->events)('guard_events_dropped', ['client_id' => $reporter, 'ip' => $ip, 'dropped' => $dropped, 'api' => $api]);
        }

        return ['accepted' => count($events)];
    }

    private function authenticate(string $ip, ?string $authorization): string
    {
        $token = null;
        if ($authorization !== null && preg_match('/^Bearer\s+([A-Za-z0-9._~+\/-]+=*)\s*$/i', $authorization, $m) === 1) {
            $token = $m[1];
        }
        $info = $token !== null ? $this->issuer->introspect($token) : ['active' => false];
        if (($info['active'] ?? false) !== true) {
            ($this->events)('guard_events_denied', ['ip' => $ip, 'error' => 'invalid_token', 'reason' => $token === null ? 'missing_token' : 'token_invalid']);
            throw (new OAuthException('invalid_token', 'A valid reporting token is required.', 401))->because($token === null ? 'missing_token' : 'token_invalid');
        }
        $clientId = (string) ($info['client_id'] ?? '');
        $client = $this->clients->find($clientId);
        if ($client === null || !$client->isEnabled()) {
            ($this->events)('guard_events_denied', ['client_id' => $clientId, 'ip' => $ip, 'error' => 'invalid_token', 'reason' => 'client_disabled']);
            throw (new OAuthException('invalid_token', 'A valid reporting token is required.', 401))->because('client_disabled');
        }
        if (!in_array(DenyReporter::SCOPE, Scope::fromString((string) ($info['scope'] ?? ''))->toArray(), true)) {
            ($this->events)('guard_events_denied', ['client_id' => $clientId, 'ip' => $ip, 'error' => 'insufficient_scope', 'reason' => 'scope_missing']);
            throw (new OAuthException('insufficient_scope', 'The token lacks the scope ' . DenyReporter::SCOPE . '.', 403))->because('scope_missing');
        }

        return $clientId;
    }

    /**
     * @return array{0:string,1:string,2:int,3:list<array<string,mixed>>}
     */
    private function validate(string $body): array
    {
        $doc = json_decode($body, true, 4);
        if (!is_array($doc) || $doc === [] || array_keys($doc) === range(0, count($doc) - 1)) {
            throw self::bad('The body must be a JSON object.');
        }
        if (array_diff(array_keys($doc), self::ENVELOPE) !== []) {
            throw self::bad('Unknown field in the batch.');
        }
        $api = $doc['api'] ?? '';
        $version = $doc['api_version'] ?? '';
        $dropped = $doc['dropped'] ?? 0;
        if (!is_string($api) || preg_match('/^[A-Za-z0-9._-]{0,64}$/', $api) !== 1) {
            throw self::bad('Invalid api.');
        }
        if (!is_string($version) || preg_match('/^[A-Za-z0-9._-]{0,32}$/', $version) !== 1) {
            throw self::bad('Invalid api_version.');
        }
        if (!is_int($dropped) || $dropped < 0 || $dropped > 1000000000) {
            throw self::bad('Invalid dropped.');
        }
        $events = $doc['events'] ?? null;
        if (!is_array($events) || $events === [] || count($events) > self::MAX_EVENTS || array_keys($events) !== range(0, count($events) - 1)) {
            throw self::bad('events must be a list of 1 to ' . self::MAX_EVENTS . ' items.');
        }
        $now = $this->clock->now();
        $out = [];
        foreach ($events as $i => $e) {
            $out[] = $this->event($e, $i, $now);
        }

        return [$api, $version, $dropped, $out];
    }

    /**
     * @param mixed $e
     * @return array<string,mixed>
     */
    private function event($e, int $i, int $now): array
    {
        if (!is_array($e) || array_diff(array_keys($e), self::FIELDS) !== [] || !isset($e['at'], $e['reason'], $e['route'], $e['method'])) {
            throw self::bad("events[{$i}]: only the fields " . implode(', ', self::FIELDS) . ' are accepted; at, reason, route and method are required.');
        }
        $v = [
            'at' => $e['at'],
            'client_id' => $e['client_id'] ?? null,
            'reason' => $e['reason'],
            'route' => $e['route'],
            'method' => $e['method'],
            'required_scope' => $e['required_scope'] ?? null,
            'ip' => $e['ip'] ?? null,
            'jti' => $e['jti'] ?? null,
        ];
        $ok = is_int($v['at']) && $v['at'] >= $now - self::MAX_AGE && $v['at'] <= $now + 300
            && is_string($v['reason']) && in_array($v['reason'], DenyReporter::REASONS, true)
            && is_string($v['route']) && preg_match('#^[a-z0-9/_.*-]{1,190}$#', $v['route']) === 1
            && is_string($v['method']) && in_array($v['method'], self::METHODS, true)
            && ($v['client_id'] === null || (is_string($v['client_id']) && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $v['client_id']) === 1))
            && ($v['required_scope'] === null || (is_string($v['required_scope']) && strlen($v['required_scope']) <= 190 && Scope::isValid($v['required_scope'])))
            && ($v['ip'] === null || (is_string($v['ip']) && filter_var($v['ip'], FILTER_VALIDATE_IP) !== false))
            && ($v['jti'] === null || (is_string($v['jti']) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v['jti']) === 1));
        if (!$ok) {
            throw self::bad("events[{$i}]: a value is missing, out of range or not in the expected format.");
        }

        return $v;
    }

    private static function bad(string $description): OAuthException
    {
        return OAuthException::invalidRequest($description)->because('invalid_batch');
    }
}
