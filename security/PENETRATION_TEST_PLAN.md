# Penetration / Verification Test Plan

**Not executed.** The audit was static and read-only; no test or exploit attempt was run. This plan lists what to run (staging/local with synthetic data only, provider simulators, `APP_ENV` ≠ production, **demo mode both on and off**). Existing automated coverage comes from the API/tests reviewer (static assessment; tests were not run). Run PHPUnit only with `bootstrap/cache/config.php` cleared and `DB_DATABASE=amcl_test`.

## Prerequisites
Staging isolated from production, synthetic users per role (platform admin/support, tenant admin, branch manager, loan officer, finance maker/checker, KYC officer, recovery officer, visit officer, vendor user, customer ×2 in tenant A, customer in tenant B), two tenants, provider simulators, a sandbox webhook sender, a parallel-request tool (e.g. `xargs -P`/k6) against a scratch DB, written approval for test window.

## Test catalogue with existing coverage and the finding each should prove
Coverage: **Y** covered, **P** partial, **N** none (static assessment).
| PT id | Coverage | Add / run to confirm | Finding |
|---|---|---|---|
| PT-AUTH-01 | P | per-account + IP lockout for web login/forgot/register/OTP; compare messages/timing for unknown vs locked vs wrong password; assert 429 | F-17 |
| PT-AUTH-02 | P | reuse session after password change/reset/suspension; remember-cookie after reset; livewire update as suspended customer/vendor | F-16 |
| PT-AUTH-03 | Y/P | call protected routes without MFA; log in, MFA, logout, log in as another user in same browser; `?return=//evil.test` | F-16, F-28 |
| PT-AUTH-04 | P | change ids on disbursement/KYC/approval/audit detail props as `*.view`-only users | F-05, F-14 |
| PT-AUTH-05 | P | `roles.manage` adding permission to own role; `config.manage` disabling MFA/approvals; lower role invoking admin actions | F-13 |
| PT-AUTH-06 | P | `$wire.set('userId')`, `revealed`, `detailId`, `confirmId`, `releaseId`, `reviewId`, `perPage`; call hidden methods | F-02, F-05, F-14 |
| PT-AUTH-07 | **N** | extra keys in `brand`, `contact`, `personal`, `address`, `edit`, `findings`, vendor-request form (`iban`, `features`, `status`, `mobile`, `skip_proof`, `markup_share_pct`) | F-04 |
| PT-AUTH-08 | P | other-branch customer/loan/visit/wallet/payment/report/approval; null-branch user | F-14 |
| PT-AUTH-09 | P | vendor fetching `/documents/{id}` of own vendor's application; guarantor sees only own | F-14 |
| PT-AUTH-10 | P | export with `perPage=100000`; formula payload in `full_name` | F-14, F-15 |
| PT-TEN-01 | P | tamper tenant in URL/header/Livewire state/Host/`X-Forwarded-Host` | — |
| PT-TEN-02 | Y/P | tenant A reading tenant-B audit `detailId`; FK ids (`toBranch`, `parent_id`, journal dimensions) | F-05, F-31 |
| PT-TEN-03 | **N** | tamper `DeliverSimulatedCallback` payload; run commands with no context (`User` scope) | F-31 |
| PT-TEN-04 | **N** | cache-key collisions, broadcast channel subscribe, Horizon payload exposure | F-12 |
| PT-TEN-05 | Y | platform_support vs tenant PII incl. Horizon/Queues; admin password reset path | F-12, F-13 |
| PT-TEN-06 | P | same CNIC/mobile across tenants; same-tenant register/forgot messages | F-17 |
| PT-KYC-01 | P | OTP replay/purpose swap/entity swap (e-sign A→B); parallel guesses >5; demo flag in production | F-01, F-17 |
| PT-KYC-02 | P | submit/approve/disburse after blacklist/AML hit/suspension | F-06 |
| PT-KYC-03 | P | provider timeout/5xx/empty/malformed for NADRA/AML/bureau | F-23 |
| PT-KYC-04 | P | provider call before/after consent withdrawal; client-chosen bureau provider | F-24 |
| PT-KYC-05 | Y | AML hold clearance by unauthorised role; blacklist deactivation | F-23 |
| PT-KYC-06 | P | change name/DOB/CNIC expiry/mobile/email/address post-KYC via web, staff edit, extra keys | F-04, F-06 |
| PT-KYC-07 | **N** | renamed executable, polyglot PDF, oversized, SVG/HTML, EICAR | F-25 |
| PT-KYC-08 | Y | download another customer's/branch's documents | F-14 |
| PT-KYC-09 | **N** | EXIF/GPS retention, download headers, filenames, log content | F-25 |
| PT-KYC-10 | **N** | CNIC expiry at financing, wallet upgrade, repayment | F-06 |
| PT-FIN-01 | P | alter `asset_price`/`down_payment` in customer Apply component | F-26 |
| PT-FIN-02 | **N** | declared obligations/income, concurrent applications, own-instalment DBR | F-26 |
| PT-FIN-03 | P | KFS/offer expiry, tamper snapshot | F-26 |
| PT-FIN-04/05 | Y | approval order; self-approval across two roles | F-32 |
| PT-FIN-06 | **N** | edit material fields after approval for finance approval types | F-32 |
| PT-FIN-07/08/12 | P/**N** | out-of-order structure steps for Ijarah/DM/Salam; executed-contract mutation | F-32 |
| PT-FIN-09 | P | vendor/customer IBAN change then release | F-07 |
| PT-FIN-10 | P | cooling-off waive before window, by staff, with client clock changed | F-26 |
| PT-FIN-11 | P | activate product without Shariah approval; withdrawal | F-10 |
| PT-FIN-13 | P | rejection wait vs closure wait | F-26 |
| PT-FIN-14 | **N** | reminders/collections/payouts after deceased/fraud freeze | F-06 |
| PT-PAY-01 | P | **parallel** transfers > balance (scratch DB; script exists, extend to same-key, holds, reversals) | F-22 |
| PT-PAY-02 | P | negative/zero/>2dp/`1e3`/string/overflow in every money form | Low/Info group |
| PT-PAY-03 | P | same key different payload; duplicate provider ref; `payBill` replay | F-21 |
| PT-PAY-04 | P | forged/altered/stale/wrong-secret webhook **over HTTP**; unsigned-then-signed | F-03, F-18 |
| PT-PAY-05 | P | concurrent replay of valid callback | F-03 |
| PT-PAY-06 | P | callback for another tenant/customer reference | — |
| PT-PAY-07 | Y | N/A today (no redirect-success flow) | — |
| PT-PAY-08 | P | change beneficiary/IBAN/merchant then pay | F-07 |
| PT-PAY-09 | Y | failure after hold; initiate throws; release then provider down | F-19 |
| PT-PAY-10/12 | Y | unbalanced journal; closed period incl. wallet callback in closed period | F-19 |
| PT-PAY-11 | P | direct update/delete of `journal_lines`/`wallet_ledger_entries`/`audit_logs` via query builder/SQL | F-20 |
| PT-PAY-13/14 | **N** | duplicate/over-refund; recall from payee | F-08 |
| PT-PAY-15/16 | P/Y | reclass without second user; duplicate parallel reclass; late success after failed | F-09, F-19 |
| PT-PAY-17/18/19/20 | **N** | fund-utilisation race; safeguarded outflow via posting-rule remap; bill-inquiry tampering; provider value date | F-19, F-22 |
| PT-OPS-01/02/03/04 | P/**N** | outbound SMS outside window (06:00 job), exemption spoof, third-party contact, recording | F-27 |
| PT-OPS-05/06 | P | GPS/time spoof; NOC with dues | F-27 |
| PT-OPS-07 | P | other branch/tenant reports | F-14 |
| PT-OPS-08 | **N** | `=cmd()` in `full_name` → export | F-15 |
| PT-OPS-09/10 | **N** | bulk id tampering; PII in SMS | F-14, F-27 |
| PT-OPS-11 | P | update/delete audit via SQL; cascade; alert on audit failure | F-20 |
| PT-OPS-12 | Y | platform dashboards PII | — |
| PT-INF-01/09 | P/N | production boot with demo flag and `APP_ENV=local`: `/horizon`, debug pages | F-01, F-12 |
| PT-INF-02 | **N** | secret scan of repo + history (dump already found) | F-11 |
| PT-INF-03 | P | headers behind real proxy; HSTS; Secure cookie | F-29 |
| PT-INF-04 | **N** | composer/npm audit in CI | F-30 |
| PT-INF-05 | **N** | provider `base_url`/webhook forwarding SSRF; path traversal | F-33 |
| PT-INF-06 | **N** | OTP/KYC/bureau/notification/export cost exhaustion | F-17 |
| PT-INF-07 | **N** | encrypted backup restore | AD-08 |
| PT-INF-08 | P | replay failed jobs; duplicate events | F-19 |
| PT-INF-10 | **N** | oversized payload, deep pagination, `perPage` abuse | F-14 |

## Pre-VAPT gate (rules §28)
Not met: Critical/High open (F-01…F-16); no CI; no backup/restore evidence; deployment not inspected. Independent VAPT remains a separate SOW deliverable and is **not** replaced by this review.
