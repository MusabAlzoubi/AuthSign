# authsign — Build plan

A single, self-contained Composer package that replaces the current auth server and the
copied `TokenManagement` code across every Hakeem project. It provides three things from one
codebase: an **issuer** (mints tokens), a **client** (fetches and caches a token for a
project), and a **guard** (verifies tokens inside Hakeem API). See the full review and the
design rationale in the report artifact.

## Goals
- Local, stateless verification: Hakeem API checks a token's signature with a cached public
  key, with **no network call per request**.
- One short-lived token **per application**, not per session.
- **Deny by default**: every route is protected unless it is on an explicit public list.
- Standards: OAuth2 `client_credentials` (RFC 6749), JWT access tokens (RFC 9068), JWKS.
- **No external runtime dependency** — crypto is built on PHP's `openssl` only, so the package
  drops into PHP 7.4 projects with nothing to install and no supply-chain surface.
- One package, framework-agnostic core, thin Yii2 adapters.

## Design decisions (locked for v0)
| Topic | Choice | Why |
|---|---|---|
| Signing | ES256 (P-256) | 64-byte signatures, tiny tokens, supported everywhere; `alg` is pinned in the verifier, never read from the token header |
| Crypto | pure `openssl` (no lcobucci/firebase) | zero runtime deps; self-contained; testable without Composer |
| PHP floor | 7.4 | every consumer runs 7.4; the issuer may run 8.2 on the same code |
| Token lifetime | 10 min default, per-client override | short enough to make revocation-by-expiry cheap |
| Token store | none | tokens are never persisted; the issuer DB holds only clients, secrets, keys, audit |
| Scopes | `module:read` / `module:write` | derived from the real route + HTTP method; empty scope = access to nothing |
| Header | `X-Client-Token: Bearer …` | hyphens so no proxy drops it; `Authorization` stays for the VistA token |
| Revocation | per-client `revoked_before`, polled ≤60s | near-instant kill switch without a per-request DB hit |
| Cache | Yii cache (FileCache today, APCu/Redis later) | works with what projects already have |

## Architecture
```
src/
  Support/   Base64Url, Clock            — primitives
  Jwt/       Es256, KeyPair, Jwks,       — self-contained JWT/ES256 + JWKS
             TokenBuilder, TokenVerifier,
             Claims, exceptions
  Scope/     Scope, ScopeMapper          — route+method -> required scope, scope matching
  Client/    TokenProvider, CachingTokenClient, Http + Cache interfaces
  Guard/     ResourceGuard, JwksProvider, RevocationList, GuardResult
  Issuer/    Issuer, ClientRepository, KeyStore   — mint tokens, serve JWKS/revocations
  Yii/       AuthClient (component), ClientTokenFilter (action filter), adapters
```
The core (`Support`, `Jwt`, `Scope`, `Client`, `Guard`, `Issuer`) has no framework ties and is
unit-tested. The `Yii` layer is a thin wrapper that maps Yii's cache/HTTP/request onto the core.

## Milestones
1. **Crypto + JWT core** — Base64Url, ES256 (DER↔raw), KeyPair, JWKS, TokenBuilder,
   TokenVerifier, Scope. Fully unit-tested, no deps. *(this is where we start)*
2. **Client** — `CachingTokenClient` (client_credentials fetch, cache, mutex, refresh skew,
   retry-once on `invalid_token`) + HTTP/cache interfaces.
3. **Guard** — `ResourceGuard` (public list → header → verify → scope → revocation),
   `JwksProvider` (fetch/cache, refetch on unknown kid ≤1/min, 24h stale fallback),
   `RevocationList`.
4. **Issuer** — token endpoint, JWKS endpoint, revocations endpoint, key rotation, admin, DB
   migrations. Runs on PHP 8.2.
5. **Yii adapters** — `AuthClient` component, `ClientTokenFilter` behavior, cache/HTTP adapters.
6. **Integration + rollout** — pilot project, dual-mode (`report`) in Hakeem API, waves of
   projects, then `enforce` and retire the old server. (Ordered phases, see the report.)

## Quality bar
- Every rejection path has a unit test: `alg=none`, unknown `kid`, tampered signature, expiry,
  `nbf`, wrong `iss`/`aud`, missing scope, revoked client.
- Tests run two ways: `php tests/run.php` (no Composer needed) and PHPUnit in CI.
- No secret, token, or request header is ever logged.
