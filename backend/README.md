# JiSo

A WhatsApp-style messaging platform with social features, built for **ordinary
PHP shared hosting** - no root, no Node, no long-running processes, no
Composer packages.

Private and group messaging, media, voice notes, statuses, broadcast lists, a
Facebook-style feed, peer-to-peer video calls, a coin wallet with a real
double-entry ledger, premium content, content-origin tracking and a full
moderation back office - all behind one versioned JSON API that the future
mobile app will reuse unchanged.

---

## The brand

The application is **JiSo**. The name, the mark and the whole colour system
are new: the old palette and the old dark theme are gone, so the product
cannot be mistaken for WhatsApp.

| | |
|---|---|
| Name | **JiSo** |
| Brand colour | **`#FC037F`** - rgb(252, 3, 127) |
| Accent text colour | `#C4006B` - white on the brand colour is only 3.85:1, so links and labels use the darker one (5.9:1) |
| Accent background | `#FFE6F2` - outgoing bubbles, chips |
| Danger | `#D32F2F` - a true red on purpose; the SOS button never reads as the brand pink |
| Dark theme | a plum built on the brand: `#12070E` background, `#FF3D93` accent |

The mark is the magenta shield. It ships as real PNG icons - 192, 512, a
maskable one for Android and a favicon - so the app installs with its own
icon on a phone and not with the browser's placeholder.

The full palette, with the tints, the shades and the measured contrast of
every pair, is in [docs/BRAND.md](docs/BRAND.md); the printable sheet is
[docs/BRAND-PALETTE.png](docs/BRAND-PALETTE.png).

---

## What is in the box

| Area | Summary |
|---|---|
| **Accounts** | Register, login, refresh, logout, password reset, email verification, phone OTP, profiles, privacy, blocking, contacts, follows. |
| **Chat** | 1-on-1 and group conversations, replies, quotes, reactions, edits, delete-for-everyone, read receipts, typing indicators, search, stars, pins, archive, mute, drafts, scheduled messages, export. A conversation opens at the last message that was read, the unread counter and the @ sign of a mention are real, a starred message keeps its gold star after a reload, and the text can be written in bold, italic, heading, strikethrough, bullet list, numbered list and link. On a phone the header of the conversation stays at the top, the typing area at the bottom, and the text box takes **95%** of the width of the screen. |
| **Media** | Server-side type sniffing, GD re-encoding, thumbnails, quotas, expiring signed delivery URLs, exact-hash and perceptual duplicate detection. |
| **Groups** | Roles, sub-chats, podcast section, media library, announcements, member statistics, paid membership. |
| **Broadcast** | One message to many contacts, each delivered as a private 1-on-1 chat. |
| **Status** | Text, image, video, GIF and voice status that expires after 24 hours, with a view list and per-person muting. A status opens full screen, the text is written as big as it fits and cut at ten lines with a "Show more" button, a picture can be pinched to zoom, and a sound can be attached to a picture. |
| **Feed** | Posts, comments with replies, reactions, visibility rules, moderation, Explore. A post can be shared into a group, to a friend, onto the own profile or as a status - with a card that links back to the original. A verified member can price a post with a **Paid** switch and choose the **lifetime** or the **one time** access; the price can be changed or removed while the post is edited, and the lock is only shown on a post that really costs coins. |
| **Profile** | The public profile of a person carries four tabs: the posts, the **statuses** that have not expired (they open in the same full-screen viewer as the Status page), the **media** sorted into images, videos and podcasts, and the **groups** the person belongs to. A friend sees more than a stranger: the content for the contacts is there as well. **Message** opens the conversation with that person straight away. The **Groups** tab is a list of actions: clicking a public group joins it, a paid group asks first and names the price in coins, a private group says that an invitation is needed, and a join that the wallet cannot pay for fails with the reason and takes nothing. |
| **Corrections** | Every post, status and comment can be corrected by its author, and the app says **Edited** next to it. The notice only appears when the text really changes. |
| **Calls** | 1-on-1 WebRTC calls, peer-to-peer, with a PHP signalling API, STUN/TURN credentials from the server, reconnect with ICE restart, call log. One call is one record and one signalling room, so the history and the room never disagree. The other side is **told**: the app watches for a ringing call and shows it over the whole screen, and the call can be answered or refused. The call history (`/calls`) shows every call with its direction and its outcome. The other side is **heard**: the voice of the peer is played by its own audio element, and a phone that refuses the camera still sends the microphone. The overlay goes away when the call is connected, the picture is measured by its width so that a shared screen is never cut off, the **speaker** can be chosen (loudspeaker, earpiece, headset) and the small buttons of the call carry the colour of their state. |
| **Wallet** | Double-entry ledger, coin packages, payment webhooks with idempotency, withdrawals, peer trades, tips, commissions, referrals. The money is **naira**, and every movement can be read in words: the cause, the fee, the other side of the trade and the balance afterwards (`GET /api/v1/wallet/statement`). Coins are bought with **Paystack**, with **Stripe** or with a **bank transfer** that an administrator confirms by hand from the picture of the receipt. |
| **Premium** | Priced profiles, posts, bundles and groups, permanent or timed unlocks, server-side enforcement, watermarks, creator analytics. |
| **Origin** | Content hashes, perceptual fingerprints, reshare links, ownership disputes, text-similarity prompts, the `/quote` command. |
| **Emergency** | An SOS that is **held for a second** - a tap that slips must not set off the alarm for a whole community - with a countdown, a haptic and four honest ways of alerting: call, text, call and text, and **silent and discreet**. The situation is picked from a row of chips, the groups of the person can be told as well, and the screen says **how many verified responders are on duty around them** before it is needed. The alert can be a **test**, which calls nobody and closes itself. The people who were told can answer: **I'm responding**, **Can't help** or **Call them**, and then say that they are on the way, with a time of arrival, or that they have arrived. The responders who are called are the ones who are **really nearby**: the positions are indexed, a bounding box is searched and the distance is measured with the haversine formula, and only the responders who are verified and **on duty** are counted (1 km, then 3, then 5). The alert is **pinned to the top of the rescue thread**, so the person in trouble and the people who are coming see it without scrolling. A live voice stream, details that can be added while the alarm runs, a five-layer escalation (contacts, friends, community, LGA, state), a delivery log and a local **directory of the numbers that really work** (tap to call, tap for WhatsApp, the date it was last checked, three reports take it out). |
| **Request support** | Asking for blood, medicine, food or a lift is not an emergency, so it has its own calm tab. The request carries its **audience** (contacts, groups or the community), its **visibility** (private or public), whether the **name stays out** of it, and a **photo or a voice note**. A helper can send **coins** through the wallet of the platform, and the requester closes the request and says **thank you**. An anonymous request is not published to the feed, because the feed always names the author. |
| **Business** | One free shop-front per verified account, a catalogue, a portfolio, customers, staff, projects with tasks, a schedule, and invoices or receipts as real PDFs with numbers that are never reused. Extra shop-fronts need an administrator grant **and** a wallet payment. |
| **Advertising** | Placements priced per impression or per person reached, campaigns bought with coins, escrow, a settlement run, and an external ad network with a publisher tag that only a super administrator may set. |
| **Governance** | Community elections for state, LGA and ward leaders: no-party nominations, one person one vote, a receipt for every ballot, a tamper-evident chain, and a result that stays sealed until the ballot closes. |
| **Safety** | Report categories, an admin queue with priority and auto-escalation, moderation actions, appeals, an audit log. |
| **Legal** | Versioned pages, restore-default, forced re-acceptance, help centre, languages. |
| **Admin** | Users, feature flags, a settings registry with history and rollback, analytics with plain-language insights, CSV export, announcements, the **queue of the bank transfers** with the picture of the receipt, and the **books of the platform** (`GET /api/v1/admin/accounting`). |

The layout is a desktop application, not a stretched phone: on a wide screen
the feed is a reading column with a second column that carries your groups
and your friends, the groups and the statuses stand in more than one column,
and the action row of a post is a row of icons. Below 1280 pixels the phone
layout is used, with the tab bar at the bottom.

---

## Requirements

* PHP 8.1+ with `pdo_mysql`, `curl`, `openssl`, `gd`, `mbstring`, `fileinfo`
* MySQL 5.7+ / MariaDB 10.3+ (SQLite is supported for local development)
* Any web server with `.htaccess` support (Apache) or an equivalent rewrite rule

---

## Quick start

```bash
# 1. Configure
cp .env.example .env
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"     # paste into APP_KEY

# 2. Create the tables, the default flags and the first administrator
php scripts/install.php --admin-email=you@example.com --admin-password='a-strong-one'

# 3. Point the document root at public/ and make storage/ writable
chmod 750 storage storage/uploads storage/logs

# 4. Serve locally
php -S 127.0.0.1:8080 -t public public/router.php
```

For local development without MySQL:

```bash
DB_DRIVER=sqlite DB_PATH=/tmp/jiso.db APP_KEY=devkey php scripts/install.php
DB_DRIVER=sqlite DB_PATH=/tmp/jiso.db APP_KEY=devkey php -S 127.0.0.1:8080 -t public public/router.php
```

---

## Layout

```
├── public/            the ONLY folder the browser may reach
│   ├── index.php      front controller
│   ├── app.html       the single page application shell
│   ├── assets/        css, js (plain ES modules), icons
│   ├── manifest.webmanifest, sw.js      the installable PWA
│   └── .htaccess
├── api/v1/            the route table, one file per module
├── src/
│   ├── Core/          Db, Router, Request, Response, Auth, Settings, …
│   ├── Http/Controllers/
│   └── Domain/        business logic, grouped by module
├── config/            config.php + rate_limits.php
├── cron/              cleanup, job queue, analytics aggregation
├── sql/               schema (MySQL + SQLite) and seed data
├── storage/           uploads, cache, logs - outside the web root
├── scripts/           install, OpenAPI generator, load test
├── tests/             the automated test suite
└── docs/              deployment, admin guide, API reference, prototype
```

---

## The API

Everything lives under `/api/v1/` and speaks JSON.

```bash
TOKEN=$(curl -s -X POST https://example.com/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"identifier":"you@example.com","password":"your-password"}' \
  | php -r 'echo json_decode(stream_get_contents(STDIN), true)["data"]["tokens"]["access_token"];')

curl -s https://example.com/api/v1/conversations \
  -H "Authorization: Bearer $TOKEN"
```

Every response uses the same envelope:

```json
{ "ok": true,  "data": { }, "meta": { } }
{ "ok": false, "error": { "code": "VALIDATION_ERROR", "message": "…", "details": { } } }
```

* **Authentication** is a bearer token (a short lived JWT plus a rotating
  opaque refresh token). No endpoint depends on cookies, so the mobile app
  uses exactly the same calls.
* **Feature flags are enforced on the server.** A disabled feature answers
  `403 FEATURE_DISABLED`; the UI merely mirrors the permitted list that
  `GET /api/v1/auth/features` returns.
* **Polling** uses `since_id` and returns a body under 1 KB when nothing
  changed.

The full reference is generated from the route table:

```bash
php scripts/generate_openapi.php     # -> docs/openapi.yaml
```

---

## Feature flags

Every module and sub-feature is a flag with three modes - **on** for everybody,
**off** for everybody, or **on for an allow-list** - plus per-user overrides
that win over the global mode in both directions.

```
Admin -> Feature flags -> chat.media -> Allow-list -> add two users
```

Those two users keep photo sharing; everybody else loses it, on the very next
API call. The same engine drives every limit, price, threshold and text in the
settings registry, with history and one-click rollback.

See [docs/ADMIN_GUIDE.md](docs/ADMIN_GUIDE.md).

---

## The coin ledger

Coins move through a **double-entry ledger**. Every movement is a transaction
made of balanced entries, and the invariant `SUM(debits) == SUM(credits)`
holds for every transaction. The balance is read from the ledger, never from a
standalone counter, so the books can always be verified:

```php
App\Domain\Wallet\Ledger::verify();   // ['ok' => true, 'broken' => []]
```

**The books are open.** Every movement can be read in words - what caused it,
what the fee was, who the other side was and what the balance was
afterwards:

| Endpoint | What it answers |
|---|---|
| `GET /api/v1/wallet/statement` | The movements of one member |
| `GET /api/v1/admin/accounting` | The books of the platform |

The commission of a sale is a row of its own (`ledger_commissions`), written
in the same transaction as the split, so "what did the platform earn on this
sale" is answered by a table and not by reading the ledger and guessing.

**The money of the platform is naira.** The small unit is the kobo
(`business.currency_subunits`), the packages are priced in naira, and a
purchase writes two things: the coins for the member, and the money in the
currency `NGN` against `platform:cash` and `external:gateway`. The coins in
circulation can be reconciled against the money that was received.

**Coins are bought in three ways.** Paystack and Stripe open the checkout of
the provider and their callbacks are checked against the signature of the
gateway. The bank transfer is confirmed by hand: the member sends the
reference and **a picture of the receipt**, and the administrator either
confirms it or refuses it with a reason. The keys live in the `.env`:

```ini
PAYSTACK_SECRET_KEY="sk_live_..."
PAYSTACK_PUBLIC_KEY="pk_live_..."
STRIPE_SECRET_KEY="sk_live_..."
STRIPE_PUBLISHABLE_KEY="pk_live_..."
STRIPE_WEBHOOK_SECRET="whsec_..."
PAYMENTS_BANK_NAME="Zenith Bank"
PAYMENTS_BANK_ACCOUNT_NAME="JiSo Ltd"
PAYMENTS_BANK_ACCOUNT_NUMBER="0123456789"
```

Payment webhooks are idempotent: a replayed callback can never credit a
second time. The platform does not buy coins back - peer trades happen
outside the platform, in cash or by bank transfer, and every trade card
carries that warning.

---

## Tests

```bash
php tests/run.php              # the whole suite
php tests/run.php auth chat    # selected groups
php tests/run.php emergency    # the emergency service on its own
php tests/run.php business ads governance   # the three new modules
python3 tests/browser.py       # the browser suite (Chromium via Playwright)
python3 tests/e2e_encryption.py   # two browsers, one encrypted chat
php tests/guards.php           # nothing sensitive is reachable over HTTP
php scripts/audit_api_calls.php    # every call of the UI has a route
python3 tests/csscheck.py          # every class of the UI has a CSS rule
php tests/yamlcheck.py         # the generated OpenAPI document parses
php tests/loadrun.php          # the load test behind docs/LOADTEST.md
python3 tests/jscheck.py       # every browser module parses and uses no undefined name
python3 tests/sqlcheck.py      # the SQL of the two schemas is consistent
python3 scripts/screenshots.py # refresh the screenshots in docs/SCREENS
```

The suite boots a real server against a throw-away database and exercises the
API over HTTP: authentication, the feature-flag engine, the settings
registry, the ledger, reporting, chat, calls, media and the response
contract.

| Command | Checks |
|---|---|
| `php tests/run.php` | 631 API checks over 26 groups - the emergency service, the business profiles, the advertising, the community governance, the feed, the status, the profile of a person, the paid posts and the corrections included, and now the call that goes through, the ways to pay, the books of the platform and the **SOS response network** (the responder verification, the coverage of the area, the nearby matching, the three answers, the rescue thread, the test alert, the brake of the administrator, the directory, the browser push and the community request with its coins). |
| `python3 tests/browser.py` | 201 browser checks: shell, sign-in, registration, onboarding, the five tabs, the emergency flow (the two tabs, the hold of a second, the chips, the four ways of alerting, the coverage line, the test alert, the responders, the directory, the request with its audience and its attachment), the chat (stars, reactions, replies, formatting, the unread counter and the @ sign, the **alert pinned to the rescue thread** with its three answers), the status (the full-screen viewer, the fitted text, a picture), the feed and the sharing, the friend requests, the profile of a person (the status, the media and the groups tabs), the edit and its notice, the paid post (the switch, the price, the lock for another account and the billing in the editor), the conversation opened from a person, the icons, the desktop layout, the business, advertising and governance screens, the call history, the menu of a conversation, the wallet with the naira prices, the ways to pay, the queue of the bank transfers and the books of the administrator, the JSON contract. |
| `python3 tests/e2e_encryption.py` | 10 checks: the device key, the ciphertext on the server, the message the contact can read. |
| `php tests/guards.php` | `.env`, `sql/`, `storage/`, `config/` and `src/` are unreachable. |
| `python3 tests/yamlcheck.py` | `docs/openapi.yaml` parses and every operation has responses. |
| `php scripts/audit_api_calls.php` | Every call the browser code makes is answered by a route. |
| `python3 tests/csscheck.py` | Every class the browser code uses has a rule in the stylesheet. |
| `python3 tests/jscheck.py` | Every browser module parses as an ES module, the way the browser reads it, and uses no name that is not declared or imported. |
| `python3 tests/sqlcheck.py` | Every foreign key has a name of its own in the whole database, and the SQLite schema and the MySQL schema know the same tables. |
| `php tests/loadrun.php` | 60 accounts, the poll path, the rate limiter; writes the numbers in [docs/LOADTEST.md](docs/LOADTEST.md). |

The manual checklist - two browsers, desktop to mobile, a restrictive network
with TURN fallback, ten simultaneous calls, a reconnect test - is in
[docs/TEST_CHECKLIST.md](docs/TEST_CHECKLIST.md).

The suites run on SQLite by default. They can be pointed at a real
MySQL/MariaDB server, which is where the production database lives:

```bash
NEXA_TEST_DRIVER=mysql NEXA_TEST_DB_HOST=127.0.0.1 NEXA_TEST_DB_NAME=nexatest \
NEXA_TEST_DB_USER=nexa NEXA_TEST_DB_PASS=secret php tests/run.php
NEXA_TEST_DRIVER=mysql NEXA_TEST_DB_HOST=127.0.0.1 NEXA_TEST_DB_NAME=nexatest \
NEXA_TEST_DB_USER=nexa NEXA_TEST_DB_PASS=secret python3 tests/browser.py
```

The database has to exist; the installer fills it. Every run starts by
emptying it again (`tests/reset_db.php`), so a run never inherits the
accounts, posts or pictures of an earlier run.

---

## Cron

| Command | Every | Purpose |
|---|---|---|
| `php cron/cleanup.php` | 5 min | Expired signals, statuses, sessions, one-time codes, orphaned media. |
| `php cron/process_jobs.php` | 1 min | Perceptual hashing, scheduled messages. |
| `php cron/aggregate_analytics.php` | 1 h | Pre-aggregated dashboard data. |
| `php cron/emergency_escalation.php` | 1 min | Moves a running SOS up the ladder: contacts, friends, community, LGA, state. |
| `php cron/ads_settlement.php` | 5 min | Settles the advertising escrow into platform revenue and ends the campaigns that are over. |

They can also be triggered over HTTP with `?secret=YOUR_CRON_SECRET`, which is
what cPanel's "run a URL" cron needs.

---

## Documentation

| File | Contents |
|---|---|
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | cPanel deployment, TURN, the measured limits, troubleshooting. |
| [docs/LOADTEST.md](docs/LOADTEST.md) | The measured load numbers, the rate-limit behaviour, and how to size the hosting plan. |
| [docs/ADMIN_GUIDE.md](docs/ADMIN_GUIDE.md) | Roles, feature flags, settings, moderation, disputes, analytics. |
| [docs/TEST_CHECKLIST.md](docs/TEST_CHECKLIST.md) | The manual acceptance checklist. |
| [docs/openapi.yaml](docs/openapi.yaml) | The generated API reference. |
| [docs/CONVENTIONS.md](docs/CONVENTIONS.md) | The engineering rules every module follows. |
| [docs/BRAND.md](docs/BRAND.md) | The JiSo identity: the mark, the palette, the contrast measurements and the rules for using them. |
| [docs/BRAND-PALETTE.png](docs/BRAND-PALETTE.png) | The printable palette sheet. |
| [docs/PROTOTYPE/index.html](docs/PROTOTYPE/index.html) | The clickable wireframe prototype - fifteen screens, including the business, the advertising and the governance. |
| [docs/SCREENS/](docs/SCREENS/) | The screenshots of the running application. |
| [docs/CHANGES.md](docs/CHANGES.md) | What changed, and why, with the reasoning that is not in the code. |
| [docs/PROMPTS/sos-sixth-wave.md](docs/PROMPTS/sos-sixth-wave.md) | The adapted brief for the sixth wave: the SOS module as a result-driven crisis tool, written against the code as it stands. |

---

## Notes and limitations

* **End-to-end encryption is limited to 1-on-1 chats and calls in v1.** Group
  chats, the feed, statuses and payments are protected in transit only, and
  the shield icon always reflects the real state. The client-side crypto uses
  the Web Crypto API; the server stores ciphertext only.
* **The legal pages are drafts** and must be reviewed by a qualified lawyer
  before you serve real users. `sql/legal_pages.php` holds the defaults, and
  the administrator can replace every page.
* **Analytics are pre-aggregated by the hourly cron job.** The dashboard never
  runs heavy aggregates over live tables, which is what keeps it fast on a
  shared plan.
* **The realtime transport is swappable.** Messages are persisted in the
  database and delivered by short polling by default; setting
  `REALTIME_DRIVER=ably` (or `firebase`) adds a hosted realtime channel
  without changing any application code.
* **Choosing the speaker of a call needs a Chromium browser.**
  `HTMLMediaElement.setSinkId()` is the only way a page can send the sound
  to the earpiece, the loudspeaker or a headset of the device, and only
  Chromium has it. Safari and Firefox play the sound through the default
  output of the system, so the person has to change the route in the
  settings of the phone; the call says so instead of failing.
* **Calls outside the same network need TURN.** The server hands out the
  TURN credentials with `GET /api/v1/ice-config`, but the TURN server
  itself has to be running and `TURN_URLS`, `TURN_API_URL`,
  `TURN_API_KEY` and `TURN_API_SECRET` have to point at it. Without a
  TURN server two phones on different networks cannot see each other.
* **The push to the browser needs a key pair and a push service.** The
  sender is real - the VAPID key pair (ES256), the `aes128gcm` of
  RFC 8291 and the HTTP/2 request with the `Crypto-Key` header - but
  without `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY` (and an HTTP/2
  connection from the host) **no push can leave the server**, and the
  sender says so instead of pretending that a notification was sent.
  The browser pushes of FCM and APNs stay a no-op: the platform never
  claims a delivery it cannot make.
* **There is no SMS.** No SMS gateway is configured on shared hosting, so
  a phone number that is only known as a number is written into the
  delivery log as `No SMS gateway is configured - call this number.`
  The in-app alert, the browser push and the email are the channels that
  really work.
* **The directory of the area is empty until an administrator fills it.**
  A made-up emergency number is more dangerous than a missing one, so
  the installation ships no numbers at all and every entry carries the
  date it was last checked.
