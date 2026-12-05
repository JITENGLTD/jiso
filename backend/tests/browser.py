#!/usr/bin/env python3
"""Browser smoke test for the web client.

Drives the real PWA in headless Chromium: the sign-in screen, a failed
sign-in, registration, the onboarding tour and every tab of the bottom bar,
in both the mobile and the desktop layout.

    python3 tests/browser.py

Requires the Playwright python package and a Chromium build.
"""
import subprocess, time, os, sys, json, base64, shutil
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

port = 8700
base = f"http://127.0.0.1:{port}"
db = "/tmp/nexatest_ui.db"
if os.path.exists(db):
    os.unlink(db)
PHP_BIN = shutil.which("php") or "/usr/bin/php"

env = dict(os.environ)
env.update({
    "DB_DRIVER": "sqlite", "DB_PATH": db, "APP_KEY": "testkey",
    "APP_URL": base, "APP_ENV": "local", "MAIL_TRANSPORT": "log", "FORCE_HTTPS": "0",
    # The ways to pay: the gateways and the account of the platform, so the
    # wallet can show them.
    "PAYSTACK_SECRET_KEY": "sk_test_jiso", "PAYSTACK_PUBLIC_KEY": "pk_test_jiso",
    "STRIPE_SECRET_KEY": "sk_test_jiso", "STRIPE_PUBLISHABLE_KEY": "pk_test_jiso",
    "STRIPE_WEBHOOK_SECRET": "whsec_jiso_test",
    "PAYMENTS_BANK_NAME": "Test Bank",
    "PAYMENTS_BANK_ACCOUNT_NAME": "JiSo Test Ltd",
    "PAYMENTS_BANK_ACCOUNT_NUMBER": "0123456789",
})

# The suite runs on SQLite by default. Set NEXA_TEST_DRIVER=mysql (with
# NEXA_TEST_DB_NAME, NEXA_TEST_DB_USER, NEXA_TEST_DB_PASS) to drive the real
# browser against a MySQL or MariaDB server.
driver = os.environ.get("NEXA_TEST_DRIVER", "sqlite").lower()
if driver == "mysql":
    env.update({
        "DB_DRIVER": "mysql",
        "DB_HOST": os.environ.get("NEXA_TEST_DB_HOST", "127.0.0.1"),
        "DB_PORT": os.environ.get("NEXA_TEST_DB_PORT", "3306"),
        "DB_NAME": os.environ.get("NEXA_TEST_DB_NAME", "nexatest"),
        "DB_USER": os.environ.get("NEXA_TEST_DB_USER", "root"),
        "DB_PASS": os.environ.get("NEXA_TEST_DB_PASS", ""),
    })
# Start from an empty database. On SQLite that means a new file, on MySQL it
# means the test database is dropped, recreated or emptied, so a run never
# inherits the accounts, posts or media of an earlier run.
reset = subprocess.run([PHP_BIN, os.path.join(ROOT, "tests", "reset_db.php")],
                        env=env, capture_output=True, text=True)
if reset.returncode != 0:
    print("Database reset failed:\n" + reset.stdout + reset.stderr)
    sys.exit(1)
print(reset.stdout.strip())

subprocess.run(
    f"DB_DRIVER={env['DB_DRIVER']} DB_PATH={db} APP_KEY=testkey APP_URL={base} APP_ENV=local "
    f"MAIL_TRANSPORT=log FORCE_HTTPS=0 php {ROOT}/scripts/install.php --admin-password=admin123",
    shell=True, env=env, capture_output=True)
server = subprocess.Popen(
    [PHP_BIN, "-S", f"127.0.0.1:{port}", "-t", os.path.join(ROOT, "public"), os.path.join(ROOT, "public", "router.php")],
    env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
for _ in range(80):
    time.sleep(0.15)
    try:
        urllib.request.urlopen(base + "/health", timeout=2)
        break
    except Exception:
        pass

from playwright.sync_api import sync_playwright

def find_chromium():
    """Locate a Chromium build: an explicit path, or the Playwright cache."""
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
            for candidate in (
                os.path.join(root, name, "chrome-linux", "chrome"),
                os.path.join(root, name, "chrome-linux", "headless_shell"),
            ):
                if os.path.exists(candidate):
                    return candidate
    return None


CHROME = find_chromium()
errors = []
results = []


_admin_token = None

def admin_api(method, path, payload=None):
    """Call the API as the administrator, the way a person would."""
    global _admin_token
    if _admin_token is None:
        body = json.dumps({"identifier": "admin@example.com", "password": "admin123"}).encode()
        request = urllib.request.Request(base + "/api/v1/auth/login", data=body,
                                         headers={"Content-Type": "application/json"}, method="POST")
        with urllib.request.urlopen(request, timeout=10) as response:
            _admin_token = json.loads(response.read().decode())["data"]["tokens"]["access_token"]
    data = json.dumps(payload).encode() if payload is not None else None
    request = urllib.request.Request(base + path, data=data, method=method,
                                     headers={"Content-Type": "application/json",
                                              "Authorization": "Bearer " + _admin_token})
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            return response.status, json.loads(response.read().decode() or "{}")
    except urllib.error.HTTPError as error:
        return error.code, json.loads(error.read().decode() or "{}")


def check(label, condition, detail=""):
    results.append((label, condition, detail))
    mark = "PASS" if condition else "FAIL"
    print(f"  [{mark}] {label}" + (f" -- {detail}" if detail else ""))


def sign_in_as(page, identifier, password):
    """Sign in in the browser from scratch, as another account."""
    page.evaluate("() => { try { localStorage.clear(); } catch (e) {} }")
    page.goto(base + "/login", wait_until="networkidle")
    time.sleep(1.0)
    page.fill("input[name=identifier]", identifier)
    page.fill("input[name=password]", password)
    page.locator("form button[type=submit]").first.click()
    time.sleep(2.6)
    page.evaluate("() => { const s = JSON.parse(localStorage.getItem('jiso.settings') || '{}'); s.onboarded = true; localStorage.setItem('jiso.settings', JSON.stringify(s)); }")


try:
    with sync_playwright() as p:
        # The fake camera and the fake microphone let the suite make a real
        # call between two tabs, so that the sound and the picture of the
        # other side are really there.
        launch = {"args": [
            "--no-sandbox",
            "--use-fake-device-for-media-stream",
            "--use-fake-ui-for-media-stream",
            "--autoplay-policy=no-user-gesture-required",
        ]}
        if CHROME:
            launch["executable_path"] = CHROME
        browser = p.chromium.launch(**launch)
        page = browser.new_page(viewport={"width": 390, "height": 844})
        page.on("pageerror", lambda e: errors.append(f"pageerror: {e}"))
        page.on("console", lambda m: errors.append(f"console.{m.type}: {m.text}") if m.type == "error" else None)

        # Every answer of the API that is not a success is written down with
        # its address, so a refused call can be told apart from a broken
        # one. The suite deliberately refuses some calls.
        refused = []

        def upload_picture(token):
            """Upload a tiny picture and return the id of the media."""
            boundary = "----nexa" + str(int(time.time() * 1000))
            pixels = base64.b64decode(
                "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
            )
            body_bytes = b""
            body_bytes += ("--%s\r\n" % boundary).encode()
            body_bytes += ('Content-Disposition: form-data; name="file"; filename="pixel.png"\r\n').encode()
            body_bytes += ("Content-Type: image/png\r\n\r\n").encode()
            body_bytes += pixels + b"\r\n"
            body_bytes += ("--%s--\r\n" % boundary).encode()
            request = urllib.request.Request(base + "/api/v1/media", data=body_bytes, method="POST")
            request.add_header("Content-Type", "multipart/form-data; boundary=%s" % boundary)
            request.add_header("Authorization", "Bearer " + token)
            try:
                with urllib.request.urlopen(request, timeout=20) as response:
                    data = json.loads(response.read().decode() or "{}")
            except Exception:
                return None
            media = (data.get("data") or {})
            return media.get("id") or (media.get("media") or {}).get("id")

        def on_response(response):
            if "/api/v1/" not in response.url:
                return
            if response.status >= 400:
                refused.append((response.status, response.url.replace(base, "")))

        page.on("response", on_response)

        # ---------------------------------------------------------- login
        page.goto(base + "/", wait_until="networkidle")
        check("the app shell loads", page.title() == "JiSo", page.title())
        check("the sign-in form is shown", page.locator("input[name=identifier]").count() > 0)
        check("the bottom tab bar exists", page.get_by_text("Chats", exact=True).count() > 0)

        # A bad password must produce a plain-language message, not a crash.
        page.fill("input[name=identifier]", "nobody@example.com")
        page.fill("input[name=password]", "wrong-password")
        page.locator("form button[type=submit]").first.click()
        time.sleep(1.2)
        text = page.inner_text("body")
        check("a failed sign-in shows a readable message",
              "do not match" in text or "invalid" in text.lower(), text[:0].replace("\n", " "))

        # ---------------------------------------------------------- register
        page.goto(base + "/register", wait_until="networkidle")
        time.sleep(0.6)
        # Switch the card to the "Create account" tab.
        create_tab = page.get_by_role("tab", name="Create account")
        if create_tab.count() > 0:
            create_tab.first.click()
            time.sleep(0.6)
        email = f"ui{int(time.time())}@example.com"
        filled = False
        for sel in ["input[name=email]", "input[type=email]"]:
            if page.locator(sel).count() > 0:
                page.fill(sel, email)
                filled = True
                break
        check("the registration form has an email field", filled)
        page.fill("input[name=password]", "Str0ngPassw0rd!")
        name_field = page.locator("input[name=name]")
        if name_field.count() > 0:
            name_field.fill("UI Tester")
        # Accept the terms if the form asks for it.
        checkbox = page.locator("input[type=checkbox]")
        if checkbox.count() > 0:
            checkbox.first.check()
        page.locator("form button[type=submit]").first.click()
        time.sleep(2.5)

        body = page.inner_text("body")
        check("the registration succeeded", "/welcome" in page.url or "/chats" in page.url, page.url)
        check("the onboarding tour is shown", "Skip the tour" in body or "Next" in body, body[:80].replace("\n", " "))

        # Leave the tour.
        skip = page.get_by_text("Skip the tour", exact=True)
        if skip.count() > 0:
            skip.first.click()
            time.sleep(1.2)
        elif page.get_by_text("Get started", exact=True).count() > 0:
            page.get_by_text("Get started", exact=True).first.click()
            time.sleep(1.2)
        check("the tour can be dismissed", "Skip the tour" not in page.inner_text("body"), page.url)

        # ---------------------------------------------------------- tabs
        html = page.evaluate("() => { const nav = document.querySelector('nav[aria-label], .tabbar, .tabs, [class*=tab]'); return nav ? nav.outerHTML.slice(0, 900) : 'NO TAB ELEMENT'; }")
        print("TABBAR HTML:", html[:900])
        for tab in ["Status", "Feed", "Groups", "Chats", "You"]:
            try:
                button = page.locator("#tabbar button").filter(has_text=tab).first
                button.click(timeout=5000)
                time.sleep(1.1)
                body = page.inner_text("body")
                check(f"the {tab} tab renders", len(body) > 40 and tab.lower() in body.lower(),
                      body[:70].replace("\n", " "))
            except Exception as e:
                check(f"the {tab} tab renders", False, type(e).__name__)

        # ------------------------------------------------- the screens of the wireframe
        # The "You" tab opens the menu that carries the screens without a tab.
        page.locator("#tabbar button").filter(has_text="You").first.click()
        time.sleep(1.0)
        body = page.inner_text("body")
        check("the You menu lists the wallet and the profile",
              "Wallet" in body and "Profile and settings" in body, body[:80].replace("\n", " "))
        check("the You menu lists the friends and the emergency screen",
              "Friends" in body and "Emergency SOS" in body, body[:80].replace("\n", " "))

        # The profile screen: the numbers, the creator studio and the privacy.
        page.goto(base + "/profile", wait_until="networkidle")
        time.sleep(1.4)
        body = page.inner_text("body")
        check("the profile screen shows the numbers", "Followers" in body and "Following" in body,
              body[:80].replace("\n", " "))
        check("the profile screen shows the creator studio", "Creator studio" in body,
              body[:80].replace("\n", " "))
        check("the profile screen shows the privacy summary",
              "Last seen" in body and "Add to group" in body, body[:80].replace("\n", " "))

        # The groups screen keeps the group profile card of the wireframe.
        page.goto(base + "/groups", wait_until="networkidle")
        time.sleep(1.2)
        body = page.inner_text("body")
        check("the groups screen keeps the group profile card", "Group profile" in body,
              body[:80].replace("\n", " "))

        # ------------------------------------------------------- emergency
        page.goto(base + "/emergency", wait_until="networkidle")
        time.sleep(1.6)
        body = page.inner_text("body")
        check("the emergency screen has the two tabs",
              page.get_by_text("Emergency SOS", exact=True).count() > 0
              and page.get_by_text("Request Support", exact=True).count() > 0,
              body[:80].replace("\n", " "))
        check("the emergency screen shows the SOS button",
              page.locator(".sos-button").count() > 0, body[:80].replace("\n", " "))
        check("the emergency screen explains who is told",
              "Your emergency contacts" in body and "Community coordinators" in body
              and "State coordinators" in body, body[:80].replace("\n", " "))
        check("the raise panel asks what is happening",
              page.locator(".sos-chip").count() >= 2, str(page.locator(".sos-chip").count()))
        check("the raise panel offers the four ways of alerting",
              page.locator(".sos-mode").count() == 4, str(page.locator(".sos-mode").count()))
        check("the raise panel shows how many people are on duty",
              page.locator(".sos-coverage").count() > 0, body[:120].replace("\n", " "))
        check("the raise panel offers the test alert",
              page.locator(".sos-test").count() > 0, body[:120].replace("\n", " "))

        # A single tap must not set off the alarm for everybody.
        page.locator(".sos-button").first.click()
        time.sleep(1.3)
        body = page.inner_text("body")
        check("a single tap does not raise the SOS",
              "Your SOS is running" not in body, body[:120].replace("\n", " "))
        check("the screen asks for a hold of a second",
              "Hold the button for a second" in body, body[:120].replace("\n", " "))

        # The hold raises the alarm.
        page.locator(".sos-button").first.hover()
        time.sleep(0.3)
        page.mouse.down()
        time.sleep(1.5)
        page.mouse.up()
        time.sleep(2.6)
        body = page.inner_text("body")
        check("holding the button raises the SOS", "Your SOS is running" in body, body[:120].replace("\n", " "))
        check("the running SOS shows the ladder",
              "Who has been told" in body and "Friends" in body, body[:120].replace("\n", " "))
        check("the running SOS offers the voice",
              "Your live voice" in body, body[:120].replace("\n", " "))
        check("the running SOS can be undone for a moment",
              "Cancel it" in body, body[:120].replace("\n", " "))
        check("the running SOS shows the responders",
              page.locator(".sos-responders").count() > 0, body[:120].replace("\n", " "))
        check("the running SOS shows the numbers of the area",
              page.locator(".sos-directory").count() > 0, body[:120].replace("\n", " "))
        check("the running SOS can be closed or called a mistake",
              "It is over" in body and "It was a mistake" in body, body[:120].replace("\n", " "))

        # The details can be added while the alarm is running.
        add_details = page.get_by_text("Add details", exact=True)
        if add_details.count():
            add_details.first.click()
            time.sleep(0.8)
            sheet = page.inner_text("body")
            check("the details sheet opens", "What is happening?" in sheet, sheet[:80].replace("\n", " "))
            page.locator(".sheet textarea").first.fill("I am on the third floor and I cannot move my leg.")
            page.locator(".sheet button[type=submit]").first.click()
            time.sleep(1.6)
            body = page.inner_text("body")
            check("the details are saved", "Add details" in body, body[:120].replace("\n", " "))

        # The emergency is cancelled again.
        cancel_sos = page.get_by_text("Cancel the SOS", exact=True)
        if cancel_sos.count():
            cancel_sos.first.click()
            time.sleep(1.8)
            body = page.inner_text("body")
            check("the SOS can be cancelled", "Your SOS is running" not in body, body[:120].replace("\n", " "))

        # --------------------------------------------- the request support
        page.goto(base + "/emergency", wait_until="networkidle")
        time.sleep(1.5)
        support = page.get_by_text("Request Support", exact=True)
        if support.count():
            support.first.click()
            time.sleep(1.5)
        body = page.inner_text("body")
        check("the Request Support tab is shown",
              "Ask for something specific" in body, body[:120].replace("\n", " "))

        # The request of something specific insists on the details.
        request_button = page.get_by_text("Ask for something specific", exact=True)
        if request_button.count():
            request_button.first.click()
            time.sleep(1.0)
            sheet = page.inner_text("body")
            check("the request sheet opens", "Ask for something specific" in sheet, sheet[:80].replace("\n", " "))
            check("the request sheet asks for the items",
                  "What exactly do you need?" in sheet, sheet[:80].replace("\n", " "))
            check("the request sheet asks who may see it",
                  "Who should see this request?" in sheet and "Visibility" in sheet, sheet[:140].replace("\n", " "))
            check("the request sheet asks for a photo or a voice note",
                  "A photo or a voice note" in sheet, sheet[:140].replace("\n", " "))
            page.locator(".sheet button[type=submit]").first.click()
            time.sleep(0.9)
            sheet = page.inner_text("body")
            check("a thin request is refused",
                  "at least 40 characters" in sheet or "Give the request" in sheet, sheet[:120].replace("\n", " "))
            # Close the sheet.
            cancel = page.locator(".sheet button", has_text="Cancel")
            if cancel.count():
                cancel.first.click()
                time.sleep(0.6)

        # --------------------------------------------------------- the chat
        # A second person writes into the chat of the signed-in user, so the
        # list has an unread counter and an unread mention to show.
        def call(token, method, path, payload=None):
            data = json.dumps(payload).encode() if payload is not None else None
            headers = {"Content-Type": "application/json"}
            if token:
                headers["Authorization"] = "Bearer " + token
            request = urllib.request.Request(base + path, data=data, method=method, headers=headers)
            try:
                with urllib.request.urlopen(request, timeout=10) as response:
                    return response.status, json.loads(response.read().decode() or "{}")
            except urllib.error.HTTPError as error:
                return error.code, json.loads(error.read().decode() or "{}")

        stamp = int(time.time())
        alex_email = f"alex{stamp}@example.com"
        status, alex_payload = call(None, "POST", "/api/v1/auth/register", {
            "email": alex_email, "password": "AlexPassw0rd!", "name": "Alex",
            "username": f"alex{stamp}", "terms_accepted": True,
        })
        alex_ok = status in (200, 201)
        alex_id = ((alex_payload.get("data") or {}).get("user") or {}).get("id")
        check("a second account can be made for the chat test", alex_ok, str(status))

        alex_token = None
        if alex_ok:
            body_json = json.dumps({"identifier": alex_email, "password": "AlexPassw0rd!"}).encode()
            request = urllib.request.Request(base + "/api/v1/auth/login", data=body_json,
                                             headers={"Content-Type": "application/json"}, method="POST")
            with urllib.request.urlopen(request, timeout=10) as response:
                alex_token = json.loads(response.read().decode())["data"]["tokens"]["access_token"]

        conversation_id = None
        tester_username = None
        tester_id = None
        if alex_token:
            status, payload = call(alex_token, "POST", "/api/v1/conversations", {"username": email})
            conversation_id = (payload.get("data") or {}).get("id")
            other = (payload.get("data") or {}).get("other_user") or {}
            tester_username = other.get("username")
            tester_id = other.get("id")
            check("the second account opens a chat with the signed-in user",
                  bool(conversation_id), str(conversation_id))
            check("the chat knows who the signed-in user is", bool(tester_username), str(tester_username))

        if conversation_id:
            call(alex_token, "POST", f"/api/v1/conversations/{conversation_id}/messages",
                 {"type": "text", "body": "Hello there, this is the first message."})
            call(alex_token, "POST", f"/api/v1/conversations/{conversation_id}/messages",
                 {"type": "text", "body": f"Hey @{tester_username}, please read this one."})
            call(alex_token, "POST", f"/api/v1/conversations/{conversation_id}/messages",
                 {"type": "text", "body": "*bold* and _italic_ together"})

        page.goto(base + "/chats", wait_until="networkidle")
        time.sleep(1.8)
        page.set_viewport_size({"width": 390, "height": 844})
        time.sleep(0.6)

        badges = page.evaluate("""() => {
            const rows = Array.from(document.querySelectorAll('.convo'));
            const row = rows.find((r) => r.textContent.includes('Alex')) || rows[0];
            if (!row) return null;
            const mention = row.querySelector('.convo__mention');
            const unread = row.querySelector('.convo__unread');
            return {
                mention: mention ? mention.textContent.trim() : null,
                unread: unread ? unread.textContent.trim() : null,
            };
        }""")
        check("the list shows the unread counter", bool(badges and badges["unread"] and badges["unread"] != "0"),
              json.dumps(badges))
        check("the list shows the @ sign for an unread mention",
              bool(badges and badges["mention"] == "@"), json.dumps(badges))

        # Open the conversation.
        page.locator(".convo").first.click()
        time.sleep(2.2)
        bubbles = page.evaluate("""() => {
            const nodes = Array.from(document.querySelectorAll('.msg__text'));
            return nodes.map((n) => ({
                strong: n.querySelectorAll('strong').length,
                em: n.querySelectorAll('em').length,
                text: n.textContent.slice(0, 60),
            }));
        }""")
        check("the messages of the conversation are shown", len(bubbles) >= 3, str(len(bubbles)))
        check("the bold text of a message is rendered as bold",
              any(b["strong"] > 0 for b in bubbles), json.dumps(bubbles))
        check("the italic text of a message is rendered as italic",
              any(b["em"] > 0 for b in bubbles), json.dumps(bubbles))

        after_open = page.evaluate("""() => {
            const row = document.querySelector('.convo');
            if (!row) return null;
            return {
                mention: row.querySelector('.convo__mention') ? row.querySelector('.convo__mention').textContent.trim() : null,
                unread: row.querySelector('.convo__unread') ? row.querySelector('.convo__unread').textContent.trim() : null,
            };
        }""")
        check("the @ sign goes away when the conversation is read",
              bool(after_open and after_open["mention"] is None), json.dumps(after_open))
        check("the unread counter goes to zero when the conversation is read",
              bool(after_open and (after_open["unread"] in (None, "0"))), json.dumps(after_open))

        # The star: the button changes colour and the state survives a reload.
        page.locator(".msg .iconbtn[aria-label='Star this message']").first.click()
        time.sleep(1.4)
        starred = page.evaluate("""() => {
            const button = document.querySelector(".msg .iconbtn--starred");
            if (!button) return null;
            const style = getComputedStyle(button);
            return {label: button.getAttribute('aria-label'), colour: style.color};
        }""")
        warning = page.evaluate("""() => {
            const probe = document.createElement('span');
            probe.style.color = getComputedStyle(document.documentElement).getPropertyValue('--warning').trim();
            document.body.appendChild(probe);
            const value = getComputedStyle(probe).color;
            probe.remove();
            return value;
        }""")
        check("a starred message shows a star of another colour",
              bool(starred and starred["label"] == "Remove the star"
                   and starred["colour"] not in ("rgb(16, 21, 28)", "rgb(91, 102, 116)")),
              json.dumps(starred))
        check("the colour of the star is the colour of a warning",
              bool(starred and warning and starred["colour"] == warning),
              json.dumps({"colour": (starred or {}).get("colour"), "warning": warning}))

        page.reload(wait_until="networkidle")
        time.sleep(2.0)
        page.locator(".convo").first.click()
        time.sleep(2.2)
        starred_again = page.evaluate("""() => {
            const button = document.querySelector(".msg .iconbtn--starred");
            return button ? button.getAttribute('aria-label') : null;
        }""")
        check("the star survives a reload", starred_again == "Remove the star", str(starred_again))

        # The reaction menu: it closes on a choice and opens again from the
        # reaction itself.
        page.locator(".msg .iconbtn[aria-label='React to this message']").first.click()
        time.sleep(1.0)
        check("the reaction menu opens", page.locator(".sheet .emoji-grid button").count() > 0,
              str(page.locator(".sheet .emoji-grid button").count()))
        page.locator(".sheet .emoji-grid button").first.click()
        time.sleep(1.8)
        check("the reaction menu closes when a reaction is chosen",
              page.locator(".sheet .emoji-grid button").count() == 0,
              str(page.locator(".sheet .emoji-grid button").count()))
        check("the chosen reaction appears under the message",
              page.locator(".msg .reaction").count() > 0, str(page.locator(".msg .reaction").count()))
        first_reaction = page.locator(".msg .reaction").first.inner_text()
        page.locator(".msg .reaction").first.click()
        time.sleep(1.0)
        check("the reaction menu opens again from the reaction",
              page.locator(".sheet .emoji-grid button").count() > 0,
              str(page.locator(".sheet .emoji-grid button").count()))
        page.locator(".sheet .emoji-grid button").nth(1).click()
        time.sleep(1.8)
        reactions = page.locator(".msg .reaction").all_inner_texts()
        check("the new reaction replaces the old one",
              len(reactions) == 1 and reactions[0] != first_reaction, json.dumps(reactions))

        # The reply reference sits above the text box.
        page.locator(".msg .iconbtn[aria-label='Reply to this message']").first.click()
        time.sleep(1.0)
        layout = page.evaluate("""() => {
            const reply = document.querySelector('.composer__reply');
            const input = document.querySelector('.composer__input');
            const composer = document.querySelector('.composer');
            if (!reply || !input || !composer) return null;
            const r = reply.getBoundingClientRect();
            const i = input.getBoundingClientRect();
            return {
                replyBottom: r.bottom, inputTop: i.top, inputWidth: Math.round(i.width),
                insideComposer: composer.contains(reply),
            };
        }""")
        check("the reply reference is above the text box",
              bool(layout and layout["replyBottom"] <= layout["inputTop"] + 1), json.dumps(layout))
        check("the reply reference is not inside the text box row",
              bool(layout and layout["insideComposer"] is False), json.dumps(layout))

        # The formatting tools.
        toggle = page.locator(".composer__format-toggle")
        if toggle.count():
            toggle.first.click()
            time.sleep(0.5)
        check("the formatting tools are shown", page.locator(".composer__format .formatbtn").count() >= 7,
              str(page.locator(".composer__format .formatbtn").count()))
        page.evaluate("""() => {
            const input = document.querySelector('.composer__input');
            input.focus();
            input.value = 'make this bold';
            input.setSelectionRange(0, 4);
        }""")
        page.locator(".composer__format .formatbtn[data-format=bold]").first.click()
        time.sleep(0.8)
        value = page.evaluate("() => document.querySelector('.composer__input').value")
        check("the bold tool wraps the selected text", value.startswith("*make*"), value)

        # --- The layout of the chat on a phone --------------------------------
        # The header of the conversation stays at the top of the screen, the
        # typing area at the bottom, and the text box takes the whole width.
        page.set_viewport_size({"width": 390, "height": 844})
        time.sleep(1.0)
        layout = page.evaluate("""() => {
            const box = (sel) => { const n = document.querySelector(sel); if (!n) return null;
                const r = n.getBoundingClientRect();
                return {top: Math.round(r.top), bottom: Math.round(r.bottom),
                        w: Math.round(r.width), h: Math.round(r.height)}; };
            const input = document.querySelector('.composer__input');
            const composer = document.querySelector('.composer');
            const head = document.querySelector('.chathead');
            const cs = composer ? getComputedStyle(composer) : null;
            const inner = composer ? Math.round(composer.getBoundingClientRect().width
                - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight)) : 0;
            return {
                win: {w: window.innerWidth, h: window.innerHeight},
                docScroll: document.documentElement.scrollHeight,
                head: box('.chathead'), composer: box('.composer'),
                msgs: box('.msgs'), input: box('.composer__input'),
                headPos: head ? getComputedStyle(head).position : null,
                composerPos: composer ? getComputedStyle(composer).position : null,
                inputOfScreen: input ? Math.round(input.getBoundingClientRect().width / window.innerWidth * 100) : 0,
                inputOfComposer: inner ? Math.round(input.getBoundingClientRect().width / inner * 100) : 0,
            };
        }""")
        check("the page of the chat does not scroll",
              layout["docScroll"] <= layout["win"]["h"] + 1, json.dumps(layout))
        check("the header of the chat stays at the top of the screen",
              bool(layout["head"]) and layout["head"]["top"] <= 1, json.dumps(layout))
        check("the typing area stays at the bottom of the screen",
              bool(layout["composer"]) and layout["composer"]["bottom"] >= layout["win"]["h"] - 80,
              json.dumps(layout))
        check("the messages sit between the header and the typing area",
              bool(layout["msgs"]) and bool(layout["head"]) and bool(layout["composer"])
              and layout["msgs"]["top"] >= layout["head"]["bottom"] - 1
              and layout["msgs"]["bottom"] <= layout["composer"]["top"] + 1,
              json.dumps(layout))
        check("the text box takes 95% of the width of the screen",
              layout["inputOfScreen"] >= 90, json.dumps(layout))
        check("the text box takes the whole width of the typing area",
              layout["inputOfComposer"] >= 98, json.dumps(layout))
        check("the header of the chat is fixed to the top",
              layout["headPos"] == "sticky", json.dumps(layout))
        check("the typing area is fixed to the bottom",
              layout["composerPos"] == "sticky", json.dumps(layout))

        # --------------------------------------------------------- the feed
        page.goto(base + "/feed", wait_until="networkidle")
        time.sleep(1.8)
        page.get_by_text("New post", exact=True).first.click()
        time.sleep(1.0)
        page.locator(".sheet textarea").first.fill("A post from the browser test")
        time.sleep(0.3)
        page.locator(".sheet button", has_text="Post").first.click()
        time.sleep(2.4)
        body = page.inner_text("body")
        check("the new post shows in the feed", "A post from the browser test" in body,
              body[:90].replace("\n", " "))
        check("a free post shows no lock", "Locked post" not in body, body[:90].replace("\n", " "))
        check("a free post shows no unlock button", "Unlock" not in body, body[:90].replace("\n", " "))

        # The share sheet: the kind first, the list of the groups and the
        # friends after it.
        page.locator(".post button[aria-label='Share']").first.click()
        time.sleep(1.6)
        sheet = page.inner_text("body")
        check("the share sheet offers the kinds of the share",
              "A group" in sheet and "A friend" in sheet and "My profile" in sheet and "A status" in sheet,
              sheet[:90].replace("\n", " "))
        check("the share sheet can share outside the app",
              "Share outside the app" in sheet, sheet[:90].replace("\n", " "))

        # The own profile: the post is shared and links back to the source.
        page.locator(".sheet button", has_text="Share to my profile").first.click()
        time.sleep(2.4)
        body = page.inner_text("body")
        check("the shared post shows the card of the source", "Shared post" in body,
              body[:90].replace("\n", " "))
        check("the shared post links back to the original", "View the original" in body,
              body[:90].replace("\n", " "))

        # ============================== the third wave =========================
        # The profile of a person shows what that person made, a mistake can
        # be corrected, "Message" opens the conversation and the desktop is
        # no longer a stretched phone.

        # The token of the signed-in tester, so the test can prepare the
        # data of the other account.
        tester_token = None
        status, payload = call(None, "POST", "/api/v1/auth/login",
                               {"identifier": email, "password": "Str0ngPassw0rd!"})
        if status == 200:
            tester_token = ((payload.get("data") or {}).get("tokens") or {}).get("access_token")

        alex_id = None
        if alex_token:
            status, payload = call(alex_token, "GET", "/api/v1/auth/me")
            alex_id = ((payload.get("data") or {}).get("user") or {}).get("id")

        # The other account publishes a status, a group and a post with a
        # picture, so the profile has something to show.
        if alex_token:
            status, _ = call(alex_token, "POST", "/api/v1/statuses", {
                "type": "text", "body": "A status of the other account",
                "privacy_mode": "everyone",
            })
            check("the other account can publish a status", status in (200, 201), str(status))

            status, _ = call(alex_token, "POST", "/api/v1/groups",
                             {"title": "A group of the other account"})
            check("the other account can create a group", status in (200, 201), str(status))

            media_id = upload_picture(alex_token)
            check("a picture can be uploaded for the profile", bool(media_id), str(media_id))
            if media_id:
                status, _ = call(alex_token, "POST", "/api/v1/posts", {
                    "body": "A post with a picture of the other account",
                    "visibility": "public", "media_ids": [media_id],
                })
                check("the other account can publish a post with a picture",
                      status in (200, 201), str(status))

            # The two people are friends, so the tester sees the profile.
            if alex_id and tester_token:
                call(alex_token, "POST", "/api/v1/friends/requests", {"user_id": tester_id})
                status, _ = call(tester_token, "POST",
                                 "/api/v1/friends/requests/%s/accept" % alex_id, {})
                check("the friend request can be accepted", status in (200, 201), str(status))

        # ------------------------------------------------ the profile of a person
        page.goto(base + "/friends", wait_until="networkidle")
        time.sleep(1.8)
        body = page.inner_text("body")
        check("the friend is in the friends list", "Alex" in body, body[:90].replace("\n", " "))

        # "Message" opens the conversation with that person.
        before_url = page.url
        page.locator(".list__item button[aria-label^='Message']").first.click()
        time.sleep(2.4)
        toasts = page.evaluate("() => Array.from(document.querySelectorAll('.toast')).map((t) => (t.textContent || '').trim())")
        check("Message in the friends list opens the conversation",
              "/chats/" in page.url and page.url != before_url,
              page.url + " " + json.dumps(toasts))
        check("the conversation of the friend is open",
              "/chats/" in page.url and page.locator(".chats__pane").count() > 0, page.url)

        # The profile of the friend.
        page.goto(base + "/friends", wait_until="networkidle")
        time.sleep(1.6)
        page.locator(".list__item button[aria-label^='The profile of']").first.click()
        time.sleep(2.2)
        body = page.inner_text("body")
        check("the profile of the friend opens", "Alex" in body, body[:90].replace("\n", " "))

        # The Status tab of the profile.
        page.locator(".sheet .tabs__btn", has_text="Status").first.click()
        time.sleep(2.2)
        body = page.inner_text("body")
        check("the Status tab of the profile shows the statuses",
              "A status of the other account" in body, body[:90].replace("\n", " "))

        # Clicking the status opens the same viewer as on the Status page.
        page.locator(".sheet .status-card--button").first.click()
        time.sleep(1.8)
        viewer = page.evaluate("""() => {
            const overlay = document.querySelector('.story-viewer');
            if (!overlay) return null;
            return {shown: overlay.style.display !== 'none',
                    text: (overlay.innerText || '').slice(0, 60)};
        }""")
        check("a status of the profile opens in the viewer",
              bool(viewer and viewer["shown"]), json.dumps(viewer))
        close_button = page.locator(".story-viewer .story-close")
        if close_button.count() > 0:
            close_button.first.click()
        else:
            page.keyboard.press("Escape")
        time.sleep(0.8)
        still_open = page.evaluate("""() => {
            const overlay = document.querySelector('.story-viewer');
            return overlay ? overlay.style.display !== 'none' : false;
        }""")
        check("the viewer of a status can be closed", still_open is False, str(still_open))

        # The Media tab of the profile.
        page.locator(".sheet .tabs__btn", has_text="Media").first.click()
        time.sleep(2.2)
        media = page.evaluate("""() => ({
            tiles: document.querySelectorAll('.sheet .media-grid__tile').length,
            titles: Array.from(document.querySelectorAll('.sheet .rail-card__title, .sheet .strong'))
                .map((n) => (n.textContent || '').trim()),
        })""")
        check("the Media tab of the profile shows the pictures",
              media["tiles"] >= 1, json.dumps(media))
        check("the media is sorted into the kinds",
              any(t in ("Images", "Videos", "Podcasts") for t in media["titles"]),
              json.dumps(media["titles"]))

        # The Groups tab of the profile.
        page.locator(".sheet .tabs__btn", has_text="Groups").first.click()
        time.sleep(2.2)
        body = page.inner_text("body")
        check("the Groups tab of the profile shows the groups",
              "A group of the other account" in body, body[:90].replace("\n", " "))

        # --- Joining a group from the profile of a person --------------------
        group_rows = page.locator(".sheet .list__item--button")
        check("the group of the profile is a button that can be pressed",
              group_rows.count() >= 1, str(group_rows.count()))
        body = page.inner_text("body")
        check("the group says that it can be joined",
              "tap to join" in body.lower(), body[:160].replace("\n", " "))

        group_rows.first.click()
        time.sleep(2.8)
        body = page.inner_text("body")
        check("the group is joined from the profile of the person",
              "you are in it" in body.lower(), body[:160].replace("\n", " "))

        # --- A group that costs coins ---------------------------------------
        status, _ = call(alex_token, "POST", "/api/v1/groups", {
            "title": "A paid group of the other account",
            "privacy": "public",
            "join_price_coins": 50,
        })
        check("the other account can create a group that costs coins",
              status in (200, 201), str(status))

        # The profile is opened again, so that the new group is on it.
        page.goto(base + "/friends", wait_until="networkidle")
        time.sleep(1.6)
        page.locator(".list__item button[aria-label^='The profile of']").first.click()
        time.sleep(2.2)
        page.locator(".sheet .tabs__btn", has_text="Groups").first.click()
        time.sleep(2.4)
        body = page.inner_text("body")
        check("the paid group is on the profile of the person",
              "A paid group of the other account" in body, body[:160].replace("\n", " "))
        check("the paid group says what it costs",
              "50 coins" in body, body[:160].replace("\n", " "))

        # Pressing it asks first, because coins are at stake.
        paid_row = page.locator(".sheet .list__item--button", has_text="A paid group of the other account")
        paid_dialog = ""
        if paid_row.count():
            paid_row.first.click()
            time.sleep(1.4)
            paid_dialog = page.inner_text(".modal") if page.locator(".modal").count() else ""
        check("the paid group asks before the coins are taken",
              "50 coins" in paid_dialog, paid_dialog[:160].replace("\n", " "))

        # The wallet of the reader is empty, so the join fails.
        if page.locator(".modal").count():
            confirm = page.locator(".modal__actions .btn--primary")
            if confirm.count():
                confirm.first.click()
            time.sleep(2.6)
        body = page.inner_text("body")
        toasts = page.evaluate("() => Array.from(document.querySelectorAll('.toast')).map((t) => (t.textContent || '').trim())")
        check("the join of the paid group fails when the wallet is too light",
              any("enough coins" in t.lower() for t in toasts), json.dumps(toasts) + " " + body[:120])
        body = page.inner_text("body")
        check("the paid group is still not joined",
              "you are in it" not in body.lower().split("a paid group of the other account")[-1][:120],
              body[:160].replace("\n", " "))

        # ------------------------------------------------------- the edit notice
        page.goto(base + "/feed", wait_until="networkidle")
        time.sleep(1.8)
        # The post of the tester is the one that was written above.
        edit_button = page.locator(".post button[aria-label='Edit the post']")
        check("the own post carries an edit button", edit_button.count() > 0,
              str(edit_button.count()))
        if edit_button.count() > 0:
            edit_button.first.click()
            time.sleep(1.4)
            sheet = page.inner_text("body")
            check("the editor of a post offers the text", "The post" in sheet,
                  sheet[:90].replace("\n", " "))
            check("the editor of a post offers the audience", "Who can see it" in sheet,
                  sheet[:90].replace("\n", " "))
            page.locator(".sheet textarea").first.fill("A post from the browser test, corrected")
            page.locator(".sheet button", has_text="Save").first.click()
            time.sleep(2.4)
            body = page.inner_text("body")
            check("the corrected post shows the new text",
                  "A post from the browser test, corrected" in body, body[:90].replace("\n", " "))
            check("the corrected post carries the notice of the edit",
                  "Edited" in body, body[:90].replace("\n", " "))

        # ------------------------------------------------------------- the icons
        icons = page.evaluate("""() => {
            const row = document.querySelector('.post__actions');
            if (!row) return null;
            return {
                buttons: row.querySelectorAll('button').length,
                svg: row.querySelectorAll('svg').length,
                names: Array.from(row.querySelectorAll('button'))
                    .map((b) => b.getAttribute('aria-label')).filter(Boolean),
            };
        }""")
        check("the action row of a post is made of icons",
              bool(icons and icons["svg"] >= 3), json.dumps(icons))
        check("every icon button of a post keeps its name",
              bool(icons and len(icons["names"]) == icons["buttons"]), json.dumps(icons))

        # ----------------------------------------------------------- the desktop
        page.set_viewport_size({"width": 1440, "height": 900})
        page.goto(base + "/feed", wait_until="networkidle")
        time.sleep(2.2)
        desk = page.evaluate("""() => {
            const rail = document.querySelector('.desk__rail');
            const main = document.querySelector('.desk__main');
            if (!rail || !main) return null;
            const railStyle = getComputedStyle(rail);
            const railBox = rail.getBoundingClientRect();
            const mainBox = main.getBoundingClientRect();
            return {
                railShown: railStyle.display !== 'none',
                beside: railBox.left >= mainBox.right - 2,
                railWidth: Math.round(railBox.width),
                mainWidth: Math.round(mainBox.width),
            };
        }""")
        check("the desktop shows a second column beside the feed",
              bool(desk and desk["railShown"] and desk["beside"]), json.dumps(desk))
        check("the reading column keeps its width on the desktop",
              bool(desk and desk["mainWidth"] <= 800), json.dumps(desk))
        body = page.inner_text("body")
        # The titles of the second column are written in capitals.
        check("the second column carries the groups and the friends",
              "your groups" in body.lower() or "your friends" in body.lower(),
              body[:90].replace("\n", " "))

        # The phone layout is untouched.
        page.set_viewport_size({"width": 390, "height": 844})
        page.goto(base + "/feed", wait_until="networkidle")
        time.sleep(2.0)
        phone = page.evaluate("""() => {
            const rail = document.querySelector('.desk__rail');
            return {
                railShown: rail ? getComputedStyle(rail).display !== 'none' : false,
                tabbar: document.querySelector('#tabbar') ? getComputedStyle(document.querySelector('#tabbar')).display !== 'none' : false,
            };
        }""")
        check("the phone layout has no second column", phone["railShown"] is False, json.dumps(phone))
        check("the phone layout keeps the tab bar", phone["tabbar"] is True, json.dumps(phone))

        # ------------------------------------------------- the friend requests
        # A third account asks for a friend, so the request is still waiting
        # for an answer (the second account is a friend of the tester by now).
        robin_email = f"robin{int(time.time())}@example.com"
        robin_status, robin_payload = call(None, "POST", "/api/v1/auth/register", {
            "email": robin_email, "password": "RobinPassw0rd!", "name": "Robin",
            "username": f"robin{int(time.time())}", "terms_accepted": True,
        })
        robin_token = None
        if robin_status in (200, 201):
            body_json = json.dumps({"identifier": robin_email, "password": "RobinPassw0rd!"}).encode()
            request = urllib.request.Request(base + "/api/v1/auth/login", data=body_json,
                                             headers={"Content-Type": "application/json"}, method="POST")
            with urllib.request.urlopen(request, timeout=10) as response:
                robin_token = json.loads(response.read().decode())["data"]["tokens"]["access_token"]

        if robin_token and tester_id:
            call(robin_token, "POST", "/api/v1/friends/requests", {"user_id": tester_id})
            page.goto(base + "/menu", wait_until="networkidle")
            time.sleep(2.0)
            badge = page.evaluate("""() => {
                const row = Array.from(document.querySelectorAll('.list__item'))
                    .find((r) => (r.textContent || '').includes('Friends'));
                const mark = row ? row.querySelector('.menu__badge') : null;
                return mark ? mark.textContent.trim() : null;
            }""")
            check("the waiting friend requests are counted in the menu", badge == "1", str(badge))

            page.goto(base + "/friends", wait_until="networkidle")
            time.sleep(2.0)
            body = page.inner_text("body")
            check("the friends screen counts the waiting requests", "Requests (1)" in body,
                  body[:90].replace("\n", " "))

        # ------------------------------------------------------- the status
        page.goto(base + "/status", wait_until="networkidle")
        time.sleep(1.6)
        page.get_by_text("Add status", exact=True).first.click()
        time.sleep(1.0)
        sheet = page.inner_text("body")
        check("the composer of a status offers the kinds",
              "Text" in sheet and "Photo" in sheet and "Video" in sheet, sheet[:90].replace("\n", " "))
        check("the composer of a status counts the characters",
              "/ 700 characters" in sheet, sheet[:90].replace("\n", " "))
        check("the composer of a status offers the background",
              "Background" in sheet, sheet[:90].replace("\n", " "))

        # A long text: the status has to be cut and opened with "Show more".
        long_text = ("This is a long status that is written to be much longer than the screen "
                     "can show at once, so the viewer has to cut it and offer a way to open "
                     "the rest of it. ") * 4
        page.locator(".sheet textarea").first.fill(long_text)
        time.sleep(0.4)
        page.locator(".sheet button", has_text="Post status").first.click()
        time.sleep(2.0)

        # A short text: it is written big.
        page.get_by_text("Add status", exact=True).first.click()
        time.sleep(1.0)
        page.locator(".sheet textarea").first.fill("Short and sweet")
        time.sleep(0.3)
        page.locator(".sheet button", has_text="Post status").first.click()
        time.sleep(2.0)

        body = page.inner_text("body")
        check("the status shows in the list", "Short and sweet" in body, body[:90].replace("\n", " "))

        def open_status_card(needle):
            """Open the status card whose text starts with the needle."""
            cards = page.locator(".status-card")
            for index in range(cards.count()):
                card = cards.nth(index)
                try:
                    if needle in (card.inner_text() or ""):
                        card.click()
                        return True
                except Exception:
                    continue
            return False

        # Open the status: the viewer takes the whole screen.
        check("the short status can be opened", open_status_card("Short and sweet"))
        time.sleep(1.8)
        viewer = page.evaluate("""() => {
            const overlay = document.querySelector('.story-viewer');
            if (!overlay) return null;
            const style = getComputedStyle(overlay);
            const body = overlay.querySelector('.story-text__body');
            return {
                shown: overlay.style.display !== 'none',
                position: style.position,
                background: style.backgroundColor,
                size: body ? parseFloat(getComputedStyle(body).fontSize) : null,
                more: !!overlay.querySelector('.story-more'),
            };
        }""")
        check("the status opens full screen",
              bool(viewer and viewer["shown"] and viewer["position"] == "fixed"),
              json.dumps(viewer))
        check("the text of a short status is written big",
              bool(viewer and viewer["size"] and viewer["size"] >= 24), json.dumps(viewer))

        # The long status has to be cut and opened with "Show more".
        page.locator(".story-viewer button[aria-label=Close]").first.click()
        time.sleep(0.8)
        check("the long status can be opened", open_status_card("This is a long status"))
        time.sleep(1.8)
        long_viewer = page.evaluate("""() => {
            const overlay = document.querySelector('.story-viewer');
            const body = overlay.querySelector('.story-text__body');
            return {
                size: body ? parseFloat(getComputedStyle(body).fontSize) : null,
                more: !!overlay.querySelector('.story-more'),
                clamped: body ? body.classList.contains('is-clamped') : null,
            };
        }""")
        check("a long status is cut and can be opened",
              bool(long_viewer and long_viewer["more"] is True), json.dumps(long_viewer))
        check("a long status is written smaller than a short one",
              bool(long_viewer and viewer and long_viewer["size"] and viewer["size"]
                   and long_viewer["size"] < viewer["size"]), json.dumps(long_viewer))

        # The picture of a status is shown with the whole screen and can be
        # zoomed with two fingers.
        png = "/tmp/nexatest_status.png"
        if not os.path.exists(png):
            with open(png, "wb") as handle:
                handle.write(base64.b64decode(
                    "iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAYAAADED76LAAAAEklEQVR42mNQzd3wFR9mGBkKAMXg"
                    "jcHAh2PRAAAAAElFTkSuQmCC"))
        page.locator(".story-viewer button[aria-label=Close]").first.click()
        time.sleep(0.8)
        page.get_by_text("Add status", exact=True).first.click()
        time.sleep(1.0)
        page.locator(".sheet button", has_text="Photo").first.click()
        time.sleep(0.5)
        try:
            with page.expect_file_chooser(timeout=8000) as chooser_info:
                page.locator(".sheet button", has_text="Choose a picture").first.click()
            chooser_info.value.set_files(png)
            time.sleep(2.5)
        except Exception as error:
            check("a picture can be chosen for a status", False, type(error).__name__)
        ready = page.locator(".sheet").inner_text() if page.locator(".sheet").count() else ""
        check("the picture of a status can be uploaded", "ready" in ready.lower(), ready[:80].replace("\n", " "))
        page.locator(".sheet button", has_text="Post status").first.click()
        time.sleep(2.5)

        picture = page.evaluate("""() => {
            const overlay = document.querySelector('.story-viewer');
            const image = document.querySelector('.status-card__media img');
            return {
                image: !!image,
                viewerHasPicture: !!(overlay && overlay.querySelector('.story-image')),
                touchAction: overlay ? getComputedStyle(overlay).touchAction : null,
            };
        }""")
        check("the picture of a status is shown in the list", bool(picture and picture["image"]),
              json.dumps(picture))
        check("the picture of a status can be zoomed with two fingers",
              bool(picture and picture["touchAction"] == "none"), json.dumps(picture))

        # ------------------------------------------------ the three new modules
        # The business module is on by default; the advertising and the
        # governance are switched off until an administrator turns them on.
        page.goto(base + "/business", wait_until="networkidle")
        time.sleep(1.4)
        body = page.inner_text("body")
        check("the business screen renders",
              "business profile" in body.lower(), body[:90].replace("\n", " "))

        page.goto(base + "/ads", wait_until="networkidle")
        time.sleep(1.2)
        body = page.inner_text("body")
        check("the advertising screen explains that it is switched off",
              "switched off" in body.lower(), body[:90].replace("\n", " "))

        page.goto(base + "/governance", wait_until="networkidle")
        time.sleep(1.2)
        body = page.inner_text("body")
        check("the governance screen explains that it is switched off",
              "switched off" in body.lower(), body[:90].replace("\n", " "))

        status, _ = admin_api("POST", "/api/v1/admin/flags/ads.enabled", {"mode": "on"})
        check("the administrator can switch the advertising on", status == 200, str(status))
        status, _ = admin_api("POST", "/api/v1/admin/flags/governance.enabled", {"mode": "on"})
        check("the administrator can switch the governance on", status == 200, str(status))

        page.goto(base + "/ads", wait_until="networkidle")
        time.sleep(1.4)
        body = page.inner_text("body")
        check("the advertising screen shows the placements",
              "Buy a placement" in body or "Your campaigns" in body, body[:90].replace("\n", " "))

        page.goto(base + "/governance", wait_until="networkidle")
        time.sleep(1.4)
        body = page.inner_text("body")
        check("the governance screen shows the elections",
              "Elections" in body or "election" in body.lower(), body[:90].replace("\n", " "))
        check("the governance screen says it is not a government election",
              "no legal status" in body.lower(), body[:120].replace("\n", " "))

        # The sign-in card must not be an unstyled box. The session has to
        # go, otherwise the login page sends the user to the chats.
        page.evaluate("() => { try { localStorage.clear(); } catch (e) {} }")
        page.goto(base + "/login", wait_until="networkidle")
        time.sleep(0.8)
        styled = page.evaluate("""() => {
            const card = document.querySelector('.auth__card');
            if (!card) return null;
            const style = getComputedStyle(card);
            return {background: style.backgroundColor, border: style.borderTopWidth, radius: style.borderRadius};
        }""")
        check("the sign-in card is styled",
              bool(styled) and styled["border"] != "0px" and styled["radius"] != "0px",
              json.dumps(styled))

        # ---------------------------------------------------------- desktop
        page.set_viewport_size({"width": 1280, "height": 860})
        time.sleep(0.8)
        body = page.inner_text("body")
        check("the desktop layout renders", len(body) > 100)

        # ------------------------------------------------- the paid post
        # Only a verified member sees the paid switch, so the account of
        # the tester is verified first and then signed in again.
        if tester_token:
            status, _ = call(tester_token, "POST", "/api/v1/verification/submit",
                             {"nin": "12345678999", "full_name": "UI Tester"})
            check("the account of the tester can be verified", status in (200, 201), str(status))

            sign_in_as(page, email, "Str0ngPassw0rd!")
            page.goto(base + "/feed", wait_until="networkidle")
            time.sleep(2.0)
            page.get_by_text("New post", exact=True).first.click()
            time.sleep(1.2)
            paid_switch = page.locator(".sheet .switch__input")
            check("a verified member sees the paid switch", paid_switch.count() > 0,
                  str(paid_switch.count()))

            # The switch covers its own track and nothing else: an invisible
            # box over the whole sheet would swallow every click on it.
            cover = page.evaluate("""() => {
                const inp = document.querySelector('.sheet .switch__input');
                const sw = document.querySelector('.sheet .switch');
                if (!inp || !sw) return null;
                const box = inp.getBoundingClientRect();
                return {inside: inp.parentElement === sw,
                        w: Math.round(box.width), h: Math.round(box.height)};
            }""")
            check("the paid switch stays on its own track",
                  cover is not None and cover["inside"] is True
                  and cover["w"] < 200 and cover["h"] < 200,
                  json.dumps(cover))

            if paid_switch.count() > 0:
                # The price and the kind of access only show up when the
                # switch is on.
                price_hidden = page.evaluate("""() => {
                    const input = document.querySelector('.sheet input[name=price]');
                    if (!input) return null;
                    return input.closest('.field').hidden === true;
                }""")
                check("the price of a paid post is hidden while the switch is off",
                      price_hidden is True, str(price_hidden))

                paid_switch.first.check()
                time.sleep(0.6)
                price_hidden = page.evaluate("""() => {
                    const input = document.querySelector('.sheet input[name=price]');
                    if (!input) return null;
                    return input.closest('.field').hidden === true;
                }""")
                check("the price of a paid post shows up when the switch is on",
                      price_hidden is False, str(price_hidden))

                page.locator(".sheet textarea").first.fill("A paid post from the browser test")
                page.locator(".sheet input[name=price]").fill("7")
                page.locator(".sheet select[name=access_mode]").select_option("timed")
                page.locator(".sheet input[name=duration_hours]").fill("48")
                time.sleep(0.4)
                page.locator(".sheet button", has_text="Post").first.click()
                time.sleep(2.6)
                body = page.inner_text("body")
                # The author reads the post as it is, with the mark that it is
                # paid: the author never sees the lock of their own post.
                check("a paid post is marked as a paid post for its author",
                      "Paid post" in body and "Locked post" not in body,
                      body[:90].replace("\n", " "))

                # Another account reads the same post and finds the lock and
                # the price, because it has not bought it.
                if alex_email:
                    sign_in_as(page, alex_email, "AlexPassw0rd!")
                    page.goto(base + "/feed", wait_until="networkidle")
                    time.sleep(2.4)
                    body = page.inner_text("body")
                    check("another account sees the lock of a paid post",
                          "Locked post" in body, body[:90].replace("\n", " "))
                    check("another account sees the price of a paid post",
                          "7 coins" in body, body[:90].replace("\n", " "))
                    check("another account can buy the paid post",
                          page.locator(".post button", has_text="Unlock").count() > 0,
                          str(page.locator(".post button", has_text="Unlock").count()))

                # Back to the author: the editor of the post carries the same
                # billing.
                sign_in_as(page, email, "Str0ngPassw0rd!")
                page.goto(base + "/feed", wait_until="networkidle")
                time.sleep(2.4)
                edit = page.locator(".post button[aria-label='Edit the post']")
                if edit.count() > 0:
                    edit.first.click()
                    time.sleep(1.4)
                    billing = page.evaluate("""() => {
                        const price = document.querySelector('.sheet input[name=price]');
                        const mode = document.querySelector('.sheet select[name=access_mode]');
                        const hours = document.querySelector('.sheet input[name=duration_hours]');
                        const sw = document.querySelector('.sheet .switch__input');
                        return {
                            price: price ? price.value : null,
                            mode: mode ? mode.value : null,
                            hours: hours ? hours.value : null,
                            on: sw ? sw.checked : null,
                        };
                    }""")
                    check("the editor of a post carries the billing of the post",
                          billing["on"] is True and billing["price"] == "7"
                          and billing["mode"] == "timed" and billing["hours"] == "48",
                          json.dumps(billing))

                    # The price is taken away: the post is free again.
                    page.locator(".sheet input[name=price]").fill("0")
                    page.locator(".sheet button", has_text="Save").first.click()
                    time.sleep(2.6)
                    body = page.inner_text("body")
                    check("a post without a price is free again",
                          "Locked post" not in body and "Paid post" not in body,
                          body[:90].replace("\n", " "))

        # ------------------------------------------------- the call, the wallet, the books
        # The screens of the fourth wave: the call history, the menu of a
        # conversation, the payment methods and the books of the platform.

        # --- The call history --------------------------------------------------
        page.goto(base + "/calls", wait_until="networkidle")
        time.sleep(2.0)
        body = page.inner_text("body")
        check("the call history has a screen of its own",
              "Call history" in body, body[:90].replace("\n", " "))
        check("the call history starts empty for a new account",
              "No calls yet" in body, body[:90].replace("\n", " "))

        page.goto(base + "/chats", wait_until="networkidle")
        time.sleep(1.6)
        check("the chats header carries the phone of the call history",
              page.locator("button[aria-label='Call history']").count() > 0,
              str(page.locator("button[aria-label='Call history']").count()))

        # --- The call itself ---------------------------------------------------
        # Two tabs of the browser make a real call: the other side has to be
        # heard, the overlay has to go away when the call is there, and the
        # picture must not be cut off.
        tester_token = page.evaluate("""() => {
            try { return JSON.parse(localStorage.getItem('jiso.session.tokens') || '{}').access_token || ''; }
            catch (e) { return ''; }
        }""")
        room_code = ""
        status = 0
        if tester_token and alex_id:
            status, room_payload = call(tester_token, "POST", "/api/v1/rooms",
                                        {"callee_id": alex_id, "kind": "video"})
            room_code = (room_payload.get("data") or {}).get("room_code") or ""
        check("a call room can be made for the browser test", bool(room_code), str(status))

        callee_context = browser.new_context(viewport={"width": 390, "height": 844})
        callee_page = callee_context.new_page()
        if room_code:
            sign_in_as(callee_page, alex_email, "AlexPassw0rd!")
            callee_page.goto(base + f"/call/{room_code}?role=callee", wait_until="networkidle")
            time.sleep(2.4)
            page.goto(base + f"/call/{room_code}?role=caller", wait_until="networkidle")
            time.sleep(2.4)

            call_state = {}
            for _ in range(20):
                time.sleep(2.0)
                call_state = page.evaluate("""() => {
                    const overlay = document.querySelector('.call__overlay');
                    const audio = document.querySelector('.call__audio');
                    const video = document.querySelector('.call__video:not(.call__video--local)');
                    const local = document.querySelector('.call__video--local');
                    return {
                        overlayHidden: overlay ? overlay.classList.contains('hidden') : null,
                        overlayShown: overlay ? getComputedStyle(overlay).display !== 'none' : null,
                        audioTracks: audio && audio.srcObject ? audio.srcObject.getAudioTracks().length : 0,
                        audioPlaying: audio ? !audio.paused : null,
                        videoMuted: video ? video.muted : null,
                        videoTracks: video && video.srcObject ? video.srcObject.getTracks().length : 0,
                        localTracks: local && local.srcObject ? local.srcObject.getTracks().length : 0,
                    };
                }""")
                if call_state.get("overlayHidden") and call_state.get("audioTracks"):
                    break

            check("the two sides of the call are really connected",
                  call_state.get("audioTracks", 0) >= 1 and call_state.get("videoTracks", 0) >= 1,
                  json.dumps(call_state))
            check("the voice of the other side reaches its own audio element",
                  call_state.get("audioTracks", 0) >= 1 and call_state.get("audioPlaying") is True,
                  json.dumps(call_state))
            check("the picture element stays silent, so the sound is not doubled",
                  call_state.get("videoMuted") is True, json.dumps(call_state))
            check("the sound of the call is not held back by the browser",
                  call_state.get("audioPlaying") is True
                  and call_state.get("videoMuted") is True,
                  json.dumps(call_state))
            check("the overlay of the call goes away when the call is connected",
                  call_state.get("overlayHidden") is True, json.dumps(call_state))

        # --- The controls of the call -------------------------------------------
        controls = page.evaluate("""() => {
            const buttons = Array.from(document.querySelectorAll('.call__controls button.call__button'));
            const rect = (n) => { const r = n.getBoundingClientRect();
                return {w: Math.round(r.width), h: Math.round(r.height)}; };
            const video = document.querySelector('.call__video:not(.call__video--local)');
            const cs = video ? getComputedStyle(video) : null;
            return {
                count: buttons.length,
                sizes: buttons.map(rect),
                labels: buttons.map((n) => n.getAttribute('aria-label')),
                speaker: document.querySelectorAll("button[aria-label='Choose the speaker']").length,
                fit: cs ? cs.objectFit : null,
                maxWidth: cs ? cs.maxWidth : null,
            };
        }""")
        check("the call has a mute, a camera and a sharing button",
              controls["count"] >= 3, json.dumps(controls))
        toggles = [s for s, label in zip(controls["sizes"], controls["labels"]) if label != "End the call"]
        check("the buttons of the call are small",
              bool(toggles) and all(s["w"] <= 44 and s["h"] <= 44 for s in toggles),
              json.dumps(controls))
        check("the call has a button that chooses the speaker",
              controls["speaker"] == 1, json.dumps(controls))
        check("the picture of the call is never cut off",
              controls["fit"] == "contain" and controls["maxWidth"] not in (None, "none"),
              json.dumps(controls))

        # The colour of the mute button says that the microphone is off.
        mute = page.locator(".call__controls button[aria-label='Mute']")
        muted_look = None
        if mute.count():
            mute.first.click()
            time.sleep(0.8)
            muted_look = page.evaluate("""() => {
                const b = document.querySelector(".call__controls button[aria-label='Unmute']");
                if (!b) return null;
                return {off: b.classList.contains('call__button--off'),
                        colour: getComputedStyle(b).backgroundColor};
            }""")
        check("the mute button turns red when the microphone is off",
              bool(muted_look and muted_look["off"]), json.dumps(muted_look))

        # The speaker of the call can be chosen.
        speaker_button = page.locator("button[aria-label='Choose the speaker']")
        speaker_sheet = ""
        if speaker_button.count():
            speaker_button.first.click()
            time.sleep(1.6)
            if page.locator(".sheet").count():
                speaker_sheet = page.locator(".sheet").first.inner_text()
        check("the speaker of the call can be chosen",
              "Choose the speaker" in speaker_sheet, speaker_sheet[:140].replace("\n", " "))
        if page.locator(".sheet").count():
            page.locator(".sheet__cancel").first.click()
            time.sleep(0.6)
        callee_context.close()

        # The call is over: the room is closed and the app is back on the
        # chat list, so that the rest of the suite starts from a clean page.
        if room_code and tester_token:
            call(tester_token, "POST", f"/api/v1/rooms/{room_code}/end", {"reason": "hangup"})
        page.goto(base + "/chats", wait_until="networkidle")
        time.sleep(2.0)

        # --- The menu of a conversation -----------------------------------------
        menu_opened = False
        menu_sheet = ""
        menu_look = {}
        rows = page.locator(".convo")
        if rows.count() == 0:
            try:
                page.wait_for_selector(".convo", timeout=10000)
            except Exception:
                pass
        if rows.count() > 0:
            rows.first.click()
            time.sleep(1.6)
            more = page.locator("button[aria-label='More actions']")
            if more.count() > 0:
                more.first.click()
                time.sleep(1.4)
                if page.locator(".sheet").count() > 0:
                    menu_opened = True
                    menu_sheet = page.locator(".sheet").first.inner_text()
                    menu_look = page.evaluate("""() => {
                        const sheet = document.querySelector('.sheet');
                        if (!sheet) return {};
                        return {
                            groups: sheet.querySelectorAll('.sheet__group').length,
                            titles: Array.from(sheet.querySelectorAll('.sheet__group-title')).map((n) => n.textContent.trim()),
                            badges: sheet.querySelectorAll('.menu-item__badge').length,
                            hints: sheet.querySelectorAll('.menu-item__hint').length,
                            cancel: sheet.querySelectorAll('.sheet__cancel').length,
                            close: Array.from(sheet.querySelectorAll('.menu-item__label')).map((n) => n.textContent.trim()).filter((t) => t === 'Close').length,
                        };
                    }""")
        check("the menu of a conversation opens as a sheet", menu_opened, menu_sheet[:90].replace("\n", " "))
        if menu_opened:
            check("the menu is divided into groups",
                  menu_look.get("groups", 0) >= 1 and len(menu_look.get("titles", [])) >= 1,
                  json.dumps(menu_look))
            check("the menu names its groups",
                  "Conversation" in menu_look.get("titles", []) or "Safety" in menu_look.get("titles", []),
                  json.dumps(menu_look.get("titles", [])))
            check("the actions of the menu carry an icon",
                  menu_look.get("badges", 0) >= 1, json.dumps(menu_look))
            check("the actions of the menu say what they do",
                  menu_look.get("hints", 0) >= 1, json.dumps(menu_look))
            check("the menu has a Cancel button and no Close line",
                  menu_look.get("cancel", 0) == 1 and menu_look.get("close", 0) == 0,
                  json.dumps(menu_look))
            page.locator(".sheet__cancel").first.click()
            time.sleep(0.8)

        # --- The wallet and the ways to pay -------------------------------------
        page.goto(base + "/wallet", wait_until="networkidle")
        time.sleep(2.0)
        body = page.inner_text("body")
        check("the wallet is a screen of its own", "Wallet" in body, body[:90].replace("\n", " "))
        check("the prices of the packages are in naira",
              "₦" in body, body[:120].replace("\n", " "))
        check("the wallet does not show a dollar sign", "$" not in body, body[:120].replace("\n", " "))

        pay_opened = False
        pay_sheet = ""
        pay_look = {}
        buy = page.locator(".package button", has_text="Buy").first
        if buy.count() > 0:
            buy.click()
            time.sleep(1.6)
            if page.locator(".sheet").count() > 0:
                pay_opened = True
                pay_sheet = page.locator(".sheet").first.inner_text()
                pay_look = page.evaluate("""() => {
                    const sheet = document.querySelector('.sheet');
                    if (!sheet) return {};
                    return {
                        text: sheet.innerText,
                        groups: sheet.querySelectorAll('.sheet__group').length,
                    };
                }""")
        check("the ways to pay open as a sheet", pay_opened, pay_sheet[:90].replace("\n", " "))
        if pay_opened:
            check("Paystack is offered to the member", "Paystack" in pay_sheet, pay_sheet[:120].replace("\n", " "))
            check("Stripe is offered to the member", "Stripe" in pay_sheet, pay_sheet[:120].replace("\n", " "))
            check("the bank transfer is offered to the member", "Bank transfer" in pay_sheet,
                  pay_sheet[:120].replace("\n", " "))
            check("the sheet of the ways to pay has a Cancel button",
                  page.locator(".sheet .sheet__cancel").count() == 1,
                  str(page.locator(".sheet .sheet__cancel").count()))
            page.locator(".sheet .sheet__cancel").first.click()
            time.sleep(0.8)

        # --- The books of the platform ------------------------------------------
        status, books = admin_api("GET", "/api/v1/admin/accounting")
        check("the books of the platform can be read", status == 200 and books.get("data", {}).get("currency") == "NGN",
              str(status) + " " + json.dumps(books)[:120])

        # --- The queue of the bank transfers -------------------------------------
        status, queue = admin_api("GET", "/api/v1/admin/payment-requests")
        check("the queue of the bank transfers can be read", status == 200 and "items" in queue.get("data", {}),
              str(status) + " " + json.dumps(queue)[:120])

        # --- The console of the administrator -------------------------------------
        page.goto(base + "/login", wait_until="networkidle")
        time.sleep(0.8)
        sign_in_as(page, "admin@example.com", "admin123")
        time.sleep(2.4)
        # The administrator has to accept the current Terms like everybody else.
        accept = page.get_by_text("Accept and continue", exact=True)
        if accept.count() > 0:
            accept.first.click()
            time.sleep(2.2)
        page.goto(base + "/admin", wait_until="networkidle")
        time.sleep(2.4)
        body = page.inner_text("body")
        check("the console of the administrator has a tab for the bank payments",
              "Bank payments" in body, body[:120].replace("\n", " "))
        check("the console of the administrator has a tab for the books",
              "Accounting" in body, body[:120].replace("\n", " "))

        admin_tabs = page.locator(".admin__tabs button")
        check("the tabs of the console are buttons", admin_tabs.count() >= 2, str(admin_tabs.count()))

        # The bank payments tab opens and shows the queue.
        if page.get_by_text("Bank payments", exact=True).count() > 0:
            page.get_by_text("Bank payments", exact=True).first.click()
            time.sleep(2.0)
            body = page.inner_text("body")
            check("the tab of the bank payments opens",
                  "Bank payments" in body, body[:120].replace("\n", " "))

        # The accounting tab opens and shows the books.
        if page.get_by_text("Accounting", exact=True).count() > 0:
            page.get_by_text("Accounting", exact=True).first.click()
            time.sleep(2.0)
            body = page.inner_text("body")
            check("the tab of the books opens",
                  "Accounting" in body, body[:120].replace("\n", " "))
            check("the books of the platform are in naira",
                  "NGN" in body or "₦" in body, body[:160].replace("\n", " "))

        # ------------------------------------------- the alert pinned to a chat
        # A person in trouble and a helper. The helper is an emergency
        # contact, so the alert reaches them, and they answer that they
        # are coming. The rescue thread is opened, and the alert is pinned
        # to the top of it.
        stamp = int(time.time())
        victim_email = f"victim{stamp}@example.com"
        helper_email = f"helper{stamp}@example.com"

        def register_account(email, password, name, username):
            status, payload = call(None, "POST", "/api/v1/auth/register", {
                "email": email, "password": password, "name": name,
                "username": username, "terms_accepted": True,
            })
            return status

        def login_token(email, password):
            body_json = json.dumps({"identifier": email, "password": password}).encode()
            request = urllib.request.Request(base + "/api/v1/auth/login", data=body_json,
                                             headers={"Content-Type": "application/json"}, method="POST")
            with urllib.request.urlopen(request, timeout=10) as response:
                return json.loads(response.read().decode())["data"]["tokens"]["access_token"]

        check("a person in trouble can be made",
              register_account(victim_email, "VictimPassw0rd!", "Victim", f"victim{stamp}") in (200, 201))
        check("a helper can be made",
              register_account(helper_email, "HelperPassw0rd!", "Helper", f"helper{stamp}") in (200, 201))

        victim_token = login_token(victim_email, "VictimPassw0rd!")
        helper_token = login_token(helper_email, "HelperPassw0rd!")

        # The helper is an emergency contact of the person in trouble, so
        # the alert reaches them.
        call(victim_token, "POST", "/api/v1/emergency/contacts", {
            "name": "Helper", "email": helper_email, "category": "friend", "notify_in_app": True,
        })
        status, payload = call(victim_token, "POST", "/api/v1/emergency/activate", {
            "event_type": "medical",
            "description": "I cannot move my leg.",
            "alert_mode": "audio_text",
        })
        event_id = ((payload.get("data") or {}).get("event") or {}).get("id")
        check("the alert goes out", status in (200, 201) and bool(event_id), str(status))

        status, payload = call(helper_token, "POST", f"/api/v1/emergency/{event_id}/respond",
                               {"action": "responding", "note": "I am two minutes away."})
        thread_id = (payload.get("data") or {}).get("conversation_id")
        check("the helper can answer that they are coming", status == 200, str(status))
        check("the rescue thread is opened", bool(thread_id), json.dumps(payload.get("data") or {})[:140])

        # The person in trouble sees the alert pinned to the top of the
        # rescue thread.
        sign_in_as(page, victim_email, "VictimPassw0rd!")
        time.sleep(2.6)
        if thread_id:
            page.goto(base + f"/chats/{thread_id}", wait_until="networkidle")
        else:
            page.goto(base + "/chats", wait_until="networkidle")
        time.sleep(2.4)
        page.set_viewport_size({"width": 390, "height": 844})
        time.sleep(0.8)
        pinned = page.locator(".chat-sos")
        check("the alert is pinned to the top of the thread", pinned.count() > 0,
              page.inner_text("body")[:120].replace("\n", " "))
        if pinned.count():
            pin_text = pinned.first.inner_text()
            check("the pinned card names the running SOS", "Your SOS is running" in pin_text,
                  pin_text[:120].replace("\n", " "))
            check("the pinned card opens the alert", "Open the alert" in pin_text,
                  pin_text[:120].replace("\n", " "))

        # The helper sees the three answers in the same thread.
        sign_in_as(page, helper_email, "HelperPassw0rd!")
        time.sleep(2.6)
        if thread_id:
            page.goto(base + f"/chats/{thread_id}", wait_until="networkidle")
            time.sleep(2.4)
        pinned = page.locator(".chat-sos")
        check("the helper sees the pinned alert", pinned.count() > 0,
              page.inner_text("body")[:120].replace("\n", " "))
        if pinned.count():
            pin_text = pinned.first.inner_text()
            check("the pinned card offers the three answers",
                  "I'm responding" in pin_text and "Can't help" in pin_text and "Call them" in pin_text,
                  pin_text[:140].replace("\n", " "))

        # ---------------------------------------------------------- api contract
        result = page.evaluate("""async () => {
            const r = await fetch('/api/v1/auth/features', {headers: {'Accept':'application/json'}});
            const j = await r.json();
            return {ok: j.ok === true, code: j.error ? j.error.code : null};
        }""")
        check("the API answers JSON from the browser", result["ok"] is False and result["code"] == "UNAUTHENTICATED",
              json.dumps(result))

        browser.close()
finally:
    server.terminate()

print()
failed = [r for r in results if not r[1]]
print(f"{len(results) - len(failed)}/{len(results)} browser checks passed")
print(f"console/page errors: {len(errors)}")
for e in errors[:8]:
    print("  -", str(e)[:180])
print(f"refused API calls: {len(refused)}")
for status, url in refused[:12]:
    print(f"  - {status} {url}")
sys.exit(1 if failed else 0)
