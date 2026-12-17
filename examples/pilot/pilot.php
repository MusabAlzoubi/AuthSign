<?php

declare(strict_types=1);

/**
 * AuthSign pilot — the whole system end to end in ONE process, no database and no
 * network, so it runs anywhere:  php examples/pilot/pilot.php
 *
 * It plays every role in order:
 *   1. ADMIN  generates + activates a signing key, then registers a pilot client.
 *   2. PROJECT (client) exchanges its secret for a short-lived token.
 *   3. HAKEEM API (guard) verifies the token locally and makes scope decisions.
 *   4. ADMIN  revokes the client's tokens; introspection then reports them inactive.
 *
 * This proves the admin panel's service layer, the issuer, the token and the local
 * verification path together. To wire a REAL project (dual-run in report mode)
 * see examples/pilot/PILOT.md.
 */

require dirname(__DIR__, 2) . '/autoload.php';

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\StoreKeyStore;
use AuthSign\Issuer\Issuer;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Scope\Scope;
use AuthSign\Support\Base64Url;
use AuthSign\Support\FixedClock;

$ISS = 'https://auth.hakeem.internal';
$AUD = 'hakeem-api';

$line = static function (string $s = ''): void { echo $s . "\n"; };
$ok = static function (string $s): void { echo "  \xE2\x9C\x94 " . $s . "\n"; };
$no = static function (string $s): void { echo "  \xE2\x9C\x98 " . $s . "\n"; };

$clock = new FixedClock(1_800_000_000);
$store = new ArrayAdminStore($clock);          // serves BOTH the admin panel and the issuer
$admin = new AdminService($store, $clock);

$line("AuthSign pilot — end to end, single process");
$line(str_repeat('=', 48));

// 1) ADMIN: signing key + client -------------------------------------------
$line("\n1) Admin sets up the issuer");
$key = $admin->generateKey('pilot-admin');
$admin->activateKey($key['kid'], 'pilot-admin');
$ok("generated + activated signing key: {$key['kid']}");

$secret = $admin->createClient(
    'profession-certificate',
    'Profession Certificate service',
    'pilot team',
    ['certificate:read', 'certificate:write'],
    600,
    'pilot-admin'
);
$ok("registered client 'profession-certificate' (secret shown once): " . substr($secret, 0, 10) . '…');

$keyStore = new StoreKeyStore($store, $key['private_pem'], $key['kid']);
$issuer = new Issuer($store, $keyStore, $ISS, $AUD, 600, 3600, $clock);
$ok('issuer serves JWKS with ' . count($issuer->jwks()['keys']) . ' published key(s)');

// 2) PROJECT: fetch a token -------------------------------------------------
$line("\n2) The project exchanges its secret for a token");
$resp = $issuer->issueToken('profession-certificate', $secret, [
    'grant_type' => 'client_credentials',
    'scope' => 'certificate:read',
]);
$token = $resp['access_token'];
$ok("got a {$resp['token_type']} token, scope='{$resp['scope']}', expires_in={$resp['expires_in']}s");
$header = json_decode(Base64Url::decode(explode('.', $token)[0]), true);
$ok('token header: ' . json_encode($header));

// 3) HAKEEM API (guard): verify locally + scope decisions -------------------
$line("\n3) Hakeem API verifies the token locally (no network)");
$verifier = new TokenVerifier($keyStore->jwks(), $ISS, $AUD, 30, $clock);
$claims = $verifier->verify($token);               // throws on any problem
$ok("signature + claims valid; client_id='" . $claims->clientId() . "'");

$scope = $claims->scope();
$getCert = $scope->grants('certificate:read');     // GET  /certificate  → read
$postCert = $scope->grants('certificate:write');   // POST /certificate  → write
$getCert ? $ok('GET  /certificate  (needs certificate:read)  → ALLOW') : $no('GET  /certificate  → DENY');
$postCert ? $ok('POST /certificate  (needs certificate:write) → ALLOW') : $no('POST /certificate  (needs certificate:write) → DENY 403 (read-only token)');

$tampered = substr($token, 0, -2) . (substr($token, -1) === 'a' ? 'bb' : 'aa');
try {
    $verifier->verify($tampered);
    $no('tampered token WAS ACCEPTED (bug!)');
} catch (\Throwable $e) {
    $ok('tampered token rejected: ' . (new ReflectionClass($e))->getShortName());
}

// 4) ADMIN: revoke → introspection reports inactive -------------------------
$line("\n4) Admin revokes the client's tokens");
$before = $issuer->introspect($token);
$ok('introspection before revoke: active=' . var_export($before['active'], true));

$clock->set(1_800_000_005);                         // a few seconds later
$admin->revokeTokens('profession-certificate', 'pilot-admin');
$after = $issuer->introspect($token);
$after['active'] === false
    ? $ok('introspection after revoke: active=false (revocation honoured)')
    : $no('token still active after revoke (bug!)');

// Audit trail ---------------------------------------------------------------
$line("\n5) Audit trail");
foreach (array_reverse($admin->recentAudit(20)) as $row) {
    $line(sprintf('  %s  %-18s %s', gmdate('H:i:s', (int) $row['at']), $row['event'], (string) ($row['client_id'] ?? $row['reason'] ?? '')));
}

$line("\n" . str_repeat('=', 48));
$line('Pilot complete. See examples/pilot/PILOT.md to run a real project in report mode.');
