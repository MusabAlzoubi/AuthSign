# AuthSign changelog

Chronological (oldest first). Sections 1–12 are the hardening pass; later sections follow the
Yii2 server and the dashboard. Finding ids refer to the internal review notes.

Fixes for the findings in `03-AUTHSIGN-ANALYSIS.md` (AS-xx), `AUTH_BASELINE.md` (PERF-xx) and
`06-SECURITY-ASSESSMENT.md` (SEC-xx). Every finding was re-checked against the code before it was fixed.
Format: finding → change → files → tests. Upgrade-relevant contract changes are also listed in
`README.md` under "Upgrade notes".

Test suite baseline: `php tests/run.php` → 77 tests, 288 assertions, all passing.

## 1. Revocation fails closed (AS-01, AS-02, AS-05, AS-14, SEC-22)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-01 revocation fails open | Yes: `load()` cached `[]` for 60 s on any error or non-2xx | Every successful fetch also writes a last-known-good copy (`<key>.stale`, 7 days). On failure that copy is served and re-cached for `retryAfter` (10 s), so the issuer is retried at most once per window. With no copy, `RevocationUnavailableException` is thrown and the guard answers **503 temporarily_unavailable**. A 200 response with a body that is not a revocation document counts as a failure. | `src/Guard/RevocationList.php`, `src/Guard/RevocationUnavailableException.php`, `src/Guard/ResourceGuard.php` | `tests/Guard/revocation_list_test.php`: still revoked on throw and on 500; one fetch per retry window; fail closed without a copy; guard 503 |
| AS-02 missing `revocationsUrl` silently disables revocation | Yes: `''` passed, error swallowed | `RevocationList` refuses an empty URL. `RevocationList::disabled()` is the explicit opt-out. `ClientTokenFilter` has a new `revocation` property (default `true`). In enforce mode, a missing URL is an `InvalidConfigException` unless `revocation => false` is set. In report mode it logs a warning and runs with revocation off. | `src/Yii/ClientTokenFilter.php`, `src/Guard/NullHttpClient.php` | `tests/Yii/client_token_filter_test.php` (Yii stubs in `tests/Yii/stubs.php`) |
| AS-05 delete erases the revocation; disable does not revoke | Yes | `setEnabled(false)` also sets `revoked_before = now`. `deleteClient` is refused unless the client is disabled and revoked, and `revoked_before + maxTokenTtl + 60 s` has passed, so a delete can no longer re-validate a live token. I chose this over a tombstone table because it needs no schema change. `AdminService` takes a new optional `maxTokenTtl` (default 3600). The admin panel passes `AUTH_MAX_TTL`. | `src/Admin/AdminService.php`, `public/admin/index.php` | `disabling a client revokes…`, `deleting a client cannot erase…` |
| AS-14 / SEC-22 boundary `<` vs `<=` | Yes: `Issuer.php:125` | Introspection now uses `iat <= revoked_before`, the same rule as the guard. | `src/Issuer/Issuer.php` | `introspection and guard agree…` |

## 2. Filter: real transport method and exception isolation (SEC-06, AS-12)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| SEC-06 a read-scoped token can write via `X-Http-Method-Override` | Yes: `ClientTokenFilter.php:91` used `Request::getMethod()`, which honours the override | The required scope now comes from `$_SERVER['REQUEST_METHOD']`. If an override header is present, differs, and either verb is a write, the write scope is required. | `src/Yii/ClientTokenFilter.php` | `filter: X-Http-Method-Override cannot downgrade…` |
| AS-12 report mode not isolated from guard exceptions | Yes (by code): only `JwtException` was caught | `beforeAction` catches `\Throwable`. Report mode logs and lets the request through. Enforce mode answers 503 `temporarily_unavailable`. Only the exception class is logged. | `src/Yii/ClientTokenFilter.php` | `filter: a guard exception is a 503…` |

Not fixed here: a plain `GET` to an action that mutates state still needs only `read`, because the scope is chosen by HTTP verb. Use `scopeOverrides` for those routes, or move to a per-action scope map (03 §7.5).

## 3. Key lifecycle: one source of truth for publication (AS-03, SEC-21, AS-15 for key rows)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-03 the JWKS and the signing key are independent; retire/delete unpublish at once | Yes: `PdoKeyStore.php:32-48`, `StoreKeyStore.php:33-50`, `AdminService.php:163-190` | New `KeyPublication` serves both stores. It publishes `active` + `next` + keys `retired` within a grace window (`retired_at + maxTtl + 60 s`). The env signing key is published whenever it may sign. `setKeyStatus` records `retired_at`. In `AdminService`: activate, retire and delete check that the key exists. Retiring the active key is refused ("activate its replacement"). Deleting an active key, or a retired key still inside its grace window, is refused (with the date it becomes allowed) unless `compromised: true` is passed. With `signingKid` known (new 4th constructor argument, from `AUTH_SIGNING_KID`): the signing key cannot be retired or deleted, and only the signing key can be activated, so activation records the env switch instead of causing it. | `src/Issuer/KeyPublication.php` (new), `src/Admin/StoreKeyStore.php`, `src/Issuer/Repository/PdoKeyStore.php`, `src/Admin/{AdminService,AdminStore,ArrayAdminStore,PdoAdminStore}.php`, `src/Admin/views/keys.php`, `public/admin/index.php`, `public/index.php`, `migrations/003_key_retired_at.sql` (new) | `tests/Admin/key_lifecycle_test.php`: grace publish/unpublish; P7; refused actions; compromised delete |
| SEC-21 retiring every key re-publishes the env key | Yes: fallback used when no active/next row | The env key is used and published on its own only when the store has **no key rows at all** (bootstrap). If its row is `retired`, or rows exist but none is for it, the issuer **refuses to sign** (`JwtException` → `500 server_error`). A retired key stays published only for its grace window. This is a loud failure, not quietly trusting a key the admin withdrew. | same | `withdrawing every key…`, `bootstrap` |
| AS-15 (key rows) one bad row sinks the set | Yes | `KeyPublication` parses each row separately and skips bad ones. The `Jwks::fromJson` part is fixed in commit 4. | same | `one malformed key row…` |

P7 behaviour change: if a key is activated in the panel before the issuer env is switched (and the panel does not know `AUTH_SIGNING_KID`), the issuer now refuses to issue until the env is updated. Before, it issued tokens that every guard rejected.

## 4. JWKS: outage backoff, lazy keys, memo (AS-04, PERF-01, AS-15)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-04 one JWKS fetch per request while the issuer is down | Yes: `fetch()` fell back to stale without recording the failure | A failed fetch sets `<prefix>fail` for `refreshThrottle` (60 s). Until it expires, `current()` and `refresh()` serve the stale copy without any network call: at most **1 attempt per window per cache** (P3: 100 verifies → 1 attempt). With no stale copy it still fails closed (503) without hammering. | `src/Guard/JwksProvider.php` | `tests/Guard/jwks_provider_test.php` |
| PERF-01 JWKS re-parsed on every request | Yes, and measured: `openssl_pkey_get_public` alone costs ~0.5 ms per key on this host | (a) `Jwks::fromJson` now only validates structure. Each key's openssl object is built **lazily, for the kid a token names**: 1 parse per request instead of N. (b) `JwksProvider` memoises parsed sets per process, keyed by `sha1(json)`. That covers repeated checks in one request and long-running workers. In PHP-FPM a static does not outlive the request, so (a) is the gain there. | `src/Jwt/Jwks.php`, `src/Guard/JwksProvider.php` | `memoised per process` + existing JWKS tests |
| AS-15 one malformed JWK sinks the set; duplicate kid keeps the last | Yes | Bad base64, oversize coordinates and off-curve points skip only that entry (an off-curve point surfaces as an unknown kid). For a duplicate kid the **first** entry wins. | `src/Jwt/Jwks.php` | `one malformed key and a duplicate kid…` |

Measured (same host and method as AUTH_BASELINE, PHP 7.4, Xdebug off, 2 keys, 1000 iterations):
verify including JWKS re-parse **1,021–1,482 µs → 754–776 µs**. Verify with a memoised set: 116–143 µs.
`Jwks::fromJson` alone: 1,462 µs → 9 µs.
Not fixed: single-flight on fresh-cache expiry. It needs an atomic `add` on the guard's (Yii) cache. Deferred.

## 5. Canonical signatures; malformed tokens are 401 (AS-07, AS-10)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-07 (a) high-S twin verifies; no r/s range check | Yes (P1) | `Es256::verify` rejects r or s equal to 0 or ≥ n, and any s > n/2. `Es256::sign` normalises s to n−s when it is high, so every token the issuer mints stays valid. | `src/Jwt/Algorithm/Es256.php` | `tests/Jwt/signature_malleability_test.php`: 40 low-S signatures; high-S twin rejected; 12 edge vectors (r/s = 0, = n, = n+1, = 2^256−1, s = n/2+1, 63/65/0 bytes) |
| AS-07 (b) non-canonical base64url | Yes (P2) | `Base64Url::decode` requires `encode(decode(x)) === x`, so unused trailing bits must be zero. | `src/Support/Base64Url.php` | `base64url: non-canonical…`, `token: a bit-flipped…` |
| AS-10 malformed token → 503 | Yes (P9): `Base64Url` threw a plain `JwtException`, which the guard mapped to 503 | `TokenVerifier::verify` turns any non-`InvalidTokenException` failure while parsing into `InvalidTokenException` (401 `invalid_token`). 503 is now only returned when no keys or no revocation status are available. | `src/Jwt/TokenVerifier.php` | `guard: malformed tokens are 401…` (5 inputs) |

**Rollout order:** a guard on this version rejects the high-S signatures that an *older* issuer produces about half the time. Upgrade the **issuer first**, wait `AUTH_MAX_TTL`, then upgrade the guards. RFC 7518 does not require low-S. The rule is safe here because AuthSign is the only issuer of these tokens.

## 6. Admin panel sessions (AS-06, AS-11, part of AS-18)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-06 private PEM and client secrets in `$_SESSION['_once']` | Yes: `public/admin/index.php:188,259,287` | Create client, rotate secret and generate key now render the one-time value **in the POST response** (200, `Cache-Control: no-store` was already set). Nothing secret is written to the session. Leftover `_once` entries from older versions are dropped on every request. | `public/admin/index.php` | `tests/Admin/admin_http_test.php` drives the real controller under `php -S`: the PEM and the secret appear in the response and in **no** session file |
| AS-11 admin status not re-checked; no timeouts | Yes: `$loggedIn = isset($_SESSION['admin'])` | New `SessionPolicy`. On every request it re-loads the account and requires it to exist and be enabled. Idle timeout `AUTH_ADMIN_IDLE` (default 900 s), absolute timeout `AUTH_ADMIN_ABSOLUTE` (default 28,800 s). `session_regenerate_id(true)` on login was already present (verified, line 135) and is kept. | `src/Admin/Http/SessionPolicy.php` (new), `public/admin/index.php` | `tests/Admin/session_policy_test.php`; the HTTP test disables the admin, and the next request gets 303 to `/login` |
| AS-18 (part) username timing oracle; `Secure` cookie behind a TLS proxy | Yes | An unknown username runs `password_verify` against a dummy bcrypt hash. `AUTH_ADMIN_SECURE_COOKIE=1` forces the Secure flag. | `public/admin/index.php` | manual |

Deferred from AS-11/AS-18: password re-entry for key operations, and a two-step confirm page in place of the inline `confirm()` (CSP blocks it). Both are UI work, not small fixes.

## 7. Rate limiting and secret rotation (AS-08, AS-09, AS-13, SEC-12)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-08 `REMOTE_ADDR` only; client-id limit counted before authentication | Yes (P6) | `ClientIp::resolve` takes a trusted-proxy list (`AUTH_TRUSTED_PROXIES`, IPs or CIDRs, IPv4 and IPv6; default **trust none**). It believes `X-Forwarded-For` only when `REMOTE_ADDR` is a trusted proxy, and then takes the rightmost untrusted hop. New `TokenEndpoint` holds the limit policy: per IP on every request; per client id only for **failed** authentication (`AUTH_RL_CLIENT_FAIL`, default 20 per window; over the limit a failure gets 429, a correct secret never does); per authenticated client for tokens issued (`AUTH_RL_CLIENT`). | `src/Support/ClientIp.php`, `src/Issuer/TokenEndpoint.php` (new), `public/index.php` | `tests/Issuer/rate_limit_policy_test.php`: 60 attacker failures, then the correct secret succeeds; issuance cap; IP limit; XFF cases |
| SEC-12 case-variant bypass | Yes | Limiter keys use `strtolower(trim(client_id))`. | `src/Issuer/TokenEndpoint.php` | same test (alternates `victim-app` / `Victim-App `) |
| AS-09 non-atomic limiter | Yes (P13: 217 allowed of 50) | New optional `AtomicCounter` interface (`increment(key, ttl): int`). `FileCache` implements it with `flock` and an in-place update; `ArrayCache` implements it too. `RateLimiter` uses it when available, otherwise get+set as before. The interface docblock has a Redis note (INCR + EXPIRE NX) and an APCu note. Limits stay per node unless the cache is shared. | `src/Client/Cache/{AtomicCounter,FileCache,ArrayCache}.php`, `src/Issuer/RateLimiter.php` | `file cache: increment is atomic across processes`: 8 processes × 20 hits, limit 50 → **exactly 50** |
| AS-13 rotation never expires the old secret | Yes | `rotateSecret($id, $actor, int $graceSeconds = 86400)` sets `expires_at = now + grace` on every older secret and never extends an earlier expiry. New store method `AdminStore::expireSecret()` (Array, File and PDO). The panel reads `AUTH_SECRET_ROTATION_GRACE`. | `src/Admin/{AdminService,AdminStore,ArrayAdminStore,FileAdminStore,PdoAdminStore}.php`, `public/admin/index.php`, `src/Admin/views/client_detail.php` | `secret rotation gives the old secret an expiry` (valid at grace−1 s, rejected at grace) |

## 8. No credentials in errors (AS-22)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-22 PDO built outside `try`; DSN, user and password in the trace; config name echoed; `vendor/autoload.php` missing | Yes (P14, by code) | Issuer bootstrap moved into `buildIssuer()`. It takes no arguments, so no secret can appear in a trace frame. A `PDOException` is replaced by a generic "Database connection failed." and an unusable `AUTH_SIGNING_KEY` by a generic message. Startup errors return `{"error":"server_error","error_description":"Internal error."}`. The log gets only our own message (a missing config *name*), never the PDO message or a value. Both front controllers set `zend.exception_ignore_args=1`. Autoload falls back to the package `autoload.php`. | `public/index.php`, `public/admin/index.php` | `tests/Issuer/front_controller_test.php` runs `public/index.php` with `display_errors=1` and `zend.exception_ignore_args=0` against an unreachable MySQL: no password, DSN, user or trace in stdout/stderr |

## 9. State storage: no shared /tmp, no silent write loss, no object injection (SEC-14, AS-16)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| SEC-14 `/tmp` defaults: an attacker can pre-create the admin store or limiter dirs; persist errors are swallowed | Yes: `admin/index.php:62,123`, `index.php:62`, `FileAdminStore::persist` uses `@` with no check | Defaults moved to the package's `var/` (git-ignored, created 0700): `var/authsign-admin.json`, `var/admin-rl`, `var/cache`. Override with `AUTH_ADMIN_DATA_DIR`, `AUTH_ADMIN_FILE`, `AUTH_CACHE_DIR`. New `SecurePath`: a state dir or file that is a symlink, owned by another user, or group/world-writable is **refused** (exception, generic 500). `FileAdminStore::persist` **throws** on a failed write or rename, so a revocation is never reported done when it was not saved. | `src/Support/SecurePath.php` (new), `src/Admin/FileAdminStore.php`, `src/Client/Cache/FileCache.php`, `public/index.php`, `public/admin/index.php`, `bin/authsign-admin`, `.gitignore` | `tests/Admin/state_storage_test.php`: planted 0666 store refused; 0777 cache dir refused; read-only dir → `revokeTokens` throws |
| AS-16 `unserialize` without `allowed_classes` | Yes (P10b) | `unserialize(…, ['allowed_classes' => false])` in `get()` and `increment()`. Only scalars and arrays are ever cached. | `src/Client/Cache/FileCache.php` | `file cache: never instantiates objects…` |

## 10. Security event logging (SEC-13, part of AS-23)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| SEC-13 / AS-23 no issue, deny, rate-limit or admin-login events; report-mode log has no client id | Yes | `TokenEndpoint` takes an optional logger `callable(string $event, array $context)` (PSR-3-like) and emits `token_issued` (client_id, jti, scope, ip), `token_denied` (client_id as sent, sanitised and bounded; ip; error), `rate_limited` (which limit, ip, client_id) and `introspect_denied`. The issuer front controller writes each one as an `authsign.security {json}` line to the PHP error log. `ClientTokenFilter` logs **every** rejection in both modes as one JSON line: route, method, status, error, ip, and the *unverified* client_id/jti from the payload, labelled as unverified. The admin panel audits `admin_login`, `admin_login_failed` and `admin_login_rate_limited` with the IP. Tokens, secrets and header values are never logged. | `src/Issuer/TokenEndpoint.php`, `public/index.php`, `src/Yii/ClientTokenFilter.php`, `public/admin/index.php` | `security log: issue, deny and rate-limit events…` (asserts no secret, attempted secret or token in the log); `filter: enforce-mode rejections are logged…` |

Still open from AS-23: writing token events into `audit_log` (`ip`/`jti` columns). The error-log line is enough for a SIEM; DB writes on the hot path were not added.

## 11. TTL validation matches the issuer (AS-17)

| Finding | Verified | Change | Files | Tests |
|---|---|---|---|---|
| AS-17 admin accepts TTL up to 86400; the issuer clamps to `AUTH_MAX_TTL` | Yes | `cleanTtl` validates against the `maxTokenTtl` passed to `AdminService` (from `AUTH_MAX_TTL`). An existing client stored with a larger TTL must be lowered when it is next edited. | `src/Admin/AdminService.php` | `client TTL is validated against the issuer max TTL…` |

## 12. Status of every finding

| ID | Status | Note |
|---|---|---|
| AS-01, AS-02, AS-05 | Fixed | §1 |
| AS-03 | Fixed | §3 |
| AS-04, PERF-01 | Fixed | §4. In PHP-FPM one openssl key build (~0.5 ms) per request remains: a static memo cannot outlive an FPM request, and openssl key objects cannot be stored in APCu. |
| AS-06, AS-11 | Fixed | §6. Re-auth for key operations: deferred (UI work). |
| AS-07, AS-10 | Fixed | §5 |
| AS-08, AS-09, AS-13 | Fixed | §7. A cluster-wide limit still needs a shared Redis `AtomicCounter` (documented, not built: no Redis client dependency). |
| AS-12 | Fixed | §2 |
| AS-14 | Fixed | §1. Same-second granularity (a token issued in the second of a revoke is revoked) is kept: it fails safe. |
| AS-15 | Fixed | §3 (key rows), §4 (JWKS documents) |
| AS-16 | Fixed | §9 |
| AS-17 | Fixed | §11 |
| AS-18 | Partly fixed | §6: timing oracle and Secure cookie fixed. **Deferred:** a two-step confirm page in place of the inline `confirm()` blocked by CSP. That is UI work; for now the destructive actions themselves are guarded server-side (§1, §3). |
| AS-19 | Deferred (redesign) | No end-user identity in tokens. Needs an IdP and token exchange (03 §7.1). |
| AS-20 | Deferred | Consumer stampede / default lock. Needs an atomic `add` on the consumer's Yii cache. Low risk now that the client-id limit only counts failures (§7). |
| AS-21 / SEC-23 | Deferred | Authenticating `/oauth/revocations` changes the guard↔issuer contract (`RevocationList` would need credentials). Keep the vhost/IP restriction until a guard credential is designed. Restricting introspection to its own client or an allow-list is also deferred. |
| AS-22 | Fixed | §8 |
| AS-23 | Mostly fixed | §10. Writing token events into `audit_log` is deferred. |
| SEC-06 | Fixed | §2. Verb-based scopes for GET actions that mutate remain (use `scopeOverrides`; per-action scope map is a redesign). |
| SEC-12, SEC-13, SEC-14, SEC-21, SEC-22 | Fixed | §7, §10, §9, §3, §1 |
| Single-flight JWKS refresh | Deferred | Needs atomic `add` on the guard's Yii cache. §4 already bounds outage traffic. |

Final suite: `php tests/run.php` → **126 tests, 630 assertions, 126 passed, 0 failed** (baseline 77/288).

## Yii2 server (`Web_Code/AuthSign/`)

The HTTP layer (issuer + dashboard) is rebuilt on Yii2 in `Web_Code/AuthSign/` (advanced template layout: `api/`,
`backend/`, `console/`, `common/`; no frontend). The core in `src/` is used unchanged and keeps zero runtime
dependencies. `public/` is deprecated but still works. Details and env vars: `Web_Code/AuthSign/README.md`.

| Item | Change | Files | Tests |
|---|---|---|---|
| HTTP contract | `api/` answers identically to `public/index.php` (paths, bodies, statuses, headers incl. `WWW-Authenticate` case, `Retry-After`; no method override, strict URL parsing) | `Web_Code/AuthSign/api/**`, `Web_Code/AuthSign/common/components/{Request,Response,ClientCredentials}.php` | `Web_Code/AuthSign/api/tests/contract/ContractTest.php`: 105 requests + 5 broken-config cases, all identical |
| AS-08/09 cluster-wide limits (deferred above) | Redis `AtomicCounter` (`RedisCounterCache`, Lua `INCR`+`EXPIRE`) in `Web_Code/AuthSign/` only. On Redis failure: local file counters for `AUTH_REDIS_RETRY` s, logged; never fail open | `Web_Code/AuthSign/common/components/RedisCounterCache.php` | `RedisCounterCacheTest`, `RateLimitTest`, docker demo |
| QA-AS-03 expired counter files never deleted | `FileCache::purgeExpired()` + `./yii cleanup/rate-limits` (cron) | `src/Client/Cache/FileCache.php`, `Web_Code/AuthSign/console/controllers/CleanupController.php` | `tests/Client/file_cache_purge_test.php`, `ConsoleCommandsTest` |
| QA-AS-04 store failure during login is a fatal | Admin store built lazily; failures are a generic 500 with no path | `Web_Code/AuthSign/backend/controllers/{BaseController,AuthController}.php` | `DashboardSecurityTest::testStoreFailureDuringLoginIsAPlain500` |
| QA-AS-05 refresh re-POSTs a rotation | Post/Redirect/Get one-time reveal: ciphertext in the session, key in an HttpOnly SameSite=Strict cookie scoped to `/reveal/`; shown once | `Web_Code/AuthSign/backend/components/Reveal.php`, `RevealController.php` | `DashboardFlowTest::testRotateIsNotRepeatedByARefresh…`, `testCreateClientShowsTheSecretOnce…` |
| QA-AS-10 failed-login audit stores typed username | Stored only for an existing account, otherwise `(unknown user)` | `AuthController.php` | `DashboardFlowTest::testLoginFailuresAreGenericTimedAndAudited` |
| QA-AS-11 session strict mode off | `useStrictMode` on (file and Redis sessions) | `Web_Code/AuthSign/backend/config/main.php` | `DashboardFlowTest::testPlantedSessionIdIsReplaced` |
| AS-18 inline `confirm()` blocked by CSP | External `admin.js` `data-confirm` handler; CSP has no `unsafe-inline` | `Web_Code/AuthSign/backend/web/js/admin.js`, views | `DashboardFlowTest::testSecurityHeadersOnEveryKindOfResponse` |
| Admin roles | New `AdminRoles` interface (`admin`, `viewer`); all three stores implement it; viewers are read only. Migration `004_admin_role.sql` (default `admin`) | `src/Admin/AdminRoles.php`, `src/Admin/*AdminStore.php`, `migrations/004_admin_role.sql` | `tests/Admin/admin_roles_test.php`, `DashboardSecurityTest::testViewerCanReadButNotChangeAnything` |
| Bug: `PdoAdminStore::upsertClient` | Used the named parameter `:now` twice, which fails with `SQLSTATE[HY093]` when emulated prepares are off. Now `:created`/`:updated` | `src/Admin/PdoAdminStore.php` | `DashboardFlowTest` (MySQL, emulation off) |

### Independent QA of `Web_Code/AuthSign/` (QA-SV-xx, `14-TEST-RESULTS.md`)

| Finding | Change | Files | Tests |
|---|---|---|---|
| QA-SV-01 sign-in timing reveals usernames (cost-10 dummy hash vs cost 12 on PHP 8.4; disabled/empty password skipped the hash) | Every attempt costs one password operation at `PASSWORD_DEFAULT`: `password_hash()` for an unknown/empty username, `password_verify()` for any known account (disabled and empty password included). Old-cost hashes are re-hashed on the next successful sign-in. Used by both dashboards | `src/Admin/AdminLogin.php`, `Web_Code/AuthSign/backend/controllers/AuthController.php`, `public/admin/index.php` | `tests/Admin/admin_login_test.php` (timing ±40–60 %, rehash), `DashboardSecurityTest::testLoginTimingDoesNotRevealWhichUsernamesExist` |
| QA-SV-02 `admin/add` without `--role` promotes a viewer | Unset `--role` keeps the current role (new accounts: admin); a reset also keeps a disabled account disabled; the output shows created/reset and the role | `Web_Code/AuthSign/console/controllers/AdminController.php` | `ConsoleCommandsTest::testPasswordResetKeepsRoleAndEnabledState` |
| QA-SV-03 legacy `public/admin` ignores roles | Non-admin roles are refused at sign-in and signed out on every request. README: take `public/admin` offline once `Web_Code/AuthSign/backend` runs | `public/admin/index.php`, `Web_Code/AuthSign/README.md` | `tests/Admin/admin_http_test.php` (viewer refused; demoted admin signed out) |
| QA-SV-04 array-valued form fields → 500 on the Yii api | New `FormFields` turns every form value into a string without a warning (array → `"Array"`, what the old cast produced), in both issuers. Responses unchanged; no more warnings | `src/Issuer/FormFields.php`, `public/index.php`, `Web_Code/AuthSign/api/controllers/OauthController.php`, `Web_Code/AuthSign/common/components/ClientCredentials.php` | `tests/Issuer/form_fields_test.php`; contract +11 cases (arrays, keyed arrays, empty body, text/plain, multipart, 20 KB fields), no 500; also identical to the unmodified 74c3b42 `public/index.php` |
| QA-SV-05 password reset keeps old sessions | `SessionPolicy::start(…, ?AdminAccount)` stores a digest of the password hash; `check()` requires it to match (BC: optional) | `src/Admin/Http/SessionPolicy.php`, both dashboards | `session_policy_test.php`, `DashboardSecurityTest::testPasswordResetEndsExistingSessions` |
| QA-SV-06 sign-in limit per IP only | Failed sign-ins per normalised username across IPs (`AUTH_ADMIN_USER_LOGIN_LIMIT` 20 / `AUTH_ADMIN_USER_LOGIN_WINDOW` 900 s), failures only, bounded by the window. New read-only `RateLimiter::exceeded()` | `Web_Code/AuthSign/common/components/AuthSign.php`, `AuthController.php`, `src/Issuer/RateLimiter.php` | `rate_limiter_test.php`, `DashboardSecurityTest::testLoginLimitPerUsernameAcrossIps` |

Not changed: QA-SV-07 (demo-only docker settings, documented as such) and QA-SV-08 (`composer audit` needs network: run it in CI). The legacy `public/admin` did not get the per-username limit (it is to be taken offline).

Still deferred: an HTTP UI for managing admin users (console only: `./yii admin/*`), re-auth for key
operations (AS-06), and everything listed as deferred above.

Suites (after the QA-SV fixes): core `php tests/run.php` → 139 tests, 715 assertions, all passing (PHP 7.4 and 8.4).
`Web_Code/AuthSign/tests/run-docker.sh` → 63 tests, 1368 assertions, all passing on PHP 7.4.33 and 8.4.29 (Yii 2.0.56);
contract: 105 requests, all identical.

### Scope catalog and picker (dashboard)

Replaces the old flat scope list (a Select2 list of hundreds of full URLs) with a catalog imported from the API's OpenAPI document and a Swagger-style picker.
The scope model is unchanged (`module:read` / `module:write`).

| Item | Change | Files | Tests |
|---|---|---|---|
| Catalog from OpenAPI | `OpenApiCatalogParser`: module = segment after `index.php/` (else first segment after an optional version), lowercased, as `ScopeMapper` sees it; required scope from the real `ScopeMapper` (overrides honoured); version, method, path, summary, description, tags, deprecated kept. Untrusted input: size (5 MiB), depth (64), 5000 operations, 500 modules; control/bidi characters removed, text cut to fixed lengths; non-method keys (`module_name`, `parameters` …) ignored; odd paths (relative, dot segments, templated or invalid module, bad characters, case-only duplicates) skipped with a reason | `src/Scope/Catalog/*` | `tests/Scope/catalog_test.php` + fixture `tests/Scope/fixtures/openapi-catalog.json` (hand-written) |
| Storage | `ScopeCatalogStore` (Array, File with SEC-14 checks, PDO); migration `005_scope_catalog.sql` + Yii `m261220_000005` (one row per module, endpoints JSON) | `src/Scope/Catalog/*ScopeCatalogStore.php`, `migrations/005_scope_catalog.sql`, `Web_Code/AuthSign/console/migrations/` | store tests; `ConsoleCommandsTest` (schema parity, 5 migrations) |
| Import, no SSRF | Dashboard upload only (admin, CSRF, limits) with an import report; `./yii scope-catalog/import [file]`, optional `AUTH_SCOPE_CATALOG_URL` fetched only by the console (http/https, timeout, no redirects, size limit). Every import audited (`scope_catalog_imported`) | `Web_Code/AuthSign/backend/controllers/ScopesController.php`, `Web_Code/AuthSign/console/controllers/ScopeCatalogController.php`, `ScopeCatalogService` | `ScopeCatalogTest` (role, CSRF, size/depth, bad JSON, report, audit), `ConsoleCommandsTest::testScopeCatalogImportFromFileAndUrl` |
| Picker | Client create/edit: search, version filter, module cards with Read/Write toggles (write implies read), covered rows highlighted, sticky chips + coverage, select-all-read, clear, validated custom scope; out-of-catalog scopes kept as warning chips. The textarea stays the form field (no-JS fallback) | `Web_Code/AuthSign/backend/views/clients/_scopes.php`, `views/scopes/_catalog.php`, `web/js/scope-picker.js`, `web/css/admin.css` | `ScopeCatalogTest::testClientSaveWithPickerValues` |
| Browse / reach | Read-only *Scope catalog* page (viewer + admin); client page "What this client can reach" | `views/scopes/index.php`, `views/clients/view.php` | `ScopeCatalogTest::testViewerBrowsesReadOnly` |
| Server-side limit | At most 200 scopes per client (`AdminService::MAX_SCOPES`), Arabic message | `src/Admin/AdminService.php`, `CoreMessages.php` | `admin_service_test.php`, `CoreMessagesTest` |
| XSS | Catalog values escaped in every view (`Html::encode`), JS writes only `textContent`; CSP unchanged | views, `scope-picker.js` | `ScopeCatalogTest::testCatalogValuesAreAlwaysEscaped` |

Checked locally against a real OpenAPI document (not committed): imports with no skipped operations.

### Scope picker: QA follow-up (OBS-SP-01, QA-SP-01..06, `14-TEST-RESULTS.md`)

| Finding | Change | Files | Tests |
|---|---|---|---|
| OBS-SP-01 + QA-SP-01 GET routes that change data; catalog ignored overrides | One override map for guard and catalog. Keys are the guard's route (`$action->getUniqueId()`, lowercased; verified in `ClientTokenFilter::beforeAction`), not URL paths. `./yii scope-catalog/routes /path/to/api` reads urlManager rules as text (configs never included) to link catalog URLs to routes. The catalog is resolved with the real `ScopeMapper` + overrides (route module, override scope). Suspected GET-writes (`WriteVerbs`, word-based, read-verb prefix excluded) are suggested, never applied: accept one/bulk as write (server-computed scope) or reviewed. Dashboard page (viewer read-only, admin CSRF + audit), row badges, Copy config; `./yii scope-catalog/overrides --format=php|json`; new `ClientTokenFilter::$scopeOverridesFile` (JSON; invalid = config error). Migration 006 | `src/Scope/ScopeOverrides.php`, `src/Scope/Catalog/{UrlRuleRouteMap,WriteVerbs,ScopeCatalogService,*ScopeCatalogStore}.php`, `src/Yii/ClientTokenFilter.php`, `migrations/006_scope_overrides.sql`, `Web_Code/AuthSign/backend/{controllers/ScopesController.php,views/scopes/*}`, `Web_Code/AuthSign/console/controllers/ScopeCatalogController.php` | `tests/Scope/{scope_overrides,route_overrides}_test.php`, `tests/Yii/client_token_filter_test.php`, `ScopeOverridesTest`, `ConsoleCommandsTest::testRouteMapAndOverridesExport` |
| QA-SP-02 per-read timeout only | curl with a total `CURLOPT_TIMEOUT`, http/https only (also redirects), not followed, size cap in the write callback | `ScopeCatalogController.php` | `testUrlFetchHasATotalDeadline` (trickling server stopped at 2 s; 302 refused) |
| QA-SP-03 password prefix kept in the source label | Strip userinfo (to the last `@` of the authority), query and fragment before truncating; console stores `scheme://host[:port]/path` | `ScopeCatalogService::source()`, console | `catalog source label…` |
| QA-SP-04 memory amplification | Containers (≤100 000) and values (≤200 000) counted before `json_decode`; ≤20 000 paths; allocation-free list check; bounded `clean()`; default limit 3 MiB | `OpenApiCatalogParser.php`, `AuthSign.php` | hostile 3 MiB files parsed in a subprocess at `memory_limit=128M`: refused, no fatal |
| QA-SP-05 prototype keys in the picker | `Object.create(null)` maps; `__proto__`/`constructor:read` show as invalid/unknown chips and stay in the field | `scope-picker.js` | `ScopeCatalogTest` (static), browser check |
| QA-SP-06 refused imports not audited; audit outside the transaction | `scope_catalog_import_refused` (dashboard, console file/URL); the import's audit row is written inside the catalog transaction (PDO) / before the rename (file) | `ScopeCatalogService.php`, stores, controllers | `ConsoleCommandsTest::testCatalogReplaceAndAuditShareOneTransaction`, core store test, `ScopeCatalogTest` |

### Dashboard, tokens, failures and admin users (dashboard parity with the previous admin)

The previous admin had a home page with counters, a token grid, a failed-access grid and admin-user
management. They are rebuilt on the new dashboard with every change on POST + CSRF and audited, all
values escaped, no secrets or request bodies recorded, and no token stored (only its jti). Deliberately
not carried over: deleting token rows from the UI (purged by a console command instead) and e-mail
password reset (the dashboard is internal and sends no mail).

| Item | Change | Files | Tests |
|---|---|---|---|
| Issued-token register | Migration 007: `issued_tokens` (jti PK, client_id, scope, issued_at, expires_at, ip, revoked_at, revoked_by, revoke_reason; indexes on issued_at, (client_id, issued_at), expires_at, (revoked_at, expires_at)). Never the token or a hash of it. `TokenEndpoint` records each token after the limits and before returning it. **Fail closed**: if the INSERT fails, the request is a 500 `server_error` and no token is returned. The issuer already needs the same database for the client lookup, so no new dependency; cost: one primary-key INSERT | `src/Issuer/{IssuedTokenStore,TokenEndpoint,Issuer}.php`, `src/Issuer/Repository/{Pdo,Array}IssuedTokenStore.php`, `migrations/007_tokens_dashboard.sql`, `m261220_000007`, `public/index.php`, `common/components/AuthSign.php` | `jti revocation: a write failure issues no token`, `TokensFailuresTest::testIssuerFailsClosedWhenTheTokenRecordCannotBeWritten`, schema parity (7 migrations) |
| Per-token revocation | Dashboard *Tokens → token → Revoke* (admin, POST + CSRF, reason required, audited `token_revoked`). `/oauth/revocations` gains an optional `revoked_jtis` `{jti: exp}` (unexpired only); `revocations` unchanged. `RevocationList` honours it, accepts documents without it and old cached copies; a malformed list or more than 10 000 entries is a failed fetch (last-known-good, else fail closed). Introspection: revoked jti → `active: false` (store error → inactive). Cap `AUTH_REVOKED_JTI_MAX` (default 1000, max 5000): beyond it a revoke is **refused** with "revoke the whole client instead"; nothing is ever dropped. Guards older than this change ignore the new field (they only revoke per client) | `src/Admin/TokenAdmin.php`, `src/Guard/{RevocationList,ResourceGuard}.php`, `src/Issuer/Issuer.php`, `backend/controllers/TokensController.php` | `tests/Guard/jti_revocation_test.php` (e2e issue → revoke → guard after refresh → introspection, cap, old format/cache, malformed lists), `TokensFailuresTest::testPerTokenRevocationEndToEnd`, `testDenylistCapRefusesFurtherRevokes` |
| Tokens page | Filters (client, status active/expired/revoked, issued date range ≤ 92 days, scope contains, jti prefix), whitelisted sorting, pagination, counts capped at 10 000; CSV export (admin, audited `tokens_exported`, ≤ 50 000 rows, cells starting with `= + - @ TAB CR` get a leading `'`). No delete: `./yii cleanup/tokens` purges rows expired more than `AUTH_TOKEN_RETENTION_DAYS` (30) ago | `common/components/Insights.php`, `backend/components/Csv.php`, `views/tokens/*`, `console/controllers/CleanupController.php` | `testTokenGridFiltersEscapingAndInjection`, `testCsvExportIsAdminOnlyAuditedAndFormulaSafe`, `ConsoleCommandsTest::testCleanupTokensKeepsRowsInsideTheRetention` |
| Failures page | The issuer writes `token_denied` / `introspect_denied` (reason = OAuth error code) and `rate_limited` (once per limit and IP per window) to `audit_log` with the IP, best effort. The client id is stored only when it names a registered client, else `(unknown client)`. Page: filters (event, client, reason, IP, dates), counts by reason, top IPs; admin + viewer | `src/Issuer/Repository/PdoSecurityEventLog.php`, `views/failures/index.php` | `testFailuresAreRecordedWithoutSecretsAndFilterable` |
| Dashboard home | Landing page (`/`; clients moved to `/clients`): KPI cards (clients, tokens 24 h/7 d, denials 24 h/7 d, revocations, active key age with a rotation warning after `AUTH_KEY_ROTATION_DAYS` (90), admin users, scope catalog), server-rendered SVG charts (issued vs denied per day for 14 days, top clients, top denial reasons) with a text alternative and a table toggle, RTL-mirrored; latest failures and admin actions, each linked. Queries are bounded by time windows on indexes (`audit_log (event, at)` added in 007) | `backend/controllers/DashboardController.php`, `backend/components/Charts.php`, `views/dashboard/index.php` | `testDashboardIsTheLandingPageAndClientsHaveTheirOwnUrl` |
| Admin users | Admin only (viewers: 403, no nav entry). List (role, state, last sign-in from the new `admin_users.last_login_at`, locked), create (generated password shown once via reveal-once, or set with the 12-character policy), change role, disable/enable, reset password, unlock; no self-change, never the last enabled admin; POST + CSRF + audited. Sessions end on reset/disable (QA-SV-05) and now also on a role change (session bound to its role). `./yii admin/unlock <user>` (QA-SV-09, operational fix) | `src/Admin/{AdminUsers,AdminDirectory}.php`, stores, `backend/controllers/AdminsController.php`, `BaseController.php`, `AuthController.php`, `console/controllers/AdminController.php`, `src/Issuer/RateLimiter.php` (`reset`) | `tests/Admin/admin_users_test.php`, `AdminUsersTest`, `ConsoleCommandsTest::testAdminUnlockClearsThePerUsernameLock`, `DashboardSecurityTest` (role change ends the session) |

### Unauthorized attempts, deny reporting, paging and the dashboard range

| Item | Change | Files | Tests |
|---|---|---|---|
| Reason codes | `OAuthException::because()`; the issuer tells unknown client, wrong secret, disabled client, missing credentials, scope not allowed and unsupported grant apart **internally**. `audit_log.reason` = `<error>:<detail>`; HTTP answers unchanged. Introspection with a failed caller: `caller_auth_failed` | `src/Issuer/{Issuer,TokenEndpoint}.php`, `Exception/OAuthException.php`, `Repository/PdoSecurityEventLog.php` | `TokensFailuresTest::testFailuresAreRecordedWithoutSecretsAndFilterable` |
| Dashboard actions without permission | A signed-in viewer trying an admin-only page or any non-GET action is audited `admin_forbidden` (actor, `ip=… METHOD /path`), listed on Failures | `backend/controllers/BaseController.php` | `AdminUsersTest::testViewersGetNothing` |
| Guard reason codes | `GuardResult::withReason()`: machine reason, and only for a token that verified its claims and the required scope. Status, error and description unchanged | `src/Guard/{GuardResult,ResourceGuard}.php` | `deny_reporter_test.php` |
| `DenyReporter` (opt-in, off by default) | Buffers per request, sends once at the end (after `fastcgi_finish_request()`), timeout 1 s (max 5), ≤ 100 per batch, per-minute cap via the cache, 60 s back-off after a failure, drops counted and reported with the next batch. Never throws, never changes the decision; no token, header, query or body. `ClientTokenFilter::$denyReporter` (https only unless `allowInsecure`) | `src/Guard/DenyReporter.php`, `src/Yii/ClientTokenFilter.php` | `deny_reporter_test.php` (endpoint down/throwing/slow/401: decision unchanged; fields; caps; back-off), `GuardEventsTest::testTheCoreReporterTalksToTheRealEndpoint` |
| `POST /guard/events` | `api/` only (outside the `public/` contract). Active token of an enabled client with scope `authsign/guard/report`; per-client (`AUTH_GUARD_EVENTS_RL`) and per-IP limits; ≤ 64 KB, ≤ 100 events; strict whitelist validation, whole batch rejected on any error. Refusals audited `guard_events_denied`, drops `guard_events_dropped`. Migration 008 `guard_denials` (indexes on at and (client_id/route/reason/ip, at)); purged by `cleanup/tokens` after `AUTH_GUARD_EVENTS_RETENTION_DAYS` (90) | `src/Issuer/{GuardEventIntake,GuardEventStore}.php`, `Repository/PdoGuardEventStore.php`, `api/controllers/GuardController.php`, `migrations/008_guard_denials.sql`, `m261220_000008` | `guard_event_intake_test.php`, `GuardEventsTest`, `ConsoleCommandsTest` (8 migrations, purge) |
| Access denied (API) page | `/denials` (admin + viewer): filters (client, reason, route prefix, IP, dates), grouping by route / client / reason, link from the client page | `backend/controllers/DenialsController.php`, `views/denials/index.php` | `AuditDenialsTest::testDenialsPageFiltersGroupsAndEscapes` |
| Paging and audit filters | Shared pager (page links, prev/next, 25/50/100, filters in the URL, offset capped at the 10 000 count cap) on Tokens, Failures, Audit and Access denied. `/audit`: filters event, client, IP, text, dates | `views/site/_pager.php`, `AuditController.php`, `Insights.php` | `AuditDenialsTest::testAuditPagesWithFiltersKeptInTheUrl`, `testTokensAndFailuresUseTheSharedPager` |
| Dashboard | Range switch 24 h / 7 d / 30 d; trend versus the previous period on tokens issued, denied requests, unauthorized attempts and API denials; unauthorized-attempts panel by kind; top offending IPs and clients linking to the filtered lists; hourly chart for 24 h | `DashboardController.php`, `views/dashboard/index.php`, `Charts.php`, `Insights.php` | `AuditDenialsTest::testDashboardRangeTrendAndUnauthorizedPanel` |

### Endpoint scopes and the permission picker

A client can be granted one endpoint instead of a whole module. Neutral examples only (no real API routes).

| Item | Change | Files | Tests |
|---|---|---|---|
| Endpoint scope | New scope kind: the guard route key `module/controller/action` (`^[a-z0-9_-]+(/[a-z0-9_-]+)+$`, ≤190 chars). `Scope::grantsRoute()`: required module scope (verb rule, overrides, write⇒read) OR the exact endpoint scope equal to the lowercased route. No prefix, no wildcard, any HTTP method of that action. `ResourceGuard` uses it; fail-closed order unchanged | `src/Scope/Scope.php`, `src/Guard/ResourceGuard.php` | `tests/Scope/scope_test.php`, `tests/Guard/resource_guard_test.php` |
| Validation and size | `AdminService` accepts both kinds (dashboard, console, legacy `public/admin`); 200 scopes and 4096 characters joined (token ≈ 6 KB, fits an 8 KB header). Issue-time `scope=` clamps by exact intersection (unchanged). Arabic core messages | `src/Admin/AdminService.php`, `CoreMessages.php` | `admin_service_test.php`, `issuer_test.php`, `CoreMessagesTest`, `OauthEndpointsTest::testEndpointScopeIsIssuedAndIntrospected` |
| Catalog | `ScopeCatalog::endpointScope()/reaches()`; coverage and `knows()` count endpoint scopes by their linked route; unknown routes listed as "not in the catalog" (still valid) | `src/Scope/Catalog/ScopeCatalog.php` | `route_overrides_test.php` |
| Picker | Compact permission list instead of Swagger blocks: one search (module/path/summary/route/method, `/` and Esc, highlights, count), filter chips (All, Selected only, Read, Write, Not linked, method, version), tri-state module checkbox + "x of y granted", endpoint checkboxes (disabled when not linked; checked+disabled when covered by a module scope; redundant endpoint scopes dropped when a module scope is selected), grouped chips, write warning, review mode. Prototype-free maps, no HTML parsing, CSP unchanged; RTL/LTR | `views/scopes/_catalog.php`, `views/clients/_scopes.php`, `web/js/scope-picker.js`, `web/css/admin.css`, `messages/ar/admin.php` | `ScopeOverridesTest::testEndpointScopesInPickerReachAndSave`, `ScopeCatalogTest` |

Limitation: an endpoint whose URL has no linked guard route (no route map, or no matching urlManager rule)
cannot be picked alone; it is greyed out and can be granted by its module scope or typed by hand.

## Restructure: repository layout and removals

| Change | What to do |
|---|---|
| **Removed** `public/index.php` (legacy issuer) | Serve `api/web` of the server app. The HTTP contract is unchanged and pinned by golden fixtures recorded from the old front controller (`api/tests/contract/_data/`); its two startup-error checks moved to `api/tests/functional/StartupErrorsTest.php`. Rollback = redeploy the previous tagged release. |
| **Removed** `public/admin/` (legacy panel) with `AuthSign\Admin\Http\View`, `AuthSign\Admin\Http\Csrf` and `src/Admin/views/*` | Use the dashboard (`backend/web`). `AuthSign\Admin\Http\SessionPolicy` stays. Package API removal: code that used `View`/`Csrf` must move to its own views. |
| **Removed** `bin/authsign-admin` | `./yii admin/add <user> [--role=admin\|viewer]` (file store: `AUTH_ADMIN_STORE=file AUTH_ADMIN_FILE=…`), plus `admin/role`, `admin/disable`, `admin/enable`, `admin/unlock`. Passwords now need 12 characters. |
| **Removed** root `phpunit.xml.dist`, the root `phpunit/phpunit` dev requirement and `autoload-dev`, `examples/issuer_demo.php` | Nothing used them (`php tests/run.php` is the package suite; `examples/demo.php` and `examples/pilot/` cover the demo and are now smoke-tested). |
| Moved `PLAN.md` → `docs/DESIGN.md`, `TODO.md` → `docs/TODO.md`, this file → `CHANGELOG.md` | — |
| `.gitattributes` export-ignore | A Composer dist install of `musab/authsign` receives only `src/`, `migrations/`, `autoload.php`, `composer.json`, `LICENSE`, `README.md`. |
| New package tests | No `yii\`/`Yii::` outside `src/Yii/`; every `src/` file parses on the running PHP; `examples/demo.php` and `examples/pilot/pilot.php` run clean. |
| Renamed `server/` → `Web_Code/AuthSign/` | Same layout as the team's other repositories. Docker: the compose file mounts the repository root (`../../..`) and the images serve `/repo/Web_Code/AuthSign/{api,backend}/web`; rebuild them. Move `docker/.env` and `docker/secrets/` along. |
| Renamed `backend\components\Bootstrap` → `backend\components\LanguageSelector` | Only the class name; it still picks the dashboard language. |

## Dashboard re-skin (Bootstrap 5.3.8)

| Area | Change | Tests |
|---|---|---|
| CSS | Bootstrap 5.3.8 from Composer `twbs/bootstrap` (MIT), published by `composer install` to `backend/web/vendor/bootstrap-5.3.8/` (`bootstrap.rtl.min.css` for Arabic). CSS only: no CDN, npm, jQuery, Bootstrap JS or yii2-bootstrap5 widgets. Colour tokens #00538e (primary) and #00a9d7 (accent). No logos: a text wordmark "AuthSign". Dark mode dropped | `UiTest` (pinned version, assets served) |
| Fonts | Self-hosted Roboto (Apache-2.0), Almarai (OFL-1.1), Material Symbols Outlined subset of 17 icons (Apache-2.0), licence texts next to the files | `UiTest::testAssetsAreServedFromVersionedPaths` |
| Navigation | Top navbar with sections (Security, Configuration) as `<details>` menus, active state, mobile collapse without JS; nothing overflows at 380 px | `AuditDenialsTest`, `TokensFailuresTest` |
| CSP | Adds only `font-src 'self'` and `img-src 'self' data:`; still no inline script or style | `UiTest::testEveryPageIsCspCleanAndUsesTheBootstrapBuildForItsDirection`, CSP assertions |
| Pages | Every page re-skinned; scope-picker behaviour, forms, CSRF and one-time reveal unchanged; Bootstrap pagination | full backend suite |
