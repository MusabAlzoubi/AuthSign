# AuthSign server (Yii2)

[English](#english) · [العربية](#arabic)

<a id="english"></a>

## What this is

The HTTP layer of AuthSign rebuilt on **Yii2 (advanced template layout)**, so it looks like the
team's other Yii2 projects (e.g. hakeem-rbac). It replaces the plain-PHP entry points
`public/index.php` (issuer) and `public/admin/index.php` (dashboard).

All security logic (JWT signing, client authentication, rate limiting, revocation, admin sessions,
key lifecycle) still lives in the framework-free core in `../src` and is used **unchanged**. Only
routing, sessions, CSRF, views, config and wiring are Yii2. The core keeps zero runtime dependencies;
Yii2 is a dependency of `server/` only.

| App | Purpose | Exposure |
|---|---|---|
| `api/` | Issuer: `POST /oauth/token`, `POST /oauth/introspect`, `GET /.well-known/jwks.json`, `GET /.well-known/oauth-authorization-server`, `GET /oauth/revocations` | **The only public web root** (`api/web`). `/oauth/revocations` must be internal only. |
| `backend/` | Admin dashboard (clients, keys, audit; Arabic RTL by default, English available) | **Internal only** (VPN / admin network). Never on the public LB. |
| `console/` | Migrations, first admin, key generation, cleanup | CLI only |
| `common/` | Shared config, `AuthSign` wiring component, Request/Response, Redis counters | — |

**There is no `frontend/` app.** AuthSign has no end-user pages: machines get tokens from `api/`, and
operators use `backend/`. An empty frontend would only be one more web root to secure.

### HTTP contract

`api/` answers **byte-for-byte like `public/index.php`**: same paths, request formats, JSON bodies,
status codes and headers (`Cache-Control: no-store`, `Pragma: no-cache`, `X-Content-Type-Options:
nosniff`, `WWW-Authenticate` on `invalid_client`, `Retry-After` on 429). `X-Http-Method-Override`,
`?r=` routes and pretty-URL variants are not honoured. CSRF is off only for the OAuth endpoints (it is
on for every dashboard form). This is enforced by `api/tests/contract/ContractTest.php`, which sends
the same 105 requests to both implementations and compares the full responses.

## Requirements

- PHP 7.4 or 8.x with `openssl`, `json`, `pdo_mysql`, `mbstring` (tested on 7.4.33 and 8.4.29)
- MySQL 5.7+/8 (or MariaDB) for the client/key store
- Redis (recommended; required for cluster-wide rate limits and shared dashboard sessions)
- Composer 2. Yii **2.0.55 or later** is required (CVE-2026-39850); the lock pins 2.0.56.

## Install

```bash
cd server
composer install            # production: composer install --no-dev --optimize-autoloader
./init --env=Development    # or --env=Production; generates yii, */web/index.php, *-local.php
```

`./init` copies `environments/<env>/` into place. The generated files are git-ignored and contain
**no secrets**: every value is read from the environment.

## Configuration (environment variables)

Existing `AUTH_*` names from `public/` are reused with the same meaning and defaults. **New** marks
variables introduced by `server/`.

| Variable | Default | Used by | Notes |
|---|---|---|---|
| `AUTH_DB_DSN`, `AUTH_DB_USER`, `AUTH_DB_PASSWORD` | — | all | MySQL store |
| `AUTH_SIGNING_KEY`, `AUTH_SIGNING_KID` | — | api, backend | PEM private key and its kid |
| `AUTH_SIGNING_KEY_FILE` **New** | — | api | Path to the PEM instead of `AUTH_SIGNING_KEY` (Docker/K8s secrets) |
| `AUTH_ISSUER_URL`, `AUTH_AUDIENCE` | — | api | |
| `AUTH_DEFAULT_TTL`, `AUTH_MAX_TTL` | 600, 3600 | api, backend | |
| `AUTH_RL_WINDOW`, `AUTH_RL_IP`, `AUTH_RL_CLIENT`, `AUTH_RL_CLIENT_FAIL` | 60, 120, 60, 20 | api | |
| `AUTH_TRUSTED_PROXIES` | — | api, backend | IPs/CIDRs of the LB; otherwise `X-Forwarded-*` is ignored |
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
./yii migrate                       # applies ../migrations/*.sql in order (history: authsign_migration)
ADMIN_PASSWORD='…' ./yii admin/add alice     # or type the password on stdin; min 12 characters
                                    # on an existing account this resets the password: role and
                                    # enabled state are kept unless --role is given; its other
                                    # sessions end
./yii admin/role bob viewer         # admin | viewer (viewer = read only)
./yii admin/disable bob             # admin/enable bob
./yii key/generate --out=/run/secrets/authsign-key.pem   # prints the kid; activate it in the dashboard
./yii key/list
./yii cleanup/rate-limits           # purge expired file counters (cron, e.g. hourly)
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
2. **`/oauth/revocations` internal only** (allow only the Hakeem API hosts), as before.
3. Set `AUTH_TRUSTED_PROXIES` to the LB addresses on every node.
4. **Same signing key and kid on every api node**, and the same `AUTH_SERVER_COOKIE_KEY` on every
   backend node. Point all nodes at the same MySQL and Redis.
5. Run `./yii migrate` **once, before** rolling out new code.
6. Cron: `./yii cleanup/rate-limits` hourly on each node.
7. `composer install --no-dev`, `./init --env=Production`, `AUTH_ADMIN_SECURE_COOKIE=1`.

## Sign-in protection

- Every attempt costs one full password operation, whether the username exists, is disabled, or the
  password is empty, so timing does not reveal accounts. Hashes made with an older cost are upgraded
  at the next successful sign-in.
- Limits: per client IP (`AUTH_ADMIN_LOGIN_*`) and failed attempts per username (`AUTH_ADMIN_USER_LOGIN_*`).
- A password reset, a disable or a role change takes effect on the account's open sessions at their
  next request.

## Switching from `public/` to `server/`

1. Deploy `server/` next to the old entry points with the same env and database.
   The legacy `public/admin` panel has **no read-only mode**: it refuses any account that is not an
   admin, so viewers can only use `server/backend`. **Take `public/admin` offline as soon as
   `server/backend` is deployed**; it does not have the per-username limit either.
2. Run the contract test against your build; it must report "all identical".
3. Move traffic for the issuer to `api/web`, then the dashboard to `backend/web`.
4. **Rollback:** point the web root back to `public/`. Both read the same database and env, and
   migration 004 only adds a column with a default, so the old code keeps working.

The old `public/` entry points still work but are **deprecated** and will be removed later.

---

<a id="arabic"></a>

<div dir="rtl">

## ما هذا

طبقة HTTP الخاصة بـ AuthSign مبنية من جديد على **Yii2 بتخطيط القالب المتقدم (advanced)**، لتكون بنفس
شكل مشاريع الفريق الأخرى (مثل hakeem-rbac). تحل محل `public/index.php` (المُصدِر) و
`public/admin/index.php` (لوحة التحكم).

كل منطق الأمان (توقيع JWT، التحقق من العملاء، تحديد المعدل، الإلغاء، جلسات المشرفين، دورة حياة
المفاتيح) بقي في النواة `../src` المستقلة عن أي إطار، **دون تغيير**. فقط التوجيه والجلسات و CSRF والواجهات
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
العقد الذي يرسل 105 طلبات للنسختين ويقارن الردود كاملة.

## التثبيت

```bash
cd server
composer install            # للإنتاج: composer install --no-dev --optimize-autoloader
./init --env=Development    # أو --env=Production
```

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
2. `/oauth/revocations` داخلي فقط (لخوادم Hakeem API).
3. `AUTH_TRUSTED_PROXIES` = عناوين الموازن.
4. نفس مفتاح التوقيع على كل عُقد api، ونفس `AUTH_SERVER_COOKIE_KEY` على كل عُقد backend.
5. `./yii migrate` مرة واحدة **قبل** نشر الكود.
6. `AUTH_ADMIN_SECURE_COOKIE=1` و `./init --env=Production`.

## الانتقال من `public/` والتراجع

انشر `server/` بجانب القديم بنفس البيئة وقاعدة البيانات. لوحة `public/admin` القديمة ليس فيها وضع قراءة فقط،
لذلك ترفض أي حساب ليس admin؛ **أوقفها فور تشغيل `server/backend`**. بعد ذلك شغّل اختبار العقد (يجب أن يكون "all
identical")، ثم حوّل المُصدِر ثم اللوحة. **للتراجع:** أعد جذر الويب إلى `public/`؛ الترحيل 004 يضيف
عموداً بقيمة افتراضية فقط، فالقديم يبقى يعمل. نقاط الدخول في `public/` **مهملة (deprecated)** وستُزال لاحقاً.

</div>
