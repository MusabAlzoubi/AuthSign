# AuthSign — Auth server

## Table of contents

1. [Introduction](#introduction)
2. [High Level Design](#high-level-design)
   - [Token signing algorithm (ES256)](#token-signing-algorithm-es256)
   - [What is the token made of?](#what-is-the-token-made-of)
   - [How is it generated and checked?](#how-is-it-generated-and-checked)
   - [Client scope](#client-scope)
   - [Revocation](#revocation)
3. [Installation](#installation)
   - [Pre-Requisite](#pre-requisite)
   - [Installation steps](#installation-steps)
   - [Required action](#required-action)
   - [Cron jobs](#cron-jobs)
   - [Security Services](#security-services)
4. [Admin Panel Notes](#admin-panel-notes)
5. [Rest API](#rest-api)
6. [The package (guard and client)](#the-package-guard-and-client)
7. [Integration (Hakeem API and portals)](#integration-hakeem-api-and-portals)
8. [Repository layout](#repository-layout)
9. [Testing](#testing)
10. [Releases](#releases)
11. [References](#references)

---

## Introduction

AuthSign is an **OAuth 2.0 (Client Credentials Grant)** layer over Hakeem API. It protects the API's
resources from unauthorized access and manages each project's access scope.

It has two parts:

| Part | Where | What it does |
|---|---|---|
| **Service** (issuer + admin panel) | `Web_Code/AuthSign/` (Yii2, runs on its own servers) | Issues signed access tokens, publishes the public keys and the revocation list, and hosts the admin panel. The only holder of the private signing key. |
| **Package** `musab/authsign` (guard + client) | `src/` (installed with Composer into Hakeem API and the calling apps) | The **guard** checks every API request locally (signature, expiry, revocation, scope) with no network call; the **client** gets and renews the app's token. Holds no secret. |

AuthSign authenticates the **application**. The user's permissions stay with RBAC inside Hakeem API; a
request is accepted only when both the application's scope and the user's role allow it.

## High Level Design

The Client Credentials grant is used by an application to get an access token outside the context of
a user, to call the API on behalf of itself.

```
 App (+ client)                AuthSign service              Hakeem API (+ guard)
      │  1. client_id + secret        │                               │
      │ ─────────────────────────────►│                               │
      │                               │ 2. checks secret, client      │
      │                               │    enabled, rate limits       │
      │  3. signed access token       │                               │
      │ ◄─────────────────────────────│                               │
      │  4. request + X-Client-Token: Bearer <token>                  │
      │ ─────────────────────────────────────────────────────────────►│
      │                               │                               │ 5. guard verifies locally:
      │                               │   (background, every ≤60 s:   │    signature, iss, aud, exp,
      │                               │    public keys + revocations) │    revocation, scope
      │                               │ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─►│
      │  6. response (or 401 / 403)                                   │
      │ ◄─────────────────────────────────────────────────────────────│
```

1. The application authenticates with the AuthSign service using its **client id and secret**.
2. The service checks the secret (stored as a hash only), that the client is enabled and not revoked, and the rate limits.
3. The service responds with an **access token** valid for 10 minutes by default. The client caches it and renews it before it expires.
4. The application calls Hakeem API with the token in the `X-Client-Token: Bearer …` header.
5. The **guard** inside Hakeem API verifies the token **locally** and checks that the client holds the scope the requested route needs. It never calls the service on the request path.
6. The API responds with the requested data, or `401` (missing, invalid, expired or revoked token) or `403` (scope not granted).

If the service is down, Hakeem API keeps working with the tokens already issued. If the guard has no
saved copy of the public keys, it answers `503`; it never lets an unchecked request through.

### Token signing algorithm (ES256)

Tokens are JWTs (RFC 7519) in the access-token profile of RFC 9068 (`typ: at+jwt`), signed with
**ES256** (ECDSA on the P-256 curve with SHA-256). The service signs with a **private key** that never
leaves it; guards hold only the **public key** (published as a JWKS at `/.well-known/jwks.json`),
which can verify a signature but cannot create one. The verifier pins the algorithm to ES256 and never
reads `alg` from the token, so `none` / `HS256` / `RS256` forgeries are rejected. No external JWT
library is used: signing and verification are built on PHP's `openssl`.

### What is the token made of?

```
header . payload . signature        (each part base64url)

header:  { "alg": "ES256", "typ": "at+jwt", "kid": "<signing key id>" }
payload: { "iss": "https://auth.example.internal",   issuer (the AuthSign service)
           "aud": "hakeem-api",                        audience (who must accept it)
           "sub": "orders-app", "client_id": "orders-app",
           "scope": "orders:read stock/item/view",     what the client may call
           "iat": 1766232000, "nbf": 1766232000,       issued at / not before
           "exp": 1766232600,                          expires (10 min later)
           "jti": "<random id>" }                      unique token id (for revocation)
```

### How is it generated and checked?

- **Generated** by the service on `POST /oauth/token`: the requested scope is reduced to what the
  client is allowed, the claims above are signed with the active key, and the token id is recorded
  (`issued_tokens`). If the record cannot be written, **no token is issued**. The token itself is
  never stored.
- **Checked** by the guard on every request: signature with a known key, `iss`, `aud`, `exp`/`nbf`
  (30 s leeway), `typ`, revocation (client and token id), then the scope for the route.

### Client scope

Each client (one per application) is given a list of scopes in the admin panel. The guard works out
the scope a request needs from the **actual route** executed in the API (the Yii route
`module/controller/action`), never from a header the caller sends.

| Scope | Grants |
|---|---|
| `orders:read` | every read (GET/HEAD/OPTIONS) route of the `orders` module |
| `orders:write` | every route of the module, read and write (write includes read) |
| `orders/item/view` | **one endpoint only**: that route, and nothing else in the module |

- A client with **no scope can call nothing** (deny by default).
- **Route overrides** make a specific route require another scope, e.g. a `GET` action that changes
  data can be made to require `:write`. They are managed in the admin panel and exported to the guard.
- Scopes are picked in the admin panel from a **scope catalog** imported from the API's Swagger/OpenAPI
  file, with search, filters and a checkbox per module and per endpoint.

### Revocation

- **Whole client:** disabling or revoking a client invalidates all its tokens.
- **One token:** revoke a single token (by its id) from the Tokens page, with a reason.
- Guards refresh the revocation list in the background; a revocation reaches every guard within
  **60 seconds**. Introspection (`POST /oauth/introspect`, RFC 7662) reflects it immediately.

## Installation

### Pre-Requisite

The following software is required:

- Must be installed on **internal EHS servers only**; the admin panel must never be reachable from the internet.
- PHP **7.4 or 8.x** with `openssl`, `json`, `pdo_mysql`, `mbstring` (tested on 7.4.33 and 8.4.29).
- Composer **2**.
- MySQL **5.7+ / 8** (or MariaDB).
- Redis (required when more than one server runs the service; shared rate limits and admin sessions).
- Yii **2.0.55 or later** (CVE-2026-39850); the lock file pins 2.0.56.

### Installation steps

Under `/var/www/html/` do the following.

**1. Get the code and install dependencies**

```bash
cd /var/www/html/authsign/Web_Code/AuthSign
composer install --no-dev --optimize-autoloader     # development: composer install
```

Composer also publishes the dashboard's Bootstrap CSS to `backend/web/vendor/` (git-ignored).

**2. Initialise the application**

```text
$ ./init
Yii Application Initialization Tool v1.0

Which environment do you want the application to be initialized in?

  [0] Development
  [1] Production

  Your choice [0-1, or "q" to quit] 1

  Initialize the application under 'Production' environment? [yes|no] yes

  Start initialization ...

   generate api/config/main-local.php
   generate api/config/params-local.php
   generate api/web/index.php
   generate backend/config/main-local.php
   generate backend/config/params-local.php
   generate backend/web/index.php
   generate common/config/main-local.php
   ...
   generate yii

  ... initialization completed.
```

Non-interactive: `./init --env=Production --overwrite=All`. The generated files are git-ignored and
contain **no secrets**: every value is read from environment variables (step 4). `init` does not
`chmod 0777` anything; the app creates its runtime folders with mode `0700` and refuses
group/world-writable state folders.

**3. Create the database**

```sql
CREATE DATABASE authsign DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'authsign'@'localhost' IDENTIFIED BY '<strong password>';
GRANT ALL PRIVILEGES ON authsign.* TO 'authsign'@'localhost';
```

**4. Configure the environment**

All configuration is in `AUTH_*` environment variables. Choose one way:

- **`.env` file** (simplest): `cp .env.example .env`, edit it, then `chmod 600 .env` (owner = the
  service user). `.env` is git-ignored; `.env.example` lists every variable with a comment.
- **Real environment variables** (web server / PHP-FPM pool, systemd or Docker). They always win over
  `.env`, so production can set them and keep no file at all.

The private signing key is always a file (`AUTH_SIGNING_KEY_FILE`), never a value in `.env`. One-shot
passwords (`ADMIN_PASSWORD`, `SEED_*_PASSWORD`) are read from the real environment only.

```bash
AUTH_DB_DSN='mysql:host=127.0.0.1;dbname=authsign'
AUTH_DB_USER='authsign'
AUTH_DB_PASSWORD='<from the secret store>'
AUTH_ISSUER_URL='https://auth.example.internal'   # becomes the token "iss"
AUTH_AUDIENCE='hakeem-api'                        # becomes the token "aud"
AUTH_SIGNING_KEY_FILE='/etc/authsign/keys/signing.pem'
AUTH_SIGNING_KID='<kid printed by key/generate>'
AUTH_SERVER_COOKIE_KEY='<32+ random characters>'  # admin panel cookie key
AUTH_REDIS_HOST='10.0.0.20'                       # when more than one server
AUTH_TRUSTED_PROXIES='10.0.0.5'                   # the load balancer, if any
```

The full list (rate limits, lifetimes, retention, Redis, admin sign-in limits) is in
[Web_Code/AuthSign/README.md](Web_Code/AuthSign/README.md#configuration-environment-variables).

**5. Run the migrations**

```text
$ ./yii migrate
Yii Migration Tool (based on Yii v2.0.56)

Creating migration history table "authsign_migration"...Done.
Total 10 new migrations to be applied:
	m261220_000001_create_clients
	m261220_000002_create_client_secrets
	m261220_000003_create_signing_keys
	m261220_000004_create_audit_log
	m261220_000005_create_admin_users
	m261220_000006_create_scope_catalog
	m261220_000007_create_scope_overrides
	m261220_000008_create_scope_route_map
	m261220_000009_create_issued_tokens
	m261220_000010_create_guard_denials

Apply the above migrations? (yes|no) [no]:yes
...
10 migrations were applied.

Migrated up successfully.
```

The schema is defined once, in `Web_Code/AuthSign/console/migrations`: one migration per table (`m261220_000001…000010`), each in its final form.
Rolling back is refused.

**6. Seed the first accounts (first installation only)**

```text
$ ./yii seeder/admins
'admin' created (role: admin), password: <shown once>
'viewer' created (role: viewer), password: <shown once>
Shown once and not stored anywhere else: hand it over securely and change it (./yii admin/add <user>).
```

- Creates one **admin** (full rights) and one **viewer** (read only). Other names:
  `./yii seeder/admins --admin=<name> --viewer=<name>`.
- Passwords come from `SEED_ADMIN_PASSWORD` / `SEED_VIEWER_PASSWORD` (at least 12 characters), or are
  generated and printed **once** on the terminal. There are **no default passwords**.
- Safe to run again: existing accounts are left unchanged (nothing is truncated or reset).
- More accounts later: `ADMIN_PASSWORD='…' ./yii admin/add <user> --role=admin|viewer`.

**7. Generate the signing key**

```bash
sudo install -d -m 0700 -o www-data -g www-data /etc/authsign/keys
sudo -u www-data ./yii key/generate --out=/etc/authsign/keys/signing.pem   # prints the kid
sudo chmod 0400 /etc/authsign/keys/signing.pem
```

Put the path in `AUTH_SIGNING_KEY_FILE` and the printed kid in `AUTH_SIGNING_KID` on **every** issuer
node, reload PHP-FPM, then press **Activate** for that key on the admin panel's *Signing keys* page.
The private key is ES256 (EC P-256); there is no separate public-key file to manage: the service
publishes the public key in its JWKS.

**8. Web server**

| Virtual host | Document root | Reachable from |
|---|---|---|
| Issuer, e.g. `auth.example.internal` | `Web_Code/AuthSign/api/web` | the applications and Hakeem API servers (HTTPS) |
| Admin panel, e.g. `auth-admin.example.internal` | `Web_Code/AuthSign/backend/web` | the internal admin network only |

Block `/oauth/revocations` and `/guard/events` from outside the internal network. Never point a
document root at `Web_Code/AuthSign/` or the repository root.

**9. Import the scope catalog** (so scopes can be picked in the admin panel)

```bash
./yii scope-catalog/import /path/to/swagger.json   # or set AUTH_SCOPE_CATALOG_URL and omit the path
./yii scope-catalog/routes /path/to/api            # link catalog URLs to the API's routes (single-endpoint scopes)
```

The import can also be done from the admin panel (*Scope catalog → Import*).

### Required action

Changes other teams apply **after** this installation, and **only after the team has approved the
integration**:

1. **Hakeem API (developer team):** `composer require musab/authsign`, then add the guard to the base
   controller's `behaviors()` in **report** mode first (logs what it would refuse, blocks nothing):

   ```php
   'clientAuth' => [
       'class'              => \AuthSign\Yii\ClientTokenFilter::class,
       'mode'               => 'report',          // off | report | enforce
       'issuer'             => 'https://auth.example.internal',
       'audience'           => 'hakeem-api',
       'jwksUrl'            => 'https://auth.example.internal/.well-known/jwks.json',
       'revocationsUrl'     => 'https://auth.example.internal/oauth/revocations',
       'header'             => 'X-Client-Token',  // request header that carries "Bearer <token>"
       'legacyHeaders'      => [],                // old header names accepted during migration only
       'scopeOverridesFile' => '@common/config/scope-overrides.json', // exported from the admin panel
       'public'             => ['site/*'],        // routes that need no token
       'cache'              => 'cache',
   ],
   ```

   Move to `enforce` one module at a time, once the report log shows no unexpected refusals.
2. **Each calling application:** register a client in the admin panel, keep its secret in the app's
   environment (never in Git, never in an APK/IPA/JS bundle), and add `AuthSign\Yii\AuthClient`; it sends
   `X-Client-Token: Bearer …` on every call. Example: [examples/yii-consumer-config.php](examples/yii-consumer-config.php).
3. **Integration / infrastructure team:** DNS and TLS for the two hosts, load balancer pool, firewall
   rules from step 8, and the cron jobs below.

### Cron jobs

Run inside `/var/www/html/authsign/Web_Code/AuthSign`, on **one** node only:

```bash
# daily: delete issued-token rows that expired more than AUTH_TOKEN_RETENTION_DAYS ago (30),
#        and guard-reported denials older than AUTH_GUARD_EVENTS_RETENTION_DAYS (90)
./yii cleanup/tokens            # or: ./yii cleanup/tokens --days=30

# hourly: delete expired rate-limit counter files (file fallback when Redis is not used)
./yii cleanup/rate-limits
```

### Security Services

Built in; nothing to install:

- **Fail closed:** any doubt (no keys, broken revocation list, unexpected error) refuses the request.
- **No secret at rest in clear:** client secrets and admin passwords are stored as hashes; a secret
  is shown once; tokens are never stored (only their id); logs never contain secrets, tokens or headers.
- **Rate limits** per IP, per client and for failed authentications, shared through Redis.
- **Admin panel:** CSRF on every change, roles (admin / viewer), sign-in lockout per IP and per user,
  equal response time for unknown users, idle (15 min) and absolute (8 h) session timeouts, a strict
  Content-Security-Policy (no inline script, no CDN), and an audit log of every action.
- **Optional deny reporting:** guards can send refused requests (never the token or body) to the
  service, shown on *Access denied (API)*. Off by default.

## Admin Panel Notes

Log in to the admin panel to manage clients, scopes and keys:

- URL: `https://auth-admin.example.internal/login` (Docker trial: `http://127.0.0.1:8081/login`).
- Accounts: the ones created by `./yii seeder/admins` (step 6). **Passwords are never written in
  this file or any document.**
- Roles: **admin** changes things; **viewer** only reads.
- Language: Arabic (RTL) and English; theme: system / light / dark (the choice is kept in the browser).
- Interface: Bootstrap 5.3.8 with Hakeem colours and self-hosted Roboto / Almarai fonts; no CDN, so the
  strict CSP stays on. Charts show a tooltip on hover and on keyboard focus (arrow keys) and always have
  a "Show as table" view; tables become cards on phones.

| Page | Use |
|---|---|
| Dashboard | Activity figures with trends (24 h / 7 d / 30 d), tokens issued vs denied with the denial rate, unauthorized attempts, system health (clients, revocations, signing-key age, admins, scope catalog), top clients, reasons, IPs, latest failures and admin actions |
| Clients | Create, edit, enable/disable, revoke all tokens, rotate the secret (shown once), pick scopes |
| Tokens | Every issued token by id; filters, CSV export, revoke one token |
| Failures | Refused token requests with a reason, grouped by reason and IP |
| Access denied (API) | Requests refused by the guards (when deny reporting is on) |
| Audit log | Every event and admin action, paginated, with filters |
| Scope catalog | Import the API's OpenAPI file; route overrides; export the guard's override file |
| Signing keys | Generate, activate, retire, delete; a four-step rotation chart shows how many keys are in each state and which step is waiting |
| Admin users | Add, change role, disable, reset password, unlock (admin only) |

Console equivalents: `./yii admin/add|role|disable|enable|unlock`, `./yii key/generate|list`,
`./yii scope-catalog/import|routes|show|overrides`.

## Rest API

| Method and path | Purpose | Auth |
|---|---|---|
| `POST /oauth/token` | Get an access token (`grant_type=client_credentials`, optional `scope`) | client id + secret (HTTP Basic or form) |
| `GET /.well-known/jwks.json` | Public signing keys | none |
| `GET /.well-known/oauth-authorization-server` | Server metadata (RFC 8414) | none |
| `GET /oauth/revocations` | Revocation list for the guards | internal network only |
| `POST /oauth/introspect` | Live state of a token (RFC 7662) | client id + secret |
| `POST /guard/events` | Deny reports from guards (optional) | token with scope `authsign/guard/report` |

```bash
curl -s -u 'orders-app:<secret>' -d grant_type=client_credentials -d scope='orders:read' \
     https://auth.example.internal/oauth/token
# {"access_token":"eyJ…","token_type":"Bearer","expires_in":600,"scope":"orders:read"}

curl -s https://hakeem-api.example.internal/v1/... -H 'X-Client-Token: Bearer eyJ…'
```

Errors follow RFC 6749: `400 invalid_request`, `401 invalid_client`, `400 invalid_scope`,
`429` (with `Retry-After`). The full HTTP contract is pinned by the contract test in
`Web_Code/AuthSign/api/tests/contract/`.

## The package (guard and client)

```json
"repositories": [{ "type": "vcs", "url": "<AuthSign repository URL>" }],
"require": { "musab/authsign": "^1.0" }
```

PHP 7.4+ with `ext-openssl` and `ext-json`, **no other runtime dependency**. A Composer install gets
only `src/`, `autoload.php`, `composer.json`, `LICENSE` and this README
(`.gitattributes` export-ignore). Yii integration: `AuthSign\Yii\ClientTokenFilter` (guard) and
`AuthSign\Yii\AuthClient` (client); examples in `examples/yii-*-config.php`.

```php
use AuthSign\Jwt\{KeyPair, Jwks, TokenBuilder, TokenVerifier};

// Issuer side: sign a 10-minute access token for a client.
$key   = KeyPair::generate('key-2026-12');
$token = (new TokenBuilder($key))->issue('https://auth.example.internal', 'hakeem-api',
             'orders-app', 'orders:read', 600);
$jwks  = (new Jwks([$key]))->toJson();               // served at /.well-known/jwks.json

// Guard side: verify locally against the JWKS.
$verifier = new TokenVerifier(Jwks::fromJson($jwks), 'https://auth.example.internal', 'hakeem-api');
$claims   = $verifier->verify($token);               // throws on anything unexpected
$claims->scope()->grants('orders:read');
```

Try it without Composer: `php examples/demo.php` (issue, publish, verify) and
`php examples/pilot/pilot.php` (key, client, token, revoke, audit).

## Integration (Hakeem API and portals)

Both sides install the package (see above) and read their values from the environment.

**Protected API (e.g. Hakeem API): the guard.** Attach `ClientTokenFilter` as a behaviour of the base
controller. It verifies the token locally (JWKS), checks the scope for the route and HTTP method, and
polls the revocation list (≤ 60 s). Roll out with `mode` = `report` (log only), read the deny log, then
switch to `enforce`. Full example: `examples/yii-hakeemapi-config.php`.

```php
'clientAuth' => [
    'class'          => \AuthSign\Yii\ClientTokenFilter::class,
    'issuer'         => getenv('AUTH_ISSUER_URL'),
    'audience'       => getenv('AUTH_AUDIENCE'),
    'jwksUrl'        => getenv('AUTH_ISSUER_URL') . '/.well-known/jwks.json',
    'revocationsUrl' => getenv('AUTH_ISSUER_URL') . '/oauth/revocations',
    'public'         => ['site/*'],                       // routes that need no token
    'scopeOverridesFile' => '@common/config/scope-overrides.json', // exported from the dashboard
    'cache'          => 'cache',
    'mode'           => getenv('AUTH_MODE') ?: 'report',  // off | report | enforce
],
```

**Calling application (portal, mobile backend, service): the client.** Register it in the dashboard,
then configure `AuthClient`. It fetches a token with client_credentials, caches it until shortly before
expiry, refreshes once for all workers, and retries once on `invalid_token`. The secret stays on the
server; never put it in a mobile app or a JavaScript bundle. Full example: `examples/yii-consumer-config.php`.

```php
'authSign' => [
    'class'        => \AuthSign\Yii\AuthClient::class,
    'tokenUrl'     => getenv('AUTH_TOKEN_URL'),
    'clientId'     => getenv('AUTH_CLIENT_ID'),
    'clientSecret' => getenv('AUTH_CLIENT_SECRET'),
    'scope'        => 'orders:read',
    'cache'        => 'cache',
    'mutex'        => 'mutex',
],
// usage: $headers['Authorization'] = 'Bearer ' . Yii::$app->authSign->token();
```

The token proves **which application** is calling. Which **user** may do what stays with the user
session and RBAC: a request is allowed only when the application scope and the user's role both allow it.

## Repository layout

```
authsign/
├── src/                     package: Jwt, Guard, Client, Issuer, Scope, Admin, Yii
├── tests/                   package tests: php tests/run.php
├── examples/                demo, pilot, Yii config examples
├── docs/                    DESIGN.md, TODO.md, UPGRADE.md
├── CHANGELOG.md
└── Web_Code/AuthSign/       service (Yii2 advanced)
    ├── api/                 issuer endpoints        (web root: api/web)
    ├── backend/             admin panel             (web root: backend/web)
    ├── console/             ./yii commands, migrations (the schema) and the seeder
    ├── common/              shared components and config
    ├── .env.example         every configuration variable (copy to .env)
    ├── environments/        dev / prod templates for ./init
    ├── docker/              multi-node trial (2 issuers, 2 panels, LB, MySQL, Redis)
    └── tests/               run-docker.sh (PHP 7.4 and 8.4)
```

## Testing

```bash
php tests/run.php                              # package: 186+ tests, pure PHP
cd Web_Code/AuthSign && tests/run-docker.sh    # service: every suite on PHP 7.4 and 8.4 (throwaway MySQL + Redis)
cd Web_Code/AuthSign/docker && KEEP=1 ./demo.sh   # multi-node trial: 27 checks, stays up on :8080 / :8081
```

Stop the trial with `docker compose down` (add `-v` to delete its data).

## Releases

- Work happens on branch `auth-architecture-review`; `main` is updated only after team review.
- Every change is listed in [CHANGELOG.md](CHANGELOG.md). Changes that need action on upgrade (config,
  migrations, deploy order) are in [docs/UPGRADE.md](docs/UPGRADE.md).
- Deploy order: run the migrations, upgrade the **service** first, wait `AUTH_MAX_TTL`, then upgrade the
  guards.
- Design and status: [docs/DESIGN.md](docs/DESIGN.md), [docs/TODO.md](docs/TODO.md). Service details:
  [Web_Code/AuthSign/README.md](Web_Code/AuthSign/README.md) (English and Arabic).

## References

- OAuth 2.0 Client Credentials Grant — [RFC 6749 §4.4](https://datatracker.ietf.org/doc/html/rfc6749#section-4.4)
- JWT Profile for OAuth 2.0 Access Tokens — [RFC 9068](https://datatracker.ietf.org/doc/html/rfc9068)
- JSON Web Token — [RFC 7519](https://datatracker.ietf.org/doc/html/rfc7519); JSON Web Key — [RFC 7517](https://datatracker.ietf.org/doc/html/rfc7517)
- Token Introspection — [RFC 7662](https://datatracker.ietf.org/doc/html/rfc7662); Authorization Server Metadata — [RFC 8414](https://datatracker.ietf.org/doc/html/rfc8414)
- OAuth 2.0 Security Best Current Practice — [RFC 9700](https://datatracker.ietf.org/doc/html/rfc9700)
- Yii 2 advanced template — <https://www.yiiframework.com/extension/yiisoft/yii2-app-advanced>
