

## 14. Feed attachments and usability audit — Nov 20 2026

Feed publishing now accepts multiple image, video, and audio files through the shared form sheet. Files are uploaded through the existing media API before the post is created, and feed rendering uses authenticated media retrieval with the correct image, video, or audio element.

The admin console now preloads a user directory and resolves foreign-key IDs to display names across overrides, moderation, groups, withdrawals, and wallets. Chat rendering also preserves plaintext/captions for non-encrypted or transport-encrypted messages instead of showing an empty bubble.

The shared UI received focused usability improvements: native file fields now return actual `File` objects, keyboard focus is more visible, admin tabs scroll cleanly on small screens, tables remain usable on narrow displays, and feed video/audio attachments have appropriate responsive controls.

---

## 15. System audit and wireframe compliance — Nov 20 2026

The system was audited end to end: the install path, every route, every call
the browser code makes, every class the browser code uses, and the seven
screens of the wireframe (Profile, Chats, Conversation, Status, Feed, Groups,
Group detail). The findings and the repairs:

**The application did not install.** The SQLite schema carried MySQL's
`INSERT IGNORE`, the `CREATE TABLE` header of `roles` had been lost, and three
tables (`communities`, `jurisdiction_assignments`, `user_flag_petitions`) only
existed in the migration files - so a fresh install had no `roles` table and
no petition table at all. The installer also created the administrator
*after* the reference data, so the approved community units pointed at a user
that did not exist yet and the install died on a foreign key. The migrations
were never applied by the installer and are now applied in order and recorded
in `schema_migrations`.

**Two feature flags were missing from the registry** (`calls.initiate` and
`calls.history`), so the whole call-record API answered 403 for everybody. Four
settings that the code reads were not in the registry either and are now
visible to an administrator. The installer now bumps the settings version, so
a server that cached the flag list before the install does not keep answering
with the old flags.

**The call signalling was orphaned.** The new call-record endpoints replaced
the room routes in `api/v1/calls.routes.php`, which left `CallsController`
dead code and the call screen calling endpoints that no longer existed: the
web client could not start, join, signal or end a call. The signalling routes
are back next to the new ones.

**The browser code called 14 endpoints the server did not answer.** The
premium unlock used the wrong path (it is `/premium/items/{type}/{id}/unlock`),
the unblock used `/privacy/blocked/{id}` (it is `/users/{id}/block`), the
conversation pin and archive had no route at all even though the member row
carries the fields, and the push subscription asked for a VAPID key that was
never served. A new script, `scripts/audit_api_calls.php`, now compares every
call of the browser code with the route table and is part of the test suite.

**51 CSS classes had no rule**, so the sign-in screen, the welcome tour, the
terms screen, the call screen, the status rings, the friend and profile tabs
and the verification badge rendered as unstyled boxes. `tests/csscheck.py`
finds them and is part of the test suite too.

**The screens now follow the wireframe.** The chat list carries the encryption
pill (green for a 1-on-1 chat, amber for the rest) and the group pill; the
conversation header says in words what the shield means, and the coin request
bubble accepts or declines the transfer and reports a scam; the status screen
starts with "My status"; the feed shows who shared a picture first and the
price of a locked post (the server now reports it - a priced post was locked
for everybody, including its author); the group list shows the member and
admin counts, the price of a paid group and what the group carries, and the
group screen shows the announcement, the numbers, the breakouts and the media
library; the profile screen shows the numbers, the creator studio and the
privacy summary. The "You" tab is back on mobile - without it the wallet, the
profile, the help centre and the admin console could not be opened on a
phone at all.

**Verified:** 122 API checks, 22 browser checks, the route audit, the CSS
audit, the OpenAPI document and the guards all pass.

---

## 16. The emergency service, rebuilt — Nov 22 2026

The emergency module existed but did not work. The type list of the screen
(`crime`, `disaster`) did not match the list of the server (`security`,
`medical`, ...), so two of the six buttons answered with a validation error.
The query that loads the emergency contacts had a placeholder but no bound
parameter, so **the first layer of the escalation never reached anybody** -
the alarm went out into the empty. The coordinator lookup ignored the role
and warned every user of the ward. The event never carried a jurisdiction,
so there was no ward, no LGA and no state to escalate into. The audio stream
was a database row with a `NULL` URL. There was no way to add details after
the alarm, and no way to ask for blood, medicine or a lift at all.

**The screen now answers the situation the person in trouble is in.** One tap
raises the SOS: no form, no confirmation, the location is taken in the
background. The first five seconds offer "Cancel it" for the accidental tap.
While the alarm runs, the screen shows the ladder - emergency contacts,
friends, community coordinators, LGA coordinators, state coordinators - with
the layer that comes next and the seconds left until it. The voice of the
person is streamed to the people who are alerted, so somebody who cannot type
can still be heard; somebody who cannot speak adds the details afterwards
while the alarm keeps running. Both are possible at the same time: the
person can talk, type, or do both.

**The ladder is real now.** The contacts are told first, the friends after 30
seconds, the community coordinators after 60, the LGA coordinators after 90
and the state coordinators after 120 - the delays are settings. Only the
people who really hold the coordinator role for the area of the person in
trouble are warned, not every user of the ward. Every attempt is written to a
delivery log with the layer, the channel and the result, and the log is shown
to the person in trouble: a contact that only has a phone number reads "not
sent" when no SMS gateway is configured, because the app never pretends that
an alert worked.

**Asking for something specific is a different flow.** Blood, medicine, food
or a lift is not an emergency: it does not set off the alarm and it does not
wake anybody up. The server insists on a complete request - a category, at
least one item with a quantity, a description of at least 40 characters, a
place and a phone number - and the coordinators of the area are told. The
person who asked can still ask for their emergency contacts to be informed.

**New:** the live voice (upload, newest chunk, stop), the details that can be
added after the alarm, the delivery log, the request flow with its items, the
catalogue of emergency types, the cron job `cron/emergency_escalation.php`
and 48 new API checks.

---

## 17. Business profiles, advertising and community governance — Nov 22 2026

Three modules arrived together because they share one spine: the feature-flag
engine decides whether a module exists for a given caller, the double-entry
ledger is the only place value moves, the media service owns every file, and
RBAC decides who may act. None of the three adds a card processor, a
background worker or a runtime dependency.

**Business profiles are a shop-front, not a decorated profile.** A verified
account opens one free; the profile carries a catalogue, a portfolio, skills,
opening hours and a public page at `/b/<slug>` that renders on the server so
a search engine and a link preview can both read it. The records underneath
are the part a trader needs on the move: customers, staff, projects with a
task workflow, appointments, and invoices, receipts and quotes.

The invoice fields are not decoration. Section 153(1) of the Nigeria Tax Act
requires a taxable person to keep sequential invoice numbering and to give
the purchaser a VAT invoice carrying the supplier's Tax ID, the supplier's
name and address, the supplier's registration number, the date of supply, the
purchaser's name, the gross amount and the VAT with its rate. The document
number is therefore allocated sequentially per profile and never reused, and
the PDF prints the tax id, the registration number and the tax broken out
separately from the net.

**The PDF is written from scratch.** Shared hosting has no Composer, so
FPDF, TCPDF, mPDF and Dompdf are all unavailable. A small PDF 1.4 emitter
builds the file directly: a page tree, a content stream with the standard
Helvetica faces and a cross-reference table. Text is WinAnsi encoded, so a
business that writes in another script sees a question mark where a character
does not fit - a limitation the help centre states rather than hides.

**An extra profile needs two separate things.** An administrator grants the
slot, and then the owner pays for it with coins. The grant is the commercial
decision; the payment is the money. Paying alone would let anybody buy
capacity, granting alone would give away paid capacity, so the entitlement
row records the source (`free`, `granted`, `purchased`) and the payment
separately. A granted slot that is never paid for can be revoked; one that was
paid for and never used is refunded.

**Advertising is two products and the code keeps them apart.** Direct ad
sales let a verified user buy a placement with coins. External network
integration lets a third party fill a placement and pay the platform. The
money flows in opposite directions, so they carry separate flags, separate
admin screens and separate services.

**The settlement does not write a ledger row per impression.** When a
campaign is approved the buyer's budget leaves their wallet and enters an
escrow account in one balanced transaction. As impressions consume the
budget, value moves in bulk from escrow into platform revenue on a timer,
and the remainder goes back to the buyer when the campaign ends. A busy feed
therefore produces one settlement transaction rather than thousands.

**Reach pricing needs a key, not a counter.** An impression is a render; a
reach is a distinct person. The `ad_reach` table carries a unique key on
`(campaign_id, user_id)`, so the first impression of a person for a campaign
is the one that is charged and every later one is free. That same key is
what makes the daily frequency cap enforceable.

**Google's rules decide what "easy integration" can mean.** The publisher
policy says Google ads may not be integrated into a software application and
that AdSense code may not be placed in software, and it points app
publishers at the Google Mobile Ads SDK instead. A PHP server and a browser
PWA are not a native app, so the publisher tag lives on the public pages and
never inside the chat, the feed or the groups. The measurement side is
server-side and works: the click identifiers `gclid`, `gbraid` and `wbraid`
are captured on the landing request and stored with the conversion, and the
conversion leaves through a pluggable transport - the Google Analytics 4
Measurement Protocol, a signed webhook, or local recording only. The direct
Google Ads conversion API is not the path: new implementations are expected
to use the Data Manager API and the legacy developer token is being sunset.

**Viewability is measured approximately and labelled as such.** The industry
standard is fifty per cent of the pixels in view for one continuous second.
The app measures that with an intersection observer and reports a served
impression and an approximate viewable impression as two separate numbers. It
does not claim the measurement standard.

**Governance is an internal community process with no legal status.** It
elects community leaders at state, LGA and ward level. There are no parties,
no primaries and no delegates: candidates are individuals. Every screen and
every announcement says so, because a reader who mistakes it for a
government election is misled about something that matters.

**One person one vote is enforced by the database.** The unique key on
`(election_id, position_id, user_id)` means a retried request from a
flaky phone cannot produce a second ballot, and a repeat attempt returns the
receipt the voter already has instead of an error.

**Ballot secrecy is a setting, because the two models are defensible.** A
secret ballot records that somebody voted and what they chose separately, and
the choice is never returned by any endpoint, including the administrator's.
A transparent ballot records the voter against the choice so that a dispute
can be reconstructed. The election screen states which one was used, and the
published result says it too.

**The ballots are tamper-evident without being readable.** Every ballot
stores a hash that chains it to the one before it, so a later edit or a
deleted row can be detected by an auditor - but the chain never reveals the
choice behind a ballot. Each voter gets a receipt code, which is how they
confirm that their own ballot was recorded.

Results stay sealed until the ballot closes, because a running tally changes
how the remaining votes are cast. A quorum, when one is configured, is shown
plainly rather than used to quietly void a community's decision.

**New:** the business module, the advertising engine with its escrow and
settlement, the community governance module with its secret and transparent
ballots, three new administrator roles (Business Development Admin,
Monetization Admin, Social Admin), the public business page, a PDF writer
written from scratch, the `ads_settlement` cron job, and seven help articles
that explain what was built and how to use it.

---

## 18. The three modules, built and corrected — Nov 25 2026

The three modules of section 17 are now in the code, in the admin console,
in the app and in the test suite. Building them found a number of defects
that no amount of reading would have found, and every one of them is fixed.

**The first administrator had no permissions at all.** The installer wrote the
role into the `users` table, but the permission check reads the `user_roles`
table. An administrator who had just been installed was refused by every
endpoint that asks for a permission. The installer now writes the role row
as well, and the administrator is a super administrator in both places.

**The mock verification provider could not verify anybody.** The provider
called a helper that was declared protected, so every identity check ended in
a server error. The helper is now public - it is a one-way HMAC and was never
meant to be hidden - and the mock provider is exercised by the test suite
for the first time.

**A receipt took the number of an invoice.** Every kind of document used the
same prefix, so the first receipt collided with invoice INV-00001 and the
unique key refused it. Each kind now has its own prefix - INV, RCP, QTE -
and its own sequence. A number is never handed out twice.

**The customers table was missing a column the code asked for.** The invoice
query read the city of a customer, and the table had only an address. The
table now has a city, and the query, the form and the PDF agree.

**A closed business profile erased its invoices.** The code filtered on a
`deleted_at` column the table did not have, and deleting a profile removed
the row and with it every document it had issued. The profile is now closed
rather than erased: the documents and their numbers stay, the public page
goes away, and the slot goes back into the pool.

**A view file had a syntax error that the usual check did not see.** Node
checks a `.js` file as CommonScript by default, so it reported success on a
file the browser refused to parse. The business screen was simply blank.
There is now `tests/jscheck.py`, which parses every browser module the way
the browser does, and it runs as part of the suite.

**A switched-off feature looked like a crash.** The advertising and the
governance screens showed "something went wrong" while their master switch
was off, because the error was painted before the state. Both now say that
the feature is switched off and who may switch it on.

**The advertising and the governance now start switched off.** The seed sets
`ads.enabled` and `governance.enabled` to off. An operator decides to sell
inventory and to run elections; the platform does not decide it for them.

**The ballot is sealed, the chain is checked, the receipt is the proof.** The
result of an open election is not published to anybody, a secret ballot has
no list at all, and the integrity check proves that no ballot was edited
without revealing a single choice.

The suite grew with the modules: 50 checks for the business profiles, 32 for
the advertising and 37 for the governance, and 43 checks in the browser that
drive the three screens.

---

## 19. The second wave: chat, status, feed, the emergency service — Nov 29 2026

The second wave of improvements went through the screens a person actually
uses: the chat, the status, the feed, the emergency service, the friends and
the community statuses. Every item was tested in a real browser against a
real install, and the tests found defects that reading the code did not.

### The chat

**A starred message looked starred only until the page was reloaded.** The
star was a client-side picture. The server now sends `is_starred` with every
message, so the yellow star survives a reload and a second device, and the
button says whether it removes or adds the star.

**The reaction menu stayed open after a choice, and the chosen reaction
disappeared.** The picker now closes when a reaction is picked, the reaction
appears under the message, and tapping the reaction opens the picker again.
Choosing another emoji replaces the old one, because the server replaces a
different reaction and toggles the same one off. Reactions are grouped into
one chip per emoji with a count, the way a chat shows them.

**Opening a conversation started at the newest message, not at the last one
read.** The conversation carries `last_read_message_id`; the screen asks for
the window around that message and lands on it.

**The unread counter never counted, and a mention was invisible.** Both now
come from the server: the conversation list carries `unread_count` and
`has_mention`, the list repaints them every fourth poll, and the `@` sign
disappears as soon as the conversation has been read.

**The reply reference sat inside the text box.** It is now its own row
above the composer, so the text box keeps the whole width of the screen.

**There was no way to write in bold.** The composer has a formatting row
with seven tools - bold, italic, heading, strikethrough, bullet list,
numbered list and link - and the text is rendered as formatting, never as
markup. The help centre has an article that explains the whole chat.

### The status

**The status was a line of text in a list.** There is now a full-screen
viewer: the picture, the video and the voice recording fill the screen, the
text is fitted to the screen between 15 and 42 pixels and cut at ten lines
with a "Show more" button, and a picture can be pinched, scrolled or
double-tapped to zoom.

**The text could grow without a limit.** The server accepts 700 characters
for the text and 300 for the caption, and the composer counts them while
you type.

**A recording could not be added.** The composer offers Text, Photo, Video,
GIF and Voice, and a sound can be attached to a picture as well.

### The feed and the sharing

**There was no way to share a post.** The share sheet asks where the post
should go - a group, a friend, the own profile or a status - and it lists
the groups and the friends of the person. No conversation identifier is
needed anywhere. The mobile app can share outside JiSo with the sheet
of the phone.

**A shared item did not link back.** Every share keeps the identifier of the
post it came from, and the shared card shows the source with a link to it.

**The lock badge was shown on free posts.** The lock is now shown only on a
post that really costs coins, and the price is set when the post is
written. Only a verified member may set a price, and the server refuses it
for anybody else. Unlocking asks for a confirmation first and says plainly
when the wallet does not have the coins; the wallet is only touched when it
does.

### The emergency service

**Three endpoints answered 500.** The emergency tables were missing on an
install that had been upgraded instead of installed, and the server said
"server error" without saying what to do. The service now checks the tables
and the columns before it works and answers 503 with the list of what is
missing and the command that fixes it.

**The volunteer registration answered 422.** The form sheet read the label
of the option instead of its value.

**"Speak instead of writing" opened a form.** The alarm and the recording
start together now; there is no form in between.

**The browser refused the position.** The `Permissions-Policy` header now
allows the geolocation of the page itself.

### The friends and the community statuses

**Nobody could see that a friend request was waiting.** The count is on the
Friends row of the menu and on the Requests tab, and it is refreshed when a
request is accepted or refused.

**A member could publish a community status as a coordinator.** The server
sends the list of the publisher types the caller may use, and the screen
offers only those.

### The defects the new tests found

**A post could not be shown at all.** The feed ended with "Could not load
the feed" for everybody who had a post - the counters of a post were painted
by a helper that still referred to a variable of the function it came from.
The browser test caught it on the first try.

**The filter of the community statuses threw an error.** The function that
selects the elements was used without being imported.

**The list of the blocked people threw an error.** The same mistake, in the
privacy screen: the helper that prints a date was used without being
imported.

Both of those were in the first delivery. The check that finds them is now
part of the suite: `tests/jscheck.py` parses every browser module the way
the browser does and also reports every name that is used without being
declared, so a screen cannot fail on a single missing import again.

**A shared status lost its link back to the post.** The value was prepared
outside the transaction that writes the row and was not carried into it, so
the column was written empty. The status was there, but the card of the
original was not.

**The status could not be closed.** The close button had no place of its own
and ended up behind the footer of the viewer, so the tap did nothing. It
sits in the header now, where it can be reached.

**Tapping a status opened another one.** The list shows every status of a
person as its own card, but the viewer was opened at the newest status of
that person. Tapping the second status of somebody opened their first one.
The card opens the status it stands for now, and the preview of a long
status is cut after four lines.

**A long status was cut with no way to open it.** The screen decided that a
text was cut by comparing the height of the text with the height of the cut
text, and a cut text reports the height of the cut. The measurement is now
made with the cut lifted, and the button appears whenever the text is really
longer than the ten lines.

**The picture of a status never reached the app, and the author had no
name.** The list of the statuses read the media of every status and put it on
the status, and the endpoint built the answer again from what the service
had already built - which threw the picture and the name of the author away.
The endpoint hands on what the service made, and the name of the author and
the picture of a status are both there now.

**A dozen checks of the suite never ran.** They read the identifier of an
answer at the wrong level, so the identifier was empty and everything behind
it was skipped: the member list of a group, the adding of a member, the
unlocking of a paid post, the reading of the list of the statuses. The suite
reported green while it was not testing those things at all. The answers are
read at the level they really use now, and the group and the premium content
are set up properly, so the checks have something to check.

**An index of the disputes pointed at a column that does not exist.** The
migration that brought in the jurisdictions created the table of the disputes
with a column "community_id", and the geographic hierarchy replaced that
column with "community_unit_id". The index was left behind. SQLite keeps
such an index without a word, so the installation looked healthy - but every
later change of a table tripped over it and the upgrade of the server would
have failed. A migration drops the index, and the upgrade of a real
installation was run through: the new columns arrive, the index is gone and
the check of the database says the database is sound.

**A status could not be posted at all on SQLite.** The query that notified
the followers of a new status put a bracket around the limit inside a union,
which only MySQL accepts. The limit is now outside the union and the same
query runs on both databases.

---

## 20. The installation on MySQL — Nov 29 2026

The application was developed and tested on SQLite, and the first
installation on a real MySQL server stopped three times before it was
finished. The three stops were in the installation, not in the application.
A fourth defect was found while the installation was being repaired: the
guard that was written to replace the server error was itself throwing one.
All four are fixed and proven on a real MariaDB 10.11 server.

**Two tables carried the same name for a foreign key.** MySQL keeps the name
of a foreign key in the whole database, not in the table, so the second
table with that name cannot be created: the installation stopped with
"Can't create table `chatapp`.`emergency_volunteers` (errno: 121)". The
evidence of an emergency and the list of the volunteers both wanted the name
`fk_ev_user`; the volunteers now carry `fk_ev_vol_user`, which is the name
the migration of the emergency service has always used.

**The installer ran the SQLite migrations on the MySQL server.** The files of
the migrations end in `.sqlite.sql` and in `.sql`, and the test for the
suffix only asked for the end of the name - so the SQLite file of every
migration was applied to the MySQL server and failed with a syntax error.
The driver is asked before the suffix now.

**Three columns carried a comment without the quotation marks.**
`COMMENT NULL = never expires` is not MySQL; the comment has to be in
quotes. Three of them were corrected.

**The guard of the schema never worked.** It throws the error with the
arguments in the wrong order, so the answer was a server error instead of
the instruction it should give. An installation that is missing a table
still answered "500, something went wrong" - exactly what the guard was
written to replace. The order is right now, and there is a check for it:
the suite hides a table of the database, asks the emergency service for the
requests nearby and expects a 503 with the name of the missing table.

The installation was then run through on a real server, and the whole
application was tested there:

| | SQLite | MySQL (MariaDB 10.11) |
|---|---|---|
| `php tests/run.php` | 337/337 | **337/337** |
| `python3 tests/browser.py` | 87/87 | **87/87** |

The test suites read the database from the environment now. A run against a
real server looks like this:

```bash
NEXA_TEST_DRIVER=mysql NEXA_TEST_DB_HOST=127.0.0.1 NEXA_TEST_DB_NAME=nexatest \
NEXA_TEST_DB_USER=nexa NEXA_TEST_DB_PASS=secret php tests/run.php
```

Two checks were added so that this cannot happen again:

- **`tests/sqlcheck.py`** reads the MySQL schema and the MySQL migrations and
  fails when the name of a foreign key is used on two tables, and when the
  SQLite schema and the MySQL schema do not know the same tables. The
  SQLite schema is generated from the MySQL one, so a drift between them is
  a real risk.
- **The suites can be pointed at a real server**, so the database the
  production uses is covered by the tests and not only the one that is easy
  to start.

## 21. The third wave: the profile, the paid post, the edit, the desktop — Nov 29 2026

The third wave went after the six things that were still missing or still
looked like a phone on a big screen. Every item was tested against a real
install in a real browser.

### 1. The profile shows what the person made

**The Status, Media and Groups tabs of a profile were empty.** They printed
"Nothing to show." because nothing ever filled them.

Three endpoints were added, each with its own rules and each with its own
test:

| Endpoint | What it shows |
|---|---|
| `GET /api/v1/users/{id}/statuses` | The statuses of the person that have not expired |
| `GET /api/v1/users/{id}/media` | The pictures, the videos and the sound, sorted into `images`, `videos` and `audio` |
| `GET /api/v1/users/{id}/groups` | The groups the person belongs to |

The rules are the rules of the whole application:

- a status is only there while it has not expired, and it keeps the
  audience it was published with - a status that was shared with everybody
  stays visible even when the person changes their default afterwards;
- the media is the media of the public posts, and the media of the posts
  for the contacts is there as well when the reader and the person are
  friends;
- a group is shown when it is a public group, or when the reader is in it
  as well. A group that is not public stays out of the profile of a
  stranger.

**A status of the profile now opens in the same viewer as on the Status
page.** The viewer was moved into its own module
(`public/assets/js/views/storyViewer.js`), so the profile and the Status
page play the stories in exactly the same way: the same fitted text, the
same zoom, the same progress bars, the same reactions and replies.

### 2. A post can be paid for, and the billing can be changed

**The price of a post could only be set by hand.** The composer now has a
**Paid** switch. When it is on, the price in coins and the kind of access
appear:

- **Lifetime access** - the buyer has the post for good (`permanent`);
- **One time access** - the buyer has the post for a number of hours
  (`timed`, one day when the creator does not say).

The same two settings are in the editor of the post, so the price can be
raised, lowered, changed from lifetime to one time - or removed, which
makes the post free again. The coins go to the author.

Only a **verified** member may put a price on a post. The rule is checked
by the server when the post is published *and* when the billing is
changed, so it cannot be walked around by calling the endpoint directly.

### 3. Everything can be corrected, and says so

**A mistake in a post, a status or a comment could not be corrected.** Now
it can:

- a post is corrected with `PATCH /api/v1/posts/{id}`;
- a status is corrected with `PATCH /api/v1/statuses/{id}`;
- a comment is corrected with `PATCH /api/v1/comments/{id}` (that one
  already existed).

The three tables carry an `edited_at` column, and the app shows **Edited**
next to the moment of the post. The notice is only added when the text
really changes - saving the same text again keeps the old notice, and a
change of the audience or of the price is not a correction and carries no
notice.

The column was added with migration **013**, so an installation that is
already in use needs `php scripts/install.php` to be run again.

### 4. "Message" opens a conversation

**"Message" in a profile and in the friends list only jumped to the chat
screen**, where the reader still had to find the conversation. Both buttons
now open the conversation with that person directly: the server finds the
chat that is already there or opens a new one, and the app goes straight to
it. No conversation identifier is needed anywhere.

### 5. The desktop is no longer a stretched phone

**On a big screen the app looked like a phone with wide margins.** The
reading column now keeps its width and a second column carries the context:

- the feed is a reading column with a rail beside it that holds who you
  are, your groups and your friends - the friends in the rail open their
  chat with one tap;
- the groups are laid out in two columns;
- the chat list is wider on a very big screen;
- the cards get more air and the action row of a post is denser.

The phone layout is untouched: the rail is not shown below 1280 pixels and
the tab bar at the bottom stays the way it was.

### 6. Icons instead of words

The action row of a post is now a row of icons with the number behind them
(the reaction, the comments, the share), the tabs of a profile carry their
icon, and the composer and the editor of a post use a switch for the paid
post. Every icon button keeps its name for the screen reader, so nothing
is lost for anybody who cannot see the picture.

### 7. Three defects the new tests found

**The switch of the paid post covered the whole sheet.** The switch is a real
checkbox under a painted track, and the checkbox is stretched over the track
with an invisible box. The box was loose in the label instead of in the
switch, so it was stretched over the entire sheet: every click on the sheet -
the "Post" button, the price, the kind of access - landed on the invisible
box of the switch instead. The input now stays inside its own switch, and it
sits above the track, so it is the one that is clicked and it covers nothing
but the switch.

**The price of a paid post was shown a hundred times too big.** The price is
kept in the small units of the coin, the same units the wallet works with, and
the feed showed those units as if they were coins: a post that cost 7 coins
asked for 700. The feed now turns the units into coins before it shows them,
and the author sees the price they ask for under their own post.

**A run of the tests could inherit the leftovers of an earlier run.** On
SQLite that never happened, because the file is new every time. On MySQL the
same database is used again and again, so a paid post from the API suite was
still in the feed of the browser suite, and a picture that was already
uploaded was reported as a duplicate instead of a new picture. Both suites
now start from an empty database: `tests/reset_db.php` drops the database
and creates it again, or empties every table when the account is not allowed
to drop it.

### The numbers

| | Before | Now |
|---|---|---|
| `php tests/run.php` | 337/337 | **390/390** |
| `python3 tests/browser.py` | 87/87 | **125/125** |
| OpenAPI | 391 paths / 495 operations | **394 paths / 499 operations** |

## 22. The fourth wave: the call that connects, the menu that reads, the books that balance — Nov 30 – Dec 1 2026

The fourth wave went after the four things that were still broken. The call
never reached the other side. The menu looked like a list of grey lines. The
money could not be followed from the purchase to the spend. And the naira
was not there at all: the platform priced coins in dollars while the members
live in Nigeria.

Every item was tested against a real install, on SQLite and on MariaDB, in
the API suite and in a real browser.

### 1. The call goes through, and the other side hears it

**The caller saw "calling" and nothing happened at all.** The callee was
never told. There were three separate causes, and each one had to be fixed
before a call could connect.

**The call record and the signalling room were two different things.** The
client created a room of its own and wrote a row of its own, so the room
that carried the media and the row that the call history read were never
the same call. Now one call is one row in `calls` and one signalling room:
`POST /api/v1/calls` creates the room and keeps its unguessable code in
`calls.webrtc_room_id`, and when the room ends it finalises the record.
The history and the room can no longer disagree.

**The offer was sent before the other side had arrived.** The server
refused it with `ROOM_NO_PEER` and the call was over. Now the caller waits
for the peer to join before it offers, and the callee answers. Only the
caller offers: two peers offering at the same time is the classic way to
break a call.

**The signals did not fit together.** The description of the session was
sent nested inside another object, the ICE candidates were sent under the
wrong name, the key that holds the TURN server was spelled differently on
the two sides, and the caller hung up with a word the other side did not
understand. The client now speaks the canonical form, and the server
accepts the old one as well (`ice` becomes `candidate`, `end` becomes
`bye`, a nested description is unwrapped), so a client that is a little
behind still connects.

**The callee had nothing to answer with.** There was no endpoint that
told the app that a call was ringing, and no screen that rang. Three
endpoints were added:

| Endpoint | What it does |
|---|---|
| `GET /api/v1/calls/incoming` | The calls that are ringing right now |
| `POST /api/v1/calls/{id}/accept` | Answer the call and join the room |
| `POST /api/v1/calls/{id}/decline` | Refuse the call |

and the client got a watcher (`public/assets/js/calls.js`) that polls the
first of them every four seconds and rings the whole screen when something
comes in. The ring is two tones made by the WebAudio of the browser, so
there is no sound file to ship and nothing to fail to load. The call
history (`/calls`) is a screen of its own, with the direction, the state
and the length of every call, and the phone in the header of the chats
opens it.

### 2. The encryption sets itself up

**"Encryption not set up yet" was a dead end.** The chip in the header of
the chats told the member that the key was missing, and the member could
do nothing about it. The key is now published by itself: on boot, on
sign-in, and again when the tab comes back to the front. A key that
fails to publish is tried again, so a member who was offline comes back
online and the key is there.

The chip now tells the truth. It says **"Set up encryption"** while the key
is being published, and **"Waiting for &lt;name&gt;"** when the key of the
other side is the one that is missing - the person on the other side has
not come online yet. The number that shows the safety number is the real
one now: the server keeps the key of every device in `encryption_keys`, so
"Verify encryption" answers instead of failing with a 404.

### 3. The menu reads like a menu

**The three-dot menu was a stack of grey lines with no order and no
explanation.** "Pin", "Archive", "Report" and "Verify encryption" all sat
in one list, and the last one of them was a "Close" line that did
nothing but close the sheet.

The sheet is now built by one shared helper (`openSheet` in
`public/assets/js/ui.js`), and every menu in the application uses it:

- the actions are grouped, so "Conversation" and "Safety" do not sit in
  the same breath;
- every action can carry a hint, which says what it will do before it is
  done;
- every action carries an icon, and the icon may carry a small badge;
- the sheet has a **Cancel** button at the bottom instead of a "Close"
  line inside the list.

### 4. The books are open

**Nobody could say where the money went.** The commission of a sale was
computed and then thrown away, the naira a member paid never entered the
books at all, a payout debited the member twice, and a tip had no
reference to the post it was for.

**The commissions are rows of their own.** `ledger_commissions` keeps the
gross amount, the part of the platform, the part of the creator, the part
of the referrer and the percentage, written in the same transaction as
the split. The question "what did the platform earn on this sale" is now
answered by a table and not by reading the ledger and guessing.

**The naira enters the books when the coins are bought.** A purchase
writes two things: the coins for the member, and the money in the currency
`NGN` against `platform:cash` and `external:gateway`. The coins that are
in circulation can now be reconciled against the money that was received.

**The statement says what happened in words.** `GET /api/v1/wallet/statement`
gives the cause of every movement ("Coins bought", "Paid post unlocked",
"Tip sent", "Payout requested"), the amount, the fee, the net, the other
side of the trade and the balance afterwards. `GET /api/v1/admin/accounting`
gives the same story for the platform: the naira that was received, the
coins that were sold, the commission, the coins in circulation and the
movement broken down by cause.

**A payout is no longer taken twice.** The request debits the gross
amount - the part that is paid out leaves the circulation, the fee stays
with the platform - and confirming the payout does not debit again. A
refused payout gives everything back.

### 5. The currency is the naira

**Everything was priced in dollars.** The schema, the seed, the config and
the client all said `USD` and showed a dollar sign. Now:

- the money of the business is `NGN` and the small unit is the kobo
  (`business.currency_subunits`);
- the packages are priced in naira: ₦500, ₦1,500, ₦5,000 and ₦12,000;
- the client shows ₦ and reads the number of subunits from the settings
  of the server, so a server that changes its currency changes the sign
  with it;
- the migration 014 converts the prices that were already there.

The coins of the platform are untouched: a coin is still a coin, and the
price of a package is still kept in the small units of the coin.

### 6. The naira can be paid in three ways

**There was no way to buy coins at all.** Now there are three, and the
keys live in the `.env` of the server.

**Paystack and Stripe.** `POST /api/v1/wallet/payments` takes a `provider`.
Paystack checks the signature of the callback with HMAC-SHA512, Stripe
with the `t=...,v1=...` scheme of HMAC-SHA256 and a tolerance of five
minutes. The signature is always computed over the exact bytes that
arrived - the body is never re-encoded before it is checked - and a
callback without a valid signature is refused. The money that arrives
writes the same ledger entries as a bank transfer.

**The bank transfer is checked by hand, with a picture.** The member gets
the account to pay into, sends the reference, the bank, the date and **a
picture of the receipt**, and the request waits in the queue of the
administrator. The administrator either confirms it - the coins are
credited once and the money is written down - or refuses it **with a
reason**, and the member can send the proof again with a better picture.
Every attempt is counted.

| Endpoint | Who | What it does |
|---|---|---|
| `GET /api/v1/wallet/payment-methods` | member | The ways to pay, the bank account, the currency |
| `POST /api/v1/wallet/payment-requests` | member | Send the proof of a bank transfer |
| `GET /api/v1/wallet/payment-requests` | member | The requests of the member and their state |
| `POST /api/v1/wallet/payment-requests/{id}/resubmit` | member | Send the proof again |
| `GET /api/v1/admin/payment-requests` | administrator | The queue of the transfers to confirm |
| `POST /api/v1/admin/payment-requests/{id}/review` | administrator | Confirm, or refuse with a reason |
| `GET /api/v1/admin/accounting` | administrator | The books of the platform |

### 7. Six defects the new tests found

**The administrator could not open the picture of the receipt.** The
receipt is a private file of the member, and the member cannot confirm
their own payment - so the administrator, who is the only one who may, was
refused by the very rule that protects the file. A member is a participant
of a room when they are in `room_participants`, and the administrator of
the platform is in neither. The rule now knows the two of them: a staff
member may open the picture of a receipt that is the evidence of a payment
request, and nothing else.

**The picture of the receipt was not checked.** A member could name any
number as the evidence - the picture of somebody else, or a number that
means nothing. The receipt is now checked: it has to exist and it has to
belong to the member who sends it.

**The naira came in with the wrong sign.** The money the platform
received was written as a debit of the cash account, so the books said the
platform was ₦50,000 in the red after a ₦500 sale. The rule of the
ledger is that a credit grows an account and a debit shrinks it - that is
what the wallets do - and the cash of the platform had it the other way
round. Money that comes in credits the cash; money that goes out debits
it.

**The confirmation of a payment ended in a mistake, after the coins were
already given.** The notification to the member was written with one
argument too few, so the request failed with an error while the coins
were on the account and the request was confirmed. The member would have
seen an error and no coins.

**The callee could not refuse a call.** The refusal closes the signalling
room, and the room only listens to the people who are in it - but the
callee is not in it until they answer. The invitation itself makes the
callee a participant of the room, so the person who is called can always
refuse the call.

**A catch that never caught.** The refusal of the room was wrapped in a
`catch (Throwable)` inside a namespaced file, where `Throwable` means
`App\Domain\Chat\Throwable` - a name that does not exist. The error was
never caught and the refusal failed with a 403.

**The answer of the server left out half of the call.** The call that was
just started came back as a handful of fields - the id, the type, the code
of the room - without the direction, without the other side and without the
state. The app could not draw the call it had just made. The answer is now
the same shape as the one the history uses, so the screen and the list can
never disagree about the same call.

**The client could not send the same receipt twice.** A picture the platform
already knows is not stored a second time: the server answers with the
address of the copy that is already there. The wallet did not read that
answer, so a member who sent the same receipt again was told that the
picture could not be uploaded. The receipt is now kept in the name of the
member who sends it, and the client reads the answer of the server.

**The mock gateway could have minted coins on a production server.** The
mock gateway is the stand-in for Paystack and Stripe during the
development, and it never charges anybody. On a production server it is now
refused outright, so it cannot credit a coin even by accident.

**The encryption test could not even start.** The script that drives two
browsers through an encrypted chat was missing the import of the module it
uses to find PHP, so it stopped on the first line. The test is the proof
that the key is published by itself and that the server never sees the
plain text of a message, and it had not been running. It does now: ten
checks, ten green. Its last check was also stale - it still expected the
old "not set up yet" wording, while the chip has said "Waiting for &lt;name&gt;"
since the second wave.

### 8. What the fourth wave changed on the wire

| | Before | Now |
|---|---|---|
| Endpoints | 394 paths / 499 operations | **404 paths / 510 operations** |
| The currency of the money | USD | **NGN** |
| Tables of the fourth wave | - | `ledger_commissions`, `payment_requests` |
| Migration of the fourth wave | - | `014_accounting_and_payments.sql` |
| `php tests/run.php` | 390/390 | **516/516** |
| `python3 tests/browser.py` | 125/125 | **150/150** |
## 23. The fifth wave: the group that can be joined, the chat that stays put, the call that is heard — Dec 2 2026

### 1. Joining a group from the profile of a person

The profile of a person shows the groups they are in, but there was no
way to do anything about it: the groups were a list to read. Now the list
is a list of actions.

- `GET /api/v1/users/{id}/groups` carries, for every group, the **price**
  (`join_price_coins` and `join_price_units`), whether the group is a
  **paid** one (`is_premium`), the state of the reader in that group
  (`my_status`, `is_member`) and whether the reader may join it at all
  (`can_join`). Before, only the name, the description, the picture and
  the number of members came back, so the screen had nothing to decide
  with.
- The row of a group in the **Groups** tab is now a button. Clicking it:
  - a **public and free** group joins at once;
  - a **public and paid** group asks first and names the price in coins,
    and the coins are taken when the join is granted;
  - a **private** group says that an invitation is needed, and nothing is
    sent to the server;
  - a group the reader is already in opens the chat of the group.
- When the join is refused - the wallet of the reader is too light - the
  reason of the server is shown in plain words and **nothing is written**:
  no membership, no coins taken.

The server side of this already existed and was correct: `POST
/api/v1/groups/{id}/join` checks the privacy of the group, checks the
balance **inside** the transaction, takes the fee with the double entry
ledger and writes the purchase, the premium item and the unlock. The
whole of it was unreachable, because no line of the browser code ever
called it. There is no new endpoint in this wave.

### 2. The chat on a phone

The header of a conversation and the typing area drifted away with the
finger, and the text box was squeezed into **29%** of the width by the
five buttons that sat beside it.

The cause was the shell, not the chat. `.app` carried `min-height:
100dvh` and a grid row of `1fr`, so the row had no definite height:
the body of the app grew with its content, the screen scrolled as a whole
and the header and the typing area went with it. The shell now has a
definite height (`height: 100dvh`, `overflow: hidden`), the view in the
middle is the only part that scrolls, and the header and the typing area
stay where they are.

The typing area was rebuilt around the text box:

- the small tools of the text box (attach, formatting, emoji, voice note,
  schedule) moved into a group of their own, which on a phone takes a row
  of its own;
- the text box now takes the **whole width** of the typing area - 370 px
  of a 390 px screen, **95%** - and the send button lies on its right end
  with a matching space in the field, so no text ever hides under it;
- the header of the conversation and the typing area are `position:
  sticky`, so they hold their place even when a long message pushes the
  pane.

### 3. The call

**The other side could not be heard.** There were three reasons, and all
three are fixed:

- the voice of the peer was put on the `<video>` element and never on the
  `<audio>` element that stood in the stage unused. A browser that finds
  no picture in a video element holds the sound back. The voice now goes
  to its own audio element with an audio-only stream, and the picture
  element stays silent so that the sound is not doubled. When the browser
  still holds the sound back - it wants a tap before it makes a noise -
  a hint asks for it and the tap plays the voice. The picture element
  never speaks: it is the only thing that could double the sound, and a
  late answer from an earlier attempt cannot switch it on any more.
- the camera and the microphone were asked for in one request. A phone
  that refuses the camera refused the whole request, so the microphone
  was never opened and the other side heard nothing. The microphone is now
  asked for on its own when the request for both fails.
- the sound was never told where to go. The call has a **speaker button**
  in its head: it lists the outputs of the device - the loudspeaker, the
  earpiece, a headset - writes the choice to the local storage and applies
  it to the call straight away. A browser that does not allow a page to
  choose the output (Safari, Firefox) says what to do on the phone
  itself.

**The overlay stayed on top of the call.** It is now taken away as soon
as the two sides are connected, so that the video or the shared screen is
seen without anything over it. It comes back for the states that need it:
calling, connecting, refused, ended.

**The shared screen was cut off.** The picture was measured by its height
and cut to the size of the screen (`object-fit: cover`), so a wide
screen showed only the middle of it on a phone. The picture is now measured
by its **width** (`max-width: 100%`, `object-fit: contain`): the whole
frame is there, with bars where the shape does not fill the screen.

**The buttons were too big and all of them looked the same.** The mute,
the camera and the sharing buttons are **40 px** now (52 px before), and
their colour says what they are doing: **red** when the microphone or the
camera is off, **green** while the screen is shared. The icons change too
(a crossed microphone, a crossed camera), so the state is not carried by
the colour alone.

**The layout was measured, not guessed.** On a screen of 390 by 844 the
page itself does not scroll at all: the header of the conversation sits at
0 px from the top, the typing area at 781 px, and the text box is 370 px
wide - **95% of the width of the screen** and the whole width of the
typing area. The send button lies on the right end of the text box and
the small tools sit in a row of their own above it.

**The suites were run on both databases.** The API suite and the browser
suite were run against SQLite and against MariaDB, and both gave the
same answer: 560 of 560 and 179 of 179. The browser suite drives two
browsers into a real call - the room is made over the API, the second
browser joins it as the callee - and checks that the voice of the other
side reaches its own audio element, that the picture element stays
silent, that the overlay goes away and that the picture is not cut off.

### 4. What the fifth wave changed on the wire

| | Before | Now |
|---|---|---|
| Endpoints | 404 paths / 510 operations | **404 paths / 510 operations** (no new endpoint) |
| The answer of `GET /api/v1/users/{id}/groups` | name, description, picture, member count | **+ price, paid flag, the state of the reader, whether the reader may join** |
| The text box of a conversation | 29% of the width | **95% of the width of the screen** |
| The buttons of a call | 52 px, one colour | **40 px, coloured by the state** |
| The picture of a call | cut to the height | **measured by the width, never cut off** |
| `php tests/run.php` | 516/516 | **560/560** |
| `python3 tests/browser.py` | 150/150 | **179/179** |

## 24. The sixth wave: the SOS that can be answered, the request that can be helped — Dec 3 2026

### 1. The panel that raises the alarm

The SOS was a single button: one tap set off the alarm for everybody, the
alert always went out the same way, and the recipients were always the
same people. The panel now says what is happening, how the alert should
go out, who else should hear it, and how many people are around to
answer - **before** it is needed.

- **The situation chips.** The types of emergency are a row of chips. One
  tap picks the situation; no form stands between the finger and the
  alarm.
- **The four ways of alerting.** `Call them`, `Text them`, `Call and
  text` and `Silent and discreet`. The choice is honest - a silent alert
  really makes no sound and really calls nobody - and the server keeps it
  on the event (`alert_mode`), so the screen can say afterwards what was
  chosen.
- **The groups.** The groups of the person can be picked as well; they are
  told in the same breath as the contacts.
- **The coverage line.** `GET /api/v1/emergency/coverage` says how many
  verified responders are on duty around the person, and the search
  radius it used. When nobody is on duty, it says that too.
- **The test alert.** A test alert calls nobody, does not climb the ladder
  and closes itself after five minutes. It is labelled `TEST ALERT` in the
  title of the event.
- **The button that is held.** The SOS button must be **held for one
  second**: a tap that slips must not set off the alarm for a whole
  community. The countdown runs under the button, the phone buzzes at the
  start and at the end, and the alarm goes out when the finger is lifted.
- **The position that may be missing.** When the phone will not say where
  it is, the screen says so - `Your position could not be read. The alert
  still goes out` - instead of sending a wrong place or pretending.

### 2. The three answers

A person who was told about an emergency could not answer it: the alert
was read-only for anybody who was not already on the list of the
responders. There are now three answers, and they are on the event:

- `POST /api/v1/emergency/{id}/respond` with `responding`, `cannot_help`
  or `call`;
- `POST /api/v1/emergency/{id}/status` with `accepted`, `en_route`,
  `on_scene` or `stood_down`, and the **time of arrival**;
- `POST /api/v1/emergency/{id}/share-location` for the place of the
  responder.

The person in trouble sees who is coming, how far away they are, in which
direction and how long they need.

**A person who received the alert may answer it.** The delivery log is
the list of the recipients, and a recipient of the alert is not a
stranger: without this rule the emergency contacts could read the alert
and not answer it. The rule is in `EmergencyService::wasNotified()` and
it is covered by the suite.

The badge of a verified responder is a **badge of its own**
(`verified_responder` in `user_badges`). It does not touch the
`badge_colour` of the user, because that column belongs to the identity
verification and is a `VARCHAR(10)`. The first run on MariaDB found
this: the badge was written into the identity column, and MariaDB
refused it where SQLite had quietly accepted it.

### 3. The responders who are really nearby

The distance of a responder was measured from the point `(0, 0)`, so
everybody was near everybody and the search could not widen. The matching
is real now:

- the latitude and the longitude of the responders are **indexed**
  (`ix_emergency_volunteers_geo`);
- a **bounding box** around the place is searched first, and the distance
  is then measured with the haversine formula;
- only the responders who are **verified and on duty** are counted;
- the radius is a **ladder**: 1 km at the community level, 3 km and 5 km
  further up (`emergency.responder_radius_km`, `_2`, `_3`).

The responder has a **duty switch**: on duty or off duty, the area they
cover and the kinds of emergency they handle. The record of the signed-in
responder comes with the list of the responders (`me`).

### 4. The request that can be helped

The request of something specific had no audience, no visibility and no
way to attach anything. Now:

- the **audience** (`contacts`, `groups`, `community`);
- the **visibility** (`private` or `public`) and the **anonymity**;
- a **photo or a voice note** - a picture of the medicine, or a recording
  made in the sheet itself;
- the **coins**: a helper sends coins through the wallet of the platform
  (the double entry ledger, so both sides are written), and the requester
  closes the request with a **thank you**;
- a request that is fulfilled carries the words of thanks of the person
  who asked.

An anonymous request is **not published to the feed**, because the feed
always names the author. The coordinators of the area still see it.

### 5. The alert pinned to the chat

The rescue thread - the group conversation of the people who are coming -
carries the alert itself. The chat now pins it to the top of the thread,
so nobody has to scroll to find it:

- `GET /api/v1/emergency/thread/{conversationId}` answers with the alert
  of the conversation, or with nothing when the conversation carries none;
- the person in trouble sees `Your SOS is running` and a way into the
  alert;
- the responders see the **three answers** in the same card.

Only the people of the thread see it: the one in trouble, the responders
and the coordinators. The public rule of the emergency list - an
acknowledged emergency may be read by anybody - does not apply to a
private thread.

### 6. The directory of the area

The directory holds the numbers that really work, and it is **seeded
empty on purpose**: a made-up phone number is more dangerous than a
missing one, so the administrator fills it. Every entry carries the date
it was last checked, a tap to call, a tap for WhatsApp and a report for a
number that does not work. **Three reports take it out of the directory.**

### 7. The browser push, honestly

The push to the browser is real: the VAPID key pair (ES256), the
`aes128gcm` of RFC 8291 (ECDH, HKDF, AES-128-GCM) and the HTTP/2 request
with the `Crypto-Key` header are all in place, and a subscription that
is gone (404 or 410) is taken out of the list.

But it cannot be exercised here: there are **no VAPID keys and no push
service** in this environment. The sender therefore reports honestly
whether HTTP/2 and the keys are configured, and it never claims that a
push was delivered when it was not. The suite covers the plumbing - the
subscription is stored, counted and given back - and not a real push.

**There is no SMS.** No SMS gateway is configured on shared hosting, and
the delivery log says so in plain words (`No SMS gateway is configured -
call this number.`) instead of pretending a message was sent.

### 8. What the sixth wave changed on the wire

| | Before | Now |
|---|---|---|
| Endpoints | 404 paths / 510 operations | **423 paths / 531 operations** |
| The alert | one tap, one way out | **held for a second, four ways out, a test alert** |
| The answer of a recipient | the alert was read-only | **three answers, the state, the ETA, the place** |
| Who may answer | the owner and the responders | **+ everybody the alert was sent to** |
| The matching of the responders | measured from `(0, 0)` | **bounding box, haversine, verified and on duty, 1/3/5 km** |
| A request | a category and a story | **+ audience, visibility, anonymity, a photo or a voice note** |
| The coins of a request | none | **the wallet of the platform, and a thank you** |
| The directory of the area | did not exist | **the numbers, the date they were checked, the report** |
| The alert in a chat | not in the chat | **pinned to the top of the rescue thread** |
| `php tests/run.php` | 560/560 | **631/631** |
| `python3 tests/browser.py` | 179/179 | **201/201** |


---

## 25. The identity: NexaChat became JiSo — Dec 3 2026

The application had a name that nobody could place and a colour scheme
that nobody could forget. It was called **NexaChat**, its accent was a pale
teal, and its dark theme was WhatsApp's own dark palette, value for value:
`#0B141A`, `#111B21`, the green `#00A884`. Somebody who knew WhatsApp
knew this app before they had read a single word on the screen.

So the identity was replaced, not adjusted.

**The name is now JiSo.** It was not only swapped in the places a person
can see. The invisible identifiers were renamed as well - the
`localStorage` keys, the browser events, the IndexedDB database of the
end-to-end encryption, the cache tag of the service worker, the settings
names in the database, the prefix of a payment reference, the client id of
the ad network. Thirty-seven files carry the new name, and the old one is
not left behind anywhere in the shipped code.

**The colour is now `#FC037F`** - a vivid magenta, rgb(252, 3, 127) - and
it comes with a full palette around it: five tints, five shades, the
semantic colours, the light surfaces and a **dark theme that was rebuilt
from scratch** as a plum (`#12070E`, `#1C0D16`, `#26121E`) instead of
WhatsApp's grey-green.

**The mark is the magenta shield.** It was measured, cropped, squared and
quantised into five PNG files: the 512 logo, the 192 and 512 manifest
icons, a maskable icon for Android and a 64 favicon. The manifest and the
iOS home-screen icon used to point at an SVG file, which iOS silently
ignores - so the app had no icon on any iPhone. That is fixed.

### 1. Two magentas, not one

White on `#FC037F` measures **3.85:1**. That is below the 4.5:1 that
WCAG asks of body text, and it is barely at the 3:1 that it asks of large
text. Printing the brand magenta on every label would have produced a
beautiful app with unreadable links.

So the vivid magenta is for **fills** - the send button, the badge, the
active tab, the app icon - and a second, darker magenta `#C4006B` is for
**text**: links, the active tab label, the author name, the tick of a read
receipt, the reaction count. White on `#C4006B` is **5.9:1**. Roughly
twenty rules were moved over, and the rule is now written down in
[docs/BRAND.md](BRAND.md) so the next screen follows it.

### 2. Danger stayed a true red

The danger colour is `#D32F2F`, and it is not a pinkish red. This was a
decision, not an accident: on a crisis screen the SOS button has to read
as *danger* and nothing else. A pink SOS button reads as another brand
button, and a person in trouble should not have to think about which of
the two reds on the screen is the one that alerts somebody.

### 3. The rename was total, and it costs something

Renaming the invisible identifiers means that a browser which had the old
application installed finds none of its keys. The session is gone, the
drafts are gone, and the end-to-end encryption identity has to be
re-created and re-published by every device of every user. The salts
behind the payment references and the watermarks were renamed as well, so
payments and watermarks signed with the old salt no longer verify.

That is acceptable before the launch and it is not acceptable after it.
It is the reason the rename was done in one wave, all at once, instead of
in pieces over several releases.

The PHP namespace stayed `App\`. There was no code identifier named after
the old brand, so there was nothing to rename there.

### 4. What changed on the wire and on the screen

| | Before | Now |
|---|---|---|
| The name | NexaChat | **JiSo** |
| The accent | `#0b7c6f` (teal) | **`#FC037F`** |
| The accent as text | the same teal | **`#C4006B`** (5.9:1 with white) |
| The outgoing bubble | `#d9f0ec` (pale teal) | **`#FFE6F2`** |
| The dark theme | WhatsApp's `#0B141A` / `#111B21` / `#00A884` | **a plum: `#12070E` / `#1C0D16` / `#FF3D93`** |
| The outgoing bubble in the dark theme | `#005c4b` | **`#4A0F2C`** |
| The danger colour | `#c0392b` | **`#D32F2F`** - still a true red |
| The icon | an SVG the platforms ignored | **five real PNGs**, incl. maskable and apple-touch-icon |
| The manifest | name "NexaChat", theme `#0b7c6f`, 2 SVG icons | **name "JiSo", theme `#FC037F`, 3 PNG icons, 3 shortcuts** |
| The localStorage keys | `nexa.settings`, `nexa.session.tokens`, ... | **`jiso.settings`, `jiso.session.tokens`, ...** |
| The browser events | `nexa:session`, `nexa:onboarding-done`, ... | **`jiso:session`, `jiso:onboarding-done`, ...** |
| The encryption database | `nexa-e2e` | **`jiso-e2e`** |
| The cache tag | `nexa-shell-v1` | **`jiso-shell-v1`** |
| The payment prefix | `nexa_` | **`jiso_`** |
| The API signature header | `X-NexaChat-Signature` | **`X-JiSo-Signature`** |
| The API title | "NexaChat API" | **"JiSo API"** |
| The invoices and the PDFs | "Generated by NexaChat" | **"Generated by JiSo"** |
| The package | `nexachat.zip` | **`jiso.zip`** |

### 5. The palette sheet

The whole system is drawn in one sheet -
**[docs/BRAND-PALETTE.png](BRAND-PALETTE.png)**: the mark, the brand
colour with its RGB, HSL and CMYK values, the five tints, the five shades,
the eight semantic colours, the light surfaces, the dark surfaces and the
colours in use, with the send button, an outgoing bubble, a link and the
red SOS button at the bottom.


---

## 26. The health of the installation, and the review of the log — Dec 4 2026

The site could say "ok" while the database was refusing every write, and it
could not say which of the four hundred endpoints were broken. There is now
one address that answers the question, and one tool that reads the log.

**The health report.** `GET /api/v1/health` (and the short `GET /health`)
answers with a kilobyte of JSON: the state of the database and how fast it
answers, whether the schema is complete, whether the storage can be written,
when the scheduled jobs ran for the last time, whether the mail and the push
are configured, how many endpoints the API has and how many failures the log
of the last day holds. The state is one of three words - `healthy`,
`degraded` or `down` - and the answer is `503` when the site cannot serve a
request, so a monitor reads the failure without reading the body.

The summary is public. It holds no secret and nothing that identifies a
person: the suite checks that the answer never names a password, a key or a
token. The detailed report (`?report=full`) names the tables, the feature
flags, the endpoints that sit behind a flag which is switched off, the
limits of the server and the check of every module - and it needs the token
of `HEALTHCHECK_TOKEN`, so it belongs to the operator and not to the street.

**The review of the log.** `scripts/log_report.php` reads the log of the
installation and the error log of the host, groups the failures, names the
file and the line of every one of them and says what to do about it. It
understands both formats - the JSON lines of the application and the plain
text of cPanel - and it attaches the call path of a fatal error to the
failure above it. Everything that looks like a secret, and every mail
address and IP number, is masked before it is printed, so the report can be
pasted into a ticket. It only reads: it never writes and never deletes.

**The log was incomplete.** Three things were missing, and all three are
fixed:

- The warnings of PHP never reached the log of the application; they went
  to the log of the host and nowhere else. A handler now writes them into
  the log of the application as well, and the warning that a caller hides
  with `@` is still hidden.
- An unhandled exception was logged with the message, but without the kind
  of exception and without the frames of the call. The entry now names the
  type and the call path, so the frame that has to be read is the one that
  is printed.
- The log grew one file per day and nothing ever removed the old ones. The
  housekeeping job now keeps the last thirty days.

**The server told its version to everybody.** Every answer carried
`X-Powered-By: PHP/8.5.13`. The header is taken off now; the version of the
host is of no use to a visitor.

**The report catches the mistake that is easiest to make.** A server whose
files were uploaded without running the installer answers `degraded` and
names the migrations that are waiting - which is exactly the failure that
made the chat answer `500` on a live installation.

---

## 27. The migration that only PostgreSQL understood — Dec 4 2026

The installation of a live server stopped with this:

```
Failed in 016_mobile_client.sql: SQLSTATE[42000]: Syntax error or access
violation: 1064 You have an error in your SQL syntax ... near
'WHERE `client_msg_id` IS NOT NULL' at line 3
```

The migration created the index of the idempotency key like this:

```sql
CREATE UNIQUE INDEX `ux_messages_client_msg_id`
    ON `messages` (`sender_id`, `client_msg_id`)
    WHERE `client_msg_id` IS NOT NULL;
```

The `WHERE` makes it a **partial index**, and a partial index is
PostgreSQL syntax. MySQL and MariaDB do not know it, so the statement was
refused and the installation stopped - on a server that had been running for
months, in the middle of the upgrade that the phone needed.

The plain unique index does the same job, because both engines treat every
NULL as different from every other NULL: the rows of the browser client,
which send no key, never collide with each other, and the rows of the phone,
which do send one, collide only with their own.

**Why it got that far.** The suite of the application runs on SQLite, and
SQLite never reads the MySQL migrations - so a statement that only
PostgreSQL understands passes the whole suite and fails on the server of a
customer. Three things are done about it now:

1. The migrations of MySQL were checked against a **real MariaDB 10.11**:
   the installer was run against it from an empty database, and the whole
   suite - 690 checks - was run against it as well. It passes.
2. `tests/sqlcheck.py` now refuses a statement that MySQL does not accept:
   a partial index, `ADD COLUMN IF NOT EXISTS` and `CREATE INDEX IF NOT
   EXISTS` (the last two are MariaDB extensions; MySQL refuses them). It
   found three more files - 001, 002 and 003 - that would have stopped the
   installation of a MySQL user in exactly the same way. They are fixed.
3. The index of the idempotency key was also missing from the **SQLite**
   base schema. It was only ever created by the migration, so a fresh
   SQLite installation had it by luck. The two schemas now agree.

**The health report learned to see it.** A missing column and a missing
index are not the same thing, and the second one is worse: without the
unique index of the idempotency key the same message can be stored twice,
and no column is missing. The report now checks the fifteen indexes the
code depends on and names the one that is gone - `messages.ux_messages_client_msg_id`
- instead of saying that the schema is complete.

---

## 28. The two bugs the log found — Dec 4 2026

The log of the application did not hold the warnings of PHP before this
change: they went to the log of the host and nowhere else. With the handler
that writes them into the log of the application, the suite found two of
them on its first run:

**Every video call created an audio room.** `CallService::initiate()` read
the kind of the call from `$kind` - a variable that does not exist there;
the call carries `$type`. The comparison was therefore always false, and
the signalling room of a video call was created as an audio room. The call
connected and the screen showed the picture, because the media stream does
not depend on the name of the room - but the room said something that was
not true.

**A verification wrote a warning instead of a value.** `VerificationService`
passed `(int) $existing['id'] ?? 0` to the identity registry. The cast
binds tighter than `??`, so the array was read before the operator could
protect it: PHP wrote "Trying to access array offset on value of type null"
every time a person verified their identity for the first time. The value
that was sent was right (`0`), the warning was not.

Both are fixed, and both are of the kind that the host used to swallow:
nothing broke, something was just wrong.
