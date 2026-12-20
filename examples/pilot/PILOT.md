# AuthSign pilot — run a real project in `report` mode

Goal: put **one** project on AuthSign tokens end to end, with Hakeem API in
**report** mode (it verifies and *logs* what it would reject, but still lets
requests through). Nothing breaks while you watch the logs; you flip to `enforce`
only once they are clean.

Suggested pilot: **profession-certificate** (self-contained, low traffic).

Prerequisites: the issuer running (`Web_Code/AuthSign/api/web`) with a signing key, and the
admin dashboard running (`Web_Code/AuthSign/backend/web`). See `Web_Code/AuthSign/README.md` and
`php examples/pilot/pilot.php` for the whole flow in one process.

---

## 1. Register the pilot client (admin panel)

1. Sign in to the admin panel.
2. **Clients → New client**
   - id: `profession-certificate`
   - scopes: `certificate:read certificate:write`
   - TTL: `600`
3. Copy the **one-time secret**. Put it in the consumer project's secret store
   (env / Yii params), never in git.

## 2. Consumer project — fetch & send the token

Register the client component (full example: `examples/yii-consumer-config.php`):

```php
'components' => [
    'authSign' => [
        'class' => \AuthSign\Yii\AuthClient::class,
        'tokenUrl' => getenv('AUTH_TOKEN_URL'),      // https://auth.hakeem.internal/oauth/token
        'clientId' => 'profession-certificate',
        'clientSecret' => getenv('AUTH_CLIENT_SECRET'),
        'scope' => 'certificate:read certificate:write',
        'cache' => 'cache',
        'mutex' => 'mutex',                           // optional: single-flight refresh
    ],
],
```

Attach the token to each call into Hakeem API:

```php
$token = Yii::$app->authSign->token();           // cached, auto-renewed
$headers['X-Client-Token'] = 'Bearer ' . $token; // alongside the legacy header for now
```

Keep sending the **old** auth header too during the pilot, so nothing regresses.

## 3. Hakeem API — add the guard in `report` mode

Attach the filter in the base controller (full example:
`examples/yii-hakeemapi-config.php`):

```php
public function behaviors()
{
    return [
        'clientAuth' => [
            'class' => \AuthSign\Yii\ClientTokenFilter::class,
            'mode' => 'report',                     // verify + LOG, do not block
            'issuer' => 'https://auth.hakeem.internal',
            'audience' => 'hakeem-api',
            'jwksUrl' => 'https://auth.hakeem.internal/.well-known/jwks.json',
            'revocationsUrl' => 'https://auth.hakeem.internal/oauth/revocations',
            'public' => ['site/*', 'base/base/error'],  // routes needing no token
            'legacyHeaders' => ['webauthorization', 'web_authorization'], // accept old header too
            'cache' => 'cache',
        ],
    ];
}
```

In `report` mode the filter:
- verifies the `X-Client-Token` when present and records the decision, **but never
  returns 401/403** — the request proceeds on the legacy path;
- logs each *would-be* rejection with the route, the reason, and the client id
  (never the token, secret or headers).

## 4. Watch

Drive the pilot project normally for a few days and grep the log for the filter's
report lines. You are looking for **would-be rejections** on legitimate traffic:

- unknown/early `kid` → the guard hasn't picked up the key yet (check JWKS);
- `insufficient_scope` → the client's allowed scopes or the route→scope map is off;
- `missing token` on a route you expected to be covered → the consumer isn't
  sending it yet.

Fix each cause (scopes in the admin panel, the route map, or the consumer) until a
representative period logs **zero** would-be rejections.

## 5. Enforce

1. Switch the pilot's filter `mode` to `enforce`. Now a bad/missing token is a real
   401/403.
2. Once stable, remove the legacy header from the consumer and set
   `legacyHeaders => []` on the guard.
3. Rotate the client secret in the admin panel (the initial one has been in configs).

Then repeat for the next project. My Hakeem Web goes last. When every project is on
AuthSign and enforcing, retire the old auth server and do a final secret rotation.

---

### Rollback

At any point, set the pilot's guard back to `mode => 'report'` (or remove the
filter) and keep the legacy header — the project is immediately back on the old
path with no data migration, because AuthSign stores no sessions.
