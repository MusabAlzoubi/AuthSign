# Changelog

All notable changes to AuthSign are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added
- **Yii2 service** under `Web_Code/AuthSign/` (Yii2 advanced template): `api/` is the issuer, `backend/` the
  internal admin dashboard and `console/` the `./yii` commands. Stateless nodes can run behind a load balancer;
  Redis shares the rate-limit counters and sessions.
- **Optional `.env`** (vlucas/phpdotenv). `.env.example` lists every variable. Real environment variables always
  win. Private keys and one-shot passwords are accepted from the real environment only.
- **Yii migrations, one per table** in `console/migrations`, each in its final form (one place for the schema) and a seeder,
  `./yii seeder/admins`, which never uses default passwords.
- **Dashboard home**: KPIs, issued vs denied charts (with a table view), range switch (24h / 7d / 30d), trends,
  top offending IPs and clients, recent failures and admin actions.
- **Tokens page**: issued-token register (jti, client, scope, times, IP; the token itself is never stored), with
  filters, sorting, paging and CSV export.
- **Per-token revocation**: `revoked_jtis` in the revocation document, bounded by `AUTH_REVOKED_JTI_MAX`, and
  honoured by the guard and by introspection. Older guards ignore the field and keep revoking per client.
- **Failures page** (refused token requests with reason codes, grouping and per-IP counts) and an optional
  **Access denied (API)** page fed by guard deny reports (`POST /guard/events`).
- **Scope catalog lists every URL rule**: routes in the API's urlManager rules that the OpenAPI document does not
  describe are shown too (badge "not in Swagger"), under the module the guard derives from the route, and can be
  granted as endpoint scopes. `./yii scope-catalog/show` and `scope-catalog/routes` report how many there are.
- **Admin users page**: create, change role, disable, reset password (shown once), unlock. The last admin and
  your own account are protected. Existing sessions end on reset, disable or role change. `./yii admin/unlock`.
- **Scope catalog**: import the API's OpenAPI document from the dashboard or `./yii scope-catalog/import`.
  Limits on size and depth; refused imports are audited.
- **Permission picker**: one search across modules, paths, summaries and routes; filter chips; tri-state
  modules; a checkbox per endpoint; selected scopes grouped as modules and endpoints; a warning for write scopes.
  Works without JavaScript (textarea fallback).
- **Endpoint scopes**: a client can be granted a single endpoint (its route, e.g. `orders/item/view`) instead of a
  whole module (`orders:read` / `orders:write`).
- **Route overrides**: one map shared by the guard and the catalog, for actions whose HTTP verb does not match
  what they do. Suggestions are never applied automatically. Export as PHP or JSON (`scopeOverridesFile`).
- **Cleanup commands**: `./yii cleanup/tokens` (`AUTH_TOKEN_RETENTION_DAYS`) and expired rate-limit counters.
- Bootstrap 5.3.8 dashboard with self-hosted fonts, Arabic (RTL) and English, and a light/dark theme.

### Changed
- The scope check uses the real transport method; `X-Http-Method-Override` cannot downgrade a write to a read.
- Revocation fails closed. A good fetch is kept as last-known-good, an empty revocation URL is refused, a
  response that is not a revocation document is rejected, and disabling a client revokes its tokens.
- Key lifecycle has one source of truth: the JWKS publishes the signing key, active and next keys, and retired
  keys within their grace period. Destructive key actions are guarded.
- JWKS: negative cache while the issuer is down and a parsed-key memo, so keys are not re-parsed per request.
- Signatures are canonical (low-S ES256, canonical base64url). Malformed tokens get 401, never 503.
- Rate limits trust only configured proxies, count client failures only after authentication, use atomic
  counters, and ignore client-id case variants. Rotated secrets get a grace period, then expire.
- Admin sign-in costs the same for every username. A per-username limit applies across IPs. No secrets are
  kept in the session. Accounts are re-checked on every request, with idle and absolute timeouts.
- State directories must be private (0700 and owner-checked). Failed store writes throw, and cached values are
  never unserialized into objects.
- Security events are logged for issue, deny, rate limiting, guard rejections and admin sign-ins, without
  secrets or headers.
- Token TTL entered in the dashboard is validated against `AUTH_MAX_TTL`.

### Removed
- The plain-PHP issuer `public/index.php` and admin panel `public/admin/`. The Yii2 service replaces them, and
  the contract test compares `api/` with recorded golden responses.
- `bin/authsign-admin` (use `./yii admin/*`).
- The root `migrations/*.sql` (the Yii migrations now carry the schema).

### Security
- Database and configuration errors never expose the DSN, user or password.
- Yii 2.0.56; `composer audit` reports no advisories.
- Client IPs are canonicalised (IPv4-mapped IPv6 is read as IPv4), so a proxy behind a dual-stack listener is
  recognised; a malformed CIDR in `AUTH_TRUSTED_PROXIES` (e.g. `10.0.0.0/`) now matches nothing instead of
  every address.
- Optional `AUTH_INTERNAL_CIDRS`: `GET /oauth/revocations` and `POST /guard/events` answer 404 to other callers,
  whatever the URL spelling.
- `./yii cleanup/tokens` also purges issuer-failure rows of `audit_log` (`AUTH_AUDIT_FAILURE_RETENTION_DAYS`,
  90); rate-limited dashboard sign-ins are audited once per IP and window.
- `CurlHttpClient` speaks only http(s) and refuses response bodies over 4 MiB (configurable).
- An unknown stored dashboard role reads as viewer; account actions use the stored username spelling.

## [0.1.0]

### Added
- Framework-free core (PHP ≥ 7.4, no dependencies): ES256 JWT (RFC 9068 `at+jwt`), JWKS, client_credentials
  issuer, RFC 7662 introspection, revocation list, scopes `module:read|write`.
- Client with caching, single-flight refresh and retry on `invalid_token`.
- Guard (`ResourceGuard`) and Yii adapters (`ClientTokenFilter` with off / report / enforce, `AuthClient`).
- Runnable pilot (admin → issue → verify → revoke) and a report-mode rollout recipe.
