# Plugin and Theme Developer Guide

## Licensing

The Joinery license includes a **plugin and theme exception**. Plugins and themes you create are yours — you may license them under any terms you choose, including commercial terms. The PolyForm Noncommercial license covers Joinery's core code, not your extensions. See the [Plugin and Theme Exception](https://developers.getjoinery.com/license#plugin-and-theme-exception) in LICENSE.md for the full text.

## Overview

A plugin adds a feature: its data models, its admin pages, and the member and public pages that use them. A theme sets how the site looks, and may replace any page of core or of a plugin with its own version. The router looks for a page in the theme first, then in the plugin, then in core.

It covers native plugins: PHP with a `plugin.json`. A folder holding only a `manifest.json` and a `src/` directory is a sandboxed plugin instead, which native loading skips. That kind is experimental, under active development and switched off by default: use it for experiments only. See [Sandboxed Plugins](sandboxed_plugins.md).

## Public Contracts

A plugin builds on Joinery through the contracts in this section. **Only what is listed here is public.** Every other class, table, registry and file in core or in another plugin is internal: it changes without notice, and a plugin that leans on it breaks without warning.

### Reaching core and other plugins

A plugin reaches another plugin the same way it reaches core, through a listed contract:

- **To add something to a feature** (an item on the calendar, a block for the page builder, a question at checkout), implement that feature's contract.
- **To react to something that happened** (a purchase completed, an address was verified), subscribe to its signal.
- **To offer something to callers outside the site** (an app, a page's script, another program), expose an API action.

Where no listed contract does what the plugin needs, the answer is a new contract, requested from the owner, and not a reach into the other side's models.

**A plugin that reaches into another plugin says so.** Naming another plugin's classes, reading its tables or including its files leans on internals that change without notice, and a plugin that does it lists the other plugin under `uses` in its `plugin.json`:

```json
"uses": ["store", "joinery_ai"]
```

`uses` says only that this plugin's code names that plugin's. It does not require the other plugin to be installed, which is what `depends` says, so the code checks that the plugin is on (`PluginHelper::isPluginActive()`) before it names anything of it. Two plugins may each list the other. `depends` alone allows no reach: a plugin that needs another installed and talks to it through contracts lists it under `depends` and not under `uses`.

**An extension is an optional part of another plugin.** A plugin that says `"extends": "mailbox"` is an extension of Mailbox: it may name its parent's classes and tables freely, its parent must be installed and on for it to be on, its parent cannot be switched off or uninstalled while the extension is on or installed, and the Plugins page lists it under its parent. It has its own version and its own switch, and it ships in the same release as its parent. The parent never names anything of its extension, and an extension has no extensions of its own.

`tests/unit/plugin_reaches_no_other_plugin_test.php` reads every plugin's code and holds three things: a plugin that names another plugin's class, table or folder lists it under `uses` or extends it; every plugin on a `uses` list is reached somewhere; and no plugin reaches into its own extension. A class another plugin's contract names as the one to implement or extend is the contract itself, and naming it is not counted.

**`kind`.** A plugin with no `kind` line is an unrestricted plugin: it may do anything the platform allows. `"kind": "contract"` is the only value the key takes, and a plugin that says it is refused at install and activation.

The three lines are checked when a plugin is installed and when it is switched on; a plugin that is already on keeps running, and a sync warns of a line that would be refused.

**The compatibility check.** A plugin that lists another under `uses`, or extends it, is read against that plugin's files, and the site says the one thing reading can know for sure: something the plugin names is not there. The reading is `PluginCompatibility` (PHP's own tokenizer over the files; nothing is loaded). It does not say a plugin works: a method that keeps its name and arguments and does something else is not seen.

What counts, in the plugin's own `.php` files outside `vendor/`, `node_modules/` and `tests/`:

| The plugin | Is a conflict when |
|---|---|
| calls a static method of one of the other plugin's classes, or reads one of its constants | the class does not have it, on itself or a parent. A class with `__callStatic` is never said to lack a static method |
| calls a static method or constructs one of its classes | fewer arguments are given than the method requires. A call that spreads an array is not counted, and more arguments than a method takes is no conflict: PHP accepts them |

Where the other plugin's earlier files are at hand to compare with, the reading also finds a class, a table, a column, a file or a method called on an object that the other plugin had and no longer has. A method called on an object counts only when no class on the site has a method of that name any more.

What happens:

- **Switching a plugin on** is refused while a conflict stands, and the refusal names each thing and where the plugin uses it. What is missing is kept on the plugin's row and shown on the Plugins page.
- **Installing a plugin** is never refused for a conflict. What is missing is stored, and switching it on is refused as above.
- **Replacing a plugin's files** (an upload, or an install by name) reads every plugin that is on and built on it. One that no longer fits is switched off, together with every plugin that requires it, and an admin notice says which plugin, which plugin changed under it and how many things it lost.
- **It comes back on by itself** at the next sync after nothing it lost is still missing, and the plugins that went off with it follow in the same sync. It gets one try: if switching it on fails for another reason it stays off and its row says why. A plugin an admin has switched on or off since, or told to stay off with **Keep it off**, is never switched on by the check.
- **A plugin the active theme needs** (it provides the theme, the theme requires it, or a plugin in that position requires it) is not switched off. It is left on, none of the plugins that require it is touched, and the notice says it is running over a plugin it no longer fits. Each sync asks again: once the theme no longer needs it, it is switched off like any other. A superadmin can accept it as it is with **Keep it on anyway**.
- **An upgrade** reads the plugins before the new code goes live, while the site still has each plugin's earlier files to compare with. It reads a pair only where one of the two stays as it is on the site (a plugin installed by upload, a local fork, one the release does not carry) and the release replaces the other; two plugins the same release brings are that release's own test's business. A plugin that would no longer fit is switched off before the swap, with every plugin that requires it, and the upgrade's transcript and its result name each thing it lost. If the upgrade does not land, the plugins it switched off are switched back on as they were. A plugin the active theme needs is left on and the upgrade goes ahead with a warning that it may roll back because of it. Nothing in this step stops an upgrade. See [Deploy and Upgrade](deploy_and_upgrade.md#the-compatibility-check-before-the-swap).
- **Switch on anyway**, on the Plugins page for a superadmin, switches the plugin on over what is missing. Those things are recorded on its row and never switch it off or refuse it again; a different missing thing still does.

A plugin's own `deactivate.php` runs when the check switches it off, and is told so: `{plugin}_deactivate(bool $by_check)` is given `true` then and `false` when a person does it. A plugin whose switch-off turns something off beyond itself (a service, a setting an admin chose) remembers it then and puts it back when it is on again. If it throws, the plugin is switched off without it. Uninstalling a plugin clears what the check stored for it.

The state is one JSON column on the plugin's row, `plg_compatibility`, and `PluginCompatibilityState` names its keys. `PluginManager::switchOffByCheck()` does the switching off and `PluginManager::compatibilityComeBack()` the coming back on.

`tests/unit/plugin_compatibility_pairs_test.php` reads every plugin in the tree that is built on another against it, and fails when one calls a static method or reads a constant the other does not have. Two plugins shipped in one release are held together by that test before the release.

### What a status promises

Each contract carries one status.

| Status | What a plugin author may rely on |
|---|---|
| **Stable** | It changes only with notice in the release notes and a period in which the old and new forms both work. |
| **Beta** | It is public and may be built on. It may change between releases; the release notes say when it does. |
| **Alpha** | It is listed so authors know it is intended to be public. Nothing about it is promised: it may change or be withdrawn in any release. |

A contract starts at alpha and moves up only after its open questions have been worked through.

### The list

| A plugin may | Status | Where it is described |
|---|---|---|
| Run something on a schedule | Alpha | [Scheduled Tasks](scheduled_tasks.md) |
| Expose its logic as API actions, for callers outside the site | Alpha | [API](api.md). The status is for what a plugin writes: the action and its descriptor. What a client of `/api/v1` may rely on is set out in [API § Contract](api.md#contract) |
| Put items on the calendar | Alpha | `includes/calendar/CalendarItemSource.php` |
| Add a section to an admin page for a user, a group or an event | Alpha | [Adding to Core Pages](#adding-to-core-pages) |
| Offer a set of people as an email audience | Alpha | [Email System](email_system.md) |
| Let members report its content to moderators | Alpha | [Social Features](social_features.md#content-reports) |
| Receive a kind of message from another Joinery site | Alpha | [Joinery Direct](joinery_direct.md) |
| Announce that something happened, or react when it does | Alpha | [Signals](signals.md). The mechanism is listed; each named signal carries its own status, and none is promised yet |
| Offer things to follow, or follow them | Alpha | [Tracking](tracking.md) |
| Deliver what a customer bought | Alpha | [Store](../plugins/store/docs/overview.md), `FulfillmentProvider` |
| Ask the buyer for something at checkout | Alpha | [Product Requirements](../plugins/store/docs/product_requirements.md) |
| Describe its pages for search engines | Alpha | [SEO Metadata](seo_metadata.md) |
| Name the files it stores | Alpha | [File Origin Tags](#file-origin-tags-declarative) |
| Show a count beside its admin menu entry | Alpha | `includes/AdminMenuCounts.php` |
| Connect to a member's outside account | Alpha | [OAuth2](oauth2.md) |
| Ask a member to confirm it is really them | Alpha | [Account Security](account_security.md#step-up-confirmation) |
| Have a member sign a statement with a passkey | Alpha | [Passkeys](passkeys.md#signing-a-statement) |
| Offer blocks to the page builder | Alpha | [Component System](component_system.md) |
| Say what it depends on and report whether it is working | Alpha | [Declaring Host Provisioners](#declaring-host-provisioners) |

### What a plugin must use

Two services are not optional. A plugin that does either job another way is unsafe.

| When a plugin | It uses | Status |
|---|---|---|
| Opens a file or bytes that came from outside | The parser jail: [Parsing Outside Bytes](#parsing-outside-bytes) | Alpha |
| Fetches a web address a user or a remote party supplied | `SafeHttpClient` (`includes/SafeHttpClient.php`) | Alpha |

A file function never opens a web address on a web request: web PHP runs with `allow_url_fopen = Off`, so `file_get_contents('https://...')`, `fopen()`, `copy()` and `get_headers()` on an address fail there. Fetch with `SafeHttpClient`, or with curl for an address the plugin itself fixes.

### Open points per contract

The parts of each listed contract that are least settled. An author building on one keeps these at arm's length.

**Every contract.** A plugin registers by declaring, in a folder core reads or in `plugin.json` ([Registering](#registering-declarative)). The key a contract is declared under is not part of what is listed.

| Contract | Least settled |
|---|---|
| Run something on a schedule | Retention windows and `run_on_success` in the task file. |
| Expose API actions | The full set of descriptor keys is not gathered in one place. An action's output shape is declared nowhere but its documentation. There is no supported way to call an action from PHP inside the site: actions serve callers outside it. |
| Put items on the calendar | The optional methods `priority()`, `label()` and `color()` are not part of the declared interface. The fields of `CalendarItem` and `CalendarSubject`. A member shows or hides a source as a whole, never a part of it. |
| Add a section to an admin page | Two interfaces do one job: `AdminUserPanel` for a user, `AdminEntityPanel` for the rest. The `$context` keys differ per host page and are not listed. A panel returns HTML it builds with `AdminPage`. |
| Offer an email audience | `resolve()` returns every person at once. The contract carries no statement of consent: the plugin answers for whether these people may be mailed. |
| Let members report content | One implementation exists, the forum's. |
| Receive a message from another site | A kind's payload passes between sites on different versions. Kind names are shared by every plugin. Only receiving is listed; sending is not. |
| Signals | No named signal or payload field is promised. A subscriber runs inside the request that dispatched the signal. Subscribers from different plugins run in no promised order. |
| Tracking | A source or tracker is an array of named callables; an entry with a misspelled name is ignored. The set of events. |
| Deliver what a customer bought | The provider is handed the store's product, order, order line and buyer objects, whose shape is not part of what is listed. The keys of the array `fulfill()` returns. All seven methods are required. |
| Ask the buyer for something at checkout | `get_modified_price()` and `extra_cart_lines()`, the two methods that change what a buyer pays. The requirement is handed the store's own objects. |
| Describe its pages for search engines | The fields of a `seo_entity` entry. The model's `seo_public_records()`, which decides what the sitemap lists, is required and is not checked for. |
| Name the files it stores | None recorded. |
| Show a count beside its admin menu entry | The counter runs on every admin page load and reads stored facts only. |
| Connect to a member's outside account | The consumer stores the token it is handed. Purpose names are shared by every plugin. |
| Ask a member to confirm it is really them | An account with no second factor enrolled passes without a confirmation. |
| Have a member sign a statement | One consumer exists, Joinery Sign. |
| Offer blocks to the page builder | Block type names are shared by core and every plugin. A block's `css_framework`. |
| Say what it depends on | A `probe` check's `host` other than `host-gateway`. A `code` check runs each time the Plugins page opens. |
| The parser jail | What a parse returns on a site where the jail is not installed. |
| `SafeHttpClient` | None recorded. |

### Not public

These exist in the tree and are for Joinery's own plugins. An outside plugin uses the alternative named.

| Internal | Use this |
|---|---|
| Incident sources on a management node | A signal, or a Tracking source |
| Tools handed to the AI assistant | An API action marked with `ai_agent` |
| A notice above every admin page | Tracking, or a count beside the menu entry |
| Purchase hook functions | A fulfilment provider where the product delivers something; the purchase signal otherwise |
| Setup that runs as root | Not available to an outside plugin |
| Member dashboard cards, photos on a plugin's records, large uploads, setup wizard steps, DNS record plans | In development; not yet listed |

## Current Architecture

### Plugin Architecture

**Plugins provide:**
- Data models and business logic
- Admin interfaces
- Database migrations
- API endpoints and webhooks
- Background processing
- User-facing views served under the plugin's URL namespace (see [Plugin URL Namespace](#plugin-url-namespace) below)

### Theme Architecture (Frontend + Routing)

**Themes handle all user-facing functionality:**
- URL routing and route definitions
- Public page templates and views
- Static assets (CSS, JS, images)
- User interface presentation
- Integration with plugin backend services
- Theme-specific class implementations (PublicPage, FormWriter extensions)
- CSS framework-specific customizations

#### Hybrid Plugin/Theme System

The system now supports a hybrid approach where:
- **Plugin views can be accessed by themes** through the view resolution fallback chain
- **Themes can override plugin views** with their own copies, under `theme/{theme}/plugins/{plugin}/views/`
- **Multiple fallback paths** ensure views are found even when themes don't provide them
- **Theme-specific includes** allow custom class implementations while maintaining compatibility

### Route Processing Order

> For complete routing documentation (adding pages, route options, common patterns), see **[Routing](routing.md)**.
> This section covers how routing interacts with plugins and themes.

Routes are processed in this order:
1. **Static routes** - Direct file serving with caching
2. **Theme routes** - Theme-specific routing (serve.php in theme directory)
3. **Plugin routes** - Merged from active plugin serve.php files (namespaced)
4. **Custom routes** - Complex logic routes (in main serve.php)
5. **Dynamic routes** - Standard view and model routes
6. **View fallback** - Auto-discovery: theme → plugin namespace → base → 404

#### View Resolution Chain

When a view is requested, the system searches in this order:
1. **Theme copy** - for a view the plugin has, `/theme/{theme}/plugins/{plugin}/views/{view}.php`; for any other view, `/theme/{theme}/views/{view}.php`
2. **Plugin views** (if plugin specified) - `/plugins/{plugin}/views/{view}.php`
3. **Base system views** - `/views/{view}.php`
4. **404 error** if no view is found

This allows themes to override any view while providing automatic fallback to plugin or system defaults. A theme's flat `views/` folder holds copies of core views only, so a theme's homepage `views/index.php` never replaces a plugin's `views/index.php`.

## Plugin Development

### Where does each piece go?

Before diving in, a quick reference for the four common things plugins need to register. Use this to jump to the right section — each row points to the one canonical path.

| What you're adding | Where it goes | Section |
|---|---|---|
| Hooks core or another plugin calls (upload purposes, File decrypt hooks, policy callables, window caps, deferred work) | entries under `contracts` in `plugin.json` | [Registering](#registering-declarative) |
| Tables and columns | `$field_specifications` in a data class under `data/` — applied automatically on install and sync | [Table Creation](#table-creation-automatic) |
| Admin menu entries | `adminMenu` key in `plugin.json` — created on activate, removed on deactivate/uninstall | [Plugin Menus](#plugin-menus-declarative) |
| Default plugin settings | `settings` array in `plugin.json` — seeded on activate and sync | [Plugin Settings](#plugin-settings-declarative) |
| Signals your plugin emits, or reactions to existing signals | `signals` key in `plugin.json`, and `contracts.signal_subscriber` entries | [Plugin Signals & Subscribers](#plugin-signals--subscribers-declarative) |
| A cloud-offload store profile (move rows' bytes to a bucket) | `storage_profiles` array in `plugin.json` — a `StorageProfile` class name | [Storage Profiles](#storage-profiles-declarative) |
| Public pages that belong in the sitemap and the SEO inventory | `publicPaths` key in `plugin.json` — a list of same-site paths, e.g. `["/forum"]` | [SEO Metadata](seo_metadata.md#what-is-enumerated) |
| Receiving email addressed to a feature of your plugin | `contracts` entries under `mailbox.inbound_handler` in `plugin.json` — a key and an `InboundAddressHandler` class | [Mailbox: email handlers](../plugins/mailbox/docs/overview.md#email-handlers-and-personal-addresses) |
| A button on a message in the mailbox reader | `contracts` entries under `mailbox.message_action` in `plugin.json` — key, label, icon, same-site url | [Mailbox: buttons on a message](../plugins/mailbox/docs/overview.md#buttons-on-a-message-in-the-reader) |
| A cross-instance payload kind on the Joinery Direct channel | `contracts.direct_kind` entries in `plugin.json` — a kind and its handler class (`gate`/`ingest`) | [Joinery Direct](joinery_direct.md#serving-a-kind-the-plugin-surface) |
| Something to put on a server this site creates (a relay, say) | `contracts.rollout_payload` entries in `plugin.json` — a key and a `RolloutPayload` class | [Server Rollouts](server_rollouts.md#writing-a-payload) |
| Default content in models that open to packs (products, versions, settings) | a content pack folder in `content_packs/` — applied once per install | [Content Packs](#content-packs) |
| Other initial data (seed rows, categories, etc.) | `.sql` file in `migrations/`, numbered for order, idempotent | [Migration System](#migration-system) |
| Activate/deactivate logic | `activate.php`, `deactivate.php` at the plugin root, each defining `{plugin}_activate()` / `_deactivate()` | [Plugin Lifecycle](#plugin-lifecycle) |
| Uninstall external cleanup *(optional)* | `uninstall.php` defining `{plugin}_uninstall()` — only for work the declarative systems can't do (external API calls, filesystem cleanup) | [Uninstall Script](#uninstall-script) |

If you find yourself writing SQL to INSERT menu rows, or CREATE TABLE statements in a migration, stop — you're on the wrong path. Those pieces come from the data class and `plugin.json` respectively.

### Moving data: use what the platform has

A plugin is PHP, pages and browser script. It never needs a server program of its own to move data, and it cannot install or run one. Before designing a WebSocket server, a message queue or a signed-token scheme, find the row below that matches what is talking to what.

| Who talks to whom | Use | Where |
|---|---|---|
| Your page and this site | An API action, called with `joineryApi.post('{plugin}/{action}', {...})`. The visitor's session is the credential; a signed-out visitor is admitted by `allow_guest`. | [Exposing API Actions](#exposing-api-actions), [API § Browser sessions](api.md#browser-sessions-page-javascript) |
| Your page, kept current ("near real time") | The same API action, asked again on a timer by `joineryPoll.create()` (`assets/js/joinery-poll.js`): one to three seconds while something is happening, slower when idle. | below |
| Two visitors' browsers, live (voice, video, a shared cursor, a game) | The browser's own WebRTC. The site only passes the few setup messages between them, through two API actions and the poll above. | below |
| A person here and a person on another Joinery site | Joinery Direct, a `contracts.direct_kind` entry in `plugin.json`. Signed, consent-gated, addressed to a person. | [Joinery Direct](joinery_direct.md#serving-a-kind-the-plugin-surface) |
| This site telling an outside service that something happened | A signal; the operator points a webhook at it. | [Plugin Signals & Subscribers](#plugin-signals--subscribers-declarative), [Webhooks](webhooks.md) |
| This site calling an outside service | An ordinary HTTPS request from your logic or a scheduled task. The service is a dependency and needs the owner's approval. | [Scheduled Tasks](scheduled_tasks.md) |
| Email arriving for a feature of your plugin | A `mailbox.inbound_handler` entry under `contracts` in `plugin.json`. | [Mailbox: email handlers](../plugins/mailbox/docs/overview.md#email-handlers-and-personal-addresses) |
| Work that takes longer than a request | A scheduled task. | [Scheduled Tasks](scheduled_tasks.md) |

**Keeping a page current.** Give the page one "what changed since X" action and poll it. The poll helper never overlaps requests, backs off when the server struggles, and pauses while the tab is hidden (`pauseWhenHidden: false` keeps it going). A held connection (a WebSocket, server-sent events, a long poll) ties up one PHP worker per open tab, and a site has few. The messenger is the worked example: `plugins/messenger/logic/messenger_poll_logic.php` and `plugins/messenger/assets/js/messenger.js`.

Mind the request budget when you choose a rhythm ([API § Rate Limiting](api.md#rate-limiting)). A signed-in member has 5,000 requests an hour across all their pages. Signed-out visitors share 1,000 an hour per address. One request a second is 3,600 an hour, so poll fast only while something is in progress. A page a guest keeps open and polling can give guests a budget of its own: declare `guest_rate_limit` in the action's descriptor, naming two settings your plugin declares ([API § Rate Limiting](api.md#rate-limiting)).

**Two browsers, live.** Browsers carry voice, video and data straight to each other; the site carries none of it. What they need from a server is small:

1. **A way to pass setup messages.** Each browser posts its offer, answer and candidate addresses to the site, and fetches the ones waiting for it. That is one table and one polling API action that carries the browser's queued messages out and brings the waiting ones back. The exchange is a few kilobytes at the start of a session. It does not need a WebSocket. The Joinery Calls plugin is a working example (`plugins/joinery_calls/docs/overview.md`).
2. **A STUN server**, which tells a browser its own public address. Any public one works. It is an outside service, so it is a dependency and needs the owner's approval.
3. **Optionally a TURN server**, which carries the media for the callers whose networks block a direct path. It is a program with public ports (coturn) that the operator installs. A plugin stores its address and shared secret in settings and hands each browser a short-lived credential made with `hash_hmac()`.

Page script is a file in your plugin's `assets/js/` (the site's policy refuses inline script and scripts from other hosts). The site's policy lets a page's script connect only to the site itself, which the pattern above never leaves.

**What a plugin cannot do.** It cannot run a background program, open a port, add a web-server proxy rule, or have root install software for it beyond what `host_apps.json` approves ([Declaring Dependencies](#declaring-dependencies)). A design that needs one of these is not a plugin design; raise it with the platform's maintainers before building around it.

### Registering (Declarative)

A plugin registers by declaring. Every hook core or another plugin calls is an
entry under `contracts` in `plugin.json` ([Declaring What a Plugin Implements](#declaring-what-a-plugin-implements)),
the vault's among them ([Building a Vault Consumer](#building-a-vault-consumer)).
An entry names a class and a public static method, or plain values; core reads
the manifest and calls the method when it needs it.

No plugin code runs to register anything:

- There is no bootstrap file. A top-level `bootstrap` key in `plugin.json` is
  refused when the plugin is switched on. Where an active plugin carries one
  anyway, the file is not run, unlock windows take the hardened caps and a key
  rotation is refused, until the key is removed.
- A route file (`serve.php`) holds the `$routes` array and nothing else.
- No plugin calls a registry's registration method (`SomeRegistry::register()`,
  `VaultUnlock::onReseal()`, ...). A registry a plugin defines itself is its own.

`tests/unit/plugin_registers_by_declaring_test.php` reads every plugin for all
three.

**Contributing setup wizard steps.** A plugin lists its steps in `plugin.json`
under `contracts.setup_step` (see `docs/admin_pages.md` § Setup steps for the
fields). The entry is all a step needs to appear in `/setup`, the header pill,
and the login gate. A page the login gate must not interrupt, such as a step of a
purchase, is listed in `plugin.json` under `contracts.setup_quiet_page`: `{ "path": "/exact/path" }`, `{ "path": "/a/path/*" }` for every page under it, or `{ "area": "cart", "page": "checkout" }` for a page one of the plugin's own areas lists. Keep the step's `render_file` partial under the plugin's
`includes/` (not `views/`, which would make it routable), and keep `status()`
cheap — it runs when the wizard or pill asks, wrapped so a throw reads as
not-started rather than a fatal. The mailbox plugin's `mail_import` step is
the reference implementation.

**Contributing admin-header notices.** A plugin that learns something every
operator must know wherever they are — mail that has stopped arriving, a
credential about to lapse — declares a renderer in its `plugin.json` under
`contracts.admin_notice` (a name, a class and a public static method; see
`docs/admin_pages.md` § Admin header notices). The renderer runs on every admin page
load, so it reads stored facts only and returns `''` unless there is something
to do. The mailbox plugin's `MailboxAttentionNotice` is the reference
implementation.

**Counting what waits on a menu entry.** A plugin page where things wait for a
person can show how many beside its admin menu entry: declare a counter for
the entry's slug in `plugin.json` under `contracts.admin_menu_count`
(`{ "slug": ..., "class": ..., "method": ... }`, a public static method that
takes no arguments). The counter returns an int and runs on every admin page load, so
it reads stored facts only; 0 shows nothing, and a counter that throws is
logged and shows nothing. A section shows the sum of its entries' counts, so a
collapsed section still says something waits inside. Server Manager's
Incidents entry (`IncidentNotice::menu_count`) is the reference
implementation.

### Classes Resolve By Name

Name a class and it loads. That covers every class in core `includes/` and
`data/`, and every class in an active plugin's `includes/` and `data/` — your
own plugin's classes included. Nothing has to be required first.

`PathHelper` stays for files that are not classes: view fragments, templates,
seed data, the Composer autoloader.

```php
// In any plugin file (admin, views, includes, etc.)

// ✅ CORRECT — name the class, it loads
$settings = Globalvars::get_instance();
$theme = $settings->get_setting('theme_template');

$user = new User($session->get_user_id(), TRUE);
$notes = new MultiAcmeNote(array('user_id' => $user->key));

// ✅ CORRECT — PathHelper for a file that is not a class
require_once(PathHelper::getIncludePath('plugins/acme/includes/acme_panel.php'));

// ❌ WRONG — hand-built relative paths
require_once(__DIR__ . '/../../includes/PathHelper.php');
require_once(__DIR__ . '/../../data/users_class.php');
```

A class added while a site is running resolves without a cache flush: the
lookup rebuilds its map once before giving up. Activating or deactivating a
plugin drops the map, so the active set and the resolvable set never disagree.

An inactive plugin's classes deliberately do NOT resolve — that is what makes
`class_exists('SomePluginClass')` a truthful answer to "is this feature
available here?"

#### Common SessionControl methods

`SessionControl::get_instance()` is the only session entry point. The methods a plugin most
often needs:

| Method | Returns | Use |
|--------|---------|-----|
| `is_logged_in()` | bool | Gate member-only behaviour |
| `get_user_id()` | int user id (0/none if not logged in) | Scope queries to the current member — essential for any member-owned plugin data |
| `get_permission()` | int permission level | Compare against the [permission ladder](#) (0 any member, 5+ admin) |
| `check_permission($level)` | void (redirects/401s if unauthorized) | Redirects to `/login` if not logged in, throws 401 if under-ranked. An admin page does not call it: its `@joinery-admin` header is checked by the router ([Permissions](permissions.md#pages)) |
| `get_timezone($default = NULL)` | IANA tz string | Pass to `LibraryFunctions::convert_time()` for display |
| `set_return()` / `get_return()` | void / url | Remember where to send the user back after login |
| `get_shopping_cart()` | cart object | Commerce flows |

Read `includes/SessionControl.php` for the full surface; the above is what most plugin code
touches. Note `get_user_id()` is the member-scoping primitive — there is no `$_SESSION` access
in plugin code.

### Plugin Naming

Plugin directory names appear directly in user-facing URLs (`/{pluginname}/*`, `/profile/{pluginname}/*`, `/admin/{pluginname}/*`), so choose them carefully:

- **Must be distinctive** — avoid generic names like `events`, `billing`, `users`
- **Use the product or brand name** — e.g. `scrolldaddy`, `mailbox`
- **Short, lowercase, underscores for multi-word** — e.g. `dns_filtering` not `DnsFiltering`
- **One global space of names** — a third party's plugin names start with its own vendor prefix (`acme_reviews`); new Joinery plugins start `joinery_` (`joinery_ai`, `joinery_blog`)
- **Must not equal a word a plugin area holds** — install and activation refuse a name that is any area's word, since the word would swallow the plugin's pages ([Areas and words](#areas-and-words))
- **Must not match a reserved system segment** — the following names are rejected at activation:
  `profile`, `admin`, `login`, `ajax`, `api`, `assets`, `theme`, `plugins`, `views`, `uploads`, `utils`, `tests`, `docs`, `specs`, `migrations`, `data`, `includes`, `logic`, `adm`
- **Must not take a core page's address** — a plugin named like a core page (`views/{name}.php` or `views/profile/{name}.php`) is rejected at activation when it would answer that page's address: it has a `serve.php`, or `views/index.php` beside `views/{name}.php`, or `views/profile/index.php` beside `views/profile/{name}.php`. A plugin that shares the name and answers neither address activates. Sync reports an active plugin that starts to clash as a warning.

A plugin name that passes activation will own its URL namespace for the lifetime of the install. Choose something that won't conflict with other plugins or future system pages.

### Plugin URL Namespace

Every active plugin owns three URL prefixes automatically:

| URL pattern | View file | Example |
|-------------|-----------|---------|
| `/{plugin}` | `plugins/{plugin}/views/index.php` | `/scrolldaddy` |
| `/{plugin}/*` | `plugins/{plugin}/views/*.php` | `/scrolldaddy/pricing` |
| `/profile/{plugin}` | `plugins/{plugin}/views/profile/index.php` | `/profile/scrolldaddy` |
| `/profile/{plugin}/*` | `plugins/{plugin}/views/profile/*.php` | `/profile/scrolldaddy/devices` |
| `/admin/{plugin}` | `plugins/{plugin}/views/admin/index.php` | `/admin/scrolldaddy` |
| `/admin/{plugin}/*` | `plugins/{plugin}/views/admin/*.php` | `/admin/scrolldaddy/settings` |

**Auto-discovery:** Create a view file and the URL works immediately — no serve.php entry needed. The router serves the theme's copy (`theme/{theme}/plugins/{plugin}/views/...`) or the plugin's file, and only for a file the plugin has → 404.

**A view a route serves has one address.** Once a route in your `serve.php` (or core's) names a view, that view answers only at the route's address, with the route's `check_setting`, `static_cache` and other options. Its auto-discovered address is a 404.

**Index convention:** When the URL has no trailing path (e.g. `/profile/scrolldaddy`), the router loads `index.php` from the corresponding views subdirectory.

**Internal links must always use namespaced URLs:**
```php
// ✅ CORRECT
<a href="/profile/scrolldaddy/devices">My Devices</a>

// ❌ WRONG — only works on sites where this plugin IS the theme
<a href="/profile/devices">My Devices</a>
```

**Plugin-as-theme shortcut:** When a plugin is set as the active theme (`theme_template = 'plugin'`), its views are found through theme resolution. Both `/profile/devices` (clean URL via theme) and `/profile/scrolldaddy/devices` (namespaced URL) resolve to the same file.

**Adding permissions or model binding:** Use serve.php for routes that need more than a view file — but the route pattern must be within the namespace:
```php
// plugins/myplugin/serve.php
$routes = [
    'dynamic' => [
        '/profile/myplugin/settings' => [
            'view'           => 'views/profile/settings',
            'min_permission' => 0,
        ],
    ],
];
```
`dynamic` and `custom` routes outside the namespace are dropped with a logged warning. A plugin's `static` routes are never served (core's static routes are matched before plugin routes join the table) and are dropped with a logged warning; a plugin's files are served from `/plugins/{plugin}/assets/`.

### Areas and words

A plugin can divide its pages into **areas**, each answering at a public **word** named in `plugin.json`, so the store's cart lives at `/cart` rather than `/store/cart`. Declare them:

```json
"areas": {
    "cart":    { "word": "cart", "fallback": "basket",
                 "pages": { "cart": "", "checkout": "checkout", "confirm": "confirm" } },
    "account": { "word": "billing", "scope": "profile",
                 "pages": { "home": "", "orders": "orders" } }
}
```

- **`word`** is the area's address. **`fallback`** (optional) is a second word for when the first is held. At activation and every sync, an area with no word takes its `word` if it is free, else its `fallback` if that is free; if core, a plugin's name or another area holds both, the area answers at its internal address and activation still succeeds. The Plugins page says where each area answers and why. Sites do not change words.
- An area keeps the word it got, so a plugin activated later never takes it. Change `word` or `fallback` in an update and the area lets go of a word they no longer name at the next sync, then takes the first free one; its SEO rows follow it. Drop or relabel an area and its word is let go.
- **`scope`** is `public` (default; `/{word}/...`) or `profile` (`/profile/{word}/...`). Each scope is its own space of words.
- **`pages`** lists the pages other code may link to: key => sub-path under the word (`""` is the area itself). A page not listed cannot be linked from outside the plugin's own code.
- Labels, words and page keys hold lowercase letters, digits, `_` and `-`. A word may not be the plugin's own name, a fallback must differ from its word, and two areas of one plugin may not name the same word in one scope. Install refuses a malformed `areas`; an area whose entry an update breaks is ignored and logged, and keeps its word until the entry is fixed.
- Areas are optional. A plugin with none answers at `/{plugin}/...` as above. Sandboxed plugins have no areas.

**Routes.** Each area page is declared in your `serve.php` at its **internal address**, `/{plugin}/{area}/{rest}` (or `/profile/{plugin}/{area}/{rest}`):

```php
$routes = [
    'dynamic' => [
        '/store/cart'          => ['view' => 'views/cart', 'static_cache' => false],
        '/store/cart/checkout' => ['view' => 'views/checkout', 'static_cache' => false],
    ],
];
```

The router turns `/cart/checkout` into `/store/cart/checkout` before matching, and forwards `/store/cart/checkout` to `/cart/checkout`, so every page has one public address ([Routing](routing.md#plugin-areas-and-words)). An area page needs an explicit route: auto-discovery never finds it by its word.

**Name pages.** A page directly under the plugin's name, `/{plugin}/{page}`, belongs to no area and never moves. Use one for an address a long-lived email must reach (`/mailbox/forward-confirm`). An address held outside the site (another site, a payment provider, an app-store file, a printed code) is a core route handed to the plugin, never a name page, so renaming or splitting the plugin cannot break it.

**Links.** Never write a plugin page's address as text: the area may answer at its fallback or internal address on a given site.

| You have | Use |
|----------|-----|
| A page an area lists | `PluginHelper::url('store', 'cart', 'checkout', $query = [], $absolute = false)` — null while the plugin is off (show no link); throws on an undeclared area or page |
| A page your own area lists, as a plain string (a redirect, a form action) | `PluginAreas::pagePath('store', 'cart', 'checkout', $query = [], $absolute = false)` — never null; for your own code only |
| Any path under your own area | `PluginHelper::getInstance('store')->areaPath('cart', 'clear')` |
| A record's own page | `public static $url_area = ['store', 'products', ''];` on the model: `get_url()` gives `/{word}/{sub-path}/{link}`, false while the plugin is off |
| A menu entry or `publicPaths` entry | `"{area:cart}/checkout"` — stored as `{area:store.cart}/checkout` and resolved when shown; hidden while the plugin is off |

Only the plugin itself, and plugins that list it under `depends` or `uses` or extend it, call `url()` with its name. `url()` answers null while that plugin is off. Core and themes never name a plugin: where they need a link to a plugin's page, they ask a registry the plugin fills. The header cart link is one (`StoreHeaderMenu::cart`, declared under `contracts.header_menu_item`); `SiteLinkRegistry` is the general one, by role. A plugin declares its offer in `plugin.json` and core calls the method when a page asks for the role:

```json
"contracts": {
    "site_link": [ { "role": "suggested_page", "key": "store_products", "class": "StoreSiteLinks", "method": "suggestedProducts" } ]
}
```

```php
// The declared method: a link core's 404 page suggests, a list of links, or null for none.
public static function suggestedProducts(): ?array {
    return array('label' => 'Products', 'url' => PluginHelper::url('store', 'products', 'products'));
}

// Core or a theme: every link offered for a role, or the first one.
foreach (SiteLinkRegistry::links('suggested_page') as $link) { ... }
$signup = SiteLinkRegistry::link('newsletter_signup');   // null: show no form
```

The roles are `suggested_page` (the 404 page's suggestions), `newsletter_signup` (where a theme's newsletter form posts), `homepage` (a page the settings page offers as the site's homepage; the homepage then renders that page at `/`, or the welcome page while the plugin or its route's `check_setting` is off), `menu_link` (pages the menu editor offers), `sign_in_option` (another way to sign in, drawn as a button at the top of the sign-in page; `url` is a page on this site that starts it) and `call` (starting a call from elsewhere, such as the Call button in a conversation: `url` is the member's calls page and `action` your plugin's `call_start` action, `{plugin}/call_start`, which starts a call and returns its link as `url`). An offer returns `['label' => ..., 'url' => ...]`, optionally with `'action' => 'plugin/action'`, or null for "not now".

Email templates name an area page through a variable the sender fills from the area (`*subscriptions_url*`, `*billing_url*`), never `*web_dir*/...` The plugin supplies the variable once, for every sender of the template, in its `plugin.json`, naming a public static method that returns variable name => value:

```json
"contracts": {
  "email_template_vars": [
    { "templates": ["subscription_cancelled", "subscription_expired"], "class": "SubscriptionEmails", "method": "link_vars" }
  ]
}
```

`EmailTemplateRenderer::fill_template()` merges these into every send of the named templates; a value the sender passes for the same name wins.

`tests/unit/plugin_address_literals_test.php` holds all of this: it fails on a plugin page's address written as text anywhere code, JSON or a template can hold a link, and on a `url()` call from core, a theme, or a plugin that does not depend on the one it names.

**Lifecycle.** Deactivating a plugin keeps its words; uninstalling deletes them, and puts a homepage setting that names one of its pages back to its default. Every change of a word clears the page cache.

### Required Plugin Structure

```
/plugins/my-plugin/
├── plugin.json                  # Plugin metadata
├── serve.php                    # Only needed for routes requiring model/permission config
├── views/
│   ├── index.php                # /myplugin (landing page)
│   ├── pricing.php              # /myplugin/pricing
│   ├── profile/
│   │   ├── index.php            # /profile/myplugin
│   │   ├── dashboard.php        # /profile/myplugin/dashboard
│   │   └── settings.php        # /profile/myplugin/settings
│   └── admin/
│       ├── index.php            # /admin/myplugin
│       └── config.php           # /admin/myplugin/config
├── data/                        # Data model classes
├── logic/                       # Business logic (LogicResult pattern)
├── admin/                       # Admin interface files (/adm/admin_*)
├── ajax/                        # External webhooks only (page JS uses /api/v1 actions)
├── includes/                    # Helper classes and libraries
├── migrations/                  # Database migrations
├── content_packs/               # (optional) one folder per pack — applied once per install
│   └── defaults/
│       ├── pack.json
│       └── description.txt
├── sync.php                     # (optional) runs on every sync — seed declared rows here
└── uninstall.php               # (optional) external-cleanup hook — most plugins don't need one
```

### Plugin.json Requirements

**Minimum required plugin.json:**
```json
{
    "name": "My Plugin Name",
    "version": "1.0.0",
    "description": "Plugin description"
}
```

**Complete plugin.json example:**
```json
{
    "name": "My Advanced Plugin",
    "description": "A comprehensive backend plugin",
    "version": "2.1.0",
    "author": "Your Name or Company",
    "license": "MIT",
    "status": "beta",
    "audience": ["mysite.com"],
    "homepage": "https://yoursite.com/plugin-docs",
    "requires": {
        "php": ">=8.0",
        "joinery": ">=1.0",
        "extensions": ["pdo", "json", "curl"]
    },
    "depends": {
        "core-plugin": ">=1.0"
    },
    "uses": ["core-plugin"],
    "host_installer": "provisioning/install_myplugin.sh",
    "provides": ["api-endpoint", "widget-support"],
    "tags": ["utility", "api", "backend"]
}
```

> **Informational-only keys.** `author`, `license`, `homepage`, `tags`, and `provides` are
> documentation metadata — the system reads the manifest but does **not** act on these keys.
> In particular, `provides` does **not** create any dependency, capability, or routing effect;
> declaring `provides: ["widget-support"]` does not make another plugin able to `depends` on it.
> The keys the loader actually consumes are `name`, `version`, `description`, `requires`,
> `depends`/`conflicts`, `uses`, `extends`, `kind`, `settings`, `adminMenu`, `profileMenu`, `contracts`, `ownContracts`,
> `signals`, `appAccess`, `host_installer`, `host_remover`, `receives_upgrades`, `included_in_publish`,
> `audience`, `status`, `security_fixes`, and `deprecated`/`superseded_by`.

#### Licensing and maturity metadata

**`license`** names the terms the plugin ships under and must agree with the
`LICENSE.md` file in the plugin's directory. First-party free plugins declare
`PolyForm-Noncommercial-1.0.0`, which every first-party plugin uses. A plugin
sold on its own declares `Joinery-Commercial`. The core `LICENSE.md`'s plugin and theme
exception means third-party authors license their own plugins however they
choose — a plugin that interfaces with the platform through its extension
points is not a derivative work of the core.

The two values also decide what a business licence buys. The Joinery Business
License covers the core platform together with every bundled plugin and theme
whose directory does not carry a Joinery Commercial Plugin License, so a
`PolyForm-Noncommercial-1.0.0` plugin is included in that purchase, while a
`Joinery-Commercial` one is sold on its own. Free-plugin `LICENSE.md` files
carry a business-use notice pointing at `LICENSE-BUSINESS.md`, so a commercial
reader is never left at a licence with no path to purchase.

**`status`** is an honest maturity label: one of `development`,
`experimental`, `beta`, `stable`, or `deprecated`. Absent means `stable`. It
always agrees with the version (see [Component Versioning](#component-versioning)). It renders as a badge
wherever the package is listed — the admin Plugins and Themes pages, and
the Marketplace cards, which badge every catalog item so a stable package
says so rather than saying nothing. The distribution catalog publishes the
value for both plugins and themes. An unknown value is a manifest validation
error, not a silently ignored string. Status gates nothing — an
`experimental` package installs, activates, and updates exactly like a
`stable` one. Themes declare it in `theme.json` with the same vocabulary.

**`requires_entitlement`** marks a `Joinery-Commercial` plugin whose license
is sold as a store product; no first-party plugin declares it. It is surfaced
by the distribution catalog (`?list=plugins`) so installers and marketplace
listings can tell paid plugins from free ones. Delivery is not gated on it —
the license terms, not a technical check, carry the one-production-instance
grant.

#### Component Versioning

The `version` field is the source of truth for a component's released identity, and it carries through to its archive filename (`{name}-{version}.tar.gz`). Core (`VERSION`), every plugin and every theme follow one policy.

**A version is three numbers.** The first two say how finished the component is; the third counts changes.

| First two numbers | Stage | `status` |
|---|---|---|
| 1.0 and up | Stable | `stable` |
| 0.9 | Beta | `beta` |
| 0.8 | Alpha, experimental | `experimental` |
| below 0.8 | Under development | `development` |

- **The first and second numbers belong to the owner.** Neither changes without the owner's explicit instruction naming the component and the number. A new component starts at the number the owner gives it.
- **Every change raises the third number**, unless the owner says otherwise. It has no upper limit: `1.0.314` is a stable component 314 changes on.
- **`status` agrees with the number.** A component moved to another stage has both changed together.

`tests/unit/component_versions_test.php` holds all of this: it lists the first two numbers of every component as the owner set them, and fails on a manifest that differs, on a version that is not three numbers, on a `status` that disagrees with its version, and on a `depends` floor its dependency's version does not meet. Moving a component to another stage is an edit to its manifest and to its line in that test, on the owner's instruction.

Two more rules govern how a version is used:

- **Publish auto-bumps the patch when content changed without a bump.** At publish time, each component's working tree is content-hashed and compared against the last release's snapshot. If the files changed but the version did not, the publisher patch-bumps the manifest automatically and lists it in the publish summary for you to commit. This keeps archive filenames honest even when a content change ships without a manual bump. (See [Deploy and Upgrade](deploy_and_upgrade.md) for the full decision rule.)
- **Activation is gated on `requires`** for plugins *and* themes. A component whose `requires.joinery` / `requires.php` / `requires.extensions` are not satisfied is refused activation with the specific failure reported. The gate runs only on activation, so an already-active component that newly fails requirements keeps running.

**Dependency version constraints** (`depends`) are evaluated against the dependency's **live manifest** version, read from its `plugin.json` on disk — not a cached copy. A constraint like `"depends": {"mailbox": ">=1.0.0"}` is satisfied whenever the installed `mailbox` manifest reports a version that meets it.

**A plugin others depend on stays on.** Deactivating it is refused while an active plugin's `depends` names it, and uninstalling it is refused while any installed plugin's does. An extension holds its parent the same way: the plugin it `extends` counts as one it depends on, at any version. Both read each plugin's live `plugin.json`, so a `depends` or `extends` an upgrade adds holds from that upgrade on. `uses` holds nothing on.

#### Marking a Security Fix

A plugin or theme says which of its versions fixed a security problem, in its own manifest:

```json
"security_fixes": {
  "0.8.7": "A booking could be read without signing in"
}
```

The key is the version that holds the fix, three numbers. The value is one line, up to 200 characters, saying what was fixed.

- **The commit that fixes the problem adds the entry**, and raises the component's version to the number the entry names.
- **Entries stay.** An entry is never removed and its line is never reworded: every release after a fix carries the fix's entry. A wrong line is corrected by a new entry.
- **A mark added late names the next version.** An entry may not name a version that is already released, so a fix that shipped unmarked is marked at the version after the last release.

A site with a local fork is told which fixes the fork lacks by comparing two lists: the entries its upgrade source lists for the package, and the entries in the fork's own manifest. A fix the source lists and the fork does not is shown on the fork's row. No version is compared with another, so the comparison holds however a component has been renumbered. A fork's owner who makes the same fix by hand adds the entry to the fork's manifest, and the line is gone.

A fix that a fork in use lacks is told in two more places. In use means a plugin that is switched on, or a theme that is the active one, a system one or the look in use; the site serves nothing of the rest, whose row is where its lacking fixes are read.

- **On the site.** The line at the top of every admin page says a local fork lacks a security fix, and Needs You lists one entry a fix, for whoever may open the Plugins page. It is core's own Needs You source, `core.fork_security` (see [Tracking](tracking.md)).
- **On the site's management node.** An incident, `plane:fork_security`, names each fork and fix (see the Server Manager overview).

The site works the answer out by itself once an hour (the **Plugin health report** task), so a site with a fork in use asks its upgrade source for the package list once a day with nobody opening a page. A fork whose answer is not known raises nothing; one whose fixes were already recorded keeps them, and the count of those the record did not name, while the answer is not known, so a source that cannot be reached takes no warning away.

What ends it: make the fix in the copy and list its version under `security_fixes` in its manifest; if the copy does not need the fix, list its version all the same; or turn Updates from Joinery on to take the original again. The site's line goes at once, and the incident clears after the site's next hourly record and the management node's next status check.

`ComponentBase::security_fixes_of()` reads the entries, dropping any that is not well formed; `security_fixes_missing()` compares two lists; `security_fixes_problems()` holds the rules. `tests/unit/manifest_security_fixes_test.php` reads every manifest against the last release (the newest commit that changed `VERSION`) and fails on an entry that is malformed, on a released entry that is gone or reworded, and on a new entry that names a released version or one above the manifest's own. It is the only thing that holds these rules: the publish checks no mark.

#### Declaring Dependencies

A plugin that needs something installed on the host declares it; the platform installs it at the moments that have the privileges to do so. There are three tiers, matched to what each dependency kind needs:

**Root installs only what is approved for your plugin.** `host_apps.json`, at the `public_html/` root, lists each apt package and PHP extension a plugin may ask for, and which plugins may ask (`for`). A name not listed there for your plugin is never installed: the resolver drops it with the reason on stderr (`ApprovedDependencies`). Activation refuses a plugin whose required extension is neither loaded nor approved, since it would never arrive; an extension PHP already has loaded (`pdo`, `json`, `curl`) needs no approval. An unapproved package is a warning at activation: the platform will not install it, and the plugin's code must handle its absence, as for any package. Without a readable `host_apps.json`, no plugin name is approved. Only directories named as plugins are read, so the kept copy of a replaced plugin (`<name>.replaced.<time>`) asks for nothing. Adding an entry is adding a dependency, and needs the owner's approval for that one entry.

**1. PHP extensions — `requires.extensions`.** Declare the extension name (e.g. `"extensions": ["intl"]`), and have it approved for your plugin in `host_apps.json`. The install tooling reads every bundled plugin's approved declarations via `utils/list_dependencies.php` and apt-installs the union at the root moments: Docker image build, `install.sh` site build, and `upgrade.php` on nodes. Activation checks `extension_loaded()` and refuses with the specific missing extension when the host somehow lacks it — the same gate applies to themes via `theme.json` `requires.extensions`. Core's own extension requirements live as `ext-*` entries in root `composer.json`, not in any plugin manifest.

**Software the platform does not run is refused.** `includes/RefusedDependencies.php` names it: the ImageMagick and GraphicsMagick extensions (`imagick`, `gmagick`) and their system packages. A manifest that requires one fails activation with the reason, the resolver drops the name, and `_remove_refused_packages.sh` takes the extension's package off any machine that has it, at the same root moments the declared ones are installed. Every image the site opens goes through GD in the parser jail ([Document Text § Images](document_text.md#images)); use `ImageCutter` and the registered sizes.

**2. Composer libraries — the plugin's own `vendor/`.** A plugin that needs PHP libraries ships them in its own folder: `plugins/<name>/composer.json`, `composer.lock` and `vendor/`, built with `composer install --no-dev` in the plugin folder and committed with the plugin. The plugin's signature covers every file in its `vendor/`, so switching the plugin on installs nothing and needs neither root nor the network. The site's own `composer.json` and `vendor/` belong to core; `requires.composer` in `plugin.json` is refused. The plugin's `composer.json` must set:

```json
{
    "name": "joinery-plugin/<name>",
    "version": "<the plugin's version>",
    "require": { "vendor/package": "^1.2" },
    "config": {
        "platform-check": false,
        "autoloader-suffix": "JoineryPlugin_<name>",
        "optimize-autoloader": true
    }
}
```

`<name>` is the plugin's folder name exactly. Activation and publish refuse a plugin whose `vendor/` breaks any of these rules:
- the three keys are missing;
- a `vendor/composer/platform_check.php` exists;
- the autoloader class is not `ComposerAutoloaderInitJoineryPlugin_<name>`;
- `vendor/` does not match the plugin's `composer.lock`;
- a package it holds is also in core's `vendor/` or another active plugin's at a different build. The same build is fine; pin core's version to share a package.

Activation also refuses when a package needs a PHP version or extension the site lacks. The site loads an active plugin's library classes on first use (`ClassAutoloader`), after core's own: where two copies of a class exist, core's wins. A sandboxed plugin's `vendor/` is never loaded by the site. Nor is any plugin's by a process running as root: a command-line tool that uses a plugin's library runs as the web user. A library used only through functions (no class to trigger the load) is loaded with `ClassAutoloader::requirePluginVendor('<name>')`. Never require `vendor/autoload.php` yourself: composer would put the plugin's loader first in line, ahead of core's.

**2b. System packages — `requires.packages`.** A plain apt package the plugin needs beside PHP (a command-line tool, a library a tool links): `"packages": ["libjpeg-turbo-progs"]`, approved for the plugin in `host_apps.json`. It travels with the extensions: the same resolver emits it, and the same root moments install it — Docker image build, every container start, `install.sh site`, and `upgrade.php` on existing nodes. Core's own system packages are listed in root `composer.json` under `extra.joinery-system-packages`. Nothing checks for the package at activation; the code that runs it must handle its absence (as `ImageDecoder` does, decoding in full without `djpeg`). Anything that needs more than `apt-get install` — a daemon, files under `/etc` — is the next tier. In a site container, root holds six capabilities only ([Installation](installation.md#what-docker-mode-is)), and two dropped ones fail quietly: a package whose install sets a file capability (`setcap`, as `iputils-ping` does) is left without it, and a setgid bit on a file whose group root is not in is cleared. Such a package installs with no error and then misbehaves; prefer one that needs neither.

**3. Host services — `host_installer`.** For anything with real host-level complexity (daemons, config files, apt packages beyond PHP extensions), the plugin ships its own installer script and declares its path: `"host_installer": "provisioning/install_myplugin.sh"`. The path must stay inside the plugin directory. The script's contract:

- **Idempotent** — it runs on every container start; re-running must be safe and cheap.
- **Root** — it may `apt-get install` and edit `/etc`; it should verify root and refuse otherwise.
- **Non-interactive** — set `DEBIAN_FRONTEND=noninteractive`; never prompt.
- **Exit 0 when not-applicable** — plugin inactive for the site, feature setting off, wrong platform.
- **Exit 78 when it declines to install here** — the machine cannot host it (too little memory, a site in a container it does not serve) — with the reason as its last line of output. The runner records the run as `refused` with that line as its reason, the Plugins page shows it ("Host setup: not installed on this server: …"), a management node's `check_status` carries it, and the converge is not marked `installer-failed`. office_editor's `install_office_editor.sh` (`refuse()`) is the reference.
- **Prints no secret.** Its output is the plugin's record on the Plugins page and the request's transcript, and it reaches the host converger's journal, which a management node can read (`unit_journal`). Print a public key or a DNS record if the operator needs it; never a password, token or private key, and never run under `set -x`.
- **Leaves no background process holding inherited descriptors.** The runner lock is a kernel `flock` shared by every process that inherits the runner's descriptor. A run that reaches its end unlocks it for all of them, but one that is killed half way leaves it with whatever it started, and a daemon left behind would hold every later run off for as long as it lives. Close every descriptor above stdio before launching anything that outlives the installer; the agent keepalive in `install_agent.sh` is the reference.
- **Owned by the tree owner, and writable by nobody else.** The runner checks
  before it executes: an installer owned by another account, or carrying a group
  or other write bit, is refused with the reason on stderr, and the converger
  records `installer-refused`. These scripts run as root, so an installer the
  web user could edit would be a root shell for anyone who found one bug in the
  web stack. Ordinary permissions from `fix_permissions.sh` satisfy this; a
  refusal means something re-owned part of the tree. Where the web server could
  write the site's code itself, nothing runs at all until a person has looked
  ([A site whose code the web server could write](deploy_and_upgrade.md#a-site-whose-code-the-web-server-could-write)).
- **In a package Joinery built.** Ownership says root put the plugin there; the
  signature says we built it. Before running a plugin's installer the runner
  verifies the plugin directory against its signed `RELEASE_MANIFEST`
  (`php utils/verify_package.php <dir>`, see [What a package carries](#what-a-package-carries))
  and skips it, with the verdict in the log, on anything but `signed`. A plugin
  installed on a superadmin's acknowledgement of the unsigned warning stays
  installed and active; it simply never has a script run as root out of its
  directory. The publishing box — the one that holds `config/agent_signing_key`
  — trusts its own tree, because every plugin there is the source the archives
  are built from.

The runner `maintenance_scripts/install_tools/_plugin_installers_start.sh` executes every **active** plugin's declared installer at the root moments without systemd: the container `CMD` (every start), `install.sh` site builds, and `upgrade.php`. On a bare-metal site the host converger (below) runs them when the active set changes, and an admin can run one plugin's installer again from the Plugins page (see [Host setup](#host-setup-the-last-install-run-and-run-setup-again)); a managed node's detail page in Server Manager also runs every installer (Actions → Run Plugin Installers, a `run_plugin_installers` job). A machine with no site (a Docker host, a relay; the runner's `--machine` mode) has no plugins and runs no plugin installer, only its host set, so the action is not offered there. The runner is fail-safe — an installer failure logs a warning and never blocks container start. It holds one kernel lock for the whole of every run, taken before anything changes the host; a second runner started beside it (a cron tick, an agent job, an operator's `sudo`) waits for the lock, ten minutes at most, and then runs, and only a holder that outlives the wait makes it print who holds the lock and since when and exit 0 having done nothing; `--only=<core installer>` runs a single core installer under that lock and nothing else, and `--only-plugin=<plugin>` one active plugin's installer (see [Deploy and Upgrade](deploy_and_upgrade.md#who-owns-the-code-and-how-the-browser-upgrades)). The Mailbox plugin's `provisioning/install_email.sh` is the reference implementation.

Activation cannot run a `host_installer` itself (web requests lack root), but the host converger — a root timer every site install leaves behind, see [Deploy and Upgrade](deploy_and_upgrade.md#who-owns-the-code-and-how-the-browser-upgrades) — runs the installers within a minute of a change in the active set, so a newly activated plugin's services arrive without a shell. Still pair the installer with `contracts.provisioner` entries (below), declared `fixed_by_installer`, so the admin UI detects missing host state and offers Run setup again; on Docker nodes a container restart runs the installer automatically.

**3b. Taking it off again — `host_remover`.** A plugin whose installer puts state on the machine declares the script that takes it off beside it: `"host_remover": "provisioning/remove_myplugin.sh"`, a path inside the plugin directory. A site removal (`remove_account.sh`) runs the declared remover of **every plugin on disk, whatever its row says** — deactivation runs nothing on the host, so a deactivated plugin's state is still there — as root, before it deletes the site's folder, through the runner's `--remove-site` mode, under the removal's own lock and with the installer's four checks (path inside the plugin directory, file present, owned by the tree owner and writable by nobody else, in a package Joinery built). A plugin uninstall that leaves the site in place runs the same script through the `run_plugin_remover` root request ([Host setup](#host-setup-the-last-install-run-and-run-setup-again)). A plugin with a `host_installer` and no `host_remover` is allowed: the installer may leave nothing behind. The remover's contract is the installer's, read the other way:

- **Root, non-interactive, idempotent** — run twice, the second run finds nothing to do and exits 0.
- **Exit 0 when not applicable** — in a site container, on a machine where the plugin never installed anything, after an earlier remover already ran.
- **Removes what the installer put on the machine for this site and nothing else.** A package other software may use stays; a daemon, unit, map, role, key, helper or certificate the installer made for this site goes. A plugin that serves several sites from one machine forgets this site and takes the shared service down only when no site is left; a plugin that is one per server removes itself.
- **Reads the site's config while it still exists.** It is told the site name and the site root as arguments 1 and 2, and runs before the tree, the config and the databases go, so it may read `config/Globalvars_site.php` exactly as the installer does, and signs in to PostgreSQL as `postgres` the way the installer does (root, by peer, through `maintenance_scripts/install_tools/_pg_admin.sh`) for a role it made; the site's own tables it reads as the site, with `site_psql` ([The database role](deploy_and_upgrade.md#the-database-role)). It must not depend on the plugin's own tables, which are gone at the uninstall moment; a remover may read its own table when it is present and must say what it left when it is not.
- **Prints no secret.** Its output is the removal's transcript, which a management node shows.
- **Non-zero exit means something is left**, and the remover says what on stdout. The caller names the plugin in its verdict (`plugin removers: NAME: left something behind (exit N)`) and goes on to the next plugin; a site removal then ends `DECOMMISSION_FAILED_VERIFY` naming the plugin.

The Mailbox plugin's `provisioning/remove_email.sh` is the reference implementation.

#### A plugin never writes the code tree

The code a site runs belongs to root, and the PHP pool has read access and
nothing more — see [Deploy and Upgrade](deploy_and_upgrade.md#who-owns-the-code-and-how-the-browser-upgrades).
That applies to a plugin's own directory: it is code the pool executes, so the
pool does not write it.

What this rules out in practice:

- **A cache, a download or an upload inside the plugin directory.** Anything the
  plugin writes at run time belongs under `{site}/cache/<plugin>/`,
  `{site}/uploads/` or `{site}/storage/`. A directory the web server drops
  remote bytes into, sitting inside the directory the web server runs, is the
  shape the whole rule exists to remove. Serve such files through a view with
  `readfile()` rather than as a URL under the plugin.
- **Editing `plugin.json` from a page.** The manifest is read by the upgrade on
  every site, so it is code. Where a flag has to reach the manifest, submit a
  root request; where it only has to reach this site, put it in the database.
- **Unpacking an archive into `plugins/`.** The web side unpacks into
  `uploads/staging/` and checks it there — no path escapes, no symlinks, a
  manifest present, and the entries summing under
  `AbstractExtensionManager::MAX_UNPACKED_BYTES` so a small archive cannot fill
  the volume — and submits an `install_package` root request naming the staged
  directory. Root copies the staged directory into a temporary directory of its
  own before it reads anything in it (staging belongs to the web user, so
  checking it and then installing from it would leave a window in between),
  verifies the copy against its signed `RELEASE_MANIFEST`, and installs it only
  when the verdict is `signed` — or, for anything else, only on the
  acknowledgement described under [What a package carries](#what-a-package-carries).
  The request queue and the staging area are both web-writable, so the request
  proves nothing about who asked; the signature and the acknowledgement are what
  root trusts. The shell form, `php utils/install_extension.php plugin --staged=<dir>
  [--replace] [--acknowledged]`, is the same code for a self-hoster with a shell.
  **Download**, in each row's Actions on the Plugins and Themes pages, sends the
  installed copy as `<name>-<version>.zip`: one folder named after the package,
  holding every file a package ships and its signed listing where it has one
  (`AbstractExtensionManager::exportZip()`). The upload box takes that ZIP back,
  so a copy can be taken out, changed and put back from the browser.
  **Replace with upload…** beside it opens the upload box for that one package:
  a ZIP that holds a different package is refused there.
  An upload whose name is already installed is held in staging and the page
  shows the replace panel: both copies' version, author and file count, and
  Replace or Discard. Replace queues the request with `replace: true`; the
  installer sets the installed copy aside as `plugins/.replaced/<name>.<UTC time>`
  (`theme/.replaced/` for a theme; only the newest kept copy of a package
  remains) after the verdict and the
  acknowledgement, never before, so a refused package leaves the live
  directory as it was. The row, its trust, the plugin's tables and data all
  survive; the event log has a `package_replaced` row. Every uploaded package,
  fresh or replacing, is a [local fork](#distribution-flags).

`AbstractExtensionManager::refreshFromUpstream()` throws from a web request, so
a caller that tries finds out at the door rather than half way through an
extraction.

#### A package from another release

An older package installs, and a plugin of it works on the site. Root runs no
file of it: a plugin's host installer runs only out of the copy the site's own
release holds, since an earlier copy is signed too, with whatever was closed in
it since. The install's transcript and the replace panel say so
(`PackageInstallPage::serverPart()`).

#### A package from a newer release

An upgrade source offers the plugins and themes of its own release, so a site
that is a release behind is offered packages that may need a class or a column
it does not have. Each package of a logged release carries the release's
statement (`RELEASE_STATEMENT`), which names the version. After a package has
verified as `signed`, and before a key is recorded or a file moves, that version
is compared with the site's (`ReleaseProvenance::newerThanSite()`). A newer one
is refused:

> This plugin is from release 0.8.810 and this site runs 0.8.797. Update the site first, then install it.

- `utils/install_extension.php` prints it as `refused: <sentence>` and ends with
  exit 4 (`RootRequest::EXIT_TOO_NEW`), for an install by name and for an
  uploaded package, and the request panel shows the sentence.
  `refreshFromUpstream()` throws `PackageTooNewException`. The installed copy,
  the plugin's tables and its settings stay as they were, and an install by name
  does not go on to the files on disk.
- The site's own release and an older one go on. So does a package that names no
  version of three numbers, such as one Joinery did not publish: what it needs
  is for its `requires.joinery` to say.
- A site whose own version cannot be read refuses every package that names one.
- A container's start that meets one leaves the sentence in the container's log
  and goes on. The plugin or theme then counts as one whose files are missing,
  and comes with the next upgrade.

So a site one release behind installs and repairs nothing by name until it is
updated, also a package that did not change in between: every publish writes the
new statement into every package.

#### What a package carries

Every plugin and theme archive the publisher ships carries a signed listing of
its files: `RELEASE_MANIFEST` — one line per file, `<sha256>  <path>`, paths
relative to the site root (`public_html/plugins/<name>/...`), sorted — and
`RELEASE_MANIFEST.sig`, an Ed25519 signature over it by the release key. The
publisher writes the pair into the plugin directory at publish time
(`TreeManifestPublisher::write()`); a plugin author does nothing to get one and
cannot produce one. The listing covers every file under the plugin directory,
the plugin's own `vendor/` and `config/` included; only `.git`, `cache`, `logs`,
`uploads`, `backups`, `specs`, `.claude`, `node_modules`, `.gitignore` and the
pair itself are outside it.

On a node, root verifies a package against the keys in
`config/release_verify_keys` before it puts it in the tree
(`PackageSignature::verify()`, `includes/PackageSignature.php`): the signature
must verify against a key in the file, every file present must be listed with a
matching hash, and every listed file must be present. That is what makes a
package **signed**. The marketplace is first-party only, so a marketplace
download that does not verify is refused outright.

Everything else is **unsigned**: a package with no manifest, one signed by a
key the node does not hold, one whose bytes changed after signing, one with a
file added or removed. An uploaded unsigned package installs only after a
superadmin has read the warning the Plugins or Themes page shows for it —
installing an unsigned package is extremely dangerous; it gets everything the
site has, including all mail — and pressed **Install anyway** behind a fresh
second-factor confirmation. An account with no second factor cannot give that
answer. Root checks the acknowledgement against the second-factor marker
(`PackageAcknowledgement`) and then installs under the **unsigned
restrictions**: the plugin's table creation and migrations run as the web
server user, never root; the row records `plg_trust = 'unsigned'` (`thm_trust`
for a theme) and the page shows an **Unsigned** badge until a copy Joinery
signed is on disk again; every superadmin is emailed with the name, version, who approved it,
when and from where; the event log has an `unsigned_package_installed` row;
and root never runs a file of it, its `host_installer` included
([Deploy and Upgrade](deploy_and_upgrade.md#root-runs-a-plugins-file-only-out-of-the-releases-own-copy)).
The health panel lists every
unsigned plugin and theme present.

A plugin or theme put into the site's files by hand reaches the registry
through a sync (`AbstractExtensionManager::sync()`), which no warning page
stands in front of. A sync that can meet one — **Sync with Filesystem** on
the Plugins and Themes pages, an upgrade's sync, **Activate** on a theme not
yet registered — passes `judge_found`, and each row no install has judged is
then judged from its files (`diskVerdict()`). A directory with no
`RELEASE_MANIFEST`, or whose manifest describes another directory (a copy of
a signed theme under a new name), is recorded `plg_trust` / `thm_trust` =
`'found'` (`AbstractExtensionManager::TRUST_FOUND`). It shows the
**Unsigned** badge, is listed by the health panel and the Updates page as
found in the site's files, and has an `unsigned_package_installed` event log
row saying `found_on_disk=yes`; when the sync has just registered it and it
can run code, every superadmin is emailed. `'found'` is not `'unsigned'`:
nobody answered the warning for it, so installing it by name from disk is
refused as for any unverified package. A row marked `'found'`, `'unsigned'` or
`'unlogged'` whose files verify as signed at a sync loses the mark: a release
or a person put the signed copy back, and the plugin's entries under
[internal contracts](#the-list) are read again. A shipped package with a file changed
is a local edit, shown as Edited since install, and is not marked; nor is
anything on the publishing box, whose tree is its source. The sync inside an
install never judges: that verdict is root's to write when the install ends.

A host that refuses unsigned packages (a multi-tenant host, whose restrictions
file says `unsigned_packages=refuse`) has no **Install anyway**: an unsigned
plugin or page theme cannot be installed there at all, and only signed packages
and style themes install. Nor does the publishing box (the one site holding the
release signing key), whose own plugins are written into its tree as source.

Signed packages — from the marketplace, or the same archive uploaded as a ZIP
— install with no prompt, and their row records `plg_trust = 'signed'`.

#### Deprecation Fields

Plugins (and themes) support two optional deprecation fields:

| Field | Type | Default | Description |
|-------|------|---------|-------------|
| `deprecated` | bool | `false` | Marks the package as deprecated |
| `superseded_by` | string | `null` | Directory name of the replacement package |

```json
{
    "name": "Old Plugin",
    "version": "1.0.0",
    "receives_upgrades": true,
    "included_in_publish": true,
    "deprecated": true,
    "superseded_by": "new-plugin"
}
```

**Effect of `deprecated: true`:**
- Admin list pages show a "Deprecated" badge and sort the package to the bottom
- Activating a deprecated package shows a warning message (activation is not blocked)
- Deprecated packages are excluded from deployment archives for new installs
- Existing sites already running a deprecated package continue to receive updates normally

### App access purposes (`appAccess`)

A plugin whose feature a program outside the browser uses — a mail app, a calendar or file-sync client — declares the **purpose** an app credential may be made for:

```json
"appAccess": {
    "mail": { "label": "Mail apps", "borrowsUnlock": true }
}
```

- The name is `[a-z][a-z0-9_]{0,31}` and must be unique across active plugins; a purpose two plugins claim is refused for both.
- `label` is what the person sees on App Sessions and the lock chip.
- `borrowsUnlock` lets the credential read sealed content through a window borrowed from the person's website unlock. Leave it off unless the feature reads sealed content.
- `requiresSetting` (optional) names the plugin's on/off setting for the feature. While it is off, credentials of the purpose are refused and none can be made.
- `permission` (optional) says who may have one: a level (`8`) or a `class:verb` (`config:write`). Any member may without it. It is asked when a password is made and at every use.
- `linkPage` (optional, a site path) makes it a purpose the program links itself, approved on that page.

The plugin's actions for that purpose declare `'app_purpose' => 'mail'` at the top of their descriptor. They then admit that purpose's credentials and nothing else, and those credentials reach nothing else. Making one goes through core's `app_password_create` action (step-up), from the plugin's own page. Deactivating the plugin refuses every credential of the purpose at once; uninstalling it deletes them. Never decide anything on the credential's kind (`apk_type`): rules attach to the purpose and the credential's id, so a second kind (browser sign-in) can arrive without touching plugin code. See [API § App credentials](api.md#app-credentials). The `mail_apps` plugin is the reference implementation. A plugin that answers such a program on a route of its own signs it in with `ApiAuth::authenticateProgram()`; `joinery_ai`'s `/joinery_ai/use/` does.

### Data Models

Plugins provide data models using the SystemBase pattern. For a complete annotated reference model
covering every property — schema, REST API exposure/authorization, AI surface, deletion, and the
Multi collection class — see **`docs/example_class.php`**.

```php
// plugins/my-plugin/data/my_data_class.php
class MyData extends SystemBase {
    public static $prefix = 'mdt';                 // REQUIRED — see below
    public static $tablename = 'mdt_my_data';
    public static $pkey_column = 'mdt_id';

    public static $field_specifications = array(
        'mdt_id'          => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
        'mdt_usr_user_id' => array('type' => 'int8', 'is_nullable' => true),
        'mdt_name'        => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true),
        'mdt_description' => array('type' => 'text', 'is_nullable' => true),
        'mdt_created'     => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
    );

    // REQUIRED for every foreign-key-shaped column: what happens to these rows
    // when the referenced row is deleted. An undeclared relationship registers
    // as 'prevent' and refuses the referenced row's deletion. See
    // docs/deletion_system.md for how to choose an action.
    protected static $foreign_key_actions = array(
        'mdt_usr_user_id' => array('action' => 'set_value', 'value' => User::USER_DELETED)
    );
}
```

**Schema dialect — get this right.** Column types are SQL type strings: `int8` (with
`'serial' => true` for an auto-increment primary key), `varchar(255)`, `text`, `timestamp(6)`,
`numeric(10,2)`. Use `'is_nullable' => false` (a **schema** constraint) to make a column
`NOT NULL`; `'required' => true` is a separate **validation** key checked on save. There is no
`'length'` key and no bare `'int'` / `'varchar'` — those produce no usable column. (The same
correct dialect appears under [Table Creation](#table-creation-automatic).)

**The `$prefix` property is required.** Every column in the table is named `{$prefix}_{field}`,
and the constructor throws `SystemBaseException('This object has no prefix.')` if it is unset
(`includes/SystemBase.php:59`). It is also the key FormWriter and the REST API use to map a
field back to its model. `$tablename` and `$pkey_column` are likewise required; a Multi
collection class additionally needs `$model_class` (see [Writing a Multi (collection) class](#writing-a-multi-collection-class) below).

**REST API exposure & per-record scope.** A core model is a CRUD resource only if it opts in with
`public static $api_readable = true;` and/or `$api_writable = true;` (both default `false`); plugin
models are never exposed to CRUD — expose plugin behaviour through action endpoints instead. For an
exposed model, the row scope is **the owner, else the class's level (deny)**: a caller may touch a
row only if they own it (the `{prefix}_usr_user_id` column, or the model's `$owner_column`, matches
the acting user) or their level meets the model's level for the verb. Every model declares its data
class, `public static $access_class = 'personal';` ([Permissions](permissions.md)); the class sets
its read, write and delete levels, and the same rule runs on every write a web request makes. Set
`public static $api_public_read = true;` with `is_public_row()` and `public_list_options()` for content the site shows visitors
([API](api.md) § public models), or
override `authenticate_read($data)` / `authenticate_write($data)` for a real rule of the model's
own — copy the pattern from `data/messages_class.php`. See
[REST API → Per-record authorization](api.md#per-record-authorization).

**Deletion Behavior**: For complete documentation on defining foreign key actions, cascading deletes, soft-delete cascading patterns, and undelete strategies, see the [Deletion System Documentation](deletion_system.md).

#### Writing a Multi (collection) class

Every single-row model has a companion **Multi** class (collection) in the same file, extending
`SystemMultiBase`. It declares `$model_class` (the single-row class name). That alone is a
complete collection: the built-in query lists the model's table, filtered by any column the
model declares and by `deleted`, and refuses an option that names no column.

```php
class MultiNote extends SystemMultiBase {
	protected static $model_class = 'Note';
}
```

A collection that needs option keys of its own (a renamed key, a range, a search) writes
`getMultiResults()`, which translates caller-supplied option keys into SQL filters:

```php
class MultiMyData extends SystemMultiBase {
    public static $model_class = 'MyData';   // REQUIRED — the single-row class

    protected function getMultiResults($only_count = false, $debug = false) {
        $filters = array();

        // 1. The column equals a value — produces  mdt_usr_user_id = ?
        if (isset($this->options['user_id'])) {
            $filters['mdt_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
        }

        // 2. A condition with no value in it, written out — produces  mdt_delete_time IS NULL
        if (isset($this->options['active'])) {
            $filters['mdt_delete_time'] = $this->options['active'] ? 'IS NULL' : 'IS NOT NULL';
        }

        // 3. Any other comparison with a value — produces  mdt_name ILIKE ?
        if (isset($this->options['name_like'])) {
            $filters['mdt_name'] = SqlCondition::bind('ILIKE ?', '%' . $this->options['name_like'] . '%');
        }

        // A list fills one ? with a parameter per member — produces  mdt_status IN (?, ?, ?)
        if (isset($this->options['statuses'])) {
            $filters['mdt_status'] = SqlCondition::bind('IN (?)', (array)$this->options['statuses']);
        }

        return $this->_get_resultsv2(static::$model_class::$tablename, $filters, $this->order_by, $only_count, $debug);
    }
}
```

**A value never goes into the text of a condition.** A column name and a string condition
are put into the query as they are, so `_get_resultsv2()` accepts each only when that exact
text is a quoted string in the collection's own source file; anything joined together while
the page runs (`'> ' . $n`, `"= '$name'"`, a `quote()`d value) throws
`UnwrittenConditionException`. A condition that carries a value is a `SqlCondition`: its text
is written, one `?` per value, and the values travel as bound parameters, typed by what they
are (an integer as a number, `TRUE`/`FALSE` as a boolean, anything else as text). A column may
also be any column the model declares. `tests/unit/multi_filter_option_sql_test.php` reads
every data class for the same rule, so a filter that would be refused fails there first.
`SqlCondition::trusted()` takes SQL another part of the code composed (an access rule's
subquery); that test lists every caller.

**Yes/no options take the words a request sends.** A query string carries text, and to PHP the
text `"false"` is true. So the collection reads its own source for how each option is used: one
the code only ever tests (`$this->options['active'] ? ... : ...`, `!empty(...)`, `if (...)`,
`=== true`) is a yes/no, and `"true"`/`"1"` reach the code as `TRUE`, `"false"`/`"0"` as `FALSE`.
An option the code only checks was passed (`isset(...)`, value never read) counts as not passed
when the caller says no. An option whose value is used anywhere is left exactly as given, so a
search for the word "false" still searches. Write a yes/no option as a plain test and it works
from a URL with no further code.

Construct and use it:

```php
$rows = new MultiMyData(
    array('user_id' => $uid, 'active' => true),   // $options → filter keys above
    array('mdt_created' => 'DESC'),               // $order_by
    20, 0                                          // $limit, $offset
);
$total = $rows->count_all();   // count ignoring limit/offset
$rows->load();                 // populate
foreach ($rows as $row) { /* $row is a MyData */ }
```

The constructor signature is
`__construct($options = array(), $order_by = array(), $limit = NULL, $offset = NULL, $operation = 'AND', $write_lock = FALSE)`.
Every option narrows the result: `$operation` is always `'AND'`, and any other value is refused.
The **option keys are whatever `getMultiResults()` reads** (here `user_id`, `active`, `name_like`)
— they are deliberately *not* the raw column names. Always read a Multi class's
`getMultiResults()` to learn its accepted keys. A class that writes none accepts its model's
columns and `deleted`, and nothing else.

Beyond those keys, any column the model declares is a filter too, by its full name or without
the prefix (`mdt_status` or `status`), and `deleted` (true or false) works on every model with a
delete time. A column filter takes one value, or a list of values meaning any of them:
`new MultiMyData(array('mdt_my_data_id' => array(4, 9, 12)))` is one query for those three rows,
each value bound as the column's kind, and an empty list matches no row. An option the class
implements itself takes what its code reads, so a list there is refused unless its code takes one.

**A search over several fields** is an `any` option: a list of option => value of which at least
one must match, beside every option outside it. `new MultiUser(array('deleted' => false, 'any' =>
array('first_name_like' => $q, 'last_name_like' => $q)))` finds live users whose first or last
name matches. The terms are the collection's own options and its model's columns; `deleted` is
never one. Terms that come to no filter match no row. A collection offers `any` by building its
filters as `[column, condition]` pairs in one method and handing them to
`any_option_filters($table, $this->options['any'] ?? null, $build)`, whose result is
`_get_resultsv2()`'s last argument; `MultiUser` in `data/users_class.php` is the pattern.

**AI Auto-Discovery**: To make a plugin model queryable by joinery_ai recipes, declare the three `$ai_*` static properties (`$ai_readable`, `$ai_description`, `$ai_excluded_fields`) on the class. Default-deny: omit them and the model stays invisible to AI tools. See the [Joinery AI Plugin Documentation](/plugins/joinery_ai/docs/overview.md) for the property contract and the auto-block regex.

### Business Logic Files

Plugin logic files follow the same LogicResult pattern as core logic files. Every logic file in the codebase — core or plugin — uses one signature: `function foo_logic(array $input): LogicResult`. There is no second variant. For comprehensive documentation, see the [Logic Architecture Guide](logic_architecture.md).

```php
// plugins/my-plugin/logic/my_feature_logic.php
<?php
function my_feature_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('plugins/my-plugin/data/my_data_class.php'));

    // Business logic processing
    $data = new MyData($input['id'], TRUE);

    // Use LogicResult for consistent returns
    if (($input['action'] ?? null) === 'delete') {
        $data->soft_delete();
        return LogicResult::redirect('/plugins/my-plugin/admin/list');
    }

    return LogicResult::render(['data' => $data]);
}
?>
```

Key points for plugin logic files:
- Always use `LogicResult::render()`, `LogicResult::redirect()`, or `LogicResult::error()`
- Follow the naming convention: `[feature]_logic.php` with matching function name
- Include paths are relative to the plugin directory when using `__DIR__`
- Can be called from views, admin pages, or the router

### Exposing API Actions

A plugin logic function becomes a REST API action by adding the same `_logic_descriptor()` companion core logic files use:

```php
// plugins/my-plugin/logic/my_feature_logic.php

function my_feature_logic_descriptor(): array {
    return [
        'description'      => 'What this action does',
        'requires_session' => true,   // default: true
        'mutates'          => true,
        'input'            => [
            'device_id' => ['type' => 'int', 'required' => true],
        ],
    ];
}
```

The `input` schema drives boundary validation and appears in discovery — see [docs/api.md](api.md#making-a-logic-function-available-via-api) for the field types.

The action is addressed under the plugin's namespace — `POST /api/v1/action/my-plugin/my_feature` — and listed in `GET /api/v1/actions` as `my-plugin/my_feature`. Resolution goes directly to `plugins/{plugin}/logic/{action}_logic.php`; only active plugins resolve, and the namespace means a plugin action can never collide with a core action or another plugin's.

- `requires_session => true` actions run under session simulation as the API key's user, so `SessionControl` works exactly as it does on the web. Use `$session->is_api_context()` when a function needs to return a JSON-clean payload instead of view-shaped objects.
- **Authorization**: every descriptor declares its level in an `'auth'` block, `'auth' => ['min_user_permission' => 'content:write']` (a class and verb, or a level; `0` for an action a member runs on their own rows; [Permissions](permissions.md)); the declaration test fails one without it. The key needs the write capability by default (`apk_permission >= 2`); a read-only action says `'capability' => 'read'` in the same block. The contract is enforced by `ApiAuth::authorize()`; see [docs/api.md](api.md#declaring-endpoint-authorization).
- An optional `{action}_logic_form()` companion exposes a server-driven form definition at `GET /api/v1/form/{plugin}/{action}` — see [docs/api.md](api.md) and [docs/formwriter.md](formwriter.md#11-json-output-mode-server-driven-forms).
- Inputs arrive through the `$input` parameter (merged GET + JSON body). Do not read `$_REQUEST` — it never sees the JSON body.

### Admin Interface

Plugin admin pages are accessed via the plugin admin discovery route:
`/plugins/{plugin}/admin/{page}`

A table cell handed to `$page->disprow()` is text and is escaped by the table. A cell that is
HTML on purpose is built with `Markup::format()` (which escapes each value put into it) or marked
with `Markup::of()`; a plain string holding tags is shown as text. See
[Admin Pages](admin_pages.md#table-cells-are-text-unless-marked-as-html).

```php
// plugins/my-plugin/admin/admin_my_plugin.php
<?php
/** @joinery-admin class=config */
// Core files are already available - no need to require them
// PathHelper, Globalvars, and SessionControl are pre-loaded

// Use PathHelper for other includes
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$session = SessionControl::get_instance();

$page = new AdminPage();
$page->admin_header([
    'title' => 'My Plugin',
    'menu-id' => 'my-plugin',
    'readable_title' => 'My Plugin Management'
]);

// Admin interface content here

$page->admin_footer();
?>
```

**Two admin surfaces — which to use.** A plugin can render admin pages two ways, and both
resolve automatically:

| Surface | File | Gives you |
|---------|------|-----------|
| **AdminPage route** (recommended) | `plugins/{plugin}/admin/{page}.php` → `/plugins/{plugin}/admin/{page}` | The full admin shell: an `AdminPage` object, `admin_header()`/`admin_footer()` chrome, `$page->getFormWriter()`, sidebar highlight. Mirrors core `/adm/` + `/adm/logic/`. |
| **View auto-discovery** | `plugins/{plugin}/views/admin/{page}.php` → `/admin/{plugin}/{page}` | A plain view in the plugin's URL namespace, no AdminPage chrome. |

Use the **AdminPage route** (`plugins/{plugin}/admin/`) for real admin tooling — list tables,
edit forms, anything that should look and behave like the rest of the admin. Pair it with a
`plugins/{plugin}/admin/logic/{page}_logic.php` logic file, exactly as core admin pages pair
`/adm/` with `/adm/logic/`. Reach for `views/admin/*` only for a simple custom panel that
genuinely doesn't want the admin chrome.

#### Referencing plugin assets (CSS/JS) with cache-busting

A plugin's own assets live in `plugins/{plugin}/assets/` and are served by the built-in static
route `/plugins/{plugin}/assets/*` (the route enforces that the plugin is active and refuses to
serve `.php`). There is **no** `PluginHelper::asset()` helper — cache-busting is done inline with
`filemtime()`, the same mechanism themes use. Define a tiny closure in your view and reference
assets through it:

```php
$asset = function ($rel) {
    $path = PathHelper::getIncludePath('plugins/my-plugin/assets/' . $rel);
    return '/plugins/my-plugin/assets/' . $rel . '?v=' . (is_file($path) ? filemtime($path) : '1');
};
echo '<link rel="stylesheet" href="' . htmlspecialchars($asset('css/my-plugin.css')) . '">';
echo '<script defer src="' . htmlspecialchars($asset('js/my-plugin.js')) . '"></script>';
```

The `?v={filemtime}` query changes whenever the file changes, so browsers refetch on every edit
and otherwise cache. Always reference your assets by their namespaced `/plugins/{plugin}/assets/…`
URL — never a relative path.

An asset URL that carries `v` is kept by browsers for a year, so **the `v` value must change when
the file does**. `filemtime()` does that. Never write a fixed value such as `?v=1`: it pins the
file in every browser for a year.

The inline closure above is for assets that belong to **one page** (a page-specific reader script,
say). For a plugin's **stylesheet** — the sheet that styles its UI wherever it appears — declare it
instead (next section); don't echo a `<link>` per page.

#### Plugin Stylesheets (Declarative)

Declare a plugin's stylesheets under the `styles` key in `plugin.json` — an array of paths relative
to the plugin root. Every declared sheet loads on **every page while the plugin is active**,
emitted **after the `.jy-ui` kit and before the active theme's stylesheet**. That position is
deliberate: your rules resolve the kit's `--jy-*` design tokens, and a theme can still override
them.

The declared sheets of every active plugin are sent as **one file**,
`/assets/plugin-styles.css?v={hash}`, joined in declared order. The hash changes when any sheet
does, so an edit shows on the next page load. In the browser's developer tools a rule's source is
that one file; each sheet's part of it starts with a comment naming the sheet
(`/* plugins/my-plugin/assets/css/my-plugin.css */`). A sheet is linked on its own instead, as
`/plugins/{plugin}/assets/…?v={filemtime}`, when joining it would change what it means: one that
holds a relative `url()` (write `url(/plugins/my-plugin/assets/…)`), an `@import` or an
`@charset`.

```json
{
  "name": "My Plugin",
  "styles": ["assets/css/my-plugin.css"]
}
```

Because the sheet is global, **scope every rule** so it stays inert until your markup opts in — wrap
your UI in `.jy-ui` and prefix classes `.jy-{plugin}-*` (e.g. `.jy-ui .jy-myplugin-card { … }`), or
use a distinctive component prefix. No call site is needed; `PluginHelper::renderActivePluginStyleLinks()`
emits the `<link>` tags from the head. Changes to `styles` take effect immediately (the manifest is
read live from disk) — no activation or `update_database` step.

### Plugin Menus (Declarative)

Plugins declare menu contributions in `plugin.json` under three keys:

- `adminMenu` — items in the admin sidebar (`/admin/*`).
- `profileMenu` — items in the member section nav (the horizontal nav across the member area; on a phone it folds behind a hamburger at the left of the header) and the logged-out auth links.
- `settingsMenu` — sections in the member settings hub's left rail (`/profile/settings`).

All three keys are synced into the same `amu_admin_menus` table, distinguished by an `amu_location` column (`admin_sidebar` / `user_dropdown` / `member_settings`). The system automatically creates menu rows on activation, updates them on sync, and removes them on deactivation/uninstall. Every sync also removes any entry a plugin that is not active declares in its `plugin.json`, including a plugin on disk the site has never registered (unless core or an active plugin declares the same slug), so an inactive plugin never leaves a menu link to a page that does not load. This is the only supported way to register plugin menus — do not INSERT into `amu_admin_menus` from migrations.

A `profileMenu` entry is the single way onto the member nav, everywhere: every theme renders the seeded store (`$menu_data['user_menu']['member_nav']`, each item `{label, link, icon, slug, parent}`) via `PublicPageBase::render_member_subnav()`, and the mobile apps' navigation endpoint reads the same store. Themes style the markup but never hardcode member nav entries — adding one entry in a manifest surfaces it on all web themes and in every shipped app with no theme edits or app release. The avatar dropdown itself is identity-only (Dashboard, Settings, Sign out) and is not extensible.

**Locations:**

| Location          | Source key     | Permission floor | Visibility |
|-------------------|----------------|------------------|------------|
| `admin_sidebar`   | `adminMenu`    | ≥ 1              | always `in` (logged in) |
| `user_dropdown`   | `profileMenu`  | ≥ 0              | `in` / `out` / `both` |
| `member_settings` | `settingsMenu` | ≥ 0              | `in` |

**Slug rules (both locations):**

- **Enforced at menu sync** (`PluginManager::syncMenus()`): each item must supply a
  `slug`, `title`, and `order`; the `slug` must be a non-empty string; and the `slug` must
  **not** start with `core-` (that prefix is reserved for core menu rows seeded by
  migrations). These are the only rules the live sync checks.
- **Recommended convention** (not validated): prefix the slug with your plugin name
  (e.g. `mybooks-shelf`), keep it to `[a-z0-9-]`, ≤ 32 chars, and unique within the plugin.
  This is what keeps your slugs from colliding with core or other plugins — but it is a
  convention, not an enforced requirement. A bare slug like `shelf` will sync fine, and a
  hyphenated plugin name is the right prefix for an underscore-named plugin directory
  (e.g. `dns_filtering` → `dns-filtering-…`).

#### `adminMenu`

**Three placement patterns:**

**1. Parent group with children** -- creates a top-level menu section:

```json
{
  "adminMenu": [
    {
      "slug": "my-plugin",
      "title": "My Plugin",
      "icon": "plug",
      "order": 15,
      "items": [
        { "slug": "my-plugin-dashboard", "title": "Dashboard", "url": "/admin/my_plugin", "order": 1 },
        { "slug": "my-plugin-settings", "title": "Settings", "url": "/admin/my_plugin/settings", "order": 2 }
      ]
    }
  ]
}
```

Who sees an entry is whoever may open the page it links to: the page's `@joinery-admin` header ([Permissions](permissions.md#pages)). A section with no page of its own shows when one of its entries does. An entry carries no permission of its own.

**2. Child attachment** -- attaches to any existing menu by slug:

```json
{
  "adminMenu": [
    {
      "slug": "mailbox-reader",
      "title": "Email setup",
      "url": "/plugins/mailbox/admin/admin_mailbox_accounts",
      "parent": "emails",
      "order": 10,
      "settingActivate": "mailbox_enabled"
    }
  ]
}
```

The `parent` value is the `amu_slug` of any menu in the system -- core menus, other plugin menus, or groups from the same plugin.

**3. Standalone top-level** -- a single entry with no children or parent:

```json
{
  "adminMenu": [
    { "slug": "my-tool", "title": "My Tool", "url": "/admin/my_tool", "icon": "wrench", "order": 16 }
  ]
}
```

**Available fields:**

| Field | Required | Default | Description |
|-------|----------|---------|-------------|
| `slug` | Yes | -- | Unique identifier (`[a-z0-9-]`, max 32 chars) |
| `title` | Yes | -- | Display text (max 32 chars) |
| `order` | Yes | -- | Sort position within parent level |
| `url` | No | `""` | Target page. URLs starting with `/` are stored as-is |
| `icon` | No | null | Icon identifier |
| `settingActivate` | No | null | Setting that must be truthy for menu to display |
| `disabled` | No | false | Whether disabled by default |
| `parent` | No | null | Slug of parent menu to attach under |
| `items` | No | null | Array of child menu items |

**Important:** Menus declared in `plugin.json` are the source of truth. Manual edits via the admin menu UI will be overwritten on the next sync.

#### `profileMenu`

Profile menu items appear in the member section nav (logged-in) or as auth links (logged-out, per `visibility`). Entries may name a `parent` slug — a parented entry belongs inside its section (linked from that section's own pages) and is dropped from the top-level nav; nested `items` are not supported.

```json
{
  "profileMenu": [
    {
      "slug": "scrolldaddy-filtering",
      "title": "Filtering",
      "url": "/profile/scrolldaddy",
      "icon": "shield",
      "visibility": "in",
      "order": 75
    }
  ]
}
```

**Available fields:**

| Field | Required | Default | Description |
|-------|----------|---------|-------------|
| `slug` | Yes | -- | Unique identifier; conventionally prefixed with the hyphenated plugin name (e.g. `myplugin-settings`) to avoid collisions. Sync enforces only that it is a non-empty string and does not start with `core-` (see the Slug rules above). |
| `title` | Yes | -- | Display text (max 32 chars). |
| `url` | Yes | -- | Target page (no `.php`). Stored as-is. |
| `order` | Yes | -- | Sort position in the dropdown. Core slots: home=10, profile=50, signout=200. |
| `icon` | No | null | Icon identifier passed through to theme renderers. |
| `visibility` | No | `"in"` | One of `"in"` (logged-in), `"out"` (logged-out), `"both"`. |
| `settingActivate` | No | null | Setting that must be truthy for the row to display. |
| `disabled` | No | false | Whether disabled by default. |

`parent` names another profile-menu slug; nested `items` are not supported. A parented entry (e.g. AI Memory under AI) stays in the store — the mobile apps and the admin menu editor still see it — but the top-level member nav skips it, so its own section must link to it.

**Themes consuming the menu data** (`PublicPageBase::get_menu_data()`):

- `$menu_data['user_menu']['member_nav']` — the full seeded list `{label, link, icon, slug, parent}`; the member section nav renders the unparented, non-admin rows (`PublicPageBase::member_subnav_items()`).
- `$menu_data['user_menu']['items']` — the avatar dropdown: identity-only when logged in (Dashboard, Settings, Sign out); the seeded auth links when logged out.
- `$menu_data['user_menu']['launcher_items']` — the admin nine-dots launcher rows (`core-home`, `core-profile`, `core-admin-*`).

Filter by `slug` (e.g. `str_starts_with($item['slug'], 'core-admin-')`) — never by `label`, since admins can rename labels in the admin UI.

#### `settingsMenu`

Settings menu entries are sections on the member settings hub's left rail, rendered by `PublicPageBase::settings_layout_start()` across every settings page. Core seeds the account sections (Account, Password, Address, Phone Numbers, Contact Preferences, Notifications, Security); a plugin adds its member-owned configuration or account-scoped pages here.

```json
{
  "settingsMenu": [
    {
      "slug": "myplugin-preferences",
      "title": "My Plugin",
      "url": "/profile/myplugin/preferences",
      "icon": "cog",
      "order": 85,
      "settingActivate": "myplugin_active"
    }
  ]
}
```

Fields match `profileMenu` (minus `visibility` and `nativeScreen` — the rail is logged-in web only). Core sections occupy orders 10–70; plugin sections conventionally start at 80. The rows are editable at `/admin/admin_admin_menu?location=member_settings`.

### Plugin Settings (Declarative)

Declaring a setting in `plugin.json` is the whole job: it seeds the row, gives
the plugin its own subtab on the **Plugin Settings** tab
(`/admin/admin_settings_plugins?plugin={name}`), and defines what a save is
allowed to write.
There is no form file. On activate and on every sync, PluginManager seeds any
declared row that doesn't already exist in `stg_settings`; existing values are
never overwritten.

```json
{
  "name": "My Plugin",
  "version": "1.0.0",
  "settingsGroups": { "connection": "Connection" },
  "settings": [
    { "name": "myplugin_enabled", "default": "1", "group": "connection",
      "label": "My Plugin enabled", "type": "select",
      "options": { "1": "Yes", "0": "No" } },
    { "name": "myplugin_max_items", "default": "50", "group": "connection",
      "label": "Max items", "type": "number",
      "validation": { "number": true, "min": 1 } },
    { "name": "myplugin_api_key", "default": "", "group": "connection",
      "label": "API Key", "secret": true }
  ]
}
```

**Fields:**

| Field | Required | Default | Description |
|---|---|---|---|
| `name` | Yes | — | Setting key. Must start with the plugin's directory name (unless `legacy_core`). |
| `default` | No | `""` | String value stored in `stg_value`. Always a string — use `"0"`/`"1"` for booleans, `"42"` for numbers. JSON-native booleans/numbers are rejected at validation time. |
| `group` | No | plugin name | Which box the field renders in. Headings come from the `settingsGroups` map; a group listed in `settingsCollapsedGroups` starts folded. |
| `label` | For anything renderable | — | Field label. Without it the field renders under its raw name. |
| `type` | No | `text` | `text`, `number`, `checkbox`, `select`, `password`, `textarea`. |
| `options` / `options_from` | For `select` | — | Literal `value: label` map, or `Class::method` returning one. `options_from` needs `options_include` unless the class is core. |
| `validation` | No | — | A FormWriter rule array, verbatim. Enforced on every write path. |
| `show_when` | No | — | `{ "other_setting": "value" }` — reveals this field when that setting has that value; a list of values reveals it for any one of them. |
| `secret` | No | `false` | A credential: never emits its stored value. Stored, it is a locked field with a Reset button; left locked it is kept, and after Reset a blank save removes it. See [Settings § Credentials](settings.md#credentials). |
| `vault_gated` | No | `false` | Changing it requires an open vault unlock window. |
| `step_up` | No | `false` | A change is confirmed with the person's second factor. |
| `managed` | No | `false` | Machine-written. Never rendered. Mutually exclusive with `label`. |
| `legacy_core` | No | `false` | Opts this one setting out of the prefix rule so it keeps an unprefixed core-era name. See below. |
| `clearsPages` | No | — | Same-site paths whose static-cached pages (and everything under them) are cleared whenever its stored value changes (the settings form or `Setting::put()`) — e.g. `["/forum", "/sitemap"]` on a setting that turns public pages on or off, or `["/"]` (every cached page) on one that changes a header every page sends. The cache answers signed-out visitors before any code runs, so without it a page the setting turns off goes on being served. |

The full field-spec reference, including how a plugin admin page requests a group
and wraps it with context, is in [Settings](settings.md).

**Action fragment:** a plugin that ships `includes/settings_actions.php` gets that
fragment rendered under its form on the Plugin Settings subtab — for buttons that
belong with the settings but are not settings themselves (a connection test, a
probe). The fragment runs with the admin page in scope and typically drives an
API action via `joineryApi`; gate anything privileged on the session's permission
itself, since the page renders at permission 8 (the joinery_ai plugin's test
button is the reference example).

**Validation rules** (enforced on activate and sync):
1. Every declared `name` must start with the plugin's directory name (e.g., a plugin at `/plugins/bookings/` must declare settings named `bookings_*`) — unless the entry sets `"legacy_core": true`.
2. No declared `name` may collide with a core setting in `settings.json` at the `public_html/` root.

**`legacy_core` — carrying a core setting into a plugin.** When a feature moves from core into a plugin, its settings keep their original unprefixed names on purpose — menu `settingActivate` keys, existing `stg_settings` rows, and code all reference the old name. Mark each such entry `"legacy_core": true` to opt out of the prefix rule (the store and event_manager plugins do this for `products_active`, `events_active`, etc.). The collision and string-default rules still apply: the name must have been **removed** from core `settings.json` when it moved. New settings never use this — it exists only for extractions.

Validation failures throw. On `activate()` the plugin does not activate; on `sync()` the offending plugin is skipped with a logged error and other plugins continue.

**Seed-only policy:** Existing setting values are never overwritten. If your plugin's v2 changes a declared default, existing sites keep their old value and only new installs get the new default. If you need existing sites to pick up a new default, write an SQL migration — silent default changes across upgrades have bitten production systems badly enough that the operator needs to opt in.

**Orphan rows:** Settings dropped from the manifest in a later version are **not** automatically deleted. Use an SQL migration if you need the row gone. Orphan setting rows are otherwise harmless — nothing reads them.

**Blank defaults:** `default: ""` creates a row with an empty value. Use this for things that have no meaningful factory default but should still be present (API keys, SMTP hosts, a webhook URL). `get_setting()` returns `''` for anything unset (and logs a notice — pass the `$fail_silently` flag to suppress it), so supply a floor in code: `intval(...) ?: 100`.

**Uninstall:** On uninstall, PluginManager deletes rows matching the names in the current manifest. Settings declared in an earlier version but dropped from the current manifest are left in place.

### Declaring What a Plugin Implements

A plugin says which contracts it implements in `plugin.json` under `contracts`: one list of entries per contract. Core reads the block from the manifest and runs none of the plugin's code to do it, so what a plugin implements is the same in a web request, a scheduled task and on the command line.

```json
"contracts": {
    "seo_entity": [
        { "type": "post", "class": "Post", "multi": "MultiPost",
          "namespace": "{area:joinery_blog.blog}/post",
          "admin_edit_url": "/plugins/joinery_blog/admin/admin_post_edit?pst_post_id=",
          "og_type": "article" }
    ]
}
```

Core's contracts are declared in `contracts.json` at the `public_html/` root. Each names its fields, and each field has a kind:

| Kind | An entry's value |
|---|---|
| `text` | A non-empty string. |
| `class` | The name of a class declared in the plugin's own `includes/` or `data/`. Where the contract names an interface, the class implements it (itself or through a parent), is not abstract, and is made with no arguments. |
| `path` | A same-site address: it starts with one `/` and carries no scheme or host. |
| `method` | The name of a public static method the entry's class itself declares. The contract's owner calls it. |
| `bool` | `true` or `false`. |
| `list` | A list of non-empty strings, at least one. |
| `map` | An object whose values are strings. |
| `int` | A whole number. |
| `object` | An object with at least one key. What is inside is the contract owner's to check. |

A contract may name one field whose value a single plugin holds (`unique`), such as `type` above. A contract marked `"single": true` has one holder: one entry, in one plugin, and a second plugin listing it is refused. Core reads such a contract with `PluginContracts::sole()`, which gives null only when no active plugin lists it and throws when one does and it cannot be read, so a check that could not be asked is never taken for a check nobody makes.

| Contract | Entry fields | Described in |
|---|---|---|
| `signal_subscriber` | `name`, `class`, `method`, `signals` | [Plugin Signals & Subscribers](#plugin-signals--subscribers-declarative) |
| `direct_kind` | `kind`, `class` (a `DirectKindHandler`), optional `gate`, `recipient` | [Joinery Direct](joinery_direct.md#serving-a-kind-the-plugin-surface) |
| `file_source` | `tag`, `label`, optional `internal`, `default_view`, `owner_only` | [File Origin Tags](#file-origin-tags-declarative) |
| `provisioner` | `key`, `label`, `check`, optional `details`, `fixed_by_installer`, `fleet_report` | [Declaring host provisioners](#declaration) |
| `rollout_payload` (internal) | `key`, `class` (a `RolloutPayload`) | [Server Rollouts](server_rollouts.md#writing-a-payload) |
| `mailbox.inbound_handler` (Mailbox's, internal) | `key`, `class` (an `InboundAddressHandler`), optional `label` | [Mailbox: email handlers](../plugins/mailbox/docs/overview.md#email-handlers-and-personal-addresses) |
| `mailbox.message_action` (Mailbox's, internal) | `key`, `label`, `url`, optional `icon` | [Mailbox: buttons on a message](../plugins/mailbox/docs/overview.md#buttons-on-a-message-in-the-reader) |
| `seo_entity` | `type`, `class`, `multi`, `namespace`, `admin_edit_url`, optional `og_type` | [SEO Metadata](seo_metadata.md#what-is-enumerated) |
| `entity_photo` (internal) | `type`, `class` | [Photo System](photo_system.md) |
| `content_versions` (internal) | `type` (a kind `ContentVersion` has a number for, by name: `event` is `TYPE_EVENT`) | [Kinds of record in shared tables](#kinds-of-record-in-shared-tables) |
| `record_kinds` (internal) | `type` | [Kinds of record in shared tables](#kinds-of-record-in-shared-tables) |
| `tier_gated_content` (internal) | `label`, `class` | [Subscription Tiers](subscription_tiers.md) |
| `profile_dashboard_section` (internal) | `id`, `class`, `method` | [Adding to Core Pages](#adding-to-core-pages) |
| `email_audience` | `key`, `class` (a `RecipientGroupProvider`) | [Email System](email_system.md) |
| `signup_field` (internal) | `id`, `class`, `render`, `handle` | [Adding to Core Pages](#adding-to-core-pages) |
| `contact_preferences_section` (internal) | `id`, `class`, `render`, `save` | [Adding to Core Pages](#adding-to-core-pages) |
| `user_facts` (internal) | `key`, `class`, `method`, `audiences` (`staff`, `self`) | [What a plugin records about a user](#what-a-plugin-records-about-a-user) |
| `message_context` (internal) | `type`, `class`, `method` | `includes/MessageContextRegistry.php` |
| `header_menu_item` (internal) | `key`, `class`, `method` | `includes/PublicPageBase.php` |
| `site_link` (internal) | `role`, `key`, `class`, `method` | [Page Addresses](#page-addresses) |
| `request_word` (internal) | `word`, `class`, `method` | `includes/RequestWords.php` |
| `admin_user_panel` | `class` (an `AdminUserPanel`) | [Adding to Core Pages](#adding-to-core-pages) |
| `admin_entity_panel` | `entity_type`, `class` (an `AdminEntityPanel`) | [Adding to Core Pages](#adding-to-core-pages) |
| `access_gate` (internal) | `key`, `class` (an `AccessGateProvider`) | `includes/AccessGateRegistry.php` |
| `admin_menu_count` | `slug`, `class`, `method` | [Registering](#registering-declarative), *Counting what waits on a menu entry* |
| `content_report_handler` | `type`, `class` (a `ContentReportHandler`) | [Social Features](social_features.md) |
| `tracking_source` | `key`, `class` (a `TrackingSource`) | [Tracking](tracking.md) |
| `tracking_tracker` | `key`, `class` (a `TrackingTracker`) | [Tracking](tracking.md) |
| `space_type` (internal) | `type`, `class` | [Social Features](social_features.md) |
| `setup_quiet_page` (internal) | `path`, or `area` and `page` | [Registering](#registering-declarative), *Contributing setup wizard steps* |
| `admin_notice` (internal) | `name`, `class`, `method` | [Admin Pages](admin_pages.md) |
| `drive_opener` (internal) | `key`, `label`, `extensions`, `class`, `url`, optional `explain`, `available` | [Drive](drive.md#opening-files-with-a-plugin) |
| `drive_creator` (internal) | `key`, `label`, `action`, `class`, optional `params`, `available` | [Drive](drive.md#opening-files-with-a-plugin) |
| `tier_offers` (internal) | `class`, `offers`, optional `notice`, `live`, `paid` | [Subscription Tiers](subscription_tiers.md) |
| `email_template_vars` (internal) | `templates`, `class`, `method` | [Page Addresses](#page-addresses) |
| `setup_step` (internal) | `key`, `title`, `scope`, `order`, `copy`, `render_file`, `class`, `status`, and optional ones | [Admin Pages](admin_pages.md#setup-steps-the-setup-wizard-registry) |
| `upload_purpose` (internal) | `purpose`, `source`, `label`, `class`, `authorize`, optional `max_bytes`, `restrictions`, `on_complete` | [API](api.md), `includes/UploadPurposeRegistry.php` |
| `activation_landing` (internal) | `class`, `method` | [Account Security](account_security.md) |
| `mail_identity` (internal, one holder) | `class`, `protected_domain`, `dkim_signer` | `includes/MailIdentityGuard.php` |
| `email_direct_attempt` (internal, one holder) | `class`, `method` | `includes/EmailSender.php` |
| `direct_recipients`, `direct_contact_gate`, `direct_egress` (internal, one holder each) | `class`, `method` | [Joinery Direct](joinery_direct.md) |
| `direct_signing_identity` (internal, one holder) | `class`, `vault_owner`, `domain_owner`, `authority` | [Joinery Direct](joinery_direct.md) |
| `vault_reseal`, `vault_reseal_model`, `vault_wipe`, `vault_window_caps`, `vault_client_reseal`, `vault_client_rotation`, `vault_client_rotation_commit`, `vault_deferred_work`, `file_decrypt`, `file_decrypt_stream` (internal) | see the table there | [Sealed Vault](sealed_vault.md#registering-a-consumer) |
| `joinery_ai.usage_counter` (Joinery AI's, internal) | `name`, `class`, `method` | [Joinery AI](../plugins/joinery_ai/docs/overview.md) |
| `server_manager.incident_source` (Server Manager's, internal) | found by folder | [Server Manager](../plugins/server_manager/docs/overview.md) |
| `store.fulfillment` (Store's) | `key`, `class` (a `FulfillmentProvider`) | [Store](../plugins/store/docs/overview.md) |
| `store.checkout_requirement` (Store's) | `class` (extends `AbstractProductRequirement`) | [Product Requirements](../plugins/store/docs/product_requirements.md) |

- **A block that is wrong is refused** when the plugin is installed or activated: a contract that does not exist, a missing or mistyped field, a field the contract does not have, a class the plugin does not declare or that core also declares, a class that is abstract or does not implement the contract's interface, a method its class does not declare as public and static, a unique value core holds, and a unique value an active plugin holds. Every sync reports the same for the active plugins, on the Plugins page and in `update_database`.
- **Only an active plugin implements anything.** Entries are read in the order of the active plugins, and within a plugin in the order written (`PluginContracts::entries($contract)`, cached per request). An entry that is not usable is left out, and of two plugins holding one unique value the first keeps it.
- A contract's status (alpha, beta, stable) is the one in [The list](#the-list). A contract marked `internal` in `contracts.json` is for Joinery's own plugins: entries listed under one by a plugin Joinery did not build (installed unsigned, or found in the site's files) are not read, every sync says so, and the warning before such a plugin is installed says what stops (`PackageInstallPage::whatStops()`).

**A contract a plugin owns.** A plugin declares contracts of its own under `ownContracts` in its `plugin.json`, in the shape `contracts.json` uses, and reads their entries with `PluginContracts::entries('plugin.contract')` or `instances()`:

```json
"ownContracts": {
    "fulfillment": {
        "summary": "delivers what a customer bought",
        "status": "alpha",
        "unique": "key",
        "fields": {
            "key":   { "kind": "text",  "required": true },
            "class": { "kind": "class", "required": true, "implements": "FulfillmentProvider" }
        }
    }
}
```

Another plugin implements it under the owner's name, a dot and the contract's name:

```json
"contracts": {
    "store.fulfillment": [ { "key": "event_registration", "class": "EventRegistrationFulfillment" } ]
}
```

Such a contract has entries only while its owner is active, so the implementing plugin writes no check for whether the owner is there. Where the owner is not installed, the entries cannot be checked and are accepted; where it is installed, they are held to its declaration, switched on or off. `implements` may name a parent class of the owner's in place of an interface.

**A contract found by folder.** For a thing a plugin has many of, a declaration names a `folder` under `includes/` or `data/` and one field, a class with `implements`:

```json
"ownContracts": {
    "incident_source": {
        "summary": "watches for a condition that needs a person",
        "status": "internal",
        "folder": "includes/incident_sources",
        "fields": { "class": { "kind": "class", "required": true, "implements": "IncidentSource" } }
    }
}
```

Nothing is listed under `contracts` for it. Every class in that folder of an active plugin that is not abstract and implements the interface is an entry; `PluginContracts::instances()` makes the objects. A class there that does not implement the interface is passed over.

### What a plugin records about a user

A plugin that keeps records about users (orders, registrations, hosted sites) says so once, and every feature that shows a user's records reads it from there. The mail reader's correspondent panel and the support desk's assistant both do. The plugin lists a public static method under `contracts.user_facts`:

```json
"contracts": {
  "user_facts": [
    { "key": "store_orders", "class": "StoreUserFacts", "method": "recentOrders", "audiences": ["staff"] }
  ]
}
```

```php
public static function recentOrders(int $user_id, string $audience, array $context): ?array {
    return array(
        'title' => 'Recent orders',
        'rows'  => array(array('text' => '#41 · Paid', 'detail' => '$30.00')),   // most recent first; detail is optional
        'note'  => '',                                                           // optional: one sentence a reader needs
    );   // or null for nothing to show
}
```

- **`audiences` says who may be told**, and the method is asked for no other: `staff` is a signed-in person who may read users' personal data; `self` is the user the facts are about, or something speaking to them (the support assistant). List `self` only for what the user may hear about themselves, and `staff` only for what a person who may read personal data may see: a record of a stricter class (config, money, keys) is not a staff answer.
- **The answer is plain text**, never HTML: each reader draws it its own way and escapes it.
- **`$context`** is what the asker knows about where it is asking from; `route` is the page a user asked from.
- **A feature that shows a user's records** calls `UserFacts::about($user_id, $audience, $context)` after checking that its reader is that audience, and gets every active plugin's section: `key`, `plugin`, `title`, `rows`, `note`. A provider that throws costs its own section only.

A section drawn by the plugin itself, with its own layout and buttons, is a different contract: `admin_user_panel` on a user's admin page, `profile_dashboard_section` on the member's dashboard.

### File Origin Tags (Declarative)

Every file row carries an origin tag (`fil_source`) naming what created it, and listings (the admin Files page, Drive's "Also in your account" views, the Drive usage meter) read what each tag is called and whether to show it from `File::source_catalog()`. A plugin that stores files lists its tags in `plugin.json` under `contracts.file_source`:

```json
"contracts": {
  "file_source": [
    { "tag": "forum_attachment", "label": "Forum attachments", "internal": false, "default_view": false }
  ]
}
```

| Key | Meaning |
|---|---|
| `tag` | Required. Lowercase letters, digits and underscores, starting with a letter, at most 64 characters. Stamped on the file as `fil_source`. |
| `label` | Required. The human name listing filters and pickers show. |
| `internal` | Optional, default `false`. A file the system made for its own use; no browse surface lists it. Not a permission — `File::is_viewable()` alone decides who may read a file. |
| `default_view` | Optional, default `false`. Included when a listing opens with no filter chosen. |
| `owner_only` | Optional, default `false`. The file is as private as what it belongs to (a mail attachment, a person's old mail, a file sent in a conversation): only its owner opens or changes it by its own address, at no staff level can anyone else, and neither the admin Files page nor an AI read of files names it. The feature shows it on its own pages to whoever its own rule lets in. |

- **Keep the tag string as a constant on one of the plugin's own classes**, e.g. `BoardsUploads::FILE_SOURCE = 'boards_attachment'`, and stamp it when the file is created: `File::createFromUpload($tmp, $name, $mime, $user_id, array('fil_source' => BoardsUploads::FILE_SOURCE, ...))`. Core's `File::SOURCE_*` constants are core's own tags only.
- **Declarations are read off disk, active or not** (`FileSourceDeclarations`, cached per request), so a deactivated plugin's files keep their name and an internal tag stays unlisted while its plugin is off.
- **A tag core owns, or one an active plugin declares, is refused** when a plugin is activated or installed, along with a malformed entry; every sync reports clashes among active plugins on the Plugins page and in `update_database`. At runtime core's entry wins, and between two plugins the active one installed first keeps the tag.
- **An undeclared tag** (files left by an uninstalled plugin) reads as its raw name and stays listable, so it is noticed rather than lost.
- A test that needs a throwaway tag declares it for its own process with `FileSourceDeclarations::declareForTest($tag, $spec)` (CLI only).

### Storage Profiles (Declarative)

A plugin contributes a cloud-offload **store profile** — code that moves a table's rows' bytes to a bucket and pulls them back — by declaring a `StorageProfile` class name in `plugin.json` under an optional `storage_profiles` key. This sits next to `settings` and the menu keys as a plugin extension point. See [Cloud Storage](cloud_storage.md) for the full architecture (driver / engine + lifecycle / visibility / profile).

```json
"storage_profiles": ["MyPluginRawStore"]
```

- Each entry is **just a class name**. The class file lives at `plugins/<plugin>/includes/<ClassName>.php`, implements the `StorageProfile` interface (`includes/cloud_storage/StorageProfile.php`), and has a **no-argument constructor**.
- **Visibility comes from the profile, not the manifest.** The class's `visibility()` returns `'public'` or `'private'`; that single value decides which store the rows go to, how bytes are read back, and the privacy guarantee. The manifest never restates it.
- Declarations are read **off disk, active or not.** `StorageProfileRegistry` scans every plugin's `plugin.json` regardless of activation state, so the binding-immutability guard can always see a deactivated plugin's offloaded (`cloud`) rows — deactivation leaves the files (and so the declaration and class) in place.

**Drain before uninstall (private profiles).** Uninstalling a plugin removes its files, so its declaration and class disappear and the guard can no longer see its rows. A plugin that owns a **`private`** profile must therefore have its store **drained back to local first** (the Disable-and-Pull flow) before uninstall — otherwise its `cloud` rows become invisible to the guard and a later bucket change could strand them. Deactivation alone is safe; only uninstall requires the drain.

### Plugin Signals & Subscribers (Declarative)

Plugins integrate with the [signal bus](signals.md) through two optional `plugin.json` keys. Both are merged with core for active plugins only, cached per request.

**`signals`** — signals your plugin emits. Same shape as core `signals.json`: identity (`label`, `description`, `category`), a `payload` schema, and an optional `notify` block to make the signal produce notifications. Declaring a signal lets other plugins and core subscribers consume it; dispatch it from your plugin code with `SignalBus::dispatch()`.

```json
"signals": {
  "myplugin.thing_happened": {
    "label": "Thing happened",
    "description": "A thing happened in My Plugin.",
    "category": "My Plugin",
    "payload": { "thing_id": "Thing id", "source_user_id": "Acting user id" },
    "notify": {
      "ntf_type": "system",
      "supports_topic": true,
      "default_email": false,
      "title_template": "A thing happened (#{thing_id})",
      "body_template": "Thing {thing_id} happened.",
      "link_template": "/admin/myplugin/things"
    }
  }
}
```

To make a plugin signal notifiable, add the `notify` block inline as above — do **not** register a separate subscriber for it; the core Notify subscriber handles any signal that carries a `notify` block.

**`contracts.signal_subscriber`** — reactions to signals (yours or core's), one entry per subscriber:

```json
"contracts": {
  "signal_subscriber": [
    { "name": "myplugin_provisioner", "class": "MyProvisioner", "method": "handle_signal", "signals": ["subscription.expired"] }
  ]
}
```

The class is one of the plugin's own, found by name. The handler is a public static method `(string $signal, array $payload): void`. A subscriber's `name` is one plugin's: core's subscriber names, and a name an active plugin holds, are refused. Keep inline work cheap (a local insert) and push slow work to a scheduled task — see the [handler cost budget](signals.md#handler-cost-budget). The class loads only when one of its signals fires.

### Seed Rows (`sync.php`)

Settings, menus and scheduled tasks are declared on disk and reconciled into the database automatically. A plugin that needs the same treatment for rows of its own — curated defaults it wants present on every install — does that in a `sync.php` hook.

```php
<?php
function myplugin_sync() {
    require_once(PathHelper::getIncludePath('plugins/myplugin/includes/ThingSeeder.php'));
    return ThingSeeder::seedDeclared();   // string[] messages for the sync report
}
```

The hook is `plugins/{name}/sync.php` defining `{name}_sync()`. It runs at the end of every `PluginManager::sync()` — after tables, migrations, settings and tasks, so it can rely on all of them — and again at activation. A hook that throws is logged and skipped; the rest of the sync completes, because sync is also how an operator repairs a broken install.

**The hook must be idempotent.** It runs on every deploy and on every admin sync.

Four rules make declared rows safe to ship, all of them learned the hard way:

- **Match on a declared key, not a name.** Put a nullable, unique `{prefix}_declared_key` column on the table. Names aren't unique, so without a key a re-sync can't tell an already-seeded row from a new declaration and duplicates everything on every upgrade.
- **Create only.** A declaration creates a row when one with its key doesn't exist, and otherwise does nothing. Never overwrite — the operator's edits are the whole reason the row is theirs now.
- **Count soft-deleted rows as existing.** Otherwise a row the operator deleted on purpose comes back at the next upgrade, for ever.
- **Removing a declaration deletes nothing.** A withdrawn declaration stops arriving on new installs and leaves existing ones alone.

Anything that only makes sense on the instance that authored the row — an owner id, a foreign key into another install's data, a model or provider name — must be fixed at seed time rather than declared. If a row can't arrive inert, it shouldn't ship.

Joinery AI is the worked example: `plugins/joinery_ai/recipes.json` declares a few curated recipes and its seeder is documented in [the plugin's overview](../plugins/joinery_ai/docs/overview.md#shipped-recipes).

### Adding to Core Pages

A plugin adds to core pages through registries. Some are filled by entries in `plugin.json` under `contracts` ([Declaring What a Plugin Implements](#declaring-what-a-plugin-implements)); the rest by calls from its `serve.php` (loaded on every web request while the plugin is active). Core keeps the page, who may open it, and the form; the plugin supplies its part.

**Admin detail pages: `AdminEntityPanelRegistry`.** A panel is declared for an entity type: `user` (`/admin/admin_user`), `group` (`/admin/admin_group_members`), `event` (event_manager's event page), or any type a plugin's own page hosts. It implements `AdminEntityPanel`: `id()`, `render($entity, AdminPage $page, array $context): string`, `actions()` naming its POST actions, and `handle($action, $entity, $input): LogicResult`. The page renders every panel for its entity and hands a POST whose `action` a panel names to that panel before its own actions.

```json
"contracts": {
    "admin_entity_panel": [ { "entity_type": "group", "class": "MyGroupCampaignsPanel" } ],
    "admin_user_panel":   [ { "class": "MyUserPanel" } ]
}
```

The class is made with no arguments. `admin_user_panel` names an `AdminUserPanel` (typed for `User`), shown as a `user` panel. A panel id belongs to the first panel that claims it.

**Account creation: `SignupFieldRegistry`.** A field on the registration form (`register`) and the admin add-user form (`admin_add`), and what to do with it once the account exists. `account.signup` carries no form input, which is why this is a registry and not a signal.

Declared in `plugin.json` under `contracts.signup_field` as `{ "id": ..., "class": ..., "render": ..., "handle": ... }`, two public static methods of the class. The field shows on both forms; `$context` says which. Internal.

```php
public static function signup_render($formwriter, string $context, array $input): void { /* add inputs */ }
public static function signup_handle(User $user, array $input, string $context): void { /* act on them */ }
```

A `handle` that throws is logged; the account is kept and the other contributors still run.

**Email preferences: `ContactPreferencesRegistry`.** Sections of `/profile/contact_preferences`, the page every email footer links to. The page is for the signed-in member, or for the person a footer link names (its `user` and `hash`), and the form carries the link's user and hash so saving works signed out. A section gets `$context['via_link']`; through a link, offer only what is safe for anyone holding a forwarded email to do. With no sections the page points to notification preferences.

Declared in `plugin.json` under `contracts.contact_preferences_section` as `{ "id": ..., "class": ..., "render": ..., "save": ... }`, two public static methods of the class. Internal.

```php
public static function preferences_render($formwriter, User $user, array $context): void { /* inputs */ }
public static function preferences_save(User $user, array $input, array $context): array { return $messages; }
```

**Member dashboard: `ProfileDashboardRegistry`.** A section of `/profile` and the app dashboard, declared in `plugin.json` under `contracts.profile_dashboard_section` as `{ "id": ..., "class": ..., "method": ... }`: a public static method taking the `User` and returning a `ProfileDashboardSection` or null. Internal.

**Address proved: the `account.email_verified` signal.** Fired when a member proves their address (the activation button, a password reset, a confirmed address change) or an admin marks it verified; `method` says which. Subscribe to it to act on a proof (see [Plugin Signals & Subscribers](#plugin-signals--subscribers-declarative)).

### Page Components

A plugin can ship blocks for the page builder: put `{type}.json` and `{type}.php` in the plugin's `views/components/`, and the logic file a definition's `logic_function` names in `logic/components/`. Sync picks them up beside core's, and each requires its plugin, so a placed block disappears while the plugin is off. See [Component System](component_system.md#5-creating-templates).

### Content Packs

A plugin that ships default content in models that open themselves to packs (products and their versions, declared settings; see [Content Packs](content_packs.md#what-a-pack-may-write)) puts it in a content pack instead of code: one folder per pack under `content_packs/`, holding `pack.json` and the text files it names, in the format a pack uploaded on the Content Packs page uses.

Each pack lands **once per install**. Right after the plugin's activation commits, and at every sync, each of its packs not applied since the plugin was last installed is applied with its plan's defaults: rows are created, fields still holding a pack's value are kept current, and a field edited on the site is left alone. A pack added in a later version of the plugin lands at the next sync. Reinstalling the plugin applies its packs again, under the same rule. A pack that fails is recorded on the Content Packs page and logged, never undoes the activation, and is tried again at the next sync. The writes are the platform's, so whoever activated the plugin needs no permission beyond activating it.

A plugin's menus are never pack content: they stay declared in `plugin.json` ([Plugin Menus](#plugin-menus-declarative)).

Packs run once the plugin is active because only then do its own classes load, so a pack may write the plugin's own models once they declare `$content_pack_keys`. Name the plugin in the pack's `requires.plugins`. `PluginContentPacks` (`includes/PluginContentPacks.php`) does the work.

### Plugin Lifecycle

**PluginManager is the single entry point for all lifecycle operations.** Plugin models (`Plugin`, `PluginHelper`) are pure CRUD — never call lifecycle methods directly on them.

Four states on the row: `active`, `inactive`, `error`, and `uninstalled` — the record an uninstall leaves (data gone, files removed by root, one action: Install). A plugin on disk with no row is *not installed*.

```
Discovery → Install → Activate ↔ Deactivate → Uninstall
              ↑                                    │
              └────────────── Install ─────────────┘
```

A plugin whose `plugin.json` says `"is_system": true` cannot be uninstalled: it is the mark that means this site cannot run without it, and the upgrade fetches it for the same reason.

**Install** (`PluginManager::install($name)`)
1. Fetches a fresh archive from the upgrade endpoint and extracts over `plugins/{name}/`, so plugins with `included_in_publish: true` on the upgrade server get current code on every install; plugins not in the publisher's catalog 404 silently and install proceeds with on-disk files.
2. Validates plugin structure and dependencies
3. Creates/updates database tables from data class `$field_specifications` (via `DatabaseUpdater::runPluginTablesOnly()`), and sets their sequences above every number an earlier install gave ([Record numbers](#record-numbers-across-installs))
4. Runs pending `.sql` migration files in `plugins/{name}/migrations/`, then does the same for the sequences of tables they made
5. Records the plugin in `plg_plugins` with status `inactive`

**Activate** (`PluginManager::activate($name)`)
1. Re-validates dependencies
2. Runs `DatabaseUpdater::runPluginTablesOnly()` — picks up any `$field_specifications` changes since install
3. Runs `activate.php` hook (calls `{plugin_name}_activate()` if defined)
4. Registers deletion rules via PluginHelper
5. Creates rows for tasks declaring `activate_on_install`, then runs the `sync.php` hook
6. Resumes the plugin's scheduled tasks that its deactivation suspended; one an admin had switched off stays off
7. Sets `plg_active = 1`
8. After the activation commits: applies the plugin's [content packs](#content-packs) not applied since its install

**Developer workflow for schema changes** — Modify `$field_specifications` on an already-installed plugin, then run **Sync with Filesystem** from the Options menu of the admin Plugins page (`/admin/admin_plugins`). Sync applies the full column reconciliation: new tables, new columns, type/length and nullability modifications (widening a `varchar`, adding `NOT NULL`) on existing columns, unique constraints, and indexes. Column *removal* is the one schema change sync never performs — dropping a column absent from the spec stays a deliberate migration-or-manual act. Schema changes are also applied automatically during deploys (`upgrade.php`) and when running `update_database` from admin utilities.

**Schema changes on inactive plugins are deferred.** Sync and `update_database` only touch tables for active plugins. If you modify `$field_specifications` on a plugin that is installed but not active, the schema change will not be applied until the plugin is next activated (`PluginManager::activate()` calls `runPluginTablesOnly()` as its first step).

**Sync** (`PluginManager::sync()`)
1. Scans filesystem — discovers new plugins, updates metadata from manifests, detects missing directories
2. Updates database tables for **all active plugins** via `DatabaseUpdater::runPluginTablesOnly()` — creates missing tables, adds missing columns
3. Applies column modifications on existing columns (type/length widening, nullability) via `DatabaseUpdater::processAdvancedColumnOperations()`, then unique constraints and indexes
4. Runs pending migrations for all active plugins
5. Re-registers deletion rules for all active plugins via `PluginHelper::registerAllActiveDeletionRules()`
6. Seeds declared settings, activates declared tasks, then runs each active plugin's `sync.php` hook
7. Applies each active plugin's [content packs](#content-packs) not applied since its install

Sync is the recommended way to apply schema changes after code deploys. It is also available as an admin UI action on the Plugins page and the Themes page.

**Deactivate** (`PluginManager::deactivate($name)`)
1. Runs `deactivate.php` hook (`{plugin_name}_deactivate($by_check)`; `$by_check` is true when the system does it and will put it back: the compatibility check, or sync for a plugin whose files are missing, or one that requires it)
2. Removes deletion rules for this plugin
3. Suspends active scheduled tasks (`sct_is_active = false`) and notes which on the plugin's row (`plg_metadata._suspended_tasks`): those resume on reactivation
4. Sets `plg_active = 0`

**Uninstall** (`PluginManager::uninstall($name, $requested_by = null)`) — **destructive, cannot be undone.** Refused for an active plugin, for one other installed plugins depend on, and for one marked `is_system` (on its row or in its manifest).

Before anything goes it asks whose the settings, tables and credential purposes named in the plugin's files are (`PluginInstallIdentity::notItsOwn()`): a renamed copy of a plugin names the original's. What core holds, what another plugin's [ledger](#install-ids-and-the-install-ledger) names, whatever state that plugin is in, and what another installed plugin's files name stays, and the Plugins page says what stayed and whose it is. A plugin that was never installed or switched on (`Plugin::was_installed()`: its install was refused, or a sync only found its folder) made nothing, so steps 1, 3, 6, 6b and 7 take nothing for it. When it cannot be told whose they are, the uninstall is refused and nothing is removed.

Then it notes the last number each of the plugin's sequences gave ([Record numbers](#record-numbers-across-installs)); when that cannot be written, nothing is removed.

0. Deletes every app credential of the purposes its `appAccess` declares, live and revoked alike, so reinstalling the plugin brings none of them back. A purpose an active plugin declares is left alone. Puts a homepage setting (`alternate_homepage`, `alternate_loggedin_homepage`) that names one of its pages back to its default, and deletes its [area words](#areas-and-words).
1. Deletes declared settings (from current `plugin.json`). A setting an earlier version declared goes in step 7b.
2. Deletes declared admin menus
3. Removes deletion rules
4. Deletes scheduled task records
5. Deletes version, dependency, and migration records
6. Runs `uninstall.php` hook if present. Tables are still available here for external teardown (e.g., revoking cached external state).
6b. Clears what the plugin's records left in core's shared tables ([Kinds of record in shared tables](#kinds-of-record-in-shared-tables)). A row that cannot be deleted stays, its table is named in `plg_install_error`, and the uninstall goes on.
7. Drops plugin tables and orphan sequences
7b. Removes everything else the install's [ledger](#install-ids-and-the-install-ledger) names: settings an earlier version declared, app credentials of a purpose it no longer declares, tables a migration made, records under its name, and its model classes and actions in hand-made API key scopes. What could not be removed stays in the ledger and is named in `plg_install_error`; the next install of the plugin removes it first.
8. Marks the `plg_plugins` row `uninstalled` (`plg_uninstalled_time` set, `plg_active` cleared). The row stays as the record, with its install id.
9. Queues a `remove_plugin` root request (`RootRequest`), naming the plugin and its install id, and records its id on the row (`plg_metadata._remove_request_id`). The tree belongs to root, so the files are root's to remove: the host timer carries the request out on its next tick, minutes not releases; a directory already gone by then is done, not refused. Returns the request id ('' when the directory was already gone).

Root does not trust the request (the queue is web-writable). Before deleting, `PluginRemoval::refusal()` checks that the name is a plugin name, that `plugins/<name>` is a real directory directly under `plugins/`, that the manifest does not say `is_system`, that the row reads `uninstalled` and not active, and that the row still holds the install id the request names (a later install of the name is never removed by an earlier one's request); any check failing leaves the directory and records why in the request's transcript. `PluginRemoval::remove()` never follows a symlink inside the plugin.

**Hook failure is fatal.** If step 6 throws or returns false, steps 6b to 9 do NOT run — tables, shared rows and the row remain intact. Steps 0–5 are idempotent, so the operator fixes the hook and re-runs uninstall. Use this to guard external work: if you can't revoke an API key, don't let the plugin's local state be destroyed.

**A plugin whose folder is missing keeps its records.** A folder can be gone because the upgrade source did not answer when a container started, or offered [a newer release](#a-package-from-a-newer-release) than the site runs, or because a restore keeps [a changed copy from the backup](backups.md#plugins-and-themes-of-your-own) for its owner to answer about, so sync never deletes a plugin's records for it (`PluginManager::pluginsWithFilesGone()`):

- One that is on is switched off, for its code cannot run, and its row is marked (`plg_metadata._files_missing_since`, read by `Plugin::files_missing_since()`). The first sync that finds its files back switches it on again, after any plugin it requires; one that cannot be switched on is tried by every later sync, and the reason is a sync warning.
- One that is on and requires it goes off first, with the same mark and the plugin it waits for (`Plugin::files_missing_of()`), and comes back with it.
- One that a person switched off stays off, and its records stay.
- A row sync made for a folder it found, and nobody ever installed, holds nothing and is uninstalled.

The files come back by a container's start (`_reconcile_upgradable_assets.sh`, which runs `update_database` once more when it fetched something), by the next upgrade, which downloads every plugin the site has, takes upgrades for and has no folder of, or by hand; installing the plugin by name or from a package switches it on again at once. The Plugins page says which plugins are missing their files. **Uninstall** there is what deletes the records; with no `plugin.json` to read, the settings and menus come from the manifest the row stored.

#### Kinds of record in shared tables

Core keeps photos, saved versions, search texts, attachments, reactions and content reports in tables of its own, each row naming its record by kind and number (`event`, 12). A plugin declares the kinds it writes under, and uninstall deletes the rows of those kinds (`PluginSharedRows::clear()`):

| Table | The contract that names the kind |
|---|---|
| `eph_entity_photos` | `entity_photo`. The row goes; the photo's file stays in Files |
| `spm_seo_page_metadata` | `seo_entity` |
| `cvn_content_versions` | `content_versions` |
| `eat_entity_attachments` | `record_kinds`. The row goes with its file |
| `rct_reactions` | `reaction_entity_type`, `record_kinds` |
| `rpt_content_reports` | `content_report_handler`, `record_kinds` |

```json
"contracts": {
    "content_versions": [ { "type": "event" }, { "type": "location" } ],
    "record_kinds": [ { "type": "event_session" } ]
}
```

- **Declare every kind the plugin writes under.** `record_kinds` is for one no other contract names: attachments, reactions, and the kinds written to the tables left in place (below). A kind nobody declares is never guessed: its rows stay. `tests/unit/plugin_shared_kinds_test.php` fails on a plugin class that saves versions, attachments or reactions under a kind its manifest does not declare.
- **One owner per kind.** A kind of core's (`PluginSharedRows::CORE_KINDS`), and one that another installed plugin declares, on or off, is not cleared.
- **Left in place:** visits (`sev_session_analytics`, `vse_visitor_events`), who changed what (`cht_change_tracking`), mail (`equ_queued_emails`), files (`fil_files`) and group members (`grm_group_members`). They are the site's history, not the plugin's content.

#### Record numbers across installs

A record number is never given twice, so a row left in a shared table never becomes a new record's. Uninstall notes the highest number of each of the plugin's sequences on the plugin's row (`plg_last_ids`, JSON, by sequence name): the higher of the sequence's last number and the highest in the table. The next install sets its sequences above the note before any migration runs, and clears it. A note is only raised, never lowered, and an install that fails keeps it. With no note for a sequence, install starts it above the highest number any shared table holds for the plugin's kinds; the mail queue names a record by its table, so the plugin's table names count as kinds there (`PluginSharedRows::highestNumber()`).

A plugin therefore cannot expect its first record to be number 1. A migration that needs the row it made reads its number back.

#### Install ids and the install ledger

A plugin's `plg_plugins` row outlives its uninstall and is taken back by the next install of that name, so neither the name nor the row id tells one install from the next. Each install has an **install id** (`plg_plugins.plg_install_id`, `PluginInstallIdentity`): made when install finds no row or an uninstalled one, kept through upgrades, activation and deactivation, never reused. Anything that belongs to one install and outlives its uninstall on purpose is keyed by the install id, never by the plugin's name, so a later plugin of the same name does not reach it.

What a plugin makes that is a name by nature (a setting, a table, a credential purpose, a menu slug) goes in the install's **ledger** (`pil_plugin_install_ledger`), one row per thing, under the install id. Install, activation and sync record what the plugin holds after each step, and a migration's new tables and sequences are recorded as it makes them. Kinds: settings, app credential purposes, tables, sequences, model classes and actions (for API key scopes), menu slugs, scheduled tasks, version, dependency and migration records, deletion rules, signal receivers, and a sandboxed plugin's install row.

- **Uninstall finishes the ledger** (step 7b): each thing is removed and its row struck only once it is confirmed gone, so a version that stopped declaring a setting still has it removed.
- **A failed step is finished by the next install.** Rows left after an uninstall are what it could not remove. Install of the same name finishes every earlier install's ledger before it makes its own id, and refuses, naming what is left, when that fails. A surviving migration record is removed before the new install runs, so it never skips its own migrations.
- **One owner per thing.** A thing another install's ledger holds is refused at install, activation and sync, naming the plugin that holds it. `PluginInstallIdentity::holderOf()` answers whose a thing is.
- **Hand-made scoped API keys** lose the entries naming a gone plugin's model classes (`Class:verb`) and actions (`plugin/action`); a key whose scope named nothing else is switched off rather than left unscoped. Each change is logged.

A package is refused, when it is staged and by root before it moves, while the earlier plugin of its name still waits for root to remove its files (`PluginInstallIdentity::installRefusal()`).

**After uninstall,** the Plugins page shows the row as **Uninstalled {date}**: "data removed; files being removed by the host" with the request's state while the directory exists, then "data and files removed" with one action, **Install** — the same `install_plugin` root request that fetches from the upgrade source, verifies and installs. For a plugin the source no longer publishes, Install is absent and the row says so. The row remembers that the removal finished (`plg_metadata._removal_finished`, noted by each sync and by the Plugins page as it loads), so files put back later are offered **Install**, never **Run removal again**, whether or not root still keeps the request's outcome. Install clears the stamp and the request record. Every list that means "installed plugins" leaves an `uninstalled` row out: `sync()` refreshes its metadata while the directory exists and never changes its status or adds a second row; the stale marker skips it; `getDependents()` ignores it; the management API's version list and the marketplace's local names omit it; activation refuses it.

**Important:** The core `update_database.php` script excludes plugins from its main pipeline (`include_plugins => false`) because plugin tables have independent lifecycles. However, `update_database` runs a plugin/theme sync as its final step, so plugin schema changes are still applied when you run it.

### Table Creation (Automatic)

Plugin tables are created automatically from data class `$field_specifications` — you do NOT write CREATE TABLE statements. Simply define your data model classes in `plugins/{name}/data/` and tables will be created when the plugin is installed.

```php
// plugins/my-plugin/data/my_data_class.php
class MyData extends SystemBase {
    public static $prefix = 'mdt';
    public static $tablename = 'mdt_my_data';
    public static $pkey_column = 'mdt_my_data_id';

    public static $field_specifications = array(
        'mdt_my_data_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
        'mdt_name' => array('type'=>'varchar(255)', 'required'=>true),
        'mdt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
        'mdt_delete_time' => array('type'=>'timestamp(6)'),
    );
}
```

**Indexes** are declared the same way as for core tables and applied on install and on **Sync with Filesystem** — inline with `'index' => true` / `'index_with' => array(...)` for plain btree, or a table-level `$index_specifications` array for partial, expression, method-override, and scoped-unique indexes. See [Index Management](deploy_and_upgrade.md#index-management) for the full surface.

**Choosing a prefix:** Your plugin's table prefix (e.g. `abc` in `abc_items`) must be unique across all plugins installed on a site. Use a short abbreviation of your plugin name — at least 3 characters. The system will block installation if your class names or table names collide with an installed plugin, and will warn if your prefix matches even when table names don't.

### What a plugin may make in the database

A backup holds data, and a restore puts back data and nothing else. That keeps a backup file from carrying code into the server, and it sets what a plugin may make:

| A plugin may make | A plugin may never make |
|---|---|
| Tables, from its data classes | Functions, procedures and aggregates |
| Sequences (a `serial` key makes its own) | Triggers and rules |
| Indexes, plain, unique, partial or on an expression | Views and materialized views |
| Constraints: primary, unique, foreign key, check, not null | PostgreSQL extensions (`pg_trgm`, `citext`, `postgis` and the rest) |
| Defaults, identity columns and generated columns that use PostgreSQL's own functions | Its own types, enums, domains, operators and collations |
| Comments on any of these | Schemas beside `public`, and partitioned or foreign tables |
| `GRANT` on a table, column or sequence to an existing role | Row-level security policies, default privileges, event triggers, publications, extended statistics |
| | Large objects (`lo_create`); a file belongs in the upload store |

**Why it matters:** one object from the right-hand column makes every backup of the site one that a restore refuses. So it is caught long before that:

- Install and activation stop when the plugin's migrations make one, naming it, and undo what they did.
- Every plugin sync and database update names each one the site holds, whoever made it.
- A backup's scheduled check fails, naming the statement.

**What to do in PHP instead:**

| You want | Do this |
|---|---|
| A trigger that keeps a column up to date | Set it in the model's `prepare()` or `save()` |
| A view | A method on the collection class, or a query in the logic file |
| A materialized view | A table a [scheduled task](scheduled_tasks.md) fills |
| An enum or a domain | A `varchar` column, with its values checked in the model |
| Fuzzy text search from an extension | PostgreSQL's built-in full-text search: a `tsvector` column with a `gin` index |
| A rule a trigger would enforce across tables | A transaction around both writes, or a foreign key |

### Migration System

For default plugin settings, use the `settings` key in `plugin.json` (see [Plugin Settings](#plugin-settings-declarative) above). Migrations are for **initial data seeds only** — dropdown options, category rows, reference data — that doesn't fit the settings model. Schema is handled automatically from `$field_specifications` (see [Table Creation](#table-creation-automatic) above), and admin menus are declared in `plugin.json` (see [Plugin Menus](#plugin-menus-declarative) above) — none of those belong in a migration.

Migrations are `.sql` files placed in `plugins/{name}/migrations/`:

```sql
-- plugins/my-plugin/migrations/001_seed_categories.sql
INSERT INTO mpc_my_plugin_categories (mpc_name)
SELECT 'Default Category'
WHERE NOT EXISTS (SELECT 1 FROM mpc_my_plugin_categories WHERE mpc_name = 'Default Category');
```

Rules:
- Name files with a numeric prefix for ordering (e.g. `001_seed_categories.sql`, `002_seed_defaults.sql`).
- Files run in filename order during plugin installation.
- Execution is tracked in `plm_plugin_migrations`; each file runs exactly once per site.
- Never create a function, a trigger, a view, an extension or a type: see [What a plugin may make in the database](#what-a-plugin-may-make-in-the-database).
- Write idempotent SQL (`WHERE NOT EXISTS`, `ON CONFLICT DO NOTHING`) so a file that partially applied can be safely re-run after the tracking row is cleared.

A PHP migration (`migrations/migrations.php`, an array of `id` / `version` / `up` entries) may use the plugin's own classes. On a first install the migrations run before the plugin is activated, when its classes would not otherwise resolve, so `PluginManager` lets them resolve for the length of the run (`ClassAutoloader::allowPlugin()`).

### Plugin Settings on Your Own Admin Page

A plugin's settings appear on the **Plugin Settings** tab automatically. When a
plugin also wants them on one of its own admin pages — next to a connection test,
a topology diagram, or state the settings page cannot show — ask the shared
renderer for a group:

```php
require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));

$form = $page->getFormWriter('settings_form', array('action' => $base));
$form->begin_form();

$page->begin_box(array('title' => 'Connection'));
echo '<p>' . htmlspecialchars($connection_state) . '</p>';
SettingsFieldRenderer::renderGroup($form, 'connection', array('source' => 'myplugin'));
$page->end_box();

$form->submitbutton('save_settings', 'Save settings');
echo $form->end_form();
```

That is the **same field** as the one on the Plugin Settings tab, not a second
one — same label, same rules, same credential handling. Two pages cannot drift.

Save through the shared writer:

```php
require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
$write = SettingsWriter::write($input, array(
    'page'   => 'admin_myplugin_settings',
    'source' => 'myplugin',
));
SettingsWriter::reportTo($write, '~/plugins/myplugin/admin/~');
```

**Rules:**
- **A page never draws a settings field of its own.** Declare it and render the
  group. A hand-drawn field is a field with no rules and no write scope, and
  FormWriter refuses it — on a box with `debug` on, the page throws and names the
  setting, its group, and the manifest file to edit.
- A page decides *whether* to render a group, may disable fields within it, and
  may print any amount of state around it. That is reasoning about the
  deployment, which is the page's job.
- To split one declared group across two boxes, pass `only` with the names each
  box shows. `only` and `skip` narrow a set the manifest decided; neither adds a
  field. The full option list is in **[settings.md](settings.md)**.
- Value-driven visibility ("show the secret when the feature is on") belongs in
  `show_when` on the declaration, so it works identically wherever the group is
  shown. Never hand-roll a JS toggle.
- **Output fields only** inside the page's form. `SettingsFieldRenderer` never
  opens a form, closes one, or adds a submit button — the page owns all three.

### Uninstall Script

`uninstall.php` is **optional**. Most plugins don't need one — the system automatically drops tables, clears what the plugin's records left in core's shared tables, deletes declared settings and menus and the app credentials of its declared purposes, removes scheduled task / version / dependency / migration records, and marks the `plg_plugins` row uninstalled (the row stays as the record). The files are root's to remove: the uninstall queues one root request, `run_plugin_remover` when the manifest declares a `host_remover` (the remover runs first, then the directory goes) and `remove_plugin` otherwise (see [Host setup](#host-setup-the-last-install-run-and-run-setup-again)).

Create `uninstall.php` only when you need external cleanup the system can't do:
- Revoking an API key or token with a third-party service
- Removing uploaded files or cached assets outside the database
- Writing a final archival record to a log table before teardown
- Notifying a paired service (resolver, remote node) to drop cached state

**Contract:**
- Function name: `{plugin_name}_uninstall()` — must match the plugin directory name.
- Runs **after** settings/menus/scaffolding are deleted but **before** plugin tables are dropped, so you can still query your own tables.
- Return `true` on success. Return `false` or throw to signal failure.
- **Failure is fatal**: tables and the `plg_plugins` row are preserved, leaving the plugin in a recoverable state. Fix the hook and re-run uninstall — the scaffolding cleanup steps are idempotent.

```php
// plugins/my-plugin/uninstall.php
function my_plugin_uninstall() {
    try {
        // Example: revoke an API key with an external service.
        // Tables are still available here if you need to read credentials
        // or enumerate records that reference external resources.
        $api_key = Globalvars::get_instance()->get_setting('my_plugin_api_key');
        if ($api_key) {
            external_api_revoke_key($api_key);
        }
        return true;
    } catch (Exception $e) {
        error_log("My Plugin uninstall failed: " . $e->getMessage());
        return false; // preserves tables + row so operator can fix and retry
    }
}
```

**Do not** include `DROP TABLE`, `DELETE FROM stg_settings`, or `DELETE FROM amu_admin_menus` in the hook — those are the system's job now. A hook that duplicates them isn't harmful (drops are `IF EXISTS`, deletes match exact keys the system already cleared), but the extra code rots.

## Building a Vault Consumer

Your plugin can hold content that only its owner can read — encrypted at rest,
opened after they prove presence with a passkey. Being a vault consumer is for
Joinery's own plugins: every vault contract is internal, and core reads none
of them from a plugin Joinery did not build. The platform's
[Sealed Vault](sealed_vault.md) provides the identity, the unlocker, the unlock
window and the key rotation; you provide the content.

There are two ways to do it, and the choice is about **who can read the
content**, not about how much work it is.

### Which one you want

**Seal it at rest (server custody).** The server can open this content while the
member is present. Previews, search, notifications, exports and AI features keep
working. A stolen database, a stolen backup, or a snapshot taken while nobody is
signed in yields ciphertext.

**Encrypt it to the edge (client custody).** The keys are unwrapped only in the
browser. The server never holds one and can never read the content — and neither
can any server-side feature of yours, ever. No search, no thumbnails, no
server-side rendering, no AI. Everything happens in the member's browser or not
at all.

Server custody is the right default. Reach for client custody when the content
is sensitive enough that "the server could read this while you are signed in" is
not acceptable — passwords, or a member's most private files.

Both paths owe the member the same honesty at opt-in: **lose every unlocker and
the content is gone.** There is no support-desk recovery, no operator override,
no reset link. Say so where they turn it on.

One thing the platform does not offer: content that is isolated from the other
server-custody consumers *and* readable by the server. One unlock opens every
server-custody consumer at once — that is the whole point of a single tap, and
its accepted cost. If your content must not be readable whenever mail is,
client custody is the answer.

### Path 1 — seal it at rest

Three declarations and no registration code. There is no crypto in your plugin.

**1. Declare yourself a consumer** in `plugin.json`. `vaultConsumer` says what
you owe the vault, and `contracts.vault_reseal_model` names each sealed model:

```json
"vaultConsumer": {
  "order": 50,
  "reseals": true
},
"contracts": {
  "vault_reseal_model": [ { "class": "AcmeNote" } ]
}
```

`reseals: true` says you store sealed content. It is not paperwork — it is what
makes a key rotation refuse rather than quietly destroy your content if the
entry ever goes missing. The flag and the entry must agree: a plugin with one
and not the other is refused when it is switched on. The vault contracts are
for Joinery's own plugins ([Sealed Vault § Registering a consumer](sealed_vault.md#registering-a-consumer)).

**2. Declare which columns hold content**, plus the four convention columns, on
your model:

```php
class AcmeNote extends SystemBase {
    public static $prefix = 'acn';
    public static $tablename = 'acn_acme_notes';
    public static $pkey_column = 'acme_note_id';

    public static $sealed_fields = array('acn_title', 'acn_body');

    public static $field_specifications = array(
        'acn_acme_note_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
        'acn_usr_user_id'  => array('type'=>'int8', 'is_nullable'=>false),
        'acn_title'        => array('type'=>'text'),
        'acn_body'         => array('type'=>'text'),

        // The four sealing columns, by convention.
        'acn_content_sealed'       => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
        'acn_sealed_key'           => array('type'=>'text'),
        'acn_sealed_owner_user_id' => array('type'=>'int8'),
        'acn_key_generation'       => array('type'=>'int4'),
    );
}
```

**3. Nothing to run.** The `vault_reseal_model` entry above is the re-seal: a
key rotation re-seals every row of the model. Material you seal outside model
columns takes a method of your own, listed under `contracts.vault_reseal`.

That is the whole integration. Reading and writing are ordinary:

```php
$note = new AcmeNote(NULL);
$note->set('acn_usr_user_id', $user_id);
$note->set('acn_title', $title);
$note->set('acn_body',  $body);
$note->save();                       // sealed

$note = new AcmeNote($id, TRUE);
echo $note->get('acn_body');         // plaintext, in-window
```

**The one runtime behavior to learn:** a read or a sealed-column update against
a closed vault raises `VaultLockedException`. That is a **one-tap unlock
prompt**, never an error. Catch it and show the member the unlock control; do
not log it as a failure and do not show them a stack trace. Creating a new row
works with the vault locked — sealing needs only the public key — so an ingest
path never has to store content in the clear because "the window might close".

**Sealing is per row.** By default a row seals when its owner has a vault, and a
member with no vault has their content stored in the clear. If your plugin
decides per row — a per-item setting, a per-domain level — override one method:

```php
protected static function shouldSeal(array $row): bool {
    return $row['acn_visibility'] === 'private';
}
```

**If you keep a plaintext cache** — a search index, a working copy on disk —
declare `"caches": true` and list a `contracts.vault_wipe` method that clears it when
the window closes. Otherwise the lock chip tells the member their content is
locked while your copy of it sits there.

**If you have an opinion about how long the window lasts**, list a provider
under `contracts.vault_window_caps`. Every server-custody consumer shares one
window and the strictest opinion wins.

See [Sealed Vault § The consumer contract](sealed_vault.md#the-consumer-contract-server-custody)
for the full contract, and `includes/ApiIdempotencySealed.php` for the smallest
complete consumer in the tree.

### Path 2 — encrypt it to the edge

A scope declaration, the same sealed-field declaration path 1 uses plus one hook
that names the scope, a save action shaped for the two-step browser write, and
two browser calls. There is no crypto, no ceremony and no session code in your
plugin: the setup and unlock modal, the per-scope session, its idle lock, the
device handoff and the script tags are all core.

**1. Declare a scope** in `plugin.json`. A scope is one keypair with its own
unlockers and its own unlock:

```json
"vaultScopes": {
  "acme_notes": { "custody": "client", "label": "Acme notes vault" }
}
```

The passkey derivation context is derived from the scope name, so it is
impossible for two scopes to share one by accident. A scope a plugin declares is
always client custody — `custody: server` is refused, because server custody is
what you get from path 1 by declaring no scope at all.

**2. Seal a model to it, per row.** The four sealing columns and
`$sealed_fields` exactly as in path 1, plus the hook that says which rows go to
your scope:

```php
class AcmeNote extends SystemBase {
    public static $sealed_fields = array('acn_title', 'acn_body');
    // the four sealing columns, exactly as for server custody
    protected static function sealScopeForWrite(array $row): string {
        return $row['acn_end_to_end'] ? 'acme_notes' : 'user';
    }
}
```

A row sealed to your scope never opens on the server: `get()` throws
`VaultSealedForBrowserException`, and the model's API representation carries the
ciphertext with `sealed_scope`, `sealed_dek` and `sealed_ad_prefix` for the
browser. Server code can still write such rows (`save()` seals plaintext to the
scope's public key), which is how an ingest path adds content nobody present can
read.

**3. Write a save action for the two-step write.** The browser cannot know the
row id, and so the AD, before the row exists, so it posts twice: the plain
values (your action creates the row and replies with `id` and
`sealed_ad_prefix`), then `{id, sealed_dek, fields}`. Your action checks the
caller may write that row, then hands the second post to
`AcmeNote::acceptBrowserSealed($id, $sealed_dek, $fields)`, which validates the
ciphertext's shape and custody and stores it. Authorization stays yours.

**4. Call it from the page.** `$page->needs_vault_client()` before the header,
then:

```js
const note = await JoinerySealed.open(rowFromApi, refetch);   // plaintext fields, or an unlock prompt
await JoinerySealed.save('acme/note_save', values, { scope: 'acme_notes', sealedFields: ['acn_title', 'acn_body'] });
```

`open()` answers for server-custody rows too (a locked window prompts, then
refetches), so a reader never asks which rung a row is on. Register
`JoinerySealed.onLock('acme_notes', fn)` to wipe what your page decrypted into
its DOM and caches — core drops the key, the page is yours.

**5. Let the key rotate.** List your models and declare the obligation, or
rotation of the scope is refused:

```json
"vaultConsumer": { "client_reseals": ["acme_notes"] },
"contracts": {
  "vault_client_reseal": [ { "scope": "acme_notes", "class": "AcmeNote" } ]
}
```

Keys you keep outside `$sealed_fields` models re-seal through a browser hook: an
entry naming a `script` under your plugin's `assets/` in place of a `class`; the
script registers `JoinerySealed.onReseal('acme_notes', fn)`.

The reference implementations: the [password manager](../plugins/vault/docs/overview.md)
for storage — one store key sealed to the scope and one blob per entry, with its
rotation hook re-sealing that one key — and [Drive's Fortress folders](drive_encryption.md)
for many-reader keys, where each file key is sealed to every reader's scope key
(`FileKeyGrant`). See [Client-custody scopes](sealed_vault.md#client-custody-scopes)
for the formats, the ceremony, the lock contract, rotation and the device
handoff.

## Declaring Host Provisioners

`update_database` handles the *database* side of plugin setup. **Provisioners** handle the other side: the external runtime resources a plugin needs that the database system knows nothing about — mail servers, relays, services, extensions, APIs.

A plugin can be installed and activated while one of these resources is missing or misconfigured, so the feature silently fails. Provisioning checks detect that on demand and surface it on the admin Plugins page (`/admin/admin_plugins`). The provisioning check itself **only detects and reports — it never runs a fix.** Installation is the job of the plugin's declared `host_installer` (see [Declaring Dependencies](#declaring-dependencies)), which the platform runs automatically at container start, site build, upgrade and whenever the active set changes; a provisioner that the installer fixes declares `fixed_by_installer`, and the page offers **Run setup again** beside it. A check never names a script of its own: root only ever runs a plugin's declared `host_installer`, so a second path per check would be a second list of files that could run as root.

### Declaration

List runtime dependencies in `plugin.json` under `contracts.provisioner`:

```json
"contracts": { "provisioner": [
  {
    "key": "inbound_mail_server",
    "label": "Inbound mail server (Postfix) running",
    "details": "Postfix on the host receives inbound mail and pipes it to the forwarder.",
    "check": { "type": "probe", "probe": "tcp", "host": "host-gateway", "port": 25 },
    "fixed_by_installer": true
  },
  {
    "key": "outbound_forwarding_relay",
    "label": "Outbound mail relay for forwarding",
    "details": "Forwarded messages are relayed out through this SMTP server.",
    "check": { "type": "code", "call": "InboundEmailHealth::checkForwardingRelay" }
  }
] }
```

A check that cannot be run as written (no `type`, a `call` that is not `Class::method`, a probe with no host, `fixed_by_installer` in a plugin with no `host_installer`) is refused when the plugin is installed or activated, and one that reaches a running site anyway shows on the Plugins page as a failed check.

| Field | Required | Purpose |
|---|---|---|
| `key` | yes | Stable identifier, unique within the plugin. |
| `label` | yes | Human-readable name shown in the admin UI. |
| `details` | no | One-line explanation shown under the label. |
| `check` | yes | A check object; `type` is `code` or `probe`. |
| `fixed_by_installer` | no | `true` when the plugin's own `host_installer` fixes this check: an unmet check then offers **Run setup again**. Omit it when the failure is configuration the admin fixes on a page (DNS, a relay, a credential). Declaring it on a plugin with no `host_installer`, or declaring a `script` field (no check names a script of its own), makes the check report `error` naming the problem. |
| `fleet_report` | no | `true` to report this check to a management node. See [Reporting a check to a management node](#reporting-a-check-to-a-management-node). |

### Two check types — when to use each

**`code` check** — `{ "type": "code", "call": "Class::method" }`. Use this for a resource your plugin *reaches out to acquire* (an SMTP relay, a database, an extension). The check IS your plugin's real acquisition routine, invoked on demand: it exercises the exact code path the feature uses, and it works the same inside a container or on bare metal because it only asks "can our code acquire this." A `code` check passing yields the `verified` state — the strongest pass.

**`probe` check** — `{ "type": "probe", "probe": "tcp", "host": "...", "port": N }`. Use this for a dependency that *pushes into* your plugin rather than being acquired by it (an inbound mail server that pipes mail to a script — your code never connects to it, so a `code` check is structurally blind to it). The system opens a TCP connection within a 5-second enforced timeout. A `probe` passing yields the weaker `reachable` state — it proves something is listening, not that it is the right software or correctly configured.

`probe` is `tcp` in v1. `host` may be a literal IP/hostname or the token **`host-gateway`**, which resolves to the container's own gateway (its network's address on the host) inside a container and to `127.0.0.1` on bare metal — the portable way to say "reach a service on my host." Container-vs-bare-metal is decided by the `deployment_environment` flag recorded in `Globalvars_site.php` at install time (a reliable stored value, not a runtime heuristic). Prefer a literal `127.0.0.1` over `host-gateway` when the dependency is **co-located** with the app — same container or same host (as a bare-metal server's Postfix is); `host-gateway` is only needed to reach out of a container to a service running on the host itself.

### The `code` check contract

`call` names a **static method** (`Class::method`). By convention the class is a `*Health` class in the plugin's `includes/` directory — the system loads `plugins/{plugin}/includes/{Class}.php` automatically if the class is not already loaded. The method must:

- **Perform the plugin's real acquisition step** — or call the shared routine the feature itself uses. Factor each dependency into one acquisition routine called from both places so the check and the feature cannot diverge.
- **Have no side effects** — open and close a connection, never send a real message or write data. It verifies *acquisition*, not *use*.
- **Be idempotent and cheap** — it runs every time the Plugins page opens.

Outcomes:

- **Returns normally** → `verified`.
- **Throws `ProvisioningCheckFailed`** → `unmet`. This is the *expected* failure signal. Catch the underlying acquisition exception (a `PDOException`, an SMTP error) and rethrow it as `ProvisioningCheckFailed` with a clean, human-readable message — that message is shown to the admin.
- **Throws `ProvisioningCheckRefused`** (a subclass) → `unmet` with no fix command. Use it when the dependency cannot be met on this site at all, so the fix script would only refuse again (a host service a container site is never given); the message says why.
- **Throws any other `Throwable`, or the class/method cannot be loaded** → `error` (a broken check, reported distinctly from a missing dependency).

> ⚠️ **A `code` check must set its own short connection timeout.** The provisioning system runs the check inside a request and **cannot forcibly interrupt blocked PHP I/O**. A check method that connects to a dead host without a timeout will hang its own badge indefinitely. Setting a short timeout (e.g. `$mailer->Timeout = 5`) is a convention, not something the system enforces — it is the only thing protecting against a stuck check.

### Result states and the admin UI

Checks run asynchronously (via the `plugin_provisioning_check` API action) after the Plugins page renders, so a slow check never blocks the page. Each plugin with provisioners gets a rolled-up badge:

| Rollup | Badge |
|---|---|
| All `verified` | green **Setup complete** |
| All pass, some only `reachable` | teal **Reachable — not fully verified** |
| Any `unmet` | amber **Needs setup** |
| Any `error` | red **Check failed** |

The teal state is deliberate: a plugin whose green status rests on probes never claims the unqualified "Setup complete." Expanding the badge lists each provisioner, with the reason and — for an `unmet` provisioner declared `fixed_by_installer`, unless the check refused — the **Run setup again** button.

The CLI equivalent is `php utils/check_provisioning.php`, which prints the same results, each plugin's host setup line (below), and exits non-zero when anything is `unmet` or `error`.

### Host setup: the last install run, and Run setup again

Every run of a plugin's `host_installer` leaves a record, however it was started (the converger's pass, `--only-plugin`, a managed node's job, or the button): `/var/lib/joinery/sites/{site}/plugin_installers/<plugin>.json` holds `{plugin, installer, started_at, finished_at, outcome, exit_code, release}` and `/var/lib/joinery/sites/{site}/plugin_installer_logs/<plugin>.log` the run's full output, written by root in its own directory and readable by the web user through the group (`RootState::pluginRecordDir()`, `pluginLogDir()`). `outcome` is `ok`, `failed`, `refused-untrusted` (root did not put the installer there, or it is writable by others), `refused-unsigned` (not the copy this site's release holds) or `missing`; a refusal's one-line reason is the log. `PluginInstallerStatus::forPlugin($name)` reads a record and the last 20 lines of its log, and `statusLine()` renders it.

On the Plugins page every active plugin with a `host_installer` shows one line — `Host setup: installed 2026-10-11 14:02 UTC (release 0.8.484)`, `Host setup: failed …` with the last lines of its output, or `Host setup: not run yet` with what happens next (the server runs it shortly, or why it cannot) — and, for a superadmin, **Run setup again**. The button calls the `plugin_installer_run` API action, which queues a `run_plugin_installer` root request (`{plugin}`); the root-request panel shows it until it finishes, then the installer's output. A second press while one is queued or running returns the same request. The host converger carries the request out in its own request loop: a queued request starts a full converge, whose plugin pass has already run every active installer, so the request copies that run's record and log rather than installing a second time. It exits 0 when the installer succeeded, 1 when it failed, and 2 when nothing ran (a plugin that is not active, declares no installer, or was refused).

The same line says whether the plugin **declares a host remover** (`host_remover`, see [Taking it off again](#declaring-dependencies)). An uninstall of a plugin that declares one queues a `run_plugin_remover` root request (`{plugin}`) in place of `remove_plugin`: the host converger carries it out in its request loop, asking `utils/root_request.php run_plugin_remover --check` whether the plugin may be removed at all (the row says uninstalled and not active, the manifest not `is_system`, a real directory under `plugins/`, the checks `remove_plugin` asks), running the declared remover under the installer's trust and signature checks, and then removing the directory through the same dispatcher (`--remover-ran`). A remover that leaves something behind fails the request and keeps the directory. The uninstalled plugin's row on the Plugins page names the request and links its transcript, whichever kind it is, and when the files were not removed offers a superadmin **Run removal again**, which queues a fresh request of the kind the uninstall queues (`PluginManager::requestRemoval()`) through the `plugin_remover_run` API action. Both kinds are idempotent, so a retry after the cause is fixed finishes the job. The row records one request id, whichever kind it queued.

A failed or refused plugin installer is named in the admin header notice and in VaultHealth, with a link to the Plugins page.

### Reporting a check to a management node

A provisioner declared `"fleet_report": true` also reaches the management node that manages this site. The core **Plugin health report** task runs every such check hourly (`PluginProvisioning::recordFleetReport()`) and records the results in the `plugin_fleet_report` setting: the time checked, and each check's plugin, key, label, state and reason (capped at 500 characters, at most 50 checks; the longest reasons are cut shorter when the record would pass 60 KiB, so no check is ever left out for its size). The node's status carries that record as `plugin_checks` — the agent's `check_status` reads it from the database, and `GET /api/v1/management/stats` returns the same record — so both transports report one answer. On the management node, the node's Overview shows a **Plugin Checks** card, and any check whose state is not `verified` or `reachable` turns the node's health dot red.

Declare it only on a check that is cheap enough to run hourly and whose failure means the site needs someone's attention; the reason is shown to the fleet operator as written.

The same record carries a section beside `checks`, `fork_security`: which local forks in use lack a security fix (`ForkSecurity::section()`).

```json
"fork_security": {
  "lacking": [
    { "type": "plugin", "name": "store", "version": "1.4.1",
      "fixes": [ { "version": "1.4.2", "line": "A coupon could be used twice", "since": "2026-12-27 09:00:04" } ],
      "more": 0 }
  ],
  "more": 0
}
```

An empty `lacking` says none; a record without the section says nothing, which a management node does not read as none. `since` is when the site first recorded the fix. The section names at most 20 forks and, for each, its 5 newest fixes by version, in at most 16 KiB; `more` counts what was left out at each level. The checks come first: if the record would pass 60 KiB with the section, the section is recorded empty with `more` counting its forks, because the agent carries no record above 64 KiB. Whoever reads a section reads it through `ForkSecurity::normalize()`, which holds every field to its shape and counts what does not fit.

The report also carries one check of core's own, under the plugin name `core`: `outbound_mail` (`PluginProvisioning::outboundMailCheck()`). It passes when the mail service (`email_service`) or its fallback (`email_fallback_service`) is set and that provider's `validateConfiguration()` finds its settings complete: the sender uses the fallback when no service is set and tries it when the service fails, so either one working is mail leaving. A site that cannot send mail fails its node's health like a failing plugin check, since nothing it sends would leave it.

Core's second check is `composer` (`PluginProvisioning::composerCheck()`): the `composerAutoLoad` setting is one `PathHelper` accepts (`../vendor/` or `vendor/`), and the vendor tree the site loads is whole by `ComposerValidator` (autoload.php present, every package `composer.json` requires at composer.lock's version; an active plugin's library that clashes with core's or another plugin's is a warning). A refused setting over a whole tree is `unmet`, with the refused value in the reason: the site runs on `../vendor/`, and the setting should say so. A whole tree with another library that is not as composer.lock has it (`ComposerValidator::behindTheList()`) is `unmet` too, and the reason names the library: an upgrade's install could not bring it. A tree that does not validate is `error`, in the validator's words. The validator reads files and runs no command, so the check is cheap enough for the hourly report.

## Parsing Outside Bytes

A plugin that opens a stranger's bytes with a C parser — `ZipArchive`, `DOMDocument`/`loadHTML`, `simplexml_load_string`, `gzdecode`, `PharData` — does not do it in the request. It writes a class implementing `SandboxParserInterface` and hands the bytes to `DocumentText::parseWith()` (or `parseWithMany()` for a batch), which runs that class in the extraction subprocess under the parser jail: as the `joinery-jail` user, with no network, no forking, no config, no database and no key. The class may rely on core `includes/` classes (`DocumentText::xmlDoc()` is the one XML door) and its own file, nothing else. A class that needs the bytes as a file (`ZipArchive` opens only files) stages them with `DocumentText::stage()`, calls `DocumentText::stagedIsOpen()` once the archive is open and `DocumentText::unstage()` when done: inside the jail the run may write only its own run folder and may not unlink. `tests/security/parser_surfaces_test.php` fails on a file that names a parser and is neither a sandbox parser nor on its list with a reason. See [Document Text](document_text.md#sandbox-parsers).

## Declaring DNS Needs

A plugin that needs records published in someone's DNS does not write DNS. It
describes what it wants as a `DnsRecordPlan` and hands that to the shared publish
box, which shows the operator a diff and writes it through whichever DNS host the
deployment uses. Full reference: **📖 [DNS Management](dns_management.md)**.

Build the plan wherever the plugin already knows the answer:

```php
require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));

$plan = new DnsRecordPlan('example.com', 'myplugin');   // domain, owning subsystem
$plan->addRecord('MX', 'example.com', 'mail.example.com', null, 10,
    'Inbound mail for example.com arrives here.');
```

Then two calls put the box on an admin page — one in the action path, one in the
render path:

```php
require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));

$redirect = DnsPublishBox::handle($input, function () use ($id) {
    return MyPlanSource::forThing($id);       // called only when needed
}, $return_url);
if ($redirect !== null) { return $redirect; }

$dns_box = DnsPublishBox::build(MyPlanSource::forThing($id), $input, $return_url);
```

```php
// view
require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
dns_publish_box_render($page, $dns_box);
```

Four rules that keep a plugin's plan honest:

- **Only A, AAAA, CNAME, MX, TXT and CAA.** `NS` and `SOA` throw — a plan that
  could rewrite delegation could take a zone away from its owner.
- **Stay inside the domain's own zone.** A name that is not the domain or beneath
  it does not belong in that domain's plan.
- **Never plan a placeholder.** If the value is not known yet, leave the record
  out; writing `YOUR_SERVER_IP` into a live zone is worse than writing nothing.
- **Omit the TTL unless you genuinely need one.** A record with no TTL means
  "provider default", and a live record whose only difference is a TTL you never
  asked for matches rather than differs.

A plugin never handles a DNS credential. The box authorizes the write at the
moment of the write and discards the grant when the request returns; nothing
DNS-write-capable is ever stored.

To add support for a DNS host the platform does not drive yet, drop a
`DnsProvider` implementation into `includes/dns/drivers/` — the registry
discovers it by interface and the provider chooser picks it up with no page
change. See the driver contract in
[DNS Management](dns_management.md#writing-a-driver).

## Provider Abstractions

The system has pluggable provider abstractions for external services. Each follows the same shape: an interface, a service manager that auto-discovers concrete classes, and one provider class per third-party service. Adding a new provider is a single-file change — drop a class into the providers directory and the rest of the system picks it up.

### Email providers (`EmailServiceProvider`)

- Interface: `includes/EmailServiceProvider.php`
- Manager: `EmailSender` (`includes/EmailSender.php`) — `EmailSender::getAvailableServices()`, `EmailSender::validateService()`
- Implementations: `includes/email_providers/*Provider.php` (Mailgun, SMTP, …)

### Mailing list providers (`MailingListProvider`)

The email_lists plugin's provider abstraction (MailChimp, …). See [Email Lists § Mailing list providers](../plugins/email_lists/docs/overview.md#mailing-list-providers).

## Theme Development

### Theme Structure with Plugin Integration

Themes can range from simple presentation layers to complex integrations with multiple plugins:

**Basic Theme Structure:**
```
/theme/my-theme/
├── theme.json                  # Theme metadata and configuration
├── serve.php                   # Theme routing (optional)
├── views/                      # Theme templates and view overrides
│   ├── index.php
│   ├── page.php
│   └── plugin_overrides/       # Plugin view overrides
├── assets/                     # Theme assets
│   ├── css/
│   ├── js/
│   └── images/
└── includes/                   # Theme-specific classes
    └── PublicPage.php          # Theme-specific PublicPage implementation
```

**Advanced Theme with Plugin Integration:**
```
/theme/advanced-theme/
├── theme.json
├── serve.php                   # Includes plugin routes
├── views/
│   ├── index.php
│   ├── items/                  # Plugin view overrides
│   │   ├── list.php
│   │   └── detail.php
│   └── profile/                # Plugin view overrides
│       └── dashboard.php
├── assets/
└── includes/
    ├── PublicPage.php          # Framework-specific implementation
    └── ThemeHelper.php         # Theme-specific utilities
```

### Theme Routing (serve.php)

Themes can define their own routes in RouteHelper format, including integration with plugin functionality:

**Basic Theme Routing:**
```php
// theme/my-theme/serve.php
$routes = [
    'dynamic' => [
        // Simple view routes (uses view resolution chain)
        '/my-page' => ['view' => 'views/my_page'],
        '/about' => ['view' => 'views/about'],
        
        // Model-based routes using plugin data
        '/item/{slug}' => [
            'model' => 'Item',
            'model_file' => 'plugins/items/data/items_class'
        ],
    ],
    
    'custom' => [
        // Complex routing logic
        '/custom-handler' => function($params, $settings, $session, $template_directory) {
            // Custom logic here
            require_once(PathHelper::getThemeFilePath('custom.php', 'views'));
            return true;
        },
    ],
];
```

**Plugin serve.php (namespaced routes only):**
```php
// plugins/controld/serve.php
$routes = [
    'dynamic' => [
        // Routes must be within the plugin's namespace
        '/profile/controld/device_edit' => [
            'view'           => 'views/profile/device_edit',
            'min_permission' => 0,
        ],
        '/controld/create_account' => [
            'view' => 'views/create_account',
        ],
    ],
];
```

Note: The plugin name is extracted automatically from the URL pattern — no `plugin_specify` field is needed or supported.

### Plugin Integration in Themes

Themes integrate with plugin backend services through data models and the view resolution system:

**Using Plugin Data Models:**
```php
// theme/my-theme/views/items.php
<?php
require_once(PathHelper::getIncludePath('plugins/items/data/items_class.php'));

// Use plugin data models
$items = new MultiItem(['itm_active' => 1], ['itm_name' => 'ASC']);
$items->load();

foreach ($items as $item) {
    echo '<h3>' . $item->get('itm_name') . '</h3>';
    echo '<p>' . $item->get('itm_description') . '</p>';
}
?>
```

**View Override Pattern:**
```php
// theme/my-theme/plugins/items/views/items/list.php - Overrides plugin view
<?php
// This theme view will be used instead of plugins/items/views/items/list.php
// But can still access plugin data models and helpers
require_once(PathHelper::getIncludePath('plugins/items/data/items_class.php'));
require_once(PathHelper::getIncludePath('plugins/items/includes/ItemsHelper.php'));

$items = ItemsHelper::getActiveItems();
foreach ($items as $item) {
    // Theme-specific presentation
    include 'item_card_template.php';
}
?>
```

**Theme-Specific Class Integration:**
```php
// theme/bootstrap-theme/includes/PublicPage.php
class PublicPage extends PublicPageBase {
    protected function getTableClasses() {
        return [
            'wrapper' => 'table-responsive',
            'table' => 'table table-striped table-hover',
            'header' => 'thead-dark'
        ];
    }
    
    // Bootstrap-specific implementations
    public function renderAlert($message, $type = 'info') {
        return "<div class='alert alert-{$type}' role='alert'>{$message}</div>";
    }
}
```

**Profile/Member Area:**

Profile pages (`/profile/*`) and `/notifications` use the active theme's `PublicPage` directly — no separate `MemberPage` wrapper. Profile views call `$page->public_header()` / `$page->public_footer()` like any other public view and render their content inside a `.jy-ui` scope using the jy-ui kit components (`.jy-panel`, `.jy-page-header`, `.jy-breadcrumbs`, `.card`, etc.). In-page navigation between profile sub-pages is handled by the existing user dropdown in the theme header and, where relevant, a per-page `PublicPage::tab_menu()` tab bar.

### Asset Management

Theme assets are served through the theme asset route with automatic caching:
`/theme/{theme}/assets/*`

**Basic Asset Usage:**
```php
// In a theme's PublicPage: each stylesheet and script carries its file time
<link rel="stylesheet" href="/theme/mytheme/assets/css/style.css?v=<?php echo $this->asset_mtime('theme/mytheme/assets/css/style.css'); ?>">
<script src="/theme/mytheme/assets/js/app.js?v=<?php echo $this->asset_mtime('theme/mytheme/assets/js/app.js'); ?>"></script>
<img src="/theme/mytheme/assets/images/logo.png" alt="Logo">
```

The `?v=` query changes whenever the file does, so a cache in front of the site (Cloudflare keeps an unversioned stylesheet for up to 12 hours) never serves the old copy. `tests/integration/asset_link_versions_test.php` fails on a link to a local `.css` or `.js` file without one. A URL that carries `v` is kept by browsers for a year, so the value must be the file's time: a fixed one such as `?v=1` pins the file for a year.

**Base Assets:**

`PublicPageBase` loads fallback CSS/JS (`base.css`, `joinery-styles.css`, `base.js`) via the `render_base_assets()` method, called from `global_includes_top()`. Themes that provide their own complete CSS (like `PublicPageJoinerySystem`) override `render_base_assets()` with an empty body to prevent style conflicts. See [Theme Integration Instructions](theme_integration_instructions.md) for details.

**Theme Configuration:**
```php
// Using theme.json configuration in templates
<?php
$theme_config = ThemeHelper::config('cssFramework', 'bootstrap');
if ($theme_config === 'bootstrap') {
    echo '<div class="container">';
}
?>
```

### Theme Metadata (theme.json)

All themes should include a `theme.json` file for proper system integration.

#### Distribution Flags

Two boolean flags control how a theme moves between the publisher and customer
sites, and one list controls who is shown it. The flags default to `true` if
missing, but should be declared explicitly:

- **`receives_upgrades`** — *customer-side, deploy preservation: the fork
  mark.* It means two different things in two places. In a **published
  package** it is the publisher's default for a fresh install (`true` for
  everything Joinery ships). In a **site's live manifest** it is the
  operator's word: `true` means the next deploy replaces the directory from
  the upgrade payload and the container reconciler re-downloads it on boot if
  it goes missing; `false` means the directory is a **local fork** and every
  deploy carries the live copy over the incoming one, whatever the incoming
  manifest says (`DeploymentHelper::preserveReason()`). Every uploaded
  package is written `false` when it is installed, and the Plugins and Themes
  pages' **Updates from Joinery** switch writes it through the
  `set_receives_upgrades` root request. A fork shows a **Local fork** badge
  that says the cost: no updates from Joinery, including security fixes,
  until Updates from Joinery is turned on, and how far behind the shipped version it
  is when the catalog is known. The row lists the security fixes the upgrade
  source lists for the package that the fork's own manifest does not (see
  [Marking a Security Fix](#marking-a-security-fix)), or says that this is
  not known. Under the badge the row says what the fork
  started from ("started from 1.3.5, release 0.8.537") and how many files
  were changed, added or removed since, opening to their names: the site
  keeps that in a `FORK_RECORD` file in the fork's folder, written with the
  mark and removed when Updates from Joinery is turned on (`ForkRecord`; see
  [Deploy and Upgrade](deploy_and_upgrade.md#overwrite-protection)). A
  package never ships that file, and one in an upload is removed. A
  marketplace install of a fork's name is
  refused with the same way out. The switch and the badge show only for a
  package the upgrade source publishes (`AbstractExtensionManager::isShipped()`:
  it carries a listing a trusted key signed, or the source's catalog names it);
  a third party's upload has no version a deploy would put in place. A fork is
  made on a site no other site upgrades from: the site releases come from,
  and a site that passes releases on to others (a management node), keep
  every package of their release as the release has it, show "Updates from
  Joinery: always on here" in place of the switch, and refuse an upload over
  such a package (`AbstractExtensionManager::forkRefusal()`; see
  [Deploy and Upgrade](deploy_and_upgrade.md#overwrite-protection)). A shipped package whose files were changed on
  the site itself is not a fork: it shows an **Edited since install** badge
  naming the first file that differs from its signed listing, offers **Keep
  my changes** (which writes `false`), and is replaced by the next deploy
  until that is pressed. The database column
  (`thm_receives_upgrades` / `plg_receives_upgrades`) mirrors the live
  manifest on every sync; the manifest is the one that counts. A system
  package (`is_system`) is pulled fresh by every deploy and cannot be
  forked.
- **`included_in_publish`** — *publisher-side, packaging filter.* If `true`,
  `publish_upgrade.php` packages this theme into the upgrade archive and the
  marketplace catalog advertises it. If `false`, it is skipped. Manifest-only
  (no DB column, no admin UI).
- **`is_system`** — *platform infrastructure, never removable.* `default`,
  `joinery-system`, and `plugin` declare it. A system theme refuses deletion,
  and any cleanup keeps it regardless of what a catalog offers. Mirrored to
  the database (`thm_is_system`).

- **`audience`** — *publisher-side, who it is listed for.* A list of site
  domains the package was built for. Absent (the usual case) means every
  site: it is listed in every marketplace catalog and offered to fresh
  installs. Present means the catalog lists it only for a site whose own
  domain the list names, and fresh installs do not pick it up — so a theme
  built for one customer stops being advertised to everybody else.

For a freshly authored site theme that should stay on its origin site and not
ship downstream, set `included_in_publish` to `false`. For a theme published
via the upgrade pipeline, set both flags to `true`; a site that wants to keep
its own copy makes that choice on its own Themes page. The same pair applies
to `plugin.json`, as does `audience`.

**Choosing between `included_in_publish: false` and an `audience`:** they
answer different questions. `included_in_publish: false` means "do not package
this at all" — nothing is built, so the sites running it get no updates and
must be hand-copied. An `audience` means "package and update this normally,
just do not advertise it" — the customer's site upgrades exactly like any
other, it simply does not appear in other sites' marketplaces. A customer
theme you still push changes to wants an `audience`.

```json
"audience": ["zoukphilly.com"]
```

List only the sites the package was built for. The development site is not
one of them: the deployment named by the `root_node` setting is where the
package is authored and published from, and it sees the whole catalog
whatever any audience says. That keeps the manifest a statement about the
customer rather than a note about the machine the work is done on, and means
a forgotten line cannot hide a theme from its own author.

Domains are compared with the scheme, port, path, a leading `www.`, and case
ignored, so `https://www.ZoukPhilly.com/` and `zoukphilly.com` are the same
site. A subdomain is a separate site: `getjoinery.com` does not cover
`orgs.getjoinery.com`, so a theme shared by both lists both. A site knows its
own domain from the `webDir` setting, and sends it with the catalog request. A
malformed `audience` — a bare string rather than a list — is a manifest
validation error, and until it is fixed the package is hidden rather than
published.

**An audience is listing visibility, not access control.** Archive downloads
are anonymous by design, so anyone who knows a package's directory name can
still fetch it, and that is what a clone or restore depends on when it
re-downloads a package the site already has. Use an `audience` to keep
customer work out of everyone's marketplace, not to keep a secret.

**Basic theme.json:**
```json
{
  "name": "my-theme",
  "display_name": "My Custom Theme",
  "version": "1.0.0",
  "description": "A custom theme for my site",
  "author": "Your Name",
  "receives_upgrades": false,
  "included_in_publish": false,
  "audience": ["mysite.com"],
  "requires": {
    "php": ">=7.4",
    "joinery": ">=1.0.0"
  },
  "cssFramework": "bootstrap",
  "publicPageBase": "PublicPageBase"
}
```

**Plugin-integrated theme.json:**
```json
{
  "name": "advanced-theme",
  "display_name": "Advanced Plugin-Integrated Theme",
  "version": "2.1.0",
  "description": "Theme with full plugin integration",
  "author": "Developer Team",
  "receives_upgrades": false,
  "included_in_publish": false,
  "requires": {
    "php": ">=8.0",
    "joinery": ">=1.0.0"
  },
  "cssFramework": "bootstrap",
  "publicPageBase": "PublicPageBase",
  "features": {
    "responsive": true,
    "dark_mode": true,
    "plugin_integration": true
  }
}
```

**HTML5 framework-agnostic theme.json:**
```json
{
  "name": "custom-theme",
  "display_name": "Custom HTML5 Theme",
  "version": "1.0.0",
  "description": "Framework-agnostic theme with custom styling",
  "author": "Developer",
  "receives_upgrades": false,
  "included_in_publish": false,
  "requires": {
    "php": ">=7.4",
    "joinery": ">=1.0.0"
  },
  "cssFramework": "html5",
  "publicPageBase": "PublicPageBase"
}
```

**Theme with plugin dependencies (requires_plugins):**
```json
{
  "name": "scrolldaddy-theme",
  "display_name": "ScrollDaddy Theme",
  "version": "1.0.0",
  "requires_plugins": ["scrolldaddy"],
  "cssFramework": "html5",
  "publicPageBase": "PublicPageBase"
}
```

The `requires_plugins` field declares plugins that must be active for the theme to work correctly. When present:
- **Theme activation is blocked** if any listed plugin is not active (with a clear error message directing the admin to activate the plugin first).
- **Plugin deactivation is blocked** if the active theme lists that plugin in `requires_plugins` (with an error directing the admin to switch themes first).

Use this when the theme directly uses plugin-provided classes, helpers, or pages — for example, a theme that renders a widget from a specific plugin's helper class, or whose navigation links to plugin-namespaced URLs.

Themes also support the `status`, `deprecated`, and `superseded_by` fields described in the [plugin.json](#deprecation-fields) sections above. The behavior is identical for themes and plugins.

### Style Themes

A site runs two theme slots. The **page theme** (`theme_template`) supplies
the pages: views, logic, a page class, routes. The **look** (`theme_look`)
is a style theme layered over it: stylesheets, fonts and images, and nothing
that runs. A style theme changes colours, fonts and images on the pages the
site already has; the page theme stays active. The Themes page shows both
slots above its table ("Pages: name", "Look: name or none"), and a Kind
column reads Pages or Styling for every theme.

**What makes a theme a style theme** is its contents, decided at
registration (the sync that reads `theme.json` off disk) and at every
install by `ThemeHelper::styleThemeRefusal()`. A theme is a style theme
when nothing in it is refused:

| Refused | Why |
|---|---|
| `.php`, `.phtml` | runs on the server |
| `.js`, `.mjs` | runs in the browser with the session, the CSRF token and the unlocked vault |
| `.html`, `.htm`, `.xml` | a document the browser would render from the site's origin |
| any dotfile or dot-directory | `.htaccess` is a server directive; nothing in a style theme starts with a dot |
| a stylesheet with an external reference | `@import` or `url()` naming another origin reports page visits there. Relative paths, same-origin absolute paths and `data:` URLs pass. |
| anything else outside the allowed set | not a stylesheet, font or image |

Allowed: `theme.json`, `.css`, fonts (`woff`, `woff2`, `ttf`, `otf`,
`eot`), raster images (`png`, `jpg`, `jpeg`, `gif`, `webp`, `avif`, `ico`),
`svg`, plain `txt` and `md` notes, and the signing record a published
package carries. SVG is safe here because the static file server marks every
SVG as an attachment: a direct visit downloads it, while `<img>` and CSS
`url()` contexts render it without running its scripts. One file outside
the set makes the whole package a page theme, and the transcript names the
file and the reason. Every theme Joinery ships is a page theme.

**The manifest** carries the fields every theme carries plus `styles`, the
stylesheets to emit in order, relative to the theme directory. It is
required: a look with no stylesheet is a page theme. `brand_tokens` is the
same key a page theme may declare and resolves one step above the page
theme's. `publicPageBase`, `requires_plugins`, `audience` and `cssFramework`
are ignored on a style theme, which has no pages to need them. `scripts`,
a page theme's list of script files, is ignored too: a style theme runs
nothing, and the `.js` file it would name makes the package a page theme.

```json
{
  "name": "fluent-look",
  "display_name": "Fluent",
  "version": "1.0.0",
  "author": "Your Name",
  "styles": ["assets/css/look.css", "assets/css/print.css"],
  "brand_tokens": { "jy_color_primary": "#0f6cbd" }
}
```

**Install and trust.** A style theme is uploaded on the Themes page like any
theme and verified like any package. One that Joinery did not sign installs
with no warning, no second-factor step and no email: its row records the
verdict (`thm_trust`) and the kind (`thm_kind`), the event log has one row
naming the kind, and that is the record. The red Unsigned badge and the
vault health row cover page themes only. A later version of a style theme
that adds PHP or script is a page theme, with the full unsigned warning; if
it is acknowledged and installed while it is the applied look, the sync
clears the look and the transcript says so. A look whose folder is missing,
while the site still has the theme, stays chosen: pages go without it until the
files are back. The Themes page says so and offers Remove
(`ThemeManager::missingLook()`), since a theme that is the chosen look cannot
be deleted.

**Apply and Activate.** On the Themes page a page theme has Activate and a
style theme has Apply, or Remove when it is the look. Activate on a style
theme is refused: it has no pages; apply it as a look instead. Both
`theme_template` and `theme_look` are vault-gated settings, and both
buttons write through `SettingsWriter`, so the themes page and the settings
page enforce the same unlock. `ThemeManager::applyLook()` and
`removeLook()` are the code paths. The look slot is also a select on the
settings page, whose choices come from `CoreSettingOptions::looks()`; the
active theme select (`CoreSettingOptions::themes()`) never offers a style
theme.

**The head order** on every page is fixed: the kit stylesheet, active
plugins' stylesheets, the brand tokens, the page theme's stylesheet, the
look's stylesheets. Every page class calls
`PublicPageBase::render_theme_tail()` immediately after its own stylesheet
link. The tail emits the look's `styles`, each cache-busted by file
modification time, at `/theme/<look>/<path>`, and nothing else; a page class
that extends a core page class inherits the call. A page class of your own
calls it after its last stylesheet link.

Brand tokens resolve, lowest to highest: the kit default, the page theme's
`brand_tokens`, the look's `brand_tokens`, the admin's colour settings.

## ThemeHelper Enhanced Capabilities

### Theme Management Methods

**Get Active Theme:**
```php
$current_theme = ThemeHelper::getActive();
```

**Get Theme Configuration:**
```php
$css_framework = ThemeHelper::config('cssFramework', 'bootstrap', 'theme-name');
$supports_plugins = ThemeHelper::config('supports_plugins', [], 'theme-name');
```

## Working with Forms in Views

One class writes every form, whatever the theme: `FormWriterV2HTML5`. Views and admin pages ask the page object for it:

```php
$formwriter = $page->getFormWriter('form1');
```

Where there is no page object (a utility, a logic file):

```php
$formwriter = new FormWriterV2HTML5('form1');
```

A theme styles what it emits with CSS; it has no form class of its own. See [FormWriter](formwriter.md).

## Hybrid Architecture

### Separation of Concerns
- **Plugins**: Backend logic, data, admin interfaces
- **Themes**: User interface, routing, presentation
- **Hybrid Integration**: Themes can access plugin functionality without coupling

### View Resolution
- **View Resolution Chain**: Automatic fallback from theme → plugin → system views
- **Framework Support**: Multiple CSS frameworks with proper implementations
- **Plugin Integration**: Themes can include plugin routes without breaking separation
- **Override Capability**: Themes can override any plugin view while maintaining fallbacks

### Security Model
- Plugin code not directly accessible via web URLs
- Admin interfaces protected by plugin admin discovery route
- Clear separation between public and admin functionality
- Theme-specific includes isolated from system includes

### Performance
- Static asset caching through RouteHelper
- Reduced routing complexity with priority-based processing
- Plugin code only loaded when needed
- View resolution caching prevents repeated file system checks
- Framework-specific optimizations in theme implementations

## Storing Uploaded Files

A plugin that stores bytes goes through `File::createFromUpload()` /
`File::createFromBytes()` and **stamps its own `fil_source`**, then declares that
tag in its `plugin.json` under `contracts.file_source`
([File Origin Tags](#file-origin-tags-declarative)), saying whether it is a
file people browse or one the system keeps for itself:

```php
$file = File::createFromBytes($bytes, $name, $mime, $owner_id, array(
    'fil_private' => true,
    'fil_source'  => MailboxIndex::FILE_SOURCE,
));
```

An undeclared tag is treated as a normal, listable file, so a plugin that skips
the declaration has its files appear in the admin Files listing rather than
vanish. Declaring one `internal` is what keeps a machine-owned artifact — a search
index, a scratch blob — out of every browse surface at once. See
[Drive § Origin tags](drive.md#origin-tags--where-a-file-came-from).

## File Loading in Plugins and Themes

**Two methods for including files:**

1. **`PathHelper::getIncludePath()`** - Direct loading, no overrides
   ```php
   require_once(PathHelper::getIncludePath('data/user_class.php'));  // Data models
   require_once(PathHelper::getIncludePath('includes/MyHelper.php')); // System files
   ```

2. **`PathHelper::getThemeFilePath()`** - Theme-aware file resolution with override chain
   ```php
   // Files that can be overridden by themes
   require_once(PathHelper::getThemeFilePath('profile_logic.php', 'logic'));
   require_once(PathHelper::getThemeFilePath('devices.php', 'views/profile'));

   // With explicit plugin context (5th parameter)
   require_once(PathHelper::getThemeFilePath('devices.php', 'views/profile', 'system', null, 'controld'));

   // Parameters: filename, subdirectory, path_format, theme_name, plugin_name
   ```
   **Override chain:** theme → plugin → base

**When to use:**
- `PathHelper::getIncludePath()`: Direct file access for system files, data models, plugin files
- `PathHelper::getIncludePath()`: Direct file access, no theme overrides needed (plugins, data files)
- `PathHelper::getThemeFilePath()`: Files that themes/plugins can override (views, logic, includes)

### File Override System

**Important:** The file override system uses `PathHelper::getThemeFilePath()` which checks:
1. Theme override: `/theme/{theme}/{subdirectory}/{filename}`, or for a file the plugin has, `/theme/{theme}/plugins/{plugin}/{subdirectory}/{filename}`
2. Plugin version: `/plugins/{plugin}/{subdirectory}/{filename}`
3. Base fallback: `/{subdirectory}/{filename}`

Always use the two-parameter format:
- First parameter: filename only (e.g., 'profile.php')
- Second parameter: subdirectory path (e.g., 'views', 'logic', 'views/profile')

## Development Workflow

### Creating a New Plugin

1. Create plugin directory under `/plugins/{name}/` with `plugin.json`
2. Create data model classes in `plugins/{name}/data/` with `$field_specifications` (tables created automatically on install)
3. Declare admin menus in `plugin.json` under the `adminMenu` key (see [Plugin Menus](#plugin-menus-declarative))
4. Declare default settings in `plugin.json` under the `settings` key (see [Plugin Settings](#plugin-settings-declarative))
5. Create `.sql` migration files in `plugins/{name}/migrations/` only if you have other initial data seeds (dropdowns, categories, reference rows)
6. Create admin interface in `plugins/{name}/admin/` if needed
7. *(Optional)* Create `uninstall.php` only if you have external cleanup to perform (API calls, filesystem, remote-service notifications) — the system handles tables, settings, menus, and scaffolding automatically. See [Uninstall Script](#uninstall-script).
8. **Install** the plugin via Admin > System > Plugins (creates tables, runs SQL migrations)
9. **Activate** the plugin to make it live (seeds declared settings)
10. Test admin functionality via `/plugins/{plugin}/admin/*`
11. No user-facing routes - these go in themes

### Creating a New Theme

1. **Create theme directory structure** with theme.json manifest
2. **Choose CSS framework** and implement corresponding PublicPage class
3. **Add serve.php** only if custom routing or plugin integration needed
4. **Create view templates** using plugin data models and ThemeHelper methods
5. **Add theme assets** (CSS, JS, images) in proper directory structure
6. **Test view resolution chain** to ensure plugin view fallbacks work
7. **Validate theme.json accuracy** against actual implementations
8. **Test integration** with existing plugins using the hybrid system

### Integrating Plugin and Theme

1. **Plugin provides backend services** and data models through SystemBase classes
2. **Theme creates user-facing routes** that use plugin models via serve.php
3. **Theme templates use plugin data** through proper model loading and ThemeHelper
4. **View resolution chain** allows themes to override plugin views while maintaining fallbacks  
5. **Plugin admin remains separate** from theme routing via `/plugins/{plugin}/admin/*`
6. **Theme.json documents integration** with supported plugins and framework choices
7. **CSS framework consistency** maintained between plugin data and theme presentation

## Debugging and Troubleshooting

### Route Debugging

Enable route debugging with URL parameter:
```
http://example.com/any-page?debug_routes=1
```

This shows detailed routing information in HTML comments.

### Common Issues

**404 on plugin admin pages:**
- Check plugin directory name matches URL
- Verify admin file exists in `plugins/{plugin}/admin/`
- Check file permissions

**Theme not finding plugin data:**
- Ensure plugin data class is properly included using PathHelper
- Verify plugin is installed and tables exist
- Check data model usage syntax and constructor parameters

**Views not resolving correctly:**
- Check view path format in routes (should not start with `/`)
- Test view resolution chain: theme → plugin namespace → base
- For auto-discovered views, confirm URL matches `/profile/{pluginname}/...` pattern and file exists at `plugins/{pluginname}/views/profile/....php`
- For explicit routes, confirm the route pattern is within the plugin namespace

**CSS framework conflicts:**
- Verify theme.json cssFramework matches actual implementation
- Check PublicPage class extends proper base and implements getTableClasses()
- Validate CSS classes match framework documentation

**Assets not loading:**
- Verify asset paths use correct theme directory
- Check file exists in `theme/{theme}/assets/`
- Ensure web server can serve static files
- Test ThemeHelper::asset() method for enhanced asset management

**Class not found errors:**
- Distinguish between theme includes (direct) vs views (resolution chain)
- Use proper require_once(PathHelper::getIncludePath()) for includes
- Check abstract method implementation in theme-specific classes
- Verify class file naming conventions match theme requirements

## Cookie Consent Integration

If your plugin adds analytics or marketing scripts to public pages, you should wrap them for GDPR/CCPA consent compliance.

The script is a file, loaded by `src` from a host the site's policy lists: under the strict script policy ([Settings § The strict script policy](settings.md#the-strict-script-policy)) no inline script runs, consented or not.

**Using ConsentHelper to wrap scripts:**
```php
require_once(PathHelper::getIncludePath('includes/ConsentHelper.php'));
$consent = ConsentHelper::get_instance();
echo $consent->wrapTrackingCode('<script src="/plugins/myplugin/assets/js/tracking.js"></script>', 'analytics');
```

**Or manually add the consent attribute to script tags:**
```html
<script type="text/plain" data-joinery-consent="analytics" src="/plugins/myplugin/assets/js/tracking.js"></script>
```

**Consent categories:**
- `analytics` - For analytics and tracking scripts (e.g., Google Analytics)
- `marketing` - For advertising and remarketing scripts (e.g., Facebook Pixel)

When cookie consent is enabled, scripts marked with `data-joinery-consent` remain inactive until the user grants consent for that category.

## CSS Framework Integration

### CSS Frameworks and FormWriter

A theme's `cssFramework` declares which CSS its chrome loads; FormWriter is unaffected and always renders semantic HTML5 via `FormWriterV2HTML5`.

**Bootstrap Themes:**
- CSS Framework: `bootstrap`
- Table Classes: `table`, `table-striped`, `table-hover`
- Container Classes: `container`, `container-fluid`

**HTML5 Themes (Framework-Agnostic):**
- CSS Framework: `html5` or `custom`
- Pure semantic HTML5 markup
- No framework-specific classes
- Themes can apply any CSS styling

### Framework-Specific Implementations

**PublicPage Class Implementations:**

```php
// Bootstrap theme
protected function getTableClasses() {
    return [
        'wrapper' => 'table-responsive',
        'table' => 'table table-striped table-hover',
        'header' => 'thead-dark'
    ];
}

// WordPress theme
protected function getTableClasses() {
    return [
        'wrapper' => 'table-wrapper',
        'table' => 'wp-list-table widefat fixed striped',
        'header' => 'thead'
    ];
}
```

## Best Practices Summary

### For Plugin Developers
1. **Whole features** - Models, logic, admin pages and the feature's own views, which any theme may replace
2. **Proper data models** using SystemBase patterns
3. **Admin interfaces** accessible via `/plugins/{name}/admin/*`
4. **Clean uninstall** scripts for data cleanup
5. **Version management** through plugin.json

### For Theme Developers
1. **Framework consistency** - Match CSS framework to implementations
2. **Accurate manifests** - theme.json should reflect actual code
3. **View resolution** - Leverage the fallback chain effectively
4. **Plugin integration** - Use data models, not direct plugin coupling
5. **Asset management** - Proper theme asset organization
6. **Abstract methods** - Implement required PublicPageBase methods
7. **Base class render methods** - Call `$this->render_notification_icon($menu_data)` in `top_right_menu()` for notifications; override only if theme needs different markup

### For System Integration
1. **Clear separation** - Plugins (backend) vs Themes (frontend)
2. **Flexible routing** - Theme serve.php can include plugin routes
3. **View fallbacks** - Automatic resolution chain prevents 404s
4. **Framework support** - Multiple CSS frameworks supported cleanly
5. **Maintainability** - Updates to plugins don't break theme functionality

## Plugin Theme System

### Overview

The plugin theme system allows plugins to act as complete theme providers, replacing the entire user interface while maintaining all plugin functionality. This enables white-label solutions, complete UI replacements, and branded experiences.

### How the System Works

1. **PathHelper** intercepts theme file requests and redirects to plugin directory for PHP classes
2. **RouteHelper** sets template directory to plugin path for view loading
3. **ThemeHelper** serves assets from plugin directory instead of theme directory
4. **Admin Settings** provides UI for selecting which plugin provides the theme

### Three Types of Plugins

#### 1. Feature Plugins (Standard)
**Purpose**: Add specific functionality without affecting the UI
**Examples**: Bookings, Items, OAuth providers, Payment processors
**Characteristics**:
- Work within existing theme framework
- Add new routes under `/[plugin-name]/*`
- Can provide admin interfaces
- Cannot override system views or routes

**Directory Structure**:
```
/plugins/bookings/
├── plugin.json
├── serve.php
├── admin/
│   └── manage_bookings.php
├── views/
│   └── booking_list.php
└── assets/
    └── js/bookings.js
```

#### 2. Theme Provider Plugins
**Purpose**: Complete UI replacement when selected as active theme
**Examples**: White-label solutions, custom branded interfaces

**Required Files**:
```
/plugins/my-app/
├── plugin.json
├── serve.php
├── includes/
│   └── PublicPage.php (required - base page class)
├── views/
│   ├── index.php (homepage view)
│   ├── profile.php (user profile)
│   └── [other system view overrides]
└── assets/
    ├── css/style.css
    ├── js/main.js
    └── img/logo.png
```

**How Theme Provider Mode Works**:
1. Admin selects "plugin" as the theme
2. Admin selects specific plugin (e.g., "my-app") as the theme provider
3. System modifications activate:
   - PathHelper loads PHP classes from `/plugins/my-app/includes/`
   - RouteHelper loads views from `/plugins/my-app/views/`
   - ThemeHelper loads assets from `/plugins/my-app/assets/`
4. Plugin provides complete UI while system handles core functionality

#### 3. Hybrid Plugins
**Purpose**: Dual-mode plugins that can work as features OR complete themes
**Examples**: Complex applications with optional standalone mode

**Behavior Modes**:
- **Feature Mode**: When regular theme active, provides features within that theme
- **Theme Mode**: When selected as theme provider, replaces entire UI
- Same codebase, different activation modes

### Choosing the Plugin

Two settings, both on the admin settings page:

- **`theme_template`**: `plugin` hands the whole interface to a plugin.
- **`active_theme_plugin`**: the folder name of that plugin. Its field shows once "Plugin-Provided Theme" is the chosen theme, lists the installed plugins, and must be filled in for the choice to save.

## Technical Implementation Notes

### File Resolution Order

When plugin theme is active, the system checks for files in this order:

**For PHP Classes** (via PathHelper):
1. `/plugins/{active_plugin}/includes/{file}`
2. `/theme/plugin/includes/{file}` (fallback)
3. `/includes/{file}` (system fallback)

**For Views** (via RouteHelper/ThemeHelper):
1. `/plugins/{active_plugin}/views/{file}`
2. `/views/{file}` (system fallback)

**For Assets** (via ThemeHelper):
1. `/plugins/{active_plugin}/assets/{file}`
2. `/theme/plugin/assets/{file}` (shouldn't exist)
3. Current route's plugin assets (existing behavior)

### Performance Considerations

- **Additional Database Queries**: One extra query to get `active_theme_plugin` setting
- **File Existence Checks**: Additional `is_dir()` and `file_exists()` checks
- **Caching Opportunity**: Could cache plugin theme selection in session
- **Impact**: Minimal - only adds conditional checks when plugin theme active

### Security Considerations

- **Plugin Validation**: System should verify plugin exists before activation
- **Fallback Strategy**: Falls back to safe defaults if plugin missing
- **No New Attack Vectors**: Uses existing file inclusion mechanisms
- **Admin Only**: Theme selection requires admin permissions