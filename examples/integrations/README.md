# Integration examples

Reference implementations for the two sides that use the AuthSign package.

| File | Project | Role |
|---|---|---|
| `AuthSignGuard.php` | `HakeemAPIs/common/components/` | Wires the guard (`ClientTokenFilter`) into Hakeem API's Yii config |
| `TokenManagement.php` | `Hakeemi_Public/common/models/` | Gets and renews application tokens for the web portal |

Both files use the `musab/authsign` package — they are **not** part of it.
They are project-specific integration code and can be edited freely.

## AuthSignGuard — Hakeem API side

```php
// At the end of each API version's config/main.php:
return AuthSignGuard::attach($config, 'v1');
```

Settings via `common/config/params.php['authsign']`,
`common/config/authsign-local.php` (git-ignored),
or `AUTHSIGN_*` environment variables.

## TokenManagement — web portal side

```php
// Before any API call that needs a token:
TokenManagement::generateToken('public');   // guest
TokenManagement::generateToken('private');  // logged-in user

// On logout:
TokenManagement::destroyToken();
```

Settings via `params['authsign']` in the portal's config.
