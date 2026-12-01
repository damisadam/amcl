# Repository Inventory (discovered, not assumed)

## Platform
- Laravel 12.70.1, PHP 8.5.4 (CLI), Livewire 3.8.11, Horizon 5.50.1, Reverb 1.12.0, Predis 3.7.0, PHPUnit 11.5. MySQL (dev `amcl`, test `amcl_test`), Redis (cache, queue), `SESSION_DRIVER=database`, `BROADCAST_CONNECTION=reverb`.
- Dev `.env`: `APP_ENV=local`, `APP_DEBUG=true`, `AMCL_DEMO_MODE=true`. (Values of secrets were never read into this audit.)
- ~409 PHP files in `app/`; 131 Livewire classes; 269 routes; 114 tables (≈98 with `tenant_id`); mobile client in `/var/www/html/amcl-mobile` (React Native, bearer-token API `/api/v1`, ≈120 routes).
- Working tree at audit start: master `f692e96`; 4 uncommitted files from the demo-banner change made earlier in this session (`config/integrations.php`, `.env.example`, `docs/CHANGELOG.md`, `resources/views/components/demo-banner.blade.php`).

## Architecture (actual)
Modular monolith, shared database with row-level `tenant_id` (`BelongsToTenant` global scope, fails closed with no context; `User` scope fails open — F-31). Tenant context: logged-in user, or `/t/{code}` entry for guests (`SetTenantContext`); API tenant from the encrypted token. No host/custom-domain tenancy. Business logic in `app/Services/<Domain>`; Livewire components are thin. State machines via `StateMachine` trait; approvals via `ApprovalEngine`; money via `WalletLedger`, `PaymentOrchestrator`, `GeneralLedger`; audit via `Auditor` (`AuditLog` model refuses update/delete).

## Route groups (269 routes)
| Group | Routes | Middleware | Notes |
|---|---|---|---|
| Public web | 5 | web | landing, tenant landing, vendor request, guarantor sign |
| Guest login/register/forgot | 5 | web, guest | limits only inside components |
| Authenticated (no type) | 6 | web, auth | documents/receipt/agreement preview |
| Customer `/app` | 26 | auth, type:customer (+feature:wallet) | ownership via `CustomerContext::own()` |
| Vendor | 10 | auth, type:vendor, feature:vendor_portal | |
| Ops `/ops` | 70 | auth, type:staff (+feature) | permission via `need()` in mount/actions; no route-level `can:` |
| Platform | 10 | auth, type:platform | MFA mandatory |
| Webhooks | 1 | throttle:webhooks, CSRF-exempt | HMAC in `CallbackProcessor` |
| API guest | 11 | throttle:api, api-auth (+api-otp) | |
| API authenticated | 92 | `AuthenticateApiToken` (+feature) | bearer, device+tenant bound |
| Horizon | 22 | web + Horizon auth | open when `APP_ENV=local` |
| `/livewire/update` | 1 | web, no throttle | persistent-middleware gap (F-16) |

## Livewire surface (131 classes)
Ops (finance, lms, wallet, admin, kyc, collections, recovery, field visits, complaints, vendors, products, approvals, reports), Customer (onboarding, applications, financing, wallet, payments, documents, support, profile), Vendor, Platform (tenants, audit, health, queues, settings, support access, demo), Public (landing, guarantor sign, vendor request), Shared (notification bell), Auth. Only 3 `#[Locked]` usages exist (all in `GuarantorSign`).

## Models / data
All models use `$guarded` (none use `$fillable`). Tables with `tenant_id` but unscoped models: `AuditLog`, `NotificationLog`, `IntegrationLog`, `PaymentCallback`, `OtpCode`, `UserDevice`, `ApiSession`, `Role`, `SupportAccessGrant`. Money columns `decimal(18,2)`; no float/double in migrations. Unique constraints are per-tenant for CIF/CNIC/mobile/email/application_no/account_no/voucher_no/wallet_no/references/idempotency keys/merchant_code. FKs are single-column (same-tenant integrity is application-enforced). No DB triggers/CHECK constraints for ledger immutability.

## Jobs / scheduler / events
Jobs: `DeliverSimulatedCallback` (tenant-carrying, retries 5, backoff 5/15/60/300), `ResetDemoEnvironment`. Scheduler: daily servicing 06:00, month-end; both iterate tenants inside `TenantContext::run`. No payment-expiry sweeper. `queue.after_commit=false`. Broadcast channels in `routes/channels.php` (`tenant.{id}.ops`, `App.Models.User.{id}`, `platform.health`).

## Integrations (all simulators)
`IntegrationManager::call()` selects simulator unless a setting is `live`; credentials encrypted per tenant (`IntegrationSetting`), masked in UI. Providers: NADRA Verisys, CNIC OCR, liveness, AML, Tasdeeq, Data Check, Raast, sponsor bank, Easypaisa, JazzCash, 1Bill/1LINK, SMS/WhatsApp/email, e-sign. Webhook route per tenant/provider with an internal HMAC scheme.

## Files / documents
Private disk (`documents`, `serve=false`), path `tenants/{id}/…/{uuid}`, MIME sniff, 5 MB, jpg/png/webp/pdf, authorised download controller with nosniff/CSP, no delete endpoint. No `public/storage` link.

## Tests and tooling
`tests/Feature/{Api,Core,Customer,Finance,Ops,Platform,Reports,Security,Vendor}`, `tests/Unit`, `tests/Smoke` (dev DB crawl), `scripts/concurrency_check.php`, `scripts/smoke.php`. `RefreshDatabase` guard refuses non-`*test*` DB. No CI, no static analysis, no pint config. `composer audit`: 15 advisories (F-30); `npm audit --omit=dev`: 0.

## Not inspectable from this host
Web-server/FPM/TLS config, proxy/CDN topology, network exposure of DB/Redis/Reverb/Horizon, production `.env`, backups/restore, hosting country, GitHub repo visibility.
