# AuthSign server (Yii2)

[English](#english) · [العربية](#arabic)

<a id="english"></a>

## What this is

The HTTP layer of AuthSign rebuilt on **Yii2 (advanced template layout)**, so it looks like the
team's other Yii2 projects (e.g. hakeem-rbac). It replaced the plain-PHP entry points
`public/index.php` (issuer) and `public/admin/index.php` (dashboard), which have been removed.

All security logic (JWT signing, client authentication, rate limiting, revocation, admin sessions,
key lifecycle) still lives in the framework-free core in `../../src` and is used **unchanged**. Only
routing, sessions, CSRF, views, config and wiring are Yii2. The core keeps zero runtime dependencies;
Yii2 is a dependency of `Web_Code/AuthSign/` only.

| App | Purpose | Exposure |
|---|---|---|
| `api/` | Issuer: `POST /oauth/token`, `POST /oauth/introspect`, `GET /.well-known/jwks.json`, `GET /.well-known/oauth-authorization-server`, `GET /oauth/revocations` | **The only public web root** (`api/web`). `/oauth/revocations` must be internal only. |
| `backend/` | Admin dashboard (clients, keys, audit; Arabic RTL by default, English available) | **Internal only** (VPN / admin network). Never on the public LB. |
| `console/` | Migrations, first admin, key generation, cleanup | CLI only |
| `common/` | Shared config, `AuthSign` wiring component, Request/Response, Redis counters | — |

**There is no `frontend/` app.** AuthSign has no end-user pages: machines get tokens from `api/`, and
operators use `backend/`. An empty frontend would only be one more web root to secure.

### HTTP contract

`api/` answers **byte-for-byte like the former `public/index.php`**: same paths, request formats, JSON bodies,
status codes and headers (`Cache-Control: no-store`, `Pragma: no-cache`, `X-Content-Type-Options:
nosniff`, `WWW-Authenticate` on `invalid_client`, `Retry-After` on 429). `X-Http-Method-Override`,
`?r=` routes and pretty-URL variants are not honoured. CSRF is off only for the OAuth endpoints (it is
on for every dashboard form). This is enforced by `api/tests/contract/ContractTest.php`: it sends 105
requests plus 5 broken-config startups to `api/` and compares the full responses with golden fixtures
in `api/tests/contract/_data/`, recorded from the old front controller before it was removed
(`AUTH_CONTRACT_RECORD=1` re-records them from `api/` after a deliberate contract change).

One addition is outside that contract: `POST /guard/events` (optional deny reporting from the API
guards, see "Access denied (API)").

## Requirements

- PHP 7.4 or 8.x with `openssl`, `json`, `pdo_mysql`, `mbstring` (tested on 7.4.33 and 8.4.29)
- MySQL 5.7+/8 (or MariaDB) for the client/key store
- Redis (recommended; required for cluster-wide rate limits and shared dashboard sessions)
- Composer 2. Yii **2.0.55 or later** is required (CVE-2026-39850); the lock pins 2.0.56.

## Install

```bash
cd Web_Code/AuthSign
composer install            # production: composer install --no-dev --optimize-autoloader
./init --env=Development    # or --env=Production; generates yii, */web/index.php, *-local.php
```

`composer install` also publishes the pinned Bootstrap CSS (`twbs/bootstrap` 5.3.8, MIT) to
`backend/web/vendor/bootstrap-5.3.8/` (git-ignored; `php backend/assets/publish.php` does it by hand).
The dashboard uses Bootstrap's CSS only: no CDN, no npm, no jQuery, no Bootstrap JS, no inline script.
Fonts (Roboto, Almarai, a Material Symbols subset) are self-hosted in `backend/web/fonts/` with their
licences. The CSP allows `font-src 'self'` and `img-src 'self' data:` in addition to `'self'` styles
and scripts.

`./init` copies `environments/<env>/` into place. The generated files are git-ignored and contain
**no secrets**: every value is read from the environment.

## Configuration (environment variables)

Existing `AUTH_*` names from the former `public/` entry points are reused with the same meaning and defaults. **New** marks
variables introduced by `Web_Code/AuthSign/`.

| Variable | Default | Used by | Notes |
|---|---|---|---|
| `AUTH_DB_DSN`, `AUTH_DB_USER`, `AUTH_DB_PASSWORD` | — | all | MySQL store |
| `AUTH_SIGNING_KEY`, `AUTH_SIGNING_KID` | — | api, backend | PEM private key and its kid |
| `AUTH_SIGNING_KEY_FILE` **New** | — | api | Path to the PEM instead of `AUTH_SIGNING_KEY` (Docker/K8s secrets) |
| `AUTH_ISSUER_URL`, `AUTH_AUDIENCE` | — | api | |
| `AUTH_DEFAULT_TTL`, `AUTH_MAX_TTL` | 600, 3600 | api, backend | |
| `AUTH_RL_WINDOW`, `AUTH_RL_IP`, `AUTH_RL_CLIENT`, `AUTH_RL_CLIENT_FAIL` | 60, 120, 60, 20 | api | |
| `AUTH_TRUSTED_PROXIES` | — | api, backend | IPs/CIDRs of the LB; otherwise `X-Forwarded-*` is ignored. Only the LB's own addresses: a range that also holds callers lets them choose their IP |
| `AUTH_INTERNAL_CIDRS` **New** | — | api | When set, `GET /oauth/revocations` and `POST /guard/events` answer 404 to callers outside these IPs/CIDRs (caller IP as resolved with `AUTH_TRUSTED_PROXIES`) |
| `AUTH_AUDIT_FAILURE_RETENTION_DAYS` **New** | 90 | console | `./yii cleanup/tokens` also deletes issuer-failure rows of `audit_log` (refused token/introspection/guard-event requests, rate limits) older than this; dashboard actions are kept |
| `AUTH_CACHE_DIR` | app runtime | api, backend, console | File fallback for counters/JWKS cache |
| `AUTH_SECRET_ROTATION_GRACE` | 86400 | backend | |
| `AUTH_ADMIN_BASE` | `` | backend | URL prefix if the dashboard is mounted under a path |
| `AUTH_ADMIN_STORE`, `AUTH_ADMIN_FILE`, `AUTH_ADMIN_DATA_DIR` | `pdo` if `AUTH_DB_DSN` is set, else `file` | backend, console | |
| `AUTH_ADMIN_IDLE`, `AUTH_ADMIN_ABSOLUTE` | 900, 28800 | backend | |
| `AUTH_ADMIN_LOGIN_LIMIT`, `AUTH_ADMIN_LOGIN_WINDOW` | 10, 300 | backend | Sign-in attempts per client IP |
| `AUTH_ADMIN_USER_LOGIN_LIMIT`, `AUTH_ADMIN_USER_LOGIN_WINDOW` **New** | 20, 900 | backend | Failed sign-ins per username, from any IP. Only failures count; the real admin is blocked for at most one window |
| `AUTH_ADMIN_SECURE_COOKIE` | 0 | backend | Set to 1 behind TLS |
| `AUTH_ADMIN_LANG` **New** | `ar` | backend | `ar` or `en` (a user can switch; stored in a cookie) |
| `AUTH_SERVER_COOKIE_KEY` **New** | — (required) | backend | Yii cookie validation key, at least 32 characters; the dashboard refuses to start without it |
| `AUTH_SERVER_DEBUG` **New** | 0 | dev entry scripts | `1` turns on `YII_DEBUG` (Development env only; Production is always off) |
| `AUTH_REDIS_HOST` **New** | — | all | Empty: no Redis (file counters, file sessions) |
| `AUTH_REDIS_PORT`, `AUTH_REDIS_PASSWORD`, `AUTH_REDIS_DB` **New** | 6379, —, 0 | all | |
| `AUTH_REDIS_TIMEOUT` **New** | 1 | all | Connect/read timeout in seconds |
| `AUTH_REDIS_PREFIX` **New** | `authsign:` | api | Key prefix for rate-limit counters |
| `AUTH_REDIS_RETRY` **New** | 10 | api | Seconds a node stays on its local file counters after a Redis failure |
| `AUTH_SCOPE_CATALOG_MAX_BYTES` **New** | 3145728 | backend, console | Largest OpenAPI file a scope-catalog import accepts (see "Scope catalog and picker") |
| `AUTH_SCOPE_CATALOG_URL` **New** | — | console only | Optional http(s) URL of the API's OpenAPI JSON, fetched **only** by `./yii scope-catalog/import` (never by the dashboard, never editable in the UI) |
| `AUTH_SCOPE_CATALOG_TIMEOUT` **New** | 10 | console only | Total seconds for that fetch (connect + body; no redirects are followed) |
| `AUTH_SCOPE_CATALOG_FILE` **New** | `<AUTH_ADMIN_DATA_DIR>/authsign-scope-catalog.json` | backend, console | Catalog file when the admin store is `file` (with `pdo` it is the `scope_catalog` table) |
| `AUTH_REVOKED_JTI_MAX` **New** | 1000 | backend | Most individually revoked tokens that may be unexpired at once (1–5000). Beyond it a per-token revoke is refused: revoke the whole client (see "Per-token revocation") |
| `AUTH_TOKEN_RETENTION_DAYS` **New** | 30 | console | `./yii cleanup/tokens` deletes issued-token rows that expired more than this many days ago |
| `AUTH_KEY_ROTATION_DAYS` **New** | 90 | backend | The dashboard warns when the active signing key is older than this |
| `AUTH_GUARD_EVENTS_RETENTION_DAYS` **New** | 90 | console | `./yii cleanup/tokens` also deletes guard-reported denials older than this (at least 1) |
| `AUTH_GUARD_EVENTS_RL` **New** | 120 | api | Batches per reporting client and window (`AUTH_RL_WINDOW`) accepted by `POST /guard/events`; per IP the `AUTH_RL_IP` limit applies |
| `AUTH_API_RUNTIME`, `AUTH_BACKEND_RUNTIME`, `AUTH_CONSOLE_RUNTIME` **New** | `<app>/runtime` | each app | Runtime (logs, sessions) dir |

`ADMIN_PASSWORD` **New** (console `admin/add` only): the new admin's password; if unset it is read from stdin.

Test only: `AUTH_TEST_DB_DSN`, `AUTH_TEST_DB_USER`, `AUTH_TEST_DB_PASSWORD`, `AUTH_TEST_REDIS_HOST`,
`AUTH_TEST_REDIS_PORT`, `AUTH_TEST_KEEP`. The test database is **wiped** by the tests: never point it
at real data.

### Redis behaviour

- **Rate limits:** counters are shared across all api nodes (atomic Lua `INCR`+`EXPIRE`). If Redis
  fails, each node falls back to its local file counters for `AUTH_REDIS_RETRY` seconds and logs it.
  Limits become per node (degraded), **never disabled**. Token issuing continues.
- **Dashboard sessions:** stored in Redis so any backend node can serve any admin. If Redis is down
  the dashboard answers 500 (fails closed) and recovers when Redis is back.

## Database and first admin

```bash
./yii migrate                       # applies console/migrations in order (history: authsign_migration)
ADMIN_PASSWORD='…' ./yii admin/add alice     # or type the password on stdin; min 12 characters
                                    # on an existing account this resets the password: role and
                                    # enabled state are kept unless --role is given; its other
                                    # sessions end
./yii admin/role bob viewer         # admin | viewer (viewer = read only)
./yii admin/disable bob             # admin/enable bob
./yii admin/unlock bob              # clear bob's failed sign-in lock (per-username limit)
./yii key/generate --out=/run/secrets/authsign-key.pem   # prints the kid; activate it in the dashboard
./yii key/list
./yii cleanup/rate-limits           # purge expired file counters (cron, e.g. hourly)
./yii cleanup/tokens [--days=30]    # purge issued-token rows expired > AUTH_TOKEN_RETENTION_DAYS ago, and guard
                                    # denials older than AUTH_GUARD_EVENTS_RETENTION_DAYS (cron, daily, one node)
./yii scope-catalog/import swagger.json   # scope catalog for the dashboard's scope picker (see below)
./yii scope-catalog/routes /path/to/api   # link catalog URLs to guard routes (route overrides)
./yii scope-catalog/overrides --format=json      # route overrides for ClientTokenFilter
```

Migrations are the same SQL files the plain-PHP version uses, so an existing database is picked up
as is (an `ADD COLUMN` whose column already exists is skipped). Rolling a migration back is refused.

## Run locally

```bash
php -S 127.0.0.1:8080 -t api/web     router.php
php -S 127.0.0.1:8081 -t backend/web router.php
```

## Tests

PHPUnit 9.6, one suite per app (`common`, `console`, `api`, `backend`, `contract`):

```bash
tests/run-docker.sh                 # every suite on PHP 7.4 and 8.4 with throwaway MySQL + Redis
vendor/bin/phpunit                  # with AUTH_TEST_DB_* / AUTH_TEST_REDIS_* set
```

The functional tests start the real apps under `php -S` and fail the run on any PHP
warning/notice/deprecation. **Why PHPUnit and not Codeception:** Codeception 5 needs PHP 8, and
Codeception 4 is end-of-life and emits deprecations on PHP 8.4. One tool had to run unchanged on both
7.4 and 8.4; PHPUnit 9.6 does.

## Docker evaluation (multi-node)

```bash
cd docker && ./demo.sh       # builds, runs 27 checks, tears everything down
```

2 api nodes behind an nginx load balancer (`127.0.0.1:8080`), 2 backend nodes on a separate port
(`127.0.0.1:8081`), MySQL and Redis. `init-env.sh` creates a throwaway `.env` and signing key
(git-ignored). The checks cover shared rate limits, shared sessions, the same JWKS on all nodes,
`/oauth/revocations` blocked from outside, and the Redis-down behaviour above. It is an evaluation
setup, not a production deployment (the `X-AuthSign-Node` header exists for the demo only).

## Deploying behind a load balancer

1. **Two pools.** Public LB → api nodes only (web root `api/web`). Dashboard → backend nodes on an
   internal network/VPN only.
2. **`/oauth/revocations` and `/guard/events` internal only** (allow only the API hosts). The issuer
   keeps the legacy path rules (`/oauth/revocations/`, `/x/index.php/oauth/revocations` route there
   too), so at the LB **allow-list the exact public paths** (`/oauth/token`, `/oauth/introspect`,
   `/.well-known/jwks.json`, `/.well-known/oauth-authorization-server`) and deny the rest, rather
   than deny-listing a prefix. Also set `AUTH_INTERNAL_CIDRS` to the API hosts' ranges.
3. Set `AUTH_TRUSTED_PROXIES` to the LB addresses on every node (only those addresses). Have the LB
   replace, not append to, a client-sent `X-Forwarded-For` and set `X-Forwarded-Proto`.
4. **Same signing key and kid on every api node**, and the same `AUTH_SERVER_COOKIE_KEY` on every
   backend node. Point all nodes at the same MySQL and Redis.
5. Run `./yii migrate` **once, before** rolling out new code.
6. Cron: `./yii cleanup/rate-limits` hourly on each node; `./yii cleanup/tokens` daily on one node.
7. `composer install --no-dev`, `./init --env=Production`, `AUTH_ADMIN_SECURE_COOKIE=1`.

## Sign-in protection

- Every attempt costs one full password operation, whether the username exists, is disabled, or the
  password is empty, so timing does not reveal accounts. Hashes made with an older cost are upgraded
  at the next successful sign-in.
- Limits: per client IP (`AUTH_ADMIN_LOGIN_*`) and failed attempts per username (`AUTH_ADMIN_USER_LOGIN_*`).
- A password reset, a disable or a role change takes effect on the account's open sessions at their
  next request.

## Scope catalog and picker

The client form no longer needs scopes typed by hand. An admin imports the protected API's OpenAPI
document once (and again when the API changes); the form then shows every module as a card, like
Swagger UI, with **Read** / **Write** toggles and its endpoints (method, path, summary, and the scope
each one needs).

**Import** (replaces the whole catalog; clients' scopes are never changed by an import):

- Dashboard: *Scope catalog → Import* (admin role, CSRF), upload the API's `swagger.json`. Limits: `AUTH_SCOPE_CATALOG_MAX_BYTES`
  (3 MiB) and PHP's `upload_max_filesize`/`post_max_size` (raise them if your file is bigger than 2 MB),
  JSON depth 64, 100 000 objects/arrays and 200 000 values (checked before decoding, so a hostile file is
  refused well under `memory_limit=128M`), 20 000 paths, 5000 operations, 500 modules. If you raise the
  size limit, raise `memory_limit` for the console too.
- Console: `./yii scope-catalog/import /path/to/swagger.json`, or `./yii scope-catalog/import` with
  `AUTH_SCOPE_CATALOG_URL` set by ops (http/https, `AUTH_SCOPE_CATALOG_TIMEOUT`, no redirects, same size
  limit). The timeout is a total deadline. `./yii scope-catalog/show` lists the modules.
- **The dashboard never fetches a URL** (no SSRF from the UI).

Each import shows a report (modules, endpoints per version, skipped or odd paths and why, new and
removed modules, clients whose scopes are outside the new catalog) and is written to the audit log
(`scope_catalog_imported`; refused files are logged as `scope_catalog_import_refused`). The audit row
is written in the same database transaction as the catalog. Credentials, query and fragment of a URL are
never stored or logged.

**How paths become scopes.** Module = the path segment after `index.php/` (or, without `index.php`,
the first segment after an optional version prefix such as `v1`, `v1_0_1`, `v2`), lowercased: the same
module the API's `ClientTokenFilter`/`ScopeMapper` sees. GET/HEAD/OPTIONS need `module:read`, other
methods `module:write`; `module:write` also grants `module:read`. So `/v1/index.php/Orders/getPendingItems`
(GET) needs `orders:read`. Scopes are never URLs (see endpoint scopes below for a single endpoint).

**Endpoint scopes (one endpoint, not the whole module).** Besides `module:read` / `module:write` a client
may hold an **endpoint scope**: the guard's route key itself, e.g. `orders/item/remove-item` (Yii
`module/controller/action`, lowercased, as in route overrides). Grammar: `^[a-z0-9_-]+(/[a-z0-9_-]+)+$`, at
most 190 characters; it contains `/` and never `:`, so it cannot collide with a module scope. **Guard rule**
(`Scope::grantsRoute`, used by `ResourceGuard`): a request is allowed if the token grants the scope the route
requires (verb rule, overrides, write implies read — unchanged) **or** the token holds the endpoint scope equal
to the request's route key. Exact match only: `orders/item` does not grant `orders/item/view`, an endpoint
scope never grants other routes of its module, there is no wildcard. It grants that action for **every HTTP
method** that reaches it (the guard keys on the action, not on the verb). Signature, expiry and revocation are
checked first, as before (fail closed). At issue time a `scope=` request parameter is clamped by exact
intersection, as for module scopes. Limits per client: 200 scopes and **4096 characters** for the
space-joined list, so the token (about 6 KB at that size) fits the usual 8 KB request-header limit.
Endpoints whose catalog URL has no linked guard route (no route map, or no matching urlManager rule) cannot
be picked alone (they are greyed out): grant their module scope, or type the route by hand under *Advanced*.

**The picker** (client create/edit) is a permission list, not a Swagger copy: one search box (module, path,
summary, route key or method; `/` focuses it, Esc clears it; matches highlighted, result count, modules with
hits open), filter chips *All / Selected only / Read (GET) / Write (non-GET) / Not linked* plus method and
version selects. Each module row: a tri-state checkbox (none / some / all endpoints granted; ticking it
grants `module:write`, unticking removes the module's module and endpoint scopes), "x of y endpoints
granted", per-method counts and the Read/Write toggles (Write also selects Read). Each endpoint row: a
checkbox for its endpoint scope, method badge, path, one-line summary, the route key and the scope it needs;
an endpoint already covered by a selected module scope is shown checked and disabled ("Covered by
module:x"), and selecting a module scope drops endpoint scopes it now covers (announced in the status line).
The sticky bar groups chips as Modules / Endpoints (method badge + route), shows "covers N endpoints in M
modules", warns when the selection allows writes, and has *Review selection*, *Select all read* and *Clear*.
*Advanced: custom scope* accepts either kind (same rule as the server). Scopes outside the catalog are kept
and shown as warning chips. Without JavaScript the plain scopes field works as before. **The server stays
authoritative**: either grammar above, lowercased, de-duplicated, at most 200 scopes and 4096 characters.

*Scope catalog* (viewers and admins) browses the catalog read-only; each client page shows *What this
client can reach*. Catalog text is untrusted input: it is cleaned on import, escaped in every view, and
only ever set with `textContent` in `js/scope-picker.js`; the CSP is unchanged (no inline script).

Storage: table `scope_catalog` (migration `m261220_000006_create_scope_catalog`, one row per module, endpoints as
JSON) or, with the file store, `AUTH_SCOPE_CATALOG_FILE`. The issuer and the guard never read it.

### Route overrides (GET operations that change data)

An API may have actions that change data but are reached with **GET** (invented example: `GET Orders/removeItem`).
By the verb rule they need only `module:read`, so a read-only client could call them. A **route override** makes the guard
require another scope (normally `module:write`) for one route.

**Route keys are the guard's route, not the URL.** `ClientTokenFilter` passes `$action->getUniqueId()` to
`ScopeMapper`, i.e. the Yii route `module/controller/action` with Yii ids, compared lowercased. A Yii2 API
maps URLs to routes with urlManager rules in `<version>/modules/<Module>/config/main.php`, e.g.
`'GET Orders/removeItem' => 'orders/item/remove-item'`. So the override key is
`orders/item/remove-item`, never `Orders/removeItem`. The OpenAPI file only has URLs, so the
dashboard needs the rules to link them:

```bash
./yii scope-catalog/routes /path/to/api   # reads the rules as TEXT (never includes the configs)
```

Rules with `<params>` or invalid targets are skipped (the import says how many). Known differences between URL and route: the URL rule
can spell the action differently (`Orders/saveShipment` → `orders/shipment/save-shipment`), the route module
can differ from the URL module (e.g. `GET Customers/deleteCustomerLink` → `integration/customer/delete-customer-link`; the catalog then
shows the scope the guard really needs, e.g. `integration:read`), the same route serves several
versions (`v1`, `v1_0_1` … share one key), and one action may answer both GET and POST (an override
applies to every verb of that route). **Uncertainty:** rules defined outside these files (another
config, `<params>` patterns, modules nested in modules, a `defaultRoute`, a module registered under a
different id) are not seen; endpoints without a linked route show no guard route and cannot be
accepted as suggestions until the rule is found (add them by hand). The authoritative key is the
`route` field of the guard's deny log (`report` mode).

**Dashboard: Scope catalog → Route overrides** (viewers read-only; changes admin only, CSRF, audited):

- *Suggestions*: GET operations whose action name looks like a write (delete, update, insert, save, add,
  remove, change, set, create, cancel, reset, assign, sign, submit, send, edit, undo, mark, discharge …,
  as a word in camelCase/kebab/snake, and not starting with a read verb like get/list/find, so
  `getSettings` is not flagged). **Nothing is applied automatically**:
  accept one or many as *Require write* (the server computes `module:write`), or mark them *Reviewed*
  (the verb rule stays; the warning disappears; not exported).
- *Overrides*: the list, remove, and *Add an override by hand* (route, scope, reason).
- Catalog rows show the guard route (hover the path), an **override** badge, and **⚠ GET may write** on
  suspected GET-writes that have no override yet. The picker, "covers N endpoints" and "What this
  client can reach" use the overridden scopes.
- *Export for the API guard* with **Copy config**: a PHP array for `ClientTokenFilter::$scopeOverrides`
  and a JSON file for the new `ClientTokenFilter::$scopeOverridesFile`. Same output:
  `./yii scope-catalog/overrides --format=php|json`.

**The dashboard does not change the API.** Deploy the map to every app of the API that runs `ClientTokenFilter`, e.g.:

```php
'clientAuth' => [
    'class' => \AuthSign\Yii\ClientTokenFilter::class,
    // …
    'scopeOverridesFile' => '/etc/authsign/scope-overrides.json', // ./yii scope-catalog/overrides --format=json
],
```

A missing or invalid overrides file (or an invalid inline entry) is a config error at startup: the guard
never silently falls back to the verb rule. Clients that already hold `module:read` lose access to an
overridden route once the API reloads the map: check the report-mode deny log first. Long term, such actions
belong on POST/DELETE.

Storage: tables `scope_overrides` and `scope_route_map` (migrations `m261220_000007`, `m261220_000008`), or the
catalog file with the file store.

## Dashboard, tokens, failures and admin users

The dashboard opens on a **Dashboard** page; the client list is at `/clients`. Navigation: Dashboard,
Clients, Tokens, Failures, Access denied (API), Scope catalog, Signing keys, Audit log, Admin users (admins
only). Statistics need the PDO store and migrations 007/008; with the file store those pages say so.
Times are UTC.

**Dashboard** (admins and viewers): a range switch (*Last 24 hours / 7 days / 30 days*, default 7 days,
kept in the URL as `?range=`). Cards for tokens issued, denied token requests, **unauthorized attempts**
(issuer and dashboard) and **API requests denied** (reported by guards), each with the change versus the
previous period of the same length ("↑ 25% vs previous 7 days", in words, not by colour only; "new" when
the previous period was empty); then clients, revocations, the active signing key and its age (warning
after `AUTH_KEY_ROTATION_DAYS`), admin users and the scope catalog. Chart: tokens issued vs denied per
hour (24 h) or per day. Panels: **Unauthorized attempts** by kind (wrong or unknown credentials, scope not
allowed, introspection without valid credentials, dashboard sign-in failures and lockouts, dashboard
actions without permission, guard reports without a valid token, API requests denied by guards), each a
link to the filtered list; **top offending IPs and clients**, each a link to the Failures (or Access
denied) page filtered on it; top clients by tokens and top denial reasons; the latest failures and admin
actions. Charts are SVG drawn on the server (no script, no library, CSP unchanged), with a text summary
and a *Show as table* toggle, mirrored in Arabic. Every query is bounded by a time window on an index
(`issued_tokens.issued_at`, `audit_log (event, at)`, `guard_denials.at`), so the cost follows the window,
not the table size.

**Paging** (Tokens, Failures, Audit log, Access denied): page links, previous/next and 25/50/100 rows per
page; every filter stays in the URL. Counts stop at 10 000 ("10,000+") and paging goes no deeper than
that, so a deep page costs like the first one on a table with millions of rows: narrow the filters or the
dates to reach older rows.

**Audit log** (admins and viewers): every row of `audit_log`, newest first, filtered by event, client, IP,
"detail or actor contains" and dates (default 30 days, at most 92).

**Tokens** (admins and viewers): every token the issuer hands out is recorded in `issued_tokens`
(migration 007): jti, client, granted scope, issued/expires, caller IP. **The token itself, or any hash of
it, is never stored.** Filters: client, status (active/expired/revoked), issued date range (at most 92
days), scope contains, jti prefix; sortable by client, issued and expires; 50 per page; counts stop at
10 000. *Export CSV* (admins, audited as `tokens_exported`, at most 50 000 rows): cells that a spreadsheet
would evaluate (`= + - @`, tab, CR) get a leading `'`. There is no *delete*: the register is part of the
audit trail; `./yii cleanup/tokens` removes rows that expired more than `AUTH_TOKEN_RETENTION_DAYS` ago.

*Recording is fail closed:* the issuer writes the row after the rate limits and before it returns the
token. If the write fails, the request is answered `500 server_error` and no token is handed out, so
there is never a token the dashboard cannot list or revoke. The issuer already needs this database for
the client lookup, so this adds no new dependency; the cost is one INSERT by primary key.

### Per-token revocation

*Tokens → a token → Revoke this token* (admins; POST + CSRF; a reason is required and recorded in the
audit log as `token_revoked`). Only that token stops working; *Revoke all tokens* on the client page is
still the kill switch for a client.

- **Guards:** `/oauth/revocations` gains a field. Before: `{"revocations": {"client": revoked_before}}`.
  Now: `{"revocations": {…unchanged…}, "revoked_jtis": {"<jti>": <exp>, …}}`, listing only revoked
  tokens that have **not expired yet** (they drop out by themselves). Guards poll it as before (≤ 60 s),
  fail closed as before. A guard built from this version denies a listed jti; **older guards ignore the
  new field** (they keep revoking per client only), so update every Hakeem API guard. A guard treats a
  malformed `revoked_jtis` or one with more than 10 000 entries as a failed fetch (last-known-good copy,
  else 503), never as "nothing revoked". A cached copy written by an older guard is still honoured.
- **Introspection:** a revoked jti is `{"active": false}` at once.
- **Limit:** at most `AUTH_REVOKED_JTI_MAX` (default 1000, max 5000) revoked tokens may be unexpired at the
  same time. Beyond it the revoke is **refused** with "revoke all tokens of the client instead"; an entry
  is never dropped to make room. Room frees up as revoked tokens expire (at most `AUTH_MAX_TTL`).

### Failures

Refused issuer requests are now also written to `audit_log` (best effort; the error-log line stays the
source for the SIEM): `token_denied` and `introspect_denied` with the reason `<OAuth error>:<detail>` and
the caller IP, and `rate_limited` at most once per limit and IP per window. Details of `token_denied`:
`invalid_client:unknown_client`, `invalid_client:wrong_secret`, `invalid_client:client_disabled`,
`invalid_client:missing_credentials`, `invalid_scope:scope_not_allowed`, `unsupported_grant_type`;
`introspect_denied` is `invalid_client:caller_auth_failed`. The HTTP answers are unchanged (a caller still
cannot tell an unknown client from a wrong secret). Also recorded: `admin_forbidden` (a signed-in viewer
tried an admin-only page or action; reason `ip=… METHOD /path`), `guard_events_denied` (a call to
`POST /guard/events` without a valid reporting token) and `guard_events_dropped` (denials a guard could
not deliver, see below). A client id is stored only if
it names a registered client, else `(unknown client)` (people paste secrets into the wrong field).
Secrets, tokens, headers and request bodies are never recorded. The page (admins and viewers) shows these
and the dashboard sign-in failures, with filters (event, client, reason, IP, dates), counts by reason and
the top IP addresses in the window.

### Admin users

Admins only (viewers get 403 and no menu entry). The list shows role, state, last sign-in and whether the
per-username sign-in limit currently locks the account. Actions (POST + CSRF, audited with the acting
admin): **create** (a generated 20-character password shown once on the reveal-once page, or one you set,
at least 12 characters), **change role**, **disable/enable**, **reset password** (generated, shown once),
**unlock**. Rules: you cannot change your own account here (use the console), and the last enabled admin
can be neither demoted nor disabled. A password reset, a disable **or a role change** ends the account's
open sessions at their next request. There is no *delete*: disable keeps the audit log readable.
`./yii admin/unlock <user>` does the same unlock from the console; it must share the dashboard's counter
store (Redis, or the same `AUTH_CACHE_DIR`).

**No e-mail password reset:** the dashboard is internal and sends no mail. An admin resets a password
here, or an operator runs `./yii admin/add <user>`.

### Access denied (API): optional deny reporting from the guards

The API guards (`ResourceGuard`, `ClientTokenFilter`) decide on their own and log every rejection to
their own log, as before. **Optionally** they can also send each denial to the issuer, which lists them
under *Access denied (API)* (admins and viewers; filters: client, reason, route prefix, IP, dates;
grouping by route, client and reason; linked from each client page). **It is off by default.**

What a guard sends per denial: time, reason code (`missing_token`, `token_expired`, `token_invalid`,
`verification_unavailable`, `revocation_unavailable`, `token_revoked`, `insufficient_scope`,
`guard_error`), route key (the framework route such as `orders/item/view`, never the URL), HTTP method,
the scope the route needed, source IP, API name/version, and **only when the caller's token verified**
its client id and jti. **Never** the token, header values, query strings, bodies or anything from them.

How it behaves (`AuthSign\Guard\DenyReporter`):
- it never changes the allow/deny decision and never throws;
- it buffers in memory and sends once per request, at the end (after `fastcgi_finish_request()` under
  PHP-FPM, so the caller already has the answer), with a 1-second timeout (max 5);
- at most 50 events per request (`maxBatch`, max 100) and 600 per minute per cache (`maxPerMinute`);
  after a failed send it stays silent for 60 s (`backoff`). Whatever does not fit is dropped and counted;
  the count goes with the next batch that gets through and is recorded as `guard_events_dropped`.

The issuer side, `POST /guard/events` (`api/` only; keep it on the internal network like
`/oauth/revocations`): `Authorization: Bearer <token>` from this issuer that is active (signature,
audience, expiry, revocation), of an **enabled** client holding the scope `authsign/guard/report`;
`Content-Type: application/json`; at most 64 KB and 100 events; `{"api", "api_version", "dropped",
"events": [{"at", "client_id", "reason", "route", "method", "required_scope", "ip", "jti"}]}`. Any other
key, a wrong type, a reason outside the list, a route with `?` or spaces, an event older than 24 h or in the
future rejects the **whole** batch (400). Answers: 202 `{"accepted": n}`, 400, 401, 403
(`insufficient_scope`), 413, 415, 429. Rows go to `guard_denials` (migration 008) and are deleted after
`AUTH_GUARD_EVENTS_RETENTION_DAYS` (default 90) by `./yii cleanup/tokens`.

To switch it on for an API:
1. In the dashboard, create a client for the reporting (e.g. `example-api-guard`) with the scope
   `authsign/guard/report` only.
2. In the API's Yii config, add an `AuthClient` component with that client's id and secret, and point the
   filter's `denyReporter` at it:

```php
'components' => [
    'authSignReporter' => [
        'class'        => \AuthSign\Yii\AuthClient::class,
        'tokenUrl'     => 'https://auth.example.internal/oauth/token',
        'clientId'     => getenv('AUTH_REPORTER_CLIENT_ID'),
        'clientSecret' => getenv('AUTH_REPORTER_CLIENT_SECRET'),
        'scope'        => 'authsign/guard/report',
    ],
],
// in the controller behaviours, next to the existing ClientTokenFilter options:
'denyReporter' => [
    'url'           => 'https://auth.example.internal/guard/events',
    'tokenProvider' => 'authSignReporter',
    'api'           => 'example-api',
    'apiVersion'    => 'v1',
    // 'maxBatch' => 50, 'maxPerMinute' => 600, 'timeout' => 1, 'backoff' => 60,
],
```

Outside Yii: `$guard->setDenyReporter(new DenyReporter($http, $url, $tokenProvider, $cache, [...]))`
and pass the caller IP as the 4th argument of `check()`. Remove `denyReporter` to switch it off again.

## Upgrading from a release that still had `public/`

`public/index.php`, `public/admin/` and `bin/authsign-admin` were removed.

1. Serve `api/web` (issuer; the HTTP contract is unchanged) and `backend/web` (dashboard) instead.
2. Manage dashboard accounts with `./yii admin/add <user> [--role=admin|viewer]`, `admin/role`,
   `admin/disable`, `admin/enable`, `admin/unlock`. For the file store (no database) set
   `AUTH_ADMIN_STORE=file AUTH_ADMIN_FILE=/path/to/store.json`.
3. **Rollback:** redeploy the previous tagged release. Migrations 004–008 only add columns with a
   default, indexes and new tables, so an older release keeps working on the same database.

---

<a id="arabic"></a>

<div dir="rtl">

## ما هذا

طبقة HTTP الخاصة بـ AuthSign مبنية من جديد على **Yii2 بتخطيط القالب المتقدم (advanced)**، لتكون بنفس
شكل مشاريع الفريق الأخرى (مثل hakeem-rbac). حلّت محل `public/index.php` (المُصدِر) و
`public/admin/index.php` (لوحة التحكم)، وقد حُذفا.

كل منطق الأمان (توقيع JWT، التحقق من العملاء، تحديد المعدل، الإلغاء، جلسات المشرفين، دورة حياة
المفاتيح) بقي في النواة `../../src` المستقلة عن أي إطار، **دون تغيير**. فقط التوجيه والجلسات و CSRF والواجهات
والإعدادات صارت Yii2. النواة ما زالت بلا أي اعتماديات وقت التشغيل.

| التطبيق | الغرض | الإتاحة |
|---|---|---|
| `api/` | المُصدِر: إصدار التوكنات، الفحص، JWKS، البيانات الوصفية، قائمة الإلغاء | **جذر الويب العام الوحيد**. أما `/oauth/revocations` فداخلي فقط |
| `backend/` | لوحة التحكم (العملاء، المفاتيح، السجل) بالعربية افتراضياً | **داخلي فقط** |
| `console/` | الترحيلات، أول مشرف، توليد المفاتيح، التنظيف | سطر الأوامر |
| `common/` | الإعدادات المشتركة ومكوّن `AuthSign` | — |

**لا يوجد تطبيق `frontend/`**: لا توجد صفحات للمستخدم النهائي؛ الأنظمة تأخذ التوكن من `api/`
والمشرفون يستخدمون `backend/`. تطبيق فارغ سيكون جذر ويب إضافياً يحتاج حماية بلا فائدة.

**عقد HTTP مطابق تماماً** للنسخة القديمة (المسارات، الأجسام، رموز الحالة، الترويسات)، ويثبت ذلك اختبار
العقد الذي يرسل 105 طلبات و5 حالات إعداد خاطئ إلى `api/` ويقارن الردود كاملة مع ملفات مرجعية
(golden fixtures) في `api/tests/contract/_data/` سُجّلت من النسخة القديمة قبل حذفها.

## التثبيت

```bash
cd Web_Code/AuthSign
composer install            # للإنتاج: composer install --no-dev --optimize-autoloader
./init --env=Development    # أو --env=Production
```

`composer install` ينشر أيضاً ملفات CSS الخاصة بـ Bootstrap 5.3.8 (`twbs/bootstrap`، رخصة MIT) إلى
`backend/web/vendor/bootstrap-5.3.8/` (مستثناة من git). اللوحة تستخدم CSS فقط: بلا CDN ولا npm ولا jQuery ولا
JavaScript من Bootstrap. الخطوط (Roboto وAlmarai وجزء من Material Symbols) مستضافة محلياً في `backend/web/fonts/`
مع رخصها.

الملفات المولّدة مستثناة من git ولا تحتوي أسراراً؛ كل القيم تُقرأ من متغيرات البيئة. جدول المتغيرات في
القسم الإنجليزي أعلاه؛ المتغيرات الجديدة معلَّمة بـ **New**، وأهمها `AUTH_SERVER_COOKIE_KEY`
(إلزامي، 32 حرفاً على الأقل) ومتغيرات `AUTH_REDIS_*`.

## قاعدة البيانات وأول مشرف

```bash
./yii migrate
ADMIN_PASSWORD='…' ./yii admin/add alice    # 12 حرفاً على الأقل؛ لحساب موجود يعيد كلمة المرور ويبقي الدور والحالة كما هي ما لم يُعطَ --role، وتنتهي جلساته الأخرى
./yii admin/role bob viewer                 # admin أو viewer (قراءة فقط)
./yii key/generate --out=/run/secrets/authsign-key.pem
./yii cleanup/rate-limits                   # عبر cron كل ساعة
./yii scope-catalog/import swagger.json     # دليل الصلاحيات لمنتقي الصلاحيات (انظر أدناه)
```

## حماية تسجيل الدخول

- كل محاولة تكلف عملية كلمة مرور كاملة واحدة، سواء كان الحساب موجوداً أو معطلاً أو كلمة المرور فارغة، فلا
  يكشف التوقيت أسماء الحسابات.
- حد لكل عنوان IP، وحد للمحاولات الفاشلة لكل اسم مستخدم من أي عنوان (`AUTH_ADMIN_USER_LOGIN_*`، الافتراضي 20
  كل 15 دقيقة؛ يُحسب الفشل فقط، والحظر لا يتجاوز نافذة واحدة).
- إعادة تعيين كلمة المرور أو التعطيل أو تغيير الدور ينهي الجلسات المفتوحة عند طلبها التالي.

## Redis

- عدادات تحديد المعدل مشتركة بين كل العُقد. إذا تعطل Redis تعود كل عقدة لعداداتها المحلية مؤقتاً
  (حد لكل عقدة، **ولا يُعطَّل الحد أبداً**)، ويستمر إصدار التوكنات.
- جلسات اللوحة في Redis؛ إذا تعطل ترفض اللوحة الطلبات (500) ثم تعود عند رجوعه.

## الاختبارات

`tests/run-docker.sh` يشغّل كل الاختبارات على PHP 7.4 و 8.4. اخترنا PHPUnit 9.6 بدل Codeception لأن
Codeception 5 يتطلب PHP 8، و Codeception 4 منتهي الدعم ويُظهر تحذيرات على PHP 8.4.

## تجربة Docker متعددة العُقد

`cd docker && ./demo.sh`: عقدتا api خلف موازن nginx، عقدتا backend على منفذ منفصل، MySQL و Redis،
ثم 27 فحصاً وإزالة كل شيء. هذه بيئة تقييم وليست نشراً إنتاجياً.

## النشر خلف موازن حمل

1. مجموعتان: الموازن العام → عُقد api فقط؛ اللوحة على شبكة داخلية فقط.
2. `/oauth/revocations` و `/guard/events` داخليان فقط (لخوادم الـ API). المُصدِر يقبل صيغاً أخرى للمسار
   (`/oauth/revocations/` و `/x/index.php/oauth/revocations`)، لذا اسمح في الموازن بالمسارات العامة
   **بالمطابقة التامة** فقط (`/oauth/token`، `/oauth/introspect`، `/.well-known/jwks.json`،
   `/.well-known/oauth-authorization-server`) وارفض ما عداها، واضبط `AUTH_INTERNAL_CIDRS`.
3. `AUTH_TRUSTED_PROXIES` = عناوين الموازن فقط، وليجعل الموازن `X-Forwarded-For` قيمة واحدة يضعها هو.
4. نفس مفتاح التوقيع على كل عُقد api، ونفس `AUTH_SERVER_COOKIE_KEY` على كل عُقد backend.
5. `./yii migrate` مرة واحدة **قبل** نشر الكود.
6. `AUTH_ADMIN_SECURE_COOKIE=1` و `./init --env=Production`.

## دليل الصلاحيات ومنتقي الصلاحيات

لم يعد نموذج التطبيق يتطلب كتابة الصلاحيات يدوياً. يستورد المسؤول مستند OpenAPI الخاص بالـ API المحمي مرة واحدة
(ومرة أخرى عند تغيّر الـ API)، فيعرض النموذج كل وحدة كبطاقة بأسلوب Swagger UI مع مفتاحي **قراءة** و**كتابة**
ونقاط الوصول فيها (الطريقة، المسار، الوصف، والصلاحية التي تحتاجها كل نقطة).

**الاستيراد** (يستبدل الدليل كاملاً، ولا يغيّر صلاحيات أي تطبيق):

- من اللوحة: *دليل الصلاحيات ← استيراد* (للمسؤول فقط، مع CSRF)، ارفع ملف `swagger.json` الخاص بالـ API. الحدود: `AUTH_SCOPE_CATALOG_MAX_BYTES` (3 ميجابايت)
  و`upload_max_filesize`/`post_max_size` في PHP (ارفعهما إذا تجاوز الملف 2 ميجابايت)، عمق JSON حتى 64،
  و5000 عملية، و500 وحدة.
- من سطر الأوامر: `./yii scope-catalog/import /path/to/swagger.json`، أو `./yii scope-catalog/import` مع
  `AUTH_SCOPE_CATALOG_URL` يضبطه فريق التشغيل (http/https، مهلة `AUTH_SCOPE_CATALOG_TIMEOUT`، دون تتبع
  التحويلات، وبنفس حد الحجم). الأمر `./yii scope-catalog/show` يعرض الوحدات.
- **لوحة التحكم لا تجلب أي رابط أبداً** (لا SSRF من الواجهة).

كل استيراد يعرض تقريراً (الوحدات، نقاط الوصول لكل إصدار، المسارات المتخطّاة أو الغريبة وسببها، الوحدات
الجديدة والمزالة، والتطبيقات التي لديها صلاحيات خارج الدليل الجديد) ويُسجَّل في سجل التدقيق
(`scope_catalog_imported`).

**كيف يتحول المسار إلى صلاحية:** الوحدة هي المقطع بعد `index.php/` (أو، دون `index.php`، أول مقطع بعد بادئة
إصدار اختيارية مثل `v1` و`v1_0_1` و`v2`) بأحرف صغيرة، وهي نفس الوحدة التي يراها `ScopeMapper` في الـ API.
GET/HEAD/OPTIONS تحتاج `module:read` وبقية الطرق `module:write`، و`module:write` تمنح `module:read` أيضاً.
مثال: `/v1/index.php/Orders/getPendingItems` (GET) تحتاج `orders:read`. الصلاحيات تبقى `module:read`/`module:write`
وليست روابط.

**صلاحيات نقاط الوصول (نقطة واحدة وليس الوحدة كاملة).** إضافة إلى `module:read` / `module:write` يمكن أن يحمل
التطبيق **صلاحية نقطة وصول**: وهي مفتاح مسار الحارس نفسه، مثل `orders/item/remove-item` (بصيغة Yii
`module/controller/action` بأحرف صغيرة، كما في تجاوزات المسارات). الصيغة: `^[a-z0-9_-]+(/[a-z0-9_-]+)+$` و190 حرفاً
كحد أقصى؛ فيها `/` ولا تحتوي `:` أبداً، فلا تتعارض مع صلاحيات الوحدات. **قاعدة الحارس** (`Scope::grantsRoute` في
`ResourceGuard`): يُسمح بالطلب إذا منح الرمز الصلاحية التي يتطلبها المسار (قاعدة الطريقة والتجاوزات والكتابة تشمل
القراءة — دون تغيير) **أو** احتوى الرمز صلاحية نقطة الوصول المساوية تماماً لمسار الطلب. مطابقة تامة فقط: `orders/item`
لا تمنح `orders/item/view`، ولا تمنح صلاحية النقطة أي مسار آخر في وحدتها، ولا يوجد حرف شامل. وتمنح ذلك الإجراء
**بكل طرق HTTP** التي تصل إليه (الحارس يعتمد على الإجراء لا على الطريقة). التوقيع والانتهاء والإلغاء تُفحص أولاً كما
كانت (الرفض عند الشك). عند الإصدار يُقلَّص المعامل `scope=` بالتقاطع التام كما في صلاحيات الوحدات. الحدود لكل
تطبيق: 200 صلاحية و**4096 حرفاً** للقائمة كاملة، حتى يتسع الرمز (نحو 6 كيلوبايت عند هذا الحد) في حد ترويسات
الطلب المعتاد 8 كيلوبايت. نقاط الوصول التي ليس لرابطها مسار حارس مربوط (لم تُستورد خريطة المسارات أو لا توجد قاعدة
مطابقة) لا يمكن اختيارها وحدها (تظهر باهتة): امنح صلاحية وحدتها، أو اكتب المسار يدوياً في *متقدم*.

**المنتقي** (إنشاء/تعديل تطبيق) قائمة صلاحيات وليس نسخة من Swagger: مربع بحث واحد (الوحدة، المسار، الوصف، مفتاح
المسار أو الطريقة؛ `/` ينقل إليه وEsc يمسحه؛ تمييز التطابقات، عدد النتائج، وفتح الوحدات التي فيها نتائج)، وأزرار تصفية
*الكل / المختار فقط / قراءة (GET) / كتابة (غير GET) / غير مربوط* مع اختيار الطريقة والإصدار. كل وحدة: مربع اختيار
ثلاثي الحالة (لا شيء / بعض / كل النقاط ممنوحة؛ تحديده يمنح `module:write` وإلغاؤه يزيل صلاحيات الوحدة ونقاطها)،
و"x من y نقطة وصول ممنوحة"، وعدد العمليات لكل طريقة، ومفتاحا القراءة/الكتابة. كل نقطة وصول: مربع اختيار لصلاحيتها،
شارة الطريقة، المسار، وصف بسطر واحد، مفتاح المسار والصلاحية المطلوبة؛ النقطة المشمولة بصلاحية وحدة مختارة تظهر محددة
ومعطّلة ("مشمولة بـ module:x")، واختيار صلاحية وحدة يزيل صلاحيات النقاط التي أصبحت مشمولة (مع إعلان في سطر الحالة).
الشريط الثابت يجمع الرقائق في الوحدات / نقاط الوصول، ويعرض "تغطي N نقطة وصول في M وحدة"، ويحذّر عند اختيار صلاحيات
كتابة، وفيه *مراجعة الاختيار* و*اختيار القراءة للكل* و*مسح الكل*. حقل *متقدم: صلاحية مخصصة* يقبل النوعين (بنفس قاعدة
الخادم). الصلاحيات خارج الدليل تبقى وتظهر برقاقة تحذير. دون JavaScript يعمل حقل الصلاحيات النصي كما كان. **الخادم هو
المرجع**: إحدى الصيغتين أعلاه، أحرف صغيرة، دون تكرار، و200 صلاحية و4096 حرفاً كحد أقصى.

صفحة *دليل الصلاحيات* (للمُطّلع والمسؤول) للتصفح فقط، وصفحة كل تطبيق تعرض *ما يستطيع هذا التطبيق الوصول
إليه*. نصوص الدليل مدخلات غير موثوقة: تُنظَّف عند الاستيراد، وتُهرَّب في كل صفحة، ولا تُكتب في
`js/scope-picker.js` إلا عبر `textContent`؛ سياسة CSP لم تتغير (لا سكربت داخلي).

التخزين: جدول `scope_catalog` (الترحيل `m261220_000006_create_scope_catalog`) أو، مع مخزن الملفات، `AUTH_SCOPE_CATALOG_FILE`.
المُصدِر والحارس لا يقرآنه أبداً.

### تجاوزات المسارات (عمليات GET التي تغيّر البيانات)

قد يحتوي API على إجراءات تغيّر البيانات وتُستدعى عبر **GET** (مثال مُختلَق: `GET Orders/removeItem`). حسب قاعدة الطريقة تحتاج
`module:read` فقط، فقد يستطيع تطبيق للقراءة فقط استدعاءها. **تجاوز المسار** يجعل الحارس يتطلب صلاحية أخرى (عادة
`module:write`) لمسار واحد.

**مفتاح التجاوز هو مسار الحارس وليس الرابط.** يمرّر `ClientTokenFilter` القيمة `$action->getUniqueId()` إلى
`ScopeMapper`، أي مسار Yii بصيغة `module/controller/action` بأحرف صغيرة. يربط API مبني على Yii2 الروابط بالمسارات بقواعد
urlManager في `<version>/modules/<Module>/config/main.php`، مثل
`'GET Orders/removeItem' => 'orders/item/remove-item'`، فالمفتاح هو `orders/item/remove-item`.
ملف OpenAPI فيه الروابط فقط، لذلك تحتاج اللوحة هذه القواعد:

```bash
./yii scope-catalog/routes /path/to/api   # يقرأ القواعد كنص فقط ولا ينفّذ ملفات الإعداد
```

القواعد التي فيها `<params>` أو أهداف غير صالحة تُتخطّى (ويذكر الأمر عددها). فروق معروفة: قد يختلف اسم الإجراء في
الرابط عن المسار (`Orders/saveShipment` → `orders/shipment/save-shipment`)، وقد تختلف وحدة المسار عن وحدة الرابط
(مثل `GET Customers/deleteCustomerLink` → `integration/customer/delete-customer-link`، فيعرض الدليل الصلاحية التي يتطلبها الحارس فعلاً)، ونفس المسار
يخدم عدة إصدارات، وقد يجيب إجراء واحد على GET وPOST معاً (التجاوز يطبَّق على كل الطرق). **حدود اليقين:** القواعد
المعرّفة خارج هذه الملفات (أو بأنماط `<params>`، أو وحدات داخل وحدات، أو معرّف وحدة مختلف) لا تُرى؛ نقاط الوصول دون
مسار مربوط لا يمكن قبولها كاقتراح حتى تُعرف قاعدتها (أضفها يدوياً). المرجع النهائي هو الحقل `route` في سجل الرفض
لدى الحارس (وضع report).

**في اللوحة: دليل الصلاحيات ← تجاوزات المسارات** (المُطّلع للقراءة فقط؛ التغيير للمسؤول مع CSRF وسجل تدقيق):

- *المقترحات*: عمليات GET يبدو اسمها كتابة (delete وupdate وsave وcancel وsend وsign …) ككلمة مستقلة، ولا تبدأ
  بفعل قراءة مثل get/list/find (فلا يُعلَّم `getSettings`). **لا يُطبَّق شيء
  تلقائياً**: اقبل واحداً أو عدة كـ *تتطلب الكتابة* (يحسب الخادم `module:write`)، أو علّمها *مُراجَع* (تبقى قاعدة
  الطريقة ويختفي التحذير ولا تُصدَّر).
- *التجاوزات*: القائمة والإزالة و*إضافة تجاوز يدوياً*.
- صفوف الدليل تعرض مسار الحارس (عند المرور على المسار)، وشارة **تجاوز**، وتحذير **⚠ GET قد يكتب**. المنتقي
  و"تغطي N نقطة وصول" و"ما يستطيع هذا التطبيق الوصول إليه" تستخدم الصلاحيات بعد التجاوز.
- *تصدير لحارس الـ API* مع زر **نسخ الإعدادات**: مصفوفة PHP لـ `scopeOverrides` وملف JSON للخاصية الجديدة
  `scopeOverridesFile`. نفس الناتج: `./yii scope-catalog/overrides --format=php|json`.

**لوحة التحكم لا تغيّر الـ API.** انشر الخريطة في كل تطبيق من الـ API يشغّل `ClientTokenFilter` عبر `scopeOverridesFile`. الملف
المفقود أو غير الصالح خطأ إعداد عند التشغيل. التطبيقات التي لديها `module:read` تفقد الوصول للمسار المُتجاوَز بعد
تحميل الخريطة: راجع سجل الرفض في وضع report أولاً. على المدى البعيد مكان هذه الإجراءات هو POST/DELETE.

التخزين: الجدولان `scope_overrides` و`scope_route_map` (الترحيلان `m261220_000007` و`m261220_000008`).

## لوحة المعلومات والرموز والإخفاقات والمستخدمون الإداريون

تفتح اللوحة على صفحة **لوحة المعلومات**، وقائمة التطبيقات صارت على `/clients`. القائمة العلوية: لوحة المعلومات،
التطبيقات، الرموز، الإخفاقات، دليل الصلاحيات، مفاتيح التوقيع، سجل التدقيق، المستخدمون الإداريون (للمسؤول فقط).
الإحصاءات تتطلب مخزن قاعدة البيانات والترحيل 007. الأوقات بالتوقيت العالمي (UTC).

- **لوحة المعلومات** (للمسؤول والمُطّلع): مفتاح للفترة (آخر 24 ساعة / 7 أيام / 30 يوماً، يبقى في الرابط `?range=`).
  بطاقات للرموز المُصدَرة، والطلبات المرفوضة، و**المحاولات دون صلاحية** (المُصدِر واللوحة)، و**طلبات API المرفوضة**
  (من الحُرّاس)، ولكلٍّ منها التغيّر مقارنة بالفترة السابقة بنفس الطول («ارتفاع 25% مقارنة بالأيام السبعة السابقة»،
  نصاً وليس باللون فقط)؛ ثم التطبيقات والإلغاءات ومفتاح التوقيع النشط وعمره (تحذير بعد `AUTH_KEY_ROTATION_DAYS`)
  والمستخدمون الإداريون ودليل الصلاحيات. رسم المُصدَر مقابل المرفوض لكل ساعة (24 ساعة) أو لكل يوم. لوحة
  **محاولات دون صلاحية** حسب النوع (بيانات اعتماد خاطئة أو غير معروفة، صلاحية غير مسموحة، فحص دون اعتماد صالح،
  إخفاق أو حظر تسجيل الدخول للوحة، إجراء في اللوحة دون صلاحية، تقارير حُرّاس دون رمز صالح، طلبات API رفضها
  الحُرّاس)، و**أكثر عناوين IP والتطبيقات محاولةً**، وكل سطر رابط للقائمة المصفّاة. الرسوم SVG تُرسم على الخادم (بلا
  سكربت أو مكتبات) مع وصف نصي وزر «عرض كجدول»، ومعكوسة في العربية. كل استعلام محدود بنافذة زمنية على فهرس.
- **الصفحات** (الرموز، الإخفاقات، سجل التدقيق، الوصول المرفوض): أرقام الصفحات والسابق/التالي و25/50/100 صفاً لكل
  صفحة، وكل التصفيات تبقى في الرابط. العدّ يتوقف عند 10000 («+10,000») ولا يتعمق التنقل أكثر من ذلك، فتبقى
  الصفحة العميقة بسرعة الأولى حتى مع ملايين الصفوف؛ ضيّق التصفية أو التواريخ للوصول إلى الأقدم.
- **سجل التدقيق**: كل صفوف `audit_log` الأحدث أولاً، مع تصفية حسب الحدث والتطبيق وIP والنص والتاريخ (30 يوماً
  افتراضياً، 92 كحد أقصى).
- **الرموز**: كل رمز يُصدره المُصدِر يُسجَّل في `issued_tokens` (المعرّف jti، التطبيق، الصلاحيات، الإصدار والانتهاء،
  عنوان IP). **الرمز نفسه أو أي hash له لا يُخزَّن أبداً.** تصفية (التطبيق، الحالة، التاريخ حتى 92 يوماً، الصلاحية،
  بداية jti) وفرز وصفحات، و**تصدير CSV** للمسؤول (يُسجَّل في التدقيق، ومحمي من حقن الصيغ). لا يوجد حذف من الواجهة؛
  `./yii cleanup/tokens` يحذف ما انتهى قبل `AUTH_TOKEN_RETENTION_DAYS` يوماً (الافتراضي 30).
  **التسجيل يفشل مغلقاً:** إذا تعذّرت كتابة السطر يرد المُصدِر بـ 500 ولا يُسلَّم أي رمز.
- **إلغاء رمز واحد**: من صفحة الرمز (للمسؤول، POST مع CSRF، السبب إلزامي ويُسجَّل `token_revoked`). وثيقة
  `/oauth/revocations` يُضاف إليها الحقل `revoked_jtis` بصيغة `{"jti": exp}` للرموز الملغاة التي لم تنتهِ بعد، والحقل
  `revocations` لم يتغير. الحراس المبنيون من هذه النسخة يرفضون الرمز خلال 60 ثانية كحد أقصى، و**الحراس الأقدم
  يتجاهلون الحقل** (يبقى عندهم الإلغاء لكل تطبيق فقط) فحدّث حراس Hakeem API. الفحص (introspection) يُرجع
  `active: false` فوراً. الحد `AUTH_REVOKED_JTI_MAX` (الافتراضي 1000، والأقصى 5000): بعده **يُرفض** الإلغاء مع رسالة
  «ألغِ جميع رموز التطبيق بدلاً من ذلك»، ولا يُحذف أي إدخال لإفساح المجال. القائمة المشوّهة أو التي تتجاوز 10000
  إدخال تُعامَل كفشل في الجلب (النسخة الأخيرة السليمة، وإلا 503).
- **الإخفاقات** (للمسؤول والمُطّلع): الطلبات المرفوضة لدى المُصدِر تُكتب الآن في `audit_log` (`token_denied`،
  `introspect_denied` بالسبب `<رمز الخطأ>:<التفصيل>` مثل `invalid_client:wrong_secret` و`invalid_client:unknown_client`
  و`invalid_client:client_disabled` و`invalid_scope:scope_not_allowed`، مع عنوان IP؛ ورد HTTP لم يتغير)، و`admin_forbidden`
  (مُطّلع حاول صفحة أو إجراءً للمسؤول فقط)، و`guard_events_denied` (استدعاء `POST /guard/events` دون رمز إبلاغ صالح)، و`rate_limited` مرة واحدة لكل حد وعنوان في النافذة) إضافة إلى إخفاقات
  تسجيل الدخول للوحة. يُخزَّن معرّف التطبيق فقط إن كان مسجَّلاً، وإلا `(unknown client)`. لا تُسجَّل أسرار أو رموز أو
  ترويسات. تصفية حسب الحدث والتطبيق والسبب وIP والتاريخ، مع العدد حسب السبب وأكثر العناوين.
- **المستخدمون الإداريون** (للمسؤول فقط؛ المُطّلع يحصل على 403): القائمة مع الدور والحالة وآخر تسجيل دخول والقفل.
  إنشاء (كلمة مرور مولّدة تُعرض مرة واحدة، أو يحددها المسؤول بـ 12 حرفاً على الأقل)، تغيير الدور، تعطيل/تفعيل،
  إعادة تعيين كلمة المرور، فك القفل. لا يمكنك تغيير حسابك من هنا، ولا يمكن خفض أو تعطيل آخر مسؤول مفعّل. إعادة
  التعيين أو التعطيل **أو تغيير الدور** ينهي جلسات الحساب. كل ذلك POST مع CSRF ومُسجَّل. لا يوجد حذف (التعطيل يحفظ
  سجل التدقيق). `./yii admin/unlock <user>` يفك القفل من سطر الأوامر (يجب أن يشارك اللوحة نفس مخزن العدادات).
- **لا توجد إعادة تعيين عبر البريد الإلكتروني**: اللوحة داخلية ولا ترسل بريداً؛ يعيد المسؤول التعيين هنا، أو المشغّل
  عبر `./yii admin/add <user>`.

- **الوصول المرفوض (API) — إبلاغ اختياري من الحُرّاس**: الحُرّاس يقررون وحدهم ويسجّلون كل رفض في سجلهم كما كان.
  **اختيارياً (مُعطَّل افتراضياً)** يمكنهم إرسال كل رفض إلى المُصدِر ليظهر في صفحة «وصول مرفوض (API)» مع التصفية
  (التطبيق، السبب، بداية المسار، IP، التاريخ) والتجميع حسب المسار والتطبيق والسبب، ورابط من صفحة كل تطبيق.
  يُرسَل فقط: الوقت، رمز السبب، مفتاح المسار (مثل `orders/item/view` وليس الرابط)، الطريقة، الصلاحية المطلوبة، IP
  المصدر، اسم/إصدار الـ API، ومعرّف التطبيق وjti **فقط إذا كان رمز المتصل صالحاً**. **لا يُرسَل أبداً** الرمز أو قيم
  الترويسات أو الاستعلام أو المحتوى. `DenyReporter` لا يغيّر قرار السماح/الرفض ولا يرمي استثناءً، ويرسل دفعة واحدة في
  نهاية الطلب (بعد `fastcgi_finish_request()`) بمهلة ثانية واحدة، بحد 50 حدثاً للطلب و600 في الدقيقة، ويصمت 60 ثانية
  بعد أي فشل؛ ما زاد يُسقَط ويُعَدّ ويُسجَّل لاحقاً كـ `guard_events_dropped`.
  نقطة المُصدِر `POST /guard/events` (في `api/` فقط، على الشبكة الداخلية): رمز Bearer نشط لتطبيق **مفعّل** يملك
  الصلاحية `authsign/guard/report`، و64 كيلوبايت و100 حدث كحد أقصى، وأي حقل غير معروف أو قيمة خاطئة ترفض الدفعة
  كاملة (400). الصفوف في `guard_denials` (الترحيل 008) وتُحذف بعد `AUTH_GUARD_EVENTS_RETENTION_DAYS` (90).
  للتفعيل: أنشئ تطبيقاً للإبلاغ بالصلاحية `authsign/guard/report` فقط، وأضف في إعداد الـ API مكوّن `AuthClient` له،
  ثم الخيار `denyReporter` في `ClientTokenFilter` (المثال الكامل في القسم الإنجليزي أعلاه). احذف الخيار لإيقافه.

متغيرات جديدة: `AUTH_REVOKED_JTI_MAX` (1000)، `AUTH_TOKEN_RETENTION_DAYS` (30)، `AUTH_KEY_ROTATION_DAYS` (90)،
`AUTH_GUARD_EVENTS_RETENTION_DAYS` (90)، `AUTH_GUARD_EVENTS_RL` (120).
مهمة cron جديدة: `./yii cleanup/tokens` يومياً على عقدة واحدة (تحذف أيضاً سجلات الحُرّاس القديمة).

## الترقية من إصدار فيه `public/`

حُذفت `public/index.php` و`public/admin/` و`bin/authsign-admin`. انشر `api/web` (المُصدِر، العقد نفسه) و`backend/web`
(اللوحة) بدلاً منها، وأدِر حسابات اللوحة بـ `./yii admin/add <user> [--role=admin|viewer]` و`admin/role`
و`admin/disable` و`admin/enable` و`admin/unlock` (لمخزن الملف: `AUTH_ADMIN_STORE=file AUTH_ADMIN_FILE=...`).
**للتراجع:** أعد نشر الإصدار المُوسَم السابق؛ الترحيلات 004–008 تضيف أعمدة بقيم افتراضية وفهارس وجداول جديدة
فقط، فالإصدار الأقدم يبقى يعمل على نفس قاعدة البيانات.

</div>
