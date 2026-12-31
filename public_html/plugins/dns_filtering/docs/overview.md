# ScrollDaddy Plugin

ScrollDaddy is a DNS filtering service. Devices (phone, laptop, etc.) query ScrollDaddy's DNS resolver instead of their ISP's, and the resolver decides block / allow / rewrite for every lookup based on the user's policy.

This plugin (`public_html/plugins/dns_filtering/`) provides the admin UI and data model. The DNS servers run a Go program of their own, whose source and updater are in the plugin's `provisioning/` folder ([DNS servers](dns_servers.md)), that reads each Joinery site it filters for over HTTPS, through the site's resolver snapshot action and a scoped machine key — see "Resolver Configuration" below.

## Block Model

All filtering policy lives on **blocks**, stored in `sdb_scheduled_blocks`. Every device has one **always-on block** (auto-created on device creation, `sdb_is_always_on = true`) plus zero or more **scheduled blocks** with time windows. A block is "active" if it is always-on, or if the current time falls within its schedule.

Each block has three kinds of rules, stored in sibling tables:

| Rule Type | Table | What it does | Example |
|---|---|---|---|
| **Category filters** | `sbf_scheduled_block_filters` | Block/allow a curated category from the blocklist | `filter_key='gambling', action=0` → block all gambling sites |
| **Service toggles** | `sbs_scheduled_block_services` | Block/allow a named service and all its domains | `service_key='reddit', action=0` → block Reddit |
| **Custom domain rules** | `sbr_scheduled_block_rules` | Block/allow one specific hostname | `hostname='youtube.com', action=1` → allow YouTube |

Action: `0` = block, `1` = allow. Allow rules override blocks of the same domain during the block's active window.

### SafeSearch and SafeYouTube

SafeSearch (forces safe variants of Google/Bing/DuckDuckGo) and SafeYouTube (Restricted Mode) are triggered by filter rows with `filter_key='safesearch'` or `filter_key='safeyoutube'` on any currently-active block. The resolver rewrites the DNS response to a CNAME rather than blocking.

## Tier Gating

Three subscription tiers, set via `sbt_subscription_tiers.sbt_features` JSON on each tier:

| Feature key | Basic | Premium | Pro |
|---|---|---|---|
| `scrolldaddy_max_devices` | 1 | 3 | 10 |
| `scrolldaddy_custom_rules` | false | true | true |
| `scrolldaddy_advanced_filters` | false | true | true |
| `scrolldaddy_max_scheduled_blocks` | 0 | 2 | 100 |

**`scrolldaddy_custom_rules`** gates the ability to add/edit custom domain rules (the `sbr_*` table) in any block. The Custom Domain Rules section of the block editor is locked with an upsell prompt for free users.

**`scrolldaddy_advanced_filters`** gates the "advanced" filter category rows (malware, phishing, fake news: `ScrollDaddyHelper::getRestrictedFilters()`, which the editor, the catalog and the save all follow). Category filters at the general level (ads, social, gambling, adult, drugs, etc.) are **not gated** — see below.

**`scrolldaddy_max_scheduled_blocks`** counts only scheduled blocks (`sdb_is_always_on = false`). The always-on block is exempt — it always exists, one per device.

**Whose plan.** A device follows its owner's plan, whoever is signed in: staff who edit a member's device get the member's limits and features, not their own. A check about an existing device asks `getUserFeature()` for `sdd_usr_user_id`; only making a new device asks the signed-in user's plan.

### Free-tier principle

Content-category filtering on the always-on block is intentionally ungated. ScrollDaddy's free tier supports people who need full-time category blocking (especially adult content) as a recovery aid — putting that behind a paywall is off-limits. See `specs/implemented/scrolldaddy_unified_blocks.md` for the full rationale.

## The Sunday Lock

A member may set a device so that it can be loosened only on Sundays (`sdd_allow_device_edits` off; "Only on Sundays" on the device page). `SdDevice::are_filters_editable()` says whether the lock is open: always with the setting on, on Sunday in the device's time zone, and for 24 hours after the device is created or activated.

While it is closed the device can be made stricter and not looser. `DeviceLock` (`includes/DeviceLock.php`) is the one place that decides. Every action that changes a device, a schedule or a rule calls `DeviceLock::refuses()` with what it touches, before and after, ahead of any write, so the web and the API get one answer:

| Refused while the lock is closed | Always allowed |
|---|---|
| Adding an Allow rule, setting a category or service to Allow | Adding a Block rule, blocking a category or service |
| Deleting a Block rule, taking a blocked category or service away | Deleting an Allow rule, taking an Allow away |
| Deleting a schedule, or changing its days or times so that it runs in fewer hours | Adding a schedule that only blocks |
| Giving a schedule more hours while it has an Allow in it | Giving a schedule that only blocks more hours |
| Deleting or deactivating the device, changing its time zone, switching the lock off | Renaming the device, switching the lock on |

A change that is partly looser is refused whole, with `DeviceLock::MESSAGE`. The pages ask `DeviceLock` too, and leave out or disable what would be refused. The lock holds the device's own member: staff who may write another member's device are not held, and neither is a plan that ends. A new action that can loosen a device must ask it as well.

## Editor UI

A single editor (`views/profile/scheduled_block_edit.php`) serves both always-on and scheduled blocks, with two render modes branching on `sdb_is_always_on`.

**Always-on mode** — the baseline policy. Page title reads "Always-On Rules", name is fixed, schedule controls are hidden. Each category renders as a binary `Block | Allow` segmented radio. The form submits `'0'` for Block (writes/keeps an `action=0` row) and the empty string for Allow (deletes any existing row). **Critical:** "Allow" must mean "no row," not an explicit `action=1` row, because the resolver merge (`resolver.go:183-239`) unions `AllowKeys` from every active block to delete categories from the effective block set — an explicit allow row on always-on would silently erase a `Block` override on a scheduled block. The resolver default (no row → not blocked) gives free Allow on the baseline.

**Scheduled mode** — an overrides list against the always-on baseline. Existing overrides render as one row each (category label + `Block | Allow` segmented radio + Remove button). A scheduled block needs at least one day, a start time and an end time, and the two times must differ (one that starts and ends at the same time runs for no time at all, here and on the DNS servers; a whole day is 12:00 AM to 11:59 PM): any other save is refused, on the web and through the API, and the page keeps what was typed. The page of a new schedule has no time chosen. Adding an override uses an inline `<select>`-into-list picker at the bottom (a category dropdown with `<optgroup>`s mirroring the always-on grouping, plus a `Block | Allow` action dropdown and an "Add override" button). Categories already overridden are filtered out of the picker. Empty list shows a muted "No overrides — this schedule uses your always-on rules" placeholder.

**What a save removes** — the page draws controls only for the categories the member's plan has (`ScrollDaddyHelper::$editor_groups`: the general set is on every plan, the advanced set follows `ScrollDaddyHelper::hasAdvancedFilters()`), and what it does not draw is not sent. `scheduled_block_edit_logic.php` asks the same function: a category that was not sent loses its rule only where the page could have edited it, and every other rule stays, including one for a category the editor never shows. A category sent as the empty string loses its rule. `SdScheduledBlock::rules_if_saved()` is that reading: the lock is asked about its answer, and `save_rules()` writes it.

**Tier downgrade behavior** (option C): when a user with existing advanced-filter overrides (malware, fakenews, typo — the `advanced` set of `ScrollDaddyHelper::$editor_groups`) loses `scrolldaddy_advanced_filters`, the rows render in the override list with a **disabled** segmented radio (cannot edit action) but a **working** Remove button. Remove appends `<input name="remove_advanced_keys[]">` to the form so `scheduled_block_edit_logic.php` can explicitly delete the row. The picker excludes advanced filters for downgraded users, so they can't add new ones.

Custom domain rules render at the bottom of the editor with inline add/delete via the `dns_filtering/block_rule_add` and `dns_filtering/block_rule_delete` API actions, decoupled from the main save button — adding rules is iterative, while category toggles are set-and-forget.

## Device Creation

`SdDevice::createDevice()` automatically calls `SdScheduledBlock::getOrCreateAlwaysOnBlock($device_id)` after saving the device, ensuring every device has its always-on block available for policy edits on first page load.

## API Surface

The plugin exposes its logic layer as REST API actions under the `dns_filtering/` namespace (`POST /api/v1/action/dns_filtering/{action}`) — the surface the ScrollDaddy mobile apps are written against. All actions are sessioned; every tier gate and ownership check runs server-side exactly as on the web, because both surfaces call the same logic functions.

| Action | Purpose |
|---|---|
| `devices` | List devices; each entry includes `doh_url`, `dot_hostname`, a per-block summary, `last_seen`, and the hard-block hostname list |
| `device_edit` | Create a device (omit `device_id`) or edit one; `scrolldaddy_max_devices` gate |
| `device_delete` | Permanently delete a device (`device_id`, `confirm=1`) |
| `device_soft_delete` | Deactivate a device |
| `block_list` | All blocks for one owned device, full contents |
| `scheduled_block_edit` | Read one block (no `action` key) or save/delete with the web editor's submit semantics (`action=edit` / `action=delete`) |
| `block_rule_add` | Add a custom domain rule (`block_id` or `device_id`, `hostname`, `action`, optional `hard_block`); `scrolldaddy_custom_rules` gate |
| `block_rule_delete` | Delete a custom domain rule (`rule_id`) |
| `block_filter_set` | Set/clear one filter or service toggle (save-on-change editors) |
| `catalog` | Filter/service catalog with `advanced` flags; static per deployment — cache client-side |
| `account_summary` | Tier name, the five `scrolldaddy_*` feature flags, device count vs. limit |
| `querylog` | Fetch a device's query log from the DNS server (Query log, below) |
| `purge_querylog` | Truncate a device's query log (Query log, below) |
| `test_domain` | Test one domain against a device's filter |
| `scan_url` | Fetch a page and test its external domains; heavy (seconds). SSRF-guarded — see below |

The site's own pages call the same actions, with the browser-session credential.

`scan_url` fetches the page with the platform's [SafeHttpClient](../../../docs/safe_http_client.md), with `allowed_ports => null` so the page scanner can reach dev sites on non-standard ports: every hop is checked and pinned, and the first 5 MB of the page (unpacked) are read, never more. What a page names is a stranger's text, so only plain host names go into the answer (`UrlSafetyValidator::isPlainHostName()`).

### Query log

A device's query log lists every site it looked up, so it is guarded more tightly than the device's own row:

- **Reading it** takes the device's owner, or staff at `restricted:read` (level 8), as for another person's messages. `SdDevice::can_read_log()` is that rule, and anything that shows the log asks it. Staff at levels 6 and 7 see the device and its rules, not the log.
- **Emptying it** takes the owner, or staff who may change the device (`personal:write`, level 8). Each time is written to the event log as `dns_query_log_erase`: who did it (the administrator, when one is logged in as the member), and in the note `user=` and `device=` for whose log it was. The row is written before the DNS server is asked and marked successful when it confirms, so an emptied log always has its row.

### Hard-block rules

`sbr_hard_block` on `sbr_scheduled_block_rules` marks a custom rule for **connection-level enforcement by the client apps' tunnel/VPN layers. The DNS resolver ignores the column** — DNS-level behavior is identical with or without it.

- Settable only on **block**-action rules belonging to the device's **always-on block** (`block_rule_add` rejects it elsewhere). The tunnel syncs a static hostname list with no scheduler, so a hard-block rule on a time-windowed block would be enforced 24/7 at the connection level while staying scheduled at the DNS level. Restricting it to the always-on block keeps "hard block" meaning "always blocked, at both layers."
- Rides the `scrolldaddy_custom_rules` tier gate — no separate feature flag.
- Device API responses (`devices`, `block_list`) include `hard_block_hostnames`: the de-duplicated active, block-action, hard-block hostnames on the always-on block (`ScrollDaddyHelper::getHardBlockHostnames()`) — the list apps sync into their tunnel extensions.
- The web editor does not expose the flag; it is app-driven.

## Config Delivery Channels

A device is filtered once it queries the resolver by its UID. That UID reaches
the device two ways, both pointing at the same per-device DoH/DoT endpoints
(`https://{dns_host}/resolve/{resolver_uid}`):

- **Configuration profile (`.mobileconfig`)** — `logic/mobileconfig_logic.php`
  emits a downloadable profile the user installs from the web devices page.
  This is the path for laptops, other phones, and any device the app doesn't
  run on.
- **Native app (`NEDNSSettingsManager`)** — the ScrollDaddy iOS app
  (`ios/scrolldaddy-ios`, on JoineryDNSFilterKit) saves the same DoH URL
  directly as a system encrypted-DNS configuration on the phone it runs on — no
  download, no copy/paste. It reads the URL from the `devices` action's
  `doh_url` (the identical string the `.mobileconfig` generator emits) and,
  after a one-time OS enable, applies every later change (new UID, server
  switch) silently. See `docs/mobile_apps.md` § JoineryDNSFilterKit and
  `specs/implemented/scrolldaddy_ios_app.md`.
- **Native app (`VpnService`)** — the ScrollDaddy Android app
  (`android/scrolldaddy-android`, on `joinery-android-dnsfilter`) runs a local
  `VpnService` that claims only DNS traffic and forwards every query to the same
  per-device `doh_url` from the `devices` action. Consent is a single in-app
  dialog — no Settings trip. Uninstalling or stopping the service restores
  the device's original DNS automatically. See `docs/mobile_apps.md`
  § JoineryDNSFilterKit and `specs/implemented/scrolldaddy_android_app.md`.
- **Private DNS (DoT)** — Android 9+ carries a system-wide encrypted-DNS
  setting, and the resolver identifies devices by DoT SNI subdomain
  (`{resolver_uid}.{dns_host}`, the `dot_hostname` field). Apps can't set Private
  DNS programmatically, so this is a manual path: a user who needs their VPN
  slot for something else (Tailscale, a work VPN) types the `dot_hostname` into
  Settings → Private DNS. Same policy, no VpnService.

All channels are pure delivery of the same server-side policy; the resolver
behaves identically regardless of how the UID reached the device.

## DNS Resolver Flow

The DNS program (`provisioning/dns-server/`) asks each site for its snapshot every `SCD_RELOAD_INTERVAL` seconds (60 by default), sending the version it already holds; an unchanged site answers with one small reply (`internal/source`). It downloads the category blocklists the snapshot names itself, one URL at a time, whenever a list is missing or older than `SCD_BLOCKLIST_REFRESH_HOURS` (24 by default), trying the list's mirrors in order when its own address fails; a list that fails to download or parses to too few domains keeps its previous copy, and a category given new URLs keeps its old lists until every new URL has loaded once. Every good snapshot and list is written to `/var/lib/scrolldaddy/cache/` and read back at startup, so a restarted server filters from its first query even while a site is unreachable (`/health` then answers 200 `stale`). On each DNS query:

1. Identify the device from its resolver UID (unique per device, embedded in DoH/DoT URL or set in the config profile).
2. Iterate the device's blocks. For each block, check `isBlockActive()` — always-on short-circuits to `true`, scheduled blocks evaluate the current time against their schedule + timezone.
3. Merge policy from all active blocks into effective sets: categories to block, domains to block, domains to allow, SafeSearch trigger, SafeYouTube trigger.
4. Apply precedence: allow rules > block rules > category blocklist > upstream DNS.

Implementation: `internal/resolver/resolver.go:Resolve()` handles the merge; `internal/source/source.go` keeps the cache filled from the sites and the lists.

### Resolver Configuration

The resolver is brand-neutral and can serve multiple Joinery deployments simultaneously; it unions their snapshots in memory. Device resolver UIDs are 128-bit random values and are globally unique across deployments, so the union is collision-free.

Each site is one `SCD_JOINERY_SITES` entry, comma-separated, in the form `{base URL}|{public key}|{secret}`:
```
SCD_JOINERY_SITES=https://scrolldaddy.app|public_…|secret_…,https://networksentry.example|public_…|secret_…
```
The entry is shown once, when the key is issued on that site's **DNS server access** panel (below). The base must be an `https://` origin with no path, and each site may be listed once. Nothing reads a site's database from another machine: a site's PostgreSQL answers only its own host.

Setting a server up, how it updates itself, its files, endpoints and troubleshooting: [DNS servers](dns_servers.md).

### Resolver snapshot and DNS server access

`POST /api/v1/action/dns_filtering/resolver_snapshot` (`logic/resolver_snapshot_logic.php`) answers with everything a DNS server needs to filter this site's devices:

- `devices`: `id`, `uid`, `timezone`, `log_queries` — active, undeleted, with a resolver UID;
- `blocks`: `id`, `device_id`, `name`, `always_on`, `start`, `end`, `days`, `timezone`, and `filters`, `services` and `domains` lists of `{key, action}` — active, undeleted blocks; domain rules active only;
- `blocklist_sources`: the category → URL list, each URL's mirrors where it has any, and the skip list from `blocklist_sources.json` (`BlocklistSources`), which the DNS servers download and parse themselves;
- `version`: sha256 of the canonical JSON of those three, and `generated_at`.

A caller sends the `if_version` it holds; when it still matches, the answer is `{version, unchanged: true}`.

Only a machine key scoped to this action can call it (`requires_scoped_key`; see `docs/api.md` § Scoped machine keys). The **DNS server access** panel under the plugin's settings (`includes/settings_actions.php`) mints one per configured server through `resolver_key_issue` and ends it through `resolver_key_revoke` (`DnsResolverAccess`):

- the key is read-only, scoped to `dns_filtering/resolver_snapshot`, and restricted to the server's addresses: its IPv4 (`dns_filtering_dns_server_ip` / `dns_filtering_dns_secondary_server_ip`) and, when set, its IPv6 (`dns_filtering_dns_server_ipv6` / `dns_filtering_dns_secondary_server_ipv6`), copied when the key is minted. The site sees the server from whichever family its connection used, so a dual-stack server needs both. Each setting must hold an address of its own family, and the panel flags a key whose addresses no longer match the settings (compared as addresses, in any order or spelling). The servers' fetch command is unchanged by this;
- the secret is shown once, as the server's `SCD_JOINERY_SITES` entry for this site (`{base URL}|{public key}|{secret}`); issuing again replaces the key, which is how a key is rotated;
- the key belongs to the admin who issued it. Its scope confines it to the snapshot action, which needs no permission level, so the owner's role and password do not affect it. `User` refuses to delete an account that owns a live scoped key, so the owner cannot be removed out from under the servers: the key is revoked, or re-issued by another admin, first;
- the key ids are kept in `dns_filtering_resolver_key_primary` and `dns_filtering_resolver_key_secondary`.

## Key Files

- **Data model:** `plugins/dns_filtering/data/scheduled_blocks_class.php`, `scheduled_block_filters_class.php`, `scheduled_block_services_class.php`, `scheduled_block_rules_class.php`, `devices_class.php`, `device_backups_class.php`
- **UI:** `plugins/dns_filtering/views/profile/scheduled_block_edit.php`, `devices.php`
- **Business logic:** `plugins/dns_filtering/logic/` — page logic (`scheduled_block_edit_logic.php`, `devices_logic.php`, …) plus the API action logic (`block_rule_add_logic.php`, `scan_url_logic.php`, `catalog_logic.php`, …)
- **API actions:** `POST /api/v1/action/dns_filtering/{scan_url|test_domain|purge_querylog|block_rule_add|block_rule_delete|block_filter_set}` — the editor's page JS calls these with the browser-session credential; each has a `_logic_descriptor()` on its logic file
- **Resolver snapshot & keys:** `plugins/dns_filtering/logic/resolver_snapshot_logic.php`, `resolver_key_issue_logic.php`, `resolver_key_revoke_logic.php`, `includes/DnsResolverAccess.php`, `includes/settings_actions.php`
- **Blocklist sources:** `plugins/dns_filtering/blocklist_sources.json`, read by `includes/BlocklistSources.php`: `categories` (category → URLs), `mirrors` (URL → the other addresses that serve the same list), `skip_domains` (names never blocked)
- **Sunday lock:** `plugins/dns_filtering/includes/DeviceLock.php`
- **Category list & API exports:** `plugins/dns_filtering/includes/ScrollDaddyHelper.php` (`$filters`, `$services`, `exportDevice()`, `exportBlock()`, `getHardBlockHostnames()`)
- **DNS server programs:** `plugins/dns_filtering/provisioning/` — `dns-server/` (the DNS program, Go), `caddy/` (its Caddy), `install_dns_server.sh`, `dns_server_update.sh`; built at publish by `includes/DnsServerPublisher.php` and `includes/DnsCaddyPublisher.php`

## Marketing Infrastructure

### Page head metadata

The scrolldaddy plugin's `PublicPage.php` no longer overrides `global_includes_top()` or emits its own Open Graph / meta-description block. Per-page SEO/OG/Twitter Card tags come from `$hoptions` populated by each view and rendered by the platform-level `PublicPageBase::global_includes_top()`. See `docs/seo_metadata.md` for the canonical pattern.

### `?coupon=CODE` auto-apply

A marketing URL like `https://scrolldaddy.app/?coupon=PH2026` captures the code to the session, validates it, and applies it automatically to the next cart. The capture lives on `SessionControl` (alongside UTM capture — it's the same pattern: URL → session stickiness → attribution log): `capture_marketing_coupon()`, `apply_pending_coupon_to_cart($cart)`, and `get_pending_coupon_flash()`. The hook is in `RouteHelper::processRoutes()` gated behind `isset($_GET['coupon'])`. Pricing and cart views show a brief "Coupon X will be applied at checkout" flash when the code is valid. Invalid/expired codes fail silently (campaigns outlive coupons) but are still logged as `TYPE_COUPON_ATTEMPT` rows for diagnostics.

### UTM attribution

UTM capture runs on every public page view via `SessionControl::save_visitor_event()`. The first touch is sticky on `$_SESSION['utm_*']`, and any conversion event fired later in the session reads back from there — so `PURCHASE`, `SIGNUP`, and `LIST_SIGNUP` rows are all attributed to the original source without needing to join the visitor history back together.

### Conversion events + attribution reports

Cart-add, checkout-start, purchase, signup, and list-signup events write to `vse_visitor_events` with a `vse_ref_type` / `vse_ref_id` pair pointing at the canonical entity (order/user/mailing_list). See `docs/analytics.md` for the full event catalog and the Attribution admin page at `/admin/admin_analytics_attribution`.
