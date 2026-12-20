# Upgrade notes (config / contract changes)

Changes that consumers must act on. Details: [CHANGELOG.md](../CHANGELOG.md).

- **Revocation fails closed.** If the guard cannot fetch `/oauth/revocations` and holds no
  last-known-good copy, it answers `503 temporarily_unavailable` instead of allowing the request.
- **`ClientTokenFilter.revocationsUrl` is required** in `enforce` mode. To run without revocation
  checks, set `'revocation' => false` explicitly. In `report` mode a missing URL only logs a warning.
  `new RevocationList(..., '')` now throws; use `RevocationList::disabled()`.
- **Disabling a client revokes its tokens** (`revoked_before = now`). **Deleting a client** is only
  allowed once it is disabled and `AUTH_MAX_TTL` + 60 s have passed since the revocation.
  `AdminService::__construct(AdminStore, ?Clock, int $maxTokenTtl = 3600)`.
- Introspection treats `iat == revoked_before` as revoked, the same as the guard.
- **Scope is chosen by the real HTTP method.** `X-Http-Method-Override` no longer downgrades a
  write to a read. If the header is present and differs, the write scope is required.
- `ClientTokenFilter` turns unexpected guard exceptions into `503` in enforce mode, and passes the
  request in report mode, instead of answering `500`.
- **Key lifecycle (run `migrations/003_key_retired_at.sql`).** The JWKS publishes `active`, `next` and
  keys retired within `AUTH_MAX_TTL + 60 s`. The issuer **refuses to sign** if its env key
  (`AUTH_SIGNING_KID`) is retired or deleted in the store, instead of re-publishing it. Rotation order:
  generate, deploy the new key to the issuer env, activate. Set `AUTH_SIGNING_KID` for the admin panel too:
  it then refuses to activate any other key, and refuses to retire or delete the signing key.
  New optional constructor arguments: `PdoKeyStore`/`StoreKeyStore(…, int $retiredGrace = 3660, ?Clock)`,
  `AdminService(…, ?string $signingKid = null)`, `AdminService::deleteKey(…, bool $compromised = false)`.
- `Jwks::fromJson` builds keys lazily (an off-curve key is reported as unknown when used, instead of
  making the whole document throw), skips bad entries, and keeps the **first** entry for a duplicate kid.
- **Canonical ES256 only.** Guards reject high-S signatures, r/s out of range, and non-canonical
  base64url. Upgrade the **issuer first** (it now always signs low-S), wait `AUTH_MAX_TTL`, then
  upgrade guards. A malformed token is now `401 invalid_token`, not `503`.
- **Admin panel:** one-time secrets and generated private keys are shown in the POST response only
  (never stored in the session). Sessions end when the admin is disabled, after `AUTH_ADMIN_IDLE`
  (900 s) of inactivity, or after `AUTH_ADMIN_ABSOLUTE` (8 h). Set `AUTH_ADMIN_SECURE_COOKIE=1` behind a
  TLS-terminating proxy.
- **Issuer rate limits:** the per-client-id limit now counts only failed authentications
  (`AUTH_RL_CLIENT_FAIL`, default 20). `AUTH_RL_CLIENT` caps tokens issued to an authenticated client.
  Behind a load balancer set `AUTH_TRUSTED_PROXIES` (IPs or CIDRs), otherwise `X-Forwarded-For` is ignored.
  `FileCache` counters are atomic (flock). For multi-node limits, back the limiter with a shared cache that
  implements `AtomicCounter`.
- **Secret rotation expires the old secret** after `AUTH_SECRET_ROTATION_GRACE` (default 24 h).
  `AdminStore` gained `expireSecret()`. Custom `AdminStore` implementations must add it.
- **State files moved out of `/tmp`.** The admin file store, admin login limiter and issuer cache now
  default to `var/` in the package (0700). An existing state path that is not owned by the PHP user, or
  is group/world-writable, is refused. If you relied on the old `/tmp` default, move
  `/tmp/authsign-admin.json` to `var/` or set `AUTH_ADMIN_FILE`. Admin-store write failures now raise
  an error instead of being ignored.
- **Security events** are logged as `authsign.security {json}` lines by the issuer and as `guard_denied`
  JSON lines (category `authsign`, in both report and enforce mode) by `ClientTokenFilter`. Admin logins
  are audited. `TokenEndpoint` accepts any `callable(string $event, array $context)` logger.
- The admin panel rejects client token TTLs above `AUTH_MAX_TTL` (the issuer used to clamp them silently).
- **Removed: `public/`, `public/admin/`, `bin/authsign-admin`, `AuthSign\Admin\Http\{View,Csrf}`.**
  Serve `Web_Code/AuthSign/api/web` (issuer, same HTTP contract) and `backend/web` (dashboard); manage
  accounts with `./yii admin/*`. Rollback = redeploy the previous tagged release.
- **Yii2 server (`Web_Code/AuthSign/`).** New env vars (documented in `Web_Code/AuthSign/README.md`):
  `AUTH_SERVER_COOKIE_KEY` (required for the dashboard), `AUTH_REDIS_*`, `AUTH_SIGNING_KEY_FILE`,
  `AUTH_ADMIN_LANG`, `AUTH_SERVER_DEBUG`, `AUTH_*_RUNTIME`.
- **Admin roles (run `migrations/004_admin_role.sql`, or `./yii migrate`).** `admin_users.role` is
  `admin` (default, so existing admins keep full rights) or `viewer` (read only). The admin stores
  implement the new `AdminRoles` interface; custom `AdminStore` implementations may implement it too.
- `PdoAdminStore::upsertClient` no longer fails with `SQLSTATE[HY093]` when PDO emulated prepares are off.
- `FileCache::purgeExpired()` removes expired entries (`./yii cleanup/rate-limits`).
- The new console command `./yii admin/add` requires admin passwords of at least 12 characters.
- **Admin sign-in (QA-SV-01/05):** every attempt costs one password operation (new `AdminLogin`); stored
  hashes with an older cost are re-hashed at the next successful sign-in. `SessionPolicy::start()` takes an
  optional `AdminAccount`; when given, a password reset ends that account's other sessions.
- `./yii admin/add` on an existing account keeps its role and enabled state unless `--role` is given.
- Array-valued form fields on the issuer are answered as before (`FormFields`), without a PHP warning.
- New `RateLimiter::exceeded()` (read-only). `Web_Code/AuthSign/backend` limits failed sign-ins per username
  (`AUTH_ADMIN_USER_LOGIN_LIMIT`, `AUTH_ADMIN_USER_LOGIN_WINDOW`).
