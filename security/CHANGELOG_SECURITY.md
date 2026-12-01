# Security Changelog

No security remediation has been made. This file records changes after owner approval, with test evidence (rules §3, §27).

| Date | Change | Finding | Tests / evidence | Migration / rollback notes |
|---|---|---|---|---|
| 2026-12-01 | Audit only: created `security/` reports. No application code, config, migration, database or secret was changed by the audit. | — | static review; no tests run | n/a |

Pre-existing, unrelated change made earlier in this session at the owner's request (not a security fix): the web "DEMO ENVIRONMENT" banner is hidden by default behind `AMCL_SHOW_DEMO_BANNER` (see `docs/CHANGELOG.md`). It is relevant to F-35.
