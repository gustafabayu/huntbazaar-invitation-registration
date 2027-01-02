#!/usr/bin/env python3
"""Local browser acceptance checks for the invitation form and countdown (GATE-010).

Starts disposable local servers (PHP built-in server + SQLite fixture) and drives
Playwright through the PRD 20.3 / 15.1 browser scenarios. Requires a Vite build
(public/build/manifest.json) and Python Playwright with an installed browser.
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

from playwright.sync_api import Page, sync_playwright

BACKEND = Path(__file__).resolve().parent.parent
SERVER_ROUTER = BACKEND / "vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
FIXTURE = BACKEND / "scripts/browser-fixture.php"
MANIFEST = BACKEND / "public/build/manifest.json"
JAKARTA = timezone(timedelta(hours=7))
COUNTDOWN_RE = re.compile(r"^(\d+)d (\d+)h (\d+)m (\d+)s$")
CODE_RE = re.compile(r"^HBZ-\d{2}-[A-Z0-9]{6}$")
INTERVAL_TRACKING_SCRIPT = """
window.__intervalCalls = 0;
window.__activeIntervals = new Set();
const __realSetInterval = window.setInterval.bind(window);
const __realClearInterval = window.clearInterval.bind(window);
window.setInterval = function (fn, ms, ...rest) {
  const id = __realSetInterval(fn, ms, ...rest);
  window.__intervalCalls++;
  window.__activeIntervals.add(id);
  return id;
};
window.clearInterval = function (id) {
  window.__activeIntervals.delete(id);
  return __realClearInterval(id);
};
"""


class Checks:
    def __init__(self) -> None:
        self.total = 0
        self.failed: list[str] = []

    def check(self, condition: bool, message: str) -> None:
        self.total += 1
        if condition:
            print(f"PASS: {message}")
        else:
            print(f"FAIL: {message}")
            self.failed.append(message)

    def equal(self, actual, expected, message: str) -> None:
        self.check(actual == expected, f"{message} (expected {expected!r}, got {actual!r})")


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(("127.0.0.1", 0))
        return int(sock.getsockname()[1])


def parse_countdown(text: str) -> int | None:
    match = COUNTDOWN_RE.match(text.strip())
    if not match:
        return None
    days, hours, minutes, seconds = (int(part) for part in match.groups())
    return days * 86400 + hours * 3600 + minutes * 60 + seconds


def expected_remaining(deadline_iso: str) -> float:
    deadline = datetime.fromisoformat(deadline_iso)
    return (deadline - datetime.now(timezone.utc)).total_seconds()


def attach_error_capture(page: Page, bucket: list[str]) -> None:
    page.on("pageerror", lambda error: bucket.append(f"pageerror: {error}"))
    page.on(
        "console",
        lambda message: bucket.append(f"console error: {message.text}") if message.type == "error" else None,
    )


def run_php(php: str, php_args: list[str], args: list[str], env: dict[str, str]) -> str:
    result = subprocess.run(
        [php, *php_args, *args],
        cwd=BACKEND,
        env=env,
        text=True,
        capture_output=True,
        timeout=120,
    )
    if result.returncode != 0:
        raise RuntimeError(
            f"PHP command failed ({result.returncode}): {' '.join(args)}\n"
            f"stdout:\n{result.stdout}\nstderr:\n{result.stderr}"
        )
    return result.stdout


def start_server(
    php: str,
    php_args: list[str],
    port: int,
    env: dict[str, str],
    log_path: Path,
) -> tuple[subprocess.Popen[str], object]:
    log_file = log_path.open("w", encoding="utf-8")
    process = subprocess.Popen(
        [php, *php_args, "-S", f"127.0.0.1:{port}", str(SERVER_ROUTER)],
        cwd=BACKEND / "public",
        env=env,
        stdout=log_file,
        stderr=subprocess.STDOUT,
        text=True,
    )
    return process, log_file


def wait_for_server(process: subprocess.Popen[str], base_url: str, timeout: float = 15.0) -> None:
    end = time.time() + timeout
    while time.time() < end:
        if process.poll() is not None:
            raise RuntimeError(f"PHP server exited early with code {process.returncode}")
        try:
            with urllib.request.urlopen(f"{base_url}/admin/login", timeout=1.5) as response:
                response.read()
                return
        except urllib.error.HTTPError:
            return
        except (urllib.error.URLError, TimeoutError, OSError):
            time.sleep(0.2)
    raise RuntimeError(f"PHP server did not become ready at {base_url}")


def stop_process(process: subprocess.Popen[str] | None, log_file: object | None) -> None:
    if process is not None and process.poll() is None:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait(timeout=5)
    if log_file is not None:
        log_file.close()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default=os.environ.get("PHP_BINARY", "php"))
    parser.add_argument(
        "--php-arg",
        action="append",
        default=[],
        help="Extra argument passed to every PHP CLI invocation (repeat for flags such as -d extension=...).",
    )
    parser.add_argument(
        "--channel",
        default=os.environ.get("PLAYWRIGHT_CHANNEL") or None,
        help="Playwright browser channel (for example msedge). Default uses bundled Chromium.",
    )
    parser.add_argument("--screenshots-dir", default=None, help="Optional directory for evidence screenshots.")
    parser.add_argument("--keep-temp", action="store_true", help="Keep the temporary SQLite fixture directory.")
    args = parser.parse_args()

    if not MANIFEST.exists():
        print("ERROR: public/build/manifest.json is missing. Run `npm run build` from backend/ first.", file=sys.stderr)
        return 2

    checks = Checks()
    temp_dir = Path(tempfile.mkdtemp(prefix="huntbazaar-browser-"))
    sqlite_path = temp_dir / "browser.sqlite"
    sqlite_path.touch()
    main_port = free_port()
    main_base = f"http://127.0.0.1:{main_port}"
    screenshots = Path(args.screenshots_dir).resolve() if args.screenshots_dir else None
    if screenshots is not None:
        screenshots.mkdir(parents=True, exist_ok=True)

    deadline = (datetime.now(JAKARTA) + timedelta(days=1)).replace(microsecond=0)
    app_key = "base64:" + base64.b64encode(os.urandom(32)).decode("ascii")

    env = os.environ.copy()
    for key in ("DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_SSLMODE", "DB_SEARCH_PATH",
                "HUNTBAZAAR_TECHNICAL_TEST_RECEIVED_AT", "HUNTBAZAAR_REGISTRATION_DEADLINE_AT"):
        env.pop(key, None)
    env.update({
        "APP_ENV": "local",
        "APP_DEBUG": "false",
        "APP_KEY": app_key,
        "APP_URL": main_base,
        "APP_TIMEZONE": "Asia/Jakarta",
        "HUNTBAZAAR_EVENT_NAME": "HUNTBAZAAR",
        "HUNTBAZAAR_EVENT_DATE": "2026-12-12",
        "HUNTBAZAAR_EVENT_TIMEZONE": "Asia/Jakarta",
        "HUNTBAZAAR_REGISTRATION_DEADLINE_AT": deadline.isoformat(),
        "DB_CONNECTION": "sqlite",
        "DB_DATABASE": str(sqlite_path),
        "DB_URL": "",
        "DB_FOREIGN_KEYS": "true",
        "SESSION_DRIVER": "database",
        "CACHE_STORE": "array",
        "QUEUE_CONNECTION": "database",
        "MAIL_MAILER": "log",
        "MAIL_FROM_ADDRESS": "no-reply@huntbazaar.test",
        "MAIL_FROM_NAME": "HUNTBAZAAR",
    })

    main_process: subprocess.Popen[str] | None = None
    main_log: object | None = None
    zero_process: subprocess.Popen[str] | None = None
    zero_log: object | None = None

    try:
        fixture_raw = run_php(
            args.php,
            args.php_arg,
            [str(FIXTURE), "--confirm-local-sqlite"],
            env,
        )
        fixture = json.loads(fixture_raw.strip().splitlines()[-1])
        checks.check(len(fixture["invitations"]) == 4, "disposable SQLite fixture seeded four invitations")

        main_process, main_log = start_server(
            args.php, args.php_arg, main_port, env, temp_dir / "main-server.log"
        )
        wait_for_server(main_process, main_base)

        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(channel=args.channel)

            # --- Desktop invitation, countdown, tick bridge, keyboard, validation, confirmation ---
            desktop_errors: list[str] = []
            desktop = browser.new_context(viewport={"width": 1280, "height": 900})
            desktop.add_init_script(INTERVAL_TRACKING_SCRIPT)
            page = desktop.new_page()
            attach_error_capture(page, desktop_errors)

            main_url = fixture["invitations"]["main"]["url"]
            main_email = fixture["invitations"]["main"]["email"]
            response = page.goto(main_url, wait_until="load")
            checks.equal(response.status if response else None, 200, "open invitation page returns HTTP 200")
            checks.check(page.locator("#invitee-email").input_value() == main_email, "read-only email is server-bound")
            checks.check(page.locator("#invitee-email").get_attribute("readonly") is not None, "invited email is readonly")
            checks.check(page.locator("form").count() == 1, "registration form is rendered")
            checks.check(page.locator("text=HUNTBAZAAR").first.is_visible(), "event name is rendered")
            checks.check(page.locator("#designer-search").is_visible(), "designer search input is rendered")
            checks.check(page.locator(".designer-option").count() == 3, "only active designers are rendered")

            page.locator(".countdown").wait_for(state="visible", timeout=5000)
            first_countdown = page.locator(".countdown").inner_text().strip()
            first_seconds = parse_countdown(first_countdown)
            checks.check(first_seconds is not None, f"countdown renders days/hours/minutes/seconds ({first_countdown})")
            checks.check(
                first_seconds is not None and abs(first_seconds - expected_remaining(fixture["deadline_at"])) <= 15,
                "countdown matches server deadline",
            )
            checks.check(
                page.evaluate("window.__intervalCalls") == 1 and page.evaluate("window.__activeIntervals.size") == 1,
                "countdown creates exactly one active interval",
            )
            time.sleep(2.2)
            second_countdown = page.locator(".countdown").inner_text().strip()
            second_seconds = parse_countdown(second_countdown)
            checks.check(
                second_seconds is not None and first_seconds is not None and 1 <= first_seconds - second_seconds <= 4,
                f"countdown ticks down once per second ({first_countdown} -> {second_countdown})",
            )
            checks.check(
                page.evaluate("window.__activeIntervals.size") == 1,
                "countdown keeps a single active interval while ticking",
            )

            bridge_result = page.evaluate(
                """
                () => new Promise((resolve) => {
                  let ticks = 0;
                  const unsubscribe = window.tickScheduler(50, () => {
                    ticks++;
                  });
                  setTimeout(() => {
                    const beforeUnsubscribe = ticks;
                    unsubscribe();
                    const activeAfterUnsubscribe = window.__activeIntervals.size;
                    setTimeout(() => resolve({
                      beforeUnsubscribe,
                      afterUnsubscribe: ticks,
                      activeAfterUnsubscribe,
                    }), 150);
                  }, 180);
                })
                """
            )
            checks.check(
                bridge_result["beforeUnsubscribe"] > 0,
                "jQuery tickScheduler drives callbacks",
            )
            checks.check(
                bridge_result["afterUnsubscribe"] == bridge_result["beforeUnsubscribe"]
                and bridge_result["activeAfterUnsubscribe"] == 1,
                "jQuery tickScheduler unsubscribe clears its interval",
            )
            checks.check(
                page.evaluate("window.jQuery && window.jQuery.fn.jquery") == "3.7.1",
                "jQuery is loaded on the invitation page",
            )

            if screenshots is not None:
                page.screenshot(path=str(screenshots / "invitation-desktop-open.png"), full_page=True)

            # Keyboard navigation, radio arrow keys, checkbox Space toggle, focus-visible outline.
            page.locator("#invitee-email").focus()
            page.keyboard.press("Tab")
            checks.equal(page.evaluate("document.activeElement.id"), "full_name", "Tab moves to full name")
            page.keyboard.press("Tab")
            checks.equal(page.evaluate("document.activeElement.id"), "birth_date", "Tab moves to birth date")
            for _ in range(4):
                page.keyboard.press("Tab")
                if page.evaluate("document.activeElement.name") == "gender_option_id":
                    break
            radio_state = page.evaluate(
                "({name: document.activeElement.name, value: document.activeElement.value})"
            )
            checks.equal(radio_state["name"], "gender_option_id", "Tab moves to gender radio group")
            page.keyboard.press("ArrowRight")
            checked_radios = page.locator('input[name="gender_option_id"]:checked').count()
            checks.check(
                checked_radios == 1 and page.evaluate("document.activeElement.value") != radio_state["value"],
                "arrow keys change selected gender option",
            )
            page.keyboard.press("Tab")
            checks.equal(page.evaluate("document.activeElement.id"), "designer-search", "Tab moves to designer search")
            page.locator("#designer-search").fill("chan")
            checks.check(
                page.locator(".designer-option", has_text="Chanel").is_visible()
                and not page.locator(".designer-option", has_text="Dior").is_visible(),
                "designer search filters visible options",
            )
            page.locator("#designer-search").fill("")
            checks.check(
                page.locator(".designer-option", has_text="Dior").is_visible(),
                "clearing designer search restores options",
            )
            page.keyboard.press("Tab")
            checks.equal(
                page.evaluate("document.activeElement.type"),
                "checkbox",
                "Tab moves to designer checkbox",
            )
            page.keyboard.press("Space")
            checks.check(
                page.locator(".designer-option input:checked").count() == 1,
                "Space selects designer checkbox",
            )
            page.keyboard.press("Space")
            checks.check(
                page.locator(".designer-option input:checked").count() == 0,
                "Space deselects designer checkbox",
            )
            for _ in range(8):
                page.keyboard.press("Tab")
                if page.evaluate("document.activeElement.tagName") == "BUTTON":
                    break
            checks.check(
                page.evaluate("document.activeElement.tagName") == "BUTTON",
                "keyboard reaches submit button",
            )
            focus_outline = page.evaluate(
                "(() => { const s = getComputedStyle(document.activeElement); return {style: s.outlineStyle, width: s.outlineWidth}; })()"
            )
            checks.check(
                focus_outline["style"] != "none" and float(focus_outline["width"].replace("px", "")) >= 2,
                f"keyboard focus shows visible outline ({focus_outline})",
            )
            checks.check(
                not page.evaluate("document.querySelector('form').checkValidity()"),
                "empty required fields fail browser validity before submit",
            )

            # Server validation feedback.
            page.locator("#full_name").fill("Browser Invitee")
            page.locator("#birth_date").fill("1990-05-15")
            with page.expect_navigation(wait_until="load"):
                page.locator('button[type="submit"]').click()
            checks.check(
                "The designers field is required." in page.locator('.notice[role="alert"]').inner_text(),
                "server validation feedback is shown for missing designer",
            )
            checks.equal(page.locator("#full_name").input_value(), "Browser Invitee", "entered name is preserved")
            checks.check(page.locator(".countdown").is_visible(), "countdown re-renders after validation redirect")

            # Successful registration through search + checkbox + submit.
            page.locator("#designer-search").fill("chan")
            page.locator(".designer-option", has_text="Chanel").locator("input").check()
            with page.expect_navigation(wait_until="load"):
                page.locator('button[type="submit"]').click()
            checks.check(
                page.locator("h1").inner_text().strip() == "Registration confirmed",
                "successful submit redirects to confirmation",
            )
            checks.check(page.locator("text=You are registered").is_visible(), "confirmation shows registered message")
            code = page.locator(".code").inner_text().strip()
            checks.check(CODE_RE.match(code) is not None, f"confirmation shows registration code ({code})")
            checks.check(page.locator("form").count() == 0, "confirmation has no registration form")
            checks.check(page.locator("[data-countdown-root]").count() == 0, "confirmation has no countdown")
            if screenshots is not None:
                page.screenshot(path=str(screenshots / "invitation-desktop-confirmation.png"), full_page=True)

            page.reload(wait_until="load")
            checks.equal(page.locator(".code").inner_text().strip(), code, "reopening used link shows same code")
            checks.check(page.locator("form").count() == 0, "reopened used link stays read-only")
            checks.check(not desktop_errors, f"desktop invitation flow has no console/page errors ({desktop_errors})")
            desktop.close()

            # --- Client clock tampering is ignored after mount (server-anchored elapsed clock) ---
            skew_errors: list[str] = []
            skew_context = browser.new_context(viewport={"width": 1280, "height": 900})
            skew_context.add_init_script(
                """
                const __realDateNow = Date.now.bind(Date);
                window.__clockSkewMs = 6 * 60 * 60 * 1000;
                Date.now = () => __realDateNow() + window.__clockSkewMs;
                """
            )
            skew_page = skew_context.new_page()
            attach_error_capture(skew_page, skew_errors)
            mobile_url = fixture["invitations"]["mobile"]["url"]
            skew_page.goto(mobile_url, wait_until="load")
            skew_page.locator(".countdown").wait_for(state="visible", timeout=5000)
            skew_first = parse_countdown(skew_page.locator(".countdown").inner_text())
            skew_note = skew_page.evaluate(
                "Date.now() - new Date(document.querySelector('[data-countdown-root]').dataset.serverNow).getTime()"
            )
            checks.check(skew_note > 5 * 60 * 60 * 1000, "browser clock skew test hook is active")
            time.sleep(2.2)
            skew_second = parse_countdown(skew_page.locator(".countdown").inner_text())
            checks.check(
                skew_first is not None
                and skew_second is not None
                and 1 <= skew_first - skew_second <= 4
                and abs(skew_second - expected_remaining(fixture["deadline_at"])) <= 15,
                f"tampered browser clock does not move countdown ({skew_first} -> {skew_second})",
            )
            checks.check(not skew_errors, f"clock-skew scenario has no console/page errors ({skew_errors})")
            skew_context.close()

            # --- Mobile layout and touch targets ---
            mobile_errors: list[str] = []
            mobile_context = browser.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=3)
            mobile = mobile_context.new_page()
            attach_error_capture(mobile, mobile_errors)
            response = mobile.goto(mobile_url, wait_until="load")
            checks.equal(response.status if response else None, 200, "mobile invitation page returns HTTP 200")
            mobile.locator(".countdown").wait_for(state="visible", timeout=5000)
            checks.check(
                mobile.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 1"),
                "mobile page has no horizontal overflow",
            )
            for selector, label in (
                ("#full_name", "full name input"),
                ("#birth_date", "birth date input"),
                ("#designer-search", "designer search input"),
                ("button[type='submit']", "submit button"),
                (".option", "gender option"),
                (".designer-option", "designer option"),
            ):
                box = mobile.locator(selector).first.bounding_box()
                checks.check(
                    box is not None and box["height"] >= 44 and box["x"] >= 0 and box["x"] + box["width"] <= 391,
                    f"mobile {label} fits viewport and is at least 44px tall",
                )
            mobile.locator("#designer-search").fill("dior")
            checks.check(
                mobile.locator(".designer-option", has_text="Dior").is_visible()
                and not mobile.locator(".designer-option", has_text="Chanel").is_visible(),
                "mobile designer search filters options",
            )
            if screenshots is not None:
                mobile.screenshot(path=str(screenshots / "invitation-mobile-open.png"), full_page=True)
            checks.check(not mobile_errors, f"mobile scenario has no console/page errors ({mobile_errors})")
            mobile_context.close()

            # --- JavaScript disabled: form still renders and server enforces registration ---
            nojs_errors: list[str] = []
            nojs_context = browser.new_context(java_script_enabled=False, viewport={"width": 1280, "height": 900})
            nojs = nojs_context.new_page()
            attach_error_capture(nojs, nojs_errors)
            nojs_url = fixture["invitations"]["nojs"]["url"]
            response = nojs.goto(nojs_url, wait_until="load")
            checks.equal(response.status if response else None, 200, "no-JS invitation page returns HTTP 200")
            checks.check(
                "Registration closes" in nojs.locator("header").inner_text(),
                "no-JS page shows server-rendered deadline",
            )
            checks.check(nojs.locator(".countdown").count() == 0, "no-JS page has no mounted countdown")
            checks.check(nojs.locator("form").count() == 1, "no-JS page still renders registration form")
            nojs.locator("#full_name").fill("No Script Invitee")
            nojs.locator("#birth_date").fill("1991-06-20")
            nojs.locator('input[name="gender_option_id"]').first.check()
            nojs.locator('.designer-option input').first.check()
            with nojs.expect_navigation(wait_until="load"):
                nojs.locator('button[type="submit"]').click()
            nojs_code = nojs.locator(".code").inner_text().strip()
            checks.check(
                nojs.locator("h1").inner_text().strip() == "Registration confirmed"
                and CODE_RE.match(nojs_code) is not None,
                f"no-JS registration succeeds with server confirmation ({nojs_code})",
            )
            checks.check(not nojs_errors, f"no-JS scenario has no console/page errors ({nojs_errors})")
            nojs_context.close()

            # --- Countdown reaches zero against a short-deadline server ---
            zero_port = free_port()
            zero_base = f"http://127.0.0.1:{zero_port}"
            zero_deadline = (datetime.now(JAKARTA) + timedelta(seconds=15)).replace(microsecond=0)
            zero_env = env.copy()
            zero_env["APP_URL"] = zero_base
            zero_env["HUNTBAZAAR_REGISTRATION_DEADLINE_AT"] = zero_deadline.isoformat()
            zero_process, zero_log = start_server(
                args.php, args.php_arg, zero_port, zero_env, temp_dir / "zero-server.log"
            )
            wait_for_server(zero_process, zero_base)
            zero_path = urllib.parse.urlparse(fixture["invitations"]["zero"]["url"]).path
            zero_url = f"{zero_base}{zero_path}"

            zero_errors: list[str] = []
            zero_context = browser.new_context(viewport={"width": 1280, "height": 900})
            zero_context.add_init_script(INTERVAL_TRACKING_SCRIPT)
            zero_page = zero_context.new_page()
            attach_error_capture(zero_page, zero_errors)
            response = zero_page.goto(zero_url, wait_until="load")
            checks.equal(response.status if response else None, 200, "short-deadline page starts open")
            zero_page.locator(".countdown").wait_for(state="visible", timeout=5000)
            checks.check(
                parse_countdown(zero_page.locator(".countdown").inner_text()) is not None,
                "short-deadline countdown starts positive",
            )
            zero_page.locator(".closed").wait_for(state="visible", timeout=30000)
            closed_text = zero_page.locator(".closed").inner_text().strip()
            checks.equal(closed_text, "Registration closed", "countdown switches to closed state at zero")
            checks.check("-" not in closed_text, "closed state shows no negative countdown")
            checks.check(
                zero_page.evaluate("window.__activeIntervals.size") == 0,
                "countdown clears its interval at zero",
            )
            time.sleep(1.2)
            checks.equal(
                zero_page.locator(".closed").inner_text().strip(),
                "Registration closed",
                "closed state stays closed after zero",
            )
            checks.check(not zero_errors, f"countdown-zero scenario has no console/page errors before reload ({zero_errors})")
            closed_response = zero_page.reload(wait_until="load")
            checks.equal(
                closed_response.status if closed_response else None,
                410,
                "refresh after deadline returns closed page HTTP 410",
            )
            checks.check(zero_page.locator(".countdown").count() == 0, "closed page has no countdown")
            checks.check(
                not [entry for entry in zero_errors if entry.startswith("pageerror")],
                "closed page after deadline has no script errors",
            )
            zero_context.close()
            stop_process(zero_process, zero_log)
            zero_process, zero_log = None, None

            browser.close()

        print("")
        print(f"SUMMARY: checks={checks.total} failures={len(checks.failed)}")
        for failure in checks.failed:
            print(f"FAILED: {failure}")
        return 0 if not checks.failed else 1
    except Exception as error:  # noqa: BLE001 - report local harness failure clearly
        print(f"ERROR: {error}", file=sys.stderr)
        return 1
    finally:
        stop_process(zero_process, zero_log)
        stop_process(main_process, main_log)
        if args.keep_temp:
            print(f"Kept temporary fixture directory: {temp_dir}")
        else:
            shutil.rmtree(temp_dir, ignore_errors=True)


if __name__ == "__main__":
    raise SystemExit(main())
