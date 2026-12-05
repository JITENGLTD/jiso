# JiSo Implementation Plan

## Executive Summary

The JiSo codebase is a comprehensive WhatsApp-style messaging platform with social features. The backend (PHP 8.1+, MySQL/SQLite) and frontend (vanilla ES modules, PWA) are largely implemented. The SRS.txt is empty; actual requirements are documented in README.md, DEPLOYMENT.md, TEST_CHECKLIST.md, and CONVENTIONS.md.

**Key finding**: The backend API and database schema cover all features listed in the README. The frontend has views for all major modules. However, **local draft recovery in the composer is missing** - the specific feature requested: "when a user is typing and mistakenly closes their browser, such text should be recovered when they resume (stored locally)".

The `CHANGES.md` documents 8 fixes made for local development (Items 1-8). **Do not alter these** - they are required for the local dev server to function.

---

## 1. Current State Assessment

### ✅ Fully Implemented (Backend + Frontend)
| Module | Backend | Frontend | Notes |
|--------|---------|----------|-------|
| Accounts (auth, profiles, contacts, blocks) | ✅ | ✅ | Login, register, password reset, email verification, phone OTP |
| Chat (1-on-1, groups, messages, reactions, replies, edit/delete, pins, stars, archive, mute, search, drafts*, scheduled, export) | ✅ | ✅ | *Backend draft API exists; frontend not connected |
| Media (upload, thumbnails, signed URLs, duplicate detection, quotas) | ✅ | ✅ | GD re-encoding, perceptual hashing |
| Groups (roles, subgroups, media library, podcasts, paid membership) | ✅ | ✅ | |
| Broadcast (one-to-many as private chats) | ✅ | ✅ | |
| Status (text/image/video, 24h expiry, view list, mute) | ✅ | ✅ | |
| Feed (posts, comments, reactions, visibility, premium, explore) | ✅ | ✅ | |
| Calls (1-on-1 WebRTC, signalling, STUN/TURN, ICE restart, call log) | ✅ | ✅ | |
| Wallet (double-entry ledger, packages, webhooks, withdrawals, trades, tips, commissions, referrals) | ✅ | ✅ | |
| Premium (priced profiles/posts/bundles/groups, unlocks, watermarks, analytics) | ✅ | ✅ | |
| Origin (hashes, fingerprints, reshare links, disputes, similarity, /quote) | ✅ | ✅ | |
| Safety (reports, admin queue, moderation, appeals, audit log) | ✅ | ✅ | |
| Legal (versioned pages, restore-default, forced re-acceptance, help centre) | ✅ | ✅ | |
| **Admin panel (core)** | ✅ | ⚠️ **Partial** | Backend complete (15 sections), frontend only 8/15 tabs |

### ⚠️ Partially Implemented / Missing

| Item | Status | Location | Description |
|------|--------|----------|-------------|
| **Local composer draft recovery** | ❌ Missing | `public/assets/js/views/chats.js` | User types in composer → closes browser → text lost. Backend draft API exists but frontend doesn't use it for local recovery. |
| Message draft sync (server) | ⚠️ Backend only | `ChatController::getDraft/putDraft/deleteDraft` | Server endpoints exist + `message_drafts` table, but frontend doesn't call them. |
| PWA offline message queue | ❌ Missing | `public/sw.js`, `public/assets/js/app.js` | Service worker caches shell; no offline message queue for sending when back online. |
| Push notifications (Web Push) | ❌ Missing | `src/Domain/Notifications/PushService.php` | Service exists but no VAPID keys config, no subscription UI in frontend. |
| E2E key verification UI | ⚠️ Backend only | `EncryptionController`, `crypto.js` | Safety number comparison exists in crypto but no UI to verify contacts. |
| Chat search (full-text) | ⚠️ Basic only | `SearchService`, `chat.routes.php` | Uses LIKE queries; no full-text index on `messages.body`. |
| Message translation | ❌ Missing | Not in codebase | Not mentioned in README but common in modern chat apps. |
| Threaded replies UI | ⚠️ Basic only | `chats.js` | Quote preview exists but no thread view / "X replies" expand. |
| Message scheduling UI | ⚠️ Backend only | `ChatController::listScheduled/createScheduled/deleteScheduled` | No frontend form to schedule messages. |
| **Admin panel - full frontend coverage** | ⚠️ **Partial** | `public/assets/js/views/admin.js` | Backend has 15 sections; frontend only implements 8 tabs (overview, users, flags, settings, reports, analytics, audit, calls). Missing: rooms, flag overrides, report actions/appeals, disputes, content moderation, withdrawals, wallets, announcements, analytics export, cron. |

---

## 2. Priority Implementation Plan

### Phase 1: Local Composer Draft Recovery (Highest Priority - User Request)

**Goal**: When user types in chat composer and accidentally closes browser/tab, the unsent text is recovered when they reopen the conversation.

**Approach**: Use `localStorage` per-conversation for instant local recovery (no network needed). Optionally sync to server draft API for multi-device support.

#### 2.1 Implementation Details

**File to modify**: `public/assets/js/views/chats.js`

**Changes needed**:

1. **Add localStorage key convention**: `jiso.draft.{conversationId}`
2. **On composer input**: Debounced save to localStorage (include `replyTo` state)
3. **On conversation open**: Restore from localStorage if present
4. **On message send success**: Clear localStorage draft
5. **On "cancel reply"**: Clear reply-specific draft portion
6. **Optional**: Background sync to server draft API (`PUT /api/v1/conversations/{id}/draft`) for multi-device

**Data structure**:
```javascript
{
  body: string,           // composer text
  replyToId: number|null, // message being replied to
  updatedAt: number       // timestamp for conflict resolution
}
```

**Integration points in `chats.js`**:
- `renderComposer()` - restore draft on mount
- `composerInput.addEventListener('input')` - save draft (debounced)
- `sendMessage()` - clear draft on success
- `openConversation()` - load draft when switching conversations
- `state.replyTo` changes - update draft

#### 2.2 Acceptance Criteria
- [ ] Type in composer, close tab, reopen → text restored
- [ ] Type in composer, refresh page → text restored
- [ ] Type in composer, navigate to another conversation and back → text restored
- [ ] Send message → draft cleared
- [ ] Start reply, type, cancel reply → draft cleared
- [ ] Draft persists across browser restarts

---

### Phase 2: Admin Panel Frontend Completion

**Goal**: Complete the admin console UI to match the backend's 15 sections. Currently only 8 of 15 tabs are implemented.

**Files to modify**:
- `public/assets/js/views/admin.js` - add missing renderers and tabs
- `public/assets/js/ui.js` - add any missing UI components (modals, forms)

**Missing sections to implement** (backend endpoints exist):

| Section | Backend Endpoints | UI Needed |
|---------|-------------------|-----------|
| **Rooms** | `GET /admin/rooms`, `POST /admin/rooms/{id}/end` | List active call rooms, "End call" button |
| **Flag Overrides** | `GET/POST/DELETE /admin/flags/{key}/overrides` | Per-user/group allowlist management modal |
| **Report Actions** | `GET /admin/reports/{id}`, `POST /admin/reports/{id}/actions`, `POST /admin/reports/{id}/resolve` | Report detail modal, action dropdown (warn/mute/ban/remove), resolve form |
| **Appeals** | `GET /admin/appeals`, `POST /admin/appeals/{id}/review` | Appeals queue tab, review modal (approve/reject) |
| **Disputes** | `GET /admin/disputes`, `POST /admin/disputes/{id}/resolve` | Disputes list, resolve modal (transfer/reject ownership) |
| **Content Moderation** | `GET/DELETE /admin/posts`, `GET/DELETE /admin/comments`, `GET/DELETE /admin/groups` | Tabs for posts/comments/groups with delete actions |
| **Withdrawals** | `GET /admin/withdrawals`, `POST /admin/withdrawals/{id}/review` | Withdrawals queue, approve/reject modal |
| **Wallets** | `GET /admin/wallets`, `POST /admin/wallets/{userId}/freeze` | Wallet list, freeze/unfreeze toggle with reason |
| **Announcements** | `POST/GET/DELETE /admin/announcements` | Create announcement form, list with delete |
| **Analytics Export** | `GET /admin/analytics/export` | "Export CSV" button on analytics tab |
| **Cron Status** | `GET /admin/cron` | Cron job status display (last run, next run, health) |

**Implementation approach**:
1. Extend `TABS` array in `admin.js` with missing keys
2. Add renderers to `RENDERERS` object for each section
3. Reuse existing patterns: tables for lists, modals for actions, `openSheet` for forms
4. Respect role permissions: moderators see subset (reports, appeals, content, rooms, calls, audit); super_admin sees all

**Acceptance Criteria**:
- [ ] All 15 backend sections have working frontend tabs
- [ ] Moderator role sees only permitted tabs (no settings/flags/roles/announcements)
- [ ] Report actions enforce moderator vs super_admin action restrictions
- [ ] Flag overrides UI allows adding/removing user/group allowlist entries
- [ ] Announcements CRUD works end-to-end
- [ ] Analytics export downloads CSV
- [ ] Cron status shows last/next run times

---

### Phase 3: Server Draft Sync (Multi-Device Support)

**Goal**: Sync composer drafts to server so they're available on other devices.

**Files to modify**:
- `public/assets/js/views/chats.js` - add sync logic
- `public/assets/js/api.js` - ensure draft endpoints are callable

**Implementation**:
- On draft save (debounced), also `PUT /api/v1/conversations/{id}/draft` (feature flag `chat.drafts`)
- On conversation open, fetch server draft (`GET /api/v1/conversations/{id}/draft`) and merge with local (latest `updatedAt` wins)
- On send success, `DELETE /api/v1/conversations/{id}/draft`

**Acceptance Criteria**:
- [ ] Draft typed on Device A appears on Device B when opening same conversation
- [ ] Conflict resolution: latest `updatedAt` wins
- [ ] Server draft cleared when message sent from any device

---

### Phase 4: PWA Offline Message Queue

**Goal**: Allow composing/sending messages offline; queue and send when online.

**Files to modify**:
- `public/sw.js` - add background sync for messages
- `public/assets/js/app.js` - register sync on online event
- `public/assets/js/api.js` - queue failed requests
- `public/assets/js/views/chats.js` - integrate with queue

**Implementation**:
1. In `api.js`, failed requests due to offline → store in IndexedDB queue
2. In `sw.js`, listen for `sync` event (background sync API)
3. On `online` event, trigger sync registration
4. Process queue: replay requests in order, handle conflicts

**Acceptance Criteria**:
- [ ] Compose message offline → shows "pending" indicator
- [ ] Go online → message sent automatically
- [ ] Multiple offline messages → sent in order
- [ ] Failed send (e.g., 401) → re-auth then retry

---

### Phase 4: Push Notifications (Web Push)

**Goal**: Receive notifications when app is closed/backgrounded.

**Files to modify**:
- `src/Domain/Notifications/PushService.php` - add VAPID key generation/config
- `config/config.php` - add VAPID keys
- `public/assets/js/app.js` - request permission, subscribe
- `public/assets/js/api.js` - send subscription to server
- `public/sw.js` - handle push events

**Implementation**:
1. Generate VAPID keys (one-time): `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"`
2. Add to `.env`: `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT`
3. Backend: `PushService::getVapidKeys()`, `subscribe()`, `send()`
4. Frontend: On sign-in, request notification permission, subscribe, send subscription to `/api/v1/notifications/subscribe`
5. Service worker: `push` event → show notification, `notificationclick` → focus/app open

**Acceptance Criteria**:
- [ ] User grants permission → subscription stored on server
- [ ] Message received while tab closed → OS notification appears
- [ ] Click notification → opens app to conversation
- [ ] Works on mobile (Android Chrome, iOS Safari 16.4+)

---

### Phase 5: E2E Key Verification UI

**Goal**: Allow users to verify safety numbers for true E2E trust.

**Files to modify**:
- `public/assets/js/views/chats.js` - add "Verify encryption" menu action
- `public/assets/js/crypto.js` - export `safetyNumber()` for UI
- `public/assets/js/ui.js` - add verification modal component

**Implementation**:
1. In conversation menu, add "Verify encryption" (requires `chat.e2e` feature)
2. Modal shows: contact name, QR code with safety number, 8-digit comparison
3. User compares with contact in person / video call
4. On match, mark contact as "verified" in localStorage
5. Show green shield with checkmark for verified contacts

**Acceptance Criteria**:
- [ ] "Verify encryption" appears in conversation menu for E2E chats
- [ ] Modal shows QR code + 8-digit safety number
- [ ] Verified contacts persist across sessions
- [ ] Shield icon shows verification status

---

### Phase 6: Message Scheduling UI

**Goal**: Frontend for scheduled messages (backend API exists).

**Files to modify**:
- `public/assets/js/views/chats.js` - add "Schedule message" action
- `public/assets/js/ui.js` - add date/time picker component

**Implementation**:
1. In composer actions (long-press send button or menu), add "Schedule message"
2. Date/time picker sheet → creates scheduled message via `POST /api/v1/conversations/{id}/scheduled-messages`
3. Show scheduled messages in conversation list (separate section or indicator)
4. Allow edit/cancel of scheduled messages

**Acceptance Criteria**:
- [ ] "Schedule message" accessible from composer
- [ ] Date/time picker works on mobile/desktop
- [ ] Scheduled message appears in conversation with clock icon
- [ ] Can cancel/edit before send time

---

### Phase 7: Full-Text Search Enhancement

**Goal**: Improve message search from LIKE to full-text.

**Files to modify**:
- `sql/schema.mysql.sql` - add FULLTEXT index on `messages.body`
- `src/Domain/Chat/SearchService.php` - use MATCH AGAINST
- `sql/schema.sqlite.sql` - add FTS5 virtual table for SQLite

**Implementation**:
1. MySQL: `ALTER TABLE messages ADD FULLTEXT KEY ft_body (body);`
2. SQLite: Create FTS5 table `messages_fts` synced via triggers
3. Update `SearchService::search()` to use full-text syntax
4. Handle fallback for older MySQL versions

**Acceptance Criteria**:
- [ ] Search returns relevant results faster
- [ ] Supports phrase search ("exact phrase")
- [ ] Works on both MySQL and SQLite

---

### Phase 8: Threaded Replies UI

**Goal**: Show "X replies" thread expansion like WhatsApp/Telegram.

**Files to modify**:
- `public/assets/js/views/chats.js` - add thread view
- `src/Domain/Chat/MessageService.php` - add `getThread()` method
- `api/v1/chat.routes.php` - add `GET /messages/{id}/thread`

**Implementation**:
1. Backend: `MessageService::getThread($messageId, $limit)` - fetch replies to a message
2. Frontend: On message with replies > 0, show "X replies" link
3. Click → open thread view (modal or inline) showing all replies
4. Thread view allows replying within thread

**Acceptance Criteria**:
- [ ] Messages with replies show "X replies"
- [ ] Click opens thread view with all replies
- [ ] Can reply within thread
- [ ] Back navigation returns to main conversation

---

## 3. Changes.md Compliance Note

The following changes documented in `CHANGES.md` were made for **local development only** and **must not be altered or reverted**:

| # | File | Change | Live Deploy? |
|---|------|--------|--------------|
| 1 | `src/Core/Request.php` | `query()` accepts zero arguments | ✅ Yes |
| 2 | `.env` | `APP_ENV=local`, `SESSION_SECURE_COOKIE=false` | 🚫 No (dev only) |
| 3 | `.env` | `APP_URL` = LAN IP | 🚫 No (dev only) |
| 4 | `src/Core/Security.php` | Skip HTTPS-only headers in local | 🚫 No (dev only) |
| 5 | `src/Core/Router.php` | Non-API errors serve app shell | ✅ Yes |
| 6 | `ChatController.php` | Accept `username`/`email` for new chat | ✅ Yes |
| 7 | `feed.js` | Visibility values corrected | ✅ Yes |
| 8 | `AuthController.php` | Terms acceptance from body | ✅ Yes |

**Files safe to deploy to production** (Items 1, 5, 6, 7, 8): These fix real bugs that exist on any deployment.
**Files to keep dev-only** (Items 2, 3): Never commit `.env`; manage production secrets separately.
**File safe but not required** (Item 4): Production code path unchanged; deploying is harmless.

---

## 4. Testing Strategy

For each phase, verify against `TEST_CHECKLIST.md` criteria:

| Phase | Related Test Checklist Items |
|-------|------------------------------|
| 1 (Local Draft) | A6 (polling), 2.1 (messaging), 2.2 (message operations) |
| 2 (Admin Panel) | A1 (feature flags), A17 (reports), A7 (groups), 4.1 (groups/broadcast), 4.3 (wallet), 4.4 (webhook) |
| 3 (Server Draft) | A5 (bearer token), 2.3 (polling behaviour) |
| 4 (Offline Queue) | A6, 2.3, 7 (shared-hosting limits) |
| 5 (Push) | A5, 5.1 (bearer token everywhere) |
| 6 (E2E Verify) | A15 (E2E), A16 (shield icons) |
| 7 (Scheduling) | 2.2 (message operations) |
| 8 (Search) | 2.2, A7 (groups/broadcast scale) |
| 9 (Threads) | 2.2 (replies) |

**Automated tests to run after each phase**:
```bash
php tests/run.php              # Full API suite (96 checks)
php tests/guards.php           # Security guards
php tests/yamlcheck.py         # OpenAPI validity
python3 tests/browser.py       # Browser suite (15 checks)
```

**Manual verification** per `TEST_CHECKLIST.md` sections 2-6.

---

## 5. Implementation Order & Dependencies

```
Phase 1 (Local Draft Recovery)     ← START HERE - Independent, high impact
    │
    ├── Phase 2 (Admin Panel Frontend)    ← Independent, high impact for admins
    │
    ├── Phase 3 (Server Draft Sync)       ← Requires Phase 1
    │
    ├── Phase 4 (Offline Queue)           ← Requires Phase 1 (uses same localStorage)
    │
    ├── Phase 5 (Push Notifications)      ← Independent (needs VAPID keys)
    │
    ├── Phase 6 (E2E Verification)        ← Independent (uses existing crypto.js)
    │
    ├── Phase 7 (Scheduling UI)           ← Independent (backend exists)
    │
    ├── Phase 8 (Full-Text Search)        ← Independent (schema + service)
    │
    └── Phase 9 (Threaded Replies)        ← Requires backend thread endpoint
```

---

## 6. Estimated Effort

| Phase | Files to Modify | Est. Hours | Risk |
|-------|-----------------|------------|------|
| 1 - Local Draft Recovery | `chats.js` (+ store.js for helpers) | 4-6 | Low |
| 2 - Admin Panel Frontend Completion | `admin.js`, `ui.js` | 8-10 | Low |
| 3 - Server Draft Sync | `chats.js`, `api.js` | 3-4 | Low |
| 4 - Offline Queue | `sw.js`, `app.js`, `api.js`, `chats.js` | 6-8 | Medium |
| 5 - Push Notifications | `PushService.php`, `config.php`, `app.js`, `sw.js`, `.env` | 6-8 | Medium |
| 6 - E2E Verification | `chats.js`, `crypto.js`, `ui.js` | 4-5 | Low |
| 7 - Scheduling UI | `chats.js`, `ui.js` | 3-4 | Low |
| 8 - Full-Text Search | `schema.mysql.sql`, `schema.sqlite.sql`, `SearchService.php` | 4-6 | Medium |
| 9 - Threaded Replies | `MessageService.php`, `chat.routes.php`, `chats.js` | 4-5 | Medium |

**Total**: ~42-56 hours for all phases. Phase 1 alone delivers the user's core request; Phase 2 completes the admin console.

---

## 7. Next Steps

1. **Start Phase 1 immediately** - Implement local composer draft recovery in `chats.js`
2. **Phase 2** - Complete admin panel frontend (high impact for super admins/moderators)
3. Test locally using the dev server (`php -S 192.168.1.178:8080 -t public public/router.php`)
4. Run `php tests/run.php` to ensure no regressions
5. Proceed through phases based on priority

The codebase is well-structured and follows clear conventions (see `CONVENTIONS.md`). All new code should follow the existing patterns: typed PHP 8.1, vanilla ES modules, feature-flag gated endpoints, and server-side authorization checks.