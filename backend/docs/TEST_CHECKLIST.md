# Test checklist

Work through this before every release. Tick the boxes, record the date and
the version in the release notes.

---

## 1. Acceptance criteria (the pass/fail gate)

| # | Criterion | How to prove it | Result |
|---|---|---|---|
| A1 | A feature turned off (globally or for a user) is blocked at the API level and hidden in the UI immediately | Turn `chat.reactions` OFF in Admin → Feature flags. Call `POST /api/v1/messages/{id}/reactions` → must answer `403 FEATURE_DISABLED`. Reload the app → the reaction button is gone. Repeat with the allow-list mode for one user. | ☐ |
| A2 | Two users on different networks connect within 5 seconds | §3.1 | ☐ |
| A3 | 10 simultaneous calls run without PHP errors or host limit warnings | §3.2 | ☐ |
| A4 | Calls recover from a brief network drop | §3.3 | ☐ |
| A5 | Every endpoint works with a bearer token, ready for the mobile app | §5.1 | ☐ |
| A6 | Messages appear for online recipients within about 2 s with polling | §2.1 | ☐ |
| A7 | A group of 50 members and a broadcast to 100 contacts work without timeouts | §4.1 | ☐ |
| A8 | Statuses expire automatically after 24 h | §4.2 | ☐ |
| A9 | The ledger always balances | §4.3 | ☐ |
| A10 | A webhook replay never double-credits | §4.4 | ☐ |
| A11 | A locked item cannot be fetched without payment, even with a direct URL | §4.5 | ☐ |
| A12 | Joining a premium group deducts coins and credits the owner correctly | §4.6 | ☐ |
| A13 | Re-uploading a known image shows the original uploader and links to the original without duplicating storage | §4.7 | ☐ |
| A14 | Text at 75%+ similarity triggers the rephrase/quote prompt; the quoted text is saved as a link | §4.8 | ☐ |
| A15 | The server database contains no readable text for E2E chats | §6.1 | ☐ |
| A16 | The shield colour always matches the feature's real encryption state | §6.2 | ☐ |
| A17 | Every report category reaches the admin queue; child-safety reports are first | §4.9 | ☐ |
| A18 | A user cannot use the app until the current terms are accepted | §4.10 | ☐ |
| A19 | "Restore default" returns the original wording of a legal page | §4.11 | ☐ |
| A20 | A trade card shows the warning banner and a working "Report scam" button | §4.12 | ☐ |
| A21 | The other side of a call is told, hears the ring and can answer or refuse | §7.1 | ☐ |
| A22 | The encryption sets itself up without the member doing anything | §7.2 | ☐ |
| A23 | Every movement of a coin can be read in words, with its cause and its fee | §7.4 | ☐ |
| A24 | The money of the platform is naira, on the screen and in the books | §7.5 | ☐ |
| A25 | Coins can be bought with Paystack, with Stripe or with a bank transfer that an administrator confirms from the picture of the receipt | §7.6 | ☐ |
| A26 | The SOS needs a hold of a second, so a tap that slips does not set off the alarm | §4.28 | ☐ |
| A27 | A person who received the alert can answer it: coming, cannot help, or calling | §4.29 | ☐ |
| A28 | Only the responders who are verified, on duty and really nearby are called | §4.29 | ☐ |
| A29 | A request carries its audience, its visibility, its anonymity and its attachment, and the coins of the platform can be sent to it | §4.30 | ☐ |
| A30 | The alert of a rescue thread is seen by the people of the thread and by nobody else | §4.32 | ☐ |

---

## 2. Messaging

### 2.1 Two browsers, one conversation
- [ ] Open Chrome and Firefox side by side.
- [ ] Register two different accounts.
- [ ] Start a chat, send a message.
- [ ] **Measure the delay**: it must appear in the other browser in ≈2 s or less.
- [ ] Send 10 messages quickly - all arrive, in order.
- [ ] Check the ticks: sent → delivered → read.

### 2.2 Message operations
- [ ] Reply to a message - the quoted message appears above the bubble.
- [ ] Edit your own message - `edited` appears, and the change is visible in the other browser.
- [ ] Try to edit somebody else's message - refused.
- [ ] Delete your own message for everybody - it disappears in both browsers.
- [ ] React with 👍 - the reaction appears for both.
- [ ] Star a message, then find it under Starred.
- [ ] Pin a message - it shows at the top of the conversation.
- [ ] Archive, mute and unpin a chat from the swipe / long-press menu.

### 2.3 Polling behaviour
- [ ] `GET /conversations/{id}/messages?since_id=<last>` with nothing new returns `{"items":[],"_meta":{"last_id":N}}`.
- [ ] **Measure the empty response**: it must be under 1 KB.
- [ ] Switch to another tab - the polling slows down and stops after 60 s.
- [ ] Come back - it resumes immediately.

### 2.4 Media
- [ ] Upload a photo - a thumbnail appears and the file opens.
- [ ] Upload a `.php` file - it is rejected with a clear message.
- [ ] Upload a 60 MB file with a 5 MB limit - rejected with a clear message.
- [ ] Send a voice note - it plays.
- [ ] Check that the media file is **not** reachable at a public URL without a token.

---

## 3. Calls

### 3.1 Desktop to mobile, different networks
- [ ] Desktop on a wired connection, phone on mobile data (a genuinely different network).
- [ ] Start a call from the chat.
- [ ] **Measure the time to first frame: it must be under 5 seconds.**
- [ ] Both sides see and hear each other.
- [ ] Mute the microphone - the other side sees the muted icon.
- [ ] Turn the camera off and on again.
- [ ] Switch camera (front/back) on the phone.
- [ ] Switch microphone if the device has more than one.
- [ ] Screen-share from the desktop and confirm the other side sees it.
- [ ] End the call from one side - the other side sees "call ended".

### 3.2 Ten simultaneous calls
- [ ] Create 10 accounts, start 10 calls in parallel (5 pairs).
- [ ] Leave them running for 10 minutes.
- [ ] Watch cPanel → **Errors** and **Resource Usage**: no PHP errors, no
      "Max simultaneous entry processes" warnings.
- [ ] Watch `storage/logs/app-*.log`: no warnings.
- [ ] Confirm every call ends cleanly and every call log row is correct.

### 3.3 Reconnect after a network drop
- [ ] Start a call.
- [ ] Turn off the wifi on one device for 10 seconds, then turn it back on.
- [ ] The call must recover by itself (ICE restart) - no manual restart.
- [ ] Repeat with a 60-second outage.
- [ ] Repeat with the server briefly unreachable.
- [ ] The call must show "reconnecting" and then come back.

### 3.4 Restrictive network (TURN fallback)
- [ ] Configure a TURN provider (`TURN_PROVIDER` in `.env`).
- [ ] `GET /api/v1/ice-config` returns `turn_available: true` with credentials.
- [ ] Block the direct UDP path (a firewall rule, or a mobile network known to
      block it) - the call still connects through TURN.
- [ ] Confirm the TURN credentials are **not** present anywhere in the JS
      bundle (`grep -r "turn:" public/assets/js`).

### 3.5 Room limits
- [ ] A third person tries to join a two-person room → refused with a clear
      "the room is full" message.
- [ ] A stranger tries to read the signalling of a room → refused.

---

## 4. The other modules

### 4.1 Groups and broadcasts
- [ ] Create a group and add 50 members - no timeout, the member list paginates.
- [ ] Promote a member to admin, then let the admin remove a member.
- [ ] Restrict posting to admins and confirm a normal member is blocked.
- [ ] Send a broadcast to 100 contacts - all 100 receive it in their own
      private conversation; a reply comes back privately.
- [ ] A member who is muted cannot post.

### 4.2 Status
- [ ] Post a text status and an image status.
- [ ] Both appear for a contact and not for a stranger.
- [ ] The view list shows who watched it.
- [ ] Mute a person - their status disappears.
- [ ] **Expiry**: set `chat.status_expire_hours` to 1 in the settings, post a
      status, and confirm it is gone after an hour (or run
      `cron/cleanup.php` after back-dating `expires_at`).

### 4.3 Wallet
- [ ] Buy a coin package - the balance goes up by exactly the right amount.
- [ ] Every transaction shows in the history with the right direction.
- [ ] `SELECT SUM(credits) ... GROUP BY txn_id` shows no transaction where
      debits differ from credits. (`Ledger::verify()` must return `ok: true`.)
- [ ] Spend coins on premium content - the creator's balance goes up and the
      platform's share is recorded.

### 4.4 Payment webhook idempotency
- [ ] Create a payment and capture its provider reference.
- [ ] POST the webhook twice (and three times).
- [ ] The balance must increase **once**. Verify with the transaction list.

### 4.5 Premium content
- [ ] A creator prices a post.
- [ ] Another user sees the locked preview with the price.
- [ ] Fetching the media URL directly without paying → `403`.
- [ ] After unlocking → the media loads.

### 4.6 Premium group
- [ ] Set a join price on a group.
- [ ] A member with enough coins joins: their balance drops, the group owner's
      balance rises by the amount minus the commission.
- [ ] A member without enough coins is refused, and nothing is written.

### 4.7 Duplicate upload
- [ ] Upload the same image twice.
- [ ] The second upload reports "first shared by @user".
- [ ] Only **one** file exists in `storage/media` for that hash.
- [ ] Choosing "share the original reference" creates a reshare that points at
      the same origin record.

### 4.8 Similar text
- [ ] Write a text of 200 characters that is 80% identical to somebody else's
      post.
- [ ] The prompt appears: rephrase or quote.
- [ ] Choosing "quote" stores a link to the original, not a new origin.
- [ ] A text of 100 characters does **not** trigger the prompt.

### 4.9 Reporting
- [ ] Report a post, a message, a comment, a status, a group, a podcast and a
      media file - one for each category.
- [ ] All of them appear in the admin queue.
- [ ] A child-safety report is at the very top of the queue.
- [ ] Apply an action and confirm the audit log entry.

### 4.10 Terms
- [ ] Publish a new Terms version and bump `legal.terms_version`.
- [ ] The next API call from a signed-in user answers `403 TERMS_REQUIRED`.
- [ ] After accepting, the app works again.

### 4.11 Legal pages
- [ ] Edit the Privacy Policy and publish it.
- [ ] "Restore default" brings back the shipped wording exactly.

### 4.12 Coin trades
- [ ] Request coins from a contact - the card shows the warning banner.
- [ ] The "Report scam" button opens the report dialog and submits it.
- [ ] The receiver accepts - the coins move and both chats show a receipt.
- [ ] A new account (younger than `wallet.trade_min_account_age_days`) is
      refused.

### 4.13 The emergency service
- [ ] One tap on **SOS** raises the alarm - no form, no confirmation.
- [ ] The first five seconds offer "Cancel it" (an accidental tap).
- [ ] The screen says who is told, in order: emergency contacts, friends,
      community coordinators, LGA coordinators, state coordinators.
- [ ] The emergency contacts are notified within seconds - the delivery log
      shows the alert.
- [ ] A contact that only has a phone number is recorded as "not sent" when
      no SMS gateway is configured - the app never pretends it worked.
- [ ] The ladder climbs on its own: after 30 seconds the friends are told,
      after 60 the community coordinators, after 90 the LGA coordinators and
      after 120 the state coordinators (the delays are settings).
- [ ] The screen shows the ladder while it climbs.
- [ ] Somebody who cannot type starts speaking - the voice is streamed to
      the people who were told and the recipient can play the newest chunk.
- [ ] Somebody who cannot speak adds the details while the alarm runs -
      the recipients see them.
- [ ] "Cancel the SOS" stops the voice and closes the emergency.
- [ ] "Need something specific?" is a different flow: it insists on a
      category, at least one item with a quantity, a description of at least
      40 characters, a place and a phone number.
- [ ] A helper sees the open requests of the area, answers "I can help" and
      the person who asked is told.
- [ ] The exact position and the phone number of a request stay hidden from
      the helpers until somebody answers.
- [ ] Only the person in trouble may change the details of their own
      emergency.

### 4.14 Business profiles
- [ ] An account that is **not** verified cannot open a business profile.
- [ ] A verified account opens one profile for free; the second one is
      refused with a message that says an administrator has to grant a slot.
- [ ] The administrator grants a slot in **Admin > Business**; the account
      sees it under **Extra business profiles** with its price.
- [ ] Paying for the slot takes the coins out of the wallet **once** and the
      slot becomes a purchased one; the account can now open the second
      profile.
- [ ] A granted slot that was never paid for can be revoked without a
      refund; a paid slot that was never used is refunded.
- [ ] The catalogue holds a price in kobo (15000 = NGN 150.00), never in
      coins.
- [ ] An invoice is numbered INV-00001, the next one INV-00002, and a
      receipt starts its own sequence at RCP-00001 - a number is never
      handed out twice.
- [ ] The invoice PDF opens and shows the seller, the buyer, the lines, the
      tax and the total.
- [ ] The public page `/b/<slug>` opens without signing in and shows the
      name, the catalogue and a "Message" button.
- [ ] The link preview of that page shows the name of the business (share
      the link in WhatsApp and look at the card).
- [ ] Closing a business profile takes it off the public page but keeps its
      invoices and its numbers.

### 4.15 Advertising
- [ ] The advertising is **off** until a super administrator or a
      monetization administrator switches it on.
- [ ] The administrator creates a placement and puts it on sale.
- [ ] An account that is not verified cannot buy a placement.
- [ ] A verified account buys a placement with coins; the campaign waits
      for the review.
- [ ] The administrator approves it; the budget leaves the wallet **once**
      and is held in escrow.
- [ ] The ad is served on the public page and in the feed; the impressions
      and the reach are counted.
- [ ] A click is counted.
- [ ] The settlement job moves the used part of the escrow to the revenue.
- [ ] Ending the campaign gives the unused part of the budget back.
- [ ] Only a **super administrator** may add the publisher code of an ad
      network; a monetization administrator is refused.
- [ ] The publisher code appears on the public page only - never inside the
      application.

### 4.16 Community governance
- [ ] The governance is **off** until a super administrator or a social
      administrator activates it.
- [ ] The administrator calls an election for a state, an LGA or a ward and
      the screen says plainly that it is not a government election.
- [ ] The nominations open; a member of the area stands for a position and
      a member from outside the area is refused.
- [ ] The ballot stays shut until every position has enough candidates.
- [ ] A member votes and gets a receipt; the second attempt from the same
      member returns the same receipt instead of an error.
- [ ] The result stays sealed while the ballot is open.
- [ ] A **secret** election has no list of ballots - not even for the
      administrator. A **transparent** election can be reconstructed.
- [ ] The integrity check reports that the chain of the ballots is intact.
- [ ] Closing and publishing the election shows the result and says which
      ballot model was used.

---

### 4.17 The chat
- [ ] The list of conversations shows a **counter** of the messages that were
      not read, and the counter goes to zero when the conversation is read.
- [ ] A message that mentions you shows the **@** sign in the list, and the
      sign goes away when you have read the conversation.
- [ ] Opening a conversation lands on the **last message you read**, not on
      the newest one, when the message is not the newest.
- [ ] The **star** of a message is a different colour, and it is still there
      after the page is reloaded.
- [ ] The reaction menu opens; choosing a reaction **closes** it and shows
      the reaction under the message.
- [ ] Tapping the reaction opens the menu again, and choosing another
      reaction **replaces** the first one.
- [ ] The reply reference sits in its own row **above** the text box, and
      the text box keeps the full width.
- [ ] The formatting row offers at least seven tools: bold, italic,
      heading, strikethrough, bullet list, numbered list and link.
- [ ] Selected text becomes bold in the text box, and the message is
      rendered as bold in the conversation.
- [ ] The help centre has an article about the chat and it is readable.

### 4.18 The status
- [ ] The status opens **full screen**, with the picture, the video or the
      voice recording filling the screen.
- [ ] A short status is written in large letters and a long one is cut at
      ten lines with a **"Show more"** button.
- [ ] The composer counts the characters and refuses more than 700.
- [ ] The composer offers Text, Photo, Video, GIF and Voice, and a **sound
      can be attached to a picture**.
- [ ] A picture can be zoomed with a pinch, a scroll or a double tap.
- [ ] The composer offers the background colours.

### 4.19 Sharing, the paid posts and the emergency service
- [ ] The share sheet offers **a group**, **a friend**, **my profile** and
      **a status**, and it lists the groups and the friends of the person.
- [ ] Sharing needs no conversation identifier anywhere.
- [ ] The share sheet can share **outside the app** on a phone.
- [ ] A shared post shows the card of the source and a link back to it.
- [ ] A **free** post shows no lock and no unlock button.
- [ ] A **paid** post shows the lock and the price; the body and the media
      of the post do not leave the server until it is unlocked.
- [ ] Unlocking asks for a confirmation first, and says plainly when the
      wallet does not have the coins; the wallet is only debited when it
      does.
- [ ] Only a **verified** member sees the price field when a post is
      written, and the server refuses the price for anybody else.
- [ ] The emergency service answers **201** when a volunteer registers,
      **201** when the SOS is raised and **200** for the requests and the
      nearby requests.
- [ ] "Speak instead of writing" starts the alarm and the recording at the
      same time; no form comes in between.
- [ ] The browser gives the page its own position; no `Permissions-Policy`
      error appears in the console.
- [ ] The menu shows how many **friend requests** are waiting, and the
      Requests tab counts them.
- [ ] A member who is not a coordinator cannot publish a community status
      as a coordinator; the server refuses it too.

### 4.20 The profile of a person
- [ ] The **Status** tab of a profile shows the statuses of the person that
      have not expired; an expired status is not there.
- [ ] Clicking a status opens the **same viewer** as on the Status page:
      the text is fitted, a long text is cut with "Show more", a picture can
      be zoomed.
- [ ] The status of a person keeps the audience it was published with: a
      status for the contacts is **not** on the profile of a stranger and
      **is** on the profile of a friend.
- [ ] The **Media** tab sorts the files into **Images**, **Videos** and
      **Podcasts** (the sound), and each file opens.
- [ ] The media of a post for the contacts is on the profile of a friend
      and not on the profile of a stranger.
- [ ] The **Groups** tab shows every **public** group the person is in, and
      a group that is not public only for the people who are in it.

### 4.21 The paid post and the billing
- [ ] The composer of a post has a **Paid** switch; the price and the kind
      of access only appear when it is on.
- [ ] The price is in **coins** and the kind of access is **one time** or
      **lifetime**.
- [ ] A **one time** access carries the number of hours it lasts.
- [ ] The editor of a post can change the price, change the access from
      lifetime to one time, and remove the price - the post is free again.
- [ ] Only a **verified** member sees the switch, and the server refuses
      the price for anybody else - on the create **and** on the edit.
- [ ] The switch covers nothing but itself: the **Post** button, the price and
      the kind of access are all still clickable while the sheet is open.

### 4.22 Correcting a mistake
- [ ] A post, a status and a comment can be corrected by their author.
- [ ] A corrected post shows **Edited** next to its moment; a new post does
      not.
- [ ] Saving the same text again keeps the notice but does not add a new
      one.
- [ ] A change of the audience or of the price is **not** a correction and
      carries no notice.
- [ ] Another member cannot correct a post, a status or a comment.

### 4.23 The conversation from a person
- [ ] **Message** in a profile opens the conversation with that person.
- [ ] **Message** in the friends list opens the conversation with that
      person.
- [ ] Both work when the conversation does not exist yet, and they open the
      conversation that is already there otherwise.
- [ ] No conversation identifier is asked for anywhere.

### 4.24 The desktop
- [ ] At 1280 px and wider the feed shows a reading column **and** a second
      column with the groups and the friends.
- [ ] The groups of the reader are laid out in two columns.
- [ ] The action row of a post is a row of icons with the number behind
      them, and every icon button has a name for the screen reader.
- [ ] At 360 px the phone layout is unchanged: the tab bar at the bottom,
      no second column, the sheets come up from the bottom.

### 4.25 Joining a group from a profile
- [ ] The **Groups** tab of a profile shows the price of a paid group and
      says that the reader is already in the group when that is so.
- [ ] Clicking a **public** group joins it; the group then says
      "you are in it".
- [ ] Clicking a **private** group does not join it and says that an
      invitation is needed.
- [ ] Clicking a **paid** group asks first, and names the price in coins.
- [ ] When the wallet of the reader is too light the join **fails** and the
      reason is shown; nothing is written and no coin is taken.
- [ ] When the wallet carries the coins the join goes through, the fee is
      taken out of the wallet and the owner of the group is paid.

### 4.26 The chat on a phone
- [ ] The page of a conversation does **not** scroll: the header of the
      conversation is at the top of the screen and the typing area at the
      bottom, and only the messages move.
- [ ] The header of the conversation holds the button that starts a call
      and is always within reach.
- [ ] The text box takes about **95%** of the width of the screen; the send
      button lies on its right end and the text never hides under it.
- [ ] The small tools of the text box (attach, formatting, emoji, voice
      note) have a row of their own on a phone, so that they never take the
      width away from the text box.

### 4.27 The call
- [ ] The other side is **heard**: the voice of the peer reaches its own
      audio element, and the picture element stays silent so that the sound
      is not doubled.
- [ ] When the browser holds the sound back until the person touches the
      screen, a hint asks for the tap; the call is not silent in the
      meantime.
- [ ] A phone that refuses the camera still sends the microphone: the
      request for the microphone alone is made when the request for both
      fails.
- [ ] The overlay of the call **goes away** as soon as the call is
      connected, so that the video or the shared screen is seen without
      anything on top of it.
- [ ] The picture of the call is measured by its **width** and is never cut
      off: a shared screen shows completely on a phone.
- [ ] The mute, the camera and the sharing buttons are **small** and their
      **colour** says what they are doing: red when the microphone or the
      camera is off, green while the screen is shared.
- [ ] The speaker can be chosen: the button in the head of the call opens
      the list of the outputs (loudspeaker, earpiece, headset), the choice
      is remembered, and a browser that does not allow it says what to do on
      the phone itself.

### 4.28 The panel that raises the alarm
- [ ] The **SOS button is held for a second**: a single tap does not set
      the alarm off, and the screen says that the button must be held.
- [ ] The countdown under the button fills while it is held, and the
      phone buzzes at the start and at the end (where the phone can
      buzz at all).
- [ ] The chips of the situation are a row of taps; one of them is
      chosen, and the chosen one is the situation that goes out.
- [ ] The four ways of alerting are offered - call, text, call and text,
      silent - and the choice is shown while the alert is running.
- [ ] The **silent** alert really is silent: no call is made and no
      sound is produced.
- [ ] The coverage line says how many verified responders are on duty
      around the person, and says so when there is nobody.
- [ ] A **test alert** calls nobody, does not climb the ladder, is
      labelled as a test and closes itself.
- [ ] When the phone refuses to give the position, the screen says that
      the position could not be read and the alert still goes out.

### 4.29 The answers and the responders
- [ ] A person who received the alert can answer it: **I'm responding**,
      **Can't help** or **Call them**.
- [ ] A responder who answers can then say that they are on the way
      (with a time of arrival), that they have arrived, or that they
      stand down.
- [ ] A responder can share their place; the person in trouble sees it.
- [ ] The person in trouble sees the responders who are coming, how far
      away they are, in which direction and how long they need.
- [ ] The responder who is **far away is not called**; only the ones
      inside the radius are.
- [ ] The responder has a **duty switch**: off duty means nobody can
      call them.
- [ ] The area and the kinds of emergency a responder handles are kept,
      and the administrator sees them.
- [ ] The administrator can verify a responder, and the badge of the
      responder does **not** change the identity badge of the person.

### 4.30 The request that can be helped
- [ ] A request asks **who may see it** (contacts, groups, community),
      whether it is **private or public**, and whether the name of the
      person stays out of it.
- [ ] A **photo or a voice note** can be attached to a request.
- [ ] A helper can send **coins** with the wallet of the platform; the
      coins are counted on the request and the books balance.
- [ ] The requester can close the request and say **thank you**; the
      helper is told.
- [ ] An anonymous request is **not** published to the feed, because the
      feed always names the author.

### 4.31 The directory of the area
- [ ] The directory is empty until the administrator fills it - no number
      is ever invented.
- [ ] Every entry can be called with one tap, and a number that has a
      WhatsApp can be reached on WhatsApp with one tap.
- [ ] Every entry says **when it was last checked**.
- [ ] A number that does not work can be reported, and **three reports
      take it out** of the directory.

### 4.32 The alert pinned to the chat
- [ ] The rescue thread carries the alert, and the chat pins it to the
      top of the thread.
- [ ] The person in trouble sees `Your SOS is running` in the card.
- [ ] The responders see the **three answers** in the same card, and
      the answer reaches the person in trouble.
- [ ] Somebody who is neither the one in trouble nor a responder does
      **not** see the alert of the thread.

---

## 5. API contract

### 5.1 Bearer token everywhere
- [ ] Take the access token and call **every** endpoint with
      `Authorization: Bearer <token>` - no cookie, no session.
- [ ] Every call that needs the identity works.
- [ ] The same token works from curl, from a mobile app simulator and from
      the browser.

### 5.2 Error format
- [ ] A validation error answers `422` with
      `{"ok":false,"error":{"code":"VALIDATION_ERROR","message":"…","details":{"fields":{…}}}}`.
- [ ] An unknown endpoint answers `404` with `NOT_FOUND`.
- [ ] A wrong method answers `405` with an `Allow` header.
- [ ] No endpoint ever answers with HTML.

### 5.3 Rate limiting
- [ ] Repeated failed logins are blocked after `security.max_login_attempts`.
- [ ] Sending messages faster than the limit answers `429`.

---

## 6. Privacy and encryption

### 6.1 End-to-end encryption
- [ ] Send a 1-on-1 message with encryption on.
- [ ] **Look in the database**: `SELECT body FROM messages WHERE e2e = 1` returns
      no readable text.
- [ ] The other device can still read the message.
- [ ] Group messages are **not** end-to-end encrypted and the shield is amber.

### 6.2 Shield icons
- [ ] 1-on-1 chat → green shield.
- [ ] Group chat, feed, status, wallet → amber shield.
- [ ] Tapping the shield explains what is protected, who can read it, what is
      not protected and what happens if the keys are lost.
- [ ] Switch `chat.e2e` off in the admin panel → the shield turns amber
      everywhere, immediately.

---

## 7. The call, the menu, the books and the naira (the fourth wave)

### 7.1 The call goes through
- [ ] Start a call from the chats. The other browser **rings** within a few
      seconds and shows who is calling.
- [ ] Answer the call: the media connects and both sides talk.
- [ ] Refuse the call: the caller is told the call was refused, and the
      call stops ringing on the other side.
- [ ] Hang up on either side: the other side sees the call end.
- [ ] The call appears in the call history (`/calls`) on **both** sides, with
      the right direction ("Incoming" / "Outgoing") and the right outcome.
- [ ] A call that was never answered is marked "Missed".
- [ ] Two calls between the same two people cannot be live at the same time
      (the second one answers `409`).
- [ ] A member who is not part of the call cannot read it, answer it or
      refuse it.

### 7.2 The encryption sets itself up
- [ ] Sign in on a fresh account. The chip in the chats says **"Set up
      encryption"** and then becomes a shield **by itself** - no button has
      to be pressed.
- [ ] Sign out and in again: the chip is still a shield.
- [ ] The other side has not been online yet: the chip says **"Waiting for
      &lt;name&gt;"** and not "not set up".
- [ ] "Verify encryption" in the menu of the conversation opens a safety
      number instead of failing.

### 7.3 The menu reads like a menu
- [ ] The three dots of a conversation open a sheet that is **divided into
      groups** ("Conversation", "Safety").
- [ ] Every action carries an icon.
- [ ] Every action carries a second line that says what it will do.
- [ ] The sheet ends with a **Cancel** button and has no "Close" line.
- [ ] The same holds for every other menu of the application.

### 7.4 The books are open
- [ ] `GET /api/v1/wallet/statement` shows every movement with its cause in
      words ("Coins bought", "Paid post unlocked", "Tip sent").
- [ ] Every row shows the amount, the fee, the other side of the trade and
      the balance afterwards.
- [ ] `GET /api/v1/admin/accounting` shows the naira that was received, the
      coins that were sold, the commission and the coins in circulation.
- [ ] The naira that was received is **positive** and grows with every sale.
- [ ] A payout does not take the coins twice: the balance drops once when
      the request is made and not again when it is confirmed.
- [ ] A refused payout gives every coin back.

### 7.5 The money is naira
- [ ] The packages are priced in naira (₦500, ₦1,500, ₦5,000, ₦12,000).
- [ ] Nothing in the interface shows a dollar sign.
- [ ] `business.currency` is `NGN` and `business.currency_subunits` is `100`.

### 7.6 Paying for the coins
- [ ] `GET /api/v1/wallet/payment-methods` lists the ways to pay that the
      server has set up, the bank account and the currency.
- [ ] Paystack and Stripe open the checkout of the provider in a new tab.
- [ ] A bank transfer can be sent with the reference, the bank, the date and
      **a picture of the receipt**.
- [ ] A request without a picture is refused.
- [ ] The request appears in the queue of the administrator
      (`GET /api/v1/admin/payment-requests`).
- [ ] The administrator can **open the picture of the receipt**.
- [ ] Refusing the request without a reason is refused; with a reason it
      works and the member sees the reason.
- [ ] The member can send the proof again and the number of attempts grows.
- [ ] Confirming the request gives the coins **once** - confirming twice
      answers `409` and the balance does not move.
- [ ] A member cannot confirm their own payment, and cannot use the picture
      of somebody else as a receipt.

---

## 8. Shared-hosting limits

- [ ] `curl -w '%{time_total} %{size_download}'` on the polling endpoint: under
      1 KB and a fast response.
- [ ] The dashboard loads quickly with a populated database (it reads
      pre-aggregated tables).
- [ ] No endpoint runs for more than a second under normal load.
- [ ] `cron/cleanup.php` and `cron/process_jobs.php` finish quickly and do not
      time out.
- [ ] Check cPanel → Errors: the log is clean.

---

## 9. Browser matrix

Test every screen at 360 px, 768 px and 1280 px wide.

- [ ] Chrome (desktop + Android)
- [ ] Safari (macOS + iOS)
- [ ] Firefox
- [ ] Edge
- [ ] Dark mode and light mode
- [ ] Keyboard-only navigation reaches every action
- [ ] Screen reader announces the conversation list and the message bubbles
- [ ] Text scaled to 200% is still readable

---

## 10. Release sign-off

- [ ] `php scripts/generate_openapi.php` re-run and committed.
- [ ] `php scripts/install.php` re-run without errors.
- [ ] The automated suite passes: `php tests/run.php`
- [ ] The load test was run and the result is below the agreed threshold.
- [ ] The audit log shows no unexpected admin actions.
- [ ] A backup of the database was taken.
