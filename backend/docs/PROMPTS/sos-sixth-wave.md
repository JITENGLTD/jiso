# TASK (sixth wave): make the SOS module of JiSo a result-driven crisis tool

This is a prompt for an implementer who will work inside the JiSo
repository. It is written against the code as it stands today (December
2026, after the fifth wave). Every file, table, endpoint and setting named
below really exists - check it before you change it, and do not rebuild
what already works.

---

## 0. The house rules (read first)

**Stack.** PHP 8.1+ on shared hosting (no root, no Composer, no Node
runtime, no long-running workers). MySQL/MariaDB in production, SQLite for
the tests; every statement must run on both. The browser client is a PWA
of vanilla ES modules with no build step. `public/` is the only
web-reachable folder, the media lives outside it, and `.env` sits at the
root of the app.

**Conventions you must keep.**

- Every response is the envelope `{ok, data, meta}` or
  `{ok:false, error:{code, message, details}}`; `_meta` and `_status`
  are lifted by the controller layer.
- Authentication is a bearer token. Every route declares its feature flags
  and the server enforces them; the client mirrors them through
  `GET /api/v1/auth/features`.
- Routes live in `api/v1/*.routes.php`, one file per module. Static paths
  come before parameterised ones.
- `docs/openapi.yaml` is generated from the live route table plus the
  hand-written blocks in `docs/openapi_details.php`. Never edit the YAML
  by hand.
- Database access is PDO with prepared statements only. Portable SQL: no
  MySQL-only functions, no `AUTOINCREMENT` in MySQL, no JSON operators.
- Migrations are `sql/migrations/NNN_name.sql` **and**
  `sql/migrations/NNN_name.sqlite.sql`, with the schema files and the
  seed updated. `tests/sqlcheck.py` compares the two schemas.
- The browser code must parse as an ES module and use no undefined name
  (`tests/jscheck.py`), and every class it uses must have a rule in the
  stylesheet (`tests/csscheck.py`). A missing CSS rule is a defect, not a
  detail.
- The wireframe `docs/PROTOTYPE/index.html` is the UI specification. The
  mobile tab bar stays **Chats, Status, Feed, Groups, You**; SOS stays one
  entry in the menu (`views/menu.js` and the desktop sidebar in
  `app.js`).

**Where something already works as described, leave it alone.** This
module is old and mostly right. Read first, write second.

**The honesty rule.** Official emergency services are not assumed to
answer. The app must never tell a frightened person that help is on the
way. It tells the truth about who was reached.

---

## 1. Where the SOS module stands today

Do not rebuild any of this.

**Server** - `src/Domain/Emergency/EmergencyService.php` (1994 lines) and
`src/Http/Controllers/EmergencyController.php`, routed by
`api/v1/emergency.routes.php` (28 routes under
`/api/v1/emergency`).

**Schema** - thirteen tables already carry the whole shape of the feature:

| table | what it holds |
|---|---|
| `emergency_events` | the alert: type, status, location, jurisdiction, escalation level, acknowledgement, expiry |
| `emergency_event_types` | the catalogue of situations (medical, security, accident, fire, domestic, other), admin-editable |
| `emergency_contacts` | the trusted contacts, with phone, email, priority and per-channel flags |
| `emergency_acknowledgements` | who answered, when and how |
| `emergency_volunteers` | the responder registry: type, certification, `is_verified`, `verified_by`, `max_radius_km`, reputation score, response counters |
| `emergency_responders` | the per-event responders: status (`invited`, `accepted`, `en_route`, `on_scene`, `stood_down`), distance, direction |
| `emergency_location_history` | every position the sender reported |
| `emergency_audio_streams` + `emergency_evidence` | the live voice and the pictures |
| `emergency_escalations` | what each escalation step did and who it told |
| `emergency_deliveries` | the delivery log: layer, channel, recipient, status, detail |
| `emergency_requests` + `emergency_request_items` | the support requests and the items they ask for |

**Escalation ladder** - contacts at once, then friends (30 s), community
coordinators (60 s), LGA coordinators (90 s), state coordinators (120 s).
The delays live in the settings registry as
`emergency.escalation_level_1` … `_4` and can be changed by an
administrator without a code change. The ladder is shown to the sender by
`GET /api/v1/emergency/{id}/ladder`.

**Channels** - in-app notifications through `NotificationService`, email
through `Mailer` for contacts that have an address and no account. There
is **no SMS gateway**; the delivery log records SMS as `skipped` with the
detail "No SMS gateway is configured - call this number" and the app is
expected to say so plainly.

**Client** - `public/assets/js/views/emergency.js` (1529 lines), one
screen at `/emergency` with five tabs: My emergencies, Requests, Active
alerts, Emergency contacts, Volunteer. It raises the SOS in one tap, starts
the live voice, offers a **5-second undo**, polls the event while it is
running, and shows the delivery log.

**Flags and settings** - `emergency.sos`, `emergency.volunteer`,
`emergency.dashboard`, `emergency.default_expiry_hours`.

**Tests** - the group "Emergency service" in `tests/run.php` (lines
2440-2688) covers the catalogue, the activation, the ladder, the
acknowledgement, the cancellation, the voice and the requests.

---

## 2. The defects that come first

These are the reasons the module does not do what it claims. Fix them
before anything else; every other item below depends on them.

**D1. The "nearby responders" are not nearby.** In
`EmergencyService::inviteResponders()` the distance is computed with
`self::haversineKm($latitude, $longitude, 0, 0)` and the comment
"placeholder - volunteer location not stored" (line 828). The invitation
therefore goes to the first 50 verified volunteers by reputation, whatever
their distance, and `emergency_responders.distance_meters` and
`direction` are wrong. `emergency_volunteers` has no coordinates at all.
Nearby matching is the promise of the feature; it has to become true.

**D2. A closed app hears nothing.** The receiving half of web push is
written: `public/assets/js/app.js` subscribes with the VAPID key from
`GET /api/v1/notifications/vapid-public-key`, and `public/sw.js` has a
`push` handler that shows the notification. The **sending** half does not
exist: `PushService::deliver()` throws "Push provider is not connected
yet". The browser push services accept only HTTP/2 POST with the VAPID
signature and an `aes128gcm` body, so the sender needs libcurl with
HTTP/2 (check `curl_version()['features'] & CURL_VERSION_HTTP2`) and the
RFC 8291 encryption (ECDH + HKDF + AES-128-GCM, all in OpenSSL). If the
host cannot do it, say so in the guide and fall back to the in-app
watcher and email - do not pretend the alert was pushed.

**D3. The SOS is announced as a call, and only as a line in a list.**
The emergency alerts are sent with `NotificationService::TYPE_CALL`
("reuse for emergency alert"), so the payload cannot tell a call from a
distress alert. The notification centre lives on the profile screen
(`views/profile.js`, the Notifications card) and draws every item with the
same bell icon; the only way into an alert is the "Open" button of that
list, which a person in danger has to go and find. Give the SOS its own
notification type, its own icon, and a treatment that cannot be missed -
a banner that stays, and the sound of the alert mode.

**D4. The SOS never reaches the chat.** Nothing in
`public/assets/js/views/chats.js` knows about an emergency. The people
who have to act - the friends, the neighbours, the responders - only see
the alert if they happen to open the profile screen and read the
notification list.

**D5. The support request is thin.** `emergency_requests` has no
audience, no visibility (public or anonymous), no picture or voice note,
no fulfilment state and no thank-you. The coin system that could carry a
contribution is not connected to it.

**D6. No test mode, no report, no admin brake.** There is no way to send a
clearly labelled test alert, no way for a recipient to report a false
alarm (`false_alarm` exists as a status but nothing sets it), and no
administrator switch to restrict the SOS for one user or one group.

---

## 3. What to build

### 3.1 The screen: one entry, two tabs

Keep `/emergency` as a single menu entry. Give it two top-level tabs -
**Emergency SOS** and **Request Support** - and move the five existing
panels underneath them, so nothing that works is lost:

- *Emergency SOS*: raise the SOS, My emergencies, Active alerts,
  Emergency contacts, Volunteer.
- *Request Support*: the requests (nearby and mine) and the new form.

### 3.2 Raising the SOS

- **Hold to send.** The SOS button is pressed and held for one second:
  a ring fills around the button, the phone vibrates, and a slip that
  moves with the finger shows the situation. Let go early and nothing
  happens. The existing 5-second undo stays.
- **The situation is a chip, not a form.** The chips come from
  `emergency_event_types` (medical, accident, threat/violence, fire,
  domestic, lost, other). The catalogue is admin-editable; add the missing
  types to the seed. One line of free text and a voice note are optional.
- **Alert modes, chosen before or after the send.** Audio only (the
  recipient gets a loud looping siren and the voice note), text only
  (silent, discreet, with the preset message), audio and text, and
  **silent** for a situation where a sound on the sender's phone would
  endanger them: no sound, no screen change, no toast on the sender's
  device. The mode is stored on the event, is visible in the delivery log
  and is a default the user can change in their settings.
- **Location.** The browser's Geolocation is attached automatically with
  its accuracy. If the permission is refused or the device has no fix, the
  alert goes out anyway and says "location unavailable" - never block the
  alert on the location.
- **Recipients.** The trusted contacts (`emergency_contacts`), the groups
  the person chooses, and the responders. The escalation timers stay in
  the settings registry; the sender sees the next step and the time left
  on the ladder.

### 3.3 The receiving side

- **A pinned SOS card at the top of the conversation** with the three
  answers the prompt asks for: **I'm responding**, **Can't help**, **Call
  them**. "Call them" opens the dialler with the sender's number; "I'm
  responding" writes an `emergency_acknowledgements` row and puts the
  responder on the responder list of the event.
- **A dedicated SOS thread**, created with the sender and the responders,
  so the people who are coming can talk to each other. The group chat
  module already does private groups, members and messages: reuse it
  rather than inventing a second messaging system.
- **Live status for the sender**: notified, seen, responding, on the way,
  and the ETA when a responder shares one. The responder states already
  exist (`emergency_responders.status` carries `invited`, `accepted`,
  `en_route`, `on_scene`, `stood_down`); what is missing is that the
  sender ever sees them. Every state change is a notification, and the
  sender's screen follows them.
- **The responder can share their position** while they are on the way.
  `emergency_location_history` already holds the positions and the sender
  already reports their own through
  `POST /api/v1/emergency/{id}/location`; the responder needs the same
  path and the sender needs to see it.

### 3.4 The response network

- **Roles.** Trusted contacts, community responders (volunteers) and
  verified responders (private ambulances, clinics, security or
  neighbourhood watch, church and mosque groups, fire and rescue
  volunteers). `emergency_volunteers.volunteer_type` and
  `is_verified` already exist; add the approval screen for the
  administrator, the badge on the profile, and the verification history.
- **Availability.** A responder goes on and off duty, states the area they
  cover and the kinds of emergency they handle. Store the place they are
  and the area they cover on the volunteer row, with an index on the
  coordinates.
- **Nearby matching that is real.** When the location is known, match the
  responders inside a radius that starts at 1 km and widens to 3 km and
  then 5 km as nobody answers. Use a bounding box on the indexed
  coordinates first and the Haversine distance second, so the query is
  cheap on shared hosting. The distance and the direction that
  `emergency_responders` stores must be the real ones.
- **The escalation order.** Trusted contacts, then the nearby community
  responders, then the verified responders, then the duty moderator. The
  existing community, LGA and state coordinator layers stay where they
  are: they are the governance feature and they keep their own timings.

### 3.5 The local emergency directory

- A table of working numbers per area (ward, LGA, city): private
  ambulances, hospitals, police divisions, fire stations, security firms.
- Each entry has tap-to-call and tap-to-WhatsApp, the date it was last
  verified, and a "this number did not work" button that flags it for the
  administrator - the directory cleans itself.
- The directory appears **right after the SOS is sent**, so the person can
  call in parallel while the alert is going out. It must also be reachable
  without sending anything, because a phone with no data still has a
  dialler.

### 3.6 Request Support (the feature that already exists, made whole)

- The form keeps what it has (category, title, details, urgency, items,
  location, phone) and gains: a **picture or a voice note**, the
  **audience** (trusted contacts, chosen groups, or the community feed)
  and the **visibility** (public or anonymous - an anonymous request must
  not carry the name of the person who made it anywhere the responder can
  read it).
- A responder can **offer help**, **comment**, or **contribute coins**
  through the existing wallet - the same double-entry ledger and the same
  unlock machinery the paid groups use - so a contribution is a real
  movement of money with its two sides, not a number on a screen.
- The requester marks the request **Fulfilled** and can post a
  **thank-you**.
- Moderation: the report button, the administrator's approval option and
  the anti-scam checks that the rest of the platform already uses.

### 3.7 Resilience and the truth

- **Low data.** Small payloads, no map loaded unless the person asks for
  one, the coordinates sent as a number and a link.
- **A queue when the connection drops.** The alert is queued and sent
  when the network comes back, and the screen says plainly "the alert has
  not gone out yet" with the direct-call fallback next to it.
- **Expectations.** The copy says: "This alerts people on this platform.
  Response depends on who is nearby and online." The number of responders
  available in the user's area is shown **before** it is needed, and the
  onboarding asks the new user to add trusted contacts.

### 3.8 Anti-abuse and administration

- Keep the rule that one person has one active emergency.
- Rate limits per layer, an admin switch to restrict the SOS for a user
  or a group, the full log of every alert, a report for a false alarm
  that sets the status `false_alarm`, and a **test mode** that sends a
  clearly labelled test alert to the person's own contacts.

---

## 4. The data model

Only what is missing; the thirteen tables above stay as they are.

- `emergency_volunteers`: add `latitude`, `longitude`, `accuracy_meters`,
  `service_area`, `is_on_duty`, `handled_types`, `availability_updated_at`,
  `verified_note`. Index on the coordinates.
- `emergency_events`: add `alert_mode` (audio / text / audio_text /
  silent), `is_test`, `recipients_audience`, `conversation_id`,
  `outcome_note`, `follow_up_sent_at`, `reported_false_alarm_at`.
- `emergency_requests`: add `visibility`, `audience`, `is_anonymous`,
  `media_id`, `status` (add `fulfilled`), `fulfilled_at`, `thank_you`,
  `contributed_units`.
- `emergency_responders`: add `eta_minutes`, `shared_location`,
  `cannot_help_note`, `en_route_at`, `on_scene_at`.
- New: `emergency_directory` (name, kind, phone, whatsapp, area, last
  verified, report count), `emergency_directory_reports`,
  `emergency_test_alerts` is not needed - a test is an event with
  `is_test = 1`.
- Migration `sql/migrations/015_sos_response_network.sql` and
  `sql/migrations/015_sos_response_network.sqlite.sql`, plus
  `sql/schema.mysql.sql`, `sql/schema.sqlite.sql` and the seed.

## 5. The endpoints

Stay under `/api/v1/emergency` and follow the existing style of
`emergency.routes.php` (feature flags on every route, static paths
before parameterised ones):

- `POST /api/v1/emergency/activate` - the mode, the chips, the note, the
  recipients and the test flag.
- `POST /api/v1/emergency/{id}/respond` - I'm responding / Can't help /
  Call them.
- `POST /api/v1/emergency/{id}/status` - on the way, arrived, ETA.
- `POST /api/v1/emergency/{id}/location` - the responder shares a
  position (the sender's own position already exists).
- `POST /api/v1/emergency/{id}/resolve`, `/{id}/false-alarm`,
  `/{id}/follow-up`.
- `POST /api/v1/emergency/volunteers/duty`, `/volunteers/location`,
  `/volunteers/{id}/verify` (administrator),
  `GET /api/v1/emergency/volunteers/nearby`.
- `GET /api/v1/emergency/directory?area=...`, `POST
  /api/v1/emergency/directory/{id}/report`, and the administrator's CRUD.
- `GET /api/v1/emergency/coverage` - how many responders are on duty in
  the user's area, for the copy that says it before it is needed.
- `POST /api/v1/emergency/requests/{id}/contribute`, `/{id}/fulfil`,
  `/{id}/thank-you`, `GET /api/v1/emergency/requests/feed`.
- `GET /api/v1/admin/emergency/report` - response time, acknowledgement
  rate and unanswered alerts per area.

Add the hand-written blocks for every new path to
`docs/openapi_details.php` and regenerate `docs/openapi.yaml` with
`php scripts/generate_openapi.php`.

## 6. The screens

- `public/assets/js/views/emergency.js` - the two tabs, the hold button
  with its ring, the mode picker, the situation chips, the recipient
  picker, the directory that appears after the send, the live status of
  the sender, the coverage number.
- `public/assets/js/views/chats.js` - the pinned SOS card with the three
  answers.
- The incoming-call ring in `public/assets/js/calls.js` (a Web Audio
  oscillator) is the pattern to copy for the loud alert on the recipient's
  device; the vibration API and the PWA manifest are the pattern for the
  vibration.
- `public/assets/css/app.css` - every new class needs its rule (the
  csscheck will say so). Mobile first, high contrast, usable with one
  thumb, and the SOS button big enough to hit in the dark.
- `docs/PROTOTYPE/index.html` - the prototype gets the two tabs as well,
  because the prototype is the specification.

## 7. The limits to state in the user guide

- Web push needs the permission of the browser, the service worker, and
  an open socket. If the operating system has killed the app, the push
  arrives late or not at all. The guide must say this in plain words.
- There is no SMS on this hosting: the contact is called instead, and the
  delivery log says so.
- The alert reaches people on this platform. It is not a call to the
  police and it is not an ambulance.
- `setSinkId` and other Chromium-only pieces do not apply here, but the
  geolocation permission does, and a phone that refuses it still sends the
  alert.

## 8. What is delivered

1. The migrations, the schema and the seed.
2. The endpoints, with the OpenAPI blocks and the regenerated YAML.
3. The screens, in the app and in the prototype.
4. The tests:
   - a new group in `tests/run.php` for the new behaviour (the modes, the
     responder matching with real distances, the directory, the request
     visibility, the false alarm, the test alert);
   - browser checks in `tests/browser.py` for the two tabs, the hold
     button, the pinned card and the status line;
   - `php tests/run.php` and `python3 tests/browser.py` green on
     **SQLite and MariaDB**; `tests/jscheck.py`, `tests/csscheck.py`,
     `tests/sqlcheck.py`, `tests/yamlcheck.py` and `tests/guards.php`
     green.
5. The documentation: a new section in `docs/CHANGES.md` (the sixth
   wave, with the before-and-after table), new entries in
   `docs/TEST_CHECKLIST.md` for the manual acceptance of the SOS, the
   README rows for SOS and Request Support, and the note on the limits of
   the browser push.
6. The delivery: `sh scripts/package.sh` for `jiso.zip`, a changes
   archive, and a verification from a clean extraction (install, the
   suites, the static checks).

## 9. Where the code went its own way

The brief above is the specification. This is the list of the places
where the implementation had to differ from it, and why.

1. **The phone of the sender.** The brief asks that the third answer
   opens the dialler with the number of the sender. The number was not
   on the event, and putting it there for everybody would have published
   it. The event now carries `owner_phone`, and the server fills it only
   for the people who may call: the ones who were told, the responders
   and the coordinators.
2. **The position of the responder.** `POST
   /api/v1/emergency/{id}/location` is the **sender own** position and it
   stays that way. The responder needed a path of their own, `POST
   /api/v1/emergency/{id}/share-location`, because the two people have
   different rights on the event.
3. **The follow-up and the thank-you.** `/{id}/follow-up` and
   `/{id}/thank-you` were not built as endpoints. The follow-up is the
   server writing to the people 24 hours later (`sendFollowUps()`, run
   by the cron job), and the thank-you travels with the fulfilment of
   the request (`POST /api/v1/emergency/requests/{id}/fulfil`), because
   a thank-you without the fulfilment would be a half-written state.
4. **The feed of the requests.** `GET /api/v1/emergency/requests/feed`
   was not built. The community audience publishes the request into the
   feed that already exists, so a second feed would have put the same
   request in two places. The audience is on the request itself
   (`audience: community`).
5. **The verification of a responder.** The brief writes
   `/api/v1/emergency/volunteers/{id}/verify`; it is
   `/api/v1/admin/emergency/volunteers/{id}/verify`, because verifying a
   responder is an administrative act and it belongs to the permission
   it uses.
6. **The badge of a responder.** It is a badge of its own
   (`verified_responder` in `user_badges`) and it does **not** touch the
   `badge_colour` of the user, which belongs to the identity
   verification. The first run on MariaDB found this: the identity
   column is a `VARCHAR(10)` and MariaDB refused the badge where SQLite
   had quietly accepted it.
7. **Who may answer an alert.** A person who **received** the alert may
   answer it. Without this the emergency contacts could read the alert
   and not answer it, which would have made the three answers useless
   for the people the alert is sent to. The delivery log is the list of
   the recipients.
8. **The pinned card needed one new path.** The chat asks
   `GET /api/v1/emergency/thread/{conversationId}` for the alert of a
   conversation. It answers with nothing when the conversation carries no
   emergency, because the chat asks it for every conversation it opens.
9. **The browser subscription has a table of its own.** The token of a
   native app is `VARCHAR(255)` and a browser subscription is longer than
   that, so the subscriptions live in `push_subscriptions` and the
   client posts them to `POST /api/v1/push/subscribe`.
10. **The loud alert on the device of the recipient was not built.**
    There is no Web Audio in the browser code of this platform, and a
    sound that plays while the app is closed is what the browser push is
    for - and the push needs the keys and the service worker of the
    deployment. The recipient gets the in-app alert and the push; the app
    does not claim a siren it cannot play.
11. **The directory is empty in the installation.** A made-up emergency
    number is more dangerous than a missing one, so the administrator
    fills it.

---
## 10. The house tone

The person using this screen may be frightened, hurt, or in danger. Big
targets, no small print, no jargon, no cheerful wording during an
emergency, and a clear statement of who was told and who answered. The
app never promises a rescue it cannot deliver.
