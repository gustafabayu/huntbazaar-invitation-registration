# Load and burst tests

`backend/scripts/load-test.php` is the repository harness for the PRD 12.1 initial performance targets and the PRD 12.4 burst invariants. It takes explicit technical test parameters; those parameters are not approved production capacity. Production capacity inputs (PRD 12.3) are still undecided and recorded as open in `docs/agent/decisions.md`.

## What it checks

| Check | PRD 12.1 target | Notes |
| --- | --- | --- |
| Public invitation page GET | p95 <= 800 ms | Includes the full active designer catalog render; external assets excluded |
| Admin invitation list GET | p95 <= 1000 ms | Measured against `--dataset` invitations inserted by the harness |
| Registration POST | p95 <= 1000 ms | Distinct invitations; warm-up POST excluded; mail sending is queued, not synchronous |
| Burst distinct invitations | invariant | `--burst` separate PHP worker processes start together and each registers one distinct invitation; requires exactly N registrations, N unique registration codes, N notifications |
| Burst same invitation | invariant | `--same` separate PHP worker processes race on one invitation; requires exactly 1 registered, N-1 `AlreadyRegisteredException`, 1 registration row, 1 notification, 1 used token, status `REGISTERED` |

The first request to each endpoint is a warm-up and excluded from samples so first-hit compile/boot cost is not reported as p95. Percentiles are nearest-rank over the collected samples. Exit code is `0` only when all HTTP p95 targets pass and both burst invariants hold.

Designer search is a client-side DOM filter over the rendered designer catalog (`resources/views/invitation/show.blade.php`); there is no server search endpoint. The public invitation page GET latency (which includes all active designers) is the server-side proxy measured here. Browser-side filter latency on target devices is not measured by this harness.

## Safety and isolation

The harness refuses `APP_ENV=production` and any connection that is not PostgreSQL (burst semantics depend on PostgreSQL row locking). Run it only against a disposable or dedicated test database: cleanup deletes the uniquely tagged fixtures it created plus `audit_logs`, `jobs`, `sessions`, and `cache` rows appended during the run.

To isolate a local run without touching the default `public` schema, set `DB_SEARCH_PATH` for the migration, the application server, and the harness. The connection config reads `DB_SEARCH_PATH` (default `public`).

## Prerequisites

- PostgreSQL database migrated and seeded (`php artisan migrate --seed --force`) with the application served by the same environment and database as the harness.
- Registration deadline open for the test environment. Local `.env` deadlines in the past fail the fixture deadline check; a test-only `HUNTBAZAAR_REGISTRATION_DEADLINE_AT` override can be supplied to both the server and the harness process. Never commit or use that override as production configuration.
- An HTTP server matching the intended test topology. The PHP built-in server is single-process unless `PHP_CLI_SERVER_WORKERS` is set; figures from it are indicative only, not production claims.

## Usage

```powershell
# from backend/, with the server already running and using the same DB_SEARCH_PATH
php scripts/load-test.php --url=http://127.0.0.1:8123 --burst=8 --same=8 --dataset=60 --samples=8
```

On Windows where `pdo_pgsql`/`pgsql` are not enabled in `php.ini`, load them on the parent command (the harness adds the same extensions for worker child processes):

```powershell
php -d extension="C:\Program Files\php\ext\php_pdo_pgsql.dll" scripts/load-test.php --url=http://127.0.0.1:8123
```

Options:

- `--url=http://host:port` (required): running application base URL.
- `--burst=N` (1-100, default 8): concurrent processes registering distinct invitations.
- `--same=N` (2-100, default 8): concurrent processes racing on one invitation.
- `--dataset=N` (1-10000, default 60): invitations inserted for admin list latency.
- `--samples=N` (1-13, default 8): HTTP latency samples per endpoint; the cap keeps consecutive runs under the shared 60/minute route throttle.

The run prints parameters, fixture tag, per-check PASS/FAIL with p50/p95/max, and a cleanup line. Fixtures are removed in `finally` even when a check fails.

## Local baseline (2027-01-02, indicative only)

Environment: local Windows machine, PHP 8.5.12 built-in server (single process), local PostgreSQL 18.4 in an isolated schema, full designer catalog seeded (1348 active designers), parameters `--burst=8 --same=8 --dataset=60 --samples=8`, test-only future deadline override.

- Admin invitation list GET (dataset 60): PASS p50=173.2 ms p95=342.2 ms (target <= 1000 ms)
- Public invitation page GET (catalog 1348 designers): PASS p50=320.9 ms p95=620.3 ms (target <= 800 ms)
- Registration POST (8 distinct invitations): PASS p50=159.5 ms p95=245.5 ms (target <= 1000 ms)
- Burst distinct invitations (8 processes): PASS 8 registered / 8 unique codes / 8 notifications, action p95=527.0 ms
- Burst same invitation (8 processes): PASS 1 registered, 7 already registered, 1 registration / 1 notification / 1 used token, status `REGISTERED`, action p95=227.1 ms
- Cleanup verified: all fixture tables back to 0 rows, 1348 designers unchanged.

These numbers are a local smoke baseline for the harness, not a production capacity claim. Production load/burst validation remains blocked until the PRD 12.3 capacity inputs and target environment are decided (OPS-005 open dependency).
