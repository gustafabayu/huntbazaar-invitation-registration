# HUNTBAZAAR Invitation Registration

Invitation-only event registration platform for HUNTBAZAAR 2026. The Laravel application lives in `backend/`.

## Project Overview

A Laravel-based web application for secure invitation-based event registration, attendee management, and automated email notifications.

## Technology Stack

- PHP 8.3–8.5 and Laravel 13 (`laravel/framework` 13.45.0 at time of writing)
- PostgreSQL 18
- Blade, jQuery, VueJS (Vite)
- Laravel Queue (database driver for the MVP)

Compatibility is verified by Composer's platform constraint (`php: ^8.3`) and by the CI pipeline, which builds and tests on PHP 8.5 against PostgreSQL 18. The PHP 8.3 floor is not exercised by CI yet; treat PHP 8.5 as the tested runtime until a version matrix is added.

## Project Status

Under development. The Laravel 13 backend foundation (configuration, assets, database, queue, error handling, CI) is in place; invitation-registration product features have not started.

## Prerequisites

- PHP 8.3+ (8.5 recommended) with `mbstring`, `pdo_pgsql`, `pdo_sqlite` (tests), and `sqlite3`
- Composer 2
- Node.js 22 LTS or newer with npm (CI builds on Node 22)
- PostgreSQL 18

## Installation

All PHP/Composer/npm commands run from `backend/`.

```powershell
cd backend
composer install
npm.cmd ci
Copy-Item .env.example .env
php artisan key:generate
```

If PostgreSQL is not running, install/start it first. The example expects a least-privilege role and database named `huntbazaar` on `127.0.0.1:5432`.

## Environment Configuration

`.env.example` mirrors PRD Appendix E, adapted to the approved stack (PostgreSQL, database queue, `log` mailer for local development). It contains placeholders only; never commit `.env`.

Deadline configuration rules:

- `HUNTBAZAAR_TECHNICAL_TEST_RECEIVED_AT` must be the timestamp the product owner/technical-test sender supplied. Do not infer it from the clock or file dates. The approved value is `2026-11-15T10:31:27+07:00`.
- The registration deadline is one calendar month after that instant, in `HUNTBAZAAR_DEADLINE_TIMEZONE`; registration is rejected when `server_now >= deadline`.
- `HUNTBAZAAR_REGISTRATION_DEADLINE_AT` is an optional override and takes effect only when explicitly approved and recorded in `docs/agent/decisions.md`.
- If neither value is valid, the application must not invent a cutoff; production readiness validation fails.
- `HUNTBAZAAR_EVENT_DATE` controls display only and does not close registration.

Production requirements: `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, HTTPS, real mail credentials from a secret manager, and non-local database credentials.

## Database

```powershell
php artisan migrate
php artisan migrate:status
```

Rollback a batch with `php artisan migrate:rollback`. Seeders will be added with the product schema (DATA tasks); no product tables or seeds exist yet.

## Running the Application

```powershell
php artisan serve
```

Frontend assets:

```powershell
npm.cmd run dev    # Vite HMR
npm.cmd run build  # production build into public/build (generated, not committed)
```

## Queue Workers

Delayed thank-you emails use the database queue (`QUEUE_CONNECTION=database`, dispatch after commit).

```powershell
php artisan queue:work database --queue=default --sleep=3 --tries=4 --backoff=60,300,900 --timeout=60
php artisan queue:restart
php artisan queue:failed
php artisan huntbazaar:queue-status
```

`huntbazaar:queue-status` prints backlog, age, failed-job, and delivery/notification outcome counts and exits `1` when operator attention is needed; see `backend/docs/queue-operations.md` for the failed-job log fields and retry steps.

In production, run the supervised worker and scheduler timer from `backend/deploy/systemd/` and restart workers on deploy (`php artisan queue:restart`). See `backend/docs/deployment-operations.md` for the single-VM deployment procedure and `php artisan huntbazaar:check-production-config`.

## Local Email Delivery Verification

`backend/scripts/smtp-sink.php` is a local SMTP capture server for verifying the real `smtp` transport end to end without an external provider (plain SMTP, no AUTH/TLS; writes captured `.eml`/`.json` files to its capture directory; not for production). Point `MAIL_MAILER=smtp` at it with a local sender such as `no-reply@huntbazaar.test` and a disposable database schema. See `backend/docs/email-operations.md` for the verification procedure, the 2027-01-02 local GATE-009 evidence (invitation, delayed thank-you, outage retry), and the deferred production provider/sender decision checklist.

## Load and Burst Tests

`backend/scripts/load-test.php` is a parameterized local/test harness for the PRD 12.1 p95 targets (invitation page GET, admin list GET, registration POST) and burst invariants (distinct invitations and same-invitation race). It takes explicit technical parameters, refuses production and non-PostgreSQL connections, uses a disposable test database, and removes its tagged fixtures on exit. Set `DB_SEARCH_PATH` to isolate a local run in a separate PostgreSQL schema. See `backend/docs/load-testing.md` for usage, safety notes, and the local baseline; production capacity validation remains blocked on PRD 12.3 capacity inputs (OPS-005).

## Browser Acceptance Tests

`backend/scripts/browser-acceptance.py` (with `backend/scripts/browser-fixture.php`) drives a real Chromium-family browser through Playwright against disposable PHP built-in servers and a temporary SQLite database. It covers the invitation page, countdown render/tick/zero closed state/interval cleanup, clock-skew resistance, jQuery tick scheduler, keyboard/focus/validation, confirmation and used-link reopen, mobile layout, no-JS fallback, and designer search, asserting no console/page errors. Build frontend assets first (`npm.cmd run build`), then see `backend/docs/browser-testing.md` for prerequisites, the Windows/PowerShell command (including SQLite extension flags), the 2027-01-02 local result (69 checks, 0 failures), and limits (local-only; no CI browser job yet; OPS-005 browser search latency unmeasured).

## Tests and Static Checks

```powershell
php artisan test
vendor/bin/pint --test
composer validate --strict
composer audit --locked
npm.cmd audit --audit-level=high
```

CI (`.github/workflows/ci.yml`) runs on every push to `main` and on pull requests: PHP 8.5 with PostgreSQL 18 for tests and migrations, Node 22 for the Vite build, Composer/npm dependency audits, and a Gitleaks secret scan over full history. Tests use an in-memory SQLite database via `phpunit.xml`.

## Designer Catalogue Import

The approved HuntStreet snapshot lives at `backend/database/data/huntstreet-designers.json` and is imported by `DesignerCatalogSeeder` / `DesignerCatalogImporter` (stable identity by designer slug; re-import is idempotent).

```powershell
php artisan db:seed --class=DesignerCatalogSeeder --force
```

## Initial Admin Creation

Create the bootstrap admin with `huntbazaar:bootstrap-admin` (password prompted when omitted; no public signup exists):

```powershell
php artisan huntbazaar:bootstrap-admin --name="Admin Name" --email="admin@example.com"
```

## Production Deployment and Rollback

Deployment target is a single Linux VM (nginx + PHP-FPM + systemd + PostgreSQL 18; TECH-DEC-006). Templates live in `backend/deploy/` (`nginx/huntbazaar.conf`, `systemd/` queue, scheduler, and backup units, `backup-database.sh`, `restore-database.sh`). The deployment, HTTPS, monitoring, backup/restore, rollback, and incident procedures are in `backend/docs/deployment-operations.md`.

Validate production configuration before enabling traffic (fails safely, prints no secrets):

```powershell
php artisan huntbazaar:check-production-config
```

Production host provisioning, DNS/TLS issuance, alert routing, and off-host encrypted backup copies are operator tasks on the VM. The backup/restore scripts were verified locally against PostgreSQL 18.4 (see `backend/docs/deployment-operations.md`), not yet on a production host. Production mail provider selection (DEC-005) and capacity inputs (DEC-023) remain open; see `backend/docs/release-checklist.md` for release gate status.

## Known Limitations and Open Decisions

- Gender options and age policy are approved (DEC-006/DEC-007) and seeded; PII retention/visibility are approved (DEC-008/DEC-017).
- URL path is `/invitation/{token}` (DEC-019). Resend/revoke-reissue UI remains unapproved (DEC-016) and max favorite designers/capacity remain open (DEC-010/DEC-012/DEC-020/DEC-023).
- Production mail provider/sender (DEC-005) remains open before production GATE-009; the local SMTP delivery path was verified on 2027-01-02 (`backend/docs/email-operations.md`). Capacity validation (DEC-023) remains open.
- Countdown wiring and local browser acceptance passed on 2027-01-02 (69 checks; `backend/docs/browser-testing.md`), but no CI browser job is configured and the harness is verified only locally on Edge 159.
- Release remains blocked; see `backend/docs/release-checklist.md` for the current gate table and findings.

## Documentation

The authoritative specification is `PRD_HUNTBAZAAR_Invitation_Registration_AI_Agent_v1.md`, maintained separately from this repository. Local working documentation under `docs/` and the push log in `history.md` are intentionally excluded from Git and will not be included in repository pushes.
