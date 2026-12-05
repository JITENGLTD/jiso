# JiSo

JiSo is a chat platform with social features: one-to-one and group chats,
statuses, a feed, groups, a business directory, advertising, community
governance, a wallet with a double-entry ledger, and one-to-one video calls
over WebRTC.

The product is three pieces:

| Folder | What it is |
|---|---|
| `backend/` | The API and the website: PHP 8.1+, no framework, no build step. |
| `mobile/` | The phone app: Flutter, with native Kotlin and Swift where the operating system asks for it. |
| `.github/` | The checks that run on every push. |

The backend serves the website (a single page application) and the JSON API
at `/api/v1` from the same code and the same database.

## The backend

Plain PHP on ordinary shared hosting: no Node, no root, no long-running
process, no WebSocket server. Every answer is fast and indexed, and the
polling endpoints answer with a cursor instead of a stream.

```bash
git clone https://github.com/JITENGLTD/jiso.git
cd jiso/backend

# the .env of the installation holds the secrets and stays outside the web root
cp .env.example .env
php scripts/install.php   # creates the schema, applies the migrations, seeds the flags

# the document root of the host points at public/
```

The full guide is in `backend/docs/DEPLOYMENT.md`: the folders, the rights,
the database, the cron jobs, the HTTPS, the payments and the troubleshooting.

### The health of the installation

```bash
curl https://your-domain/api/v1/health
```

The answer says whether the database answers, whether the schema is
complete - the tables, the columns *and* the indexes the code needs -
whether the storage can be written, when the scheduled jobs ran, and how
many failures the log of the last day holds. The state is `healthy`,
`degraded` or `down`, and the answer is `503` when the site cannot serve a
request. The detailed report needs the token of `HEALTHCHECK_TOKEN`.

### The review of the log

```bash
php scripts/log_report.php --hours=24 --errors=30
php scripts/log_report.php --file=host-error.log   # the log of the host
```

The tool only reads. It groups the failures, names the file and the line,
attaches the call path of a fatal error and masks the secrets, so the report
can be pasted into a ticket.

### The tests

```bash
php tests/run.php            # everything, on SQLite
php tests/run.php mobile     # the contract of the phone
python3 tests/sqlcheck.py    # the SQL of the migrations
node tests/e2e_parity.mjs    # the encryption, against the WebCrypto of Node
```

The suite runs against a real MariaDB as well:

```bash
NEXA_TEST_DRIVER=mysql NEXA_TEST_DB_HOST=127.0.0.1 NEXA_TEST_DB_PORT=3306 \
NEXA_TEST_DB_NAME=jiso_test NEXA_TEST_DB_USER=root NEXA_TEST_DB_PASS=root \
php tests/run.php
```

## The phone app

Flutter, with `flutter_webrtc` for the calls, and native Kotlin and Swift
for the parts the operating system owns: the foreground service, the push
receiver, PushKit and CallKit, and the App Links and Universal Links.

The push is sent by the backend itself: PHP calls FCM and APNs directly,
without a third-party notification service. The phone keeps an outbox, and
the server keeps a unique index on the key of the message, so a message that
was sent while the network was away arrives exactly once.

The design is written down in `mobile/ARCHITECTURE.md`.

## The checks on every push

`.github/workflows/ci.yml` runs the whole suite on SQLite **and** on a real
MariaDB, checks the SQL of the migrations against what MySQL accepts, and
compares the encryption of the phone with the WebCrypto of Node.

The MariaDB job is there because of a lesson: the suite ran on SQLite, and
SQLite never reads the MySQL migrations, so a statement that only
PostgreSQL understands passed every check and stopped a live installation.
`tests/sqlcheck.py` now refuses such a statement before it can ship.

## The brand

JiSo was NexaChat. The name, the colours and the marks live in
`backend/docs/BRAND.md`, and the shield is the mark of the product.
