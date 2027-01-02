# Mobile App Platform

The server-side foundation for native apps (iOS and Android) on any Joinery
deployment. An app is a native shell — login, account forms, navigation,
settings — around the authenticated web surface: every `/profile` page renders
inside the app through a chrome-less webview, and any surface can later be
promoted to a native screen without auth or navigation rework.

Three server pieces make this work, all client-agnostic:

1. **Navigation endpoint** — `GET /api/v1/app/navigation` returns the user's
   menu as a routing table for the app's tab bar and More list.
2. **Web-session bridge** — `POST /api/v1/auth/web_session` + `/app_bridge`
   turn the app's API session key into a web session for the webview, with no
   second login.
3. **App display mode** — bridged web sessions render pages without site
   chrome (header, navigation, footer).

Everything else an app consumes is the standard API surface: session keys
(`docs/api.md` § Auth Endpoints), actions, and form JSON
(`docs/formwriter.md` § JSON Output Mode).

## Navigation endpoint

`GET /api/v1/app/navigation` — requires an app **session key** (machine keys
and browser sessions get 403). Served by `includes/ApiAppEndpoint.php`.

The source is the seeded profile menu store (`amu_admin_menus`, location
`user_dropdown`) — the same store every web theme renders — so adding a core
entry in `admin_menus.json` or a plugin `profileMenu` entry makes it appear in
every shipped app with no release. Standard store filters apply: the entry's
`permission` vs the user's, `visibility` (app users are always signed in),
`settingActivate`, and `disable`. Entries the native shell owns (sign in/out,
sign up, forgot password) are excluded.

Response shape:

```json
{
    "data": {
        "tabs": ["core-profile", "core-calendar", "mailbox"],
        "entries": [
            {
                "slug": "core-profile",
                "title": "My Profile",
                "icon": "user",
                "order": 50,
                "destination": { "type": "web", "url": "/profile" }
            }
        ]
    }
}
```

- **`entries`** — every menu entry this user gets, ordered. Each has a
  `destination` the client resolves version-safely: `{type: "web", url}`
  renders in the authenticated webview; `{type: "native", screen,
  fallback_url}` renders the named native screen when the shipped client
  recognizes `screen`, otherwise loads `fallback_url`. Promoting a surface to
  native is a destination change — old app versions keep working through the
  fallback.

  A menu entry names its native screen with a `nativeScreen` key on the
  entry in `admin_menus.json` or the plugin's `plugin.json` `profileMenu`
  (stored as `amu_native_screen` by the menu sync). A non-empty value flips
  that entry's destination to `{type: "native"}` with the entry's URL as the
  fallback. Worked examples: the mailbox plugin's mailbox entry
  declares `"nativeScreen": "mailbox"` (rendered by JoineryMailKit), the core
  `core-calendar` entry in `admin_menus.json` declares `"nativeScreen":
  "calendar"` (rendered by JoineryCalendarKit), and the joinery_ai plugin's AI
  Chat entry declares `"nativeScreen": "ai_chat"` (rendered by
  JoineryAIChatKit); every other client keeps the web page.
- **`tabs`** — the slugs pinned to this app's tab bar, in order; everything
  else belongs in the More list. Configured by the `app_navigation` setting: a
  JSON map of `client_app` (the client header value) → ordered slug list, with
  a `default` key for apps without their own entry. Slugs the user did not
  receive are dropped.

## Web-session bridge

The app authenticates once (`POST /api/v1/auth/login`) and holds a session
key. When a webview needs the web surface, the app derives a web session from
that key — the user never sees a web login page.

**Minting:** `POST /api/v1/auth/web_session` with the session key. Body:
`{"target": "/profile/calendar"}` — a same-origin relative path (absolute
URLs, protocol-relative `//host` forms, backslashes, and raw whitespace are
rejected 400; omitted defaults to `/`). An app's own session key only: browser
sessions already are a web session (403), machine keys are integration
credentials, not devices (403), and a linked computer's key opens Drive alone
([API § A linked computer's key](api.md#a-linked-computers-key), 403). Returns:

```json
{ "data": { "bridge_url": "/app_bridge?token=…64 hex…", "expires_in": 60 } }
```

**Consumption:** the webview loads `bridge_url`. `/app_bridge`
(`logic/app_bridge_logic.php`) claims the token atomically — single-use by
construction — verifies the originating key is still live, starts a normal
web session for the key's user (session id regenerated), marks it
**app-context** with the originating `apk_api_keys` id and `client_app`, and
302s to the target. Invalid, used, or expired tokens render an "expired link"
page (HTTP 410); the app's recovery is minting a fresh token.

An ordinary browser (Safari, Chrome, Edge, Firefox) and a request another
site's page sent (`Sec-Fetch-Site: cross-site` or `same-site`) get the same
page and the token stays unspent: a bridge link sent to someone would
otherwise sign their browser in as the sender. A webview keeps the name its
system gives it (Android's says `; wv)`, an iPhone's has no `Safari/`); an app
that sets a user agent of its own must not look like a browser.

Tokens live in `abt_app_bridge_tokens` (`data/app_bridge_tokens_class.php`):
60-second TTL, stored as SHA-256 hashes, purged opportunistically on mint.
The plaintext exists only in the mint response and is never logged.

**Lifetime coupling:** an app-context web session is valid only while its
originating API key is. `SessionControl` re-verifies the key (throttled to
`app_bridge_key_check_seconds`, default 60; `0` = every request) and ends the
session when the key is revoked, expired, or gone, or opens no website session
(`ApiKey::opens_web_session()`). Revoking the key — app
logout, the App Sessions page at `/profile/security`, or a password change —
therefore kills both the app's API access and its webview session in one
gesture.

**App behavior:** bridge on first webview use; the webview cookie store
persists the session across launches; on detecting a logged-out response the
shell silently re-bridges and retries once before surfacing anything.

## App display mode

App-context sessions render pages without the site header, navigation, and
footer — page content and the `jy-ui` design system only. The native shell
supplies titles and back navigation.

The decision lives in one place: `PublicPageBase::show_site_chrome()` (false
for app-context sessions). Every theme wraps its chrome markup in it:

```php
<?php if ($this->show_site_chrome()): ?>
<nav class="site-nav">…</nav>
<?php endif; ?>
```

Only the visual chrome is conditional — stylesheets, scripts, and content
wrappers stay unconditional. `PublicPageBase` also adds a `jy-app-mode` body
class as a CSS hook and suppresses the admin bar for app-context sessions.
Themes must apply the same wrap to their header and footer blocks; the check
is a constant `true` for all ordinary traffic, so wrapped chrome renders
byte-identically outside app mode.

A page inside the app shows no cookie banner (`ConsentHelper`) and, as nobody can
refuse a tracker there, carries no `tracking_code`.

An app session's pages are never interrupted by the setup wizard
(`SetupSteps::shouldInterrupt()`): the page the app opened is the page shown.

## Settings

| Setting | Default | Purpose |
|---|---|---|
| `app_navigation` | `{"default": ["core-profile", "core-calendar", "mailbox"]}` | Per-app tab-bar pinning (JSON map of `client_app` → ordered slugs) |
| `app_bridge_key_check_seconds` | `60` | How often a bridged session re-verifies its originating key |
| `api_min_client_versions` | `{}` | Per-app minimum client versions (HTTP 426 gate, `docs/api.md` § Client Versioning) |
| `api_session_key_lifetime_days` | `365` | Session key expiry |
| `app_return_schemes` | `com.getjoinery.member` | The apps `/unlock_app` may go back to, by their own address scheme, separated by commas ([API § A phone that opens Private content](api.md#a-phone-that-opens-private-content)) |

## JoineryKit (iOS client core)

The native iOS core is **JoineryKit**, a standalone Swift package with no
brand knowledge — every branded app is a thin target that injects a
`JoineryConfig` and mounts `JoineryAppRoot`. The source lives in this repo
at `{repo root}/ios/` (outside `public_html`, so it is never web-served or
packaged into node upgrades): `ios/joinery-kit` is the package,
`ios/joinery-member-ios` the reference app (XcodeGen `project.yml`,
regenerate with `xcodegen generate`). Builds run on the Mac mini
(`ssh macmini`) against a synced build area at `~/dev/joinery-ios` — the
gate runners rsync `ios/` there before building; the repo checkout on the
dev box is the single source of truth.

What the kit provides:

- **APIClient** — the one HTTP chokepoint: key headers, `client-app` /
  `client-version` headers (hyphen form), automatic `Idempotency-Key` on
  action submits, and error-envelope mapping onto a typed `JoineryAPIError`.
  API JSON is parsed with an order-preserving parser (`JSONValue`) because
  form `options` order is meaningful and Foundation's decoders lose it.
- **SessionController + KeychainStore** — login (`auth/login` with a
  `device_label`; when the server answers `SecondFactorRequired` the login
  screen asks for an authenticator or backup code and sends the same sign-in
  again with `totp_code`), Keychain-only secret storage, launch bootstrap via
  `auth/session`, logout (`auth/logout`), and global handling of two
  cross-cutting signals: any 426 flips the app into the blocking
  `UpgradeRequiredView`, and a 401 on an authenticated call (key revoked —
  App Sessions page or password change) signs the app out — when the key it
  refused is still the one in use, so a late answer signs nobody out. A sign-in
  whose key the phone cannot store fails and ends that key. An account whose
  second factor is a passkey asked at every sign-in cannot sign in here: the
  kit has no passkey sign-in.
- **Account holds** — a 403 `AccountHold` on any call, or a `hold` in
  `auth/session` at launch or sign-in, puts the app in `State.held`:
  `AccountHoldView` shows only the settling page (`data.settle`, through the
  web-session bridge) and a Sign Out button. Every page load asks
  `auth/session` again: no hold enters the app; a settled password change
  revoked the key, so the 401 returns it to sign-in.
- **Generic form renderer** — `FormScreen` fetches
  `GET /api/v1/form/{action}`, renders every schema-v1 field type
  (`docs/formwriter.md` § JSON Output Mode) including `visibility_rules`
  with web-identical trigger semantics, submits to
  `POST /api/v1/action/{action}`, and maps 422 field errors back onto
  controls. A definition with an unknown field type or a newer
  `schema_version` renders a per-form "update the app or use the website"
  fallback, so old binaries survive new server-side field types.
- **Navigation shell** — `NavigationShell` renders the signed-in surface
  from `GET /api/v1/app/navigation`: server-pinned entries fill the tab bar
  (at most four; the last slot is always More), everything else plus the
  native Settings screen lands in the More list. Destinations resolve
  version-safely (`NavDestination`): `web` renders in the authenticated
  webview; `native` renders the named screen when the build recognizes it
  and its `fallback_url` otherwise. Screen names resolve against the kit's
  own screens first (`settings`), then `NativeScreenRegistry` — the table
  layered modules add their screens to at app launch
  (`JoineryMail.registerScreens()` registers `mailbox`). Server icon names
  map onto SF Symbols with a neutral fallback. The shell refreshes the user
  summary and the navigation table on every foreground, so menu changes
  appear and a session revoked from the web signs the app out without a
  relaunch.
- **Webview component** — `WebScreen` is how every web destination renders,
  implementing the whole webview contract in one place
  (`WebSessionCoordinator` + `WebScreen`): first use mints a bridge URL
  (`POST /api/v1/auth/web_session`) and drives the webview through it; the
  bridged session lives in the shared persistent cookie store, so later
  screens and later launches load their targets directly. A `/login`
  redirect (bridged session gone) or an expired bridge token (410) triggers
  one silent re-bridge back to the intended path; a dead API key makes the
  re-bridge mint 401, which signs out the whole app. Link policy: same-origin
  navigations stay in-webview; off-site links, `mailto:` and `tel:` leave the
  app (Safari, Mail, Phone); any other scheme does nothing (`OutsideLinks`,
  the one rule for every address that leaves the app); subframes are untouched.
  The native bar shows the page
  title and a history-back chevron; pull-to-refresh, file uploads (WKWebView
  native pickers), downloads (handed to the share sheet and deleted when it
  closes, `OpenedFiles`), JS alert/confirm/prompt
  as native panels, and loading/error/offline-retry states are built in.
  The webview stays inside the safe area — extending under the native tab
  bar would leave fixed-bottom web UI (cookie consent, sticky action bars)
  visible but untappable behind it.
  Every sign-out empties the whole web store (`WebStore`), and a new bridge
  waits until that is done.
- **Native screens** — `LoginView`, the two-step native password-reset flow
  (`password_reset_1`, code entry from the emailed link, `password_reset_2`
  with the code round-tripped via query context), `SettingsView` (user/tier
  summary from `auth/session`, the account forms, the App Sessions page as a
  webview destination, sign out), and `UpgradeRequiredView`.

Brand configuration surface (`JoineryConfig`): `baseURL`, `clientApp`,
`clientVersion`, `appName`, `appStoreURL`, `registrationEnabled` (off by
default — enabling in-app registration triggers Apple's account-deletion
requirement), `accentColor`, `siteChoice` (off by default, next section).

### The site a member app opens

An app with `siteChoice` asks for the address of the person's own site; the
member app does, and a branded app keeps its one `baseURL` and shows none of
this. iOS only; the Android app opens its one address.

- **Your site** (`SiteView`) is the first screen of a fresh install. The address
  becomes https and a plain host (`SiteAddress`): a path, a name and password
  and `http://` are dropped, other letters take their `xn--` form, and a host
  without a dot or an address with a port is refused, because web pages are told
  apart from other sites by host.
- **Is it a Joinery site?** (`SiteCheck`) `GET /api/v1/form/password_reset_1`
  with no key must answer JSON with a text `api_version`; a 426 shows the site's
  words. A redirect is followed for this question only, at most three times: the
  next host goes through the same address rule and is asked the same path.
- **Sign-in** names the host and has **Change**. The update-needed screen and a
  menu that does not load have **Use Another Site**, which signs the phone out
  without asking the site and says that the phone stays on that site's Security
  page.
- **A key belongs to the site that gave it.** `KeychainStore` keeps the site and
  both halves of the key in one item. A stored key without a site belongs to the
  app's own `baseURL`. At start the stored key names the site, then the
  remembered address. The new-mail check asks the key's site.
- **Another site is another `SessionController`.** The one before is retired: a
  late answer to it changes nothing on the phone.
- **A change clears the phone** (`SiteChange.clear`), because members and
  mailboxes are numbered from 1 on every site: every stored note whose name
  starts with `joinery.` except the remembered address and how soon the mail key
  locks, the device key, opened files, the web store, cookies and caches, and
  what a module registered with `SiteChange.atChange` (mail: the search index)
  and `SiteChange.atSignOut` (mail: the new-mail marks, shown notifications and
  the number on the icon). Only then is the new address written.

Two rules for new code: a stored note's name starts with `joinery.`, and work
that waits for the site and then writes on the phone asks after the wait whether
it is still signed in as it began (`HeldKeys.epoch`, or the stored key).

Control accessibility identifiers are stable API for UI tests: form controls
use their server field names, and screens use prefixed ids
(`site_*`, `login_*`, `settings_*`, `form_*`, `reset_*`, `upgrade_*`, `nav_*`,
`web_*`, `mail_*`, and `more_{slug}` for More-list rows).

## JoineryMailKit (native mail module)

**JoineryMailKit** is the first native content surface — the same package
repo, second product (`ios/joinery-kit/Sources/JoineryMailKit`, depends on
JoineryKit). An app adds the product and calls `JoineryMail.registerScreens()`
in its init; the server's `mailbox` navigation destination then renders these
screens, and builds without the module keep the web reader via the fallback
URL.

The screens consume the `mailbox/*` actions
(`plugins/mailbox/docs/overview.md` § API Surface) — the same
`MailboxService` brain as the web reader, so every read/star/archive/spam
change is immediately visible in both:

- **Mailbox screen** (`MailboxScreen` + `MailboxStore`) — Gmail-style thread
  list: colored-initial avatars, bold unread rows, star toggles, snippet
  lines; views (Inbox / Starred / All Mail / Spam) and a mailbox switcher in
  the toolbar menu; server-side search (`.searchable`, submit-to-search);
  swipe actions (archive full-swipe, read/unread toggle); pull-to-refresh
  and page-on-scroll (50/page). A toolbar compose button
  (`square.and.pencil`, disabled unless `can_compose`) opens `ComposeSheet`
  in new-message mode.
- **Thread view** (`ThreadDetailView` + `MessageCardView`) — subject header,
  message cards with older messages collapsed; opening marks the thread read
  (the reader's explicit `mark_read`); HTML bodies render in a sandboxed
  `WKWebView` (content JavaScript off; a tapped web, mail or phone link opens
  externally and nothing else leaves the page; height
  self-measured); plain bodies render as native text; inline images arrive
  as signed URLs already rewritten server-side; attachment chips download
  via their signed URL into the share sheet. Toolbar: archive, mark unread,
  spam/not-spam, delete.
- **Compose** (`ComposeSheet`) — reply / reply-all / forward / new message
  with To/Cc/Subject and body. Deliberately lean: for reply/forward the
  server quotes the original, normalizes the subject, applies threading
  headers, and resolves the sending identity from the source message; for a
  new message there is no source, so the sheet shows a From `Picker` over
  the granted mailboxes (`MailboxStore.home.mailboxes`, preselecting
  `selectedAlias`) and the server takes the picked `alias_id` as the
  identity instead, with no quoted-original footer text. An attach menu
  offers Photo Library (HEIC transcoded to JPEG) and Files (any type, no
  allowlist — matching the server's policy); picked files show as removable
  chips. An attachments-only send goes out as `multipart/form-data` to
  `mailbox/send` (`APIClient.submitMultipart`, field
  `attachments[]`), otherwise the plain JSON action — the same
  `ChatAPI.send()` shape the AI chat composer uses. Client-side preflight
  mirrors the server's caps (10 files, 10 MB per file, 25 MB total) but the
  server is the authority; a rejected send keeps the draft and attachments in
  the sheet. Forwards still re-attach the original's attachments
  server-side; a sent copy with new uploads shows them in the thread view
  once the manifest persists — no separate rendering path.
- **Labels/move picker** (`FolderPickerSheet`, opened from a thread's
  `mail_folders` toolbar button) — the web reader's `buildFolderControl()`
  exclusive-vs-non-exclusive model as a native sheet: an exclusive feed (an
  IMAP mailbox where a message lives in exactly one folder) gets a
  single-pick "Move to" that relocates the thread on selection; a
  non-exclusive feed (Gmail-style custom labels) gets checkbox "Labels" that
  toggle membership independently. Both end with a create-folder/label row.
  All three operations ride the existing `mailbox/thread_action`
  (`set_membership`, `create_folder`) — no server change. The labels are the
  thread's mailbox's own (a label belongs to one mailbox), and the server
  changes only messages of the label's mailbox. The button is
  hidden entirely when the thread's mailbox has no tracked folders yet,
  matching the web and Android pickers exactly (there is no empty-state
  affordance to create the first one from the button itself).

Fortress mail, drafts, on-phone search, mail rules on relay-sealed mail, AI on
the person's own model and new-mail notifications: § Fortress mail, drafts,
search and notifications in the native mail modules.

Not in the module (the web reader remains for them): filter management, spam
settings.

## JoineryCalendarKit (native calendar module)

**JoineryCalendarKit** is the native personal-calendar surface — same
package repo, third product (`ios/joinery-kit/Sources/JoineryCalendarKit`,
depends on JoineryKit). An app adds the product and calls
`JoineryCalendar.registerScreens()` in its init; the server's `calendar`
navigation destination then renders these screens.

The screens consume the core calendar actions (`docs/calendar.md` § API
surface) — the same aggregation and write path as `/profile/calendar`, so
every entry is immediately visible on both:

- **Calendar screen** (`CalendarScreen` + `CalendarStore`) — a month grid
  (leading-blank cells honoring the device's first weekday, colored event
  dots per day, today ring, selected-day fill) over a selected-day agenda;
  chevrons and horizontal swipe change months, "Today" returns; each month
  fetches its window padded a week per side. An item is on each of its days in
  that window (`CalDisplay.span`, `dayKeys`), by the rule of `docs/calendar.md`:
  a timed item's days are read in the device timezone, an all-day item's in its
  own `timezone`, and an item that ends at midnight is not on the day after.
  All-day items come first.
- **Agenda rows** — native entries open the entry editor; projected items
  (events, bookings) show their type chip and push their web page in the
  authenticated webview (`WebScreen`) — the calendar never edits what it
  doesn't own. An item over several days says "from 9:00 AM" on the first,
  "All day" in between and "until 5:00 PM" on the last (`CalDisplay.timeLabel`).
  An item whose `status` is `cancelled` is struck through and pale, a
  `tentative` one has a dashed outline, and the row says the word.
  Items have the color the feed gives them, which for an entry is its
  calendar's, and the feed leaves out calendars the member has hidden.
- **List of calendars** (`CalendarListSheet`) — opened by a button on the
  calendar screen: one row for each calendar, then one for each other kind of
  item (`calendar_list`), with a checkbox in its color. A tap moves the tick
  at once and goes to the site (`calendar_save`, `calendar_source_save`); taps
  go out one at a time, and after the last one the list is what the site
  answered and the calendar is read again. A refused change puts the tick back
  and the sheet says why. "Add or change calendars" opens the web calendar in
  the authenticated webview, and the calendar is read again on the way back. A
  site without `calendar_list` gives no list: no button, and no calendar
  field.
- **Entry editor** (`EntryEditorSheet`) — title, calendar, start and end date,
  all-day or timed, block-availability toggle, and the full recurrence surface
  (frequency, interval, weekly day chips, monthly same-day / ordinal-weekday,
  ends never / on date / after N). A new start date moves the end date by as
  many days, so the length stays (`EntryDays`); one occurrence of a series
  opens with its own two dates. The save sends `end_date`, and the site checks
  the dates and times: its answer is shown in the form. On a site whose
  `calendar_entry` gives no `end_date`, the end date shown is the start date.
  Recurring edits and deletes ask for scope (this / future / all) exactly like
  the web modals; a "this occurrence only" save sends no recurrence (the
  series keeps its own). Wall-clock values go up with the entry's stored
  timezone on edit, the device zone on create; the server does all timezone
  math. The calendar field is there when the member has more than one: a new
  entry starts on the default and sends the one shown, an edit sends one only
  when the member picked another.

Accessibility ids (`cal_*`) are the stable UI-test API: `cal_loading`,
`cal_error`, `cal_retry`, `cal_grid`, `cal_month_title`, `cal_prev_month`,
`cal_next_month`, `cal_today`, `cal_add`, `cal_agenda`, `cal_selected_day`,
`cal_agenda_empty`, `cal_list` (the button), `cal_list_row_{id or source key}`,
`cal_list_error`, `cal_list_web`, `cal_list_done`, and in the editor
`cal_entry_title`, `cal_entry_calendar`, `cal_entry_date`,
`cal_entry_end_date`, `cal_entry_allday`, `cal_entry_start`,
`cal_entry_end`, `cal_entry_blocks`, `cal_entry_repeats`, `cal_entry_save`,
`cal_entry_cancel`, `cal_entry_delete`, `cal_entry_error`. (JoineryMailKit's
`mail_*` ids follow the same convention.)

**Locked entries.** On a Private calendar (`docs/calendar.md` § Protection
level) a native item read with the vault window closed arrives with
`locked: true`, its times, the placeholder title and no `url`, `location` or
`link`; `calendar_entry` for such an entry answers `locked: true` with the
times and empty content. The flag is the contract. The apps open no unlock window,
so both modules draw such a row with a padlock and open the entry's web page
(`/profile/calendar/entry/{id}`, with `/occurrence/{date}` for one date of a
series) in the authenticated webview, where the member unlocks it. An entry
that was locked after the calendar was drawn does not open in the editor: it
says to open it again, and the calendar is read again.

Not in the module (the web calendar remains for them): adding, renaming,
recoloring and deleting a calendar, changing which one is the default, `.ics`
import, and the quick-entry popover's time-prefix parsing.

## JoineryAIChatKit (native AI chat module)

**JoineryAIChatKit** is the native AI-assistant surface — same package repo,
fourth product (`ios/joinery-kit/Sources/JoineryAIChatKit`, depends on
JoineryKit). An app adds the product and calls
`JoineryAIChat.registerScreens()` in its init; the server's `ai_chat`
navigation destination then renders these screens, and builds without the
module keep the web chat via the fallback URL.

The screens consume the `joinery_ai/chat_*` actions
(`plugins/joinery_ai/docs/overview.md` § Chat API surface) — the same
conversation store and turn engine as the web chat, so a
conversation opened natively and one opened on the web are the same thread:

- **Conversation list** (`ChatScreen` + `ChatListStore`) — the caller's
  conversations pinned-first then newest, with server-side search, swipe and
  context-menu pin / rename / delete, and a compose button that opens a new
  chat. Reaching the native screen is proof the server flipped the entry to
  `{type: "native", screen: "ai_chat"}`; an older build loads the web chat.
- **Thread + composer** (`ChatThreadView` + `ChatThreadStore`) — the turns in
  a scroll (user bubbles right, assistant markdown left), a bottom composer,
  and per-turn / conversation token-cost labels. A running turn streams via
  the same send-then-poll transport the web reader uses: `chat_send` returns a
  poll handle, the store polls `chat_poll` (~600ms) folding partial text into
  the row until it settles; the poll's `activity` + `running_seconds` render
  as a live status line on the running turn ("Waiting for glm-5p2… · 2m 40s").
  An action a turn proposes waits for approval on a card under the last turn
  (`QueuedCard`): `ai_actions_list` for the open chat, read when it opens and
  after each turn, gives the server's own statement of the call, and Approve or
  Decline goes to `ai_action_resolve`. When the answered card says `continues`
  (a web page or search), the store starts the next turn itself with
  `chat_send` `{continue: true}`, once no other such card waits. Turn delete
  and a lightweight block-markdown renderer (headings, bullets, rules, inline
  emphasis) round it out.
- **Settings sheet** (`ChatSettingsSheet`, gear toolbar button) — the per-chat
  controls: a model picker (catalog from `chat_controls`, with a not-private
  warning), Data access / Web search toggles, a thinking-level picker, and the
  sampling fields (temperature, top-p, max tokens) plus custom instructions.
  Picker and toggle edits persist immediately via `chat_set_capabilities`; a
  new chat carries its control values as seed fields on the first `chat_send`.
  A new chat defaults Data access on so the assistant is useful out of the box;
  the rest take the server's new-chat defaults.
- **Attachments** (`ChatThreadView` picker + `AttachmentsView`) — the composer's
  attach button offers Photo Library (`PhotosPicker`) and Files
  (`.fileImporter`, accepting PDF, text, CSV, JSON, Markdown, and images). Picked
  files show as removable chips and send as `multipart/form-data` to `chat_send`
  (`APIClient.submitMultipart`, field `attachments[]`); an attachments-only turn
  needs no message text. HEIC photos transcode to JPEG client-side so the
  server's byte-detected type lands in its allowed set. The server owns all
  validation — type, size, and the model's vision/document capability — and is
  the sole authority: a rejection surfaces its message, and a file dropped at
  commit for type drift comes back as `attachment_warning`, shown above the
  composer. Sent and historical attachments render on the user bubble — images
  as a thumbnail from the signed `image_url` the serializer mints
  (`File::mintSignedUrl`, 5-minute TTL, so a cookieless native client loads it),
  everything else as a labeled file chip.

Accessibility ids (`chat_*`) are the stable UI-test API: `chat_loading`,
`chat_error`, `chat_retry`, `chat_list`, `chat_empty`, `chat_new`,
`chat_thread_loading`, `chat_thread_empty`, `chat_transcript`,
`chat_user_message`, `chat_assistant_message`, `chat_typing`,
`chat_activity`, `chat_queued_card`, `chat_queued_why`,
`chat_queued_approve`, `chat_queued_decline`, `chat_queued_notice`,
`chat_composer`, `chat_send`, `chat_attach`, `chat_attachment_strip`, `chat_attachment_remove`,
`chat_attachment_notice`, `chat_attachment_image`, `chat_attachment_chip`,
`chat_settings`, `chat_set_model`, `chat_set_data_access`,
`chat_set_web_search`, `chat_set_thinking`, `chat_settings_done`.

Not in the module yet (the web chat remains for it): thread export.

## JoineryMemberKit (native member surface module)

**JoineryMemberKit** is the native member-account surface — same package
repo, fifth product (`ios/joinery-kit/Sources/JoineryMemberKit`, depends on
JoineryKit). An app adds the product and calls
`JoineryMember.registerScreens()` in its init; the server's `profile`,
`orders`, `subscriptions`, `events`, `conversations`, and `security`
navigation destinations then render these screens, and builds without the
module keep the web pages via each entry's fallback URL. `conversations` and
`security` are not menu entries — they are reached from the dashboard and
from Settings respectively, both resolved through the same
`NativeScreenRegistry` table so a JoineryKit-only build (no JoineryMemberKit)
falls back to the equivalent webview destination.

The screens consume seven purpose-built read actions and reuse existing
mutation actions rather than adding new ones — `profile_dashboard`,
`order_list`, `subscription_summary`, `my_events`, `conversation_list`,
`conversation_thread`, `security_overview` for reads;
`orders_recurring_action`, `event_withdraw`, `security`, `address_edit`,
`phone_numbers_edit`, `conversation_send`, and `conversation_action` for
mutations:

- **Dashboard** (`ProfileScreen` + `ProfileStore`, registry name `profile`) —
  the user card, a needs-attention row (pending event surveys, unread message
  count), stat tiles, and recent-item lists (events, conversations, orders,
  subscriptions). Every section renders strictly from keys the
  `profile_dashboard` payload actually sent — a settings-gated section
  (`messaging_active` / `products_active` / `subscriptions_active` off) is an
  absent key, not an empty placeholder. Tiles and rows navigate to the other
  native screens directly; Notifications and event survey links open through
  `context.web`.
- **Orders** (`OrdersScreen` + `OrderListStore`, registry name `orders`) — a
  paginated, read-only order history (10/page) with each order's line item
  summaries.
- **Subscriptions** (`SubscriptionsScreen` + `SubscriptionStore`, registry
  name `subscriptions`) — active and cancelled subscriptions, current tier,
  and Cancel (a confirmation alert into `orders_recurring_action`, which
  cancels at period end unconditionally once called — the confirmation is
  purely client-side, matching the web flow). Change Plan and Manage Billing
  open the web pages through `context.web` — deliberately: store-policy rules
  keep Stripe purchase/upgrade UI off the native surface, and the Stripe Billing
  Portal is a hosted web flow regardless. Native purchases that go through the
  app stores use JoineryBillingKit (Apple IAP / Google Play Billing) instead —
  see the billing section below.
- **Events** (`EventsScreen` + `EventListStore`, registry name `events`) — a
  status-tabbed (all / active / expired / canceled / completed), paginated
  (10/page) registration list. Rows open the session content page (video
  embeds, CMS content) through `context.web` — deliberately, since a native
  rendering would embed a webview for the video anyway. Withdraw is a
  confirmation alert into the existing `event_withdraw` action.
- **Conversations** (`ConversationsScreen` + `ConversationListStore` for the
  inbox, `ConversationThreadView` + `ConversationThreadStore` for one thread,
  registry name `conversations`) — a paginated (20/page) inbox with
  mute/unmute/delete, opening into a bubble thread on its newest 50 messages
  (`newest`), with a **Load older messages** button at the top for the 50
  before (`before_message_id`), and a compose bar. Opening
  a thread marks it read as a side effect of the `conversation_thread` call,
  exactly as the web conversation page does — both ride the same actions, so
  read state and messages are shared in real time. A `to`-addressed thread
  dedups to an existing 1:1 conversation server-side (`is_compose_mode` in the
  response) or creates one on first send.
- **Security** (`SecurityScreen` + `SecurityStore`, registry name `security`)
  — the app-session list (per-row and revoke-all, via the `security` action's
  `revoke_app_session` / `revoke_all_app_sessions`) and TOTP status with
  enable / confirm / disable / regenerate flows (`start_enable`,
  `confirm_enable`, `cancel_enable`, `regenerate_backup_codes`, `disable`).
  The enable flow renders the `provisioning_uri` (`otpauth://…`) as a QR
  natively with `CIFilter.qrCodeGenerator` — no SVG parsing needed, since the
  server already returns the same URI the web page's SVG QR encodes.
  Revoking the session key that made the request signs the app out through
  the kit's existing 401 sign-out path (`SessionController.logout()`).
  Passkeys and the Sealed Vault are stated as web-managed here — WKWebView
  cannot expose platform WebAuthn, so native passkey/vault management is a
  separate future spec (`specs/mobile_native_member_screens.md` §
  Deliberately web).

The `security` action predates the purpose-built-payload pattern: most of its
mutating branches redirect server-side with an empty `data: {}` on both
success and failure (the web page tells them apart with a flash message a
native client can't read). `SecurityAPI` re-reads `security_overview` after
`disable` to confirm the outcome rather than trusting the envelope alone —
see `ios/joinery-kit/Sources/JoineryMemberKit/SecurityAPI.swift`.

Settings additions (JoineryKit core, not this module — no new module needed
since the generic form renderer already covers them): `SettingsView` gained
`FormScreen` rows for `address_edit` and `phone_numbers_edit` (matching the
existing `account_edit` row), and its Security row resolves through
`NativeScreenRegistry.view(for: "security", …)`, falling back to the
`/profile/security` webview when JoineryMemberKit isn't linked.

Accessibility ids follow each screen's own prefix: `profile_*`, `orders_*`,
`subscriptions_*`, `events_*`, `conversations_*` / `conversation_*`,
`security_*`. `settings_security`, `settings_address_edit`, and
`settings_phone_numbers_edit` are the new Settings rows.

## JoineryDNSFilterKit (native DNS-filtering module)

**JoineryDNSFilterKit** is the native DNS-filtering surface — same package
repo, sixth product (`ios/joinery-kit/Sources/JoineryDNSFilterKit`, depends on
JoineryKit). It is brand-neutral: any ScrollDaddy-style deployment (ScrollDaddy
today, a future NetworkSentry with only branding changed) reuses it. The
ScrollDaddy app (`ios/scrolldaddy-ios`) is the reference consumer; it calls
`JoineryDNSFilter.registerScreens(config:)` in its init, passing a
`DNSFilterConfig` (deployment origin, brand name, packet-tunnel bundle id) so
the kit carries no brand knowledge.

Two navigation destinations resolve to native screens; the
`/profile/dns_filtering/*` webviews are the version-skew fallback for builds
that don't link the module (`nativeScreen` on the dns_filtering plugin's
`profileMenu` entries):

- **Protection** (`ProtectionScreen` + `ProtectionStore`, registry name
  `dns_protection`) — the app's home. Resolves *this phone's* device row
  (pinned locally per deployment via `PhoneDeviceStore`), guides the
  one-time registration and the standard-mode activation, and offers the single
  Standard / Strict protection-level control. It reads the
  `dns_filtering/devices` and `account_summary` actions.
- **Devices** (`DevicesScreen` + `DeviceListStore`, registry name
  `dns_devices`) — every device on the account, each opening its always-on
  policy editor. Editing policy is shared with the web devices page (same
  actions), while *applying configuration* is this-phone-only (the Protection
  screen).
- **Always-On editor** (`AlwaysOnEditorScreen` + `BlockEditorStore`, reached
  from both screens, not a menu entry) — general category filters (the free
  floor), tier-gated advanced filters, service toggles, and custom domain
  rules. Every toggle is save-on-change through `block_filter_set`; "off"
  submits as *removing the row* (Allow = no row), keeping the resolver-merge
  invariant server-side. Custom rules add/delete through `block_rule_add` /
  `block_rule_delete`, and offer the hard-block flag (Strict mode) — the server
  re-enforces the always-on/block-action constraint. Tier gates render as
  locked/upsell states from the `account_summary` feature flags, but the
  server rejects gated writes regardless.

The typed API face (`DNSFilterAPI`) and models (`DNSDevice`, `DNSBlockContents`,
`DNSCatalog`, `DNSAccountSummary`) sit over the `dns_filtering/` action
namespace — no new server work beyond what the plugin already exposes.

**Config delivery — `NEDNSSettingsManager`.** Standard mode saves the device's
`doh_url` as a system-wide encrypted-DNS (DoH) configuration
(`DNSActivationManager`), the same mechanism NextDNS/AdGuard use. iOS layers it
over the network's DNS non-destructively — disabling, removing, or uninstalling
reverts losslessly, so there is nothing to save or restore. The one manual step
is the OS security gate (enable once in Settings → General → VPN, DNS & Device
Management → DNS); the app detects `isEnabled` and shows a guided one-tap step.
The DNS Settings entitlement requires a paid Apple Developer Program membership.

**Strict mode — packet tunnel (Phase 4).** An on-device
`NEPacketTunnelProvider` (in the app's `ScrollDaddyTunnel` extension target)
adds connection-level hard blocking: in-tunnel DNS forwards to the deployment's
DoH resolver, and each new TLS flow's SNI is matched against the synced
hard-block list — a connection to a blocked host is dropped even when the app
resolved the IP through its own hardcoded DoH. The security-critical inspection
(`HardBlockList`, `TLSClientHello`) lives in the kit and is unit-tested
off-device (`Tests/JoineryDNSFilterKitTests`); the extension owns only the
NetworkExtension plumbing. `StrictModeManager` installs/starts the tunnel and
pushes hard-block list changes live. One VPN at a time — the manager detects a
foreign active VPN and surfaces the conflict rather than failing silently.

Accessibility ids: `protection_*`, `devices_*` / `device_*`, `editor_*`,
`filter_*`, `service_*`, `rule_*`. Billing is login-only at launch
(`registrationEnabled` false); see `specs/implemented/scrolldaddy_ios_app.md`
for the phasing.

## JoineryBillingKit (native billing module)

**JoineryBillingKit** is the native in-app purchase surface
(`ios/joinery-kit/Sources/JoineryBillingKit`, depends on JoineryKit only). An
app that sells subscriptions adds the product and calls
`JoineryBilling.registerScreens()` at launch; a menu entry with
`nativeScreen: "billing"` lights it up, with the web pricing page as the
version-skew fallback.

- **BillingScreen** (registers `billing`) — current plan
  (server-authoritative, from `store/subscription_summary`), purchasable
  plans from `store/billing_catalog` with StoreKit-localized prices, the
  StoreKit 2 purchase sheet, restore purchases, and manage-routing by source
  (App Store deep link, or a notice when the subscription is billed
  elsewhere — source exclusivity).

Every StoreKit success posts its signed transaction (`jwsRepresentation`) to
`store/app_store_claim`; the server verifies and grants the tier before the
UI reports success, and the purchase carries the catalog's
`app_account_token` as `appAccountToken` for webhook-side user linkage. The
server model, webhooks, and claim actions: `docs/mobile_billing.md`.

Accessibility ids: `billing_*`. Parsing tests with fixture envelopes:
`Tests/JoineryBillingKitTests`.

## joinery-android (Android client core)

The native Android core is **joinery-android**, a Kotlin + Jetpack Compose
library with no brand knowledge — every branded app is a thin module that
injects a `JoineryConfig` and mounts `JoineryAppRoot`. It is the Android
counterpart to JoineryKit against the same client-agnostic server surface
(navigation endpoint, web-session bridge, app display mode); the reusable
boundary between the platforms is that server API, not shared client code.
The source lives in this repo at `{repo root}/android/` (outside
`public_html`, so it is never web-served or packaged into node upgrades):
`android/joinery-android` is the library module, `android/joinery-member-android`
the reference app. Builds run on the Mac mini (`ssh macmini`) against a synced
build area at `~/dev/joinery-android` — `./gradlew`/`gradle` with the SDK from
`~/.android-env`, headless emulator, screenshots via
`adb exec-out screencap`; the repo checkout on the dev box is the single
source of truth.

What the library provides:

- **ApiClient** — the one HTTP chokepoint (OkHttp): key headers, `client-app` /
  `client-version` headers (hyphen form), automatic `Idempotency-Key` on action
  submits, and error-envelope mapping onto a typed `JoineryApiError`. API JSON is
  parsed with an order-preserving parser (`JsonValue`) because form `options`
  order is meaningful and stock decoders lose it.
- **SessionController + EncryptedCredentialStore** — login (`auth/login` with a
  `device_label`; when the server answers `SecondFactorRequired` the login
  screen asks for an authenticator or backup code and sends the same sign-in
  again with `totp_code`), passkey sign-in (`auth/passkey_options` →
  Credential Manager's passkey prompt (`PasskeySignIn`) → `auth/passkey_login`),
  Keystore-backed `EncryptedSharedPreferences` secret storage
  (never plain SharedPreferences or files), launch bootstrap via `auth/session`,
  logout (`auth/logout`), and the two cross-cutting signals: any 426 flips the
  app into the blocking upgrade screen, and a 401 on an authenticated call (key
  revoked — App Sessions page or password change) signs the app out.
- **Account holds** — a 403 `AccountHold` on any call, or a `hold` in
  `auth/session` at launch or sign-in, puts the app in `State.Held`:
  `AccountHoldScreen` shows only the settling page (`data.settle`, through the
  web-session bridge) and a Sign out button. Every page load after the first
  asks `auth/session` again (settling a second factor can leave the person on
  the same page): no hold enters the app; a settled
  password change revoked the key, so the 401 returns it to sign-in.
- **Generic form renderer** — `FormScreen` fetches `GET /api/v1/form/{action}`,
  renders every schema-v1 field type (`docs/formwriter.md` § JSON Output Mode)
  including `visibility_rules` with web-identical trigger semantics, submits to
  `POST /api/v1/action/{action}`, and maps 422 field errors back onto controls.
  A definition with an unknown field type or a newer `schema_version` renders a
  per-form "update the app or use the website" fallback, so old binaries survive
  new server-side field types.
- **Navigation shell** — `NavigationShell` renders the signed-in surface from
  `GET /api/v1/app/navigation`: server-pinned entries fill the bottom bar (at
  most four; the last slot is always More), everything else plus the native
  Settings screen lands in the More list. Destinations resolve version-safely
  (`NavDestination`): `web` renders in the authenticated webview; `native`
  renders the named screen when the build recognizes it and its `fallback_url`
  otherwise. Screen names resolve against the library's own screens first
  (`settings`), then `NativeScreenRegistry` — the table layered modules add
  their screens to at app launch. Server icon names map onto Material icons with
  a neutral fallback. The shell refreshes the user summary and the navigation
  table on every foreground, so menu changes appear and a session revoked from
  the web signs the app out without a relaunch.
- **Webview component** — `WebScreen` is how every web destination renders,
  implementing the whole webview contract in one place (`WebSessionCoordinator`
  + `WebScreen`): first use mints a bridge URL (`POST /api/v1/auth/web_session`)
  and drives the WebView through it; the bridged session lives in the
  process-wide WebView cookie store, so later screens and later launches load
  their targets directly. A `/login` redirect (bridged session gone) or an
  expired bridge token (410) triggers one silent re-bridge back to the intended
  path; a dead API key makes the re-bridge mint 401, which signs out the whole
  app. Link policy: same-origin navigations stay in-webview; off-site links open
  in Custom Tabs, `mailto:` and `tel:` leave the app, any other scheme does
  nothing (`OutsideLinks`, the one rule for every address that leaves the app);
  subframes are untouched. The native app bar shows the page title; system back walks webview
  history before the shell's navigation. Pull-to-refresh, file uploads (SAF
  picker), downloads (DownloadManager, carrying the bridged cookie), and
  loading/error/offline-retry states are built in. A file a page makes itself
  (a `blob:` link with `download`: a recovery key, contacts, an opened sealed
  attachment) exists only in the page, so `PageFiles` reads it out of the page
  into the phone's Downloads and says its name; pages need nothing for it. Sign-out clears the site's
  cookies and web storage (the `SessionController.onSignOut` hook).
- **Native screens** — `LoginScreen`, the two-step native password-reset flow
  (`password_reset_1`, code entry from the emailed link, `password_reset_2` with
  the code round-tripped via query context), `SettingsScreen` (user/tier summary
  from `auth/session`, the account forms, the App Sessions page as a webview
  destination, sign out), and `UpgradeRequiredScreen`.

Brand configuration surface (`JoineryConfig`): `baseUrl`, `clientApp`,
`clientVersion`, `appName`, `playStoreUrl`, `registrationEnabled` (off by
default — enabling in-app registration triggers Google Play's
account-deletion requirement), `accentColor`.

Compose `testTag` values equal the server field names for form controls and use
prefixed ids for screens (`login_*`, `settings_*`, `form_*`, `reset_*`,
`upgrade_*`, `root_*`, `nav_*`, `web_*`, and `more_{slug}` for More-list rows) —
the stable addressing for the Compose UI-test suite.

## joinery-android-mail (native mail module)

**joinery-android-mail** is the Android native mail surface — a second library
module in the Android workspace (`android/joinery-android-mail`, depends on
`:joinery-android`), the platform counterpart to JoineryMailKit. An app adds
the module and calls `JoineryMail.registerScreens()` before mounting the root;
the server's `mailbox` navigation destination then renders these screens, and
builds without the module keep the web reader via the fallback URL.

The screens consume the same `mailbox` API actions as JoineryMailKit
(`plugins/mailbox/docs/overview.md` § API Surface) and mirror its UX;
the platforms share fixtures (the same captured envelopes back both test
suites) but no client code:

- **Mailbox screen** (`MailboxScreen` + `MailboxStore`) — Gmail-style thread
  list: colored-initial avatars, bold unread rows, star toggles, snippet
  lines; a top-bar filter menu with views (Inbox / Starred / All Mail /
  Spam), a mailbox switcher (when more than one grant), and the mailbox's
  folder/label rail (`Mailbox.folders` — selecting one scopes the list via
  `thread_list`'s `folder_id`); a search field (submit-to-search,
  clear-to-reset); swipe actions (`SwipeToDismissBox`: read/unread toggle
  and archive); pull-to-refresh, refresh-on-foreground, and page-on-scroll
  (50/page). A top-bar compose button (disabled unless `can_compose`) opens
  `ComposeSheet` in new-message mode.
- **Thread view** (`ThreadDetailScreen` + `MessageCard`) — subject header,
  message cards with older messages collapsed; opening marks the thread read
  (the reader's explicit `mark_read`); HTML bodies render in a sandboxed
  `WebView` (JavaScript off; a tapped web, mail or phone link opens externally,
  and a page that sends itself on goes nowhere; height
  self-measured); plain bodies render as native selectable text; inline
  images arrive as signed URLs already rewritten server-side; attachment
  chips download via their signed URL into the system viewer/share sheet
  (module-declared `FileProvider`, cache-scoped). Top bar: archive, the
  Move/Labels control, mark unread, spam/not-spam, delete.
- **Move/Labels picker** (`FolderSheet`, on the open thread) — the web
  reader's folder control as a bottom sheet, keyed off the thread's own
  mailbox (resolved from the messages' `alias_id`, so it works in the
  all-mailboxes list). An exclusive feed gets single-pick "Move to" radio
  rows (choosing one relocates the thread and closes it); a non-exclusive
  feed (Gmail) gets "Labels" checkboxes (toggling calls `set_membership`
  per change). Both end with a create row (`create_folder`, which also
  files the thread into the new folder). Current membership comes from the
  `thread` action's `folders` ids. The labels are that mailbox's own (a label
  belongs to one mailbox), and the server changes only messages of the
  label's mailbox.
- **Compose** (`ComposeSheet`) — reply / reply-all / forward / new message
  with To/Cc/Subject and body, as a full-screen dialog. Same lean contract
  as iOS: the server quotes, normalizes the subject, applies threading
  headers, and resolves the sending identity (source message, or the From
  dropdown's `alias_id` for a new message). The attach menu offers Photos
  (`image/*`) and Files (`*/*` — any type, no allowlist, nothing
  transcoded; the server re-detects types from bytes); picked files show as
  removable rows. An attachments send goes out as `multipart/form-data` to
  `mailbox/send` (`ApiClient.submitMultipart`, field
  `attachments[]`), otherwise the plain JSON action. Client-side preflight
  mirrors the server's caps (10 files, 10 MB per file, 25 MB total) but the
  server is the authority; a rejected send keeps the draft and attachments
  in the sheet.

Compose `testTag` values (`mail_*`) are the stable UI-test addressing:
`mail_loading`, `mail_error`, `mail_retry`, `mail_list`, `mail_row`,
`mail_row_star`, `mail_empty`, `mail_search`, `mail_view_menu`,
`mail_new_message`, `mail_thread_back`, `mail_thread_subject`,
`mail_thread_loading`, `mail_thread_menu`, `mail_archive`, `mail_folders`,
`mail_folder_sheet`, `mail_folder_new`, `mail_folder_create`, `mail_reply`,
`mail_reply_all`, `mail_forward`, `mail_message_{id}`,
`mail_attachment_{id}`, and `mail_compose_*` (`from`, `to`, `cc`, `subject`,
`body`, `attach`, `attachment_remove`, `send`, `cancel`, `error`).

Fortress mail and the rest of the key-holding work are described once for
both platforms: § Fortress mail, drafts, search and notifications in the
native mail modules.

Not in the module (the web reader remains for them): filter management and
Gmail filter import, spam settings, admin oversight surfaces.

## Fortress mail, drafts, search and notifications in the native mail modules

Both mail modules (JoineryMailKit and joinery-android-mail) read and write
**Fortress** mail — the end-to-end level whose key the server never holds
(`plugins/mailbox/docs/overview.md` § Fortress: end-to-end mail) — and carry
drafts, on-phone search and new-mail notifications for every mailbox. The two
platforms mirror each other; the shared test vectors under
`plugins/mailbox/tests/fixtures/` and `tests/vault/fixtures/` pin every port
to the browser's own code.

**The key on the phone.** The phone holds the mail vault's secret and opens
rows itself; there is no server window and no passkey. At first enrollment the
app makes an X-Wing device keypair (ML-KEM-768 + X25519, a 32-byte seed
and a 1216-byte public key) and keeps it across sign-outs. Enrollment is
bound to the session key the app already has (`device_key_enroll`,
`docs/sealed_vault.md` § Handing a vault to a device): the app shows a code and
the page to open, the owner approves it on a computer (`/profile/devices/link`,
where the browser seals the mail secret to the device key), and the app's poll
collects the sealed key, opens it with the device secret, and stores the mail
secret. Neither the Secure Enclave nor StrongBox holds X-Wing keys, so both
secrets live **behind** the chip's biometric gate: on iOS as Keychain items
(`WhenPasscodeSetThisDeviceOnly`, `.biometryCurrentSet`); on Android wrapped
under a Keystore AES-GCM key that needs strong biometrics, is invalidated by a
new enrollment, and is StrongBox-backed where the phone has one
(`BiometricPrompt`). iOS seals and opens with CryptoKit's `XWingMLKEM768X25519`,
which is why the apps need iOS 26; Android with Bouncy Castle's ML-KEM-768 and
Tink's X25519, HKDF and AES-GCM. An install holding a device or vault key
that is not a 1216-byte X-Wing key discards it and enrolls again. A stolen phone
yields nothing without the owner's face or finger; a new fingerprint or face
invalidates the stored key.

**When it is open.** Opening a Fortress mailbox prompts once; the secret then
lives in memory and is zeroed after five minutes in the background, on
sign-out, on a 401, and when `vault_client_probe` (called at launch and on
foreground) says this device no longer holds the scope or the vault's key is
not the one the secret derives. That last case is a rotation or a
recovery-code use: the app wipes the secret and shows the enroll banner again.
Sign-out wipes every secret the account stored on the phone, the mail secret and
the key of the person's own AI model, whether or not a mailbox was opened since
the app started. It keeps the device key, so re-enrollment approves the same one.

**Private mail in the phone apps.** Private mail is opened by the site, inside
an unlock window. The site lets a phone open one of its own ([Sealed Vault § A
phone that opens the vault](sealed_vault.md#a-phone-that-opens-the-vault));
neither app asks for it, so its
rows and messages always arrive `locked: true` with the placeholder in every
content field. Waiting opens nothing, and both apps say that (`PrivateLocked`,
ids `mail_private_locked`, `mail_private_open`): the list and an opened
conversation have a banner with **Open in Browser**, which opens
`/profile/mailbox/mailbox` outside the app, where a passkey works. A locked row
reads "Private message, Locked" with a padlock, its time, star and unread mark
as usual; a locked message offers no Reply and no attachments. The banner also
stands for a search in a locked mailbox (`search_locked`). Opening a
conversation marks it read only when every unread message in it was shown, so a
locked message stays unread.

**Reading.** List rows and messages arrive with empty clear fields and a
`sealed` shape; the app opens the row key (`v2.edgeseal.mail.`) with the mail
secret and each field (`v1.edge.`, AD `mail:{id}:{field}`) with the row key,
names parts from the sealed manifest, and fetches each part through its
signed URL (the stored ciphertext; no credential) and opens it with the row key
and AD `mail:{id}:att:{mime_part}`. `cid:` images become `data:` URLs, so no
opened byte reaches disk for display. HTML bodies render in a view that carries
no web-session cookie (a non-persistent data store on iOS, a cookie-less
WebView on Android); a Fortress body loads nothing remote. Opened files for
the share sheet or viewer are written file-protected to the app's private
storage and deleted when the viewer returns and at sign-out. Without the key,
rows say "Encrypted on your other devices", one banner offers **Enroll**, and
Reply is hidden; a relay-sealed row still waiting to be parsed says so.

**Compose.** A reply or forward of a Fortress message posts `source_open`
(what the phone opened, for the quote) and, for a forward, the opened parts as
uploads. A send answered `{locked: true}` (the sending lock) keeps the sheet
open and says to send from a computer.

**Drafts, every level.** A Drafts view (`thread_list` with `drafts`),
autosave three seconds after the last edit and on leaving the sheet, restore
from `draft_get`, swipe to delete. Standard and Private drafts save plain; a
Fortress draft takes the browser's two-step sealed save (one DEK for the
draft's life, the fields sealed under it, each new part sealed and posted in
its own request, `keep` authoritative), and its saved parts come back through
their signed URLs. The background lock saves an open Fortress draft first,
then closes the sheet. A send whose draft was sent or deleted elsewhere
is refused (`draft_sent`, `draft_gone`): the sheet keeps what was typed, names
the files to attach again, and sends the rest as a new message once the writer
confirms. The sheet keeps count of what
is not on the draft yet (`DraftSaver`, in both mail modules): saves run one at a
time, a file picked or a word typed while one runs goes with the next, and a
sheet whose last save fails asks before it closes.

**Search on the phone.** Fortress mail is searched on the device: a port of
the browser's shard index (`mailbox_search_core.js`), built from
`search_entries` in the background with a progress line, sealed at rest under
a record key derived from the mail secret
(`HKDF-SHA256(secret, '', 'joinery-mailsearch:record:v1')`), and queried into
`thread_list`'s `device_hits` / `device_only`. **Rebuild** and **Remove from
this phone** sit in the mailbox menu.

**Relay-sealed mail and mail rules.** Under Seal at the relay, the phone
drains `fortress_pending` like the browser: it opens the raw message, parses it
(a port of `mailbox_mime.js`), matches the mailbox's rules on it
(`mailbox/device_rules`), seals every field and part under the row's key and
posts them as one bundle with the matched rule ids (and the opened raw when a
matched rule forwards). It verifies the relay's signed seal-target statement
against the pin, sending a one-time `challenge` the relay must sign back (an
answer without it is refused as an old one), and raises an alarm on a mismatch,
in the same words as the computer's popup: a new relay that passed the check gets
one alarm for every mailbox it covers, with what the site says (ⓘ) apart from what
the phone checked (✓) and the new relay's key. Trusting a new relay
is a step-up on a computer; the phone follows the computer's pin. The rules' "apply to existing mail" walk
(`rule_backlog` / `rule_outcomes`) runs from the same place.

*When one does not go through*, the mail behind it still does. A message this
phone cannot open is remembered and left to another device. One the site does
not take (larger than it accepts, say) is left alone until the next unlock. No
connection, a fault or a limit at the site, or a lock part way ends the run, and
the next one tries the same message again. The message being worked on is marked
first: if the app ends in the middle it is tried once more, and remembered only
if the app ends on it again.

**AI on the person's own model.** With a model origin registered on a computer
(`ai_device_recipes` returns it as `device_ai_origin`), the AI settings screen
takes the endpoint path, key and model — stored behind the biometric gate — with
a Test button and a **Wi-Fi only** switch (on by default). While the mailbox
is open, the app drains `device_ai_entries` for each device-capable recipe,
builds the digest (a port of `email-digest.js`), calls the endpoint,
validates the verdict (a port of `verdict-check.js`), seals it under the row
key and posts `device_ai_verdict`. Never in the background.

**New-mail notifications (polling).** A scheduled background check (iOS
`BGAppRefreshTask`, id `com.getjoinery.mail.poll`; Android `WorkManager`
periodic work, network required) calls `mailboxes` and compares each
turned-on mailbox's `newest_unread_id` with the highest id it last notified.
Higher means new mail: one notification, "New message in {address}", with the
sender and subject for a Standard mailbox only (Private and Fortress name the
mailbox alone). Per-mailbox switches live in the app's settings; the first
check after sign-in only records marks; sign-out and a 401 cancel the
schedule and take back the notifications still shown. The OS decides how often the check runs.

**What the phone never does.** Set up or unlock the vault against the server,
rotate a key, approve another device, change a protection level, trust a new
relay, or register where its AI model lives. Each of those is a browser
ceremony; an app that meets one (`requires_stepup`) points to a computer.

The API actions a phone calls for this work admit the app session key through
`requires_person_credential` (`docs/api.md` § Authentication).

## joinery-android-calendar (native calendar module)

**joinery-android-calendar** is the Android native personal-calendar surface
(`android/joinery-android-calendar`, depends on `:joinery-android`), the
platform counterpart to JoineryCalendarKit. An app adds the module and calls
`JoineryCalendar.registerScreens()` before mounting the root; the server's
`calendar` navigation destination then renders these screens.

The screens consume the core calendar actions (`docs/calendar.md` § API
surface) and mirror the iOS module's UX; the fixtures are shared across the
platforms' test suites but no client code is:

- **Calendar screen** (`CalendarScreen` + `CalendarStore`) — a month grid
  (leading-blank cells honoring the device's first weekday, colored event
  dots per day, today ring, selected-day fill) over a selected-day agenda;
  chevrons and horizontal swipe change months, "Today" returns; each month
  fetches its window padded a week per side. An item is on each of its days in
  that window (`CalDisplay.span`, `dayKeys`), by the rule of `docs/calendar.md`:
  a timed item's days are read in the device timezone, an all-day item's in its
  own `timezone`, and an item that ends at midnight is not on the day after.
  All-day items come first. The agenda pull-refreshes.
- **Agenda rows** — native entries open the entry editor; projected items
  (events, bookings) show their type chip and push their web page in the
  authenticated webview (`WebScreen`) — the calendar never edits what it
  doesn't own. An item over several days says "from 9:00 AM" on the first,
  "All day" in between and "until 5:00 PM" on the last (`CalDisplay.timeLabel`).
  An item whose `status` is `cancelled` is struck through and pale, a
  `tentative` one has a dashed outline, and the row says the word.
  Items have the color the feed gives them, which for an entry is its
  calendar's, and the feed leaves out calendars the member has hidden.
- **List of calendars** (`CalendarListSheet`) — opened by a button on the
  calendar screen: one row for each calendar, then one for each other kind of
  item (`calendar_list`), with a checkbox in its color. A tap moves the tick
  at once and goes to the site (`calendar_save`, `calendar_source_save`); taps
  go out one at a time, and after the last one the list is what the site
  answered and the calendar is read again. A refused change puts the tick back
  and the sheet says why. "Add or change calendars" opens the web calendar in
  the authenticated webview, and the calendar is read again on the way back. A
  site without `calendar_list` gives no list: no button, and no calendar
  field.
- **Entry editor** (`EntryEditorSheet`) — title, calendar, start and end date,
  all-day or timed (platform date/time pickers), availability blocking, and
  the full recurrence surface: frequency, interval stepper, weekly day chips
  (turning Repeats on pre-selects the start date's weekday), monthly
  by-weekday (week-of-month + weekday), and series end (never / on date /
  after N). Editing fetches `calendar_entry` and populates all of it; saves go
  to `calendar_entry_save` with the entry's stored IANA timezone (device zone
  for new entries). A new start date moves the end date by as many days, so
  the length stays (`EntryDays`); one occurrence of a series opens with its
  own two dates. The save sends `end_date`, and the site checks the dates and
  times: its answer is shown in the form. On a site whose `calendar_entry`
  gives no `end_date`, the end date shown is the start date. Recurring edits
  and deletes ask for scope (this / future / all) exactly like the web form —
  a "this occurrence only" save omits the recurrence payload so the settings
  stay on the series. The calendar field is there when the member has more
  than one: a new entry starts on the default and sends the one shown, an edit
  sends one only when the member picked another.

A locked entry opens its web page, as on iOS (§ JoineryCalendarKit, Locked
entries).

Not in the module (the web calendar remains for them): adding, renaming,
recoloring and deleting a calendar, changing which one is the default, and
`.ics` import.

Compose `testTag` values (`cal_*`) are the stable UI-test addressing:
`cal_loading`, `cal_error`, `cal_retry`, `cal_grid`, `cal_month_title`,
`cal_prev_month`, `cal_next_month`, `cal_today`, `cal_add`, `cal_agenda`,
`cal_agenda_row`, `cal_agenda_empty`, `cal_selected_day`, `cal_list` (the
button), `cal_list_sheet`, `cal_list_row_{id or source key}`,
`cal_list_error`, `cal_list_web`, and `cal_entry_*` (`title`, `calendar`, `date`,
`end_date`, `allday`, `start`, `end`, `blocks`,
`repeats`, `monthly_weekday`, `ends_date`, `save`, `cancel`, `delete`,
`error`).

## joinery-android-ai-chat (native AI chat module)

**joinery-android-ai-chat** is the Android native AI-assistant surface
(`android/joinery-android-ai-chat`, depends on `:joinery-android`), the
platform counterpart to JoineryAIChatKit. An app adds the module and calls
`JoineryAIChat.registerScreens()` before mounting the root; the server's
`ai_chat` navigation destination then renders these screens.

The screens consume the `joinery_ai/chat_*` actions
(`plugins/joinery_ai/docs/overview.md` § Chat API surface) and mirror the iOS
module's UX; the fixtures are shared across the platforms' test suites but no
client code is:

- **Conversation list** (`ChatScreen` + `ChatListStore`) — the caller's
  conversations pinned-first then newest, with server-side search,
  pull-to-refresh, a long-press menu for pin / rename / delete, and a
  compose button that opens a new chat.
- **Thread + composer** (`ChatThreadView` + `ChatThreadStore`) — the turns
  in a scroll (user bubbles right, assistant markdown left), a bottom
  composer, and per-turn / conversation token-cost labels. A running turn
  streams via the same send-then-poll transport the web reader uses:
  `chat_send` returns a poll handle, the store polls `chat_poll` (~600ms)
  folding partial text into the row until it settles; the poll's `activity`
  + `running_seconds` render as a live status line on the running turn
  ("Waiting for glm-5p2… · 2m 40s"). An action a turn proposes waits
  for approval on a card under the last turn (`QueuedCard`): `ai_actions_list`
  for the open chat, read when it opens and after each turn, gives the
  server's own statement of the call, and Approve or Decline goes to
  `ai_action_resolve`. When the answered card says `continues` (a web page or
  search), the store starts the next turn itself with `chat_send`
  `{continue: true}`, once no other such card waits. Long-press deletes a turn;
  a lightweight block-markdown renderer (headings, bullets, rules, inline
  bold/italic/code) rounds it out.
- **Settings sheet** (`ChatSettingsSheet`, gear top-bar button) — the
  per-chat controls: a model picker (catalog from `chat_controls`, with a
  not-private warning), Data access / Web search toggles, a thinking-level
  picker, and the sampling fields (temperature, top-p, max tokens) plus
  custom instructions. Picker and toggle edits persist immediately via
  `chat_set_capabilities`; a new chat carries its control values as seed
  fields on the first `chat_send`. A new chat defaults Data access on so
  the assistant is useful out of the box; the rest take the server's
  new-chat defaults.
- **Attachments** (composer attach menu + turn rendering) — Photos
  (`image/*`) and Files (the server's non-image allowed set: PDF, text,
  CSV, JSON, Markdown, and images). Picked files show as removable chips
  and send as `multipart/form-data` to `chat_send`
  (`ApiClient.submitMultipart`, field `attachments[]`); an attachments-only
  turn needs no message text. Images whose byte type isn't in the server's
  allowed set (notably HEIC) transcode to JPEG client-side. The server owns
  all validation and is the sole authority: a rejection surfaces its
  message, and a file dropped at commit for type drift comes back as
  `attachment_warning`, shown above the composer. Sent and historical
  attachments render on the user bubble — images as a thumbnail from the
  signed `image_url` the serializer mints (5-minute TTL, so a cookieless
  native client loads it), everything else as a labeled file chip.

Compose `testTag` values (`chat_*`) are the stable UI-test addressing:
`chat_loading`, `chat_error`, `chat_retry`, `chat_list`, `chat_row`,
`chat_empty`, `chat_search`, `chat_new`, `chat_back`, `chat_thread_loading`,
`chat_thread_error`, `chat_thread_empty`, `chat_transcript`,
`chat_user_message`, `chat_assistant_message`, `chat_typing`,
`chat_activity`, `chat_queued_card`, `chat_queued_why`,
`chat_queued_approve`, `chat_queued_decline`, `chat_queued_notice`,
`chat_composer`, `chat_send`, `chat_attach`, `chat_attachment_strip`,
`chat_attachment_remove`, `chat_attachment_notice`, `chat_attachment_image`,
`chat_attachment_chip`, `chat_settings`, `chat_settings_loading`,
`chat_set_model`, `chat_set_data_access`, `chat_set_web_search`,
`chat_set_thinking`, `chat_set_instructions`, `chat_settings_done`.

Not in the module (the web chat remains for it): thread export.

## joinery-android-member (native member surface module)

**joinery-android-member** is the Android native member-account surface
(`android/joinery-android-member`, namespace `com.getjoinery.memberkit`,
depends on `:joinery-android`), the platform counterpart to JoineryMemberKit.
An app adds the module and calls `JoineryMember.registerScreens()` before
mounting the root; the server's `profile`, `orders`, `subscriptions`,
`events`, `conversations`, and `security` navigation destinations then render
these screens, and builds without the module keep the web pages via each
entry's fallback URL. `conversations` and `security` are not menu entries —
they are reached from the dashboard and from Settings respectively, both
resolved through the same `NativeScreenRegistry` table so a core-only build
(no member module) falls back to the equivalent webview destination.

The screens consume the same seven purpose-built read actions and reused
mutations as iOS — `profile_dashboard`, `order_list`, `subscription_summary`,
`my_events`, `conversation_list`, `conversation_thread`, `security_overview`
for reads; `orders_recurring_action`, `event_withdraw`, `security`,
`address_edit`, `phone_numbers_edit`, `conversation_send`, and
`conversation_action` for mutations. The iOS JoineryMemberKit sources are the
behavioral contract (same payloads, same affordances, same deliberately-web
boundaries); models parse with the core `JsonValue` parser and stores follow
the established store conventions (`MailboxStore` is the reference): a
`MemberPhase` (loading / loaded / failed), a `loadGeneration` stale-load guard
so a slow older response never lands over a newer one, keep-last-good on
reload (a refresh never blanks the list), and both pull-to-refresh and an
ON_RESUME foreground refresh on every screen.

Each screen takes an optional `onBack` and shows a back arrow only when it is
non-null: `NativeScreenContext.onExit` is `(() -> Unit)?`, the navigation shell
passes the pop lambda for a pushed screen and null at a navigation root, and
`JoineryMember.registerScreens()` wires `onBack = ctx.onExit` into all six.

- **Dashboard** (`ProfileScreen` + `ProfileStore`, registry name `profile`) —
  the user card, a needs-attention row (pending event surveys, unread message
  count), stat tiles, and recent-item lists. Every section renders strictly
  from keys the `profile_dashboard` payload actually sent — a settings-gated
  section (`messaging_active` / `products_active` / `subscriptions_active`
  off) is an absent key, not an empty placeholder. Tiles and rows navigate to
  the other native screens directly; Notifications and event survey links open
  through `ctx.web`.
- **Orders** (`OrdersScreen` + `OrderListStore`, registry name `orders`) — a
  paginated, read-only order history (10/page) with each order's line-item
  summaries.
- **Subscriptions** (`SubscriptionsScreen` + `SubscriptionStore`, registry
  name `subscriptions`) — active and cancelled subscriptions, current tier,
  and Cancel (a confirmation dialog into `orders_recurring_action`, which
  cancels at period end unconditionally once called). Change Plan and
  Manage Billing open the pages the summary names (`change_plan_url`: the
  plans page while the site shows it, else the store's change-tier page;
  `billing_url`) through `ctx.web` — deliberately web (Google Play IAP rules for digital
  subscriptions mirror Apple's; native purchase UI belongs to
  `specs/mobile_app_billing.md`). The billing row shows only when
  `payment_source` is `stripe`.
- **Events** (`EventsScreen` + `EventListStore`, registry name `events`) — a
  status-tabbed (all / active / expired / canceled / completed), paginated
  (10/page) registration list. Rows open the session content page through
  `ctx.web`; Withdraw is a confirmation dialog into `event_withdraw`.
- **Conversations** (`ConversationsScreen` + `ConversationListStore` for the
  inbox, `ConversationThreadView` + `ConversationThreadStore` for one thread,
  registry name `conversations`) — a paginated (20/page) inbox with swipe
  mute/unmute (right, immediate) and delete (left, which arms a confirmation
  dialog rather than deleting outright — deletion is destructive with no undo),
  opening into a bubble thread on its newest 50 messages (`newest`), with a
  **Load older messages** button at the top for the 50 before
  (`before_message_id`), and a compose bar.
  Opening a thread marks it read as a side effect of the `conversation_thread`
  call, exactly as the web page does. There is no new-conversation entry
  point — the compose/member-picker is parked on a product decision on both
  platforms.
- **Security** (`SecurityScreen` + `SecurityStore`, registry name `security`)
  — the app-session list (per-row Sign Out and Sign Out All Devices) and TOTP
  status with enable / confirm / disable / regenerate flows. The enable flow
  renders the `provisioning_uri` (`otpauth://…`) as a QR natively with ZXing
  (`com.google.zxing:core`) — the server returns the URI, not an image. Enable
  confirms with a code under `totp_code`; disable sends whichever code the user
  entered (authenticator or backup) as the server's single `confirm_code`
  field, which classifies it by shape (6 digits = authenticator, 8 chars =
  backup). Revoking the session key that made the request signs the app out
  through the core 401 path: `SecurityStore.revoke` reloads `security_overview`
  on the now dead key, the 401 fires `ApiClient.sessionInvalidatedHandler`, and
  the app returns to the login screen. Passkeys and the Sealed Vault are
  web-managed — the WebView cannot expose platform WebAuthn — so a "Manage on
  the Website" row opens `/profile/security` through the web-session bridge, and
  returning from it refreshes the overview.

Settings additions live in the core module (`joinery-android`), not here — the
generic `FormScreen` renderer already covers them: `SettingsScreen` gained
`Edit Address` (`address_edit`) and `Edit Phone Number` (`phone_numbers_edit`)
form rows alongside `Edit Account`, and its Security row resolves the native
`security` screen through `NativeScreenRegistry`, falling back to the
`/profile/security` webview when no member module is registered.

Stable `testTag` values use a `member_*` prefix for the module's screens
(e.g. `member_profile_dashboard`, `member_profile_tile_events`,
`member_orders_list`, `member_subscriptions_change_plan`,
`member_events_status_menu`, `member_conversations_list`,
`member_conversation_send`, `member_conversation_delete_confirm`,
`member_security_list`, `member_security_revoke_all`,
`member_security_revoke_all_confirm`, `member_security_manage_web`,
`member_security_totp_qr`). The core Settings rows keep the core `settings_*`
prefix: `settings_address_edit`, `settings_phone_numbers_edit`,
`settings_security`.

## joinery-android-dnsfilter (native DNS-filtering module)

**joinery-android-dnsfilter** is the Android native DNS-filtering surface
(`android/joinery-android-dnsfilter`, namespace `com.getjoinery.dnsfilter`,
depends on `:joinery-android`), the platform counterpart to JoineryDNSFilterKit.
It is brand-neutral — any ScrollDaddy-style deployment reuses it with only
branding changed. An app adds the module and calls
`JoineryDnsFilter.registerScreens(config)` before mounting the root, passing a
`DnsFilterConfig` (deployment origin, brand name, strict-mode availability); the
server's `dns_protection` and `dns_devices` navigation destinations then render
these screens, and builds without the module keep the `/profile/dns_filtering/…`
web pages via each entry's fallback URL. The ScrollDaddy app
(`android/scrolldaddy-android`, application id `app.scrolldaddy.android`,
`client_app` `scrolldaddy-android`, login-only) is the reference consumer.

The screens consume the same `dns_filtering/` action surface as iOS — `devices`,
`account_summary`, `catalog`, `scheduled_block_edit`, `device_edit`,
`block_filter_set`, `block_rule_add`, `block_rule_delete` — with models parsed
by the core `JsonValue` parser and stores following the established conventions
(a `DnsPhase` and a `loadGeneration` stale-load guard). The iOS
JoineryDNSFilterKit sources are the behavioral contract.

- **Protection** (`ProtectionScreen` + `ProtectionStore`, registry name
  `dns_protection`) — this phone's home: registers the handset as a device
  (`device_edit`, pinned locally by `device_id`), one-tap enable through a single
  in-app VPN consent dialog, and Turn Off. "Protected" reflects the live
  `VpnService` status.
- **Devices** (`DevicesScreen` + `DeviceListStore`, registry name
  `dns_devices`) — every device on the account, each opening its always-on
  editor.
- **Always-On editor** (`AlwaysOnEditorScreen` + `BlockEditorStore`) — category
  filters (general are the free floor; advanced are tier-gated), service
  toggles, and custom domain rules. Every toggle is save-on-change through
  `block_filter_set`; "Allow" submits as removing the row (the resolver-merge
  "Allow = no row" invariant lives server-side). Tier gates render locked; the
  server re-enforces every one.

The filtering itself is a local `VpnService` (`DnsFilterVpnService`). Standard
mode claims only DNS: it advertises a virtual resolver address, routes just that
address into the tun, and forwards every captured query (IPv4 and IPv6) to the
device's `doh_url` over DNS-over-HTTPS — the resolver applies this device's
server-side policy. The IP/UDP framing (`DnsPacket`) and the DoH client
(`DohClient`) are pure and unit-tested; a foreground-service notification runs
while filtering, `START_STICKY` plus a boot receiver restore it after a
restart, and stopping the service or uninstalling reverts the device's DNS
automatically. The strict-mode datapath (all-traffic routing + connection-level
SNI/IP dropping via the unit-tested `HardBlockList` / `TlsClientHello` engine) is
the deferred Phase 4 work: the engine is present and tested but not wired into
the live service, and `DnsFilterConfig.strictModeAvailable` gates the Strict
control off until it ships.

Stable `testTag` values use screen-scoped names (`protection_list`,
`protection_status_label`, `protection_register`, `protection_enable`,
`protection_edit_rules`, `protection_turn_off`, `devices_list`, `editor_list`,
`filter_{key}`, `service_{key}`, `rule_add_button`).

## joinery-android-billing (native billing module)

**joinery-android-billing** is the Android native in-app purchase surface
(`android/joinery-android-billing`, namespace `com.getjoinery.billing`,
depends on `:joinery-android` and the Play Billing library), the platform
counterpart to JoineryBillingKit. The app calls
`JoineryBilling.registerScreens()` at launch; the server's `billing`
navigation destination then renders natively, with the web pricing page as
the version-skew fallback.

- **BillingScreen** (registers `billing`) — same surface as the iOS kit:
  server catalog + summary, Play-localized prices (`ProductDetails`), the
  Play Billing purchase sheet (`PlayBillingConnector`), restore, and
  manage-routing by source (Google Play deep link).

Purchase tokens post to `store/play_claim` with the app's package name; the
server fetches authoritative state from the Play Developer API, grants the
tier, and acknowledges the purchase — the module never acknowledges locally.
Purchases carry the catalog's `app_account_token` as `obfuscatedAccountId`
for webhook-side user linkage.

Stable `testTag` values: `billing_list`, `billing_current_tier`,
`billing_plan_{productId}`, `billing_restore`, `billing_manage_play_store`,
`billing_other_source`. Parsing tests share the iOS fixture envelopes
(`src/test/resources/fixtures`).

## Standing up a new branded app

1. Pick a `client_app` identifier (e.g. `joinery-member-ios`); the app sends
   it with `client-version` on every API request (hyphen header form).
2. Add a tab list for it to the `app_navigation` setting (or rely on
   `default`).
3. Optionally set its minimum version in `api_min_client_versions` once
   shipped.
4. **iOS:** create `ios/<app-name>` in this repo with an XcodeGen `project.yml`
   depending on the local `../joinery-kit` package, and a single app source
   file that builds a `JoineryConfig` and mounts
   `JoineryAppRoot(config:keychainService:)` — see
   `ios/joinery-member-ios` for the reference shape. Leave `siteChoice` off: a
   branded app opens its own site.
5. **Android:** add an application module under `android/<app-name>` depending
   on `:joinery-android` (plus any content modules, e.g. `:joinery-android-mail`),
   with a `MainActivity` that calls each content module's `registerScreens()`,
   builds a `JoineryConfig`, and calls `JoineryAppRoot(config, storeFileName)`
   in `setContent` — see `android/joinery-member-android` for the reference
   shape.
6. **Android passkey sign-in:** add the app's package and the SHA-256
   fingerprints of its signing certificates (Play app signing, upload, and
   the debug key on a test site) to `passkey_android_apps` on every site the
   app signs in to ([Passkeys § App sign-in](passkeys.md#app-sign-in)).
7. Add the app's bundle id or package, which is also its address scheme, to
   `app_return_schemes`, so the site may set its phone up to open Private content.

## Sending the iPhone app to TestFlight

`maintenance_scripts/dev_tools/ios_testflight.sh` builds the member app from the
tree on the Mac:

```bash
maintenance_scripts/dev_tools/ios_testflight.sh check    # build and look it over, send nothing
maintenance_scripts/dev_tools/ios_testflight.sh upload   # the same, then send it to App Store Connect
```

Both stop when the built app is not signed, has another bundle id, or lacks its
icon or its privacy file (`Sources/PrivacyInfo.xcprivacy`), or still holds a
switch of a test build. An upload also stops while anything under `ios/` is not
committed, and says which commit it sends. The build number is the time in UTC,
so each upload's is higher than the last. An upload signs in with an App Store
Connect key from `~/.config/joinery-test/appstoreconnect.env`, which is a file on
the Mac only while the finished build is sent.

- **The bundle id** (`com.getjoinery.member`) is fixed for good by the first
  upload.
- **The privacy file** names the one function on Apple's list the app uses,
  `UserDefaults`. A module that begins to use another (file dates, free disk
  space, time since start) adds it there, or Apple refuses the upload.
- **Encryption:** the app uses only Apple's own (`CryptoKit`, `Security`, https).
- A build can be installed from TestFlight for 90 days. Testers outside the
  team get a version after Apple's review of its first build; the reviewer needs
  a site's address and an account there.

## Tests

- `tests/functional/api/app_platform_test.php` — server platform: navigation
  filtering and tab pinning, bridge minting and target validation,
  single-use and expiry, app display mode, and lifetime coupling (key
  revocation and password change). Runs against dev with curl; see the
  harness header for usage.
- JoineryKit + JoineryMailKit + JoineryCalendarKit unit tests — on the mini
  (after syncing `ios/` to the build area): `cd dev/joinery-ios/joinery-kit
  && xcodebuild test -scheme JoineryKit-Package -destination "platform=iOS
  Simulator,name=iPhone 16"` (JSON parser, form definition and navigation
  parsing, visibility engine, submission bodies, error mapping, mail payload
  parsing, and calendar payload parsing + month math — all against captured
  live fixtures).
- `tests/functional/ios/phase2_gate.sh` — the native-core gate: drives the
  JoineryMember XCUITest suites in the Simulator against dev, orchestrating
  server state per suite (a member made for the sign-in gates suite, probe field for the no-rebuild form-change proof,
  reset-code extraction from `iem_inbound_email_messages` with outbound mail
  flipped to localhost SMTP for that leg so the locally-hosted fixture inbox
  receives in seconds, 426 via `api_min_client_versions`, failed-auth rate
  limit last — it leaves the runner's IP inside the 15-minute failed-auth
  window). The fixture account (`appdev.phase2@dev.getjoinery.com`, a
  store-mode alias on the live inbound domain) has its credentials in
  `~/.joinery_app_test_creds` on the dev box; the reset suite rotates the
  password every run.
- `tests/functional/ios/phase3_gate.sh` — the navigation + webview gate: the
  site's address (refused, taken, changed, and left when the site wants a newer
  app), Phase 2 auth/form suites as regression, tab bar + More from the
  navigation endpoint, an entry create/delete round-trip on the native
  calendar screens (the soft-deleted row verified in `cal_entries`), orders
  and conversations in
  the webview, mailbox read + reply on the native mail screens (fixtures via
  `phase3_fixtures.php`:
  mailbox grant for the fixture user plus the `phase3.sender` store alias
  the reply lands on — arrival verified in `iem_inbound_email_messages`
  with outbound flipped to localhost SMTP for the leg), a plugin
  profileMenu entry appearing with no rebuild (`menu_probe.php` syncs a
  probe entry through `PluginManager::syncMenus`, prune removes it), an
  off-site probe link on `/profile` opening Safari, and — last, because it
  revokes every session key for the fixture user — Revoke All on the App
  Sessions page signing out the webview and native layers in one gesture
  (`app_bridge_key_check_seconds=0` for that leg).
- joinery-android unit tests — on the mini (after syncing `android/` to the
  build area `~/dev/joinery-android`): `~/gradle-8.9/bin/gradle
  :joinery-android-member:testDebugUnitTest` (member payload parsing over the
  shared fixtures) plus the core, mail, calendar, and ai-chat module test
  tasks. The member module's fixtures
  (`src/test/resources/fixtures/*.json`) are the verbatim JoineryMemberKit
  fixtures, parity by construction.
- `tests/functional/api/fortress_phone_flow_test.php` — the phone's Fortress
  calls end to end over HTTP against dev: sign in, the sealed list, enrollment
  bound to the session key, the poll's sealed key opened with the device
  secret, the row and a part fetched by signed URL with no credential and
  opened. With `FORTRESS_CAPTURE_DIR` set it writes the envelopes both apps'
  parsing tests read (`plugins/mailbox/tests/fixtures/fortress_api/`).
- `tests/functional/ios/fortress_gate.sh` and
  `tests/functional/android/fortress_gate.sh` — the Fortress gates (live tier,
  on the mini). Fixtures come from `maintenance_scripts/dev_tools/walk_fixture.php`:
  `create <purpose> --fortress` (a mail vault from a keypair the script keeps in
  `/tmp/joinery-app-fortress-<purpose>.json`, so no browser is needed),
  `approve-device` (the link page's handover for the code the app shows),
  `deliver` / `deliver-relay`, `add-rule`, `retire-key` and `ai-on`. Legs:
  enroll, read and open a part, reply and forward with parts, a relay-sealed
  arrival parsed on the phone with a mail rule applied and a forward posted,
  on-phone search, a sealed draft saved, reopened and sent, lock and unlock,
  a retired key wiped and re-enrolled, the AI drain against a stand-in model
  (`tests/functional/android/ai_standin.py`), and a polled notification.
- `tests/functional/android/member_gate.sh` — the Android instrumented gate:
  drives the `joinery-member-android` Compose test suites on the emulator
  (`joinery_test` AVD) against dev, mirroring `phase3_gate.sh` leg for leg
  and reusing its platform-neutral seed scripts unchanged
  (`phase3_fixtures.php`, `phase3_conversation_fixtures.php`). Legs: the
  native member screens render with no webview present (dashboard, orders,
  subscriptions, events, conversations, security); a conversation round-trip
  (reply verified in `msg_messages`); mailbox read + reply and the folder
  picker filing a dedicated seeded thread (verified in
  `ilm_inbound_label_members`); the deliberately-web surfaces loading through
  the bridge from their native entry points (change plan from subscriptions,
  notifications from the dashboard); Revoke All from the native security
  screen signing the app out (`app_bridge_key_check_seconds=0`, last); and a
  module-less build landing every flipped entry on its web fallback. The
  fixture password never appears in a command line: the script streams the
  creds file over stdin to `/data/local/tmp/joinery_member_gate.creds` on the
  emulator (deleted at gate end) and the tests read it there. Every suite
  takes its Compose rule from `phoneComposeRule()` (`PhoneComposeRule.kt`),
  never `createEmptyComposeRule()` on its own: the library's own engine
  carries on with a request's answer on the network thread, where a screen can
  miss it and a web page refuses to load, while the rule keeps the app on the
  main thread as on a phone. Do not run the
  emulator while the mini's Ollama is serving a generation — they starve each
  other.
