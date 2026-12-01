# AMCL audit — area: tenancy (multi-tenant isolation, platform-admin blindness)
Scope: rules §7, PT-TEN-01..06. Read-only. Evidence = file:line read in this session.

## Tenancy model (verified)
Shared DB, shared schema, row-level `tenant_id`. about 98 of 114 `Schema::create` tables carry `tenant_id` (the 16 without: tenants, permissions, platform_settings, demo_reset_requests, pivots role_user/permission_role/branch_product/branch_fund, sessions/cache/jobs/notifications/password_reset_tokens/failed_jobs…) (all FK `constrained()` + composite per-tenant unique/indexes). Platform users have `tenant_id = NULL`.
Isolation = Eloquent global scope (`BelongsToTenant`, app/Models/Concerns/BelongsToTenant.php:16-27) that returns `WHERE 1=0` when no context and no bypass; `creating` stamps tenant or throws (:29-35); `updating/deleting` guard (:37-52). `TenantContext` is a static holder (app/Support/TenantContext.php). No DB-level cross-tenant FK enforcement (child FKs are single-column), so same-tenant integrity of FK values is purely application-level.
Tenant context sources: SetTenantContext (web group, appended bootstrap/app.php:17-22 + before SubstituteBindings :25), `ApiContext`/`AuthenticateApiToken` (API), `/webhooks/{tenant}` (WebhookController:20), guest `BindsTenant`/`GuarantorSign` hydrate, `TenantContext::run` in jobs/commands. No custom-domain/host-based tenant resolution exists (tenant = path code `/t/{code}`, or user.tenant_id).

## FINDINGS

### TEN-01  Register Livewire component: client-controlled `$userId` → unauthenticated account takeover of any user in the tenant
Severity Critical while AMCL_DEMO_MODE=true (shipped default .env.example:65 and only mode in release 1); High otherwise. Confidence High. Status FAIL. PT-TEN-01 / PT-TEN-02 (also §5/§6 auth).
Files: app/Livewire/Customer/Auth/Register.php:39 (`public ?int $userId` – not #[Locked]), :74 (resend: `User::findOrFail($this->userId)->mobile` → `OtpService::issue` and OTP stored in `$this->demoOtp`), :83-92 (verify: same `findOrFail($this->userId)`, `otp->verify($user->mobile,'registration',…)`, `markMobileVerified`, `Auth::login($user)`); app/Services/Identity/OtpService.php:34 (returns the code when `integrations.demo_mode`).
Precondition: none (guest, any `/t/{code}/register` page). User ids are sequential.
What happens: attacker loads /t/{code}/register, then sends a Livewire update setting `userId=<victim id>` and calls `resend` → server issues a 'registration' OTP for the victim's mobile and (demo mode) returns it in the response; then calls `verify` with that OTP → `Auth::login(victim)`. User global scope only restricts to the entry tenant, so any customer (and any staff with a mobile) of that tenant is reachable. No check that the victim is an unverified registrant; no rate limit on the Livewire actions. Staff with MFA are then stopped by RequireMfa; customers are not. In non-demo mode the attacker must guess a 6-digit OTP (5 tries/code, new code every 30 s, no other throttle) – feasible at ~1.6 %/day/victim.
Contrast: the mobile API does it correctly (AuthController.php:76-105 uses an encrypted, tenant-bound `registration_token`).
Fix: `#[Locked]` on `$userId` (or better, store the id in the server session / signed token and re-check `mobile_verified_at === null` and `type=customer`); throttle resend/verify per IP+identifier; never return the OTP outside an explicitly isolated demo flag.
Test: Livewire test mutating `userId` to another user's id → `verify` must fail/throw; user already verified → rejected.

### TEN-02  Cross-tenant audit-log read via unscoped `AuditLog::find($this->detailId)` in tenant Audit screen
Severity High, Confidence High, FAIL. PT-TEN-02 / §13.
Files: app/Livewire/Ops/Admin/Audit.php:39 (`public ?int $detailId`, unlocked), :84 (`AuditLog::with('actor')->find($this->detailId)` – `AuditLog` has no tenant trait, models list: no scope), view resources/views/livewire/ops/admin/audit.blade.php:33-42 renders action, actor, IP, reason and old/new value diff.
The `view()` action (Audit.php:60-64) correctly uses the tenant-filtered `filtered([])->findOrFail`, but `render()` re-queries unscoped from the public property, which a client can set directly (and `showDetail`).
Precondition: staff with `audit.view` (tenant admin by default). Impact: read any other tenant's (and platform) audit rows incl. old/new values (masking only covers cnic/secrets), IPs, user agents, reasons. IDs sequential.
Root cause: unscoped model + client-writable id. Fix: `self::filtered([])->with('actor')->find($this->detailId)` in render; `#[Locked]` on detailId; add `BelongsToTenant`-style scope (or explicit `forTenant`) to AuditLog/NotificationLog/IntegrationLog/PaymentCallback/OtpCode/UserDevice/Role (see TEN-10).
Test: as tenant A admin set detailId to a tenant-B audit id → null/404.

### TEN-03  Tenant admin can mass-assign platform-owned Tenant attributes via tampered `$brand` array
Severity High (tenant→platform boundary), Confidence High, FAIL. PT-TEN-01/PT-TEN-05 (privilege boundary).
Files: app/Livewire/Ops/Admin/Configuration.php:48 (`public array $brand`), :278-282 (`validate` only lists 10 keys; `$t->fill(collect($this->brand)…->all())`), app/Models/Tenant.php:14 (`$guarded=['id']`).
Precondition: staff with `config.manage`. A Livewire update can add arbitrary keys to `brand` (e.g. `features`, `status`, `code`, `is_demo`, `wallet_safeguarding_model`, `suspended_at`, `deleted_at`, `base_currency`, `activated_at`), which are persisted. Concretely: self-grant feature entitlements (wallet/fms/vendor_portal…) that the platform controls, flip the wallet safeguarding model, change the tenant `code` (breaks entry links / collides), un-suspend fields. `Auditor::changes` records it but nothing blocks it. Platform side (TenantAdministration::EDITABLE, TenantAdministration.php:15-16 + `array_intersect_key`) does this correctly.
Fix: `$t->fill(Arr::only($this->brand, [...10 keys...]))`.
Test: Livewire test posting `brand.features=[...]` must not change `tenants.features`.

### TEN-04  Platform admin can take over any tenant admin account (no break-glass, no dual control)
Severity Medium, Confidence High, PARTIAL / NEEDS DECISION. PT-TEN-05 / OPS-12.
Files: app/Livewire/Platform/Tenants/Show.php:75-82 → app/Services/Platform/TenantAdministration.php:75-86: `resetAdminPassword` sets a new password (`'Adm#'.random_int(100000,999999).'xY'` – ~20 bits entropy), clears lockout, returns the clear password to the platform operator's screen. Only `platform.tenants.manage` required (platform_admin has `platform.*`, config/roles.php:15). Audited (`platform.tenant_admin_password_reset`, tenantId set) but not approved by a second person and not subject to the support-access grant that SupportAccessService advertises.
Mitigations that exist: `must_change_password=true`; MFA (Mfa::requiredFor tenant_admin, Mfa.php:32-48) blocks login unless the admin has not yet enrolled — if not enrolled the platform user can enrol their own authenticator (RequireMfa.php:24-26). Same exposure at provisioning: Tenants/Create.php:35 generates and displays the initial admin password to the platform operator.
Impact: platform operator can obtain full tenant-admin (and via role editing, any permission) access to tenant PII/financials. Violates "platform admin data blindness" unless explicitly approved.
Fix (needs decision): require an active, approved support-access grant (+ second approver) for password reset; use CSPRNG ≥ 64-bit temp secrets or an emailed one-time link; force MFA re-enrolment on reset.

### TEN-05  Horizon dashboard is world-readable when APP_ENV=local; exposes all tenants' queued/failed job payloads
Severity High (conditional on env), Confidence High, FAIL. PT-TEN-04 / PT-TEN-05.
Files: vendor/laravel/horizon/src/HorizonApplicationServiceProvider.php:29-31 (`Gate::check('viewHorizon') || app()->environment('local')`); app/Providers/HorizonServiceProvider.php:30-32 (gate = platform user with `platform.health.view`); config/horizon.php:86 (`'middleware' => ['web']`, no auth). .env.example:2 ships `APP_ENV=local`, `APP_DEBUG=true`.
Impact: any deployed instance that keeps APP_ENV=local serves /horizon (job payloads: DeliverSimulatedCallback carries order id, reference, amount, status, event id and HMAC signature for any tenant) to unauthenticated users. Even in non-local env the gate lets `platform_support` (health.view only) read full cross-tenant job payloads through Horizon's API (`/horizon/api/jobs/{id}`), contradicting the "counts only" platform design (Queues.php view hides payloads, Horizon does not).
Fix: replace the gate with an explicit env-independent check (override `Horizon::auth`), restrict to a dedicated platform permission, disable payload display (or Horizon) for platform support; deployment checklist: APP_ENV=production.

### TEN-06  Cross-tenant FK injection: dimension/reference ids from client state are not ownership-checked
Severity Medium, Confidence High (code) / Medium (impact), FAIL. PT-TEN-02.
Raw `exists:` rules hit the table unscoped, and several flows write client ids straight into FK columns (FK passes on any tenant's id):
- app/Livewire/Ops/Loans/Transfer.php:48 `toBranch => exists:branches,id`, `toOfficer => exists:users,id`; ServicingService.php (transferPortfolio, `'branch_id' => $toBranchId`) writes `branch_id` onto the caller's loans without checking the branch belongs to the tenant (officer IS checked, :204). Result: loans point at another tenant's branch (breaks branch-based RecordAccess for the owner tenant; message difference also discloses existence of foreign ids).
- Products/Create.php:42 `parent_id exists:products,id`, `loan_category_id exists:loan_categories,id`; Products/Show.php:57.
- Journals/Editor.php:91 + GeneralLedger.php:251-262,291 (account is tenant-checked via scoped `Account::find`, but `branch_id`, `cost_center_id`, `customer_id`, `vendor_id`, `fund_id` on lines and `branch_id` on the voucher header are not); FinanceOperations.php:52-53 (expense branch_id/cost_center_id), :236 (`FixedAsset::create($data…)` with form branch_id; Assets.php:53), VendorPaymentService.php:47 (cost_center_id), FinanceAdminService.php:257 (budget cost_center_id).
- Some forms do it right: Customers/Create.php:73+97 (`Branch::whereKey` scoped), Users.php:113, Organization.php:153, Workflows.php:84.
Impact: posted ledger lines carry foreign dimension ids; reports that LEFT JOIN `branches`/`cost_centers` by id without tenant predicate (Finance/Assets.php:95, Reports/LendingReports.php:100, Dashboard.php:88, Receivables.php:69) can render another tenant's branch name; foreign ids are sequential/guessable. Integrity damage rather than bulk data leak.
Fix: validate every client-supplied FK with a scoped query (`Branch::whereKey()->exists()`/`Rule::exists()->where('tenant_id', …)`), ideally inside the services; consider composite FKs (tenant_id, id).
Test: submit another tenant's branch/cost-centre id on each form → validation error.

### TEN-07  Platform "Queues" screen leaks tenant data via exception text and lets a read-only health role mutate jobs
Severity Low–Medium, Confidence Medium. PARTIAL. PT-TEN-05.
Files: app/Services/Platform/QueueHealth.php:23-27 shows first line (300 chars) of the stored exception; a Laravel QueryException message is one line containing the SQL with bound values (names, CNIC, amounts) — would confirm by inspecting a real failed_jobs row; Queues.php:19-31 `retry`/`forget` are gated by `platform.health.view` only (platform_support has it, config/roles.php:16), so a view permission can delete failed financial jobs.
Fix: strip bindings/redact exception text; separate `platform.queues.manage` permission.

### TEN-08  Guest Livewire components override tenant context on every update without re-checking tenant status or logged-in identity
Severity Low, Confidence Medium. PARTIAL. PT-TEN-01.
app/Livewire/Customer/Auth/BindsTenant.php:22-26 and app/Livewire/Public/GuarantorSign.php:54-57 `hydrate()` call `TenantContext::set(...)` from the (signed, tamper-proof — ModelSynth forbids client set, vendor/livewire/.../ModelSynth.php:74-76; `GuarantorSign` ids are #[Locked]) snapshot, after SetTenantContext ran. Consequences: (a) a suspended/deactivated tenant's open guest pages keep working on `/livewire/update` (mount-time `isActive()` only, BindsTenant:14); (b) a snapshot (not session-bound) for tenant B replayed by a user logged in to tenant A runs with context B (limited to guest flows, but see TEN-01). Fix: assert `$tenant->isActive()` and `! auth()->check() || auth()->user()->tenant_id === tenant.id` in hydrate.

### TEN-09  PT-TEN-06 enumeration (same-tenant only; cross-tenant is PASS)
Severity Low, Confidence High. PARTIAL.
- Register: `OnboardingService.php:41-42` "This mobile number is already registered" → unauthenticated guest can enumerate registered mobiles of that institution; Register.php:63/Auth ForgotPassword.php:44 returns `demoOtp` only when the user exists (demo mode) → existence oracle; API equivalents AuthController.php:225-236.
- StaffLogin.php:36-41 hides unknown orgs but `AuthService.php:39-41` returns a distinct "institution currently unavailable" for suspended orgs.
- Rate-limit keys not tenant-qualified (Login.php:36 `cust-login:ip|login`): counters shared across tenants (cross-tenant lockout/DoS only).
Fix: neutral messages for guest flows; decide policy (NEEDS DECISION below).

### TEN-10  Tenant-owned tables whose models have NO tenant scope (defence-in-depth gap; all current queries filter manually)
Severity Medium (latent), Confidence High, PARTIAL. PT-TEN-02/04.
Models with `tenant_id` column but not `BelongsToTenant`: AuditLog, NotificationLog, IntegrationLog, PaymentCallback, OtpCode, UserDevice, ApiSession, Role (nullable tenant, platform roles), SupportAccessGrant, User (conditional scope, see below). Every current call site that I grepped filters `tenant_id` explicitly (list in "Unscoped model call sites") EXCEPT TEN-02. Any future `AuditLog::find/…` repeats TEN-02. `number_sequences` is only accessed with explicit tenant filter (Numbering.php:24-29).
`User` scope is fail-OPEN when there is no context (User.php:51-56: `TenantContext::has() && !isBypassed()` else unscoped) — console commands, queue jobs and platform sessions see all tenants' users; `ApprovalEngine.php:99-103,238`, `VendorOriginationService::notifyStaff:126`, `VendorPriceChangeService.php:77` rely on a context being set by the caller. `BelongsToTenant::guardTenant` also returns early when no context (:43-46), so contextless updates are unguarded. Recommend a fail-closed User scope with explicit `withoutGlobalScope` for login/platform.

### TEN-11  Minor / Info
- `users` UNIQUE (tenant_id,email) / (tenant_id,mobile) (0001_01_01_000000_create_users_table.php:156-157): MySQL treats NULL tenant_id as distinct, so platform users can share an email (login `where tenant_id IS NULL … first()` ambiguity). Low.
- Demo guards use `isProduction()` only (DemoReset.php:25-34, DemoResetService.php:19-22, DatabaseSeeder.php:12, PlatformSeeder.php:19, DemoSeeder.php:21): any non-"production" env (staging, local) with AMCL_DEMO_MODE=true can `migrate:fresh` the shared DB (two-person approval via /platform/demo) and seeds known passwords (`<demo-password>`, DemoCatalog.php:12; docs/DEMO_CREDENTIALS.md is committed). Info/NEEDS DECISION.
- `MetaController::tenants` (app/Http/Controllers/Api/V1/Customer/MetaController.php:18) wraps an unscoped `Tenant` query in `TenantContext::bypass` for an unauthenticated endpoint — unnecessary (Tenant has no scope); violates the "no bypass in tenant-facing code" rule in form only. Low.
- Platform audit view ORs `tenant_id IS NULL` (PlatformMetrics.php:119); contents verified to be platform actions/login prefix only. Info.
- Guarantor e-sign link is signed with the request host (AgreementService.php:211); no TrustHosts configured (bootstrap/app.php). Low (host-header poisoning of outbound link, requires staff request).
- Daily servicing/month-end loops (RunDailyServicing.php:23-38, RunMonthEnd.php:19-26) have no per-tenant try/catch: one tenant's exception aborts all later tenants. Low (availability).
- `audit_logs.tenant_id`/all tenant FKs `cascadeOnDelete` (users migration:256) — hard-deleting a tenant row would erase its immutable audit trail; no UI path (Tenant is soft-deleted). Info.
- Temporary admin password flashed into the DB session (Create.php:80, SESSION_ENCRYPT=false .env.example:30). Low.

## Bypass / withoutGlobalScope inventory (grep of app/ routes/ resources/ database/ config/ scripts/ tests/Smoke)
| Location | Use | Classification |
|---|---|---|
| Services/Identity/AuthService.php:43 | `bypass` around `User` lookup with explicit `where tenant_id` | justified (login before context); explicit tenant filter present |
| Services/Platform/PlatformMetrics.php:19 | `bypass` wrapping `DB::table` aggregates + unscoped `Tenant` | justified aggregate; bypass is a no-op for DB::table; counts only |
| Services/Platform/PlatformMetrics.php:102 | `User::withoutGlobalScopes()` platform users (tenant_id null) | justified |
| Services/Platform/TenantAdministration.php:71 | `bypass` User by tenant for admins list | justified-but-sensitive (tenant admin names/emails visible to platform; see TEN-04) |
| Services/Tenancy/TenantSettings.php:75,83 | `TenantSetting::withoutGlobalScopes()` with explicit tenant_id | justified (caller-supplied tenantId must be trusted: all callers pass user/tenant objects) |
| Http/Controllers/Api/V1/Customer/MetaController.php:18 | `bypass` for public tenant list | unnecessary (TEN-11) |
| database/seeders/Demo/DemoCredentials.php:23 | `bypass` seeding docs | seeder only |
| tests/Smoke/SeededCrawlTest.php:30-41 | `withoutGlobalScopes` | tests only |
No bypass/withoutGlobalScope in routes/, resources/views, config, jobs, listeners. Raw `DB::table/DB::select` usages reviewed: all tenant-filtered or platform aggregates (FinancialReports.php:22-27 filters `journal_lines.tenant_id`; :144 by tenant-derived ids; FinanceOperations.php:211-213 by tenant_id; SupportAccessService.php:104-112 explicit tenant_id; PlatformMetrics counts only; Organization.php:213 limited to scoped branch ids).

## Unscoped model call sites reviewed (all explicit-tenant OK except TEN-02)
OtpService.php:20,26,40,63; Notifier.php:65 (tenant_id stamped); Content.php:135; Integrations.php:127; Payments/Index.php:62; Payments/Show.php:78,87 (auditable of a scoped order; ids global-unique); Loans/Show.php:143; FinanceAdminService.php:267; Users.php:213; Audit.php:51,80,82 (TEN-02 at :84); Roles.php:43-94; Workflows.php:124,244; UserAdminService.php:76; UserDevice via `user_id` (Profile.php:137, Wallet/Settings.php:98, API AccountController.php:351-356).

## VERIFIED PASS controls
- Fail-closed scope for 100 % of `BelongsToTenant` models: BelongsToTenant.php:20-27; create stamps/guards :29-35,:37-52; all such models guard `tenant_id` from mass-assignment (grep: every model with the trait lists tenant_id in `$guarded`).
- SetTenantContext applied on `/livewire/update` and uploads (route list: `POST livewire/update ['web']`, `livewire/upload-file ['web',…]`; bootstrap/app.php:17-22) and runs before SubstituteBindings (bootstrap/app.php:25) so route-model binding is tenant-scoped (DocumentController.php:15-17); platform user hitting tenant routes: 403 by EnsureUserType (routes/web.php:36-42) and fail-closed 404 for `/documents/{id}`.
- Suspended tenant: authenticated web users logged out per request (SetTenantContext.php:35-40); API tokens revoked (AuthenticateApiToken.php:43-47); webhooks 404 (WebhookController.php:19).
- Tenant never taken from browser: only user.tenant_id, validated session `entry_tenant_id` for guests (SetTenantContext.php:29-33), encrypted tokens in API (AuthController.php:76-105), route `{tenant:code}` + HMAC-signed guarantor link (routes/public.php:11-12), Livewire model props cannot be set by client (ModelSynth.php:74-76), GuarantorSign ids `#[Locked]` (:24-30). `X-Tenant-Code` honoured only for guest API calls and must equal the token's tenant (AuthenticateApiToken.php:38-41).
- Per-tenant unique constraints for CIF, CNIC, mobile, email (customers/users), application_no, account_no, voucher_no, wallet_no, payment/ledger references and idempotency keys, merchant_code, asset_code, vendor code, branch/dept codes: migrations (customer tables :126-128, lending :167,:367,:418-419, wallet :45-46,:92-93,:121-122, accounting :112-113). All app-level `Rule::unique`/`unique:` are tenant-scoped (Content.php:108, Organization.php:81,146, Configuration.php:164,191,245, Products/Create.php:42); only `unique:tenants,code` is global (correct, Create.php:44). Numbering is per-tenant with row lock (Numbering.php:21-31).
- Jobs: DeliverSimulatedCallback carries `tenantId`, restores context via `TenantContext::run`, re-fetches order inside scope (Jobs/DeliverSimulatedCallback.php:26-35) → PT-TEN-03 pass for the only tenant-bearing job; ResetDemoEnvironment re-checks prod/demo (:23-27). Events carry ints only (TenantBroadcastEvent.php:20-35), no SerializesModels payloads.
- Broadcast channels tenant-scoped and authorised: routes/channels.php:8-14 (`tenant.{id}.ops` staff of that tenant only; user channel own id; platform.health permission); `/broadcasting/auth` is under `web` (route list) so SetTenantContext/session apply.
- Webhook: URL-fixed tenant, per-tenant secret (PaymentOrchestrator.php:334-339, fallback derived from app key+tenant+provider), inbox dedupe per tenant (CallbackProcessor.php:33), reference looked up in tenant scope (:50).
- Files: private disk, `tenants/{id}/…/uuid.ext` (DocumentStore.php:106-109), owner tenant asserted (:111-116), authorised download route; `path/disk` hidden (Document.php:16). No Cache::/cache() in tenant data paths (only `api-bio:{deviceId}` in AuthController.php:304,319 – device ids are global-unique).
- Tenant settings screen whitelists keys/types (Configuration.php:84-148).
- Console tasks iterate active tenants inside `TenantContext::run` (RunDailyServicing.php:23-27, RunMonthEnd.php:19-20).
- Platform data blindness (UI): platform components query only counts/health/`integration_logs` metadata via DB::table (PlatformMetrics.php:19-110), audit limited to platform/tenant-less actions (PlatformMetrics.php:119); detail lookup constrained by same query (Audit.php:44-45); support view returns aggregate counts only, every use audited, grant requires different platform user, ≤24 h, expiry enforced, revocable (SupportAccessService.php:25-110, 23). Platform user cannot reach /ops, /app, /vendor (EnsureUserType) and tenant models fail closed without context.
- Tenant provisioning copies templates per tenant and runs inside `TenantContext::run` (TenantProvisioner.php:77-99); seeding blocked in production (DatabaseSeeder.php:12, DemoSeeder.php:21, PlatformSeeder.php:19, DemoResetService.php:19-22, DemoReset.php:25-34).
- Tenant role assignment restricted to the tenant's own roles and tenant-scope permissions (UserAdminService.php:76-79, Roles.php:73); `assertSameTenant` (UserAdminService.php:129-134).

## NEEDS DECISION
1. Is a platform administrator allowed to reset tenant-admin passwords / see initial admin passwords without an approved support-access grant (TEN-04)? SupportAccess is currently decorative: the "grant" unlocks only the same aggregate counts the platform dashboard already shows (SupportAccessService.php:97-113); no record-level break-glass exists. Decide whether a real break-glass is required (then specify scope, approvers, duration) or whether the grant should be removed to avoid a false assurance.
2. Guest enumeration policy for register/forgot-password (explicit "already registered" vs neutral) and whether suspended-institution messages may differ (TEN-09).
3. Should `platform_support` (health.view) be able to retry/forget jobs and open Horizon payloads (TEN-05/07)?
4. Demo-mode guard: should destructive demo tools key on an explicit allow-list env rather than `!isProduction()` (TEN-11)?
5. Shared (cross-tenant) blacklist is NOT implemented (BlacklistEntry is tenant-scoped, EligibilityService.php:42); confirm that is intended.

## NOT examined / could not verify
- Did not execute anything (read-only): TEN-01/02/03 are code-proven, not exploited; OTP brute-force estimate is arithmetic. Whether failed_jobs exception lines actually carry bound values (TEN-07) needs a real failed job.
- Full authorization of every Ops/Customer Livewire action (per-action `need()`, branch-level RecordAccess) — other areas; I only checked tenant-boundary aspects. Unlocked public id properties are ~50 (grep list in notes); all but `Audit::$detailId`/`Register::$userId` resolve through tenant-scoped models, but record-level (branch/customer ownership) checks on them were not reviewed.
- Mass-assignment through other public arrays (`$this->form` → `fill/create`) beyond Tenant: only spot-checked; guarded `tenant_id` verified for all trait models.
- Mobile API controllers (app/Http/Controllers/Api/V1/*) beyond auth/meta; WalletService internals (cross-tenant transfers blocked by scoped lookups, WalletService.php:408; setting `allow_cross_tenant_transfers` refused, Configuration.php:147-150).
- Reverb server config/ports/TLS, Redis ACLs/prefixes (cache/horizon prefixes are app-name based, config/cache.php:115, horizon.php:70) and deployment env (APP_ENV, trusted proxies/hosts).
- Real browser/Host-header behaviour (no custom domains implemented; nothing to test).
