# authsign — TODO

Status: `[ ]` todo · `[~]` in progress · `[x]` done

## Milestone 1 — Crypto + JWT core (no dependencies)
- [x] Project skeleton, `composer.json`, PSR-4 `AuthSign\`
- [x] `Support/Base64Url` — RFC 4648 §5 encode/decode
- [x] `Support/Clock` + `SystemClock` — injectable time for tests
- [x] `Jwt/Algorithm/Es256` — sign/verify, DER↔raw(64) conversion
- [x] `Jwt/KeyPair` — generate, load PEM, export public PEM + JWK (x/y)
- [x] `Jwt/Jwks` — build a key set; parse JSON → public PEM by `kid` (P-256 SPKI rebuild)
- [x] `Jwt/Claims` — typed claim accessor
- [x] `Jwt/TokenBuilder` — RFC 9068 `at+jwt`, iss/aud/sub/scope/iat/nbf/exp/jti
- [x] `Jwt/TokenVerifier` — pinned alg, kid lookup, signature, iss/aud/exp/nbf (+leeway)
- [x] `Jwt/Exception/*` — Invalid / Expired / Signature / Jwt
- [x] `Scope/Scope` — parse, `has()`, grant matching
- [x] No-dep test runner `tests/run.php`
- [x] Tests: Base64Url, Es256 (incl. tamper), KeyPair/JWKS round-trip, TokenVerifier (all
      rejection paths), Scope
- [x] `Scope/ScopeMapper` — route + HTTP method → required `module:read|write` (+ overrides)
- [ ] PHPUnit test suite mirroring `tests/run.php` for CI

## Milestone 2 — Client
- [x] `Client/Cache` interface (get/set/delete) + `Client/Lock` (mutex) interface
- [x] `Client/Http` interface + `CurlHttpClient` (timeout, TLS-required outside dev)
- [x] `Client/TokenProvider` interface
- [x] `Client/CachingTokenClient` — client_credentials fetch, cache by client+scope,
      refresh `refreshSkew`s before exp, single-flight via lock, retry-once on `invalid_token`
- [x] Tests: cache hit/miss, expiry refresh, concurrent single-flight, error handling

## Milestone 3 — Guard
- [x] `Guard/JwksProvider` — fetch+cache JWKS, refetch on unknown kid (≤1/min), 24h stale
- [x] `Guard/RevocationList` — fetch+cache `revoked_before` per client, 60s TTL
- [x] `Guard/GuardResult` — allow / 401 / 403 with reason + `WWW-Authenticate`
- [x] `Guard/ResourceGuard` — public list → header → verify → scope → revocation
- [x] Tests: every allow/deny branch, stale-JWKS fallback, revoked client

## Milestone 4 — Issuer (PHP 8.2 service)
- [x] DB migrations: `clients`, `client_secrets`, `signing_keys`, `audit_log`
- [x] `Issuer/KeyStore` — active/next/retired keys, rotation, private key from env/secret
- [x] `Issuer/ClientRepository` — lookup, secret check (SHA-256, two active secrets), scopes
- [x] `Issuer/Issuer` — validate client_credentials, clamp scope to allowed, mint token
- [x] HTTP: `POST /oauth/token`, `GET /.well-known/jwks.json`,
      `GET /.well-known/oauth-authorization-server`, `GET /oauth/revocations`,
      `POST /oauth/introspect`
- [x] `Issuer/introspect` — RFC 7662, local verify + revocation, fail-closed `active:false`
- [x] `Issuer/RateLimiter` + `Client/Cache/FileCache` — fixed-window limit by IP and client
      on `/oauth/token` and `/oauth/introspect` (Retry-After on 429)
- [x] `/admin/*` admin panel: login (sessions, CSRF, CSP, login rate-limit), client CRUD,
      one-time secrets + rotation, enable/disable, revoke, signing-key lifecycle, audit log.
      Backends: Array (tests), File/JSON (local, no DB), PDO (prod); `./yii admin/add` (was
      `bin/authsign-admin`, removed) to seed accounts; migration `002_admin.sql`. Verified end-to-end over HTTP.
- [x] Tests: issue happy-path, bad secret, scope clamp, rotation, revocation list output

## Milestone 5 — Yii adapters
- [x] `Yii/Cache/YiiCacheAdapter`, `Yii/Lock/YiiLockAdapter`
- [x] `Yii/AuthClient` — component exposing `token()` over `CachingTokenClient`
- [x] `Yii/ClientTokenFilter` — action filter over `ResourceGuard`; modes off|report|enforce;
      accepts legacy header names during migration
- [x] Example configs for a consumer project and for Hakeem API

## Milestone 6 — Integration + rollout
- [x] Minimal runnable pilot in `examples/pilot/pilot.php` (admin→issue→verify→revoke, no DB)
- [x] `examples/pilot/PILOT.md` — recipe to run a real project in `report` mode, then enforce
- [ ] Inventory script: list clients from `tbl_auth_users` + last activity
- [ ] Pilot deploy: profession-certificate on the new token (report mode) — needs prod access
- [ ] Hakeem API in `report` mode; watch logs for unexpected rejects
- [ ] Waves of projects → My Hakeem last
- [ ] Switch Hakeem API to `enforce`, remove legacy headers, retire old server, final secret rotation

## Cross-cutting
- [ ] README with quick-start for issuer, client, guard
- [x] CHANGELOG (root `CHANGELOG.md`); [ ] LICENSE
- [ ] CI: PHPUnit on 7.4 + 8.2, gitleaks, PHPStan
- [ ] Threat-model notes: `alg` pinning, kid allowlist, no token logging, TLS required

## Hardening (auth-architecture review, see [CHANGELOG.md](../CHANGELOG.md))
- [x] AS-01/02/05/14, SEC-22 — revocation last-known-good + fail closed; explicit opt-out; disable revokes; safe delete
- [x] SEC-06 — scope derived from the real transport method (no X-Http-Method-Override downgrade)
- [x] AS-03, SEC-21 — key lifecycle: JWKS = signing key + active/next + retired-within-grace; guarded admin actions
- [x] AS-04, PERF-01, AS-15 — JWKS negative cache + parsed-key memo
- [x] AS-07, AS-10 — low-S + canonical base64url; malformed token → 401
- [x] AS-06, AS-11 (+ AS-18 timing oracle / Secure cookie) — admin: no secrets in session; account re-check; idle/absolute timeout
- [x] AS-12 — filter isolates guard exceptions (report passes, enforce 503)
- [x] AS-08, AS-09, AS-13, SEC-12 — trusted proxies; failure-only client limit; atomic counter; secret rotation grace
- [x] AS-22 — DB connection errors never expose DSN/password
- [x] SEC-14, AS-16 — state under var/ (0700, owner-checked); failed admin-store writes throw; no object unserialize
- [x] SEC-13 — security events: issuer (token_issued/denied, rate_limited), guard rejections (both modes), admin logins
- [x] AS-17 — admin TTL validated against AUTH_MAX_TTL
- [ ] AS-18 — two-step confirm page for destructive admin actions (CSP blocks inline confirm)
- [ ] AS-11 — password re-entry for key operations
- [ ] AS-19 — end-user identity in tokens (redesign: IdP + token exchange)
- [ ] AS-20 — default cache lock + jittered early refresh in CachingTokenClient
- [ ] AS-21/SEC-23 — authenticate /oauth/revocations (guard credential); restrict introspection
- [ ] AS-23 — token_issued/denied rows in audit_log (ip, jti)
- [ ] Redis Cache + AtomicCounter adapter for multi-node rate limits; single-flight JWKS refresh

## Scope catalog and picker (Web_Code/AuthSign/backend)
- [x] Catalog from the API's OpenAPI JSON (parser with ScopeMapper rule, limits, report); stores Array/File/PDO; migration 005
- [x] Import: dashboard upload (admin, CSRF) and `./yii scope-catalog/import [file]` / `AUTH_SCOPE_CATALOG_URL` (console only; no SSRF from the UI); audited
- [x] Swagger-style picker on client create/edit (search, version, Read/Write toggles, chips, coverage, custom scope, no-JS fallback); read-only catalog page; "what this client can reach"
- [x] Route overrides shared by guard and catalog (route map from urlManager rules, suggestions for GET-writes, export, `scopeOverridesFile`) — OBS-SP-01/QA-SP-01
- [x] QA-SP-02..06 (total fetch deadline, credential stripping, memory bounds, prototype-free picker maps, audited refusals in-transaction)
- [ ] Deploy the exported overrides to every API app that runs ClientTokenFilter (ops; check the report-mode deny log first)
- [ ] Protected API: move any data-changing GET actions to POST/DELETE (then drop their overrides)
- [ ] Upload a route map in the dashboard (today console only: it needs the API's files)
- [ ] Catalog diff before replacing (preview step) and keeping the previous catalog for rollback
- [x] Endpoint scopes (one endpoint instead of the whole module) in guard, issuer validation, catalog and picker
- [x] Permission picker: one search, filter chips, tri-state modules, endpoint checkboxes, grouped chips, write warning
- [ ] Serve the catalog once (cached JSON or lazy-loaded rows) instead of rendering ~800 rows into each client page

## Dashboard, tokens, failures, admin users (Web_Code/AuthSign/backend)
- [x] Dashboard home (KPIs, SVG charts with table view, recent failures and admin actions); clients at `/clients`
- [x] Issued-token register (migration 007, fail closed) + Tokens page (filters, sort, pages, CSV)
- [x] Per-token revocation: `revoked_jtis` in the revocation document (bounded, refuse beyond the cap), guard + introspection
- [x] Failures page from `audit_log` (issuer denials recorded, unknown client ids masked)
- [x] Admin users page (create/role/disable/reset/unlock, last-admin and self protection, sessions end) + `./yii admin/unlock`
- [x] `./yii cleanup/tokens` (AUTH_TOKEN_RETENTION_DAYS)
- [x] Reason codes for refused token requests; `admin_forbidden` for dashboard actions without permission
- [x] Optional guard deny reporting (`DenyReporter`, `POST /guard/events`, migration 008) + Access denied (API) page
- [x] Shared pager (25/50/100, page links) on Tokens, Failures, Audit, Access denied; `/audit` filters
- [x] Dashboard range switch (24h/7d/30d), trends, unauthorized-attempts panel, top offending IPs/clients
- [ ] Decide per API whether to switch deny reporting on (needs a reporting client with `authsign/guard/report`)
- [x] Retire `public/` (removed; `POST /guard/events` is served by `api/`)
- [ ] Update every Hakeem API guard to this core version (older guards ignore `revoked_jtis`: they revoke per client only)
- [ ] Retention for `audit_log` (it grows with denials; today kept forever)
- [ ] Cache dashboard counters (e.g. 60 s in Redis) if the audit log reaches tens of millions of rows per week
- [ ] Per-username lock: show the remaining lock time; a lock is per window, so it still renews while guessing continues

