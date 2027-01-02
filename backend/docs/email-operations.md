# Email delivery operations

This runbook records the local GATE-009 verification of the invitation and thank-you email paths over a real SMTP transport, plus the remaining production provider decision. It does not select or approve a production mail provider or sender identity (DEC-005 production part remains open; release GATE-009 remains **BLOCKED** for production).

## Local verification harness

`backend/scripts/smtp-sink.php` is a minimal local SMTP capture server for development and verification. It speaks plain SMTP without AUTH/TLS, writes every accepted message to `--dir` as `.eml` plus a `.json` envelope sidecar (`queue_id`, `mail_from`, `rcpt_to`, `received_at`, `bytes`), and logs captured messages. It is not a production mail server.

Run it from `backend/`:

```powershell
php scripts/smtp-sink.php --host=127.0.0.1 --port=2526 --dir=storage/logs/smtp-sink
```

Point the application at it with a local sender identity and the database queue (examples for PowerShell; use a disposable schema/test database, never production values):

```powershell
$env:APP_URL = 'http://127.0.0.1:8124'
$env:DB_SEARCH_PATH = 'huntbazaar_mail_e2e' # created disposable PostgreSQL schema
$env:HUNTBAZAAR_TECHNICAL_TEST_RECEIVED_AT = '2026-12-20T10:00:00+07:00' # test-only future deadline override
$env:MAIL_MAILER = 'smtp'
$env:MAIL_SCHEME = 'smtp'
$env:MAIL_HOST = '127.0.0.1'
$env:MAIL_PORT = '2526'
$env:MAIL_USERNAME = 'null'
$env:MAIL_PASSWORD = 'null'
$env:MAIL_FROM_ADDRESS = 'no-reply@huntbazaar.test'
$env:MAIL_FROM_NAME = 'HUNTBAZAAR'
$env:QUEUE_CONNECTION = 'database'
```

Use the same environment for the migration/seed, `huntbazaar:bootstrap-admin`, the HTTP server, and every `queue:work`/`huntbazaar:queue-status` command. Create an invitation through the admin flow, run the worker to send it, open the link from the captured `.eml` to register, inspect the delayed thank-you job, then run the worker when it becomes due. Remove the disposable schema and capture directory afterwards.

## Local verification evidence (2027-01-02)

Environment: local Windows machine, PHP 8.5.12, local PostgreSQL 18.4 isolated schema `huntbazaar_mail_e2e` (migrated and seeded; 1 admin, 1348 designers, 2 gender options), PHP built-in HTTP server at `127.0.0.1:8124`, local SMTP sink at `127.0.0.1:2526`, `MAIL_MAILER=smtp`, sender `HUNTBAZAAR <no-reply@huntbazaar.test>`, database queue worker. Verification run: **107 checks, 0 failures**.

- **Invitation path**: admin logged in over HTTP and created an invitation. Delivery row started `QUEUED`, one `jobs` row existed after commit, and the encrypted payload did not contain the recipient email or a plaintext `rawToken` key. The database queue worker sent through the real `smtp` transport; the sink captured one message with SMTP envelope `MAIL FROM <no-reply@huntbazaar.test>` and single `RCPT TO <gate009-invitee@huntbazaar.test>`. The delivery moved to `SENT` with `attempt_count=1`, `sent_at`, no error code, and `provider_message_id` equal to the SMTP acceptance queue id returned by the server (`250 2.0.0 OK queued as ...`). The message had From `HUNTBAZAAR <no-reply@huntbazaar.test>`, To the stored recipient only, no Cc/Bcc, subject `Your invitation to HUNTBAZAAR`, a Message-ID under `@huntbazaar.test`, event greeting/date, and the absolute `/invitation/{token}` link from `APP_URL`. The invitation moved to `SENT`.
- **Registration and thank-you path**: the invitation page loaded over HTTP and registration POST succeeded. One registration row with code `HBZ-27-8Q2IMX` was created, the invitation moved to `REGISTERED`, the token was marked used, one `notifications` row started `SCHEDULED` with dedupe key `huntbazaar:registration:1:thank-you`, and one delayed job was queued for ~3600 seconds. Running the worker before the due time left the job queued, the notification `SCHEDULED`, and no email captured. The delay was then simulated by fast-forwarding the queued job's `available_at` (the one-hour wait was not physically waited) and the worker sent the thank-you email: notification `SENT` with `attempt_count=1`, `sent_at`, no error, and `provider_message_id` equal to the SMTP acceptance queue id. The captured message had the invitee only as recipient, subject `Thank you for registering — HUNTBAZAAR`, the invitee name, registration code, event name/date, and no birth date.
- **Real SMTP failure and retry**: the sink was stopped and a second invitation was created and processed by the worker. The delivery moved to `RETRYING`, `attempt_count=1`, safe error code `MAIL_TRANSPORT_ERROR`, no `sent_at`/`provider_message_id`, the invitation stayed `PENDING_SEND`, the job remained queued with `attempts=1` and backoff ~60 seconds, and `failed_jobs` stayed `0`. `huntbazaar:queue-status` exited `0` and reported `Invitation deliveries: QUEUED=0, SENDING=0, SENT=1, RETRYING=1, FAILED=0` and the sent thank-you. After restarting the sink, fast-forwarding the retry delay, and running the worker again, the delivery moved to `SENT` with `attempt_count=2`, error cleared, `provider_message_id` recorded, and the second invitation message captured for its recipient only.
- **Queue health and leakage checks**: final `huntbazaar:queue-status` exited `0` with `Invitation deliveries: ... SENT=2 ...`, `Thank-you notifications: ... SENT=1 ...`, and `Failed jobs: 0`. Raw tokens were absent from `jobs.payload`, `failed_jobs`, invitation deliveries, notifications, and audit logs. None of the raw tokens, invitee email addresses, or invitee name appeared in the application log bytes appended during the run.

Temporary schema and captured messages were removed after verification.

## Limitations of the local evidence

- The local SMTP sink does not use TLS or AUTH and is not a third-party provider; it verifies Laravel's real `smtp` transport, message construction, queue worker flow, delivery state, and retry handling, not provider-specific deliverability, DNS authentication (SPF/DKIM/DMARC), reputation, bounce handling, or inbox placement.
- The one-hour thank-you delay was verified as persisted/queued and blocked before due time, then simulated by fast-forwarding `available_at`; it was not physically waited in real time.
- `provider_message_id` for the SMTP transport is the SMTP server acceptance queue id; provider API message IDs and webhook delivery status depend on the future provider choice.
- Production host mail configuration and production provider/sender verification remain operator/product-owner tasks.

## Production decision checklist (deferred)

Production provider and sender selection remains open under DEC-005/GATE-009. Before production release, the owner/operator must record:

1. Selected provider (`smtp`, `resend`, `postmark`, `mailgun`, or `ses`), matching `MAIL_*`/provider settings, and credentials stored in the secret manager (never committed).
2. Approved sender address and domain, with SPF/DKIM/DMARC configured and verified for that domain.
3. Confirmation that `php artisan huntbazaar:check-production-config` passes on the production host with the selected mailer/sender.
4. A real-inbox smoke test for both invitation and thank-you delivery through the production worker, including acceptance/rejection handling and how `provider_message_id` is interpreted for the chosen provider.
5. Operator monitoring/alert routing for delivery failures and queue backlog as listed in `deployment-operations.md` (PRD 22.2).
