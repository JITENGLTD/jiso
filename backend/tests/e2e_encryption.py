#!/usr/bin/env python3
"""End-to-end encryption test for 1-on-1 chats.

Drives two independent browser profiles (two separate devices) through a
real 1-on-1 chat and checks the three things that matter:

    1. the device key of a contact is published and readable by the contact;
    2. a message that is sent from the web client is stored as ciphertext -
       the server never receives the plaintext;
    3. the contact can read the message again on their own device.

    python3 tests/e2e_encryption.py

Requires the Playwright python package and a Chromium build.
"""
import json
import os
import shutil
import subprocess
import sys
import time
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PHP_BIN = shutil.which("php") or "/usr/bin/php"
port = 8710
base = f"http://127.0.0.1:{port}"
db = "/tmp/nexatest_e2e.db"
if os.path.exists(db):
    os.unlink(db)

env = dict(os.environ)
env.update({
    "DB_DRIVER": "sqlite", "DB_PATH": db, "APP_KEY": "testkey",
    "APP_URL": base, "APP_ENV": "local", "MAIL_TRANSPORT": "log", "FORCE_HTTPS": "0",
})
subprocess.run(
    f"DB_DRIVER=sqlite DB_PATH={db} APP_KEY=testkey APP_URL={base} APP_ENV=local "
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

SECRET = "The invoice number is 4417 and the code is hunter2"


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
results = []


def check(label, condition, detail=""):
    results.append((label, condition, detail))
    mark = "PASS" if condition else "FAIL"
    print(f"  [{mark}] {label}" + (f" -- {detail}" if detail else ""))


def api(method, path, body=None, token=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(base + path, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    req.add_header("Accept", "application/json")
    if token:
        req.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(req, timeout=20) as response:
            return json.loads(response.read().decode())
    except Exception as error:  # pragma: no cover - diagnostics only
        return {"error": str(error)}


def register(email, name):
    api("POST", "/api/v1/auth/register", {"email": email, "password": "Str0ngPassw0rd!",
                                           "name": name, "terms_accepted": True})
    login = api("POST", "/api/v1/auth/login", {"identifier": email, "password": "Str0ngPassw0rd!"})
    data = login.get("data") or {}
    return data["tokens"]["access_token"], data["user"]["id"]


def sign_in(context, email):
    page = context.new_page()
    page.goto(base + "/login", wait_until="networkidle")
    page.wait_for_timeout(600)
    page.fill("input[name=identifier]", email)
    page.fill("input[name=password]", "Str0ngPassw0rd!")
    page.locator("form button[type=submit]").first.click()
    page.wait_for_timeout(2200)
    skip = page.get_by_text("Skip the tour", exact=True)
    if skip.count():
        skip.first.click()
        page.wait_for_timeout(900)
    return page


token_a, user_a = register("alice@example.com", "Alice Nwosu")
token_b, user_b = register("bobby@example.com", "Bobby Marek")
conversation = api("POST", "/api/v1/conversations", {"user_id": user_b}, token_a)
conversation_id = conversation["data"]["id"]

try:
    with sync_playwright() as p:
        launch = {"args": ["--no-sandbox"]}
        if CHROME:
            launch["executable_path"] = CHROME
        browser = p.chromium.launch(**launch)

        context_a = browser.new_context(viewport={"width": 400, "height": 860})
        context_b = browser.new_context(viewport={"width": 400, "height": 860})
        page_a = sign_in(context_a, "alice@example.com")
        page_b = sign_in(context_b, "bobby@example.com")

        # Both devices publish their identity key.
        page_a.goto(base + "/chats/" + str(conversation_id), wait_until="networkidle")
        page_b.goto(base + "/chats/" + str(conversation_id), wait_until="networkidle")
        page_a.wait_for_timeout(2500)
        page_b.wait_for_timeout(2500)

        own_keys = api("GET", "/api/v1/encryption/keys", token=token_a)
        published = len((own_keys.get("data") or {}).get("device_keys") or [])
        check("the device publishes an identity key", published >= 1, f"{published} key(s)")

        peer_keys = api("GET", "/api/v1/encryption/users/%d/keys" % user_a, token=token_b)
        visible = len((peer_keys.get("data") or {}).get("device_keys") or [])
        check("the contact can read the public key", visible >= 1, f"{visible} key(s)")

        # Alice sends the message from the real composer.
        page_a.fill(".composer__input", SECRET)
        page_a.wait_for_timeout(200)
        page_a.locator(".composer .btn--primary").first.click()
        page_a.wait_for_timeout(2500)

        stored = api("GET", "/api/v1/conversations/%d/messages?limit=10" % conversation_id, token=token_b)
        items = (stored.get("data") or {}).get("items") or []
        encrypted = [item for item in items if item.get("e2e")]
        check("the message is stored as ciphertext", bool(encrypted),
              f"{len(encrypted)} of {len(items)} message(s)")
        if encrypted:
            item = encrypted[-1]
            check("the server does not store the plaintext", item.get("body") in (None, ""),
                  repr(item.get("body")))
            check("the server stores a ciphertext", bool(item.get("body_ciphertext")),
                  (item.get("body_ciphertext") or "")[:24] + "...")
            check("the plaintext is nowhere in the stored message",
                  "hunter2" not in json.dumps(item))

        # Bob reads it on his own device.
        page_b.reload(wait_until="networkidle")
        page_b.wait_for_timeout(3000)
        text = page_b.locator(".msgs").first.inner_text()
        check("the contact reads the message", SECRET in text, text[:80].replace("\n", " "))
        head = page_b.locator(".chathead").first.inner_text()
        check("the header promises encryption", "End-to-end encrypted" in head,
              head.replace("\n", " ")[:90])

        # A contact who never opened the app has no key: the chat must say
        # so instead of promising encryption it cannot deliver.
        token_c, user_c = register("carol@example.com", "Carol Adey")
        plain_conversation = api("POST", "/api/v1/conversations", {"user_id": user_c}, token_a)
        plain_id = plain_conversation["data"]["id"]
        page_a.goto(base + "/chats/" + str(plain_id), wait_until="networkidle")
        page_a.wait_for_timeout(2500)
        head = page_a.locator(".chathead").first.inner_text()
        check("a chat without a contact key is not promised to be encrypted",
              "End-to-end encrypted" not in head and "Waiting for" in head,
              head.replace("\n", " ")[:90])

        page_a.fill(".composer__input", "Plain text on purpose")
        page_a.wait_for_timeout(200)
        page_a.locator(".composer .btn--primary").first.click()
        page_a.wait_for_timeout(2000)
        stored = api("GET", "/api/v1/conversations/%d/messages?limit=10" % plain_id, token=token_c)
        items = (stored.get("data") or {}).get("items") or []
        plain = [item for item in items if not item.get("e2e")]
        check("without a key the message travels in the clear", bool(plain),
              f"{len(plain)} of {len(items)} message(s)")

        browser.close()
finally:
    server.terminate()

failed = [label for label, ok, _ in results if not ok]
print()
print(f"{len(results) - len(failed)}/{len(results)} encryption checks passed")
if failed:
    for label in failed:
        print("  FAILED:", label)
    sys.exit(1)
