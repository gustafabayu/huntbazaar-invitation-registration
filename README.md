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

In production, supervise the worker with a process manager and restart it on deploy. No production deployment platform is selected yet, so supervisor configuration is still open (OPS-002).

## Load and Burst Tests

`backend/scripts/load-test.php` is a parameterized local/test harness for the PRD 12.1 p95 targets (invitation page GET, admin list GET, registration POST) and burst invariants (distinct invitations and same-invitation race). It takes explicit technical parameters, refuses production and non-PostgreSQL connections, uses a disposable test database, and removes its tagged fixtures on exit. Set `DB_SEARCH_PATH` to isolate a local run in a separate PostgreSQL schema. See `backend/docs/load-testing.md` for usage, safety notes, and the local baseline; production capacity validation remains blocked on PRD 12.3 capacity inputs (OPS-005).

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

Not implemented. The HuntStreet designer snapshot and importer/seeder are pending DATA-009 after the approved source is supplied (DEC-015).

## Initial Admin Creation

Not implemented. A secure bootstrap command is pending INV-001 after the admin schema and auth decisions are approved (TECH-DEC-002).

## Production Deployment and Rollback

No deployment platform, HTTPS termination, monitoring, or backup/restore procedure has been selected (TECH-DEC-006, OPS-004). Until those are approved, treat production deployment as unsupported. The intended shape is: build assets, run migrations, restart queue workers, and keep a tested database restore path.

## Known Limitations and Open Decisions

- Gender options and age policy are undecided (DEC-006/DEC-007); no form or seeder can be finalized.
- PII retention and admin visibility are undecided (DEC-008/DEC-017).
- Invitation URL path (`/invitation/{token}` vs `/invite`), resend, and max favorite designers remain open (DEC-016/DEC-019/DEC-020).
- Production mail provider and worker supervision remain open (DEC-005/TECH-DEC-003).
- No product requirement is marked verified or accepted yet; see the local task board and traceability documents.

## Documentation

The authoritative specification is `PRD_HUNTBAZAAR_Invitation_Registration_AI_Agent_v1.md`, maintained separately from this repository. Local working documentation under `docs/` and the push log in `history.md` are intentionally excluded from Git and will not be included in repository pushes.
