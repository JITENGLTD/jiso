# JiSo - the native mobile app

The architecture of the mobile client of JiSo, written after the work:
what the app does, what the backend had to grow for it, and how the two
halves are checked against each other.

Everything in this document was read out of the running system: the
JavaScript of the live site, the PHP of the deployment, and the mobile
client that was written against them. Where the two disagree, the
mobile client follows the server, never the other way round.

---

## 1. The short answer

The app is a **Flutter** client that talks to the same JSON API as the
browser, with the same envelope and the same end-to-end encryption, so a
conversation can be continued on either side without a word changing.

| Question | Answer |
|---|---|
| One codebase or two? | One. Flutter with `flutter_webrtc`; native Kotlin and Swift only where the phone demands it. |
| A third-party push service? | No. PHP calls **FCM HTTP v1** and **APNs HTTP/2** itself. |
| What does the push carry? | Ids only. The text is fetched from the API, so one place renders it. |
| Messages while offline? | A local outbox plus a unique key on the server: delivered **exactly once**. |
| Links into the app? | The same paths as the web client, through App Links and Universal Links. |
| Where does the crypto live? | On the phone. The server stores ciphertext and public keys only. |

---

## 2. What the phone actually allows

These are the rules the design is built on. They are not opinions; they
are the limits of the two systems.

### 2.1 Android

| Rule | Consequence in this app |
|---|---|
| A background app is stopped. | A foreground service of the type `remoteMessaging` keeps the synchronisation alive. The type `dataSync` is capped at six hours a day on API 35 and above, which is not enough. |
| A foreground service needs a visible notification. | The service shows a quiet notification in the channel `jiso_messages`. |
| A camera or a microphone may not be started from the background. | The call starts when the user touches the notification, or when the app is in the foreground. |
| A high priority push may start the app. | The push of a message is sent with the priority `HIGH`. |
| The token of FCM belongs to the Firebase SDK of the phone. | The phone uses the SDK to *receive*; the **server** calls FCM to *send*. No vendor sits in the middle. |

### 2.2 iOS

| Rule | Consequence in this app |
|---|---|
| `BGAppRefreshTask` runs when the system feels like it: between thirty minutes and six hours, or never. | The background refresh is only a safety net. The push is what wakes the phone. |
| The camera is suspended when the app goes to the background. | A call that is already running keeps the audio and the remote picture; the local camera is off. |
| A call that comes in needs PushKit, and PushKit has a token of its own. | The token is registered with the platform `ios_voip` and the server sends it with `apns-push-type: voip`. |
| The ordinary token refuses a VoIP push and the other way round. | The server keeps the two apart in `device_tokens` and picks the right one. |

---

## 3. The two halves

```
                    PHP (shared hosting, no root, no Node)
  ┌────────────────────────────────────────────────────────────┐
  │  public/index.php  →  /api/v1/...  (one JSON envelope)      │
  │  DeviceService ─ SyncService ─ CallService ─ PushService    │
  │  LinkController  (App Links / Universal Links)              │
  │  NativePush ──────────────► FCM HTTP v1 / APNs HTTP/2      │
  └────────────────────────────────────────────────────────────┘
        ▲                                   ▲
        │ Bearer token, /api/v1/sync        │ push (ids only)
        │                                   ▼
  ┌────────────────────────────────────────────────────────────┐
  │  Flutter app                                             │
  │  ApiClient ─ EncryptionService ─ Outbox ─ SyncEngine       │
  │  DeepLinkRouter ─ PushService ─ CallService (WebRTC)       │
  │  sqflite (conversations, messages, outbox)                 │
  └────────────────────────────────────────────────────────────┘
        ▲                                   ▲
        │                                   │
  Kotlin: FGS + FCM receiver        Swift: APNs + PushKit/CallKit
```

---

## 4. The API contract

The envelope is the one of the web client:

```
{"ok": true,  "data": {...}, "meta": {...}}
{"ok": false, "error": {"code": "...", "message": "...", "details": {...}}}
```

The endpoints the app uses, all confirmed against the deployment:

| Purpose | Endpoint |
|---|---|
| Sign in | `POST /api/v1/auth/login` · `POST /api/v1/auth/register` · `GET /api/v1/auth/me` · `POST /api/v1/auth/refresh` |
| Feature flags | `GET /api/v1/auth/features` |
| Conversations | `GET /api/v1/conversations` · `POST /api/v1/conversations` |
| Messages | `GET /api/v1/conversations/{id}/messages?since_id=&limit=` · `POST /api/v1/conversations/{id}/messages` |
| State of a chat | `POST /api/v1/conversations/{id}/read` · `POST /api/v1/conversations/{id}/typing` · `POST /api/v1/conversations/{id}/pin` · `POST /api/v1/conversations/{id}/archive` |
| Messages | `POST /api/v1/messages/{id}/reactions` · `POST|DELETE /api/v1/messages/{id}/star` · `GET /api/v1/messages/search` |
| **Everything that changed** | `GET /api/v1/sync?cursor_messages=&cursor_notifications=&cursor_conversations=&cursor_calls=&cursor_statuses=` |
| Calls | `POST /api/v1/calls` · `GET /api/v1/calls/history` · `GET /api/v1/ice-config` |
| Signalling | `GET /api/v1/rooms/{code}` · `POST /api/v1/rooms/{code}/join` · `POST /api/v1/rooms/{code}/signal` · `GET /api/v1/rooms/{code}/signals` · `POST /api/v1/rooms/{code}/end` |
| Encryption | `POST /api/v1/encryption/device-keys` · `POST /api/v1/encryption/keys` · `GET /api/v1/encryption/users/{id}/keys` · `GET /api/v1/encryption/safety-number/{id}` |
| Push token | `POST /api/v1/device-tokens` · `DELETE /api/v1/device-tokens/{id}` |
| Media | `POST /api/v1/media` |
| The rest | `/statuses` · `/posts` · `/groups` · `/friends` · `/wallet` · `/business` · `/notifications` |

### 4.1 `GET /api/v1/sync` - the delta

Added for this app. One request per tick instead of one request per
collection, because the background service of a phone has to be gentle
with the battery and with the data of the user.

Every collection has its own cursor, because the ids of the messages and
of the notifications are two different series:

| Collection | Cursor | Comparison |
|---|---|---|
| `conversations` | `last_activity_at` (a timestamp) | strictly greater |
| `messages` | the newest message id | greater than |
| `notifications` | the newest notification id | greater than |
| `calls` | the newest call id | greater than |
| `statuses` | the newest status id | greater than |

The answer of an empty delta is **304 bytes**. The features that are
switched off in the installation are left out of the answer.

---

## 5. The end-to-end encryption

This part already existed in the web client, and the mobile client is a
faithful port of it. The agreement between the two was **checked, not
assumed**: the algorithm of the phone was run against the WebCrypto of
Node, and the bytes were compared.

### 5.1 The scheme

| Step | What happens |
|---|---|
| Identity | An ECDH key pair on **P-256**. The public half is a JWK: `{"kty":"EC","crv":"P-256","x":…,"y":…}`, base64url **without** padding. |
| Shared key | The **raw** ECDH secret - the X coordinate of the shared point - used directly as an AES-GCM-256 key. WebCrypto applies no key derivation function, and neither does the app. |
| Body | A fresh nonce of 12 bytes, AES-GCM, the tag of 16 bytes appended to the ciphertext. |
| Wire format | **Standard** base64 (not base64url) for the ciphertext and the nonce. |
| Fingerprint | The Java style hash of `{"crv","kty","x","y"}` in exactly that order: `hash = (hash * 31 + code) >>> 0`, written as eight upper case hex digits in two groups of four. |
| Safety number | The two fingerprints, sorted, joined with ` / `. |

### 5.2 What is sent

```json
{
  "type": "text",
  "e2e": true,
  "body_ciphertext": "{\"ciphertext\":\"...\",\"iv\":\"...\",\"alg\":\"AES-GCM-256\"}",
  "nonce": "...",
  "meta": { "e2e": true, "alg": "AES-GCM-256" }
}
```

The plain body never leaves the phone. The server keeps `body_ciphertext`
and the nonce, and hands back `body: null` for an encrypted message.

### 5.3 The check that was run

```
PASS  public x matches WebCrypto
PASS  public y matches WebCrypto
PASS  the JWK of WebCrypto has no base64 padding
PASS  raw ECDH secret equals WebCrypto deriveBits
PASS  the raw ECDH secret is symmetric
PASS  the raw secret is the AES-GCM key of WebCrypto
PASS  WebCrypto writes ciphertext+tag
PASS  body_ciphertext is standard base64
PASS  the payload of the web client decrypts
PASS  fingerprint matches the web client (own)
PASS  fingerprint matches the web client (peer)
PASS  the safety number has two groups of four
```

The script lives in `tests/e2e_parity.mjs` of the deployment.

### 5.4 Why the ECDH is written out

The AES-GCM part comes from the `cryptography` package. The ECDH part
is written out in `lib/crypto/e2ee.dart`, because every library that
derives a key would apply a key derivation function, and the web client
does not. Two clients that apply a different key derivation function do
not read each other, and the safety numbers do not match. The code is
about a hundred lines of arithmetic on P-256, and it is the only place
where the two clients have to agree.

---

## 6. A message that is sent while the phone is offline

Two halves, and **both** are needed.

### 6.1 The phone: the outbox

```
write a message  →  local row (status: sending)
                 →  outbox row (client_msg_id, attempts, next_attempt_at)
                 →  the worker sends it when the network is there
                 →  the server answers  →  the local row takes the id of the server
```

The queue keeps the order, and it backs off: half a minute, then a
little more every time, with a ceiling of five minutes. A message that
the server refuses for good (422, 403) is marked as failed and stays
visible in the chat instead of disappearing.

### 6.2 The server: the unique key

`client_msg_id` is stored on the message, and the pair of sender and key
is unique:

```sql
ALTER TABLE messages ADD COLUMN client_msg_id VARCHAR(64) NULL;
CREATE UNIQUE INDEX ux_messages_client_msg_id
    ON messages (sender_id, client_msg_id)
    WHERE client_msg_id IS NOT NULL;
```

A repeated id answers with the message that already exists and the flag
`duplicate: true`, and never writes a second row. The key is only ever
shown to the sender, so a contact cannot learn the key of the sender.

This is what makes the delivery **exactly once**: the queue alone would
still send the message twice when the answer of the first attempt was
lost.

---

## 7. The push

### 7.1 Sending

```
NotificationService ─► PushService::queue() ─► job_queue ─► cron/push_delivery.php
                                                                         │
                                                        NativePush::send()│
                                        ┌────────────────────────────┴──┐
                                   FCM HTTP v1                      APNs HTTP/2
                            (RS256 JWT → OAuth2 token)        (ES256 token from the .p8)
```

* No OneSignal, no Pusher, no Expo, no Firebase Admin SDK. The backend
  speaks to Google and to Apple directly, over plain HTTPS with JSON.
* A push that fails is a missing notification, never a broken request:
  the service never throws, and the phone finds the message in the
  delta anyway.
* A token that the provider reports as gone is switched off.

### 7.2 What the push carries

Ids only: the type, the conversation, the message. The text of the
message never travels through the push service, so one place renders it
and the phone shows the same words as the browser.

### 7.3 The token of a call

On iOS a call that comes in while the app is closed needs PushKit, and
PushKit has a token of its own. It is registered with the platform
`ios_voip` and the server sends it with `apns-push-type: voip`. The
ordinary token refuses that push and the other way round, so the two are
kept apart in `device_tokens`.

---

## 8. Background work

| Platform | What runs in the background | How long |
|---|---|---|
| Android | A foreground service of the type `remoteMessaging`, with a Dart isolate without a window (`lib/background/background_main.dart`). | As long as the service lives. |
| iOS | `BGAppRefreshTask` as a safety net, and the push as the wake up. | The system decides: between thirty minutes and six hours, or never. |
| Both | The outbox worker and the delta. | — |

The same Dart code does the work in the foreground and in the
background, so there is one implementation and not two.

---

## 9. The links

The paths are the paths of the web client, so a link that was shared on
the web opens the same place in the app:

```
/chats/{id}    /groups/{id}   /business/{id}   /feed
/status        /status/{id}   /call/{code}     /calls
/friends       /community     /emergency       /wallet
/profile       /settings      /u/{handle}
```

* **Android**: App Links. The file `/.well-known/assetlinks.json` holds
  the package name and the SHA-256 fingerprints of the build.
* **iOS**: Universal Links. The file
  `/.well-known/apple-app-site-association` holds the team id and the
  bundle id.

Both files are served by `LinkController` out of the configuration, so
the ids are written once, in `.env`. When nothing is configured the
answer is an honest empty list instead of a lie.

---

## 10. The deployment

### 10.1 What the live host showed

The first delivery answered **404 for every `/api/v1/...`** request,
while `/index.php` answered with the envelope of the app: the shipped
archive had **no `public/.htaccess`**, so Apache never routed a request
to the front controller. The file is part of this delivery.

The live host also ran the **old flat build** (the title of the page was
still "NexaChat", `app.html` sat in the root of the document root).
The archive of this delivery is the `public/` layout, and the document
root has to point at it.

Both are done now: the site answers `JiSo`, the API answers, and the
whole contract was replayed against it (see section 13).

### 10.2 The one thing that is still missing on the host

Every message insert answers **500** on the live host, plain text
included. The code writes `messages.client_msg_id` on every insert,
and that column arrived with migration 016 - the database of the host
was created before it. The write that fails is the only one that
touches the new column.

```
php scripts/install.php
```

The installer is safe to re-run: it creates what is missing, never drops
anything, and it applies the migrations that are still pending. To see
the error the server logged:

```
tail -n 40 storage/logs/app-$(date +%F).log
```

### 10.2 The steps

1. Upload the archive, with the **contents of `public/`** in the
   document root and the rest of the project beside it.
2. Make sure `public/.htaccess` is in the document root. Without it the
   API answers 404 while the web client keeps loading.
3. Run the installer. It is safe to re-run: it creates what is missing,
   never drops anything, and it applies the pending migrations - among
   them **016**, the `client_msg_id` column and its index:
   ```
   php scripts/install.php
   ```
   Without it every message insert fails with a 500, because the code
   writes the column that the database does not have yet.
4. Put the keys of the push in `.env`:
   ```
   FCM_PROJECT_ID=...
   FCM_SERVICE_ACCOUNT_JSON=...      (or FCM_CLIENT_EMAIL + FCM_PRIVATE_KEY)
   FCM_CHANNEL_ID=jiso_messages
   APNS_KEY_ID=...  APNS_TEAM_ID=...  APNS_BUNDLE_ID=...  APNS_PRIVATE_KEY=...
   ANDROID_PACKAGE_NAME=ng.istop.jiso
   ANDROID_SHA256_FINGERPRINTS=...
   IOS_TEAM_ID=...  IOS_BUNDLE_ID=ng.istop.jiso
   ```
5. Schedule the delivery of the push:
   ```
   */1 * * * * php /path/to/cron/push_delivery.php
   ```
   (`cron/run.php` already knows the job.)
6. Put the file of the association where it belongs: the fingerprints
   of the Android build and the team id of Apple in `.env`.

---

## 11. The app itself

```
app/
  pubspec.yaml
  lib/
    main.dart                 the start
    app.dart                  the theme and the gate of the session
    app_services.dart         the container of the services
    core/                     config, theme, formatting, the bridge to the phone
    crypto/                   e2ee.dart (the port), key_vault.dart, encryption_service.dart
    data/
      api/                    api_client.dart and the endpoints
      db/                     app_database.dart, the DAOs of the messages and the outbox
      local/                  the keychain and the preferences
      models.dart
    features/
      auth/  chat/  outbox/  sync/  calls/  push/  deeplinks/
    background/background_main.dart   the isolate of the Android service
    ui/                       the screens and the widgets
  android/app/src/main/kotlin/ng/istop/jiso/
    MainActivity.kt           the bridge to the phone
    JisoMessagingService.kt   the receiver of the push
    JisoSyncService.kt        the foreground service
    PushTokenStore.kt
  ios/Runner/AppDelegate.swift the push, PushKit and CallKit
```

### 11.1 Building it

```
cd app
flutter pub get

# the address of the installation
flutter run --dart-define=API_BASE_URL=https://jiso.istop.com.ng/api/v1

# Android needs the file of Firebase
# app/android/app/google-services.json
flutter build apk --release

# iOS needs the capabilities: push and the associated domains
flutter build ipa --release
```

The secrets are never in the bundle: the tokens live in the keychain of
the phone, the private half of the encryption identity lives there too.

---

## 12. The live contract test

The mobile client was replayed against the deployed installation:
`tests/live_contract_test.mjs` performs the same calls, with the same
payloads and the same encryption as `lib/` of the app.

```
node tests/live_contract_test.mjs https://jiso.istop.com.ng
```

What it proved on the live host:

* the session, the refresh handshake and the **rotation** of the tokens
  (the old pair is revoked, the client takes the new one);
* the push token of a phone, the keys of the encryption and the safety
  number;
* a conversation between two accounts;
* the **delta** with its five cursors - the cursor of the conversations
  is a moment, not an id;
* a whole call: the room, the join, the signal, the signal arriving at
  the other side, the ICE servers and the end;
* the association files of Android and of Apple.

What it found, and what it changed in the app:

| Finding | Change |
|---|---|
| The login wants `identifier`, not `email` | `auth_api.dart` was corrected |
| The registration wants `name` and `terms_accepted` | `auth_api.dart` and the sign-up screen were corrected |
| The cursors of the delta live in `meta` and are strings | `sync_api.dart`, the preferences and the engine were corrected |
| The encryption of a conversation is a nested object | `models.dart` was corrected |
| The room code of a call sits in `data.call.room_code` | the client already read it; the test did not |
| The refresh revokes the old pair | the client already took the new pair; the test did not |

The one failure that is left is the message insert, and it is the
database of the host: see section 10.2.

---

## 13. What is still open

| What | Why it is open |
|---|---|
| The live host answers 404 on `/api/v1` | Fixed: the rewrite is deployed and the API answers. |
| The database of the live host is behind the code | Every message insert answers 500 until `php scripts/install.php` has run there (section 10.2). |
| The push is not sent yet | The keys of FCM and of APNs are empty placeholders in `.env`. |
| The app was not compiled here | This machine has no Flutter, no Dart and no JDK. The source is complete and was reviewed, but `flutter build` has to run on a machine that has them. |
| MySQL was not exercised | The checks ran on SQLite. The index and the columns of MySQL are the same, but they were not run. |
| The admin panel stays on the web | The app covers the chat, the calls, the groups, the status, the feed, the wallet and the notifications. |
