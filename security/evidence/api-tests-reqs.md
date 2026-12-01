# Audit area: api-tests-reqs (mobile REST API, existing tests, requirements traceability)

Read-only. Nothing was run (no tests, no artisan besides reading files). Scope files read in full: routes/api.php, bootstrap/app.php,
app/Http/Controllers/Api/V1/Customer/* (10 files), app/Http/Middleware/Api/*, ApiTokenService, OtpService, Present (partial), DocumentStore,
RecordAccess::canDownload, WebhookController/DocumentController/AuditExportController/ReceiptController, tests/TestCase.php, phpunit.xml,
AuthApiTest, parts of CustomerFlowsApiTest/SecurityHardeningTest/WalletLedgerTest, docs (traceability, decisions, limitations, readiness, modules, testing), SOW.txt,
amcl-mobile src/services/api/client.ts, storage/secureStore.ts, config/env.ts, AndroidManifest, network_security_config, Info.plist, build.gradle.

---------------------------------------------------------------------------------------------------
## 1. FINDINGS

### API-01  OTP returned in API responses; gated only on a global flag (no tenant, no production guard)  -- High (conditional on deployment) / Conf High / FAIL
- Files: app/Services/Identity/OtpService.php:35 (`return config('integrations.demo_mode') ? $code : null`), AuthController.php:67-70 (`demoOtp`) used at :91,:116,:153,:198,:228;
  WalletController.php:289 (pin reset); ApplicationController.php:299 (e-sign OTP); AccountController.php:292 (contact change). .env has AMCL_DEMO_MODE=true (local); .env.example:65 also `true`.
- Precondition: AMCL_DEMO_MODE=true on the instance serving the API (the mobile app's release URL is https://financing.sadamhussain.com/api/v1 - amcl-mobile/src/config/env.ts:13-15, and docs/DEMO_CREDENTIALS.md lists the same host).
- What happens: `POST /api/v1/auth/password/forgot {mobile}` (unauthenticated, header X-Tenant-Code) returns `data.demo_otp`; `POST /auth/password/reset {mobile,otp,password}` then sets a new password => takeover of any customer account by mobile number (new device still needs an OTP, which login also returns as demo_otp). Same for registration, new-device OTP, wallet-PIN reset (needs password too), e-sign OTP (possession-of-phone proof is void), contact change.
  The flag is global: Simulation::enabled() additionally requires tenant.is_demo (Simulation.php:14-24) but OtpService does not, so a non-demo tenant on a demo-mode instance still leaks OTPs. Mfa.php:174/183 and ResetDemoEnvironment.php:28 do check `app()->isProduction()`; OtpService does not.
  Also differential: forgotPassword returns demo_otp only when the user exists (AuthController.php:225-228) => enumeration in demo mode.
- Root cause: demo convenience coded as "return the secret to the caller" with a single env flag, no production kill-switch.
- Fix: in OtpService::issue return the code only if `config('integrations.demo_mode') && !app()->isProduction() && tenant.is_demo`; refuse to boot (AppServiceProvider) when APP_ENV=production and AMCL_DEMO_MODE=true; never put demo_otp in /auth/password/forgot response for guest endpoints at all (deliver through the simulated-SMS inbox the UI already has).
- Test: feature test with demo_mode=true + tenant.is_demo=false asserting no `demo_otp` key on every OTP endpoint; test that production env + demo_mode throws at boot.   PT: PT-KYC-01, PT-AUTH-01

### API-02  Client-presentation mode hides the simulation while the backend is a pure simulator and still shows OTPs  -- Medium / Conf High / NEEDS DECISION
- Files: amcl-mobile/src/config/env.ts:42-47 (`hideDemoNotices: true`; "OTPs are still shown"), src/services/api/client.ts:107-124 (strips "(simulated)/(demo data)/DEMO" from server text); uncommitted diffs in /var/www/html/amcl (config/integrations.php `show_demo_banner` default false; .env.example `AMCL_SHOW_DEMO_BANNER=false`; resources/views/components/demo-banner.blade.php).
- What: all money movement (Raast, 1Bill, wallet top-up "success" scenario instantly credits), NADRA, e-sign are simulated (IntegrationManager.php:39-42 blocks live), yet the production-URL app build and web banner suppress every label. Users can believe real money moved / identity was really verified; mobile UI text claims "Your data is stored in Pakistan" (ur.app.json:113) with no hosting evidence.
- Impact: consumer-protection / SECP conduct and misrepresentation risk; combined with API-01 a public ATO surface that looks like production.
- Fix/decision: owner must decide whether this build is a demo (then label + isolate, never real customer data) or production (then live adapters + demo mode off). Record in docs/DECISIONS.md.   PT: PT-INF-09

### API-03  Committed secrets/credentials material: shared demo password, shared static TOTP key and PIN in git, plus a DB dump  -- High (if the hosted host is reachable with these accounts) / Conf Med / FAIL
- Files: docs/DEMO_CREDENTIALS.md:1-8 (password `<demo-password>` for every demo account, wallet PIN, shared TOTP setup key for all privileged demo staff and platform admins, login URL https://financing.sadamhussain.com/platform/login), database/seeders/Demo/DemoCredentials.php:16-18, config/security.php:17 (`demo_secret` literal), amcl.sql (11.6 MB phpMyAdmin dump tracked in git since commit fc8a015: 414 bcrypt hashes, users, sessions row, integration_settings rows, tenants).  git ls-files shows .env is NOT tracked and no private keys/tokens were found by grep outside amcl.sql (credentials column is Crypt-encrypted; APP_KEY not in repo).
- Impact: if the hosted instance was seeded by amcl:demo-reset, anyone with repo access (or leaked repo) has platform-admin + approver logins incl. MFA. The TOTP demo secret only auto-enrols when demo_mode && !production (Mfa.php:174), so it depends on API-01's deployment fact.
- Fix: remove amcl.sql and DEMO_CREDENTIALS.md from git history (filter-repo), regenerate on demand into an untracked path, per-seed random passwords/TOTP, rotate anything that ever lived on the hosted instance.   PT: PT-INF-02

### API-04  Account-existence enumeration via OTP cooldown on password-forgot and registration  -- Low / Conf High / FAIL
- AuthController.php:220-228: `$user ? $this->otp->issue(...) : null`; OtpService.php:19-25 throws DomainException "Please wait 30 seconds" only when an OTP row exists. Two POSTs to /auth/password/forgot within 30 s: 200 for unknown mobile, 422 for a registered mobile. Throttle api-otp (5/min/IP, 10/h per mobile|ip - routes/AppServiceProvider.php:38) still allows ~2 probes/min/IP. Also /auth/register returns "This mobile number is already registered" (OnboardingService.php:41) and login of a locked account says "Account locked..." (AuthService.php:57-58) vs generic message. Unknown-user login returns before Hash::check (AuthService.php:50-53) - timing oracle.
- Fix: always create/swallow the cooldown for non-existent identifiers (shadow rows), generic registration error for existing mobile, uniform lock message, dummy Hash::check.  Test: assert identical status+body for known/unknown on 2 consecutive calls.   PT: PT-AUTH-01, PT-TEN-06

### API-05  Registration token is a replayable bearer for 30 min and skips OTP once the mobile is verified  -- Low / Conf High / FAIL
- AuthController.php:119-132: if `mobile_verified_at` is already set the OTP step is skipped (`:123`), device is created and marked trusted (`is_trusted=true`), full token pair issued. `registration_token` (Crypt, exp 30 min, :90) is not single-use. Anyone who obtains that token (app log, proxy) mints sessions with no password/OTP and bypasses the new-device OTP.  Fix: store a nonce server-side and consume it; require OTP always.   PT: PT-AUTH-02, PT-KYC-01

### API-06  Mobile number squatting at registration (unverified account created before OTP)  -- Low / Conf Med / PARTIAL
- OnboardingService.php:41-58 creates an Active user+customer with attacker-chosen password/name/email before the OTP is verified (AuthController.php:81-91); the real owner then gets "already registered". Recovery exists via forgot-password (OTP to the real phone) but the squatter's name/email stay on the customer/CIF record, and SMS-bombing of any number is possible (api-otp throttle only).  Fix: keep registrants in a pending table; create the user at verify time.

### API-07  Contact-change (login mobile/email) and cooling-off waiver need only the session, not password/PIN re-auth  -- Medium / Conf Med / PARTIAL
- AccountController.php:279-297 (startContactChange/confirmContactChange: OTP goes to the NEW contact, which an attacker with a stolen session controls) then forgot-password => takeover; notification to old contact is sent but not blocking. ApplicationController.php:333 waiveCoolingOff has no step-up. In contrast PIN reset (WalletController.php:269-290) requires password+OTP.  Fix: require current password (or wallet PIN) on contact-change start, and a delay/old-contact confirmation; step-up for waiver.   PT: PT-KYC-06

### API-08  Customer can raise a wallet's daily limit up to the tenant default even when ops lowered it / wallet is restricted  -- Low-Medium / Conf High / NEEDS DECISION
- WalletController.php:307-318: rejects only `new > current AND new > default_daily_limit`; docs comment says "raising needs the institution". No wallet-status gate (myWallet() not usable()). Ops-imposed lower limit on a flagged wallet can be undone from the app. Fix: customer may only decrease; raise via ops request.  Test: ops sets limit 5k, customer PUT /wallet/limits 40000 => 422.   PT: PT-PAY-18

### API-09  Idempotency key not bound to request payload  -- Low / Conf High / PARTIAL
- ApiController.php:55-64 builds `api:{user}:{action}:{uuid}`; WalletService.php:426,467,535 return the existing transaction for a seen key without comparing amount/recipient/PIN; the key lookup happens before verifyPin. Same-key/different-body silently returns the old result (no financial duplication - good, and tested at CustomerFlowsApiTest:86-89) but hides client bugs and a replay returns data without PIN.  Fix: store a request fingerprint, 409 on mismatch.   PT: PT-PAY-03

### API-10  Input edge cases that become HTTP 500 / unbounded query  -- Low / Conf Med / FAIL
- `amount` validated as `numeric` (accepts "1e3") then Money::of() throws InvalidArgumentException (Money.php:24) => generic 500 + report() (bootstrap/app.php:68). Controllers: FinancingController.php:49 (pay), WalletController topUp/transfer/withdraw/merchant, ApplicationController termsData.
- `per_page` unvalidated in FinancingController.php:129 and ApplicationController.php:42: `min(50,(int)x)` allows negative => LIMIT -n SQL error (500). Other lists unpaginated: /documents, /loans, /complaints, /bills (take(20) OK). No error leaks (JSON handler hides internals - verified), so this is availability/noise only.   Fix: `numeric` -> `regex:/^\d+(\.\d{1,2})?$/`, per_page `integer|min:1|max:50`.   PT: PT-PAY-02, PT-INF-10

### API-11  No trusted-proxy configuration; IP-keyed throttles and audit IPs depend on topology  -- Low / Conf Low / NEEDS DECISION
- bootstrap/app.php has no trustProxies(); `$r->ip()` is used for throttle keys (AppServiceProvider.php:31-39), audit `ip`, e-sign evidence. Behind a CDN/LB all clients share one bucket (self-DoS at 20 auth req/min) or, if later set to '*', X-Forwarded-For becomes spoofable. Confirm deployment path.  Also: 429 from the custom renderer drops Retry-After (bootstrap/app.php:60).

### API-12  Mobile client posture  -- Low / Conf High / PARTIAL (documented)
- Tokens memory-only; installation id + last-login mobile in Keychain WHEN_UNLOCKED_THIS_DEVICE_ONLY (secureStore.ts:1-47) - PASS. AsyncStorage holds only locale/tenant/biometric flag (preferences.ts). No certificate pinning by decision (network_security_config.xml:1-4; SECURITY_FINDINGS F-04) - accept/NEEDS DECISION. Release build falls back to debug signing key when upload key missing (android/app/build.gradle:107-111) and a 95 MB TPay.apk sits in the repo root (not in a git repo; check it is not the distributed artifact). X-Device-Risk header (rooted/hooked) is sent (client.ts:60) but is never read by the server (grep app/ = 0 hits) so integrity signals have no enforcement. X-Device-Id is a client-chosen id, so "device binding" is a second bearer secret (AuthenticateApiToken.php:35-37), not hardware attestation (Play Integrity/App Attest = BD-07, not implemented).

### API-13  Audit CSV export has no formula-injection neutralisation  -- Low / Conf Med / FAIL
- app/Http/Controllers/Ops/AuditExportController.php:30-37 writes actor name, reason, json values via fputcsv with no `=,+,-,@` prefixing. Permission check present (:14) and the export is audited (:20). Other CSV exports in Livewire (Reports, Customers, Loans) not exhaustively reviewed.   PT: PT-OPS-08, PT-AUTH-10

### TST-01  No API-level or web rate-limit tests, no lockout test, no throttle assertions  -- Medium / Conf High / FAIL (coverage gap)
- grep for 429/RateLimiter/throttle in tests/ = 0 hits. AuthApiTest::test_wrong_password_is_generic_and_locks_out never actually asserts a lockout (only identical message + no api_sessions).  PT-AUTH-01, PT-INF-06 uncovered.

### TST-02  No CI, no static analysis, no dependency scanning  -- Medium / Conf High / NOT IMPLEMENTED
- No .github/, .gitlab-ci.yml, phpstan/larastan, pint.json (laravel/pint is a dev dep only, composer.json:20), no composer-audit/npm-audit script (composer.json scripts), no pre-commit. SOW §1.2 requires "automated CI pipeline ... dependency/security checks". I did not run `composer audit` (brief). Versions seen in composer.lock: laravel/framework v12.70.1, livewire v3.8.11, horizon v5.50.1, reverb v1.12.0.   PT-INF-04 uncovered.

### TST-03  Test-DB guard exists but is partial; smoke suite can run against dev DB by design  -- Low / Conf High / PARTIAL
- tests/TestCase.php:19-29 throws unless the DB name contains "test" - but only for classes using RefreshDatabase (all 25 DB test classes do, via traits/parents; verified list). composer.json "test" script runs config:clear first. phpunit.xml sets DB_DATABASE=amcl_test without force="true" (an exported DB_DATABASE env var wins; guard still catches it for RefreshDatabase tests). str_contains('test') is lax (e.g. `latest_prod` passes).  tests/Smoke/SeededCrawlTest.php has no RefreshDatabase and is intentionally run with DB_DATABASE=amcl against seeded dev data (crawls GETs incl. state-changing GETs such as notifications/"viewed" marks) - not a wipe risk but writes to dev DB. The older failure mode (cached config) is now guarded.
- Fix: assert `/_test$/`, add `force="true"` to DB_* env entries, make Smoke refuse when APP_ENV=production.

### TST-04  Several controls are tested only at service level, or sequentially  -- Low / PARTIAL
- Forged webhook signature tested via CallbackProcessor::process (WalletLedgerTest.php:72-77), never through POST /webhooks/{tenant}/{provider}; no stale-timestamp test (payload has none). "Competing debits" test is sequential (WalletLedgerTest.php:146-165); true parallelism is a manual script (scripts/concurrency_check.php, not in CI). No malicious-upload, SSRF/path-traversal, queue-replay, cache/broadcast leakage, formula-injection, refund, deceased/freeze, contact-window-for-reminders tests.

### REQ-01  Docs overstate / are stale vs code  -- Low / Conf High / PARTIAL
- docs/KNOWN_LIMITATIONS.md:7 and DECISIONS D-016 say staff MFA "not enforced"; code enforces TOTP for platform + privileged staff by default (config/security.php:11, RequireMfa, tested SecurityHardeningTest). Docs also say guarantors cannot self-sign remotely; routes/public.php:11-13 + QaFixes h6 implement a signed-link guarantor flow. Conversely DFS 6.5 is ticked ✅ but call recording is fabricated: ServicingService.php:135-137 auto-creates `REC-SIM-xxxx` when none supplied, and `contacted_party` is self-declared by the agent (:124); reminder SMS/WhatsApp (ServicingService.php:73-97) are not window-gated. DFS 1.2 says 12+ products but seeder has 8 per tenant (DemoCatalog.php:46-60; sewing-machine product missing).

(Not duplicated here: wallet/payment/GL internals - other areas.)

---------------------------------------------------------------------------------------------------
## 2. VERIFIED PASS controls (file:line)
- Bearer tokens: 256-bit random, only SHA-256 stored, 15 min access / 30 d refresh (ApiTokenService.php:25-45; TenantSettings.php:62-63).
- Refresh rotation, single-use, reuse => whole family revoked + audited (ApiTokenService.php:76-107); old access token dies at refresh (ApiSession::isLive).
- Token bound to device installation + tenant header must match token tenant; tenant active/user active/customer-type rechecked every request; user is loaded after tenant context (AuthenticateApiToken.php:31-66).
- Tenant context for authenticated API comes only from the token (never the header) (AuthenticateApiToken.php:43-52); guest header validated by regex and active status (ApiContext.php:37-44). Route binding runs after api.auth (bootstrap/app.php:28-29).
- Ownership: every record resolved through `own()`/customer-scoped queries -> 404 (ApiController.php:47-51; FinancingController.php:21-23,102; AccountController.php:134-ish complaint/own; wallet txn by wallet_id WalletController.php:216-220; documents canDownload RecordAccess.php:84-97). Cross-customer/tenant 404 tested (CustomerFlowsApiTest.php:141-159).
- Feature entitlements on dfs/wallet groups (routes/api.php:48,87; RequireFeature.php).
- Money endpoints: required UUID Idempotency-Key namespaced per user+action (ApiController.php:55-64), `throttle:money` 20/min per user, PIN verified server-side, recipients resolved server-side (merchant_code, bank_account owned, mobile lookup tenant-scoped, masked name) - WalletController.php:96-138,171-191.
- Server computes quotes/instalments/amount caps (ProductController.php:41-57; FinancingController.php:59-70); amount limited by per_transaction_limit.
- Error rendering: custom JSON handler for api/* maps everything to stable codes, 500 is generic (bootstrap/app.php:41-70), tested (AuthApiTest.php:186-193) even with APP_DEBUG=true.
- Uploads: `mimes` + finfo MIME check + 5 MB cap, random uuid name on private disk under tenant dir, owner-in-tenant assertion (DocumentStore.php:28-52); download: no-store, nosniff, CSP default-src 'none', sanitized filename, audited (AccountController.php:96-110).
- Biometric login: device-bound RSA public key, server challenge single-use (Cache::pull), 2 min, rate-limited, never authorises payments (AuthController.php:239-318; tested AuthApiTest.php:156-181).
- Password reset/change revoke other sessions (AuthController.php:241; AccountController.php:358-364); PIN reset needs password + OTP + revokes other sessions (WalletController.php:269-298).
- OTP: hashed, 5 attempts, expiry, purpose + tenant scoped, 30 s resend cooldown (OtpService.php:19-60).
- Security headers/no-store on API responses (ApiContext.php:56-58). CORS: framework default config/cors.php paths api/*, origins *, no credentials - acceptable for bearer-only API (vendor/laravel/framework/config/cors.php:18-24); no project override.
- Versioned prefix /api/v1, forced-upgrade 426 and maintenance 503 (ApiContext.php:62-76).
- Test DB guard in TestCase and composer test script (TestCase.php:19-29; composer.json:46-49).
- AuditLog append-only at model layer (AuditLog.php:20-23); audit export permissioned+audited (AuditExportController.php:14,20).
- Mobile: tokens never persisted; Keychain WHEN_UNLOCKED_THIS_DEVICE_ONLY; HTTPS-only in release, cleartext off (network_security_config.xml; Info.plist ATS NSAllowsArbitraryLoads=false); allowBackup=false (AndroidManifest:22); contacts/media/storage permissions removed (AndroidManifest:11-15); screenshots/jailbreak signal modules present; agreement HTML rendered in WebView with JS disabled (ApplicationScreens.tsx:522).

---------------------------------------------------------------------------------------------------
## 3. API INVENTORY (routes/api.php, prefix /api/v1; every route also gets group throttle `api` = 120/min keyed by IP (user not yet resolved), ApiContext middleware, JSON errors)
Auth column: G = guest (needs X-Tenant-Code), T = bearer + X-Device-Id (api.auth). Data class: PII, FIN (money), AUTH (credentials/OTP), DOC, PUB.

| Method | Path | Extra throttle | Auth | Purpose | Data |
|---|---|---|---|---|---|
| GET | /tenants | - | none | institution picker | PUB (all active tenant codes) |
| GET | /config | - | none | app config, demo_mode flag, scenarios | PUB |
| POST | /auth/register | api-auth(20/min IP; 5/min path+login+tenant+IP), api-otp(5/min IP,10/h) | G | create customer+user, issue OTP | AUTH/PII |
| POST | /auth/register/resend-otp | api-auth, api-otp | G (registration_token) | resend OTP | AUTH |
| POST | /auth/register/verify | api-auth | G (registration_token) | verify OTP, trust device, tokens | AUTH |
| POST | /auth/login | api-auth | G | password login; new device -> OTP challenge | AUTH |
| POST | /auth/login/verify-device | api-auth | G (challenge_token) | OTP -> tokens | AUTH |
| POST | /auth/login/resend-otp | api-auth, api-otp | G (challenge_token) | resend device OTP | AUTH |
| POST | /auth/refresh | api-auth | G (refresh_token+installation_id) | rotate tokens | AUTH |
| POST | /auth/password/forgot | api-auth, api-otp | G | send reset OTP | AUTH |
| POST | /auth/password/reset | api-auth | G | OTP + new password | AUTH |
| POST | /auth/biometric/challenge | api-auth | G | challenge nonce | AUTH |
| POST | /auth/biometric/login | api-auth + custom 5 fails/15min per installation | G | signature login | AUTH |
| POST | /auth/logout | - | T | revoke token family | AUTH |
| POST/DELETE | /auth/biometric | - | T | enrol/disable biometric key (password) | AUTH |
| GET | /me ; /home | - | T | profile+wallet summary; home | PII/FIN |
| PUT | /me/locale | - | T | language | PUB |
| GET | /onboarding | - | T | wizard state (own CNIC full pre-KYC) | PII |
| PUT | /onboarding/personal, /address, /kin | - | T | KYC data | PII |
| POST | /onboarding/documents | - | T | CNIC/selfie upload (10 MB image) | DOC |
| POST | /onboarding/consents | - | T | consents | PII |
| POST | /onboarding/verify | 10/min | T | run simulated e-KYC | PII |
| GET | /products, /products/{id}, /products/{id}/vendors, /products/{id}/vendors/{v}/items | feature:dfs | T | catalogue | PUB |
| POST | /products/{id}/quote | feature:dfs | T | server-side quote | FIN |
| GET/POST | /applications ; GET/PUT /applications/{id} | feature:dfs | T | list/create/show/update draft | PII/FIN |
| POST | /applications/{id}/guarantors ; DELETE .../guarantors/{g} | feature:dfs | T | guarantor (CNIC) | PII |
| POST | /applications/{id}/documents | feature:dfs | T | upload (5 MB) | DOC |
| POST | /applications/{id}/submit, /resubmit, /withdraw, /reapply, /cancel, /waive-cooling-off | feature:dfs | T | state transitions via services | FIN |
| POST | /applications/{id}/objections/{o}/respond | feature:dfs | T | respond + optional file | DOC |
| POST | /applications/{id}/kfs/acknowledge | feature:dfs | T | KFS ack | FIN |
| GET | /applications/{id}/signatures/{s}/document | feature:dfs | T | agreement HTML | DOC |
| POST | /applications/{id}/sign/otp | feature:dfs, api-otp | T | e-sign OTP | AUTH |
| POST | /applications/{id}/sign | feature:dfs, 10/min | T | e-sign | FIN/AUTH |
| GET | /loans, /loans/{id}, /loans/{id}/pay, /repayments, /repayments/{id}, /repayments/{id}/receipt | feature:dfs | T | financing + receipts | FIN |
| POST | /loans/{id}/payments | feature:dfs, money(20/min user) + Idempotency-Key + PIN(wallet) | T | repay | FIN |
| POST | /repayments/{id}/inquire | feature:dfs (no extra throttle) | T | provider status | FIN |
| POST | /repayments/{id}/simulate ; /wallet/transactions/{id}/simulate | feature | T | demo-only fake callback (403 unless Simulation::enabled) | FIN |
| GET | /wallet, /wallet/billers, /wallet/bills, /wallet/merchants, /wallet/bank-accounts | feature:wallet | T | wallet data | FIN/PII |
| POST | /wallet/activate | feature:wallet | T | activate | FIN |
| POST | /wallet/top-ups, /transfers, /withdrawals, /bills/pay, /merchant-payments | money 20/min + Idempotency-Key + PIN | T | money movement | FIN |
| POST | /wallet/transfers/lookup | own limiter 10/min/user | T | recipient lookup (masked) | PII |
| POST | /wallet/bills/inquiry (20/min), /wallet/merchants/lookup (30/min) | | T | inquiry | FIN |
| POST | /wallet/transactions/{id}/inquire | feature | T | provider status | FIN |
| PUT | /wallet/pin (10/min); POST /wallet/pin/reset (api-otp + 5/15min); POST /wallet/pin/reset/confirm (10/min) | | T | PIN | AUTH |
| PUT | /wallet/limits | - | T | daily limit (API-08) | FIN |
| POST/DELETE/POST | /wallet/bank-accounts (10/min), /{id}, /{id}/default | | T | link IBAN (own) | PII/FIN |
| GET | /transactions, /transactions/{id} | - | T | wallet history | FIN |
| GET/POST | /documents (POST 20/min), /documents/{id}/file | | T | list/upload/download | DOC |
| GET/POST | /notifications, /read-all, /{uuid}/read | | T | notifications | PII |
| GET/POST | /support, /support/subjects, /support/complaints (10/min), /{id}, /{id}/messages (20/min) | | T | complaints | PII |
| GET/PUT/POST/DELETE | /profile, /profile/contact, /profile/contact-change(+/confirm), /profile/corrections, /profile/consents/{type}, /profile/password (10/min) | | T | profile (API-07) | PII/AUTH |
| GET/PUT/DELETE | /devices, /devices/current, /devices/{id} | | T | devices/push token | PII |

Non-API controllers read: WebhookController (POST /webhooks/{tenant:code}/{provider}, throttle webhooks 300/min/IP, HMAC in CallbackProcessor), DocumentController (RecordAccess + tenant-scoped binding), Customer/Vendor ReceiptController (owner check), AuditExportController. No uploads/downloads on the API outside documents/onboarding/application endpoints. No FormRequests exist (app/Http/Requests absent): all validation is inline `$request->validate()`; every controller uses the validated array or explicit `->input()` of validated keys, so unexpected fields are ignored.

---------------------------------------------------------------------------------------------------
## 4. EXISTING TESTS

Inventory (~170 test methods, 5,371 lines): Feature/Api (AuthApiTest 12, CustomerFlowsApiTest 9), Core (GeneralLedger 4, LendingWorkflow 5, TenantIsolation 3, WalletLedger 5), Customer (Authorization 3, Journey 2, Onboarding 3, QaFixes 13, ScreensRender 1, WalletScreens 5), Finance (Config 4, ScreensRender 2, JournalVoucher 6, Payables 4, Reconciliation 1), Ops (Admin 12+2, Origination 10+14, Servicing 2+3+4+3+11+1, Wallet 2+7), Platform (13+2), Reports 3, Security/SecurityHardeningTest 7, Vendor 8+3, Unit 2, Smoke 1. Docs say 168 tests / 1,355 assertions (CHANGELOG:31).
SecurityHardeningTest covers: RFC 6238 TOTP vectors, MFA enrol/challenge/Livewire blocked until MFA, recovery code single-use + step-up expiry, MFA applies to privileged only, demo secret, staff login not listing tenants + generic error, CSP nonce + security headers.

Quality: good - tests assert DB state, ledger effects, audit rows, 404/403 negatives and multi-tenant cross-access (tenant A vs B), not just 200s (e.g. CustomerFlowsApiTest:79-97 missing key=400, wrong PIN no money moved, same-key one row; AuthApiTest token replay on other device/tenant, refresh reuse). Weaknesses: no rate-limit/lockout assertions; demo_mode is on in phpunit.xml so production behaviour (no demo_otp) is never exercised; webhook endpoint never hit over HTTP; concurrency sequential; no fuzz/negative-amount API tests; no upload abuse; no CI to run them; suite takes minutes and is run manually.

### PT-* coverage (Y = covered, P = partial, N = none)
| PT | Cov | Evidence (file::method) / gap |
|---|---|---|
| AUTH-01 | P | AuthApiTest::test_wrong_password_is_generic_and_locks_out (generic msg only; no lockout/429), SecurityHardeningTest::test_staff_login_does_not_list_institutions_and_errors_are_generic |
| AUTH-02 | P | AuthApiTest::test_refresh_rotates_and_reuse_revokes_family, ::test_logout_and_device_revocation_end_sessions, ::test_password_reset_does_not_enumerate_and_revokes_sessions (API only; web session regenerate not tested) |
| AUTH-03 | Y | SecurityHardeningTest::test_platform_user_must_enrol_then_pass_challenge_and_livewire_is_blocked_meanwhile, ::test_recovery_code_works_once_and_step_up_expires |
| AUTH-04 | P | CustomerFlowsApiTest::test_cross_customer_and_cross_tenant_records_are_404, CustomerAuthorizationTest::test_customer_cannot_open_another_customers_records, ::test_receipts_are_owner_only, VendorPortalTest::test_vendor_sees_only_own_orders, WalletOpsTest::test_cross_tenant_wallet_is_not_reachable (repayments/{id}, complaints, bank-accounts IDs untested) |
| AUTH-05 | P | OriginationTest::test_authorization_denials, AdminScreensTest::test_roles_screen_denied_without_permission, WalletOpsTest::test_reverse_requires_permission, FinanceScreensRenderTest::test_loan_officer_cannot_open_finance_screens, PlatformPortalTest::test_support_role_cannot_provision_or_reset_demo |
| AUTH-06 | P | WalletScreensTest::test_cannot_simulate_callback_for_someone_elses_transaction, QaFixesTest::test_h2_apply_query_parameters_are_clamped_to_product_limits; no systematic public-property tampering suite |
| AUTH-07 | N | no test submits role/tenant/status/balance extra fields |
| AUTH-08 | P | LoanScreensTest::test_recovery_agent_cannot_open_unassigned_loan, Origination QaFixesTest::test_m13_customer_list_masks_by_default_reveal_is_audited_and_branch_scoped |
| AUTH-09 | P | VendorPortalTest::test_vendor_sees_only_own_orders, ::test_items_are_scoped_to_own_vendor; guarantor/corporate scope untested |
| AUTH-10 | P | AdminScreensTest::test_audit_export_is_permissioned_and_audited, FinancialStatementsTest::test_csv_export_requires_permission_and_is_audited; expired/short-lived links N/A (exports are streamed, not signed URLs); filter-ID tampering untested |
| TEN-01 | P | AuthApiTest::test_token_is_bound_to_device_and_tenant (header vs token), CustomerAuthorizationTest tenant A/B; Livewire-state/host-header spoofing untested |
| TEN-02 | Y | TenantIsolationTest (3 methods), PlatformPortalTest, FinancialStatementsTest::test_reports_are_isolated_per_tenant, AdminScreensTest::test_audit_log_is_tenant_scoped, GeneralLedgerTest::test_system_postings_are_idempotent_and_tenant_scoped |
| TEN-03 | N | no job-payload tampering test (Queue/dispatch appears only in 2 unrelated files) |
| TEN-04 | N | no cache-key, object-path, broadcast channel or queued-notification isolation test |
| TEN-05 | Y | PlatformPortalTest::test_dashboard_shows_counts_but_no_customer_identities, ::test_platform_audit_excludes_tenant_business_events, ::test_support_access_requires_second_approver_and_is_audited, ::test_health_page_never_renders_credentials |
| TEN-06 | P | CustomerFlowsApiTest::test_wallet_transfer_is_idempotent... (other-institution mobile invisible); no same-CNIC/mobile-across-tenant registration test |
| KYC-01 | P | AuthApiTest::test_register_verify_and_session (wrong OTP rejected, hashed storage); replay/purpose swap/attempt cap untested; OTP returned in API (API-01) |
| KYC-02 | P | OnboardingTest::test_full_onboarding_passes_kyc_and_activates_wallet, WalletOpsTest, QaFixesTest::test_m5_restricted_wallet_disables_money_actions_with_reason; ApplicationController store KYC gate untested |
| KYC-03 | P | OnboardingTest::test_cnic_digit_seven_routes_to_manual_review_and_eight_fails (scenarios), WalletLedgerTest invalid callbacks; timeout/malformed provider responses untested |
| KYC-04 | P | OnboardingTest (consents required to continue), CustomerFlowsApiTest::test_onboarding_to_verified_with_wallet; withdrawn-consent-blocks-provider untested |
| KYC-05 | Y | Origination QaFixesTest::test_c2_aml_hit_on_guarantor_keeps_it_pending, ::test_h4_identity_queue_excludes_aml_only_cases_and_approval_with_open_aml_is_explained, CustomerFlowsApiTest::test_aml_hit_is_never_exposed |
| KYC-06 | P | Customer QaFixesTest::test_c3_email_must_be_unique_and_verified_by_otp_to_the_new_address, ::test_c3_mobile_change_updates_login_and_wallet_lookup; CNIC change after verification not tested |
| KYC-07 | N | only UploadedFile::fake image/pdf happy paths (Customer QaFixesTest::test_c1_document_uploads_store_files_on_every_customer_form) |
| KYC-08 | Y | CustomerFlowsApiTest::test_cross_customer_and_cross_tenant_records_are_404 (documents/{id}/file), TenantIsolationTest::test_staff_cannot_open_other_tenants_records_by_url, VendorPortalTest::test_receipt_and_portal_access_controls |
| KYC-09 | N | no metadata/EXIF/header/log-PII test (downloads set nosniff/no-store but untested) |
| KYC-10 | N | no CNIC-expiry repayment/upgrade test (only validation: OnboardingTest::test_validation_rejects_bad_cnic_and_underage) |
| FIN-01 | P | QaFixesTest::test_h2_apply_query_parameters_are_clamped..., MoneyAndCalculatorTest::test_money_rounding_and_split_are_exact; API tamper of asset_price/down_payment untested |
| FIN-02 | N | DBR only in fixtures (BuildsTenants); no manipulation/concurrent-application test |
| FIN-03 | P | Customer QaFixesTest::test_c4_signing_a_different_version_than_viewed_is_refused, ::test_c4_customer_must_open_each_document...; offer expiry untested |
| FIN-04 | Y | LendingWorkflowTest::test_disbursement_is_blocked_until_prerequisites_and_failure_creates_no_loan, QaControlsTest::test_h8_m10_committee_precedes_disbursement_and_builder_keeps_disbursement_last |
| FIN-05 | Y | LendingWorkflowTest::test_approval_segregation_of_duties, JournalVoucherTest::test_maker_cannot_approve_own_voucher_even_with_checker_role, PayablesTest::test_requester_cannot_approve_or_release_own_payment, FinanceConfigurationTest::test_budget_requires_a_different_approver |
| FIN-06 | N | no post-approval edit/re-approval test (VendorQaFixesTest::test_m20_price_change_needs_staff_approval... covers vendor price only) |
| FIN-07 | P | QaControlsTest::test_f7_murabaha_asset_ownership_requires_invoice_confirmed_by_second_user, ::test_f5_murabaha_accounting_defers_profit... |
| FIN-08 | N | no executed-contract mutation test |
| FIN-09 | P | VendorPortalTest::test_bank_change_is_a_request_not_a_direct_update; customer IBAN link uses own account only (untested for tamper) |
| FIN-10 | P | CustomerJourneyTest::test_apply_sign_disburse_top_up_and_repay_from_wallet (cooling-off elapse), CustomerFlowsApiTest::test_full_financing_journey_through_api; server-clock/waiver tamper untested |
| FIN-11 | P | ProductVendorStaffTest::test_create_product_and_publish_new_version_keeps_old_terms; Shariah-approval/withdrawal gate untested |
| FIN-12 | P | QaControlsTest::test_f7_* ; vendor invoice before PO untested |
| FIN-13 | P | reapply exercised in CustomerFlowsApiTest/QaControlsTest; waiting-period vs normal closure rules not asserted |
| FIN-14 | N | no deceased/fraud freeze tests |
| PAY-01 | P | WalletLedgerTest::test_competing_debits_never_overdraw (sequential); parallel only via scripts/concurrency_check.php (manual) |
| PAY-02 | P | validation exercised in CustomerFlowsApiTest/WalletScreensTest; no negative/zero/precision/1e3/overflow cases |
| PAY-03 | Y | CustomerFlowsApiTest::test_wallet_transfer_is_idempotent_pin_protected_and_tenant_scoped, WalletScreensTest::test_top_up_scenarios_and_resubmission_is_idempotent, GeneralLedgerTest::test_system_postings_are_idempotent_and_tenant_scoped |
| PAY-04 | P | WalletLedgerTest::test_failed_pending_and_invalid_callbacks_do_not_credit (forged signature, service level; not HTTP, no stale timestamp) |
| PAY-05 | P | WalletLedgerTest::test_topup_credits_once_and_duplicate_callback_is_ignored (sequential replay; no concurrency) |
| PAY-06 | P | WalletLedgerTest invalid reference/amount_mismatch rejected; cross-tenant callback not tested |
| PAY-07 | Y | CustomerFlowsApiTest::test_repay_from_wallet_and_external_channel_stays_pending_until_callback, ::test_pending_topup_needs_callback..., CustomerJourneyTest::test_external_raast_instalment_stays_pending_until_simulated_callback |
| PAY-08 | P | VendorPortalTest::test_bank_change_is_a_request_not_a_direct_update |
| PAY-09 | Y | WalletLedgerTest::test_withdrawal_hold_release_and_provider_reversal_compensation, WalletScreensTest::test_withdraw_links_account_and_holds_then_settles |
| PAY-10 | Y | GeneralLedgerTest::test_unbalanced_journal_is_rejected, JournalVoucherTest::test_unbalanced_voucher_is_rejected |
| PAY-11 | P | GeneralLedgerTest::test_maker_cannot_post_own_voucher_and_posted_voucher_is_immutable, JournalVoucherTest::test_posted_voucher_is_reversed_by_linked_voucher; wallet ledger entry immutability untested |
| PAY-12 | Y | GeneralLedgerTest::test_reversal_and_closed_period_controls, JournalVoucherTest::test_posting_into_closed_period_is_blocked, QaControlsTest::test_s6_reversal_refused_when_original_period_is_closed |
| PAY-13 | N | no refund tests (grep "refund" = 0 in tests) |
| PAY-14 | N | none |
| PAY-15 | P | ReconciliationTest::test_run_detects_matched_mismatch_missing_and_moves_unidentified_receipt_to_suspense (maker-checker for reclassification untested) |
| PAY-16 | Y | ReconciliationTest (matched/mismatch/missing/suspense) |
| PAY-17 | N | no fund utilization race test |
| PAY-18 | N | none |
| PAY-19 | P | WalletScreensTest::test_bill_inquiry_and_payment_and_merchant_payment (no tamper of inquiry ref/amount) |
| PAY-20 | N | none |
| OPS-01 | P | CollectionsRecoveryTest::test_assignment_and_contact_logging_with_conduct_rules (window on logContact only; reminders ungated; no TZ tamper) |
| OPS-02 | N | none |
| OPS-03 | Y | CollectionsRecoveryTest::test_assignment_and_contact_logging_with_conduct_rules (third-party blocked) |
| OPS-04 | N | recording ref is auto-fabricated (ServicingService.php:135-137) |
| OPS-05 | P | Origination QaFixesTest::test_c5_check_in_requires_accurate_gps_on_the_scheduled_day_and_submit_requires_check_in |
| OPS-06 | P | LendingWorkflowTest::test_full_journey_from_application_to_closure_and_noc; NOC-with-dues/forgery untested |
| OPS-07 | P | FinancialStatementsTest::test_reports_are_isolated_per_tenant; branch scope of reports untested |
| OPS-08 | N | none |
| OPS-09 | N | none |
| OPS-10 | N | none |
| OPS-11 | P | AdminScreensTest::test_audit_log_is_tenant_scoped, ::test_audit_export_is_permissioned_and_audited; append-only not asserted (model-level only, AuditLog.php:20-23) |
| OPS-12 | Y | PlatformPortalTest::test_dashboard_shows_counts_but_no_customer_identities, ::test_every_platform_page_renders, Platform QaFixes overview test |
| INF-01 | P | Customer QaFixesTest::test_m1_locale_switch_is_post_only_and_m16_error_pages_are_branded, AuthApiTest::test_errors_are_json_without_internals...; no debug/telescope/phpinfo/route sweep, and .env/.env.example set APP_DEBUG=true |
| INF-02 | N | no secret-scan test/tooling; amcl.sql + DEMO_CREDENTIALS in git (API-03); only AdminScreensTest::test_integration_secrets_are_never_rendered_and_updates_are_encrypted and PlatformPortalTest::test_health_page_never_renders_credentials cover UI rendering |
| INF-03 | P | SecurityHardeningTest::test_security_headers_and_nonce_based_csp (no HSTS/TLS assertions) |
| INF-04 | N | no composer/npm audit in scripts or CI (TST-02) |
| INF-05 | N | none |
| INF-06 | N | no throttle test anywhere (TST-01); limiters exist (AppServiceProvider.php:31-39) |
| INF-07 | N | no backup/restore anywhere in repo |
| INF-08 | P | idempotent postings/callback duplicates tested (GeneralLedgerTest, WalletLedgerTest); failed-job replay not tested (PlatformPortalTest::test_failed_jobs_can_be_forgotten... only UI) |
| INF-09 | N | none (and dev .env is APP_ENV=local/APP_DEBUG=true; .env.example also) |
| INF-10 | N | no oversized payload/deep pagination test; see API-10 |

Static analysis / CI: none. phpunit.xml: DB_DATABASE=amcl_test (not forced), AMCL_DEMO_MODE=true, MFA enforcement off by default in tests (security tests re-enable).

---------------------------------------------------------------------------------------------------
## 5. REQUIREMENT -> STATUS MAP (SOW §4-§9 scope and technical-architecture deliverables). Verified against code, not the traceability doc.
Legend: PASS (implemented and usable for demo), PARTIAL, SIM (works only against deterministic simulators = not production complete), NOT IMPL, DECISION.

DFS (SOW Digital Financing App §1-§6)
| Ref | Status | Evidence |
|---|---|---|
| 1.1 Urdu/English, KFS in Urdu, institution selector | PASS | 979 ur strings (lang/json/*/ur.json), KFS acknowledged with locale (AgreementService, ApplicationController.php:228-236), MetaController tenants; mobile ur.app.json. Back-office English-first (D-023). |
| 1.2 12+ Shariah products per tenant | PARTIAL | 8 seeded products (DemoCatalog.php:46-60: MBS ARK MLT SSC SLR HAP KBS EDU); sewing machine absent; catalogue is configurable (ops.products). Doc claims "8" while SOW says 12+. |
| 1.3 CNIC OCR | SIM | KycGateway simulator only |
| 1.4 NADRA Verisys | SIM | scenario-driven simulator (OnboardingTest); live blocked (IntegrationManager.php:39-42) |
| 1.5 Selfie + liveness | SIM | selfie stored; liveness/face match simulated |
| 1.6 Sanctions/PEP + AML risk | SIM | simulator + manual-review queue; AML hit hidden from customer (tested) |
| 1.7 Itemised consents | PASS | OnboardingController.php:177-200, Consent model, tests |
| 2.1 Tasdeeq/DataCheck after consent | SIM | simulator; consent gate in UnderwritingService (not independently tested, KYC-04) |
| 2.2 DBR/scoring hard gate | PASS (logic) / SIM (bureau data) | EligibilityService; no manipulation tests (FIN-02) |
| 2.3 Shariah structuring (6 structures + hire-purchase) | PASS | ShariahStructure enum 7 cases; document sets per structure; accounting for Murabaha (D-021); Mudarabah/Salam/Musharakah products mostly config-only (1 demo product each, see D-019) |
| 2.4 KFS EN/UR acknowledged & timestamped | PASS | AgreementService::acknowledgeKfs; tested |
| 3.1 e-sign via accredited CSP (NIFT eSign/DocuSign) | SIM | OTP "e-sign" generated by the app itself (and returned as demo_otp, API-01); documents are printable HTML not signed PDFs (KNOWN_LIMITATIONS:6); DPN/Affidavit routed to wet-ink (D-013 legal decision pending) |
| 3.2 Guarantor remote e-sign | PARTIAL | signed-link flow exists (routes/public.php:11-13, Livewire\Public\GuarantorSign, QaFixes h6) but docs say not; simulated provider |
| 3.3 Signing audit trail (who/what/when/device/IP) | PASS | signature_requests + Auditor, IP/UA captured (ApplicationController.php:307-310) |
| 4.1 Disbursement to customer bank / vendor, accounting, Active | SIM | DisbursementService + PaymentOrchestrator simulator, GL postings (tested); no Bank Alfalah adapter |
| 4.2 Raast instalment w/ callback | SIM | callback HMAC + inbox idempotency real; provider simulated |
| 4.3 Merchant QR/IBAN alias | SIM | qr_iban channel shows collection IBAN (Present.php:230); QR is visual placeholder (KNOWN_LIMITATIONS:12), not EMVCo |
| 4.4 1Bill/1LINK instalments | SIM | channel one_bill |
| 4.5 Utility bill (inquiry/pay/history/accounting) | SIM | WalletService inquireBill/payBill |
| 4.6 Easypaisa/JazzCash repayment | SIM | channels |
| 4.7 Live ledger | PASS | FinancingController show/receipt from DB |
| 5.1 Reminders WhatsApp/SMS/email/push with fallback | PARTIAL | Notifier with SMS fallback (Notifier.php:17), all channels simulated; push NOT implemented (token stored only, AccountController.php:366-373; D-017); reminders not time-window gated |
| 5.2 NOC | PASS | issueNoc; noc_document_id exposed (FinancingController.php:33) |
| 5.3 Grievance channel w/ contacts/timelines | PASS | complaints API+ops, SLA due dates; SECP escalation text |
| 6.1 24h cooling-off, cancel w/o charge | PASS | AgreementService; tested (CustomerJourneyTest); server time authoritative; waiver exists if product allows (API-07) |
| 6.2 No contacts/gallery/photos | PASS (mobile) | AndroidManifest.xml:11-15 removes READ_CONTACTS/READ_MEDIA_IMAGES/storage; in-app camera capture with temp files (capture.ts); web N/A. Cannot verify iOS pods/entitlements. |
| 6.3 Pakistan data residency, encryption at rest/in transit | NEEDS DECISION / NOT VERIFIABLE | no code evidence; hosting unspecified (PRODUCTION_READINESS "open"); documents stored on local `private` disk unencrypted by app (DocumentStore.php:44); MySQL TDE unknown; app UI asserts "stored in Pakistan" (ur.app.json:113) |
| 6.4 RBAC / MFA / device binding for internal users | PARTIAL | RBAC PASS; TOTP MFA enforced for platform+privileged staff (config/security.php:11, RequireMfa.php, SecurityHardeningTest) - docs wrongly say not enforced; device "binding" for staff is UA-hash tracking with revoke only, new devices not blocked or challenged (TrackDevice.php:15-27) |
| 6.5 Collections conduct (07:00-22:00, recorded calls, no third parties) | PARTIAL | window + third-party block enforced on logging (ServicingService.php:124-134) but agent-declared; call recording fabricated `REC-SIM-` (:135-137), no recording integration; reminders ungated |
| 6.6 Time-stamped audit logging | PASS | Auditor everywhere, append-only at model layer (not DB-enforced) |

Wallet (SOW Digital Wallet §1-§10)
| 1 Registration/OTP/KYC/AML/activation | SIM | OnboardingService + WalletService::activate; prerequisites listed (WalletController.php:61-62) |
| 2 Top-up (Raast/JazzCash/Easypaisa/sponsor bank) + webhook | SIM | webhooks /webhooks/{tenant}/{provider}; simulated providers |
| 3 Withdrawal | SIM | hold/capture, linked own bank account |
| 4 Wallet-to-wallet (ledger only, same tenant, PIN, idempotent) | PASS | tested; cross-tenant blocked (WalletService.php:422-425) |
| 5 Utility bills | SIM | |
| 6 Merchant QR | SIM / PARTIAL | merchant_code lookup, QR payload parsed server-side (WalletController.php:151-162); not EMVCo |
| 7 History incl. refunds/reversals | PASS | /transactions; refund flows untested |
| 8 Notifications | PASS (in-app+Reverb) / SIM (SMS) | |
| 9 Settings: PIN, biometric, devices, limits | PASS (mobile PIN+biometric key+devices) | web biometric simulated; limit rule API-08 |
| 10 Support: complaints, disputes, refund requests, live chat | PARTIAL | structured complaints; live chat absent (KNOWN_LIMITATIONS:14) |
| Safeguarding model (D-001) | DECISION | legal; tenant flag only |

LMS (SOW LMS §1-§12): users/roles/permissions PASS; client mgmt/CIF PASS; products/charges PASS; vendors PASS; staff lending PASS but salary disbursement (LMS 5.5) NOT IMPL (D-014); leads/applications/objections/reapply PASS; visit officer/recovery portals PASS (GPS check-in tested); company configuration PASS; verification SIM; documents PASS; multi-tenancy see below.

FMS (SOW FMS §1-§16): COA, JV maker-checker, periods, posting engines, payables, receivables/provisioning (rates DECISION D-012), treasury (SIM bank), funds, assets, expenses, budgets PASS; payroll PARTIAL (internal records only); Islamic profit recognition on collection DECISION D-004; tax WHT only PARTIAL; regulatory reports "simulated format" DECISION D-015; audit/SoD PASS.

Multi-tenancy (SOW §12/§16 + technical supplement §1.3)
| Tenant id on every record + fail-closed scope | PASS | BelongsToTenant, TenantIsolationTest |
| Provisioning w/ default config, admin, role set | PASS | TenantProvisioner, PlatformPortalTest |
| Per-tenant integration credentials (encrypted, masked) | PASS | IntegrationSetting::credentials; AdminScreensTest::test_integration_secrets_are_never_rendered_and_updates_are_encrypted |
| Platform admin blind to tenant data, audited support access | PASS | D-005 design; PlatformPortalTest |
| Dedicated database per tenant (SOW tech supplement §1.3) | NOT IMPL | single MySQL schema with tenant_id (CLAUDE.md; D-024) - contradicts "dedicated database per tenant ... target model" |
| Per-tenant web subdomain / custom domain | NOT IMPL | tenant entry is /t/{code} path (routes/public.php); no domain mapping found |
| Cross-tenant wallet transfer/ledger blocked | PASS | |

Technical architecture / delivery deliverables (SOW technical supplement §1-§2)
| NestJS microservices, Next.js, PostgreSQL, Kafka, gRPC | NOT IMPL / DECISION | delivered Laravel 12 + Livewire + MySQL monolith; D-024 notes owner approval of a Laravel mobile API but needs client architecture-board ADR; SOW states "Flutter, Laravel and PHP are not part of the selected stack" |
| Private S3-compatible object storage with expiring signed URLs + malware scanning + retention | PARTIAL | private local disk, authorised streaming (not signed URLs), no malware scan, no retention job |
| WAF, API gateway, TLS, rate limiting | PARTIAL | app-level throttles exist; WAF/TLS are deployment (unverified); trusted proxies undefined (API-11) |
| Managed secrets facility | NOT IMPL / unverified | .env based; APP_KEY rotation plan open (PRODUCTION_READINESS) |
| CI/CD with automated tests, dependency/security checks, rollback | NOT IMPL | TST-02 |
| Centralised logs/metrics/alerts, encrypted backups + restore tests | NOT IMPL | no backup code/config (grep), Horizon/Pulse only; KNOWN_LIMITATIONS:16 admits no backup/DR |
| Performance/scalability targets (AGR §8.5) | NOT IMPL | not benchmarked, no load tests (KNOWN_LIMITATIONS:16) |
| Automated test coverage: unit, API contract, tenant isolation, financial ledger, performance, backup/restore | PARTIAL | tenant isolation + ledger good; no contract/perf/backup tests |
| Independent penetration test (VAPT) | NOT IMPL | SOW says separate engagement; none performed (PRODUCTION_READINESS) |
| Mobile app (React Native, tenant-branded, secure token storage, biometrics) | PARTIAL | RN app exists with Keychain storage, biometric key login, fixedTenantCode build; supplement says mobile is P3 (not required in 8 sprints); no pinning; demo backend |
| Live provider integrations (Bank Alfalah/Raast, 1Bill, NADRA, Tasdeeq, NIFT eSign, JazzCash, Easypaisa, SMS/WhatsApp/email/push) | NOT IMPL | all simulators; live mode blocked by design; client responsible for credentials (SOW T&C) |
| UAT / 90-day warranty / source delivery | OUT OF CODE SCOPE | process items |

Doc says DONE but code simulated-only: DFS 3.1/3.2 (e-sign, "✅"/"🟦" labelled sim in doc - consistent), DFS 6.5 (✅ but recording fabricated), DFS 6.4 (🟨 - understated, MFA is enforced), AGR §9.2 central API layer (🟦 ok). Items where doc says ✅ without a test: LMS 6.10 reapply waiting rule, FMS 12, DFS 6.2 (web only).

---------------------------------------------------------------------------------------------------
## 6. NEEDS DECISION
1. Is the build at financing.sadamhussain.com / mobile release a demo or production? (API-01/02/03). If demo: label + isolate + no real PII; if production: live adapters + AMCL_DEMO_MODE=false + guard.
2. Customer-initiated daily-limit increases (API-08): allowed up to tenant default or ops-only?
3. Certificate pinning with backup-pin rotation (amcl-mobile F-04) - accept risk or implement.
4. Staff device binding: tracking only (UA hash) vs enforced trust+OTP as SOW 6.4 reads "cannot be replayed from an unrecognised device".
5. Call-recording mandatory (PT-OPS-04 / SOW 6.5): fabricate-reference behaviour must be replaced by a real recording integration or the requirement downgraded.
6. Architecture divergence from SOW (Laravel/MySQL/shared DB vs NestJS/PostgreSQL/DB-per-tenant): D-024 ADR + client sign-off; dedicated DB per tenant and tenant subdomains.
7. Data residency hosting provider and at-rest encryption evidence; retention policy.
8. Idempotency semantics on payload mismatch (409 vs replay).
9. 12+ product catalogue (8 seeded), sewing-machine product.

## 7. NOT EXAMINED / COULD NOT VERIFY
- No test, artisan (other than none), composer/npm audit, route:list, or DB execution; all conclusions are static reading. Test counts are from method names/docs, not a run; did not verify tests currently pass.
- Not read: Livewire components, web auth/Livewire authorization, WalletService/ApprovalEngine/GeneralLedger internals, PaymentOrchestrator/CallbackProcessor beyond header (other areas), HomeController::home body, Present::* (partly), remaining ~20 Livewire CSV exports, ops/vendor/platform routes, lang file content, iOS native project beyond Info.plist, TPay.apk contents, amcl-mobile code outside API client/secure storage/manifest/Info.plist/build.gradle.
- Deployment facts unknown: whether financing.sadamhussain.com is demo-mode, proxy/CDN topology (trusted proxies), TLS/HSTS, APP_DEBUG in production, backups, hosting country.
- Dependency vulnerabilities (PT-INF-04) not assessed: no scanner run (Composer/NPM audit not permitted by brief). npm/mobile dependency versions (react-native 0.87.1, axios ^1.21.1 range) not audited.
- Git history of the main repo has only 4 commits; I searched tracked files for secrets by grep but not an exhaustive history scan; amcl.sql contents were only pattern-counted, no values read.
