# MVP release checklist and independent review input (OPS-006)

Status: **BLOCKED — not ready for release.** This checklist is the release evidence package input for OPS-006 (PRD Sections 18 and 21). It was prepared by the implementation agent from repository evidence on 2027-01-02. It is not an independent review sign-off: an independent reviewer must run the PRD Appendix B review and the product owner must sign off GATE-015.

## Release recommendation

**BLOCKED.** Application-level behavior has broad automated coverage, but mandatory release gates fail or are unverified:

- Production mail provider/sender identity is not selected or verified (DEC-005 dev `log` only; GATE-009). The local SMTP delivery path was verified end-to-end on 2027-01-02 (`backend/docs/email-operations.md`), but production provider/sender selection, DNS authentication, and deliverability remain open.
- Frontend countdown is not wired into the invitation page and has no browser acceptance test (REQ-TIME-004/005; GATE-010).
- Production host operations are not executed: OPS-002/OPS-004 repo artifacts (nginx/systemd templates, deployment/backup/restore/rollback/incident runbook, production config validator, locally tested backup/restore scripts) are in place for the approved single-VM target (TECH-DEC-006 approved 2027-01-02), but host provisioning, DNS/TLS issuance, alert routing, off-host encrypted backup copies, and a Linux-host `nginx -t`/systemd check remain operator tasks.
- Requirements traceability matrix is stale relative to the task board and needs reconciliation before GATE-015.
- Production capacity inputs remain open (DEC-023; OPS-005 harness-only baseline).
- Independent Appendix B review and product-owner GATE-015 sign-off are pending.

## MVP release gates (PRD Section 21)

| Gate | Evidence checked | Status |
| --- | --- | --- |
| GATE-001 Scope and decisions | DEC-002/003 deadline values approved (one calendar month after `2026-11-15T10:31:27+07:00`); DEC-009 one invitation per email; DEC-019 path; DEC-021 completed-link read-only. Open decisions remain: DEC-010/DEC-012/DEC-020 (business limits), DEC-022 (delivery row granularity), DEC-016 (revoke/reissue not approved, ADMIN-006 not started), TECH-DEC-002 (admin session timeout). | PARTIAL |
| GATE-002 Environment | Secrets externalized: only `backend/.env.example` tracked, `.env` ignored, CI Gitleaks full-history scan and dependency audits. `php artisan huntbazaar:check-production-config` validates PRD 22.1 production settings (APP_ENV/DEBUG, HTTPS non-local URL, timezones, event date, fail-safe deadline, APP_KEY, real mailer/sender, database queue settings, session/cache/secure cookies, pgsql least-privilege role and queue tables) with 15 tests. `deploy/nginx/huntbazaar.conf` provides HTTPS redirect/TLS/HSTS template. Production host/env, DNS/TLS issuance, and secret-manager wiring are operator tasks. | PARTIAL (validator+template; host not provisioned) |
| GATE-003 Database | CI runs `php artisan migrate --force` and `migrate:rollback --force` on PostgreSQL 18 on every push/PR; `SchemaIndexAndForeignKeyTest` and schema tests verify FKs, unique constraints (invitation email/token hash/registration code/registration invitation_id), indexes, and delete rules. | PASS (application scope) |
| GATE-004 Invitation security | 256-bit CSPRNG token, hash-only storage, unique/partial-active indexes, expiry/revocation, generic unavailable/closed responses, no-referrer/private no-store, no token in logs; SEC-CHECK-14 verified at application scope. `deploy/nginx/huntbazaar.conf` includes access-log token redaction (`$huntbazaar_log_uri` map to `/invitation/[redacted]`) to be activated on the host. | PASS (application/template scope) |
| GATE-005 Registration correctness | `RegisterInvitee` transaction with `lockForUpdate`, unique `registrations.invitation_id` backstop, `AlreadyRegisteredException`; `RegisterInviteeTest`, `InvitationPageTest` concurrent POST, and OPS-005 same-invitation burst (8 processes: 1 registration, 1 notification, 1 used token) verified. | PASS |
| GATE-006 Admin security | `EnsureUserIsAdmin` active-admin allowlist on every `admin.*` route invariant test; guest/invitee/IDOR/disabled-session coverage in `AdminAuthorizationTest`, `AdminInvitationListTest`, `AdminInvitationDeliveryHistoryTest`. Tech-DEC-002 idle/absolute timeout remains unimplemented. | PASS (scope of approved decisions) |
| GATE-007 Deadline enforcement | Server-side `RegistrationDeadline` exact-instant rejection in `InvitationResolver` and `RegisterInvitee`; `DeadlineBoundaryAndTimezoneTest` (month overflow, equality, ±1s, non-local timezone); `ExpireInvitationsCommandTest` and schedule `* * * * *`. `deploy/systemd/huntbazaar-scheduler.timer` runs `schedule:run` every minute on the host (OPS-002; host enable operator task). | PASS (application/template scope) |
| GATE-008 Delayed email | `SendThankYouEmail` encrypted after-commit job, 1-hour delay from persisted `registered_at`, stored recipient, tries 4/timeout 60/backoff 60-300-900, dedupe key, one logical notification; `ThankYouEmailQueueTest`, `OneLogicalNotificationPerRegistrationTest`, `QueueReliabilityTest`, `ThankYouEmailContentTest`. `deploy/systemd/huntbazaar-queue.service` supervises the worker on the host. | PASS (application/template scope) |
| GATE-009 Email operations | Local SMTP end-to-end verified 2027-01-02 (`email-operations.md`, `scripts/smtp-sink.php`, isolated schema, database queue worker, local sender `no-reply@huntbazaar.test`): 107 checks passed covering invitation and delayed thank-you delivery over real `smtp`, SMTP acceptance queue id stored as `provider_message_id`, message recipient/From/subject/content, retry/backoff on SMTP outage, queue-status, and token/PII leak absence. Production provider, sender identity, credentials, SPF/DKIM/DMARC deliverability, and host mail configuration are unresolved (DEC-005 production part); `huntbazaar:check-production-config` rejects `log`/`array`/`null` mailers and invalid sender values, and `deploy/systemd/huntbazaar-queue.service` documents worker supervision/restart (OPS-002). | BLOCKED (production); local SMTP path verified |
| GATE-010 Frontend | No browser acceptance test suite exists in the repository (PRD 20.3). Review found the invitation page renders `<countdown>` without loading the Vite bundle, and `resources/js/app.js` registers components via `Vue.component` on a namespace import that the Vite build flags as `[IMPORT_IS_UNDEFINED]`. Countdown accuracy/responsive/keyboard behavior is unverified in a browser. | BLOCKED |
| GATE-011 Security | SEC-001: 20/20 checks verified after OPS-004 backup/restore evidence closed SEC-CHECK-18 (least-privilege local role verified; backup/restore procedure tested locally on PostgreSQL 18.4; config check enforces non-privileged DB role). SEC-CHECK-14/19/20 verified; nginx access-log redaction template in `deploy/nginx/huntbazaar.conf`; production mail transport is GATE-009. | PASS (application/repo scope) |
| GATE-012 Privacy | DEC-008/DEC-017 and ADR-010 approved (indefinite retention, audited in-place anonymization, admin email-only visibility, DOB/gender hidden); SEC-CHECK-19 verified; no PII/token in logs/jobs/exports. Privacy-notice wording before production noted in ADR-010. | PASS (application scope) |
| GATE-013 Observability | Generic 5xx with correlation ID (`ErrorHandlingTest`), structured redacted queue failure logs (`QueueStatusCommandTest` + failure tests), `huntbazaar:queue-status` exit code contract, append-only audit events visible on admin invitation detail. `deployment-operations.md` maps all PRD 22.2 metrics to signals and suggested alerts, and `huntbazaar:queue-status` is the queue health contract. Alert routing/paging is not configured by templates (operator task on the host). | PARTIAL (signals+checklist; alert routing operator-owned) |
| GATE-014 Recovery | `deployment-operations.md` documents deployment, rollback, incident response, queue recovery, designer reseed, config rollback, and backup/restore; `deploy/backup-database.sh` + `deploy/restore-database.sh` tested locally on PostgreSQL 18.4 (103,630-byte custom dump restored: users=1, designers=1348, 21 migrations Ran). Production host backup timer/off-host copy/monthly drill are operator tasks. | PASS (repo/local scope) |
| GATE-015 Final acceptance | AC-001–AC-011 acceptance tests not executed; traceability matrix rows are stale and the GATE row is not reconciled; browser acceptance/countdown (GATE-010), production mail provider (GATE-009), OPS-005 production capacity (DEC-023), production host provisioning, and independent review/product-owner sign-off remain open. | BLOCKED |

## Appendix B review areas

| Review area | Evidence reviewed | Result |
| --- | --- | --- |
| Invitation lifecycle and status FK | `InvitationStatusService`, `InvitationStatusServiceTest`, `ExpireInvitationsCommandTest`, `InvitationSchemaTest` | Pass (application scope) |
| Token entropy, hashing, exposure, revocation, expiry | `InvitationTokenService` (32-byte `random_bytes`, SHA-256 hash-only, partial active index), `InvitationTokenServiceTest`, `InvitationTokenResolutionTest`, nginx log-redaction map in `deploy/nginx/huntbazaar.conf` | Pass (application/template scope); host activation operator-owned |
| Invitation email binding and tampering | Stored `recipient_email_snapshot`; `InvitationDeliveryTest`, `InvitationPageTest` request-supplied identity ignored | Pass |
| GET/link-preview and one-time-use semantics | `SENT`→`OPENED` on GET without consuming token; read-only registered confirmation; DEC-021; `InvitationPageTest` | Pass (application scope) |
| Registration transaction and concurrency | `RegisterInvitee`, unique constraints, `RegisterInviteeTest`, `InvitationPageTest`, OPS-005 burst same invitation | Pass |
| Registration code generation/uniqueness/reopen | `RegistrationCodeGenerator`, `RegistrationCodeGeneratorTest` (1000 calls), `InvitationPageTest` reopen same code | Pass |
| Deadline calculation/timezone/boundaries | `RegistrationDeadline`, `DeadlineBoundaryAndTimezoneTest`, `RegistrationDeadlineTest`, `ExpireInvitationsCommandTest` | Pass (application scope) |
| jQuery + Vue countdown and frontend/backend split | `Countdown.vue`, `TickBridge.vue`, `resources/js/app.js`, `resources/views/invitation/show.blade.php` | **Fail**: component not mounted on invitation page; `Vue.component` namespace-import warning; no browser test; tick re-baselines to client `Date.now()` |
| Designer catalogue provenance/seeding/validation | `DesignerCatalogImportTest`, `designers` schema, `StoreRegistrationRequest` active-ID rule, client-side filter | Pass (data/validation scope); OPS-005 browser search latency and DEC-023 capacity open |
| Delayed queue behavior | `SendThankYouEmail`/`SendInvitationEmail` settings, `ThankYouEmailQueueTest`, `InvitationDeliveryQueueTest`, `OneLogicalNotificationPerRegistrationTest`, `deploy/systemd/huntbazaar-queue.service` + scheduler timer | Pass (application/template scope); host enable operator-owned |
| Email delivery path over local SMTP | Local SMTP capture sink (`scripts/smtp-sink.php`), admin/invitee HTTP flow, database queue worker, real `smtp` transport, failure/retry drill; 107 checks (`email-operations.md`) | Pass (local scope); production provider/sender open (GATE-009) |
| Admin auth/authz/IDOR/audit | `EnsureUserIsAdmin`, `AdminLoginTest`, `AdminAuthorizationTest`, `AuditLogTest` | Pass (application scope); TECH-DEC-002 session timeout open |
| Migrations/seeders/models/constraints | `migrate` + `migrate:rollback` in CI PostgreSQL 18; `SchemaIndexAndForeignKeyTest`, `LookupSeedersTest`, `EloquentRelationshipsTest` | Pass |
| Routes/contracts/Blade escaping | `AdminAuthorizationTest` route middleware invariants; `InvitationPageTest` adversarial encoding; `AdminInvitationDeliveryHistoryTest` encoding; no raw Blade echoes | Pass |
| Privacy/PII/log redaction | SEC-CHECK-19/20 evidence, `AuditLogTest`, `ErrorHandlingTest` | Pass (application scope) |
| Mandatory security checks and tests | `docs/agent/security-checklist.md` (20/20 verified after SEC-CHECK-18 closed with OPS-004 backup/restore evidence); local 2027-01-02 PHPUnit 308 (304 passed, 4 skipped)/1601 assertions; Pint; Composer/npm audits | Partial: browser tests missing; production mail provider open |
| Deployment/queue/backup/recovery | `deployment-operations.md` (single VM nginx/systemd/config validation/monitoring/backup/restore/rollback/incident), `deploy/` templates + scripts, `queue-operations.md`, `load-testing.md`, `huntbazaar:check-production-config` with 15 tests, local PG 18.4 restore evidence | Pass (repo/local scope); production host provisioning, alert routing, off-host backup copy, and capacity remain open |
| Traceability and scope control | Task board (P0 rows except OPS-006/SEC-001 sync pending); traceability matrix | **Fail**: traceability rows stale relative to task board and security checklist; AC/GATE rows not reconciled |

## Findings (ordered by severity)

### High

1. **Production mail provider unresolved** — DEC-005 dev `log` driver only; no production provider/sender verification (GATE-009). Local SMTP delivery path verified end-to-end 2027-01-02 (107 checks; `email-operations.md`) using a local capture sink and `no-reply@huntbazaar.test`, but production provider, sender domain/identity, credentials, DNS (SPF/DKIM/DMARC), and real-inbox deliverability are not selected or verified. Required: select and verify provider/sender before release.
2. **Countdown not wired to the invitation page** — `resources/views/invitation/show.blade.php` renders `<countdown :target-date ... :server-now ...>` but does not include `@vite` (only `welcome.blade.php` does), so the component is never mounted. `resources/js/app.js` imports `* as Vue` and calls `Vue.component(...)`; `npm run build` warns `[IMPORT_IS_UNDEFINED] Import component will always be undefined` in `vue.runtime.esm-bundler.js`, which would throw at runtime. `Countdown.vue` resets `now` to `Date.now()` on each tick, losing the server-clock anchor after the first tick. Requirement REQ-TIME-004/005, GATE-010. Required: load the local Vite bundle on the invitation page, register components through the Vue app API, tick from the server-anchored offset, and add a browser regression test asserting the timer renders, ticks, and shows `Registration closed` without console errors.
3. **No browser acceptance tests** — no Dusk/Playwright/browser suite exists; PRD 20.3 requires browser coverage of invitation form, countdown, validation feedback, confirmation, and reopening a used link; OPS-005 designer search browser latency is unmeasured. GATE-010/GATE-015 blocked. Required: add runnable browser tests and record evidence.
4. **Production host operations not executed** — OPS-002/OPS-004 repo artifacts are delivered for the approved single Linux VM target (TECH-DEC-006 approved 2027-01-02: `deploy/nginx/huntbazaar.conf`, systemd queue/scheduler/backup units, backup/restore scripts, `deployment-operations.md`, `huntbazaar:check-production-config`). Remaining operator tasks: provision the VM host, DNS/TLS issuance and renewal, secret-manager wiring, enable units, verify `nginx -t`/systemd on Linux, configure alert routing, off-host encrypted backup copy and monthly restore drill. Production capacity inputs remain open (DEC-023; OPS-005 harness-only baseline). Required: complete and record these host steps before enabling production traffic.

### Medium

5. **Traceability matrix stale** — `docs/agent/traceability.md` still marks verified work as `IMPLEMENTED`/`NOT_STARTED` (e.g. REQ-AUTH-001/002/003, REQ-INV-004/007, REQ-ADMIN-003, REQ-DES-001/004, SEC-CHECK-05/07/08/09/13/14/16/17, GATE row), contradicting the task board and security checklist. Required: reconcile requirement/test evidence before GATE-015 sign-off.
6. **Open decisions affecting release** — TECH-DEC-002 (admin idle/absolute timeout; REQ-AUTH-004/005 IN_PROGRESS), DEC-016/ADMIN-006 revoke/reissue (REQ-INV-009 IN_PROGRESS), DEC-010/DEC-012/DEC-020 policy limits, DEC-022 delivery granularity, DEC-023 capacity inputs, production mail provider. Required: approve, defer with documented waiver, or remove affected claims.

### Low

7. **Local state/handoff records** — updated through the OPS-006 and OPS-002/OPS-004 handoffs.
8. **README drift** — resolved in OPS-002/OPS-004 commit (designer catalogue import, admin bootstrap, deployment, and known-limitations sections updated).

### Resolved since first checklist

- Backup/restore missing — resolved (OPS-004): `deploy/backup-database.sh` + `restore-database.sh` tested locally on PostgreSQL 18.4 with restore evidence; SEC-CHECK-18 verified.
- Production scheduler/worker/HTTPS/rollback runbook missing — resolved in repo scope (OPS-002/OPS-004): systemd unit/timer templates, nginx HTTPS + log-redaction template, `deployment-operations.md`, production config validator with 15 tests; host provisioning remains an operator task (finding 4).

## Release evidence package (PRD 21.1)

| Required item | Artifact / check | Status |
| --- | --- | --- |
| Migration status and schema verification output | CI PostgreSQL 18 `migrate --force` + `migrate:rollback --force` on PRs; schema tests | Available in CI logs; no production migration status captured |
| Automated test summary including concurrency and security suites | Local 2027-01-02: PHPUnit 308 tests (304 passed, 4 skipped)/1601 assertions incl. 15 production-config tests; OPS-005 burst evidence; security tests in suite | Available; browser suite absent |
| Browser test evidence for countdown and invitation form | None | **Missing** |
| Queue worker and delayed-email verification output | `ThankYouEmailQueueTest`, `InvitationDeliveryQueueTest`, `QueueStatusCommandTest`; local SMTP end-to-end run 2027-01-02 (107 checks: invitation + delayed thank-you + outage retry, `email-operations.md`); `queue-operations.md`; `deploy/systemd/huntbazaar-queue.service`; `deployment-operations.md` | Local test output and templates available; production provider/host worker output missing (operator step) |
| Security scan output and exception register | CI Gitleaks full-history (SEC-003), Composer audit clean, npm audit 0 vulnerabilities (2027-01-02) | Available in CI/logs; exception register not needed while clean |
| Configuration checklist with secret values redacted | `deployment-operations.md` redacted production checklist; `huntbazaar:check-production-config` (15 tests); `.env.example` placeholders; `.env` ignored | Available; production host values/wiring operator-owned |
| Open-decision register and approval record | `docs/agent/decisions.md` (TECH-DEC-006 approved single VM 2027-01-02; DEC-023 open; TECH-DEC-002 open; DEC-016/022 open) | Available; approvals missing for open rows |
| Requirements traceability coverage report | `docs/agent/traceability.md` (stale) | **Needs reconciliation** |
| Backup/restore test evidence | `deployment-operations.md` verification section: local PG 18.4 backup (103,630-byte dump) + restore to dropped schema; users=1, designers=1348, 21 migrations Ran | Available (local scope); production off-host copy/drill operator-owned |
| Known limitation and rollback notes | `deployment-operations.md` (rollback, incidents, recovery), `README.md`, `backend/docs/queue-operations.md`, `backend/docs/load-testing.md`, this checklist | Available |

## Verification run (2027-01-02, local)

- `vendor/bin/phpunit` (SQLite in-memory): 308 tests, 304 passed, 4 skipped, 1601 assertions (includes `CheckProductionConfigCommandTest`, 15 tests / 68 assertions).
- `vendor/bin/pint --test`: passed.
- `composer validate --strict --no-check-publish`: valid; `composer audit --locked`: no advisories.
- `npm audit --audit-level=high`: 0 vulnerabilities; `npm run build`: built in 606 ms with the `IMPORT_IS_UNDEFINED` warning noted in finding 2.
- `git ls-files` env check: only `backend/.env.example` tracked.
- `php -l` on changed PHP files: no syntax errors; `bash -n` on backup/restore scripts: exit 0.
- Backup/restore drill on local PostgreSQL 18.4 (isolated schema `huntbazaar_backup_src`): details in `deployment-operations.md`; temporary fixtures removed after verification.
- Local SMTP end-to-end verification (2027-01-02, isolated schema `huntbazaar_mail_e2e`, PHP built-in HTTP server, `scripts/smtp-sink.php`, real `smtp` transport, database queue worker): 107 checks, 0 failures. Covered invitation send, registration, delayed thank-you gating and send, SMTP outage `RETRYING`/`MAIL_TRANSPORT_ERROR`/~60s backoff then successful retry (`attempt_count=2`), `huntbazaar:queue-status` output, and absence of raw tokens/invitee PII from DB records and appended app log. `php -l scripts/smtp-sink.php` and `vendor/bin/pint --test` passed. Details and limitations in `email-operations.md`; temporary schema and captures removed.

## Sign-off

- Prepared by: implementation agent, 2027-01-02 (OPS-006 input; not independent review).
- Independent reviewer (PRD Appendix B): **PENDING**.
- Product owner release approval (GATE-015): **PENDING — blocked**.
