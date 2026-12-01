# Trust Core Security & Development Audit — Executive Summary

**Scope:** existing Laravel 12 / Livewire 3 platform (customer portal, ops/LMS/FMS/wallet, vendor portal, platform admin, mobile API) against `AMCL_Laravel_Livewire_Security_Audit_Rules_for_Claude_Code.md` and the Al-Mawakhat SOW v1.0.
**Baseline:** `master` @ `f692e96`; PHP 8.5.4, Laravel 12.70.1, Livewire 3.8.11, MySQL, Redis.
**Method / limits:** static, read-only review by six parallel reviewers covering all 131 Livewire classes, 269 routes, services, models, migrations, jobs, API, tests and docs. Several headline claims were re-read in source by the lead auditor (F-01, F-02, F-03, F-04, F-05, F-11, and parts of F-06 and F-14). **Nothing was run or exploited; no tests were executed; the deployed host was not inspected.** This is not an independent penetration test or certification. No application code, config, migration or data was modified (only `security/` was created).

## Overall risk: HIGH as shipped; the architecture is sound underneath
The core money and tenancy design is better than typical: wallet balances have a single writer with row locks, the ledger enforces double-entry and closed periods, tenant scope fails closed, the mobile API's token handling is strong, and approvals compare user ids. The risk comes from (a) **demo-mode defaults that are unsafe if reachable**, (b) a **cluster of Livewire tamper/mass-assignment gaps**, and (c) **several single-user controls where the SOW and rules require maker-checker**.

## Counts (details in `FINDINGS_REGISTER.md`)
| Severity | Count | Items |
|---|---|---|
| Critical (conditional on demo mode / `APP_ENV=local` on a reachable host, which is how `.env` ships) | 2 | F-01, F-02 |
| High | 14 | F-03 … F-16 |
| Medium | 18 | F-17 … F-33, F-35 |
| Low / Info | grouped | see register |

## The five things to look at first
1. **F-01/F-02 — account takeover.** With `AMCL_DEMO_MODE=true` (set in `.env` and `.env.example`), the unauthenticated `POST /api/v1/auth/password/forgot` returns the reset OTP, and the web registration page lets any guest log in as any user by changing a Livewire `userId`. The mobile release build points at `financing.sadamhussain.com`; whether that host runs demo mode is the first question (AD-01).
2. **F-11 — `amcl.sql` is committed and pushed** (289 accounts with bcrypt hashes, a shared documented password, a shared TOTP secret, ~590 CNIC-format strings, audit rows with IPs). Repo visibility is unknown (AD-12).
3. **F-03 — unsigned webhook requests can permanently block a real settlement** by pre-claiming its event id.
4. **F-04/F-05/F-14 — Livewire tampering:** unlocked arrays/ids allow mass assignment of tenant features, vendor IBAN, customer mobile/branch, cross-tenant audit reads, and unmasked CNIC/IBAN reveal; `perPage` bypasses export permission.
5. **F-06…F-10, F-13 — missing maker-checker/controls:** identity edits after KYC, vendor bank change, operator wallet recall, suspense reclassification, product/Shariah changes, tenant-admin self-escalation.

## What passed (evidence in `evidence/*.md`)
Wallet single-writer + locks; double-entry and closed-period enforcement; callback order-lookup/amount/HMAC/`hash_equals`/state-machine; disbursement and vendor-payment maker≠releaser; mobile API token design and ownership 404s; fail-closed tenant scope and per-tenant uniques; support-access dual control; nonce CSP and headers; bcrypt-12; MFA TOTP with replay guard; no SQL-injection sinks found; safe Blade output; private authorised document downloads; immutable audit model.

## Honest status of the scope
Everything external is a **simulator** (NADRA, bureau, AML, e-sign, Raast, wallets providers, SMS). There is no live adapter, no CI, no backup/DR evidence, no independent VAPT, and the stack differs from the SOW target (recorded as D-024). Several SOW items are PARTIAL/NOT IMPLEMENTED (see `REQUIREMENT_CONTROL_MATRIX.md` §B). Also: the web demo banner was hidden at your request earlier in this session, the mobile app strips "simulated" labels, and the UI claims Pakistan data residency without evidence — a transparency decision for you (AD-01, AD-08, F-35).

## Deliverables (this folder)
`SECURITY_AUDIT_SUMMARY.md` · `REPOSITORY_INVENTORY.md` · `REQUIREMENT_CONTROL_MATRIX.md` · `PENETRATION_TEST_PLAN.md` · `FINDINGS_REGISTER.md` · `DECISIONS_REQUIRED.md` · `REMEDIATION_PLAN.md` · `CHANGELOG_SECURITY.md` · `evidence/` (six reviewer reports with file:line detail, route inventory, PASS lists).

## Recommended next step (awaiting your approval)
Approve **Phase 0 + Phase 1** of `REMEDIATION_PLAN.md` first (demo/OTP guard, registration lock, webhook inbox order, Horizon gate, dependency upgrade, dump removal) and answer **AD-01** and **AD-12**. Nothing will be changed until you approve.
