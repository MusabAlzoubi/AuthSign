# authsign

Self-contained OAuth2 `client_credentials` authentication for Hakeem: an **issuer** that mints
tokens, a **client** that fetches and caches one per application, and a **guard** that verifies
tokens inside Hakeem API — all from one package, with **locally verified ES256 JWTs** and **no
runtime dependencies** (crypto is built on PHP's `openssl`).

It replaces the current auth server (an HTTP `validateToken` call on every API request) and the
copied `TokenManagement` code in every project. See `PLAN.md` for the design and `TODO.md` for
status. The background and the review that motivated this are in the report artifact.

## Why

- **Fast:** the guard verifies a signature locally (~0.03 ms), with no network call per request.
- **Resilient:** no per-request dependency on the issuer; verification fails *closed*.
- **Simple to adopt:** one Composer package and a few lines of config per project.
- **Standards-based:** OAuth2 `client_credentials` (RFC 6749), JWT access tokens (RFC 9068), JWKS.

## Requirements

PHP 7.4+ with `ext-openssl` and `ext-json`. Nothing else at runtime.

## Status

Milestone 1 (crypto + JWT core) is done and tested: `Base64Url`, `Es256`, `KeyPair`, `Jwks`,
`TokenBuilder`, `TokenVerifier`, `Scope`. The client, guard, issuer and Yii adapters are next
(see `TODO.md`).

## Try it

No Composer needed:

```bash
php tests/run.php     # run the test suite (pure PHP, no dependencies)
php examples/demo.php # issue a token, publish a JWKS, verify it like Hakeem API will
```

## Core API (today)

```php
use AuthSign\Jwt\{KeyPair, Jwks, TokenBuilder, TokenVerifier};

// Issuer: sign a 10-minute access token for a client.
$key   = KeyPair::generate('key-2026-12');          // or KeyPair::fromPrivatePem($pem, $kid)
$token = (new TokenBuilder($key))->issue(
    'https://auth.hakeem.internal', 'hakeem-api', 'my-hakeem-web',
    'hakeemi:read certificate:read', 600
);
$jwks  = (new Jwks([$key]))->toJson();               // serve at /.well-known/jwks.json

// Guard (Hakeem API): verify locally against the JWKS.
$verifier = new TokenVerifier(Jwks::fromJson($jwks), 'https://auth.hakeem.internal', 'hakeem-api');
$claims   = $verifier->verify($token);               // throws on anything unexpected
$claims->scope()->grants('certificate:read');        // route authorisation
```

## Security notes

- The verifier **pins the algorithm to ES256** and never reads `alg` from the token, so
  `alg: none` / `HS256` / `RS256` forgeries are rejected.
- Claims are trusted **only after** the signature verifies.
- `iss`, `aud`, `exp` (with configurable leeway), `nbf` and the `at+jwt` type are all checked.
- Tokens, secrets and request headers are never logged by this package.
