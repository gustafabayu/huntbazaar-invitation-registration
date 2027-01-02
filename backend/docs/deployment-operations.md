# Deployment and operations (single Linux VM)

Deployment target decided 2027-01-02 (TECH-DEC-006): one Linux VM running nginx + PHP-FPM 8.5, the Laravel application, a systemd-supervised database queue worker and scheduler timer, and PostgreSQL 18. Repository artifacts live in `backend/deploy/`.

Scope note: this document and the templates are the deployable procedure for OPS-002/OPS-004. Provisioning the actual production host, DNS, certificate issuance, secret-manager values, monitoring alert routing, and off-host backup copies are operator steps on that host and are not performed by the repository. The backup/restore scripts were executed and verified locally against PostgreSQL 18.4 (see Verification below); the nginx and systemd templates were not syntax-checked on a Linux host in this environment.

## Files

- `deploy/nginx/huntbazaar.conf` - HTTPS termination, HTTP-to-HTTPS redirect, security headers, PHP-FPM front controller, and access-log token redaction.
- `deploy/systemd/huntbazaar-queue.service` - supervised queue worker (`Restart=always`, `--max-time=3600`).
- `deploy/systemd/huntbazaar-scheduler.service` + `.timer` - runs `schedule:run` every minute (expires invitations).
- `deploy/systemd/huntbazaar-backup.service` + `.timer` - daily `pg_dump` custom-format backup.
- `deploy/backup-database.sh` - PostgreSQL custom-format backup with archive verification and retention.
- `deploy/restore-database.sh` - destructive restore requiring explicit `--yes`.
- `app/Console/Commands/CheckProductionConfigCommand.php` - `php artisan huntbazaar:check-production-config` production validation (PRD 22.1).

## Assumed host layout

- Application root: `/var/www/huntbazaar` (Laravel app at `/var/www/huntbazaar/backend`).
- Runtime user: `www-data`; PHP binary `/usr/bin/php8.5`; FPM socket `/run/php/php8.5-fpm.sock`.
- Logs: `/var/log/nginx/huntbazaar.access.log`, `/var/log/nginx/huntbazaar.error.log`; Laravel log under `backend/storage/logs/`.
- Backups: `/var/backups/huntbazaar` (mode 0700, created by script).
- Secrets: deployment environment or secret manager, never committed `.env`. `git ls-files` tracks only `backend/.env.example`.

## Production configuration checklist (values redacted)

Run `php artisan huntbazaar:check-production-config` on the host before enabling traffic; it exits `1` on any failure and never prints secret values.

| Setting | Required production value | Checked by command |
| --- | --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | Yes |
| `APP_URL` | `https://<approved-host>` with non-local host | Yes |
| `APP_KEY` | 32-byte key from secret manager (`base64:` form or raw) | Yes |
| `APP_TIMEZONE` / `HUNTBAZAAR_EVENT_TIMEZONE` | Valid timezone identifiers, both equal (e.g. `Asia/Jakarta`) | Yes |
| `HUNTBAZAAR_EVENT_DATE` | Valid `YYYY-MM-DD` date | Yes |
| `HUNTBAZAAR_TECHNICAL_TEST_RECEIVED_AT` or `HUNTBAZAAR_REGISTRATION_DEADLINE_AT` | Approved receipt timestamp or explicit approved deadline; deadline must be in the future unless `--allow-closed` | Yes |
| `MAIL_MAILER` | Real transport (`smtp`, `resend`, `postmark`, `mailgun`, or `ses`); not `log`/`array`/`null` | Yes |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | Approved sender identity | Yes |
| Mail credentials | From secret manager (per selected provider) | Presence not verified by command; provider selection remains DEC-005/GATE-009 (local SMTP verification in `email-operations.md`) |
| `DB_CONNECTION` | `pgsql` | Yes |
| `DB_USERNAME` / `DB_PASSWORD` | Dedicated non-`postgres`/non-`root` role, password from secret manager; live role must not have `rolsuper`, `rolcreatedb`, or `rolcreaterole` | Yes |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_SSLMODE` | Approved database endpoint; use `require`/`verify-full` where PostgreSQL is not local | Connection reachability checked; endpoint values operator-selected |
| `QUEUE_CONNECTION` | `database` | Yes |
| `DB_QUEUE_RETRY_AFTER` | Greater than the 60-second worker timeout (default `90`) | Yes |
| `DB_QUEUE` | Non-empty queue name (`default`) | Yes |
| `QUEUE_FAILED_DRIVER` | Database-backed failed jobs (`database-uuids` or `database`) | Yes |
| `jobs` / `failed_jobs` tables | Present after migrations | Yes |
| `SESSION_DRIVER` | Persistent store (`database` default) | Yes (rejects `array`/`null`) |
| `SESSION_SECURE_COOKIE` / `SESSION_HTTP_ONLY` | `true` / `true` | Yes |
| `CACHE_STORE` | Persistent store (`database` default) | Yes (rejects `array`/`null`) |
| `LOG_LEVEL` | `info` or `warning` (recommended; avoids debug noise) | Not checked |

## Deployment procedure

1. Build assets before switching traffic: from `backend/`, `npm ci && npm run build`; install PHP dependencies with `composer install --no-dev --optimize-autoloader --no-interaction`.
2. Pull/sync the release commit to `/var/www/huntbazaar`; keep the previous release commit recorded for rollback.
3. Write production `.env` from the secret source (or inject environment variables into PHP-FPM/systemd). Ensure `.env` is readable only by the runtime user and is never committed.
4. Cache configuration:
   ```sh
   php artisan config:cache
   php artisan route:clear
   ```
   Route caching is left off because the `/` welcome route uses a closure; keep `route:cache` disabled until that route is replaced.
5. Run migrations and verify status:
   ```sh
   php artisan migrate --force --no-interaction
   php artisan migrate:status
   ```
6. Validate production configuration; do not continue when it exits non-zero:
   ```sh
   php artisan huntbazaar:check-production-config
   ```
   Use `--allow-closed` only when deploying after the registration deadline on purpose.
7. Restart long-running workers and reload services:
   ```sh
   php artisan queue:restart
   systemctl daemon-reload
   systemctl enable --now huntbazaar-queue.service huntbazaar-scheduler.timer huntbazaar-backup.timer
   systemctl reload php8.5-fpm
   systemctl reload nginx
   ```
8. Verify after deploy:
   ```sh
   systemctl is-active huntbazaar-queue.service
   systemctl list-timers --all 'huntbazaar-*'
   php artisan huntbazaar:queue-status
   curl -sS -o /dev/null -w '%{http_code} %{content_type}\n' https://<approved-host>/
   ```
   A 404 on an unknown `/invitation/<fake-token>` URL and HTTPS redirect from HTTP confirm routing and TLS; check response headers include HSTS and invitation responses include `Referrer-Policy: no-referrer` and `Cache-Control: private, no-store`.

## HTTPS and nginx

1. Point the approved hostname at the VM and issue a certificate (for example Certbot) so `/etc/letsencrypt/live/<host>/fullchain.pem` and `privkey.pem` exist.
2. Copy `deploy/nginx/huntbazaar.conf` to `/etc/nginx/sites-available/huntbazaar.conf`, replace `huntbazaar.example.com` with the approved host, enable the site, and run `nginx -t && systemctl reload nginx`.
3. Keep port 80 open only for the HTTP-to-HTTPS redirect and ACME challenge; the site denies dotfiles except `/.well-known`.
4. TLS renewal is an operator task (Certbot timer); verify renewal with `certbot renew --dry-run`.
5. The nginx `map` + `log_format` rewrites `/invitation/<token>` to `/invitation/[redacted]` in access logs (SEC-CHECK-14). Do not change the log format to log raw `$request_uri`.

## Scheduler and queue worker

- Scheduler timer runs `php artisan schedule:run --no-interaction` every minute; `routes/console.php` schedules `huntbazaar:expire-invitations` every minute.
- Queue worker unit runs `php artisan queue:work database --queue=default --sleep=3 --tries=4 --backoff=60,300,900 --timeout=60 --max-time=3600`. `--max-time=3600` lets systemd recycle workers hourly for memory hygiene; `Restart=always` restarts on exit.
- Keep `retry_after` (90) above the worker timeout (60) as checked by `huntbazaar:check-production-config`.
- Worker restart, failed-job inspection, and monitoring contract are in `docs/queue-operations.md`. After any code or worker config change run `php artisan queue:restart`.

## Monitoring and alerting checklist (PRD 22.2)

All signals below are available from the repository and host logs/commands. Alert transport and paging must be wired by the operator on the chosen host (for example a log/metric agent or uptime checker); the templates do not configure paging.

| Minimum metric | Signal source | Suggested operator alert |
| --- | --- | --- |
| HTTP 4xx/5xx rate and latency | nginx access log (`huntbazaar.access.log`, tokens redacted), PHP-FPM slow log, uptime probe | 5xx ratio or latency spike; probe down |
| Invitation creation volume and failures | `audit_logs` admin audit events, `/admin/invitations`, app error log | Spike/zero creation during expected campaign; admin POST failures |
| Invitation email queue backlog and delivery failures | `php artisan huntbazaar:queue-status` (exit `1` when failed jobs or failed deliveries/notifications exist), `php artisan queue:failed`, admin delivery history | Exit `1`; pending backlog or oldest pending age rising |
| Invalid, expired, revoked, repeatedly accessed token rates | nginx 404/410/429 counts on `/invitation/*` (URL redacted), application rate limiter | Sudden 429 spike or sustained 404/410 probing |
| Registration success and validation failure rates | `registrations`/`audit_logs` counts, nginx request status mix, admin dashboard | Unexpected drop in registrations or validation error spike |
| Registration concurrency conflicts | Unique `registrations.invitation_id` constraint and `AlreadyRegisteredException` handling; duplicate POSTs appear in request logs | Spike in concurrent submissions for one invitation; investigate audit/delivery rows |
| Queue age, failed jobs, retries, delayed scheduling | `huntbazaar:queue-status` output (`Pending jobs`, `Delayed jobs`, `Reserved jobs`, `Retrying jobs`, `Oldest pending job age (seconds)`, `Failed jobs`) | Exit `1`; retrying/failed count > 0; age above agreed threshold |
| Thank-you logical notification outcomes | `huntbazaar:queue-status` notification counts (`SCHEDULED`, `PROCESSING`, `SENT`, `RETRYING`, `FAILED`), admin delivery history | Any `FAILED` or stalled `SCHEDULED` beyond delay + worker interval |
| Database connection and migration status | `php artisan migrate:status`, `huntbazaar:check-production-config`, app error logs, PostgreSQL service status | Pending migrations, connection errors, PostgreSQL down |
| Admin authentication failures and sensitive admin actions | Application log + 429 throttle on `/admin/login`, `audit_logs` and admin invitation detail history | Repeated failed logins or unexpected admin actions |

Redaction rule: never log raw invitation tokens, full date of birth, or unnecessary PII. Nginx access logs redact invitation tokens; `queue-operations.md` and `SEC-CHECK-19/20` describe application log redaction.

## Backup procedure (OPS-004)

`deploy/backup-database.sh`:
- Requires `DB_NAME` plus libpq connection variables (`PGHOST`, `PGPORT`, `PGUSER`, `PGPASSWORD` or `~/.pgpass`, `PGSSLMODE`); optional `BACKUP_DIR` (default `/var/backups/huntbazaar`), `BACKUP_RETENTION_DAYS` (default `14`), and `BACKUP_SCHEMA` (schema-only backup for isolated verification).
- Sets `umask 077`, creates the backup directory with mode 0700, runs `pg_dump --format=custom --no-owner --no-privileges`, verifies the archive with `pg_restore --list`, then deletes archives older than the retention window.
- On the VM, create `/etc/huntbazaar/backup.env` (owned `root:postgres`, mode 0640) with `DB_NAME` and libpq variables, then enable the `huntbazaar-backup.timer` unit (daily 02:30, `Persistent=true`).
- Backups contain PII; keep permissions restricted and copy encrypted backups off-host on a schedule owned by operations. The script does not perform off-host encryption/copying.
- Verify a backup at least monthly with the restore procedure below on a disposable database/schema.

## Restore procedure (OPS-004)

Destructive: the restore drops/recreates objects contained in the dump in the target database. Perform during an incident window.

1. Stop traffic and background writers: `php artisan down`, `systemctl stop huntbazaar-queue.service huntbazaar-scheduler.timer`, and drain or stop nginx traffic as appropriate.
2. Inspect the archive first if needed: `pg_restore --list <dump-file>`.
3. Restore with the explicit confirmation flag (set `DB_NAME` and libpq variables; prefer a fresh/empty target database when possible):
   ```sh
   bash deploy/restore-database.sh /var/backups/huntbazaar/<dump-file> --yes
   ```
   The script runs `pg_restore --clean --if-exists --no-owner --no-privileges --single-transaction --exit-on-error`.
4. Verify data and schema:
   ```sh
   php artisan migrate:status
   php artisan huntbazaar:queue-status
   ```
   Check row counts against the pre-incident state (designers catalogue count, invitations/registrations/users as applicable).
5. Clear cached config only if environment changed, restart workers, and resume traffic:
   ```sh
   php artisan queue:restart
   systemctl start huntbazaar-queue.service huntbazaar-scheduler.timer
   php artisan up
   systemctl reload nginx
   ```
6. Objects not present in the dump are not removed by `--clean`; when restoring into a reused database, drop/recreate the target database or schema first if exact parity is required.
7. Record the incident and restore evidence per PRD 22.5.

### Backup/restore verification (2027-01-02, local)

Executed with Git Bash and PostgreSQL 18.4 binaries against the local `huntbazaar` database, isolated schema `huntbazaar_backup_src`:

- Migrated and seeded schema (`php artisan migrate --seed --force` with `DB_SEARCH_PATH=huntbazaar_backup_src`) and created one admin via `huntbazaar:bootstrap-admin`; counts before backup: `users=1`, `designers=1348`, all other tracked tables `0`.
- Ran `bash deploy/backup-database.sh` with `BACKUP_SCHEMA=huntbazaar_backup_src`: produced `huntbazaar-huntbazaar-20270102T095906Z.dump` (103,630 bytes) and verified `pg_restore --list` succeeded.
- Dropped the schema, then ran `bash deploy/restore-database.sh <dump> --yes`: restored successfully.
- Verified after restore: `users=1`, `designers=1348`, all other tracked tables `0`; `php artisan migrate:status` reported all 21 migrations `Ran` (3 framework + 18 application). A second full-database backup run (`BACKUP_SCHEMA` unset) also produced a verified custom-format archive. Temporary schema and dump files were removed after verification.

Limits of this evidence: the test ran on local PostgreSQL 18.4 via Git Bash, not on the production VM; it does not cover off-host copy, encryption at rest, or a production-size dataset. `pg_dump`/`pg_restore` version matches PostgreSQL 18.

## Recovery procedures (PRD 22.4)

- **Queue worker restart and failed-job inspection**: `systemctl restart huntbazaar-queue.service`; inspect `php artisan queue:failed`, `php artisan huntbazaar:queue-status`, and admin invitation delivery history. Log fields and retry steps are in `docs/queue-operations.md`.
- **Safe retry of invitation and thank-you email jobs**: fix the cause first, then `php artisan queue:retry <id>` (or `queue:retry all`). Retries rely on the existing idempotency keys and one-logical-notification constraint; do not manually mark a delivery/notification as `SENT` without provider evidence.
- **Invitation token revocation and replacement**: no admin revoke/reissue workflow is implemented (DEC-016 open, ADMIN-006 not started). For a SEV-1 token disclosure, contain via product-owner direction (for example disabling the invitation token row in PostgreSQL and rotating affected credentials), preserve audit/evidence, and record the incident; do not invent a token-replacement flow.
- **Designer catalogue seed restore**: `php artisan db:seed --class=DesignerCatalogSeeder --force` re-imports `database/data/huntstreet-designers.json`; the importer upserts by HuntStreet designer code, so the snapshot can be re-applied idempotently. Verify designer count and active flags afterward.
- **Configuration rollback**: keep the previous `.env`/secret version; restore it, run `php artisan config:cache`, re-run `php artisan huntbazaar:check-production-config`, and restart workers (`php artisan queue:restart`).
- **Application release rollback**: check out the previous release commit, run `composer install --no-dev --optimize-autoloader --no-interaction`, rebuild assets if frontend changed (`npm ci && npm run build`), clear and rebuild caches (`php artisan optimize:clear`, then `php artisan config:cache` and `php artisan route:clear`), run `php artisan migrate:status`, re-run `php artisan huntbazaar:check-production-config`, and restart queue workers. Roll back a migration batch (`php artisan migrate:rollback`) only when the migration's `down()` is verified safe and a fresh backup exists; otherwise restore the pre-release backup. `npm run build` must complete without warnings and the invitation page must be smoke-checked after deploy/rollback for the registration form, countdown, and confirmation (`browser-testing.md` describes the local browser acceptance harness).

## Incident response (PRD 22.3, 22.5)

| Severity | Example | Initial response |
| --- | --- | --- |
| SEV-1 | Token disclosure, unauthorized PII access, duplicate registrations at scale | Restrict affected flow, preserve evidence, revoke/rotate affected tokens or credentials, notify incident owner |
| SEV-2 | Registration unavailable, widespread invitation email failure, queue backlog threatening deadline | Restore service, inspect failed jobs/provider, communicate operational status |
| SEV-3 | Single invitation delivery failure or isolated form issue | Retry/resolve affected invitation; preserve audit record |
| SEV-4 | Cosmetic defect with no functional/security impact | Schedule normal remediation |

Record every significant incident with: incident ID and severity; start/end timestamps and timezone; affected requirement IDs and users/invitations using minimal PII; observed symptoms and impact; timeline and evidence; containment and recovery actions; data integrity assessment; root cause and corrective actions; whether user notification or legal/privacy escalation is required.

## Open items after OPS-002/OPS-004

- Production host provisioning, DNS, TLS issuance/renewal, and secret-manager wiring are operator tasks on the chosen VM.
- Production mail provider and sender identity remain open (DEC-005; GATE-009); the config check only rejects dev mailers and invalid sender values. The local SMTP delivery path was verified on 2027-01-02 with a local capture sink and `no-reply@huntbazaar.test` (`email-operations.md`); select and verify the production provider/sender, credentials, and DNS/deliverability before release.
- Alert routing/paging is not configured by these templates; the monitoring checklist maps signals to operator alerts.
- Off-host encrypted backup copy and monthly restore drill remain operator responsibilities.
- Production capacity validation remains blocked on PRD 12.3 inputs (DEC-023).
- Traceability reconciliation and independent Appendix B/product-owner GATE-015 sign-off remain open (`release-checklist.md`). The GATE-010 countdown wiring and local browser acceptance harness passed locally (`browser-testing.md`); no CI browser job is configured yet, and the invitation page requires `npm ci && npm run build` before serving so the Vite manifest exists.
