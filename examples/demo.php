<?php

declare(strict_types=1);

/**
 * End-to-end demo with no network and no Composer: the issuer mints a token, it
 * is published in a JWKS, and a guard verifies it the way Hakeem API will.
 *
 *   php examples/demo.php
 */

require dirname(__DIR__) . '/autoload.php'; // the package's own autoloader (no Composer needed)

use AuthSign\Jwt\Jwks;
use AuthSign\Jwt\KeyPair;
use AuthSign\Jwt\TokenBuilder;
use AuthSign\Jwt\TokenVerifier;
use AuthSign\Scope\Scope;

$issuer = 'https://auth.hakeem.internal';
$audience = 'hakeem-api';

// --- Issuer side: one signing key, and a token for the My Hakeem client ---
$signingKey = KeyPair::generate('key-2026-12');
$builder = new TokenBuilder($signingKey);
$token = $builder->issue($issuer, $audience, 'my-hakeem-web', 'hakeemi:read hakeemi:write certificate:read', 600);

echo "Issued access token:\n{$token}\n\n";

// The issuer publishes only public keys:
$jwks = (new Jwks([$signingKey]))->toJson();
echo "JWKS served at /.well-known/jwks.json:\n{$jwks}\n\n";

// --- Guard side (Hakeem API): rebuild trust from the JWKS, verify locally ---
$verifier = new TokenVerifier(Jwks::fromJson($jwks), $issuer, $audience);
$claims = $verifier->verify($token);

echo "Verified. client_id = {$claims->clientId()}, jti = {$claims->jwtId()}\n";

// --- Route authorisation: GET /pharmacy/... needs pharmacy:read ---
$required = 'pharmacy:read';
$allowed = $claims->scope()->grants($required);
echo "Route needs {$required}: " . ($allowed ? 'ALLOWED' : 'DENIED (403 insufficient_scope)') . "\n";

$required = 'certificate:read';
echo "Route needs {$required}: " . ($claims->scope()->grants($required) ? 'ALLOWED' : 'DENIED') . "\n";
