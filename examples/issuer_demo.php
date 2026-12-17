<?php

declare(strict_types=1);

/**
 * The issuer working end to end with no DB and no web server:
 * register a client, mint a token via client_credentials, publish JWKS, verify.
 *
 *   php examples/issuer_demo.php
 */

require __DIR__ . '/../tests/bootstrap.php';

use AuthSign\Issuer\ArrayKeyStore;
use AuthSign\Issuer\Client;
use AuthSign\Issuer\Issuer;
use AuthSign\Issuer\Repository\ArrayClientRepository;
use AuthSign\Issuer\Secret;
use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenVerifier;

$issuerUrl = 'https://auth.hakeem.internal';
$audience = 'hakeem-api';

// --- Admin: register a client with a freshly generated secret ---
$secret = Secret::generate();
$repo = new ArrayClientRepository();
$repo->add(
    new Client('my-hakeem-web', ['hakeemi:read', 'hakeemi:write', 'certificate:read'], 600),
    [Secret::hash($secret)]
);
echo "Registered client 'my-hakeem-web' with secret: {$secret}\n(The issuer stores only its SHA-256.)\n\n";

// --- Issuer: one signing key ---
$signingKey = KeyPair::generate('key-2026-12');
$issuer = new Issuer($repo, new ArrayKeyStore($signingKey), $issuerUrl, $audience);

// --- Client exchange: client_credentials -> token ---
$response = $issuer->issueToken('my-hakeem-web', $secret, [
    'grant_type' => 'client_credentials',
    'scope' => 'hakeemi:read certificate:read',
]);
echo "POST /oauth/token ->\n" . json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";

// --- Resource server: verify locally against the published JWKS ---
$verifier = new TokenVerifier(Jwks::fromJson(json_encode($issuer->jwks())), $issuerUrl, $audience);
$claims = $verifier->verify($response['access_token']);
echo "Verified. client_id = {$claims->clientId()}, scope = {$claims->scope()}\n";

// --- A wrong secret is refused ---
try {
    $issuer->issueToken('my-hakeem-web', 'not-the-secret', ['grant_type' => 'client_credentials']);
} catch (\AuthSign\Issuer\Exception\OAuthException $e) {
    echo "Bad secret -> HTTP {$e->status()} {$e->error()}: {$e->getMessage()}\n";
}
