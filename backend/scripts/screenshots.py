#!/usr/bin/env python3
"""Capture the screens of the prototype and of the running application.

The images land in docs/SCREENS/ (the application) and in docs/PROTOTYPE/
(the clickable prototype). They are documentation, not a test.

    python3 scripts/screenshots.py [prototype|app|both]

The application part needs a server on the given port; the script starts one
against a throw-away database.
"""
import datetime
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

LOGIN_JS = """async () => {
  const r = await fetch('/api/v1/auth/login', {
    method: 'POST', headers: {'Content-Type': 'application/json'},
    body: JSON.stringify({identifier: 'admin@example.com', password: 'admin123'})
  });
  const j = await r.json();
  return (j.data && j.data.tokens && j.data.tokens.access_token) || '';
}"""
SCREENS = os.path.join(ROOT, "docs", "SCREENS")
PROTOTYPE = os.path.join(ROOT, "docs", "PROTOTYPE")


def chromium():
    explicit = os.environ.get("CHROMIUM_PATH", "")
    if explicit and os.path.exists(explicit):
        return explicit
    roots = [os.environ.get("PLAYWRIGHT_BROWSERS_PATH", ""),
             os.path.expanduser("~/.cache/ms-playwright"),
             "/root/.cache/ms-playwright"]
    for root in roots:
        if not root or not os.path.isdir(root):
            continue
        for name in sorted(os.listdir(root)):
            for candidate in (os.path.join(root, name, "chrome-linux", "chrome"),
                              os.path.join(root, name, "chrome-linux64", "chrome"),
                              os.path.join(root, name, "chrome-linux", "headless_shell"),
                              os.path.join(root, name, "chrome-linux64", "headless_shell")):
                if os.path.exists(candidate):
                    return candidate
    return None


def shoot(page, path, target):
    page.goto(path, wait_until="networkidle")
    time.sleep(1.4)
    page.screenshot(path=target)
    print("  -", os.path.relpath(target, ROOT))


def prototype(browser):
    print("Prototype:")
    page = browser.new_page(viewport={"width": 430, "height": 900})
    source = "file://" + os.path.join(PROTOTYPE, "index.html")
    for key, name in (("business", "screenshot-business.png"),
                      ("ads", "screenshot-ads.png"),
                      ("governance", "screenshot-governance.png"),
                      ("wallet", "screenshot-wallet.png"),
                      ("calls", "screenshot-calls.png"),
                      ("menu", "screenshot-menu.png"),
                      ("payment", "screenshot-payment.png")):
        page.goto(source, wait_until="load")
        time.sleep(0.5)
        page.evaluate("key => { document.querySelector(`#nav button[data-key='${key}']`).click(); }", key)
        time.sleep(0.6)
        frame = page.query_selector(".frame")
        if frame is None:
            continue
        frame.screenshot(path=os.path.join(PROTOTYPE, name))
        print("  -", os.path.relpath(os.path.join(PROTOTYPE, name), ROOT))
    page.close()


def api(base, token, method, path, payload=None):
    """Call the API of the running application."""
    data = json.dumps(payload).encode() if payload is not None else None
    request = urllib.request.Request(base + path, data=data, method=method,
                                     headers={"Content-Type": "application/json",
                                              "Authorization": "Bearer " + token})
    try:
        with urllib.request.urlopen(request, timeout=15) as response:
            return json.loads(response.read().decode() or "{}")
    except urllib.error.HTTPError as error:
        return json.loads(error.read().decode() or "{}")


def seed_content(base, token):
    """Fill the three modules so that the screenshots show something real."""
    # A verified account may open a business profile.
    api(base, token, "POST", "/api/v1/verification/submit",
       {"nin": "12345678901", "full_name": "Administrator"})
    profile = api(base, token, "POST", "/api/v1/business/profiles", {
        "name": "Adeola Designs", "tagline": "Branding and print",
        "category": "design", "city": "Lagos", "phone": "+2348000000001",
        "email": "hello@adeoladesigns.example", "tax_id": "1234567890123",
        "registration_number": "RC-1234567", "skills": ["Branding", "Print"],
    })
    profile_id = ((profile.get("data") or {}).get("profile") or {}).get("id")
    if profile_id:
        api(base, token, "POST", "/api/v1/business/profiles/%d/catalogue" % profile_id, {
            "name": "Business card design", "price_units": 15000, "is_service": 1,
        })
        api(base, token, "POST", "/api/v1/business/profiles/%d/catalogue" % profile_id, {
            "name": "Logo and brand sheet", "price_units": 50000,
        })
        api(base, token, "POST", "/api/v1/business/profiles/%d/documents" % profile_id, {
            "kind": "invoice", "is_taxable": 1, "tax_percent": 7.5,
            "items": [{"description": "Logo and brand sheet", "quantity": 1, "unit_price_units": 50000}],
        })
        api(base, token, "POST", "/api/v1/business/profiles/%d/submit" % profile_id, {})

    # A placement with a campaign on it.
    api(base, token, "POST", "/api/v1/admin/flags/ads.enabled", {"mode": "on"})
    api(base, token, "PUT", "/api/v1/admin/settings/ads.enabled", {"value": 1})
    placement = api(base, token, "POST", "/api/v1/ads/admin/placements", {
        "key": "feed_inline_1", "name": "Feed, first slot", "surface": "feed",
        "position": "inline", "is_active": 1, "cpm_units": 100, "cpp_units": 50,
    })
    placement_id = ((placement.get("data") or {}).get("placement") or {}).get("id")
    if placement_id:
        api(base, token, "POST", "/api/v1/ads/admin/campaigns", {
            "placement_id": placement_id, "title": "Ramadan offer",
            "body": "Two weeks of branding at half the price.",
            "pricing_model": "cpm", "rate_units": 100, "budget_units": 50000,
        })

    # An election that is open for the ballot.
    api(base, token, "POST", "/api/v1/admin/flags/governance.enabled", {"mode": "on"})
    election = api(base, token, "POST", "/api/v1/governance/admin/elections", {
        "title": "Ward chair 2026", "description": "An internal community election for the ward chair.",
        "scope_type": "ward", "scope_id": 0, "scope_name": "Ikeja GRA",
        "ballot_secrecy": "secret",
        "nomination_opens_at": datetime.datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S"),
        "nomination_closes_at": (datetime.datetime.utcnow() + datetime.timedelta(days=7)).strftime("%Y-%m-%d %H:%M:%S"),
        "voting_opens_at": datetime.datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S"),
        "voting_closes_at": (datetime.datetime.utcnow() + datetime.timedelta(days=7)).strftime("%Y-%m-%d %H:%M:%S"),
        "positions": [{"title": "Ward chair", "seats": 1}],
    })
    # One candidate is enough for the screenshot; the rule that every
    # position needs two is kept for the real thing.
    api(base, token, "PUT", "/api/v1/admin/settings/governance.min_candidates", {"value": 1})
    election_data = (election.get("data") or {}).get("election") or {}
    election_id = election_data.get("id")
    if election_id:
        position_id = (election_data.get("positions") or [{}])[0].get("id")
        api(base, token, "POST", "/api/v1/governance/admin/elections/%d/transition" % election_id,
            {"action": "open-nominations"})
        api(base, token, "POST", "/api/v1/governance/elections/%d/nominations" % election_id,
            {"position_id": position_id, "slogan": "For the ward"})
        api(base, token, "POST", "/api/v1/governance/admin/elections/%d/transition" % election_id,
            {"action": "open-voting"})

    # A chat, a post and a status, so the screens of the second wave show
    # something real instead of an empty list.
    friend = api(base, token, "POST", "/api/v1/auth/register", {
        "email": "ade@example.com", "password": "Str0ngPassw0rd!", "name": "Ade Okonkwo",
        "terms_accepted": True,
    })
    friend_token = ((friend.get("data") or {}).get("tokens") or {}).get("access_token")
    friend_id = ((friend.get("data") or {}).get("user") or {}).get("id")
    conversation_id = None
    if friend_token and friend_id:
        conversation = api(base, token, "POST", "/api/v1/conversations", {"user_id": friend_id})
        conversation_id = ((conversation.get("data") or {}).get("id"))
        if conversation_id:
            api(base, token, "POST", "/api/v1/conversations/%d/messages" % conversation_id, {
                "type": "text", "body": "The samples are ready for the shoot on Friday.",
            })
            api(base, friend_token, "POST", "/api/v1/conversations/%d/messages" % conversation_id, {
                "type": "text", "body": "Perfect, I will bring the *new* proofs.",
            })
            api(base, token, "POST", "/api/v1/conversations/%d/messages" % conversation_id, {
                "type": "text", "body": "Thank you @ade, that saves me a trip.",
            })

    api(base, token, "POST", "/api/v1/posts", {
        "body": "The new logo of Adeola Designs is ready. Which colour do you like?",
        "visibility": "public",
    })
    api(base, token, "POST", "/api/v1/statuses", {
        "type": "text", "body": "In the studio today.", "background": "#128C7E",
        "privacy_mode": "everyone",
    })

    return conversation_id


def application(browser, port):
    print("Application:")
    db = "/tmp/nexa_screens.db"
    if os.path.exists(db):
        os.unlink(db)
    env = dict(os.environ)
    env.update({"DB_DRIVER": "sqlite", "DB_PATH": db, "APP_KEY": "testkey",
                "APP_URL": f"http://127.0.0.1:{port}", "APP_ENV": "local",
                "MAIL_TRANSPORT": "log", "FORCE_HTTPS": "0"})
    subprocess.run(
        f"DB_DRIVER=sqlite DB_PATH={db} APP_KEY=testkey APP_URL=http://127.0.0.1:{port} "
        f"APP_ENV=local MAIL_TRANSPORT=log FORCE_HTTPS=0 php {ROOT}/scripts/install.php --admin-password=admin123",
        shell=True, env=env, capture_output=True)
    server = subprocess.Popen(
        ["/usr/bin/php", "-S", f"127.0.0.1:{port}", "-t", os.path.join(ROOT, "public"),
         os.path.join(ROOT, "public", "router.php")],
        env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(80):
        time.sleep(0.15)
        try:
            urllib.request.urlopen(f"http://127.0.0.1:{port}/health", timeout=2)
            break
        except Exception:
            pass

    try:
        page = browser.new_page(viewport={"width": 430, "height": 900})
        # Sign in as the administrator.
        page.goto(f"http://127.0.0.1:{port}/login", wait_until="networkidle")
        time.sleep(0.8)

        # The sign-in card carries the mark of JiSo, so it is worth a shot.
        page.screenshot(path=os.path.join(SCREENS, "screen-login.png"))
        print("  -", os.path.relpath(os.path.join(SCREENS, "screen-login.png"), ROOT))

        page.fill("input[name=identifier]", "admin@example.com")
        page.fill("input[name=password]", "admin123")
        token = page.evaluate(LOGIN_JS)
        page.locator("form button[type=submit]").first.click()
        time.sleep(2.5)

        # The administrator has to accept the Terms before the app opens.
        accept = page.get_by_text("Accept and continue")
        if accept.count():
            accept.first.click()
            time.sleep(1.5)

        # And the tour of the first run. The flag is written straight into
        # the local storage, so the shot never depends on the timing of the
        # first run.
        page.evaluate("() => { const s = JSON.parse(localStorage.getItem('jiso.settings') || '{}'); s.onboarded = true; localStorage.setItem('jiso.settings', JSON.stringify(s)); }")

        base = f"http://127.0.0.1:{port}"
        conversation_id = seed_content(base, token)

        for path, name in (("/chats", "screen-chats.png"),
                           ("/feed", "screen-feed.png"),
                           ("/status", "screen-status.png"),
                           ("/groups", "screen-groups.png"),
                           ("/emergency", "screen-emergency.png"),
                           ("/profile", "screen-profile.png"),
                           ("/menu", "screen-you.png"),
                           ("/calls", "screen-calls.png"),
                           ("/wallet", "screen-wallet.png"),
                           ("/business", "screen-business.png"),
                           ("/ads", "screen-ads.png"),
                           ("/governance", "screen-governance.png"),
                           ("/help", "screen-help.png"),
                           ("/admin", "screen-admin.png")):
            shoot(page, base + path, os.path.join(SCREENS, name))

        # The conversation itself: the header of the chat stays at the top,
        # the typing area stays at the bottom and the text box takes the
        # whole width of the screen.
        if conversation_id:
            shoot(page, base + f"/chats/{conversation_id}", os.path.join(SCREENS, "screen-conversation.png"))

        # The two tabs of the emergency screen: the panel that raises the
        # alarm, and the calm request that is not an emergency.
        page.goto(base + "/emergency", wait_until="networkidle")
        time.sleep(1.6)
        support = page.get_by_text("Request Support", exact=True)
        if support.count():
            support.first.click()
            time.sleep(1.4)
            page.screenshot(path=os.path.join(SCREENS, "screen-emergency-request.png"))
            print("  -", os.path.relpath(os.path.join(SCREENS, "screen-emergency-request.png"), ROOT))

        # The alert that is running: the responders, the three answers and
        # the numbers of the area.
        page.goto(base + "/emergency", wait_until="networkidle")
        time.sleep(1.6)
        button = page.locator(".sos-button")
        if button.count():
            button.first.hover()
            time.sleep(0.3)
            page.mouse.down()
            time.sleep(1.5)
            page.mouse.up()
            time.sleep(2.6)
            page.screenshot(path=os.path.join(SCREENS, "screen-emergency-live.png"))
            print("  -", os.path.relpath(os.path.join(SCREENS, "screen-emergency-live.png"), ROOT))

        # The desktop layout: a reading column with a second column beside
        # it, the way the app looks on a big screen.
        desktop = browser.new_page(viewport={"width": 1440, "height": 900})
        desktop.goto(base + "/login", wait_until="networkidle")
        time.sleep(0.8)
        desktop.fill("input[name=identifier]", "admin@example.com")
        desktop.fill("input[name=password]", "admin123")
        desktop.evaluate(LOGIN_JS)
        desktop.locator("form button[type=submit]").first.click()
        time.sleep(2.5)
        accept = desktop.get_by_text("Accept and continue")
        if accept.count():
            accept.first.click()
            time.sleep(1.5)
        desktop.evaluate("() => { const s = JSON.parse(localStorage.getItem('jiso.settings') || '{}'); s.onboarded = true; localStorage.setItem('jiso.settings', JSON.stringify(s)); }")
        for path, name in (("/feed", "screen-feed-desktop.png"),
                           ("/status", "screen-status-desktop.png"),
                           ("/groups", "screen-groups-desktop.png")):
            desktop.goto(base + path, wait_until="networkidle")
            time.sleep(1.6)
            desktop.screenshot(path=os.path.join(SCREENS, name))
            print("  -", os.path.relpath(os.path.join(SCREENS, name), ROOT))
        desktop.close()
        page.close()
    finally:
        server.terminate()


def main():
    what = sys.argv[1] if len(sys.argv) > 1 else "both"
    chrome = chromium()
    if not chrome:
        print("No Chromium build was found.")
        return 1
    os.makedirs(SCREENS, exist_ok=True)

    from playwright.sync_api import sync_playwright
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=chrome, args=["--no-sandbox"])
        if what in ("prototype", "both"):
            prototype(browser)
        if what in ("app", "both"):
            application(browser, 8790)
        browser.close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
