# Remediation Plan (proposal — nothing implemented; awaiting owner approval)

Principles (rules §4 Stage 4, §27): smallest safe change; failing regression test first; focused tests then regression suites; diff review; documentation (`docs/` + `docs/CHANGELOG.md` per CLAUDE.md) and `security/CHANGELOG_SECURITY.md`; no stack change; no rewrite of financial history. Run tests only with `bootstrap/cache/config.php` cleared and against `amcl_test` (config-cache incident noted in project memory).

## Phase 0 — Owner decisions and non-code actions (before/alongside any code)
| # | Action | Needs | Findings |
|---|---|---|---|
| 0.1 | Answer AD-01 (is the hosted build production?) and AD-12 (dump data/remote visibility). | owner | F-01, F-11 |
| 0.2 | On any reachable host: set `AMCL_DEMO_MODE=false`, `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL` ≥ warning; keep demo mode only on an isolated host. | ops | F-01, F-12, F-29 |
| 0.3 | Remove `amcl.sql` from the index, add `*.sql`/`*.dump` to `.gitignore`, purge history (`git filter-repo`, force-push), restrict the remote, rotate APP_KEY + demo passwords/TOTP on anything seeded from it. **History rewrite is destructive for clones — needs explicit approval.** | owner | F-11 |

## Phase 1 — P0: stop account takeover and settlement blocking (days)
| # | Change | Depends | Regression tests | Findings |
|---|---|---|---|---|
| 1.1 | Central `Simulation::enabled()` guard for every OTP/TOTP/temp-password disclosure (web + API, 8 Livewire components, 4 API controllers); boot assertion refusing `production` + demo; production-safe `.env.example`. | AD-01 | production flag → no `demo_otp`; boot fails | F-01 |
| 1.2 | `Register`: `#[Locked]`/session-held pending id, require unverified customer, throttle resend/verify; make OTP attempts persistent across re-issue and `verify()` atomic. | — | tampered `userId` refused; 6th attempt blocked in parallel | F-02, F-17 |
| 1.3 | `CallbackProcessor`: verify signature first; never persist/dedupe unsigned under claimed id; bounded storage; type-check array inputs. | — | unsigned-then-signed settles; HTTP-level forged/replayed/concurrent | F-03 |
| 1.4 | Horizon: env-independent `Horizon::auth` on a dedicated permission. | AD-04 | `/horizon` 403 under `local` | F-12 |
| 1.5 | `composer update laravel/framework 'symfony/*' --with-dependencies` (within `^12`/7.4); run full suite. | — | `composer audit` clean | F-30 |

## Phase 2 — P1: authorization and data-integrity gaps (1–2 weeks)
| # | Change | Depends | Findings |
|---|---|---|---|
| 2.1 | Mass-assignment sweep: `Arr::only` at every sink in F-04; `$fillable` on Customer/Vendor/Tenant/User; `#[Locked]` on id props and `$revealed`, `$detailId`, `$confirmId`, `$releaseId`, `$reviewId`, `perPage` clamp. One test per sink. | — | F-04, F-05, F-14 |
| 2.2 | Re-authorize in `render()`/actions for Disbursements, KYC, Approvals detail; fix `RecordAccess` fail-open on null branch and add branch scope where AD-05 decides. | AD-05 | F-14 |
| 2.3 | Central CSV cell sanitiser + row cap/stream for all exports. | — | F-15 |
| 2.4 | Register `EnsureUserType`/`RequireFeature`/money throttle as Livewire persistent middleware; add `AuthenticateSession`; invalidate sessions/remember token/API tokens on password change, reset, suspension; bind `mfa_confirmed_at` to the user; fix MFA open redirect. | — | F-16, F-28 |
| 2.5 | Identity immutability after KYC; reset + re-run eKYC on approved change; re-check KYC/AML/blacklist/status at approval + disbursement; customer freeze flag honoured by servicing/collections/payout; CNIC expiry rules. | AD-07 | F-06 |
| 2.6 | Vendor bank change: pending record + second-user approval + payout hold; recipient snapshot compared at release. | — | F-07 |
| 2.7 | Tenant-scope `exists:`/FK ownership in services; scope `AuditLog`, `NotificationLog`, `IntegrationLog`, `PaymentCallback`, `OtpCode`, `UserDevice`, `ApiSession`, `Role`, `SupportAccessGrant`; make `User` scope fail closed. | — | F-31 |

## Phase 3 — P2: controls that need decisions (2–4 weeks)
| # | Change | Depends | Findings |
|---|---|---|---|
| 3.1 | ApprovalEngine workflows for: wallet recall, suspense reclass/system vouchers, product versions, posting-rule changes, role/security-setting changes, vendor/blacklist changes. | AD-02/03/04 | F-08, F-09, F-10, F-13 |
| 3.2 | Tenant-admin SoD: permission ceiling; one-time activation links instead of disclosed temp passwords; server bounds + platform floors for security settings; MFA reset flow; extend MFA-privileged list; `stepUp()` on user/role/MFA/integration/audit-export actions. | AD-04, AD-08 | F-13, F-28 |
| 3.3 | Payments lifecycle: late-success → suspense; timeout/expiry sweeper; hold release on initiate failure; outbox/after-commit; disbursement-returned reversal; provider-specific signature/timestamp/replay window; value date from provider. | AD-06 | F-18, F-19 |
| 3.4 | Idempotency bound to payload hash; namespaced Livewire `$idem`; PIN lockout atomic + applied to wallet Settings; lock-order and deadlock retry. | — | F-21, F-22 |
| 3.5 | KYC fail-closed on provider failure; consent model (versioned, per-provider, withdrawable); live-mode switch truly blocked in release 1. | AD-09 | F-23, F-24 |
| 3.6 | Pricing/offer: server-side asset price from item, offer/KFS expiry + hash-bound KFS, waiver evidence, exposure caps. | AD-07 | F-26 |
| 3.7 | Collections: server-side contact window for outbound SMS/WhatsApp, real recording reference or downgraded requirement, PII-minimised SMS. | AD-07 | F-27 |

## Phase 4 — Hardening and verification (parallel with 3)
| # | Change | Findings |
|---|---|---|
| 4.1 | DB-level immutability for `journal_lines`, `wallet_ledger_entries`, `audit_logs` (triggers or restricted grants), remove cascade deletes from financial/audit FKs, unique `reversal_of_id`, audit redaction beyond key names. | F-20 |
| 4.2 | Documents: malware scan + quarantine state, EXIF strip, PDF/polyglot checks, SoD on `verify`, CSP/sandbox for generated HTML, staff-download audit for all sensitive types. | F-25 |
| 4.3 | Deployment: `trustProxies` with explicit list, `trustHosts`, `SESSION_SECURE_COOKIE`, absolute session timeout, file permissions, Reverb origins, move `laravel/tinker` to dev. | F-29 |
| 4.4 | CI (tests + `composer audit` + static analysis + pint), missing PT tests (rate-limit, mass assignment, upload abuse, SSRF/traversal, queue replay, cache/broadcast leakage, refunds, freeze, parallel concurrency, HTTP webhook), run tests with demo mode **off**. | F-33 |
| 4.5 | Structure sequencing for Ijarah/DM/Salam/Musharakah/Mudarabah; prepayment enforcement. | F-32 |
| 4.6 | Pre-VAPT release gate (rules §28): staging with synthetic data, role matrix, API inventory, rules of engagement; independent VAPT engagement (SOW) — **not replaced by this audit**. | all |

## Gate
Per rules §27/§28: a module is not security-approved while any applicable Critical/High/Medium remains open. Recommended first approval: **Phase 0 + Phase 1** (smallest, highest risk reduction), then Phase 2 in batches.
