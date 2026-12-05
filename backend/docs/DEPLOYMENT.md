# Deployment guide (cPanel-style shared hosting)

This guide assumes ordinary shared hosting: PHP 8.1+, MySQL/MariaDB, no root,
no shell access, no Node, and no long-running processes.

---

## 1. What you need from your host

| Requirement | Minimum | Notes |
|---|---|---|
| PHP | 8.1 | 8.2 or 8.3 recommended. Needs `pdo_mysql`, `curl`, `openssl`, `gd`, `mbstring`, `fileinfo`, `json`. |
| MySQL / MariaDB | 5.7 / 10.3 | The schema uses `utf8mb4`. |
| PHP entry processes | 10+ | See §9 - this is the number that decides when you need the realtime service. |
| Cron | 1 job minimum | cPanel "Cron Jobs" can call a URL. |
| HTTPS | required | Free Let's Encrypt certificates are fine. |

Check what your host provides:

```bash
php -v
php -m | grep -E 'pdo_mysql|curl|openssl|gd|mbstring|fileinfo'
```

---

## 2. Upload and layout

Upload the whole project to a folder **outside** the public web root, e.g.

```
/home/youruser/jiso/
├── app/            ← your code lives here
│   ├── public/     ← the ONLY folder the browser may reach
│   ├── api/
│   ├── src/
│   ├── config/
│   ├── cron/
│   ├── sql/
│   ├── storage/    ← uploads, cache, logs
│   └── .env        ← secrets (never inside public/)
```

Most cPanel hosts use `public_html` as the document root. Upload the **contents
of `public/`** into `public_html`, and the rest of the project into a sibling
directory such as `~/jiso`.

Two ways to wire it up:

### Option A - document root points at `public/` (recommended)

In cPanel → **Domains** → **Domains** → edit the domain → *Document Root* →
`/home/youruser/jiso/public`. If your host does not allow changing it, use
Option B.

### Option B - keep `public_html` in place

Put this in `public_html/.htaccess`:

```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/public/
    RewriteRule ^(.*)$ public/$1 [L]
</IfModule>
Options -Indexes
```

The shipped `public/.htaccess` already blocks `.env`, `.sql`, `.log` and any
PHP file other than `index.php`.

### Permissions

```bash
chmod 755 /home/youruser/jiso
chmod 750 /home/youruser/jiso/storage
chmod 640 /home/youruser/jiso/.env
chmod 750 /home/youruser/jiso/storage/uploads
chmod 750 /home/youruser/jiso/storage/logs
```

The `storage/` folder must be writable by PHP. Never make it world-writable.

---

## 3. Create the database

cPanel → **MySQL Databases**:

1. Create a database, e.g. `youruser_jiso`.
2. Create a user with a strong random password.
3. Add the user to the database with **ALL PRIVILEGES**.

Then import the schema. Either use phpMyAdmin → *Import* → `sql/schema.mysql.sql`,
or upload `sql/schema.mysql.sql` and run:

```bash
mysql -u youruser_jiso -p youruser_jiso < sql/schema.mysql.sql
```

The schema is idempotent (`CREATE TABLE IF NOT EXISTS`), so re-running it is
safe.

---

## 4. Configure the application

Copy `.env.example` to `.env` **in the project root** and fill it in:

```bash
cp .env.example .env
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # paste into APP_KEY
```

Minimum required values:

```ini
APP_URL="https://your-domain.com"
APP_KEY="<64 hex characters>"
DB_DRIVER="mysql"
DB_HOST="localhost"
DB_NAME="youruser_jiso"
DB_USER="youruser_jiso"
DB_PASS="<the password you created>"
CRON_SECRET="<another random string>"
```

The advertising module needs no key of its own. If you want the conversions
to reach Google Analytics 4, add the API secret of the property next to the
measurement id:

```ini
GA4_API_SECRET="<the API secret of the GA4 property>"
```

It can also be written in the admin panel under **Advertising > Networks**.
Without it the conversions are recorded locally and nothing is sent.

`.env` lives outside `public/`, so it is not reachable from the web. If your
host forces the document root to stay at `public_html`, make sure `.env` is
still one level above it.

---

## 5. Install

If your host gives you SSH:

```bash
cd /home/youruser/jiso
php scripts/install.php --admin-email=you@example.com --admin-password='choose-a-strong-one'
```

Without SSH, upload `scripts/install.php` and `sql/` to a temporary folder,
open `https://your-domain.com/install.php` in a browser, and delete the script
afterwards. The installer creates the tables, installs the default feature
flags and settings, writes the default legal pages and creates the first
super administrator.

> The installer is safe to re-run. It only creates what is missing and never
> overwrites a value an administrator has changed.

---

## 6. HTTPS

1. cPanel → **SSL/TLS Status** → *Run AutoSSL* (free Let's Encrypt).
2. Enable **Force HTTPS Redirect**.
3. The application also redirects HTTP → HTTPS and sends
   `Strict-Transport-Security`. Set `TRUST_PROXY=true` **only** if you are
   behind Cloudflare or another proxy that sets `X-Forwarded-Proto`.

---

## 7. Cron jobs

Shared hosts often allow only a small number of cron entries. If you can only
add one, use the combined runner; otherwise add the jobs below.

cPanel → **Cron Jobs** → set to **every 5 minutes** (or hourly for the third
and the last):

| Command / URL | Purpose |
|---|---|
| `php /home/youruser/jiso/cron/cleanup.php` | Purge expired signals, statuses, sessions, one-time codes, old media and failed jobs. |
| `php /home/youruser/jiso/cron/process_jobs.php` | Run the queued work: perceptual hashing, scheduled messages. |
| `php /home/youruser/jiso/cron/aggregate_analytics.php` | Build the pre-aggregated dashboard data (hourly is enough). |
| `php /home/youruser/jiso/cron/emergency_escalation.php` | **Every minute.** Move the emergency ladder forward: the friends after 30 seconds, the community coordinators after 60, the LGA coordinators after 90 and the state coordinators after 120 - as long as nobody has answered. |
| `php /home/youruser/jiso/cron/ads_settlement.php` | Settle the advertising escrow into platform revenue and end the campaigns whose window has passed. Every five minutes is enough. |

> The emergency job should run **every minute**. The app of the person in
> trouble also moves the ladder forward while it polls, but when that phone
> is dead or switched off, the cron job is the only thing that keeps the
> escalation running. The delays themselves are settings
> (`emergency.escalation_level_1` … `_4`) and can be changed in the admin
> panel.

If your host only supports web-triggered cron, use:

```
https://your-domain.com/cron/cleanup.php?secret=YOUR_CRON_SECRET
https://your-domain.com/cron/process_jobs.php?secret=YOUR_CRON_SECRET
https://your-domain.com/cron/aggregate_analytics.php?secret=YOUR_CRON_SECRET
https://your-domain.com/cron/emergency_escalation.php?secret=YOUR_CRON_SECRET
https://your-domain.com/cron/ads_settlement.php?secret=YOUR_CRON_SECRET
```

or the combined one:

```
https://your-domain.com/cron/run.php?secret=YOUR_CRON_SECRET
```

The secret is compared in constant time. Leave `CRON_SECRET` empty and web
access is refused; only command-line runs work.

---

## 8. TURN server (calls that work on restrictive networks)

Peer-to-peer calls fail when the network forbids direct connections (many
mobile operators and corporate firewalls). A TURN relay fixes that.

1. Sign up with a hosted provider - Metered, Twilio, or Cloudflare TURN.
2. Put the credentials in `.env`:

```ini
TURN_PROVIDER="metered"
TURN_API_URL="https://<your-account>.metered.ca/api/v1/turn/credentials"
TURN_API_KEY="<key>"
TURN_API_SECRET="<secret>"
TURN_CREDENTIAL_TTL="3600"
```

3. The browser never sees these. It asks `GET /api/v1/ice-config` and receives
   short-lived credentials, which the server caches for an hour.

With `TURN_PROVIDER="static"` you can also paste fixed credentials:

```ini
TURN_URLS="turn:turn1.example.com:3478?transport=udp,turns:turn1.example.com:5349?transport=tcp"
TURN_STATIC_USER="<username>"
TURN_STATIC_CRED="<credential>"
```

STUN alone (`STUN_URLS`) works for most home networks but not for everyone.

### Browser push

The web client asks the server for the VAPID public key before it subscribes
to the push service. Without the key the browser simply does not subscribe and
the app keeps working:

```ini
VAPID_PUBLIC_KEY="BNc..."
VAPID_PRIVATE_KEY="xxxx"
VAPID_SUBJECT="mailto:admin@example.com"
```

Generate a pair with `openssl ecparam -genkey -name prime256v1 -noout -out key.pem`
and convert it with any VAPID tool. The private key never leaves the server.

---

## 9. Performance limits on shared hosting

The single most important number on a shared plan is the **number of
concurrent PHP entry processes** (cPanel calls it "PHP max execution time" and
"server load"). Each concurrent poll holds one process for the duration of the
request.

**Measured behaviour.** A single poll costs **3.6 ms** of server time and
returns **62 bytes** when there is nothing new. Under load, with one real
account per simulated client:

| Concurrent active users | Requests | Errors | Throughput | Average latency | p95 |
|---|---|---|---|---|---|
| 10 | 410 | 0 | 258.7 req/s | 38.3 ms | 50.5 ms |
| 25 | 1025 | 0 | 251.7 req/s | 98.3 ms | 124.7 ms |
| 60 | 1260 | 0 | 231.2 req/s | 254.4 ms | 293.7 ms |

Throughput stays flat while latency grows linearly, which is queueing in a
single-process server rather than saturation - on PHP-FPM the same clients are
served in parallel. Every poll is a single indexed query, so the design keeps
a poll cheap, but the *number of concurrent processes* is what the plan
limits.

Full numbers, the rate-limit behaviour and the sizing formula are in
[LOADTEST.md](LOADTEST.md).

**When to switch to the realtime service:** as soon as you notice
`server load` above 1.5 on a 2-CPU plan, or `Max simultaneous entry
processes` warnings in cPanel. Then:

```ini
REALTIME_DRIVER="ably"     # or "firebase"
REALTIME_PUSH_URL="https://rest.ably.io/push/..."
REALTIME_PUSH_KEY="..."
```

The client subscribes to the realtime channel and keeps the `since_id` poll as
a fallback. **No application code changes** - the transport is behind one
interface.

### Keeping the load down

* Poll every 2 s while the chat is open, 6 s when the tab is hidden, and stop
  entirely after 60 s in the background.
* `chat.history_page_size` (default 50) caps how many messages one poll may
  return.
* Signals expire after 120 s, so the `signals` table stays small.
* The dashboard reads pre-aggregated tables, never live aggregates.

---

## 10. Optional: object storage for media

By default media is stored on the local disk in `storage/media/`. To use S3,
Cloudflare R2 or Backblaze:

```ini
STORAGE_DRIVER="r2"
STORAGE_BUCKET="my-bucket"
STORAGE_ENDPOINT="https://<account>.r2.cloudflarestorage.com"
STORAGE_REGION="auto"
STORAGE_KEY="<access key>"
STORAGE_SECRET="<secret key>"
STORAGE_CDN_BASE="https://cdn.example.com"
```

Local disk is fine up to a few GB. Watch the disk-usage alert in the admin
dashboard.

---

## 11. The payment gateways (coins in naira)

The platform prices the coins in **naira**. The small unit is the kobo, so a
package of ₦500 is `50000` in the books.

Three ways to pay are supported. Every one of them is optional: a method
that is not set up simply does not appear for the member.

### Paystack

```ini
PAYSTACK_SECRET_KEY="sk_live_..."
PAYSTACK_PUBLIC_KEY="pk_live_..."
```

### Stripe

```ini
STRIPE_SECRET_KEY="sk_live_..."
STRIPE_PUBLISHABLE_KEY="pk_live_..."
STRIPE_WEBHOOK_SECRET="whsec_..."
```

### The bank transfer (confirmed by an administrator)

```ini
PAYMENTS_BANK_NAME="Zenith Bank"
PAYMENTS_BANK_ACCOUNT_NAME="JiSo Ltd"
PAYMENTS_BANK_ACCOUNT_NUMBER="0123456789"
PAYMENTS_BANK_INSTRUCTIONS="Pay into the account above and send the reference with a picture of the receipt."
```

The member sees the account in the app, pays into it and sends the
reference, the bank, the date and **a picture of the receipt**. The request
waits in the queue of the administrator
(`GET /api/v1/admin/payment-requests`), who either confirms it or refuses it
with a reason. A refused request can be sent again with a better picture.

### The currency

```ini
PAYMENT_CURRENCY="NGN"
```

### The callback

Point `POST /api/v1/wallet/webhooks/{provider}` at the provider's callback URL
and register the webhook secret. The handler verifies the signature over the
exact bytes that arrived and is idempotent, so a replayed webhook never
credits coins twice.

The built-in `mock` provider is for testing only - it never charges anybody.

---

## 12. Post-install checklist

- [ ] `https://your-domain.com/health` returns `{"ok":true,...}`.
- [ ] `https://your-domain.com/api/v1/auth/features` returns `401` (not a 404 -
      that means the API is wired up).
- [ ] The admin panel loads and the flag list shows every feature.
- [ ] Registering a user works and the verification email arrives
      (`MAIL_TRANSPORT=mail` needs a working `mail()`; check
      `storage/logs/app-*.log` for errors).
- [ ] Two browsers can message each other.
- [ ] A call connects between two different networks (this is the TURN test).
- [ ] The second browser hears the ring and can answer or refuse the call.
- [ ] The wallet shows the prices in naira (₦).
- [ ] The ways to pay are the ones the server has set up
      (`GET /api/v1/wallet/payment-methods`).
- [ ] A bank transfer sent with a picture of the receipt appears in the queue
      of the administrator and can be confirmed or refused with a reason.
- [ ] The books of the platform answer
      (`GET /api/v1/admin/accounting` shows `NGN`).
- [ ] The cron job appears to have run (`storage/logs/app-*.log`).
- [ ] `storage/` is writable and outside the web root.
- [ ] `.env` returns 404 over HTTP.
- [ ] `https://your-domain.com/sql/schema.mysql.sql` returns 404 over HTTP.

---

## 13. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| 500 on every page | Database connection failed | Check `DB_*` in `.env`, and that the user has privileges on the database. |
| "Database connection failed" in `storage/logs/app-*.log` | Wrong host | On most cPanel hosts the host is `localhost`, not the domain name. |
| Uploads fail | `storage/` not writable | `chmod 750 storage storage/uploads storage/logs` |
| Emails never arrive | `mail()` disabled | Set `MAIL_TRANSPORT="log"` to confirm, then ask your host to enable PHP mail, or use SMTP via a small transport class. |
| Calls connect for me but not for others | No TURN | Configure a TURN provider (§8). |
| "Too many requests" | Rate limit too tight | Raise the bucket in `config/rate_limits.php`. |
| Dashboard empty | The aggregation cron never ran | Run `php cron/aggregate_analytics.php` once by hand. |
| The SOS does not reach the coordinators | The emergency cron never ran | Run `php cron/emergency_escalation.php` once by hand and schedule it every minute. |
| The business profile of a member cannot be approved | The profile is still a draft | The owner has to send it for review first: **Submit for review** on the business screen. |
| The ads do not show in the feed | The advertising is switched off, or the placement is inactive | Switch on `ads.enabled` and the feed setting `ads.enabled` in the admin panel, then check that the placement is active. |
| The revenue of the advertising stays at zero | The settlement job never ran | Run `php cron/ads_settlement.php` once by hand and schedule it every five minutes. |
| The elections are not visible to the members | The governance is switched off | Switch on `governance.enabled`. It is off until a social administrator activates it. |
| The publisher code of an ad network is refused | The account is not a super administrator | Only a super administrator may set the publisher code, because it is trusted code that runs in the visitor's browser. |
| An emergency contact is "not sent" in the delivery log | The contact has only a phone number and no SMS gateway is configured | The contact is reached by email when an address is known. For a text message you need an SMS gateway - until then the app says so instead of pretending it worked. |
| White screen | PHP error display is off | Check `storage/logs/app-*.log`. |
| 500 with "Allowed memory size exhausted" | PHP memory limit too low | Raise it to 256M in cPanel → *Select PHP Version*. |
| The installation stops with "Failed in 0NN_....sql" | The database of the host refused a statement of the migration | The migration and the statement are printed. MySQL and MariaDB do not know a partial index (`CREATE INDEX ... WHERE ...`), and MySQL does not know `ADD COLUMN IF NOT EXISTS`. Every migration is checked against a real MariaDB before it is shipped, and `tests/sqlcheck.py` refuses a statement MySQL does not accept. |

---

## 14. Updating the application

1. Back up the database (phpMyAdmin → Export).
2. Upload the new files, keeping `.env` and `storage/`.
3. Re-run `php scripts/install.php` - it applies any new tables and leaves
   existing data and administrator settings alone.
4. Re-run `php scripts/generate_openapi.php` if the API changed.

Never run the installer against production with a modified `.env`: it is
safe, but it will print a fresh generated password if the admin account is
missing.

### MySQL only: the name of a foreign key belongs to the whole database

MySQL keeps the name of a foreign key in the database, not in the table, so
two tables cannot carry the same name. The second `CREATE TABLE` fails with
errno 121 ("Duplicate key on write or update") and the installation stops
there.

`tests/sqlcheck.py` reads the MySQL schema and the migrations and fails when
that happens, so the delivery cannot carry the slip again. Run it after you
change a schema file:

```bash
python3 tests/sqlcheck.py
```

### Step 3 is not optional

Step 3 applies the migrations in `sql/migrations/`, one file per change, and
records them in `schema_migrations`. A release that adds a column - the
second wave added `shared_post_id` to the posts and the statuses, and the
third wave added `edited_at` to the posts, the statuses and the comments -
needs that step, or the column is missing and the screen that uses it fails.

**The third wave needs migration 013.** An installation that is already in
use has to run the installer once:

```bash
php scripts/install.php
```

Without it the columns `edited_at` are missing and the notice of an edit
cannot be written. The guard answers `503` with the code
`DATABASE_NEEDS_UPDATE` and names the column that is missing, so the error
says what to do.

**The fourth wave needs migration 014.** It adds the two tables of the books
(`ledger_commissions` and `payment_requests`) and turns the prices that were
in dollars into naira. An installation that is already in use has to run the
installer once:

```bash
php scripts/install.php
```

Without it the payment methods cannot be read and the books of the platform
cannot be written. The guard answers `503` with the code
`DATABASE_NEEDS_UPDATE` and names the table that is missing.

The application checks for the tables and the columns it needs before it
works. When one is missing it does **not** answer a server error: it answers
`503` with the code `DATABASE_NEEDS_UPDATE` and a message that names the
tables that are missing and the command that fixes them, for example:

```json
{"ok":false,"error":{"code":"DATABASE_NEEDS_UPDATE",
 "message":"This database is older than the code. Run \"php scripts/install.php\" once to add the missing tables.",
 "details":{"missing":["emergency_volunteers"]}}}
```

So a 503 with that code means one thing only: run `php scripts/install.php`
on the server and the error is gone. The chat, the wallet and the account
keep working while it is outstanding.

## 15. The health of the installation

The API answers the question "is the site up?" at two addresses:

```bash
https://your-domain/api/v1/health
https://your-domain/health
```

Both answer with the same short document, about a kilobyte:

```json
{"ok":true,"data":{
  "status":"healthy",
  "checked_at":"2026-12-04T01:18:57+00:00",
  "app":{"name":"JiSo","environment":"production","php":"8.2.36"},
  "database":{"status":"up","summary":"the database answers in 0.1 ms","pending_migrations":0},
  "schema":{"status":"up","summary":"the schema is complete","missing_tables":0,"missing_columns":0},
  "storage":{"status":"up","summary":"the storage can be written","writable":true},
  "cron":{"status":"up","summary":"the scheduled jobs are running","jobs_running":8,"jobs_total":8},
  "services":{"status":"warn","summary":"1 service(s) need attention","mail":"mail","push_fcm":"ready"},
  "endpoints":{"total":535,"public":29,"protected":506},
  "last_24_hours":{"errors":0,"warnings":0,"notices":0}}}
```

The state is one of three:

| State | Meaning |
|---|---|
| `healthy` | everything works |
| `degraded` | the site answers, but something has to be looked at (a migration is waiting, a scheduled job is late, the push is not configured) |
| `down` | the site cannot serve a request (the database is down, a table is missing, the storage cannot be written) |

The answer is `503` when the state is `down`, so a monitor reads the failure
without reading the body. The summary is public on purpose: it holds no
secret and nothing that identifies a person.

**The detailed report.** It names the tables, the feature flags, the
endpoints and the failures of the last day. It needs a token, so it is only
for the operator:

```bash
# put a token in the .env file of the installation
HEALTHCHECK_TOKEN=a-long-random-string

# then ask for the detailed report
curl -H "X-Health-Token: a-long-random-string" \
     "https://your-domain/api/v1/health?report=full"
```

Without the token the detailed report answers `403`. Without
`HEALTHCHECK_TOKEN` in the `.env` it answers `403` as well, and says what to
do. The report is held for ten seconds, so that a monitor which asks every
ten seconds does not ask the database every time; `&fresh=1` skips the hold.

**The review of the log.** The failures of the last day are also readable
from the command line:

```bash
php scripts/log_report.php --hours=24 --errors=30
php scripts/log_report.php --file=host-error.log   # the log of the host
```

The tool only reads, never writes and never deletes. It groups the failures,
names the file and the line, and masks the tokens, the passwords, the mail
addresses and the IP numbers, so the report can be pasted into a ticket.

**The scheduled jobs.** The `cron` part of the report is read from the log
the jobs write when they finish. A job that has not run in time is listed
under `cron.late` in the detailed report, and the state of the installation
becomes `degraded`.
