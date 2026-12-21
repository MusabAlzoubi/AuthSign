# AuthSign — Auth Server

## Table of contents

- [Introduction](#introduction)
- [High Level Design](#high-level-design)
  - [How it works](#how-it-works)
  - [Token content](#token-content)
  - [Client scope](#client-scope)
  - [Revocation](#revocation)
- [Installation](#installation)
  - [Pre-Requisite](#pre-requisite)
  - [Installation steps](#installation-steps)
  - [Troubleshooting](#troubleshooting)
  - [Required action](#required-action)
  - [Cron jobs](#cron-jobs)
  - [Security Services](#security-services)
- [Admin Panel Notes](#admin-panel-notes)
- [Rest API](#rest-api)
- [The package (guard and client)](#the-package-guard-and-client)
- [Integration (Hakeem API and portals)](#integration-hakeem-api-and-portals)
- [Repository layout](#repository-layout)
- [Testing](#testing)
- [Releases](#releases)
- [References](#references)

---

<a name="introduction"></a>
## Introduction

AuthSign is an **OAuth 2.0 (Client Credentials Grant)** layer that protects Hakeem API and controls
which application can call which endpoint.

It has two parts:

| Part | Location | Role |
|---|---|---|
| **Service** — issuer + admin panel | `Web_Code/AuthSign/` | Issues signed tokens, publishes public keys, hosts the admin panel. Holds the private signing key. |
| **Package** `musab/authsign` — guard + client | `src/` | Installed in Hakeem API and portals via Composer. Guard verifies tokens locally (no network call per request); client fetches and renews tokens. |

AuthSign authenticates the **application**, not the user. User permissions remain with RBAC inside
Hakeem API; a request is allowed only when both the application scope and the user role permit it.

---

<a name="high-level-design"></a>
## High Level Design

<a name="how-it-works"></a>
### How it works

```
 Portal / App              AuthSign Service             Hakeem API
      │                          │                           │
      │  1. client_id + secret   │                           │
      │ ────────────────────────►│                           │
      │  2. access token (JWT)   │                           │
      │ ◄────────────────────────│                           │
      │                          │                           │
      │  3. API request + X-Client-Token: Bearer <token>     │
      │ ─────────────────────────────────────────────────────►│
      │                          │  (every ≤60 s:            │  4. guard verifies locally:
      │                          │   public keys +           │     signature, iss, aud,
      │                          │   revocation list)        │     expiry, scope
      │  5. response / 401 / 403 │                           │
      │ ◄─────────────────────────────────────────────────────│
```

1. The application authenticates with its **client id and secret**.
2. AuthSign returns an **access token** (valid 10 minutes by default).
3. The application calls Hakeem API with the token in `X-Client-Token: Bearer …`.
4. The **guard** inside Hakeem API verifies the token locally — no call to AuthSign on the request path.
5. The API responds, or returns `401` (bad/expired/revoked token) or `403` (scope not granted).

If AuthSign is down, Hakeem API keeps working with tokens already issued.

<a name="token-content"></a>
### Token content

Tokens are JWTs (ES256 / ECDSA P-256) signed with a private key that never leaves the service.
Guards hold only the public key (served at `/.well-known/jwks.json`) — it can verify but not sign.

```
header:  { "alg": "ES256", "typ": "at+jwt", "kid": "key-20261220-…" }
payload: { "iss": "https://auth.example.internal",
           "aud": "hakeem-api",
           "sub": "my-portal", "client_id": "my-portal",
           "scope": "orders:read scheduling:write",
           "iat": …, "nbf": …, "exp": …,
           "jti": "<unique id>" }
```

<a name="client-scope"></a>
### Client scope

Each client is assigned scopes in the admin panel. The guard resolves the required scope from
the **actual Yii route**, not from anything the caller sends.

| Scope | Grants |
|---|---|
| `orders:read` | Every GET / HEAD route in the `orders` module |
| `orders:write` | Every route in the module (write includes read) |
| `orders/item/view` | That one endpoint only |

A client with no scope can call nothing (deny by default).

<a name="revocation"></a>
### Revocation

- **Whole client**: disable or revoke from the admin panel — all its tokens stop working.
- **Single token**: revoke by token id from the Tokens page, with a reason.
- Guards refresh the revocation list every ≤ 60 seconds; a revocation reaches every guard within that window.

---

<a name="installation"></a>
## Installation

<a name="pre-requisite"></a>
- ### Pre-Requisite

  The following software is required:

  - PHP **7.4 or 8.x** with extensions: `openssl`, `json`, `pdo_mysql`, `mbstring`
  - Composer **2**
  - MySQL **5.7+ / 8** (or MariaDB)
  - Redis — required only when running more than one node (shared sessions and rate limits)
  - The service must run on **internal EHS servers only**; the admin panel must never be reachable from the internet.

<a name="installation-steps"></a>
- ### Installation steps

  All commands run from `Web_Code/AuthSign` unless stated otherwise.
  Apache needs **no changes and no `.htaccess`**: every URL goes through `index.php`
  (`…/index.php/oauth/token`, `…/index.php/login`), like the other Hakeem projects.

  ###### **Step 1**: Install dependencies and initialise

  ```bash
  cd /var/www/html/authsign/Web_Code/AuthSign
  composer install
  ./init --env=Development --overwrite=All   # Production on servers
  ```

  ###### **Step 2**: Create the database

  ```sql
  CREATE DATABASE authsign DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'authsign'@'localhost' IDENTIFIED BY '<strong password>';
  GRANT ALL PRIVILEGES ON authsign.* TO 'authsign'@'localhost';
  ```

  ###### **Step 3**: Create `.env`

  ```bash
  cp .env.example .env
  ```

  Fill in at least:

  ```env
  AUTH_DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=authsign
  AUTH_DB_USER=authsign
  AUTH_DB_PASSWORD=<password>

  # Local: http://127.0.0.1/authsign/Web_Code/AuthSign/api/web/index.php
  AUTH_ISSUER_URL=https://auth.example.internal
  AUTH_AUDIENCE=hakeem-api
  AUTH_SIGNING_KEY_FILE=/etc/authsign/keys/signing.pem
  AUTH_SIGNING_KID=<printed in step 5>

  AUTH_SERVER_COOKIE_KEY=<output of: openssl rand -hex 32>
  # Local only (panel under a sub-folder, not its own vhost):
  AUTH_ADMIN_BASE=/authsign/Web_Code/AuthSign/backend/web
  ```

  `.env.example` lists every other variable (rate limits, Redis, retention…).

  ###### **Step 4**: Migrations and first admin accounts

  ```bash
  ./yii migrate
  ./yii seeder/admins     # creates "admin" and "viewer"; passwords are printed ONCE
  ```

  Forgot a password? `ADMIN_PASSWORD='<new>' ./yii admin/add admin`

  ###### **Step 5**: Signing key

  ```bash
  sudo install -d -m 0700 -o www-data -g www-data /etc/authsign/keys
  sudo -u www-data ./yii key/generate --out=/etc/authsign/keys/signing.pem
  # Put the printed kid (e.g. key-20261220-ec473) into AUTH_SIGNING_KID in .env
  ```

  `./yii key/list` shows the kid again later. `AUTH_SIGNING_KID` is this short id, **not** the key itself.

  ###### **Step 6**: File permissions (once, with sudo)

  Apache runs as `www-data`; AuthSign refuses to start when its secrets or state are readable
  or writable by the wrong user. Run once:

  ```bash
  # .env: readable by you and Apache only
  sudo chown $USER:www-data .env && chmod 640 .env

  # state directories: owned by Apache, private
  sudo install -d -m 0700 -o www-data -g www-data api/runtime/authsign-cache backend/runtime/authsign-cache
  ```

  > Some editors save by writing a new file, which drops the `www-data` group. If Apache then
  > reports *"Missing config"* or *"Permission denied"*, run the `.env` line again.

  ###### **Step 7**: Check it works

  ```bash
  ISS=http://127.0.0.1/authsign/Web_Code/AuthSign/api/web/index.php   # your AUTH_ISSUER_URL
  curl -s "$ISS/.well-known/jwks.json"                  # → {"keys":[…]}
  ```

  Admin panel: `http://localhost/authsign/Web_Code/AuthSign/backend/web/` → log in as `admin`.

  ###### **Step 8**: Register clients and import the scope catalog

  ```bash
  ./yii scope-catalog/import /path/to/hakeem-api-swagger.json
  ```

  In the admin panel → **Clients**, create one client per caller (the secret is shown once):

  | Client id | Used by | Scopes |
  |---|---|---|
  | `hakeemi-public` | Portal, guest pages | what guests may call |
  | `hakeemi-private` | Portal, after login | what logged-in users may call |
  | `hakeem-api-guard` | Hakeem API guard (deny reports) | `authsign/guard/report` |

  Test a client: `curl -s -u '<id>:<secret>' -d grant_type=client_credentials "$ISS/oauth/token"`

  ###### **Step 9**: Connect Hakeem API and the portal

  The issuer URL must be **exactly the same** in all three places. It is written into every
  token (`iss`), and the guard builds the JWKS, revocation and token URLs from it.

  | Where | Setting | Value (local) |
  |---|---|---|
  | AuthSign `Web_Code/AuthSign/.env` | `AUTH_ISSUER_URL` | `http://127.0.0.1/authsign/Web_Code/AuthSign/api/web/index.php` |
  | Hakeem API `common/config/authsign-local.php` | `issuer` | same |
  | Portal `Web_Code/Hakeemi_Public/.env` | `AUTHSIGN_URL` | same |

  Hakeem API — `common/config/authsign-local.php` (git-ignored, holds a secret):

  ```php
  <?php
  return [
      'mode'                 => 'enforce',   // 'report' = log only, never block
      'issuer'               => 'http://127.0.0.1/authsign/Web_Code/AuthSign/api/web/index.php',
      'allowInsecure'        => true,        // local http only; never in production
      'autoload'             => '/var/www/html/authsign/autoload.php',
      'reporterClientId'     => 'hakeem-api-guard',
      'reporterClientSecret' => '<secret>',
  ];
  ```

  ```bash
  sudo chown $USER:www-data common/config/authsign-local.php && chmod 640 common/config/authsign-local.php
  ```

  Portal — `.env`:

  ```env
  AUTHSIGN_ENABLED=true
  AUTHSIGN_URL="http://127.0.0.1/authsign/Web_Code/AuthSign/api/web/index.php"
  AUTHSIGN_PUBLIC_CLIENT_ID="hakeemi-public"
  AUTHSIGN_PUBLIC_CLIENT_SECRET="<secret>"
  AUTHSIGN_PRIVATE_CLIENT_ID="hakeemi-private"
  AUTHSIGN_PRIVATE_CLIENT_SECRET="<secret>"
  ```

  More detail in [Integration](#integration-hakeem-api-and-portals).

<a name="troubleshooting"></a>
- ### Troubleshooting

  Apache's log (`/var/log/apache2/error.log`) names the cause.

  | Symptom | Cause | Fix |
  |---|---|---|
  | `Missing config: AUTH_DB_DSN` | Apache can't read `.env` | Step 6, `.env` line |
  | `AUTH_SIGNING_KEY_FILE is not readable` | key not readable by `www-data` | Step 5 |
  | `State path is owned by another user` / `writable by group/others` | state dir made by your user, or mode not `700` | Step 6, `install -d` line |
  | `require(…authsign-local.php): Permission denied` (Hakeem API 500) | file lost the `www-data` group | Step 9 `chown` line |
  | Hakeem API rejects tokens: `invalid_token` | issuer differs between the three places | Step 9 table |
  | Portal: `Connection refused` | `AUTHSIGN_URL` points at a port nothing listens on | Step 9 table |
  | Portal: `Unrecognized format ''` | `AUTHSIGN_URL` without `/index.php` → Apache returns an HTML 404 | add `/index.php` |
  | Apache `404 Not Found` on `…/backend/web/login` or `…/api/web/oauth/token` | URL without `/index.php`; Apache has no rewrite (and needs none) | use `…/index.php/login`, `…/index.php/oauth/token` |
  | `pdo_mysql.so: undefined symbol: mysqlnd_allocator` | Apache PHP loads `pdo_mysql` before `mysqlnd` | comment out `extension=pdo_mysql` in `/etc/php/7.4/apache2/php.ini`, restart Apache |

<a name="required-action"></a>
- ### Required action

  After installation, the following teams act **once and only after the team has approved the integration**:

  1. **Hakeem API team** — add the guard (see [Integration → Hakeem API](#integration-hakeem-api-and-portals)).
  2. **Each portal / calling application** — register a client in the admin panel, wire up `TokenManagement` (see [Integration → Portals](#integration-hakeem-api-and-portals)).
  3. **Infrastructure team** — DNS + TLS for the two hosts, firewall rules, load balancer pool, cron jobs.

<a name="cron-jobs"></a>
- ### Cron jobs

  Run on **one node only** inside `/var/www/html/authsign/Web_Code/AuthSign`:

  ```bash
  # Daily — delete expired token rows and old deny reports
  ./yii cleanup/tokens

  # Hourly — delete expired rate-limit counter files (file fallback, no Redis)
  ./yii cleanup/rate-limits
  ```

<a name="security-services"></a>
- ### Security Services

  Built in; nothing extra to install:

  - **Fail closed** — any doubt (missing keys, broken revocation list, unexpected error) refuses the request.
  - **No secrets at rest in clear** — client secrets and passwords are stored as hashes; a secret is shown once; tokens are never stored (only their id); logs never contain secrets or tokens.
  - **Rate limits** — per IP, per client, and per failed authentication attempt; shared through Redis.
  - **Admin panel** — CSRF on every change, sign-in lockout per IP and per username, idle (15 min) and absolute (8 h) session timeouts, strict Content-Security-Policy (no inline scripts, no CDN), full audit log.

---

<a name="admin-panel-notes"></a>
## Admin Panel Notes

**URL (local dev):** `http://localhost/authsign/Web_Code/AuthSign/backend/web/`  
**URL (production):** `https://auth-admin.example.internal/`

Log in with the accounts created by `./yii seeder/admins`.  
Roles: **admin** can change everything; **viewer** can only read.  
Language: Arabic (default) and English — toggle in the top bar.

| Page | Use |
|---|---|
| **Dashboard** | Token issuance vs. denials (24 h / 7 d / 30 d), system health, top clients, latest failures |
| **Clients** | Create a client per application, set its scopes, rotate secret, enable/disable/revoke |
| **Tokens** | Every issued token with filters; revoke a single token by id; CSV export |
| **Failures** | Token requests refused by the service (bad secret, rate limit, etc.) |
| **Access denied (API)** | Requests refused by guards — visible when deny reporting is enabled |
| **Scope catalog** | Import the API's OpenAPI file; manage route overrides; export the guard's override file |
| **Signing keys** | Generate, activate, retire, delete; four-step key rotation guide |
| **Admin users** | Add accounts, change roles, disable, reset password, unlock |
| **Audit log** | Every event and admin action, with filters |

---

<a name="rest-api"></a>
## Rest API

| Method | Path | Purpose | Auth |
|---|---|---|---|
| `POST` | `/oauth/token` | Get an access token (`grant_type=client_credentials`, optional `scope`) | client id + secret (HTTP Basic or form) |
| `GET`  | `/.well-known/jwks.json` | Public signing keys (for guards) | none |
| `GET`  | `/.well-known/oauth-authorization-server` | Server metadata (RFC 8414) | none |
| `GET`  | `/oauth/revocations` | Revocation list (for guards — internal network only) | none |
| `POST` | `/oauth/introspect` | Live state of one token (RFC 7662) | client id + secret |
| `POST` | `/guard/events` | Deny reports from guards (optional) | token with scope `authsign/guard/report` |

**Example — get a token:**

```bash
curl -s \
  -u 'my-portal:<secret>' \
  -d grant_type=client_credentials \
  -d scope='orders:read scheduling:write' \
  https://auth.example.internal/oauth/token

# Response:
# {"access_token":"eyJ…","token_type":"Bearer","expires_in":600,"scope":"orders:read scheduling:write"}
```

**Example — call Hakeem API with the token:**

```bash
curl -s https://hakeem-api.example.internal/v1/orders \
  -H 'X-Client-Token: Bearer eyJ…'
```

Error responses follow RFC 6749: `400 invalid_request`, `401 invalid_client`, `400 invalid_scope`, `429` with `Retry-After`.

---

<a name="the-package-guard-and-client"></a>
## The package (guard and client)

The package is installed in Hakeem API and in each portal with Composer:

```bash
composer require musab/authsign
```

No dependencies beyond PHP `ext-openssl` and `ext-json`. A Composer install includes only
`src/`, `composer.json`, `LICENSE`, and this README (`.gitattributes` excludes everything else).

```php
// Guard side (Hakeem API): verify a token locally.
$verifier = new \AuthSign\Jwt\TokenVerifier(
    \AuthSign\Jwt\Jwks::fromJson($jwksJson),
    'https://auth.example.internal',
    'hakeem-api'
);
$claims = $verifier->verify($token);       // throws on any problem
$claims->scope()->grants('orders:read');   // true / false

// Client side (portal): issue and cache a token.
$client = new \AuthSign\Yii\AuthClient([
    'tokenUrl'     => 'https://auth.example.internal/oauth/token',
    'clientId'     => 'my-portal',
    'clientSecret' => getenv('AUTH_CLIENT_SECRET'),
    'scope'        => 'orders:read',
    'cache'        => 'cache',
]);
$token = $client->token();   // fetched once, cached, auto-renewed
```

---

<a name="integration-hakeem-api-and-portals"></a>
## Integration (Hakeem API and portals)

### Hakeem API — adding the guard

###### **Step 1**: Install the package

```bash
cd /var/www/html/hakeem-API/Web_Code/HakeemAPIs
composer require musab/authsign
```

###### **Step 2**: Copy the integration file

Copy [`examples/integrations/AuthSignGuard.php`](examples/integrations/AuthSignGuard.php)
to `common/components/AuthSignGuard.php` in Hakeem API.

###### **Step 3**: Attach the guard to each API version

At the **end** of each version's `config/main.php`:

```php
return AuthSignGuard::attach($config, 'v1');
```

###### **Step 4**: Configure via `common/config/params.php`

```php
'authsign' => [
    'mode'   => 'report',                        // start with report, switch to enforce later
    'issuer' => 'https://auth.example.internal',
    'public' => ['site/*', 'login/*'],           // routes that need no token
],
```

Or use environment variables (override params):

```env
AUTHSIGN_ISSUER=https://auth.example.internal
AUTHSIGN_MODE=report
```

###### **Step 5**: Roll out safely

| Mode | Behaviour |
|---|---|
| `off` | Guard not attached — no change to existing behaviour |
| `report` | Guard logs what it would refuse, but never blocks a request |
| `enforce` | Guard blocks requests with no valid token or wrong scope |

Start with `report`, read the deny log in the admin panel (*Access denied (API)*),
fix any unexpected refusals, then switch to `enforce` one module at a time.

---

### Portals — getting and using tokens

###### **Step 1**: Install the package

```bash
composer require musab/authsign
```

###### **Step 2**: Copy the integration file

Copy [`examples/integrations/TokenManagement.php`](examples/integrations/TokenManagement.php)
to `common/models/TokenManagement.php` in the portal.

###### **Step 3**: Register a client in the admin panel

Log in to the admin panel → **Clients** → **New client**.
Copy the printed `client_id` and `client_secret` — the secret is shown only once.

Each portal has two clients: one for **guest** users and one for **logged-in** users.

###### **Step 4**: Configure via `common/config/params.php`

```php
'authsign' => [
    'enabled'                => true,
    'token_url'              => 'https://auth.example.internal/oauth/token',
    'timeout'                => 5,
    'public_client_id'       => 'my-portal-public',
    'public_client_secret'   => getenv('AUTH_PUBLIC_SECRET'),
    'private_client_id'      => 'my-portal-private',
    'private_client_secret'  => getenv('AUTH_PRIVATE_SECRET'),
],
```

Store the secrets in the server environment — never in Git.

###### **Step 5**: Use in the portal

```php
// Before any API call — ensures a valid token is in the session.
TokenManagement::generateToken('public');    // guest pages
TokenManagement::generateToken('private');   // after login

// On logout.
TokenManagement::destroyToken();
```

`CallApi` automatically sends the token in the `webauthorization` header with every request.
The token is cached in the session and renewed 30 seconds before it expires.

---

<a name="repository-layout"></a>
## Repository layout

```
authsign/
├── src/                         Package: Jwt, Guard, Client, Issuer, Scope, Yii integration
├── tests/                       Package tests (php tests/run.php — no database needed)
├── examples/
│   ├── integrations/
│   │   ├── AuthSignGuard.php    Integration file for Hakeem API
│   │   └── TokenManagement.php  Integration file for portals
│   ├── demo.php                 Issue, publish, verify (standalone demo)
│   └── yii-*.php               Yii config examples
├── docs/                        DESIGN.md, UPGRADE.md, TODO.md
├── CHANGELOG.md
└── Web_Code/AuthSign/           Service (Yii2 advanced template)
    ├── api/                     Issuer endpoints       (web root: api/web)
    ├── backend/                 Admin panel            (web root: backend/web)
    ├── console/                 ./yii commands + migrations
    ├── common/                  Shared config and components
    └── .env.example             All environment variables documented
```

---

<a name="testing"></a>
## Testing

```bash
# Package tests — 186+ tests, pure PHP, no database:
php tests/run.php

# Full service tests on PHP 7.4 and 8.4 (Docker — throwaway MySQL + Redis):
cd Web_Code/AuthSign && tests/run-docker.sh

# Multi-node trial (2 issuers, 2 panels, load balancer, MySQL, Redis):
cd Web_Code/AuthSign/docker && KEEP=1 ./demo.sh
# Runs 27 checks then stays up at :8080 (issuer) / :8081 (admin panel).
# Stop with: docker compose down  (add -v to delete its data)
```

---

<a name="releases"></a>
## Releases

- Active branch: `auth-architecture-review`; merged into `main` after team review.
- All changes are listed in [CHANGELOG.md](CHANGELOG.md).
- Changes that need action on upgrade (config, migrations, deploy order) are in [docs/UPGRADE.md](docs/UPGRADE.md).
- **Deploy order**: run migrations first, then upgrade the **service**, wait `AUTH_MAX_TTL` seconds, then upgrade the guards.

---

<a name="references"></a>
## References

- OAuth 2.0 Client Credentials Grant — [RFC 6749 §4.4](https://datatracker.ietf.org/doc/html/rfc6749#section-4.4)
- JWT for OAuth 2.0 Access Tokens — [RFC 9068](https://datatracker.ietf.org/doc/html/rfc9068)
- Token Introspection — [RFC 7662](https://datatracker.ietf.org/doc/html/rfc7662)
- Authorization Server Metadata — [RFC 8414](https://datatracker.ietf.org/doc/html/rfc8414)
- AuthSign service config — [Web_Code/AuthSign/README.md](Web_Code/AuthSign/README.md)
