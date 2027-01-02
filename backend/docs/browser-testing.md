# Browser Acceptance Testing (GATE-010)

`scripts/browser-acceptance.py` is a runnable local/test browser harness for the invitation page, registration flow, and countdown (PRD 20.3, REQ-TIME-004/005/006, AC-006/010). It drives a real Chromium-family browser through Playwright against disposable PHP built-in servers and a temporary SQLite database.

It is local acceptance evidence, not a production load or capacity test. Designer search browser latency (OPS-005) remains unmeasured, and no CI browser job is configured yet.

## Components

- `backend/scripts/browser-acceptance.py`: starts disposable servers, runs Playwright scenarios, prints `PASS`/`FAIL` checks and a summary, exits `0` only when all checks pass.
- `backend/scripts/browser-fixture.php`: migrates and seeds a disposable SQLite file (guard requires `--confirm-local-sqlite`, non-production environment, and a non-default SQLite path), creates synthetic invitations, and prints fixture URLs/deadline as JSON. It uses synthetic emails and a random local `APP_KEY`; it never reads production data.
- `backend/public/build/manifest.json`: produced by `npm run build`; the invitation view loads `resources/js/app.js` through the same manifest/hot-file guard as `welcome.blade.php`, so PHP-only tests still work when assets are not built.

The harness never calls external services. It uses `MAIL_MAILER=log`, `QUEUE_CONNECTION=database`, a temporary SQLite file, and test-only deadline overrides in the spawned process environment (never written to `.env`).

## Prerequisites

- Vite production assets: from `backend/`, run `npm.cmd ci` once, then `npm.cmd run build`.
- Python 3 with Playwright installed (`python -m pip install playwright`) and a browser available. On this machine Playwright 1.65.2 is installed and Microsoft Edge 159 is used via `--channel msedge`; install bundled Chromium with `python -m playwright install chromium` if no system browser/channel is available.
- PHP with `pdo_sqlite`/`sqlite3` available. On this machine those extensions are disabled in `php.ini`; pass them with `--php-arg`.

## Run

From `backend/` on Windows PowerShell (extensions disabled in `php.ini`):

```powershell
npm.cmd run build
python scripts\browser-acceptance.py --channel msedge `
  --php-arg=-d --php-arg="extension=C:\Program Files\php\ext\php_pdo_sqlite.dll" `
  --php-arg=-d --php-arg="extension=C:\Program Files\php\ext\php_sqlite3.dll"
```

On a machine where PHP already has SQLite enabled:

```powershell
python scripts\browser-acceptance.py
```

Options:

- `--channel msedge` / `--channel chrome`: use an installed browser channel instead of bundled Chromium.
- `--php <path>`: PHP binary (default `PHP_BINARY` or `php`).
- `--php-arg <arg>`: repeatable extra PHP CLI flag applied to fixture, servers, and artisan calls.
- `--screenshots-dir <dir>`: save desktop open, confirmation, and mobile screenshots for review.
- `--keep-temp`: keep the temporary SQLite fixture directory for debugging; the script otherwise removes it, its logs, and both PHP servers on exit.

## Covered scenarios (69 checks)

- Fixture safety: disposable SQLite file only, synthetic invitations, non-production guard.
- Open invitation page: HTTP 200, server-bound read-only invited email, event name, exactly active designers only, designer search input.
- Countdown: renders `Xd Xh Xm Xs` matching the server deadline, creates exactly one interval, ticks down over time while keeping one interval, clears its interval at zero, shows `Registration closed` with no negative value, stays closed, and a refresh after the deadline returns the closed page (HTTP 410) without a countdown.
- jQuery + Vue: jQuery 3.7.1 is loaded from the local bundle; `window.tickScheduler` fires callbacks and its unsubscribe clears the interval.
- Clock tampering: a 6-hour `Date.now()` skew does not move the displayed countdown (server timestamp anchor + monotonic elapsed clock).
- Keyboard: tab order through email, name, birth date, gender radio group, designer search, designer checkboxes, and submit; arrow keys change the gender selection; Space toggles a designer; focus shows a visible outline; native validity blocks empty required fields.
- Validation: server-side error feedback for a missing designer preserves the entered name and re-renders the countdown.
- Registration: successful submit redirects to the confirmation with a `HBZ-YY-XXXXXX` registration code and no form/countdown; reopening the used link shows the same code read-only.
- Mobile viewport (390x844): no horizontal overflow, key controls fit the viewport with at least 44px height, designer search filters options.
- JavaScript disabled: server-rendered deadline and form still work; registration succeeds with server confirmation.
- Error capture: no console errors or page errors in the desktop, clock-skew, mobile, no-JS, and pre-reload zero-countdown scenarios. After the post-deadline reload returns HTTP 410, the check asserts no script/page errors (the browser's own HTTP 410 console message is expected for that navigation).

## Local verification evidence (2027-01-02)

Command (from `backend/`):

```powershell
npm.cmd run build
python scripts\browser-acceptance.py --channel msedge `
  --php-arg=-d --php-arg="extension=C:\Program Files\php\ext\php_pdo_sqlite.dll" `
  --php-arg=-d --php-arg="extension=C:\Program Files\php\ext\php_sqlite3.dll"
```

- Environment: Windows, PHP 8.5.12, Node 26.8.1 / npm 12.2.2, Vite 8.3.8, Python 3.13.16, Playwright 1.65.2, Microsoft Edge 159.0.4402.78.
- `npm.cmd run build`: succeeded, 11 modules transformed, no `[IMPORT_IS_UNDEFINED]` warning.
- Browser acceptance: `SUMMARY: checks=69 failures=0`, exit `0`; temporary SQLite fixture, servers, and logs cleaned up.
- Supporting PHPUnit: full suite 309 tests (305 passed, 4 skipped)/1614 assertions; `InvitationPageTest` 26 tests/292 assertions; also passed with `public/build` temporarily absent (26 tests/290 assertions), confirming the Vite guard.

## Limitations and open items

- This harness is local evidence. It is not wired into `.github/workflows/ci.yml`; CI browser test infrastructure (browser install, runner cost/time, artifact policy) is a deferred decision. The suite must remain runnable locally in the meantime.
- Verified only with one Chromium-family engine on Windows (Edge 159). Firefox/WebKit and other OS/browser combinations are not covered.
- Does not measure designer search latency or page responsiveness against PRD 12.1 targets; that stays with OPS-005/DEC-023.
- Uses a synthetic future deadline override for open-state scenarios and a short-deadline second server for the zero-state scenario; production deadline configuration is validated separately by `huntbazaar:check-production-config`.
