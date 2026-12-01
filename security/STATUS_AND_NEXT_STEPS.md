# Audit Status & Next Steps (saved 2026-12-01)

Audit-only so far: **no application code has been changed.** Source reports: `SECURITY_AUDIT_SUMMARY.md`, `FINDINGS_REGISTER.md` (F-xx ids), `REMEDIATION_PLAN.md`, `DECISIONS_REQUIRED.md` (AD-xx ids).

## Owner answers received
- **AD-01:** the hosted build is a **demo for now**; it moves to a production server once all APIs are integrated.
- **AD-12:** `amcl.sql` was reported removed and the GitHub repo is **private** (authorised people only).
  - **Update 2026-12-01:** commit `cb4018a` removed `amcl.sql` from the tree. It remains in git history (commits `fc8a015`, `b2356f5`) until history is purged (force-push not yet approved). `*.sql` is not yet in `.gitignore`.

## Already done / sound (no work needed)
Wallet single-writer + row locks, no negative balances; double-entry + closed-period enforcement; maker≠releaser on disbursement/vendor payments; server-resolved recipients; fail-closed tenant scope, per-tenant uniques, tenant-carrying jobs, support-access dual control; mobile API token design, ownership 404s, idempotency keys; CSP/security headers, bcrypt-12, session regeneration on login, TOTP MFA with replay guard; no SQL-injection sinks, safe Blade output; private authorised audited document downloads; immutable audit model; all permission keys defined; test-DB guard. Done in this session: web demo banner hidden by default (`AMCL_SHOW_DEMO_BANNER`).

## Fix now (before anything else)
- [ ] 1. OTP/TOTP disclosure only when demo mode **and** not production **and** demo tenant; refuse boot in production with demo on; production-safe `.env.example` — F-01
- [ ] 2. Registration page: `#[Locked]`/session-held user id, require unverified customer, throttle — F-02
- [ ] 3. Webhook: verify signature before duplicate lookup; don't persist unsigned under claimed id — F-03
- [ ] 4. Horizon: env-independent gate on its own permission — F-12
- [ ] 5. Upgrade `laravel/framework` + `symfony/*` within current constraints; `composer audit` clean — F-30
- [ ] 6. Mass-assignment allow-lists + `#[Locked]` at F-04/F-05/F-14 sinks (tenant brand, vendor contact/IBAN, customer profile, vendor request, audit `detailId`, `revealed`, disbursement/KYC/approval ids, `perPage` clamp)
- [ ] 7. `amcl.sql`: untracked in `cb4018a`; still to do: add `*.sql`/`*.dump` to `.gitignore`; decide on history purge — F-11

## Update / fix next
- [ ] Livewire persistent middleware (status, feature, money throttle); session/token invalidation on password change, reset, suspension; MFA open redirect — F-16, F-28
- [ ] CSV formula neutralisation + row cap — F-15
- [ ] Identity immutable after KYC; re-check KYC/AML/blacklist at approval and disbursement; customer freeze flag — F-06
- [ ] Vendor bank change: pending + second approver + payout hold — F-07
- [ ] Tenant-scope `exists:`/FK ids; scope 9 unscoped models; `User` scope fail-closed — F-31
- [ ] Web guest rate limits, lockout/enumeration messages, OTP attempt persistence — F-17

## Needs owner decision first (see `DECISIONS_REQUIRED.md`)
Operator wallet recall (AD-02); Shariah/product maker-checker (AD-03); tenant-admin SoD and platform reset (AD-04); branch-scoping model (AD-05); offer expiry, cooling-off waiver, CNIC expiry, freeze policy (AD-07); residency, session timeouts, hostnames/proxies (AD-08); consent/audit/malware policy (AD-09).

## Deferred until real APIs are integrated
Provider webhook signature/replay scheme (F-18); late/returned payments, timeouts, real reconciliation (F-19, F-09); NADRA/AML/bureau live failure handling (F-23); real e-sign/SMS/call recording; independent VAPT, CI, backups/DR.

## Go-live gate
Do not point a production tenant at this build while any Critical/High (F-01…F-16) is open, demo mode is on, or `APP_ENV=local`/`APP_DEBUG=true`. Independent VAPT is a separate SOW deliverable.
