# MVP release checklist and independent review input (OPS-006)

Status: **BLOCKED — not ready for release.** This checklist is the release evidence package input for OPS-006 (PRD Sections 18 and 21). It was prepared by the implementation agent from repository evidence on 2027-01-02. It is not an independent review sign-off: an independent reviewer must run the PRD Appendix B review and the product owner must sign off GATE-015.

## Release recommendation

**BLOCKED.** Application-level behavior has broad automated coverage, but mandatory release gates fail or are unverified:

- No backup/restore procedure or evidence (OPS-004; SEC-CHECK-18; GATE-011/GATE-014).
- No production scheduler/worker deployment, HTTPS termination, monitoring/alerting, or rollback procedure (OPS-002/OPS-004; TECH-DEC-006; GATE-002/GATE-009/GATE-013/GATE-014).
- No production mail provider/sender identity selected or verified (DEC-005 dev `log` only; GATE-009).
- Frontend countdown is not wired into the invitation page and has no browser acceptance test (REQ-TIME-004/005; GATE-010).
- Requirements traceability matrix is stale relative to the task board and needs reconciliation before GATE-015.
- Production capacity inputs remain open (DEC-023; OPS-005 harness-only baseline).

## MVP release gates (PRD Section 21)

| Gate | Evidence checked | Status |
| --- | --- | --- |
| GATE-001 Scope and decisions | DEC-002/003 deadline values approved (one calendar month after `2026-11-15T10:31:27+07:00`); DEC-009 one invitation per email; DEC-019 path; DEC-021 completed-link read-only. Open decisions remain: DEC-010/DEC-012/DEC-020 (business limits), DEC-022 (delivery row granularity), DEC-016 (revoke/reissue not approved, ADMIN-006 not started), TECH-DEC-002 (admin session timeout). | PARTIAL |
| GATE-002 Environment | Secrets externalized: only `backend/.env.example` tracked, `.env` ignored, CI Gitleaks full-history scan and dependency audits; missing deadline/event config fails safely. No production configuration validator, HTTPS enforcement, or deployment configuration exists (OPS-004/TECH-DEC-006). | PARTIAL |
| GATE-003 Database | CI runs `php artisan migrate --force` and `migrate:rollback --force` on PostgreSQL 18 on every push/PR; `SchemaIndexAndForeignKeyTest` and schema tests verify FKs, unique constraints (invitation email/token hash/registration code/registration invitation_id), indexes, and delete rules. | PASS (application scope) |
| GATE-004 Invitation security | 256-bit CSPRNG token, hash-only storage, unique/partial-active indexes, expiry/revocation, generic unavailable/closed responses, no-referrer/private no-store, no token in logs; SEC-CHECK-14 verified at application scope. Production web-server access-log redaction still open (OPS-004). | PASS (application scope) |
| GATE-005 Registration correctness | `RegisterInvitee` transaction with `lockForUpdate`, unique `registrations.invitation_id` backstop, `AlreadyRegisteredException`; `RegisterInviteeTest`, `InvitationPageTest` concurrent POST, and OPS-005 same-invitation burst (8 processes: 1 registration, 1 notification, 1 used token) verified. | PASS |
| GATE-006 Admin security | `EnsureUserIsAdmin` active-admin allowlist on every `admin.*` route invariant test; guest/invitee/IDOR/disabled-session coverage in `AdminAuthorizationTest`, `AdminInvitationListTest`, `AdminInvitationDeliveryHistoryTest`. Tech-DEC-002 idle/absolute timeout remains unimplemented. | PASS (scope of approved decisions) |
| GATE-007 Deadline enforcement | Server-side `RegistrationDeadline` exact-instant rejection in `InvitationResolver` and `RegisterInvitee`; `DeadlineBoundaryAndTimezoneTest` (month overflow, equality, ±1s, non-local timezone); `ExpireInvitationsCommandTest` and schedule `* * * * *`; production cron deployment remains OPS-002. | PASS (application scope) |
| GATE-008 Delayed email | `SendThankYouEmail` encrypted after-commit job, 1-hour delay from persisted `registered_at`, stored recipient, tries 4/timeout 60/backoff 60-300-900, dedupe key, one logical notification; `ThankYouEmailQueueTest`, `OneLogicalNotificationPerRegistrationTest`, `QueueReliabilityTest`, `ThankYouEmailContentTest`. | PASS (application scope) |
| GATE-009 Email operations | Invitation and thank-you delivery paths tested with `log`/fake mailers only. Production provider, sender identity, and deliverability are unresolved (DEC-005 dev only; TECH-DEC-006); production worker supervision/restart is OPS-002. | BLOCKED |
| GATE-010 Frontend | No browser acceptance test suite exists in the repository (PRD 20.3). Review found the invitation page renders `<countdown>` without loading the Vite bundle, and `resources/js/app.js` registers components via `Vue.component` on a namespace import that the Vite build flags as `[IMPORT_IS_UNDEFINED]`. Countdown accuracy/responsive/keyboard behavior is unverified in a browser. | BLOCKED |
| GATE-011 Security | SEC-001: 19/20 checks verified; SEC-CHECK-18 IN_PROGRESS (backup/restore missing, OPS-004). SEC-CHECK-20 verified after ADMIN-005 audit events; all mandatory gates must pass or have documented waiver. | BLOCKED |
| GATE-012 Privacy | DEC-008/DEC-017 and ADR-010 approved (indefinite retention, audited in-place anonymization, admin email-only visibility, DOB/gender hidden); SEC-CHECK-19 verified; no PII/token in logs/jobs/exports. Privacy-notice wording before production noted in ADR-010. | PASS (application scope) |
| GATE-013 Observability | Generic 5xx with correlation ID (`ErrorHandlingTest`), structured redacted queue failure logs (`QueueStatusCommandTest` + failure tests), `huntbazaar:queue-status` exit code contract, append-only audit events visible on admin invitation detail. Platform monitoring/paging is unselected (OPS-002/OPS-004/TECH-DEC-006). | PARTIAL |
| GATE-014 Recovery | `backend/docs/queue-operations.md` documents worker/retry/restart; no database backup/restore procedure or restore test exists (OPS-004 NOT_STARTED). | BLOCKED |
| GATE-015 Final acceptance | AC-001–AC-011 acceptance tests not executed; traceability matrix rows are stale and the GATE row is not reconciled; OPS-002, OPS-004, OPS-005 production capacity (DEC-023), and independent review sign-off are open. | BLOCKED |

## Appendix B review areas

| Review area | Evidence reviewed | Result |
| --- | --- | --- |
| Invitation lifecycle and status FK | `InvitationStatusService`, `InvitationStatusServiceTest`, `ExpireInvitationsCommandTest`, `InvitationSchemaTest` | Pass (application scope) |
| Token entropy, hashing, exposure, revocation, expiry | `InvitationTokenService` (32-byte `random_bytes`, SHA-256 hash-only, partial active index), `InvitationTokenServiceTest`, `InvitationTokenResolutionTest` | Pass (application scope); production access-log redaction open (OPS-004) |
| Invitation email binding and tampering | Stored `recipient_email_snapshot`; `InvitationDeliveryTest`, `InvitationPageTest` request-supplied identity ignored | Pass |
| GET/link-preview and one-time-use semantics | `SENT`→`OPENED` on GET without consuming token; read-only registered confirmation; DEC-021; `InvitationPageTest` | Pass (application scope) |
| Registration transaction and concurrency | `RegisterInvitee`, unique constraints, `RegisterInviteeTest`, `InvitationPageTest`, OPS-005 burst same invitation | Pass |
| Registration code generation/uniqueness/reopen | `RegistrationCodeGenerator`, `RegistrationCodeGeneratorTest` (1000 calls), `InvitationPageTest` reopen same code | Pass |
| Deadline calculation/timezone/boundaries | `RegistrationDeadline`, `DeadlineBoundaryAndTimezoneTest`, `RegistrationDeadlineTest`, `ExpireInvitationsCommandTest` | Pass (application scope) |
| jQuery + Vue countdown and frontend/backend split | `Countdown.vue`, `TickBridge.vue`, `resources/js/app.js`, `resources/views/invitation/show.blade.php` | **Fail**: component not mounted on invitation page; `Vue.component` namespace-import warning; no browser test; tick re-baselines to client `Date.now()` |
| Designer catalogue provenance/seeding/validation | `DesignerCatalogImportTest`, `designers` schema, `StoreRegistrationRequest` active-ID rule, client-side filter | Pass (data/validation scope); OPS-005 browser search latency and DEC-023 capacity open |
| Delayed queue behavior | `SendThankYouEmail`/`SendInvitationEmail` settings, `ThankYouEmailQueueTest`, `InvitationDeliveryQueueTest`, `OneLogicalNotificationPerRegistrationTest` | Pass (application scope); production worker OPS-002 open |
| Admin auth/authz/IDOR/audit | `EnsureUserIsAdmin`, `AdminLoginTest`, `AdminAuthorizationTest`, `AuditLogTest` | Pass (application scope); TECH-DEC-002 session timeout open |
| Migrations/seeders/models/constraints | `migrate` + `migrate:rollback` in CI PostgreSQL 18; `SchemaIndexAndForeignKeyTest`, `LookupSeedersTest`, `EloquentRelationshipsTest` | Pass |
| Routes/contracts/Blade escaping | `AdminAuthorizationTest` route middleware invariants; `InvitationPageTest` adversarial encoding; `AdminInvitationDeliveryHistoryTest` encoding; no raw Blade echoes | Pass |
| Privacy/PII/log redaction | SEC-CHECK-19/20 evidence, `AuditLogTest`, `ErrorHandlingTest` | Pass (application scope) |
| Mandatory security checks and tests | `docs/agent/security-checklist.md` (19/20 verified); local 2027-01-02 PHPUnit 293 (289 passed, 4 skipped)/1533 assertions; Pint; Composer/npm audits | Partial: SEC-CHECK-18 open, browser tests missing |
| Deployment/queue/backup/recovery | `queue-operations.md`, `load-testing.md`, CI workflow | **Fail**: OPS-002, OPS-004, production capacity open |
| Traceability and scope control | Task board (all P0 feature tasks VERIFIED except listed open rows); traceability matrix | **Fail**: traceability rows stale relative to task board and security checklist; AC/GATE rows not reconciled |

## Findings (ordered by severity)

### High

1. **Backup/restore missing** — OPS-004 NOT_STARTED; SEC-CHECK-18 IN_PROGRESS; GATE-011/GATE-014 blocked. Required: documented, tested backup and restore procedure on the selected platform with restore evidence.
2. **Production scheduler/worker/HTTPS/monitoring/rollback not deployed** — OPS-002/OPS-004 NOT_STARTED; TECH-DEC-006 open. GATE-002/GATE-009/GATE-013/GATE-014 blocked. Required: select deployment platform, configure cron `schedule:run`, supervised worker, HTTPS, alerting, and rollback notes.
3. **Production mail provider unresolved** — DEC-005 dev `log` driver only; no provider/sender verification (GATE-009). Required: select and verify provider, sender identity, and delivery path before release.
4. **Countdown not wired to the invitation page** — `resources/views/invitation/show.blade.php` renders `<countdown :target-date ... :server-now ...>` but does not include `@vite` (only `welcome.blade.php` does), so the component is never mounted. `resources/js/app.js` imports `* as Vue` and calls `Vue.component(...)`; `npm run build` warns `[IMPORT_IS_UNDEFINED] Import component will always be undefined` in `vue.runtime.esm-bundler.js`, which would throw at runtime. `Countdown.vue` resets `now` to `Date.now()` on each tick, losing the server-clock anchor after the first tick. Requirement REQ-TIME-004/005, GATE-010. Required: load the local Vite bundle on the invitation page, register components through the Vue app API, tick from the server-anchored offset, and add a browser regression test asserting the timer renders, ticks, and shows `Registration closed` without console errors.
5. **No browser acceptance tests** — no Dusk/Playwright/browser suite exists; PRD 20.3 requires browser coverage of invitation form, countdown, validation feedback, confirmation, and reopening a used link; OPS-005 designer search browser latency is unmeasured. GATE-010/GATE-015 blocked. Required: add runnable browser tests and record evidence.

### Medium

6. **Traceability matrix stale** — `docs/agent/traceability.md` still marks verified work as `IMPLEMENTED`/`NOT_STARTED` (e.g. REQ-AUTH-001/002/003, REQ-INV-004/007, REQ-ADMIN-003, REQ-DES-001/004, SEC-CHECK-05/07/08/09/13/14/16/17, GATE row), contradicting the task board and security checklist. Required: reconcile requirement/test evidence before GATE-015 sign-off.
7. **Open decisions affecting release** — TECH-DEC-002 (admin idle/absolute timeout; REQ-AUTH-004/005 IN_PROGRESS), DEC-016/ADMIN-006 revoke/reissue (REQ-INV-009 IN_PROGRESS), DEC-010/DEC-012/DEC-020 policy limits, DEC-022 delivery granularity, DEC-023 capacity inputs, TECH-DEC-006 deployment/backup/monitoring, production mail provider. Required: approve, defer with documented waiver, or remove affected claims.
8. **Local agent state/handoff stale** — `docs/agent/state.md` and `docs/agent/handoffs/latest.md` predate recent tasks; updated with this OPS-006 handoff.

### Low

9. **README drift** — `README.md` still says designer catalogue import and initial admin creation are "not implemented" although DATA-009 and INV-001 are VERIFIED. Required: doc cleanup.

## Release evidence package (PRD 21.1)

| Required item | Artifact / check | Status |
| --- | --- | --- |
| Migration status and schema verification output | CI PostgreSQL 18 `migrate --force` + `migrate:rollback --force` on PRs; schema tests | Available in CI logs; no production migration status captured |
| Automated test summary including concurrency and security suites | Local 2027-01-02: PHPUnit 293 tests (289 passed, 4 skipped)/1533 assertions; OPS-005 burst evidence; security tests in suite | Available; browser suite absent |
| Browser test evidence for countdown and invitation form | None | **Missing** |
| Queue worker and delayed-email verification output | `ThankYouEmailQueueTest`, `InvitationDeliveryQueueTest`, `QueueStatusCommandTest`; `queue-operations.md` | Test output available; production worker output missing (OPS-002) |
| Security scan output and exception register | CI Gitleaks full-history (SEC-003), Composer audit clean, npm audit 0 vulnerabilities (2027-01-02) | Available in CI/logs; exception register not needed while clean |
| Configuration checklist with secret values redacted | `.env.example` placeholders; README env/deadline rules; `.env` ignored | Partial: no production config checklist/validation |
| Open-decision register and approval record | `docs/agent/decisions.md` (DEC-023 open; TECH-DEC-002/006 open; DEC-016/022 open) | Available; approvals missing |
| Requirements traceability coverage report | `docs/agent/traceability.md` (stale) | **Needs reconciliation** |
| Backup/restore test evidence | None | **Missing** (OPS-004) |
| Known limitation and rollback notes | `README.md`, `backend/docs/queue-operations.md`, `backend/docs/load-testing.md`, this checklist | Partial: no deployment rollback procedure |

## Verification run (2027-01-02, local)

- `vendor/bin/phpunit` (SQLite in-memory): 293 tests, 289 passed, 4 skipped, 1533 assertions.
- `vendor/bin/pint --test`: passed.
- `composer validate --strict --no-check-publish`: valid; `composer audit --locked`: no advisories.
- `npm audit --audit-level=high`: 0 vulnerabilities; `npm run build`: built in 606 ms with the `IMPORT_IS_UNDEFINED` warning noted in finding 4.
- `git ls-files` env check: only `backend/.env.example` tracked.

## Sign-off

- Prepared by: implementation agent, 2027-01-02 (OPS-006 input; not independent review).
- Independent reviewer (PRD Appendix B): **PENDING**.
- Product owner release approval (GATE-015): **PENDING — blocked**.
