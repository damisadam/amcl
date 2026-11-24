# Customer Mobile API (`/api/v1`)

Stateless REST API for the React Native customer app (`/var/www/html/amcl-mobile`). Additive: it reuses the same domain
services as the web customer portal (`app/Livewire/Customer/**`) and changes no web behaviour. Full endpoint register:
`amcl-mobile/docs/API_INTEGRATION_REGISTER.md`.

## Code
* Routes: `routes/api.php` (registered in `bootstrap/app.php`, prefix `api`).
* Middleware: `App\Http\Middleware\Api\ApiContext` (correlation id, `Accept-Language`, guest tenant from `X-Tenant-Code`,
  maintenance 503, forced upgrade 426, no-store headers) and `AuthenticateApiToken` (`api.auth`).
* Controllers: `app/Http/Controllers/Api/V1/Customer/*` (Auth, Meta, Home, Onboarding, Product, Application, Financing,
  Wallet, Account). JSON shapes: `app/Http/Resources/Api/Present.php`. Errors rendered as JSON in `bootstrap/app.php`.
* Tokens: `App\Services\Identity\ApiTokenService`, table `api_sessions` (hashes only), `user_devices` extended with
  `platform`, `app_version`, `push_token`, `biometric_public_key`, `biometric_enrolled_at`.
* `AuthService::verifyCredentials()` was split out of `attempt()` so the API reuses lockout/auditing without a web session.
* Tenant settings group `mobile`: `access_token_minutes` (15), `refresh_token_days` (30), `min_app_version`,
  `latest_app_version`, `maintenance`, `maintenance_message`, `biometric_login_enabled`.

## Rules (same as the web portal, enforced server-side)
* Tenant from the token's user only; guest `X-Tenant-Code` is an entry point like `/t/{code}`; mismatch → 401.
* Every record resolved through the customer (`own()`): foreign ids → 404. Documents via `RecordAccess::canDownload`.
* Money: `Idempotency-Key` header required, namespaced `api:{userId}:{action}:{uuid}`; PIN verified by `WalletService`;
  external rails stay pending until callback/inquiry. Demo `scenario`/`simulate` only in demo mode.
* AML results never returned (AML manual review shown as "pending review").
* New behaviour vs web (customer-facing): new-device OTP before tokens, biometric sign-in (device key), self-service wallet
  PIN reset (password + OTP, signs out other sessions), applications created with channel `mobile`, complaints with channel `mobile`.

## Tests
`tests/Feature/Api/AuthApiTest.php` (12) and `CustomerFlowsApiTest.php` (9).
