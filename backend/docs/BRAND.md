# The JiSo brand

JiSo is a messaging platform. The identity was rebuilt from scratch so that
the product cannot be mistaken for WhatsApp: the name changed, the mark
changed, and the colour system was replaced completely.

The short version:

* **Name:** JiSo
* **Brand colour:** `#FC037F` - a vivid magenta
* **Mark:** the magenta shield, as a rounded-square app icon
* **The rule that makes it work:** the brand colour is for *fills*, and a
  darker variant (`#C4006B`) is for *text*. White on `#FC037F` is only
  3.85:1, which is below the 4.5:1 that WCAG asks of small text.

---

## 1. The mark

The source mark is the **magenta shield**: a shield shape in the brand
magenta with the chat bubble inside it. The pink shape occupies the box
`(60, 67) - (1193, 1187)` of the source image - a square of 1134 px with a
corner radius of 214 px, which is the shape that is now the app icon.

The mark ships as **PNG, not SVG**, because that is what the platforms
actually accept:

| File | Size | Where it is used |
|---|---|---|
| `public/assets/img/logo.png` | 512 x 512, transparent, rounded corners | The sign-in card, the sidebar, the boot screen |
| `public/assets/img/icon-192.png` | 192 x 192 | The web app manifest |
| `public/assets/img/icon-512.png` | 512 x 512 | The web app manifest, the splash screen |
| `public/assets/img/icon-maskable.png` | 512 x 512, the mark at 78 % on a `#FC037F` field | The Android adaptive icon |
| `public/assets/img/favicon.png` | 64 x 64 | The browser tab |

The old setup pointed the manifest *and* the iOS apple-touch-icon at an SVG
file. iOS ignores SVG, so the home-screen icon was missing on every iPhone.
That is fixed: both now point at real PNGs.

**Rules for the mark**

* Keep the clear space around it equal to the height of the chat bubble.
* Never place the mark on a light pink field; the silhouette disappears.
* On a photograph, put it on the solid `#FC037F` rounded square.
* The maskable icon carries the mark at 78 % of the canvas because Android
  crops the edges of the icon to whatever shape the launcher wants.

---

## 2. The colour system

### 2.1 The core

| Token | Hex | RGB | HSL | CMYK | What it is for |
|---|---|---|---|---|---|
| `--accent` | `#FC037F` | 252, 3, 127 | 330, 98 %, 50 % | 0, 99, 50, 1 % | **Fills only** - the send button, the active tab, the brand square |
| `--accent-hover` | `#E6006F` | 230, 0, 111 | 331, 100 %, 45 % | 0, 100, 52, 10 % | The pressed state of an accent fill |
| `--accent-ink` | `#C4006B` | 196, 0, 107 | 327, 100 %, 38 % | 0, 100, 45, 23 % | **Text and links** on a light surface |
| `--accent-soft` | `#FFE6F2` | 255, 230, 242 | 331, 100 %, 95 % | 0, 10, 5, 0 % | The quiet background of an accent element (a chip, an outgoing bubble) |
| `--accent-contrast` | `#FFFFFF` | - | - | - | The text on top of an accent fill |

**Why there are two magentas.** White on `#FC037F` measures **3.85:1**, and
white on `#E6006F` measures **4.57:1**. Both are below the 4.5:1 that WCAG
2.1 asks of body text, and the first one is well below the 3:1 that it asks
of large text. So the vivid brand magenta stays where the text is large or
where it is a shape - the send button, the app icon, the brand square - and
`#C4006B` carries every link, tab label and small piece of brand text.
White on `#C4006B` is **5.9:1**.

### 2.2 The tints and the shades

Tints are the brand mixed with white, shades are the brand mixed with black.
The percentage is the share of brand colour in the mix.

| Tint | Hex | RGB | HSL | CMYK | Shade | Hex | RGB | HSL | CMYK |
|---|---|---|---|---|---|---|---|---|---|
| 80 % | `#FD3599` | 253, 53, 153 | 330, 98 %, 60 % | 0, 79, 40, 1 % | 80 % | `#CA0266` | 202, 2, 102 | 330, 98 %, 40 % | 0, 99, 50, 21 % |
| 60 % | `#FD68B2` | 253, 104, 178 | 330, 97 %, 70 % | 0, 59, 30, 1 % | 60 % | `#97024C` | 151, 2, 76 | 330, 97 %, 30 % | 0, 99, 50, 41 % |
| 40 % | `#FE9ACC` | 254, 154, 204 | 330, 98 %, 80 % | 0, 39, 20, 0 % | 40 % | `#650133` | 101, 1, 51 | 330, 98 %, 20 % | 0, 99, 50, 60 % |
| 20 % | `#FECDE5` | 254, 205, 229 | 331, 96 %, 90 % | 0, 19, 10, 0 % | 20 % | `#320119` | 50, 1, 25 | 331, 96 %, 10 % | 0, 98, 50, 80 % |
| 10 % | `#FFE6F2` | 255, 230, 242 | 331, 100 %, 95 % | 0, 10, 5, 0 % | 10 % | `#19000D` | 25, 0, 13 | 329, 100 %, 5 % | 0, 100, 48, 90 % |

Only `#FFE6F2` (the 10 % tint) is in the app today - it is
`--accent-soft`, and it is also the colour of an outgoing bubble.

### 2.3 The colours that mean something

These carry a meaning, so they are never borrowed for decoration.

| Meaning | Light | On it | Dark | On it |
|---|---|---|---|---|
| Danger, SOS, delete | `#D32F2F` | 4.98:1 with white | `#FF6B6B` | 7.12:1 with `#12070E` |
| Danger background | `#FDEAEA` | - | `#3A1620` | - |
| Warning | `#8A6100` | 5.54:1 with white | `#E3B341` | 10.16:1 with `#12070E` |
| Warning background | `#FDF1D6` | - | `#3A2F14` | - |
| Success, online, paid | `#167A3C` | 5.41:1 with white | `#3BA55D` | 6.33:1 with `#12070E` |
| Success background | `#DFF3E5` | - | `#16301F` | - |
| Shield of an encrypted chat | `#15803D` | 5.02:1 with white | `#4ADE80` | 11.34:1 with `#12070E` |
| Shield background | `#DCF3E4` | - | `#123524` | - |

**The danger colour stays a true red.** `#D32F2F` is not a tint of the
brand and it is not a pinkish red. On a crisis screen the SOS button has to
read as *danger* and nothing else; a pink SOS button would read as another
brand button, and a person in trouble would have to think about it. This
was a deliberate decision, not an accident of the palette.

### 2.4 The surfaces

| Token | Light | Dark |
|---|---|---|
| `--bg` | `#F0F2F5` | `#12070E` |
| `--surface` | `#FFFFFF` | `#1C0D16` |
| `--surface-2` | `#F7F8FA` | `#26121E` |
| `--surface-3` | `#ECEEF1` | `#331A26` |
| `--elevated` | `#FFFFFF` | `#22101A` |
| `--text` | `#10151C` | `#F7EEF3` |
| `--text-muted` | `#5B6674` | `#C3A7B7` |
| `--text-faint` | `#8B95A3` | `#9A7D8D` |
| `--border` | `#DFE3E8` | `#3A1F2D` |
| `--border-strong` | `#C8CED6` | `#4D2B3C` |
| `--bubble-in` | `#FFFFFF` | `#26121E` |
| `--bubble-out` | `#FFE6F2` | `#4A0F2C` |

The text tokens were measured against the surfaces they sit on, because
a palette that is only "nice" is not a palette that is usable:

| Pair | Light | Dark |
|---|---|---|
| `--text` on `--surface` | 18.32:1 | 16.52:1 |
| `--text-muted` on `--surface` | 5.84:1 | 8.52:1 |
| `--text-faint` on `--surface` | 3.03:1 | 5.09:1 |
| `--text` on `--bubble-out` | 15.58:1 | - |

`--text-muted` passes 4.5:1 on both themes and carries every secondary
line. `--text-faint` is **3.03:1** on the light surface, so it is only
allowed on content that is decorative - a timestamp, a counter, a
placeholder - and never on a message, a price, a name or a warning.

The dark theme is a **plum**, not a grey: the surfaces are the brand colour
taken down to near-black, so the app still looks like JiSo when the phone is
in dark mode. The old dark theme used WhatsApp's own dark palette
(`#0B141A`, `#111B21`, `#00A884`) - that was the single strongest visual
link to WhatsApp in the old code, and it is gone.

### 2.5 The accent in the dark theme

| Token | Dark value |
|---|---|
| `--accent` | `#FF3D93` |
| `--accent-hover` | `#FF6CAB` |
| `--accent-ink` | `#FF6CAB` |
| `--accent-soft` | `#3A0D26` |
| `--accent-contrast` | `#2A001A` |

The dark accent is lighter than the light one, because a saturated
`#FC037F` on a near-black surface vibrates. The dark text colour is the
near-black `#2A001A`, not white, so the accent fill keeps its weight.

---

## 3. How to use it in the code

Every colour in the app comes from a CSS custom property in
`public/assets/css/app.css`. **Never write a hex value in a rule.** The
light values are in `:root`, and the dark values are in two places: the
`[data-theme="dark"]` block and the
`@media (prefers-color-scheme: dark) [data-theme="system"]` block. Both
have to be changed together, or the app breaks when the phone follows the
system.

The decision that has to be made at every call site:

> **Is the brand colour a fill, or is it text?**

* Fill - a button, a badge, the active tab underline, the brand square:
  use `--accent`, with `--accent-contrast` on top of it.
* Text - a link, a label, an author name, a tick, a reaction count:
  use `--accent-ink`.
* Background - a chip, an outgoing bubble, a soft panel: use
  `--accent-soft`, with `--accent-ink` for the text on it.

Roughly twenty rules were changed from `--accent` to `--accent-ink` when
the palette was applied. That is the rule: **if the brand colour is the
foreground, it is `--accent-ink`.**

The test suite enforces the other half of the rule: `tests/csscheck.py`
fails when a rule uses a colour that the palette does not define.

---

## 4. Where the brand lives

| Place | File |
|---|---|
| The colour system | `public/assets/css/app.css` |
| The title, the theme colour, the icons | `public/app.html` |
| The installable app | `public/manifest.webmanifest` |
| The service worker cache | `public/sw.js` |
| The sidebar brand and the boot mark | `public/assets/js/app.js` |
| The sign-in card | `public/assets/js/views/auth.js` |
| The application name | `config/config.php` (`APP_NAME`) |
| The sign-off on the API | `api/v1/routes.php` (`X-JiSo-Signature`) |
| The name on the invoices and the PDFs | `src/Http/Domain/…/PdfWriter.php`, `DocumentPdf.php` |
| The legal pages and the emails | `sql/seed.php` |
| The API reference title | `docs/openapi.yaml` (generated - never edited by hand) |

---

## 5. The name in the code

The rename was total. The invisible identifiers were renamed as well, so
that nothing in the running app still says NexaChat:

| Old | New |
|---|---|
| `nexa.settings`, `nexa.session.tokens`, `nexa.features`, `nexa.device.id` | `jiso.settings`, `jiso.session.tokens`, `jiso.features`, `jiso.device.id` |
| `nexa.cache.*`, `nexa.draft.*`, `nexa.device.name` | `jiso.cache.*`, `jiso.draft.*`, `jiso.device.name` |
| The IndexedDB database `nexa-e2e` | `jiso-e2e` |
| The cache tag `nexa-shell-v1`, the queue `nexa-offline-queue`, the push key `nexa-push` | `jiso-shell-v1`, `jiso-offline-queue`, `jiso-push` |
| The events `nexa:session`, `nexa:terms-required`, `nexa:terms-accepted`, `nexa:onboarding-done` | `jiso:session`, `jiso:terms-required`, `jiso:terms-accepted`, `jiso:onboarding-done` |
| The settings `nexa.payment.secret`, `nexa.watermark.secret` | `jiso.payment.secret`, `jiso.watermark.secret` |
| The payment reference prefix `nexa_` | `jiso_` |
| The ad network client id `nexachat.` | `jiso.` |

**What this costs.** A browser that had the old application installed finds
none of its keys: the session is gone, the drafts are gone, and the
end-to-end encryption identity has to be re-created and re-published. Every
device of every user has to re-register its encryption key. This is
acceptable before the launch and it is not acceptable after it, which is
why the rename was done in one single wave instead of in pieces.

The salts `jiso.payment.secret` and `jiso.watermark.secret` were renamed
as well. Payments and watermarks that were signed with the old salt no
longer verify. The same rule applies: fine before the launch, not fine
after it.

The PHP namespace stayed `App\` - there is no code identifier that was
named after the old brand, so there was nothing to rename there.

---

## 6. Where to print

The full sheet, with the tints, the shades, the semantic colours, both
themes and the colours in use, is in
**[docs/BRAND-PALETTE.png](BRAND-PALETTE.png)** (1600 x 1180).

For a printer, the two colours that matter are:

* `#FC037F` - Pantone 191 C is the nearest match; ask for a proof, because
  a magenta that is 50 % cyan will print darker and duller than the screen.
* `#12070E` - the dark background of the dark theme, a near-black plum.
