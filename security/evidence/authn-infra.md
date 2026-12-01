# AMCL audit: area `authn-infra` (authentication, sessions, route/middleware map, config and ops, amcl.sql, composer audit)

Read-only review. Evidence is file:line from files I read. No secrets are reproduced. Route inventory source: `php artisan route:list --json` (269 routes), saved at `.../audit/routes.json`. `.env` was read for key names and booleans only. `composer audit` and `composer outdated --direct` were run (read-only).

Reading guide for line numbers: `Mfa.php`, `AuthService.php`, `OtpService.php`, `Register.php` etc. are cited by their own file line numbers.

---------------------------------------------------------------------------------------------------
## 1. FINDINGS

### AUTHN-01  Web customer registration trusts a client-controlled `userId`: pre-auth account takeover of any user in the tenant when demo mode is on, SMS harassment otherwise
- Severity: **High** (Critical for any internet-reachable instance with `AMCL_DEMO_MODE=true`). Confidence: High on the code defect, Medium on live exploitability (not executed; read-only audit). Status: FAIL. PT: PT-KYC-01, PT-AUTH-02, PT-AUTH-06.
- Files: `app/Livewire/Customer/Auth/Register.php:39` (`public ?int $userId` with no `#[Locked]`), `:71-77` (`resend`), `:80-104` (`verify`), `:92` (`Auth::login($user)`); `app/Services/Identity/OtpService.php:35` (returns the OTP when `integrations.demo_mode`); `app/Models/User.php` global tenant scope (only the current tenant's users are reachable, platform users are not).
- Precondition: unauthenticated visitor to `/t/{code}/register`. No account needed.
- What happens: `resend()` does `User::findOrFail($this->userId)->mobile` and issues a `registration` OTP to that user's mobile. `verify()` does `User::findOrFail($this->userId)`, verifies the OTP against that user's mobile, then `Auth::login($user)`. Livewire accepts client updates to any public property not marked `#[Locked]`, so the visitor can set `userId` to any user id in the tenant (customers, staff, vendors, tenant admins). Nothing checks that the target user is unverified, is a customer, or is the user created in this session.
  - In demo mode `resend()` puts the OTP in the public `demoOtp` property, which is rendered back to the attacker. The attacker then calls `verify()` and is logged in as the victim with no password.
  - If a staff or admin victim requires MFA, the challenge page also shows the live TOTP code in demo mode (see AUTHN-02), so MFA does not stop the chain.
  - With demo mode off the OTP is not disclosed, but the attacker can still trigger SMS to arbitrary users every 30 s and consume their pending `registration` OTPs.
- Contrast: the mobile API does this correctly with an encrypted, expiring, tenant-bound `registration_token` (`app/Http/Controllers/Api/V1/Customer/AuthController.php:90,94-106`) and also checks `type = customer` and `mobile_verified_at`.
- Root cause: the registrant identity is held in client-writable component state instead of server session or a signed token.
- Fix: mark `userId`, `step`, `tenant` as `#[Locked]`, or better store the pending user id in the server session (`session(['reg_user' => $id])`) and read it from there. In `resend`/`verify` require `type=customer` and `mobile_verified_at IS NULL`. Do not call `Auth::login` for an already-verified or non-customer user.
- Regression test: Livewire test that mounts Register, calls `set('userId', <other user's id>)`, then asserts `verify` and `resend` throw/403 and `Auth::check()` is false. Add an assertion that `demoOtp` is never populated for a user other than the one created in this component.

### AUTHN-02  Demo mode has no production guard; OTPs, MFA codes and shared credentials are exposed by design; `.env.example` ships unsafe defaults
- Severity: **High**. Confidence: High. Status: PARTIAL (demo gating exists for the MFA secret only). PT: PT-INF-01, PT-INF-09, PT-KYC-01, PT-AUTH-03.
- Evidence:
  - `OtpService.php:35` and API `AuthController.php:69`, `ApplicationController.php:299`, `AccountController.php:292`, `WalletController.php:289` return `demo_otp` whenever `config('integrations.demo_mode')`, with no `isProduction()` check. Only `Mfa::enrolDemo` and `Mfa::isDemoSecret` (`Mfa.php:174`, `:183`) check `app()->isProduction()`.
  - `MfaController.php:58` renders the current valid TOTP code on the challenge page when the user holds the fixed demo secret; the secret is committed in `config/security.php:17`.
  - `.env.example` ships `APP_ENV=local`, `APP_DEBUG=true`, `LOG_LEVEL=debug`, `AMCL_DEMO_MODE=true`, `REVERB_SCHEME=http`. The live `.env` on this machine has `APP_ENV=local`, `APP_DEBUG=true`, `AMCL_DEMO_MODE=true`.
  - All seeded users share one documented password (`docs/DEMO_CREDENTIALS.md:4`, `database/seeders/Demo/TenantDemoBuilder.php:258,301,317,382,433`; includes 3 platform super-admins); wallet PIN is also documented.
  - No boot-time assertion exists (grep of `app/Providers`, `bootstrap/app.php`).
- Impact: any environment that is not strictly local (UAT, pre-VAPT, staging) with the template env or a seeded DB lets anyone log in as a platform or tenant admin with the documented password and the on-screen MFA code. If `APP_ENV=production` is set but `AMCL_DEMO_MODE=true` is left on, OTPs are still returned to clients.
- Fix: in `AppServiceProvider::boot()` throw if `app()->isProduction() && config('integrations.demo_mode')`. Gate every `demo_otp` / `demoCode` emit on `! app()->isProduction()` as well. Change `.env.example` to `APP_ENV=production`, `APP_DEBUG=false`, `AMCL_DEMO_MODE=false`, `LOG_LEVEL=warning`. Add `SESSION_SECURE_COOKIE=true`.
- Test: feature test with `APP_ENV=production` and `demo_mode=true` asserting the app refuses to boot or `demo_otp` is absent from register/forgot responses.

### AUTHN-03  `amcl.sql` (11.6 MB phpMyAdmin dump) is tracked in git and pushed to a GitHub remote
- Severity: **Medium** if the data is confirmed synthetic (the repo says it is); **High** if any row is real or any `APP_KEY` from the dump source is in use. Confidence: High on contents, Low on whether data is real. Status: FAIL (artefact in VCS). PT: PT-INF-02, PT-INF-09, PT-KYC-09.
- Facts: added in commit `fc8a015` ("mysql", 2026-11-11, 48,114 lines). Header: phpMyAdmin 5.1.3, MySQL 8.0.42, database `amcl`, generated 2026-11-11 11:26. `git remote` is `https://github.com/damisadam/amcl.git`. `.gitignore` has no `*.sql` rule. 114 `CREATE TABLE`, 293 `INSERT` statements.
- Contents (row counts parsed from the dump, values not read out):
  - Identity: `users` 289 rows (3 platform, 131 staff, 5 vendor, 150 customer; 279 active, 5 suspended, 5 locked). All 289 `password` values are bcrypt hashes. 134 `mfa_secret` values are Laravel-encrypted payloads; all 134 `mfa_recovery_codes` are `[]` (demo-enrolled). `user_devices` 74 rows with IPs and user agents. `sessions` 4 rows (2 with a user id; expired by now, cookie also needs APP_KEY). Emails are `*.demo` domains.
  - PII: `customers` 150 rows with 145 plaintext CNIC values, 150 mobiles, addresses, DOB, income, geo-coordinates. CNIC-format strings also appear in `bureau_checks` (185), `kyc_verifications` (140), `guarantors` (55), `vendors` (65): 590 occurrences in total. CNICs are stored in clear (no encrypted cast on `Customer`, see `app/Models/Customer.php`); only the `maskedCnic` accessor masks on display.
  - Provider credentials: `integration_settings` 80 rows; all `credentials` values are Laravel-encrypted payloads (`encrypted:array` cast, `app/Models/IntegrationSetting.php:24`); every row has `mode=demo`. Decryptable by anyone who has the matching `APP_KEY`.
  - Tokens/OTPs: `otp_codes` and `password_reset_tokens` have no INSERTs (empty). No API token table rows. `failed_jobs` 9 rows with serialized payloads and exceptions longer than 5.5 KB (paths and internals). `audit_logs` 9,076 rows (IPs, user agents), `integration_logs` 4,348, `notifications` 2,909, `documents` 1,385 (metadata), `wallet_transactions` 684, `journal_lines` 3,363.
  - No unmasked OTP values found in `integration_logs`; no secrets in `.env.example` (verified key lengths only: APP_KEY/DB_PASSWORD/REVERB secrets are empty, REDIS_PASSWORD is the `null` placeholder). Git history contains no committed `.env`, private keys or AWS keys (grep over all revisions).
- Risk: (a) permanent in git history and on the GitHub remote; (b) 289 accounts with a known shared password hash plus a fixed TOTP secret: if any shared environment was loaded from this dump or from the seeders, it is fully compromised (ties to AUTHN-02); (c) PII at rest in an unprotected file; (d) leaks internals via `failed_jobs`.
- Fix: `git rm --cached amcl.sql`, add `*.sql`, `*.dump`, `*.sql.gz` to `.gitignore`; purge from history (`git filter-repo --path amcl.sql --invert-paths`) and force-push, or treat the remote as compromised; confirm whether the GitHub repo is public/private and who has access; rotate `APP_KEY` of any environment that used the dump (re-encrypt MFA secrets and integration credentials); never seed demo users with the documented password outside local. NEEDS DECISION whether CNICs in the dump are synthetic (CLAUDE.md rule 12 says they must be).
- Test: CI check `git ls-files | grep -E '\.(sql|dump)(\.gz)?$'` must be empty.

### AUTHN-04  `type:` and `feature:` middleware do not re-run on Livewire update requests; suspended or locked customers and vendors keep working until they reload
- Severity: Medium. Confidence: Medium (Livewire internals read; customer/vendor action-level status checks not enumerated here). Status: PARTIAL. PT: PT-AUTH-02, PT-AUTH-06.
- Evidence: `vendor/livewire/livewire/src/Mechanisms/PersistentMiddleware/PersistentMiddleware.php:15-24,164-178`: only Authenticate-class, SubstituteBindings, Authorize and a few others are re-applied to `/livewire/update`. `App\Http\Middleware\EnsureUserType` (`:19-26`: status check, logout, forced password change) and `RequireFeature` are not in that list and `Livewire::addPersistentMiddleware` is never called (grep of `app/`, `bootstrap/`, `config/` found nothing). `routes/web.php:42-46` attaches `type:` / `feature:` only at route level.
- What happens: after an admin suspends a customer or vendor (`UserAdminService::changeStatus`, `UserAdminService.php:102`), the existing session still passes `auth`. GET navigation hits `EnsureUserType` and logs them out, but Livewire actions on an already-loaded page do not. Staff are partly protected because `User::hasPermission/hasAnyPermission` require `status === Active` (`User.php:118-126`). Same for tenant feature entitlement toggled off mid-session and for `must_change_password`.
- Fix: register `Livewire::addPersistentMiddleware([EnsureUserType::class, RequireFeature::class])` in `AppServiceProvider::boot()`, or add a user-status/tenant-feature check to a base `mount()/hydrate()` concern. Also revoke sessions at suspension (AUTHN-05).
- Test: suspend a logged-in customer, then call a money action via Livewire `->call(...)`; assert 403/redirect. Same for disabling the `wallet` feature.

### AUTHN-05  Sessions and remember-me tokens are not invalidated on password change, password reset, admin reset or suspension (web)
- Severity: Medium. Confidence: High. Status: FAIL (web), PASS (mobile API). PT: PT-AUTH-02.
- Evidence: `AuthService::changePassword` (`AuthService.php:91-101`), `adminReset` (`:103-114`), `ForgotPassword::resetPassword` (`ForgotPassword.php:69`) and `UserAdminService::changeStatus` (`UserAdminService.php:102`) only update the row. No `logoutOtherDevices`, no `AuthenticateSession` middleware (grep: none), no deletion of rows in the `sessions` table (driver is `database`, `config/session.php:21`), no `remember_token` rotation. `grep -rn "revokeUser"` shows API tokens are revoked only in the API controllers (`AuthController.php:242`, `AccountController.php:340`, `WalletController.php:299`); the web forgot-password does not revoke the customer's mobile tokens, while the API reset does.
- Impact: a stolen session or 5-year staff remember-me cookie survives a password change or reset (the classic "I changed my password but the attacker is still in" case). A suspended customer or vendor stays in (see AUTHN-04).
- Positive: login regenerates the session (`AuthService.php:27`, `Register.php:93-95`), logout invalidates it and cycles the remember token (`SessionController.php:19-20`, Laravel `logout()`).
- Fix: on every password change/reset, delete `sessions` rows for that user (`DB::table('sessions')->where('user_id', $id)->where('id','!=',session()->getId())->delete()`), rotate `remember_token`, call `ApiTokenService::revokeUser`. Do the same in `changeStatus` (non-active) and `adminReset`. Add `AuthenticateSession` to the web group so a changed password hash kills other sessions.
- Test: log in on two sessions, change password in one, assert the other gets 302 to login. Same for suspension and for web forgot-password with an API token.

### AUTHN-06  Account lockout enables targeted lock-out DoS and leaks account existence; login throttles are keyed per account+IP only
- Severity: Medium. Confidence: High. Status: PARTIAL. PT: PT-AUTH-01.
- Evidence:
  - `AuthService.php:57-59`: the locked check runs before the password check and returns a distinct message ("Account locked ... try again after HH:MM") to anyone who submits that login. An unknown login returns the generic message (`:50-53`). That confirms an email or mobile exists.
  - `AuthService.php:50-53` returns without any `Hash::check`, while an existing account runs bcrypt: measurable timing difference.
  - Any unauthenticated party can lock any account (default 5 failures, 30 min, `TenantSettings.php:40-41`), including platform super-admins (`PlatformLogin` keyed on IP only: `PlatformLogin.php:21`) and the last tenant admin. There is no CAPTCHA, no per-IP cap across accounts. Staff key `ip|email` (`StaffLogin.php:29`), customer key `ip|<raw login>` with no lowercase/trim (`Login.php:32`), so case/whitespace variants bypass the 5/min counter (account lockout still caps per-account guesses).
  - Two limiters `login` and `otp` are defined (`AppServiceProvider.php:31-32`) but never applied anywhere (grep for `throttle:login`/`throttle:otp` returned no uses).
- Impact: credential-stuffing from one IP across many accounts is not throttled at IP level; attacker can lock out staff/platform accounts at will; user enumeration for locked accounts.
- Fix: perform `Hash::check` against a dummy hash for unknown users; return the generic message for locked accounts too (log and notify the owner instead); add an IP-only limiter on all three login components and on `/livewire/update` for the login actions; normalise customer key (`Str::lower(trim(...))`); use progressive back-off per account instead of a hard 30-minute lock for platform users.
- Test: unlock/lock timing and message equality tests; assert the same response for unknown, wrong-password and locked.

### AUTHN-07  Web OTP-issuing endpoints have no per-IP or cumulative limit; re-issuing resets the attempt counter; forgot-password has a "wait 30 seconds" oracle
- Severity: Medium. Confidence: High. Status: FAIL (web), PARTIAL (mobile API has per-IP limits). PT: PT-KYC-01, PT-INF-06, PT-AUTH-01.
- Evidence:
  - `Register::create` (`Register.php:49-69`), `Register::resend` (`:71-77`) and `ForgotPassword::send` (`ForgotPassword.php:38-52`) have no `RateLimiter` or throttle. `/livewire/update` has no throttle (route list). The only brake is `OtpService::issue`'s 30 s window per identifier+purpose (`OtpService.php:19-24`; code at `:25`). An attacker can send registration SMS to arbitrary third-party mobiles (each number once, then it is "already registered") and password-reset SMS to every registered customer number, bounded only by request speed: SMS cost exhaustion and harassment.
  - `OtpService.php:26` consumes older codes on reissue and the new row starts at `attempts = 0`. With the 5-attempt cap (`:45`) and the 30 s reissue window an attacker gets about 10 guesses per minute per number indefinitely against a 6-digit space (`random_int(100000, 999999)`, `:25`). No cumulative cap or lockout per identifier.
  - `ForgotPassword.php:45`: `issue()` is only called when the user exists; a second request within 30 s throws "Please wait 30 seconds" (caught at `:46-50` and shown). That message appears only for existing numbers, so it is an enumeration oracle despite the "same response" comment. `Register.php` also states "This mobile number is already registered" (`OnboardingService.php:41-42`).
  - `OtpService::verify` increments `attempts` after the check (`:49`), so parallel requests can exceed 5 (TOCTOU, low).
- Fix: add `RateLimiter` or `throttle` on these Livewire actions (per IP and per identifier per hour, for example 5 sends/hour/number and 20/hour/IP), a cumulative failed-attempt lockout per identifier+purpose that survives reissue (for example 10 failures in 1 hour blocks verification), make `send` always return step 2 without error, and increment attempts atomically (`UPDATE ... SET attempts = attempts + 1 WHERE attempts < 5`). Mirror the API limiters (`AppServiceProvider.php:36-38`).
- Test: loop 6 sends from one IP and assert 429; send twice within 30 s for an existing and a non-existing number and assert identical responses.

### AUTHN-08  MFA admin reset and recovery-code management are not implemented
- Severity: Medium. Confidence: High. Status: NOT IMPLEMENTED. PT: PT-AUTH-03.
- Evidence: `Mfa::reset()` exists (`Mfa.php:165-169`) but has no caller anywhere (`grep -rn "Mfa::reset"` over `app/`, `routes/`, `resources/` found none; `resources/views` only references MFA in `auth/mfa.blade.php` and the platform dashboard). `app/Livewire/Ops/Admin/Users.php` has `changeStatus`, `unlock`, `resetPassword` but no MFA reset. Recovery codes are created once (8 codes, `Mfa.php:117`) with no regenerate/view action. `CHANGELOG` and `Mfa.php:132` tell users to "ask an administrator to reset MFA", which cannot be done from the product. For platform users there is no one to reset.
- Impact: a lost phone locks out privileged users (or forces direct DB edits), which encourages disabling MFA (see AUTHN-09).
- Fix: add an audited "Reset MFA" action (permission `users.reset_password` or a new `users.reset_mfa`; require step-up; platform users reset by another platform admin), invalidate the target's sessions, and add recovery-code regeneration behind a fresh TOTP.
- Test: reset flow end-to-end including audit record and forced re-enrolment.

### AUTHN-09  Tenant security settings are unbounded; MFA can be switched off per tenant by a `config.manage` holder without step-up
- Severity: Medium. Confidence: High. Status: FAIL. PT: PT-AUTH-01, PT-AUTH-03.
- Evidence: `app/Livewire/Ops/Admin/Configuration.php:94-155` validates integer settings only as numeric and `>= 0` (`:105-109`) and booleans are accepted as-is. For group `security`: `max_failed_logins` (any large value disables lockout), `lockout_minutes=0`, `password_min_length=0/1`, `password_expiry_days=0` (forces change at every login) and `staff_mfa_required=false` are all accepted. Consumers: `AuthService.php:54-55,75`, `Mfa.php:43`, `OtpService.php:29`. `config.manage` is not in `security.mfa.privileged_permissions` (`config/security.php:15`), so its holder is not MFA-protected unless they are `tenant_admin`. The save action does not call `stepUp()`.
- Impact: one compromised or malicious `config.manage` user can turn MFA off for the tenant, disable lockout and weaken passwords; the change is audited (`TenantSettings::set` writes `settings.updated`) but not blocked.
- Fix: enforce floors/ceilings server-side (for example `max_failed_logins` 3..10, `lockout_minutes` 5..1440, `password_min_length` >= 10, `otp_ttl_minutes` 1..10, `password_expiry_days` 30..365); make `staff_mfa_required` a platform-level floor (cannot be false in production) or require platform approval; require `stepUp()` for the `security` group save; add `config.manage`, `users.manage`, `users.reset_password`, `roles.manage`, `approvals.configure`, `integrations.manage`, `vendors.approve`, `customers.approve_changes`, `fms.reconciliation.approve` to the MFA-privileged list or confirm a decision.
- Test: attempt to save `max_failed_logins=100000` and `staff_mfa_required=false` as a tenant admin; expect validation failure.

### AUTHN-10  SOW 6.4 (MFA + device binding for internal users) is only partially met
- Severity: Medium. Confidence: Medium. Status: PARTIAL / NEEDS DECISION. PT: PT-AUTH-02, PT-AUTH-03.
- Evidence: SOW 6.4 says internal access is governed by MFA and device binding "so a session or credential cannot be replayed from an unrecognized device". Implemented: TOTP for platform users and a privileged-staff subset (`Mfa.php:32-48`, `config/security.php:15`). Not covered: staff without those permissions, and all vendor users (`Mfa.php:40` returns false for non-staff). Web "device binding" is `TrackDevice`: fingerprint = `sha256(User-Agent|user_id)` (`TrackDevice.php:16`), which is client-controlled and not enforced as an allow-list. A new User-Agent simply creates a new device row (`:24-27`), so a stolen session cookie works from any device. Revoking a device only logs out requests carrying the same UA (`:18-22`) and does not remove the session row. `docs/KNOWN_LIMITATIONS.md:7` already calls this a simulation.
- Fix: decide the scope of "internal and administrative users" (all staff? vendor users?), then bind sessions to a server-issued device cookie plus step-up at first use on a new device, and delete session rows on device revoke.
- Test: replay a captured session cookie from a different client and expect a challenge.

### AUTHN-11  MFA-passed flag is not bound to the user and is not cleared when `EnsureUserType` logs the user out
- Severity: Low-Medium. Confidence: Medium (mechanism read; not exercised). Status: FAIL. PT: PT-AUTH-03, PT-AUTH-02.
- Evidence: `Mfa::markPassed()` stores a bare timestamp under `mfa_confirmed_at` (`Mfa.php:159-162`); `passedThisSession()` only checks `session()->has` (`:55-58`). `EnsureUserType.php:19-23` logs out with `Auth::logout()` and a redirect but does not invalidate the session. `AuthService::attempt` calls `session()->regenerate()` (data is retained, `AuthService.php:27`). So after a privileged user is suspended mid-session on a shared browser, the next login (another privileged user, or the same user re-activated) inherits `mfa_confirmed_at` and skips the challenge. `SetTenantContext.php:37` and `TrackDevice.php:20` do invalidate correctly.
- Fix: store `['uid' => $id, 'at' => ts]` and compare uid; call `session()->invalidate()` in `EnsureUserType` before redirect; clear the flag in `AuthService::attempt`.
- Test: pass MFA as user A, force status change, then log in as user B in the same session; assert the challenge appears.

### AUTHN-12  Open redirect after MFA via `return` parameter
- Severity: Low. Confidence: High. Status: FAIL. PT: PT-AUTH-02.
- Evidence: `MfaController.php:50-52`: `str_starts_with($return, '/')` is the only check, then `session(['url.intended' => url($return)])`. `UrlGenerator::isValidUrl` treats `//host` as an absolute URL (`vendor/laravel/framework/src/Illuminate/Routing/UrlGenerator.php:684`), so `/account/mfa?return=//attacker.example` is stored and `redirect()->intended()` (`MfaController.php:78`) sends the user off-site after a successful MFA code (phishing aid).
- Fix: accept only a path that starts with a single `/` and not `//` or `/\`, built with `parse_url` path+query only; or use `redirect()->route` allow-list.
- Test: GET `/account/mfa?return=//evil.test`, verify code, assert the Location stays on the app host.

### AUTHN-13  No `trustProxies` / `trustHosts` configuration (deployment-dependent)
- Severity: Medium. Confidence: Medium (topology unknown). Status: NEEDS DECISION. PT: PT-INF-03, PT-INF-09, PT-INF-04.
- Evidence: `bootstrap/app.php:17-37` has no `$middleware->trustProxies(...)` or `trustHosts(...)`; `TrustProxies` is in Laravel's default global stack with no proxies trusted (`vendor/laravel/framework/src/Illuminate/Foundation/Configuration/Middleware.php:456-457`, `:105`); `.env.example` has no proxy key. Consequences if the app sits behind nginx/ALB/Cloudflare terminating TLS: `$request->ip()` is the proxy address, so every per-IP limiter (login, `throttle:*`, API) collapses to one shared bucket and audit/device IPs are wrong; `isSecure()` is false so the session cookie is not issued with `Secure` (Symfony `Response.php:302` only sets the default from `isSecure()`) and, outside `APP_ENV=production`, no HSTS (`SecurityHeaders.php:37`). The Host header is also not pinned (`APP_URL` only), so URL generation follows the request host (the guarantor SMS link is built from the staff request at `AgreementService.php:211`, staff-initiated only).
- Fix: after the topology decision call `$middleware->trustProxies(at: [<LB IPs/CIDR>])` with an explicit list (never `*` or the `private_ranges` shortcut) and `$middleware->trustHosts(at: [<app hostnames>])`; set `SESSION_SECURE_COOKIE=true`.
- Test: request with spoofed `X-Forwarded-For` / `Host` from an untrusted source; assert ignored.

### AUTHN-14  Session lifetime policy: idle only, no absolute timeout, long remember-me, secure-cookie not forced
- Severity: Low-Medium. Confidence: High. Status: PARTIAL / NEEDS DECISION. PT: PT-AUTH-02.
- Evidence: `config/session.php:35` lifetime 120 min (sliding), applied equally to platform admins, tenant admins, customers and vendors; no absolute lifetime in any middleware (`app/Http/Middleware/*` grep for lifetime/timeout: none); `expire_on_close` false; `secure` is `env('SESSION_SECURE_COOKIE')` with no default (`config/session.php:172`) and the key is absent from `.env.example`; `SESSION_ENCRYPT=false`; `same_site=lax`, `http_only=true` (OK). Staff login offers "Keep me signed in" (`StaffLogin.php:24,44`, `staff-login.blade.php:13`) giving Laravel's default 5-year remember cookie to non-MFA staff and vendors; remember-me re-auth happens without password or OTP, and tokens are not rotated on password change (AUTHN-05). No re-auth for high-risk actions except the four `stepUp()` sites (`Approvals/Index.php:61`, `Disbursements/Index.php:86`, `Finance/Payables.php:89`, `Finance/Journals/Show.php:61`); not applied to user/role/password/MFA/integration-credential/audit-export actions.
- Fix: decide idle (for example 15-30 min for staff and platform, longer for customers) and absolute (for example 8-12 h) limits; disable remember-me for staff/platform or cap it (for example 14 days) and rotate on password change; set `SESSION_SECURE_COOKIE=true`; consider `SESSION_SAME_SITE=strict` for ops.
- Test: assert expiry after the configured period.

### AUTHN-15  Horizon gate is open to everyone when `APP_ENV=local`; the shipped template and live `.env` are `local`
- Severity: Medium. Confidence: High. Status: FAIL (conditional). PT: PT-INF-01, PT-INF-09.
- Evidence: `vendor/laravel/horizon/src/HorizonApplicationServiceProvider.php:29-31`: `Gate::check('viewHorizon', ...) || app()->environment('local')`. The app's gate (`app/Providers/HorizonServiceProvider.php:78-80`, platform user with `platform.health.view`) is correct, but the `|| local` bypass admits unauthenticated visitors when `APP_ENV=local`. Horizon routes: `config/horizon.php` middleware `['web']` (no `auth`; MFA only applies to a logged-in user), 22 routes under `/horizon`, including POST retry endpoints (`horizon/api/jobs/retry/{id}`) and failed-job payloads (PII). `SecurityHeaders.php:41` also omits CSP for Horizon.
- Impact: any non-production environment that keeps the template's `APP_ENV=local` exposes queue payloads and job retry (replay) without login.
- Fix: template `APP_ENV=production`; add `auth` + `type:platform` to `horizon.middleware`; override `Horizon::auth()` in the provider so it never trusts `local`.
- Test: unauthenticated GET `/horizon/api/stats` returns 401/403 under `APP_ENV=local`.

### AUTHN-16  Dependencies: 15 advisories, none practically reachable today, upgrade within current constraints
- Severity: Low (reachability) / Info. Confidence: High on reachability analysis. Status: PARTIAL. PT: PT-INF-04.
- `composer audit` reports 15 advisories in 7 packages (installed: laravel/framework 12.70.1, symfony/http-foundation 7.4.21, http-kernel 7.4.21, routing 7.4.21, mailer 7.4.19, mime 7.4.19, yaml 7.4.21). Reachability:
  - Concurrency task-output injection (laravel/framework CVE-2026-128083, fixed 12.71.0): no `Concurrency::` usage in `app/` (grep). Not reachable.
  - Trusted-proxy `private_ranges` shortcut (http-foundation CVE-2026-121619): the app never calls `trustProxies` (`bootstrap/app.php`), so the shortcut is not enabled. Not reachable now; it becomes relevant if AUTHN-13 is fixed with `private_ranges`.
  - Forwarded host used for URL generation (http-foundation CVE-2026-135802, http-kernel CVE-2026-123339/CVE-2026-133743, routing CVE-2026-133746/133754/118516): needs trusted proxies (not configured) and/or inline fragments (not used) or Host-placeholder routes (none; routes use no `domain()`). Residual: untrusted Host header influences generated URLs (see AUTHN-13). Low.
  - http-foundation CVE-2026-135801 (path rules in front of PHP) and CVE-2026-118514 (HEAD bypass of Symfony access_control): Symfony Security is not used; N/A.
  - Mailer STARTTLS/require_tls (CVE-2026-133751, CVE-2026-133755) and Mime parameter-name header injection (CVE-2026-45070): no `Mail::`, `Mailable` or `MailMessage` use in `app/` (grep: none); `MAIL_MAILER=log` (`config/mail.php:17`, `.env.example`). Not reachable. Becomes reachable if SMTP is enabled.
  - YAML parser DoS (symfony/yaml CVE-2026-123792): no YAML parsing in `app/`; transitive dev/CLI dependency. Not reachable from HTTP.
  - `symfony/http-foundation` CVE-2026-133748 (`NoPrivateNetworkHttpClient`): the app does not use that client (all integrations are simulators). Not reachable; note for any future real HTTP client SSRF controls (PT-INF-05).
- Upgrades needed (no major bump required; all within `composer.json` constraints `^12.0`, Symfony 7.4): laravel/framework to >= 12.71.0; symfony/http-foundation >= 7.4.23; symfony/routing >= 7.4.24; symfony/http-kernel >= 7.4.24; symfony/mailer >= 7.4.24; symfony/mime >= 7.4.22; symfony/yaml >= 7.4.23. `composer update laravel/framework 'symfony/*' --with-dependencies` then re-run tests. `composer outdated --direct` also lists non-security patches: horizon 5.50.1 to 5.52.0, reverb 1.12.0 to 1.14.0, predis 3.7.0 to 3.8.0, pail 1.2.7 to 1.3.0; majors available but not required (laravel 13, livewire 4, tinker 3, phpunit 13). Livewire 3.8.11 had no advisory in the audit output.
- Related: `laravel/tinker` is in `require` (production) in `composer.json:13` rather than `require-dev` (Low, Info): ship `--no-dev` on production and keep it dev-only.

### AUTHN-17  Broadcast channels and Reverb
- Severity: Low. Confidence: High. Status: PARTIAL. PT: PT-AUTH-05, PT-INF-09.
- Evidence: `routes/channels.php:7,10,13`. `App.Models.User.{id}` (owner only) and `platform.health` (platform + permission) are correct. `tenant.{tenantId}.ops` authorizes any active staff of the tenant (`:10`) regardless of permission, so a low-privilege staff user can subscribe to all ops events (`application_submitted`, `payment_status_updated`, `disbursement_status_updated`, `complaint_received`, ...). Payloads are identifiers/labels only (`app/Events/TenantBroadcastEvent.php:9-12`; example payload `application_no` + product at `ApplicationService.php:198`), so exposure is metadata. `broadcasting/auth` is in the `web` group (CSRF and MFA enforced; unauthenticated callers get 403 from Laravel's channel authorization). `config/reverb.php:85` `allowed_origins => ['*']`; `:92` Reverb rate limiting disabled by default; `.env.example` `REVERB_SCHEME=http`; CSP `connect-src` allows both `ws://` and `wss://` (`SecurityHeaders.php:56`).
- Fix: restrict `allowed_origins` to the app hostnames, enable Reverb rate limiting, require TLS (`wss`) in production, and consider per-permission channels (`tenant.{id}.ops.approvals`, etc.).

### AUTHN-18  OTP design gaps
- Severity: Low. Confidence: High. Status: PARTIAL. PT: PT-KYC-01.
- OTP is a bcrypt-hashed, single-use (`OtpService.php:55`), 5-minute (`TenantSettings.php:44`), purpose + identifier bound code. Gaps: not bound to the session or entity (an `esign` OTP issued for application A verifies for application B within 5 minutes, `Customer/Applications/Show.php:119,134`, same `identifier+purpose`); `registration` purpose is shared by the Onboarding re-send (`Customer/Onboarding.php:116`) and the register screen; attempts race (AUTHN-07). Passwords have no breached-password check (`AuthService.php:88` uses `Password::min()->mixedCase()->numbers()->symbols()` without `->uncompromised()`) and no history rule.
- Fix: include the entity id or document hash in the OTP purpose (`esign:{application}`), add `uncompromised()` or a local deny-list.

### AUTHN-19  Registration squatting / unverified accounts can sign in
- Severity: Low. Confidence: High. Status: NEEDS DECISION. PT: PT-AUTH-01.
- `OnboardingService::register` (`OnboardingService.php:36-58`) creates an active user and customer for any mobile before the OTP is verified; the real owner then gets "already registered". The unverified account can sign in (`AuthService::verifyCredentials` never checks `mobile_verified_at`); wallet activation and onboarding do check it (`Onboarding.php:73`, `WalletService.php:81`), which limits impact. Decide whether unverified registrations should expire, be hidden from the duplicate check, or be purged.

### AUTHN-20  Misc ops observations
- Severity: Info/Low. `storage/` and `bootstrap/cache` are mode 0777 and `.env` is 0664 (world-readable) on this host (`stat`); fine for a dev laptop, not for any shared server (PT-INF-09). `public/storage` symlink is absent and `DOCUMENTS_DISK=private` with `serve=false` (`config/filesystems.php:36-41`), so uploads are not web-reachable. `config/livewire.php:72` preview mimes include `svg` for temporary-upload previews (signed URLs, low). `storage/logs/laravel.log` (72 KB) contains no OTP, bearer, CNIC or password strings (grep counts 0). No debug/test routes, `phpinfo`, Telescope or Debugbar found (grep of `routes/`, `app/`, `composer.json`; Pail is dev-only).

---------------------------------------------------------------------------------------------------
## 2. ROUTE / MIDDLEWARE INVENTORY (269 routes)

Global/web stack: Laravel defaults + `TrustProxies` (no proxies trusted) + `HandleCors` (no `config/cors.php`, so no CORS headers; PASS) + `web` group (`StartSession`, CSRF except `webhooks/*`) + appended `SetTenantContext`, `TrackDevice`, `RequireMfa`, `SecurityHeaders` (`bootstrap/app.php:17-22`). `api` group prepends `ApiContext`; no session/CSRF.

| Group | Routes | Middleware | Permission/MFA/notes | Flag |
|---|---|---|---|---|
| Public web | `/`, `/t/{tenant}`, `/t/{tenant}/staff` (redirect), `/t/{tenant}/vendor-request`, `POST /locale/{locale}` | web | public by design; vendor-request has in-component limiter 3/h (`VendorRequest.php:47`) | OK |
| Guest auth pages (`guest`) | `/login`, `/platform/login`, `/t/{t}/login`, `/t/{t}/register`, `/t/{t}/forgot-password` | web + RedirectIfAuthenticated | limits are inside components only (AUTHN-06/07); no route throttle | AUTHN-01, 06, 07 |
| Authenticated, no type | `POST /logout`, `/account/password`, `/account/mfa*` (verify and setup POST `throttle:10,1`), `/documents/{document}` | web + auth | MFA runs (RequireMfa) but there is no `EnsureUserType`, so suspended-account logout is not applied; `documents.show` authorizes in the controller (other audit area) | note |
| Guarantor sign | `/t/{t}/guarantor-sign/{signatureRequest}` | web + `signed` + `throttle:30,1` | signed link + OTP | OK |
| Webhooks | `POST /webhooks/{tenant}/{provider}` | web + `throttle:webhooks` (300/min/IP) | CSRF-exempt (`bootstrap/app.php:34`); HMAC `hash_equals` in `CallbackProcessor.php:30`, signature key falls back to an APP_KEY-derived secret (`PaymentOrchestrator.php:338`) | OK (detail in another area) |
| Customer `/app/*` (18 + `/pay` + 7 wallet) | 26 | web + auth + `type:customer` (+ `feature:wallet` for 7; `throttle:money` on `/pay`) | no permission keys; ownership checked in components (other area). 0 of the customer components contain a permission/authorize call | `type:` is not re-applied on Livewire updates (AUTHN-04) |
| Vendor `/vendor/*` | 10 | web + auth + `type:vendor` + `feature:vendor_portal` | no permission keys; 0 of 10 Livewire components and 1 of 1 controller call authorize/need; scoping must come from queries (other area) | flag for IDOR agent |
| Ops `/ops/*` | 70 (+ redirect) | web + auth + `type:staff` (+ `feature:lms` 16, `fms` 23, `wallet` 4, `staff_lending` 2) | permission keys checked in component `mount()`: verified that every ops component bound to a route contains a `need()/authorize` guard in mount (script over route list). No route-level `can:` middleware (defense-in-depth gap, not a bypass) | OK, see AUTHN-04 |
| Platform `/platform/*` | 10 | web + auth + `type:platform` | MFA mandatory for all platform users (`Mfa.php:37-39`); components guard in mount | login limiter IP-only (AUTHN-06) |
| Mobile API `/api/v1/auth/*` (guest) | 11 | api + `throttle:api` + `throttle:api-auth` (+ `api-otp` on register/resend/forgot) | per-IP and per-account limits (`AppServiceProvider.php:36-38`); lockout via `verifyCredentials` | OK |
| Mobile API authenticated | 92 | api + `throttle:api` + `AuthenticateApiToken` (+ `RequireFeature:dfs|wallet`, money `throttle:money`) | bearer + device-bound token, 256-bit random, hashed at rest, rotating refresh with reuse detection, status check each request (`AuthenticateApiToken.php:134-138`) | OK (`X-Device-Id` is client-supplied; fine for token binding) |
| Broadcasting | `GET|POST /broadcasting/auth` | web | channel closures authorize (AUTHN-17) | OK |
| Livewire | `POST /livewire/update` (no throttle), `POST /livewire/upload-file` (`throttle:60,1`), `GET /livewire/preview-file/{f}` (signed), `/livewire/livewire.js` | web | `type:`/`feature:` not persistent | AUTHN-04 |
| Horizon | 22 under `/horizon` | `horizon` group (`web`) + Horizon `Authenticate` | gate: platform + `platform.health.view`, but open when `APP_ENV=local` | AUTHN-15 |
| Health | `GET /up` | none | info only | OK |

No ops/platform route lacks `auth` + `type`; no `test`, `debug`, `phpinfo` or Telescope routes exist.

---------------------------------------------------------------------------------------------------
## 3. VERIFIED PASS controls
- Passwords hashed with bcrypt, rounds env-driven (`BCRYPT_ROUNDS=12`), `'password' => 'hashed'` cast (`app/Models/User.php:45`); all 289 dump hashes are bcrypt.
- Session regenerated on login (`AuthService.php:27`, `Register.php:93-95`) and invalidated plus CSRF token regenerated on logout (`SessionController.php:19-20`); POST-only logout (`routes/web.php:23`).
- Tenant suspension logs users out and invalidates the session (`SetTenantContext.php:35-39`); revoked device logs out (`TrackDevice.php:18-22`).
- CSRF applied on all web routes except `webhooks/*` (`bootstrap/app.php:34`); no CORS config (no cross-origin exposure).
- Customer password-reset flow: OTP to registered mobile, same page response for unknown numbers except the 30 s message (AUTHN-07), OTP single-use and 5-minute TTL (`OtpService.php:55`, `TenantSettings.php:44`).
- MFA: TOTP RFC 6238 implementation with +/-1 window and replay protection via `mfa_last_timestep` (`Totp.php:42-57`, `Mfa.php:135-137`); secrets encrypted at rest (`Mfa.php:104`); recovery codes bcrypt-hashed, single-use (`Mfa.php:120,144-153`); `RequireMfa` applies to every web request including Livewire (403) (`RequireMfa.php:16-37`); verification limited to 5 failures per 5 minutes plus `throttle:10,1` (`MfaController.php:65-72`, `routes/web.php:28,30`); undecryptable secret fails closed (`Mfa.php:85-98`). All platform users require MFA (`Mfa.php:37-39`).
- `hasPermission/hasAnyPermission` require `status === Active` (`User.php:118-126`), so suspended staff lose all permissions immediately.
- Mobile API tokens: 256-bit random, SHA-256 at rest, 15-min access tokens, single-use rotating refresh with family revocation on reuse, device and tenant binding, per-request status/tenant check (`ApiTokenService.php:23-127`, `AuthenticateApiToken.php:104-147`). Registration/device-verify use encrypted expiring tenant-bound tokens (`AuthController.php:90-106,151-153`). Biometric login uses a device-held key and server challenge with rate limit (`AuthController.php:310-333`).
- Broadcast channel closures for user and platform channels are correct (`routes/channels.php:7,13`); tenant channel checks tenant and active status (`:10`).
- Webhook route fixes tenant by URL, HMAC check with `hash_equals` and inbox de-duplication (`WebhookController.php:11-24`, `CallbackProcessor.php:30,43`).
- CSP is nonce-based with `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'self'`, plus XFO, nosniff, Referrer-Policy, Permissions-Policy and HSTS on HTTPS/production (`SecurityHeaders.php:30-45,59-71`); `unsafe-eval` is documented and required by Livewire's Alpine (`:13-16`).
- Secrets: `.env`, `storage/logs`, `storage/app/private`, `bootstrap/cache`, `public/storage`, `public/build` ignored (`.gitignore`, verified with `git check-ignore`); no secrets in `.env.example` (key-length check) or in git history (revision grep); private document disk is not served (`config/filesystems.php:36-41`); `laravel.log` has no OTP/CNIC/token strings.
- Horizon app gate itself is least-privilege (`HorizonServiceProvider.php:78-80`); no Telescope/Debugbar installed; `X-Powered-By` removed (`SecurityHeaders.php:30-31`).
- Tenant context is derived from user or validated entry code and the user table is tenant-scoped (`SetTenantContext.php:27-40`, `User.php:51-56`); registrant tokens in the API are tenant-checked.
- Login failures are audited with masked login (`AuthService.php:51,64,67`).

---------------------------------------------------------------------------------------------------
## 4. NEEDS DECISION
1. Production topology: reverse proxy/LB addresses and public hostnames (for `trustProxies`, `trustHosts`, HSTS, Secure cookies).
2. Session policy: idle and absolute timeouts per role, whether remember-me is allowed for staff/platform, and re-authentication triggers for high-risk actions (SOW gives no figures).
3. Scope of "internal and administrative users" for MFA and device binding (SOW 6.4): all staff? vendor users? customer web (currently password only; mobile has new-device OTP)?
4. Whether CNICs/mobiles in `amcl.sql` and the seeded data are synthetic, who has had access to the GitHub remote, and whether the `APP_KEY` used for the dump is still in use.
5. Unverified registrations: expire, purge or block duplicates (AUTHN-19); whether "mobile already registered" disclosure is acceptable.
6. Customer password-reset policy: should a reset also end all web/mobile sessions (recommended) and notify the user?
7. Who may reset MFA for tenant admins and platform users (no process exists).

---------------------------------------------------------------------------------------------------
## 5. NOT EXAMINED / COULD NOT VERIFY
- Web server/nginx/Apache/PHP-FPM config, TLS, WAF, actual network exposure of DB/Redis/Reverb/Horizon, OS users and file permissions on any deployed host (only the dev box was inspected).
- Live exploitation: nothing was run against the app (read-only audit); AUTHN-01, 04, 11 are from code reading and Livewire vendor source, and should be confirmed with the suggested tests.
- Whether customer and vendor Livewire actions check `user->status` before money-moving actions (AUTHN-04 impact scope); tenant/IDOR scoping of customer and vendor screens (other audit areas).
- Authorization inside every ops Livewire action (I verified a guard exists in each routed component's file and `mount`, not each action).
- `DocumentController`, `AuditExportController`, receipts and KYC provider calls (other areas).
- The mobile app (`/var/www/html/amcl-mobile`), CSP behaviour in real browsers, Reverb runtime, queue worker security.
- Whether the encrypted blobs in `amcl.sql` decrypt with the current `APP_KEY` (not attempted).
- Did not read `.env` secret values, and did not run `php artisan test`, tinker, migrations or any cache-writing command.
