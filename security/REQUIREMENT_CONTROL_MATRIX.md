# Requirement → Control Matrix

Status: PASS · FAIL · PARTIAL · NOT IMPLEMENTED · NOT APPLICABLE · NEEDS DECISION. A screen existing is not PASS. "Test" = existing automated test (not run in this audit). Findings refer to `FINDINGS_REGISTER.md`.

## A. Security controls (audit standard Part B)
| Control (rules §) | Status | Implementation / evidence | Existing test | Findings |
|---|---|---|---|---|
| Auth on every non-public route/action (§5) | PARTIAL | All ops/platform routes have auth+type; a `need()` exists in every routed ops/platform component; no route-level `can:`; `/livewire/update` skips `EnsureUserType`/`RequireFeature`/throttle | SecurityHardeningTest (MFA) | F-16 |
| Password hashing (§5) | PASS | bcrypt 12, hashed cast `User.php:45` | — | — |
| Reset-token expiry/single-use, password policy (§5) | PARTIAL | tenant policy settings exist but unbounded (min length can be 0); no breached-password check/history | — | F-13, F-28 |
| Login/OTP brute-force + enumeration (§5, PT-AUTH-01) | FAIL | web guest flows unthrottled; lockout message precedes password check; unknown users skip `Hash::check`; OTP attempts reset on re-issue; API partly good (api-auth/api-otp throttles) | none (TST-01) | F-17 |
| Session regenerate/invalidate (§5, PT-AUTH-02) | PARTIAL | regenerate on login + logout invalidate PASS; no invalidation on password change/reset/suspension; no `AuthenticateSession` | partial | F-16 |
| Cookie flags / HTTPS / timeouts (§5, §16) | PARTIAL | nonce CSP + headers PASS; `SESSION_SECURE_COOKIE` unset, no trustProxies, 120-min idle only, no absolute timeout | — | F-28, F-29 |
| MFA for internal users (§5, PT-AUTH-03) | PARTIAL | TOTP+replay guard+recovery codes PASS; privileged subset only, vendors excluded, reset path not implemented, `mfa_confirmed_at` not user-bound | SecurityHardeningTest | F-13, F-16, F-28 |
| Customer OTP random/short/single-use/bound (§5, PT-KYC-01) | PARTIAL | hashed, TTL, 5 attempts, purpose+identifier bound; not entity-bound; non-atomic verify; returned to clients in demo mode | partial | F-01, F-17, F-28 |
| Device binding (§5) | PARTIAL | API: token bound to installation id (client-chosen, not attestation); web: sha256(UA\|user) | — | F-28 |
| RBAC / permission matrix (§6) | PARTIAL | 106 permission keys all referenced, none undefined; role admin validated; but no ceiling for `roles.manage` and many sensitive actions single-user | partial | F-13 |
| Livewire public-property tampering (§6, PT-AUTH-06) | FAIL | 3 `#[Locked]` in whole app; unlocked ids/arrays at ≥10 sinks | partial | F-02, F-05, F-14 |
| IDOR/BOLA (§6, PT-AUTH-04) | PARTIAL | customer/vendor/API ownership PASS; staff detail screens leak (disbursement, KYC, approvals, audit) | CustomerFlowsApiTest | F-05, F-14 |
| Branch/assignment boundary (PT-AUTH-08) | PARTIAL / NEEDS DECISION | fail-open on null branch; many modules unscoped | partial | F-14 |
| Vendor/guarantor/corporate scope (PT-AUTH-09) | PARTIAL | vendor order scope PASS; vendor can fetch all docs of its applications; guarantor link PASS | partial | F-14, F-24 |
| Mass assignment (§8, PT-AUTH-07) | FAIL | `$guarded` everywhere; raw array fill at ≥10 sinks | none | F-04 |
| Tenant isolation (§7, PT-TEN-01/02) | PARTIAL | fail-closed scope, route-binding order, per-tenant uniques, tenant-carrying jobs PASS; audit detail leak, unscoped FK `exists:`, 9 unscoped models, `User` fails open | TenantIsolation tests (Y for TEN-02/05) | F-05, F-31 |
| Platform admin data blindness (PT-TEN-05, OPS-12) | PARTIAL | UI aggregates only; support access dual-controlled (but unlocks only aggregates); Horizon payloads; admin password reset | Y | F-12, F-13 |
| Cross-tenant enumeration (PT-TEN-06) | PARTIAL | cross-tenant PASS; same-tenant enumeration via register/forgot | partial | F-17 |
| SQL injection / sorting (§8) | PASS | all `applySort()` allow-listed; no user input into raw SQL | — | — |
| XSS (§8) | PASS | 5 `{!!}` uses all escaped; no `x-html`/`innerHTML`; generated HTML served inline is latent | — | F-25 |
| CSRF (§8) | PASS | CSRF except `webhooks/*` | — | — |
| Safe error responses (§8) | PASS | API JSON handler hides internals even with debug on | AuthApiTest | — |
| File uploads / documents (§9) | PARTIAL | private disk, uuid, MIME sniff, authz download PASS; no malware scan/EXIF/polyglot | partial | F-25 |
| Webhook auth/idempotency (§10, PT-PAY-04/05) | FAIL | HMAC + hash_equals + order lock + unique event id exist, but inbox poisoning, parsed-body HMAC, no replay window | service-level only | F-03, F-18 |
| SSRF / provider URL config (§10, PT-INF-05) | PARTIAL | live adapters absent; provider `base_url` is a stored setting; no allow-list/private-range block reviewed | none | F-33 |
| Provider fail-open (§10, PT-KYC-03) | PARTIAL | bureau/guarantor-AML fail closed; `runEkyc` AML/NADRA fail-open; live switch not hard-blocked | partial | F-23 |
| Wallet balance integrity (§11, PT-PAY-01) | PASS (code) / PARTIAL (proof) | sole writer `WalletLedger`, row locks sorted, no negatives; proof is one forked scenario | partial | F-22 |
| Decimal money (§11) | PASS | bcmath strings, decimal(18,2); rounding instead of rejecting >2dp | Unit | Low/Info group |
| Double-entry / closed period (§11, PT-PAY-10/12) | PASS | balance enforced in `persist()` in a transaction; closed-period on post/reverse/backdate | Y | — |
| Ledger append-only (§11, PT-PAY-11) | PARTIAL | `JournalVoucher` guard only; no DB-level controls; cascades | partial | F-20 |
| Reserve/settle exactly once (PT-PAY-09) | PARTIAL | capture/release exactly-once PASS; orphan holds, no sweeper | Y | F-19 |
| Reconciliation/suspense (PT-PAY-15/16) | FAIL / NEEDS DECISION | self-generated statements; reclass without maker-checker | Y (basic) | F-09, F-19 |
| Maker-checker (§12, PT-FIN-05) | PARTIAL | ApprovalEngine user-id SoD PASS; many single-user sensitive actions | Y | F-08..F-10, F-13 |
| State machines (§12) | PASS (applications) / PARTIAL (others) | all application changes via `transition()` | Y | F-32 |
| Audit log (§13, PT-OPS-11) | PARTIAL | model immutable, redaction, tenant viewer, audited export; no DB WORM, cascade delete, key-name masking | partial | F-20 |
| Sensitive data in logs/notifications (§13, PT-OPS-10) | PARTIAL | OTPs masked in integration logs; SMS bodies stored clear | none | F-27 |
| Data residency (§13) | NEEDS DECISION | no evidence; UI claims Pakistan | — | F-35, AD-08 |
| Shariah invariants (§14) | PARTIAL / NOT IMPLEMENTED | late-charity accrual/posting correct; no Shariah maker-checker, no structure sequencing beyond Murabaha | partial | F-10, F-32 |
| Rate limiting / cost (§15) | FAIL (web) / PASS (API) | | none | F-17 |
| Secure deployment (§16) | PARTIAL / NOT VERIFIED | headers PASS; env defaults unsafe; deployment config not inspectable | — | F-12, F-29 |
| Dependencies (§16, PT-INF-04) | PARTIAL | 15 advisories, none reachable | none | F-30 |
| Secrets in repo (PT-INF-02) | FAIL | committed dump + demo credentials; no live secrets found | none | F-11 |

## B. SOW / project scope (requirements map from the API/requirements review)
| Area | Status | Notes |
|---|---|---|
| Consents, KFS EN/UR, cooling-off, NOC, grievance, live ledger, audit trail, wallet-to-wallet, RBAC+MFA, tenant isolation, encrypted per-tenant integration credentials, FMS core (COA, JV, periods, posting) | PASS (functional) | security gaps above still apply |
| CNIC OCR, NADRA, liveness, AML, credit bureau, e-sign, disbursement/Raast, 1Bill/Easypaisa/JazzCash, top-up/withdrawal/bills/merchant QR, SMS/WhatsApp/email | SIMULATOR ONLY | no live adapter exists; e-sign is app OTP + printable HTML, not an accredited CSP; no EMVCo QR |
| 12+ products | PARTIAL | 8 seeded per tenant |
| Guarantor remote signing | PARTIAL | signed-link flow exists; docs say it doesn't |
| Reminders / push | PARTIAL | push absent; sends not window-gated |
| Staff device binding | PARTIAL | tracking only |
| Collections conduct (recording, third-party rules) | PARTIAL / NOT IMPLEMENTED | recording ref fabricated |
| Payroll/tax, object storage (signed URLs, malware scan, retention) | PARTIAL | |
| Mobile app | PARTIAL | exists; no pinning/attestation |
| Live providers; DB-per-tenant; per-tenant subdomains; NestJS/Postgres/Next stack; CI/CD with dependency checks; backups/DR/restore tests; performance benchmarks; independent VAPT; salary disbursement; push; live chat | NOT IMPLEMENTED | stack divergence recorded as D-024 |
| Data residency; safeguarding model (D-001); profit recognition (D-004); regulatory templates (D-015); DPN/affidavit e-sign (D-013); provisioning rates | NEEDS DECISION | |
| Docs vs code | PARTIAL | `KNOWN_LIMITATIONS`/D-016 say staff MFA not enforced (code enforces for privileged roles); DFS 6.5 "done" but recording is simulated |
