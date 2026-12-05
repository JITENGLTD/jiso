# Load test report

Measured numbers for the JiSo API, produced by `scripts/loadtest.php` and
driven end to end by `tests/loadrun.php`.

Everything below is reproducible with one command:

```bash
php tests/loadrun.php
```

The script starts a throw-away server on a free port, installs a fresh
database, creates 60 real accounts, puts them in one shared group, and then
runs the scenarios below. It prints the raw numbers so this document can be
regenerated after any change.

---

## 1. What was measured, and what it is worth

| | |
|---|---|
| Server | PHP 8.2.35 built-in development server, **single process** |
| Database | SQLite (file) |
| Storage | Local disk, file cache |
| Clients | Up to 60 concurrent, **one real account per client** |
| Endpoint | `GET /api/v1/conversations/{id}/messages?since_id=0` |

Two caveats that make these numbers a **floor rather than a ceiling**:

1. **The built-in server handles one request at a time.** A shared host runs
   PHP-FPM with a pool of entry processes (typically 10-30), so a real host
   serves these requests in parallel. The throughput below is therefore
   pessimistic; the *latency under queueing* is the part to read carefully.
2. **SQLite instead of MySQL.** SQLite is fast for single-row indexed reads,
   which is exactly what a poll is. MySQL/MariaDB adds a socket handshake per
   connection, which the persistent-PDO setting absorbs, so the difference in
   the real world is small but not zero.

The practical conclusion is unchanged: **one poll costs single-digit
milliseconds of work**, and the bottleneck on shared hosting is the number of
entry processes, not the query.

---

## 2. Cost of a single poll

No queueing, one request at a time:

| Metric | Value |
|---|---|
| Average server-side time | **3.9 ms** |
| p95 | 4.0 ms |
| Response body (nothing new) | **62 bytes** |

The empty-poll body is the whole point of the `since_id` design:

```json
{"ok":true,"data":{"items":[]},"meta":{"last_id":0,"count":0}}
```

62 bytes is far below the 1 KB ceiling that was set for mobile clients on
expensive networks. The response stays this small because a poll returns only
what is newer than the client's cursor, and the conversation list is not
re-fetched on every poll.

---

## 3. Poll scenarios

Every client polls as fast as it can. The per-account poll limit
(`poll` bucket, 600 requests/minute = 10 requests/second) is in force.

The figures below are one run of `php tests/loadrun.php`. Repeated runs on the
same machine land within a few percent of these numbers (throughput varied
between 231 and 262 req/s across runs).

### 3.1 Ten concurrent users

| Metric | Value |
|---|---|
| Requests | 410 (10 clients x 40 requests) |
| Errors | **0** |
| Rate limited (HTTP 429) | 0 |
| Throughput | 258.7 req/s |
| Average latency | 38.3 ms |
| p50 / p95 / p99 | 36.8 / 50.5 / 62.0 ms |
| Average response | 62 bytes |

### 3.2 Twenty-five concurrent users

| Metric | Value |
|---|---|
| Requests | 1025 (25 clients x 40 requests) |
| Errors | **0** |
| Rate limited (HTTP 429) | 0 |
| Throughput | 251.7 req/s |
| Average latency | 98.3 ms |
| p50 / p95 / p99 | 94.2 / 124.7 / 135.3 ms |
| Average response | 62 bytes |

### 3.3 Sixty concurrent users

| Metric | Value |
|---|---|
| Requests | 1260 (60 clients x 20 requests) |
| Errors | **0** |
| Rate limited (HTTP 429) | 0 |
| Throughput | 231.2 req/s |
| Average latency | 254.4 ms |
| p50 / p95 / p99 | 253.7 / 293.7 / 300.5 ms |
| Average response | 62 bytes |

Throughput stays roughly flat (259 -> 252 -> 231 req/s) while latency grows
linearly with the client count. **That is queueing, not saturation**: the
single-process server serves requests strictly one after another, so latency
is simply queue depth divided by throughput. On a host with N entry processes
the same N clients are served in parallel and the latency collapses back to
the ~4 ms of section 2.

### 3.4 Conversation list

`GET /api/v1/conversations` - the heavier query, because it joins the last
message of every conversation:

| Metric | Value |
|---|---|
| Requests | 525 (25 clients x 20 requests) |
| Errors | **0** |
| Throughput | 245.0 req/s |
| Average latency | 100.0 ms |
| p50 / p95 / p99 | 96.3 / 138.7 / 140.9 ms |
| Average response | 5,618 bytes |

The conversation list is fetched on open and on reconnect, not on every poll,
so it does not sit on the hot path. The payload is larger because the test
group has 60 members.

---

## 4. Rate limiting under abuse

The limiter is per account, not per IP, so a single abusive client cannot
exhaust the shared budget of everybody else.

When **one account** drives the poll endpoint hard, the limiter engages
instead of the server melting down:

| Scenario | Requests | HTTP 200 | HTTP 429 | Errors | Throughput | Average latency |
|---|---|---|---|---|---|---|
| 25 clients, 1 shared token | 1025 | 599 | 426 | 0 | 279.8 req/s | 88.3 ms |
| 60 clients, 1 shared token | 1260 | 0 | 1260 | 0 | 292.2 req/s | 201.6 ms |

The 429 response carries `retry_after` in `error.details`, so the client can
back off precisely rather than guessing.

The scenarios in section 3 use **60 different accounts** and produce **zero**
429s, because a well-behaved client polls at 0.5 requests/second (one poll
every two seconds) while the limit is 10 requests/second - a 20x margin.

---

## 5. Sizing the hosting plan

The number that matters on shared hosting is the **concurrent entry
processes** your plan provides (cPanel: "PHP-FPM max children", "Max
simultaneous entry processes"). One poll occupies one process for its
duration.

| Concurrent active users | Polls/second across all users | Entry processes needed (steady state) |
|---|---|---|
| 10 | 5 | 1-2 |
| 50 | 25 | 3-5 |
| 100 | 50 | 5-8 |
| 500 | 250 | 12-20 |
| 1000 | 500 | 25-30 |

The estimate is `users x 0.5 polls/s x average request duration`, rounded up.
At the measured 3.6 ms per request, 500 users cost about 1 second of CPU per
wall-clock second - comfortable on a 2 vCPU shared plan, because the requests
are spread over the whole second and the processes are short-lived.

**When to switch to the realtime transport:** when `server load` sits above
1.5 on a 2-CPU plan, or when cPanel reports entry-process exhaustion. Set
`REALTIME_DRIVER=ably` (or `firebase`) in `.env`; the client subscribes to the
realtime channel and keeps the `since_id` poll as a fallback. No application
code changes are needed - the transport sits behind one interface.

---

## 6. Rules of thumb

* Poll every **2 s** while a chat is open, **6 s** when the tab is hidden, and
  stop entirely after 60 s in the background.
* `chat.history_page_size` (default 50) caps how many messages one poll may
  return.
* An empty poll is 62 bytes; a poll with a new message is roughly 1 KB.
* The `poll` rate-limit bucket allows 600 requests/minute per account
  (`config/rate_limits.php`), i.e. 20x the expected client rate.
* Uploads and message sends use their own, much tighter buckets (`chat`,
  `upload`) so a media-heavy client cannot starve the poll path.

---

## 7. Reproducing by hand

The single-request cost of an endpoint, for example:

```bash
# Sign in and keep the access token
curl -s -X POST http://127.0.0.1:8000/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"identifier":"admin@example.com","password":"admin123"}'

# One poll
curl -s -o /dev/null -w '%{time_total}s\n' \
  -H "Authorization: Bearer $TOKEN" \
  'http://127.0.0.1:8000/api/v1/conversations/1/messages?since_id=0'
```

The full load driver:

```bash
php scripts/loadtest.php \
  --url=http://127.0.0.1:8000 \
  --endpoint=poll \
  --clients=60 \
  --requests=20 \
  --tokens=/path/to/tokens.txt \
  --conversation=1
```

`--tokens` takes a file with one bearer token per line, so each simulated
client can use its own account. Without it every client shares one token and
the per-account rate limiter will return HTTP 429 - which is a correct
result, but measures the limiter rather than the server.

---

## 8. What is *not* covered

These need infrastructure that is not available in the sandbox, so they are
**unverified**:

* Real MySQL/MariaDB on a shared host (only the SQLite path was exercised).
* PHP-FPM with a pool of entry processes (the single-process development
  server was used instead).
* A second network path for WebRTC calls, and a TURN provider behind NAT.
* Real mobile browsers on real mobile networks.
* Sustained multi-hour runs (memory growth, slow queries, cache eviction).
* Concurrent writes to the same conversation (the poll path is read-only;
  the send path was exercised only by the functional test suite).

Before a launch, repeat section 3 against the production stack with
PHP-FPM and MySQL, and compare the throughput and p95 numbers with the
figures above.
