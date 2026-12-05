# Administrator guide

Everything in this guide is done from **Admin →** in the app, or through the
`/api/v1/admin/*` endpoints. All admin actions are written to the audit log
with the actor, the time, the IP and the old and new values.

---

## 1. Roles

| Role | Can do |
|---|---|
| **Super admin** | Everything: settings, feature flags, roles, legal pages, wallets, disputes, analytics. |
| **Moderator** | The report queue, content moderation, warnings, viewing users and the call log. Cannot change settings, flags or roles. |
| **Business Development Admin** | Reviews business profiles, grants and revokes extra profile slots and prices them. |
| **Monetization Admin** | The advertising engine: placements, rate cards, campaigns and ad networks. May not set the publisher code. |
| **Social Admin** | The community elections: calls them, opens and closes the stages, reviews the candidates and publishes the result. |
| **User** | Nothing administrative. |

Each of the three new roles sees only its own section in the admin console.
The tab appears because the account holds the permission behind it, and the
server refuses every call that the role does not cover.

To promote somebody: **Admin → Users → pick a person → Role**.

---

## 2. Feature flags - the switchboard

Every module and every sub-feature has a flag. A flag has three modes:

| Mode | Who gets the feature |
|---|---|
| **ON** | Everybody. |
| **OFF** | Nobody. |
| **Allow-list** | Only the users and groups you picked. |

### How a decision is made

The API resolves a flag for the signed-in user in this order, and the first
match wins:

1. **Per-user override** - you granted or revoked this one feature for this
   one person.
2. **Allow-list** - the global mode is `allowlist` and the user is on the list
   (directly, or through a group on the list).
3. **Global mode** - `on` or `off`.

So you can switch a feature off for everybody, then grant it back to two
people - those two keep it, everyone else loses it, and both changes take
effect on the very next API call.

### Turning a feature off for everybody

**Admin → Feature flags → pick a feature → Mode → OFF → Save.**

From that moment:

* the API answers `403` with the error code `FEATURE_DISABLED`;
* the client's cached feature list no longer contains the flag, so the UI hides
  the button on the next refresh.

There is no window where the feature is hidden in the UI but still reachable
through the API - the check happens in the router, before the controller runs.

### Turning a feature on for a few people only

**Admin → Feature flags → pick a feature → Mode → Allow-list → add users or
groups → Save.**

Useful for a beta: keep the feature invisible to the public while a handful of
testers use it.

### Granting a feature to one person

**Admin → Users → pick a person → Feature overrides → Grant / Revoke.**

A grant wins over an `OFF` mode. A revoke wins over an `ON` mode. Use it to
give one support agent access to a hidden feature, or to take a feature away
from one disruptive account without affecting everybody else.

### Feature groups

The flags are grouped by module - *chat*, *groups*, *status*, *feed*, *calls*,
*wallet*, *ownership*, *safety*, *platform*. A whole module can be switched off
in one action by setting each of its flags to OFF.

### The complete list

| Group | Flags |
|---|---|
| Accounts | `auth.registration`, `auth.registration_by_phone`, `auth.email_verification`, `auth.password_reset`, `auth.contact_discovery`, `auth.two_factor_pin` |
| Chat | `chat.text`, `chat.media`, `chat.voice_notes`, `chat.reactions`, `chat.replies`, `chat.edit_delete`, `chat.delete_for_everyone`, `chat.read_receipts`, `chat.typing_indicator`, `chat.search`, `chat.starred`, `chat.pinned_chats`, `chat.archive`, `chat.mute`, `chat.drafts`, `chat.scheduled_messages`, `chat.link_previews`, `chat.export_backup`, `chat.e2e`, `chat.trade_cards` |
| Groups | `groups.create`, `groups.invite`, `groups.remove_members`, `groups.admin_roles`, `groups.subgroups`, `groups.podcasts`, `groups.media_library`, `groups.announcements`, `groups.premium_join`, `groups.who_can_post` |
| Broadcast | `broadcast.create`, `broadcast.large_lists` |
| Status | `status.text`, `status.image`, `status.video`, `status.view_list`, `status.mute` |
| Feed | `feed.posts`, `feed.comments`, `feed.reactions`, `feed.share`, `feed.public_posts`, `feed.friends_posts`, `feed.explore` |
| Calls | `calls.audio`, `calls.video`, `calls.screen_share`, `calls.device_switch` |
| Money | `wallet.enabled`, `wallet.buy_coins`, `wallet.transfers`, `wallet.withdrawals`, `wallet.tips`, `premium.content`, `premium.groups` |
| Ownership | `origin.tracking`, `origin.tracking_private`, `origin.similarity_prompt`, `origin.find_quote`, `origin.disputes` |
| Safety | `reports.enabled`, `reports.evidence`, `reports.block_at_once`, `safety.block_users` |
| Platform | `notifications.in_app`, `notifications.push`, `pwa.enabled`, `help.enabled`, `analytics.enabled` |

---

## 3. Settings - every number is configurable

Limits, prices, thresholds and texts live in the same registry and are
changed the same way. The full list, with the value in force, is at
**Admin → Settings**.

| Setting | Default | What it does |
|---|---|---|
| `security.access_token_ttl` | 7200 | Access token lifetime in seconds. |
| `security.refresh_token_ttl_days` | 30 | Refresh token lifetime. |
| `security.max_login_attempts` | 5 | Failed sign-ins before a 15-minute lock. |
| `security.password_min_length` | 8 | Shortest accepted password. |
| `security.maintenance_mode` | off | Shows the maintenance screen to non-admins. |
| `media.max_image_mb` | 5 | Largest accepted image. |
| `media.max_video_mb` | 50 | Largest accepted video. |
| `media.max_audio_mb` | 20 | Largest accepted audio file. |
| `media.max_file_mb` | 25 | Largest accepted document. |
| `media.storage_quota_mb` | 500 | Storage per user. |
| `media.thumbnail_width` | 320 | Thumbnail width in pixels. |
| `media.compress_quality` | 82 | JPEG quality when re-encoding. |
| `chat.max_message_length` | 4096 | Characters per message. |
| `chat.max_group_size` | 500 | Members per group. |
| `chat.max_broadcast_recipients` | 500 | Contacts per broadcast. |
| `chat.history_page_size` | 50 | Messages returned by one poll. |
| `chat.poll_interval_ms` | 2000 | Suggested polling interval. |
| `chat.status_expire_hours` | 24 | Status lifetime. |
| `wallet.coin_subunits` | 100 | 1 coin = 100 internal units. |
| `wallet.platform_commission_percent` | 20 | Default platform share of a sale. |
| `wallet.commission_min_units` | 0 | Smallest commission that may be charged. |
| `wallet.referral_percent` | 5 | Share of a sale paid to the referrer. |
| `wallet.referral_duration_days` | 365 | How long a referral keeps earning. |
| `wallet.referral_max_purchases` | 0 | Cap on referral-earning purchases (0 = unlimited). |
| `wallet.min_transfer_units` | 100 | Smallest peer transfer. |
| `wallet.max_transfer_daily_units` | 1000000 | Daily peer-transfer cap. |
| `wallet.transfer_fee_percent` | 2 | Fee on a peer transfer. |
| `wallet.trade_min_account_age_days` | 7 | Minimum account age before trading. |
| `wallet.min_withdrawal_units` | 10000 | Smallest payout. |
| `wallet.withdrawal_fee_percent` | 5 | Fee withheld from a payout. |
| `wallet.coin_name` | Coin | The name shown next to amounts. |
| `origin.similarity_threshold` | 0.75 | Similarity that triggers the rephrase/quote prompt. |
| `origin.quote_prompt_min_chars` | 160 | Texts shorter than this never trigger the prompt. |
| `origin.max_quote_results` | 10 | Results returned by /quote. |
| `legal.terms_version` | 1 | Bumping this forces re-acceptance. |
| `legal.require_acceptance` | on | Whether acceptance is required at all. |
| `legal.encryption_notice` | … | The plain-language text behind the shield icon. |
| `app.maintenance_message` | … | Shown in maintenance mode. |
| `app.announcement_banner` | empty | Banner at the top of the app. |
| `app.data_saver_default` | off | Data saver on for new accounts. |
| `analytics.retention_days` | 400 | How long daily aggregates are kept. |

### Scopes

Every setting can have three scopes, and the most specific one wins:

* **global** - everybody;
* **group** - everybody in one group;
* **user** - one person.

So you can raise the upload limit for your creator programme without changing
it for everyone else.

### History and rollback

Every change is written to a history table with the old value, the new value,
who changed it and why. **Admin → Settings → pick a setting → History → Roll
back** puts the old value back. Rolling back is itself a change, so the history
is never rewritten.

---

## 4. Commissions and referrals

Commission rules live in the `commission_rules` table and are read at the
moment of sale - changing a rule affects **future** sales only, never the ones
that already happened.

A rule has:

* a **scope** - `global` (the default), `type` (one kind of sale) or `creator`
  (one creator);
* a **sale type** - `premium_profile`, `premium_post`, `premium_video_bundle`,
  `premium_group`, `premium_media`, `tip`, `transfer`;
* a **percentage** and/or a **fixed amount**;
* a **minimum** that may be charged.

Precedence is **creator → type → global**.

The exact split a creator would receive is shown *before* they set a price, on
their creator page. Rounding is documented and consistent: a percentage share
is rounded half up to the nearest whole unit.

### Referral programme

Give each user a referral code (on their profile). When somebody signs up with
it, the referrer earns a share of that person's purchases for
`wallet.referral_duration_days` (or until `wallet.referral_max_purchases`
sales have happened). Self-referrals and referrals from blocked or banned
accounts never earn anything.

---

## 5. Reports and moderation

**Admin → Reports** is the queue, ordered by priority and then by age. Child
safety is the highest priority and always sits at the top.

For each report you can:

| Action | Effect |
|---|---|
| Warn | The reported person is notified. |
| Mute | They can no longer post for a period. |
| Restrict | One or more features are revoked for them. |
| Suspend | The account is suspended; sessions are revoked. |
| Ban | The account is permanently closed. |
| Remove content | The reported message, post or comment is deleted. |
| Freeze wallet | They cannot spend or receive coins. |
| Dismiss | The report is closed with no action. |

Every action is recorded in `report_actions` and in the audit log, and the
reporter is told what happened.

### Automatic escalation

When several reports about the same target arrive within a short window, the
report is escalated automatically and its priority rises. That stops a pile of
low-priority reports from hiding a serious one.

### Appeals

A banned or suspended user can appeal from the app. The appeal appears in
**Admin → Appeals**, where you accept or reject it with a note.

---

## 6. Ownership disputes

When somebody claims that content is theirs:

**Admin → Disputes → pick a claim → Resolve → Transfer or Reject.**

*Transfer* moves the origin record to the new owner: every reshare of that
content now points at the new creator, and the original creator is still
visible in the history. The item shows a **disputed** badge for as long as the
dispute is open.

---

## 7. Wallet administration

* **Admin → Wallets** - balances, earnings and spending per user.
* **Freeze / unfreeze** - stops a wallet from spending while you investigate.
* **Admin → Withdrawals** - approve or reject a payout. The request debits
  the member once; confirming the payout does **not** debit again, and it can
  record the naira that was paid out.
* **Admin → Bank payments** - the queue of the bank transfers. Each request
  carries the reference, the bank, the date and **the picture of the
  receipt**. You either confirm it - the coins are credited once and the
  money is written down in the books - or refuse it **with a reason**, so
  the member can send better proof. A refused request can be sent again.
* **Admin → Accounting** - the books of the platform: the naira that was
  received, the coins that were sold, the commission, the coins in
  circulation and the movement broken down by cause.
* **Coin packages** - the price and the number of coins in each package.

The money of the platform is **naira**: the small unit is the kobo, and the
prices of the packages are shown in naira in the admin console as well.

The platform does **not** buy coins back. Peer trades happen outside the
platform, in cash or by bank transfer, and the platform does not mediate them.

---

## 8. Analytics dashboard

**Admin → Analytics** covers business, engagement, resources and trust and
safety. Every chart has:

* a plain-language insight ("Video storage grew 40% but earns 3% of revenue");
* a drill-down to the underlying records;
* a comparison with the previous period of the same length;
* a CSV export.

The dashboard reads **pre-aggregated** tables that the hourly cron job fills
in, so it stays fast even with millions of rows behind it. If a range has not
been aggregated yet the numbers are marked *estimated*.

---

## 9. Legal pages and the help centre

**Admin → Pages** shows every page with its versions. Publishing a new version
bumps the number. When you publish a new **Terms** version, set
`legal.terms_version` to the same number - users then have to accept again
before they can use the app, and the accepted version and timestamp are stored
per user.

**Restore default** brings back the wording that shipped with the software.

> The shipped legal texts are **drafts**. A qualified lawyer must review and
> replace them before you serve real users.

**Admin → Help** holds the searchable user guide.

---

## 10. Operational switches

| Where | What it does |
|---|---|
| `security.maintenance_mode` | Shows a maintenance page to everybody but administrators. |
| `app.announcement_banner` | A banner across the top of the app. |
| **Admin → Announcements** | Scheduled announcements with a start and end date. |
| Per-feature flags | The emergency kill switch for any single feature. |
| `wallet.enabled` | Turns the whole monetization system off. |

---

## 11. Business profiles, advertising and governance

### 11.1 Business profiles

**Admin → Business** lists every shop-front.

| Column | Meaning |
|---|---|
| **Status** | `draft` (the owner is still filling it in), `pending_review` (waiting for you), `active` (live on the public page), `suspended` (taken off the page), `closed` (the owner closed it). |
| **Owner** | The account that holds the profile. |

Approve, suspend or reject a profile that is waiting for the review. A
rejected profile goes back to `draft` so the owner can correct it.

**Extra profiles** need two things, and the panel shows both:

1. **A grant.** *Grant a slot* creates the entitlement. The price is what
   the account will have to pay for it; set it to zero to give the slot away.
2. **A payment.** The account pays with coins on the *Extra business
   profiles* tab of its business screen.

A granted slot that was never paid for can be revoked without a refund. A
paid slot that was never used is refunded when it is revoked. A slot that is
already in use cannot be revoked.

### 11.2 Advertising

**Admin → Advertising** lists the campaigns. The buttons follow the state of
the campaign:

| State | Buttons |
|---|---|
| `pending_review` | Approve, reject |
| `live` | Pause, end |
| `paused` | Resume, end |

**Approving** takes the budget out of the buyer's wallet **once** and holds
it in escrow. The impressions that are served are added up, and
`cron/ads_settlement.php` moves the used part from the escrow account to the
revenue account. **Ending** a campaign gives the unused part of the budget
back.

**Admin → Advertising** also lists the placements, the rate card of every
pricing model and the revenue report. A placement decides whether it is on
sale, how much a thousand impressions cost, how much a person reached costs,
and how many campaigns may run in it at the same time.

**The ad networks** are the other half: a third party fills a placement and
pays the platform. The network decides how a conversion leaves the system:

| Transport | Where the conversion goes |
|---|---|
| `ga4` | The Google Analytics 4 Measurement Protocol. The `api_secret` comes from `GA4_API_SECRET` or from the network row. |
| `webhook` | Any endpoint you control. The request carries an `X-JiSo-Signature` header with an HMAC-SHA256 of the body. |
| `none` | Nowhere. The conversion is recorded locally and that is all. |

The **publisher code** of a network is trusted code that runs in the visitor's
browser, so only a **super administrator** may set it, and every change goes
into the audit log. It is placed on the public pages only. Google's publisher
policy does not allow advertising inside a software application, so a
publisher tag in the app would put the publisher account at risk.

### 11.3 Community governance

**Admin → Governance** lists the elections and moves them through their
stages:

| Button | What it does |
|---|---|
| **Open nominations** | The members of the area may stand for a position. The window must be at least `governance.nomination_min_hours` long. |
| **Open voting** | The ballot opens. Every position needs at least `governance.min_candidates` candidates. |
| **Close** | The ballot closes. The result is sealed from this moment on. |
| **Publish** | The result is worked out, stored and announced. |

An election has a **ballot model**, and it is fixed once the ballot has
opened:

| Model | What is published |
|---|---|
| `secret` | Only the totals. No endpoint returns the choice behind a ballot, not even for the administrator. |
| `transparent` | The totals **and** the list of the ballots, so that a dispute can be reconstructed. |

The screen and the published result always say which model was used. A
voter who cannot see their own ballot can check the **integrity** of the
chain: it proves that no ballot was edited or removed, without revealing a
single choice.

---

## 12. Audit log

**Admin → Audit log** records every administrative action: who did it, when,
from which IP, and what changed. It is append-only - entries are never edited
or removed.

---

## 13. Housekeeping

| Job | Every | What it does |
|---|---|---|
| `cron/cleanup.php` | 5 min | Expired signals, expired statuses, old sessions, one-time codes, reset tokens, orphaned media, failed jobs. |
| `cron/process_jobs.php` | 1 min | Perceptual hashing, scheduled messages. |
| `cron/aggregate_analytics.php` | 1 h | Pre-aggregated dashboard data. |
| `cron/emergency_escalation.php` | 1 min | Moves the emergency ladder forward. |
| `cron/ads_settlement.php` | 5 min | Settles the advertising escrow and ends the campaigns that are over. |

**Admin → Cron** shows the last run of each job and the depth of the job
queue, so you can see immediately if something is stuck.
