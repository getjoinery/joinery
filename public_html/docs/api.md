# REST API Documentation

## Overview

The Joinery platform provides a REST API for programmatic access to data and operations.

- **Base URL:** `https://{site-domain}/api/v1/`
- **Format:** JSON (all requests and responses)
- **Methods:** GET (read), POST (create), PUT (update), DELETE (soft delete)
- **HTTPS Required:** All requests must use HTTPS

## Architecture

Every API request flows through the front controller (`api/apiv1.php`), which runs transport preconditions (HTTPS, CORS, rate limits, client-version handshake), establishes the caller's identity once, then routes to a handler:

```
api/apiv1.php
  ├─ transport preconditions (HTTPS, CORS, rate limits, version handshake)
  ├─ $principal = ApiAuth::authenticate($headers, $source_ip)   → key + user, or 4xx
  └─ route by URL:
       /{Class}, /{Class}s   → CRUD      → ApiAuth::authorize([capability]) → model authenticate_read/write
       /action/*, /form/*    → ApiLogicEndpoint → ApiAuth::authorize([capability]) → run logic / build form
       /management/*         → ManagementApiRouter → ApiAuth::authorize([machine + superadmin])
       /auth/*               → ApiAuthEndpoint (thin shell) → ApiAuth::attemptLogin / revokeSessionKey
       /app/*                → ApiAppEndpoint → app navigation routing table (session keys only)
```

The whole security boundary lives in **one class, `ApiAuth`** (`includes/ApiAuth.php`):

| Method | Responsibility |
|--------|----------------|
| `authenticate($headers, $source_ip)` | Resolve + validate the API key, load its user, return the principal (or exit 4xx). The single authentication path for every request. |
| `authorize($contract, $api_entry, $user_permission, $label)` | The one authorization decision point. `$contract` is a small array — `capability` (`read`/`write`/`delete`), optional `requires_machine_key`, `min_user_permission`. Called by the CRUD verbs, the logic endpoint, and the management router. |
| `attemptLogin()` / `revokeSessionKey()` | Credential-lifecycle decisions that the thin `ApiAuthEndpoint` (the `/auth/*` HTTP shell) delegates to. |

The handler classes around it are **dispatch, not auth**: `ApiLogicEndpoint` runs an action's two faces (POST execute, GET form definition), and `ManagementApiRouter` resolves management-node handler files. They *consume* the principal and *call* `authorize()` — they don't make auth decisions themselves. See [Two authorization axes](#two-authorization-axes) for the `apk_permission`/`usr_permission` distinction and the declarative `auth` block.

## Contract

This section pins what clients — including store-shipped app binaries — may rely on. Everything here is frozen for `/api/v1`; a change to any of it goes through the client-version handshake (426 `UpgradeRequired`), never silently.

### Response envelope

Every response is a JSON object carrying `api_version: "1.0"`. Success and error envelopes are distinguished by their keys:

**Success:**

| Key | Type | Present |
|-----|------|---------|
| `api_version` | string `"1.0"` | always |
| `success_message` | string (may be `""`) | always |
| `data` | object, or array for collection reads | always |
| `redirect` | string path | actions only, when the web flow would have redirected |
| `num_results`, `page`, `numperpage` | integer | collection reads only |
| `notices` | object | only when the account behind the credential has something to be told. `recovery_pending` (`wait_id`, `until`, `removes_authenticator_app`): a [DNS account recovery](account_security.md#dns-account-recovery) of the account is waiting; the `dns_recovery_status` action reads it and, with `action=cancel`, stops it |

**Error (HTTP status ≥ 400):**

| Key | Type | Present |
|-----|------|---------|
| `api_version` | string `"1.0"` | always |
| `errortype` | string from the vocabulary below | always |
| `error` | string — the human-readable message itself, no prefix or decoration | always |
| `data` | object (usually empty; may carry action-specific detail) | always |
| `validation_errors` | object: field name → message | `ValidationError` only |
| `error_ref` | object `{id, hash, report_url}` | when the request recorded an error (see [Error references](#error-references)) |

The `errortype` vocabulary is closed: `AuthenticationError`, `TransactionError`, `ActionError`, `ValidationError`, `SecurityError`, `UpgradeRequired`, `RateLimitError`, `NotFound`, `RequestTooLarge`, `RequestBodyIncomplete`, `VaultLocked`, `ServerError`. Clients branch on `errortype` plus HTTP status (tables under [Error Handling](#error-handling)); the `error` string is for display and logs, never for matching.

### Pagination

Collection reads accept `page` (0-based), `numperpage`, `sort` (column name), `sdirection` (`ASC`/`DESC`) as query parameters and respond with integer `num_results` (total rows matching the query, after owner-scoping), `page`, and `numperpage` alongside the `data` array. There is no cursor form; `num_results` with `page * numperpage` is the whole model.

**`numperpage` defaults to 3, and is at most 200** (a larger value reads as 200; the answer's
`numperpage` says which was used). A page that lists a whole small collection must pass it explicitly — relying on the default silently truncates the list at three rows, and the caller cannot tell a short page from a complete one without reading `num_results`.

`sort` must name a declared column of the model being read; anything else is a `400`. A sort column is an identifier, which SQL cannot bind as a parameter, so it is validated against `$field_specifications` rather than escaped. The bare column name works too — the table prefix is inferred (`sort=user_id` and `sort=usr_user_id` are equivalent on `Users`). Sorting by an expression is not supported. A column no answer shows (one the unreadable floor covers, below) cannot be sorted or filtered on either: either is a `400`, since matching on a secret tests a guess of it and ordering by one tells its order.

### Timestamps

Timestamps are strings in **UTC**, formatted `YYYY-MM-DD HH:MM:SS` — space separator, seconds precision, no fractional seconds, no timezone suffix. Clients parse them as UTC. An unset timestamp is `null`, never `""` or a zero date. Producing code uses `LibraryFunctions::api_timestamp()` (payloads assembled by hand) or inherits the format from `export_for_api()` (CRUD reads).

### Naming and types

- All payload keys are `snake_case`.
- CRUD `data` keys are the model's column names (prefixed, e.g. `usr_first_name`) plus the model's declared `$api_derived_fields`; action `data` keys are friendly names documented per action.
- Booleans are JSON `true`/`false` and counts are JSON numbers — not `"1"`/`"0"` strings. Payload-building code casts at the boundary.
- Strings are plain text, not HTML. (A few legacy page-oriented action payloads still carry HTML fragments — see the caveat below — but no new payload may.)

### Idempotent writes

A mutating action request may carry an `Idempotency-Key` header (hyphen form, like the client headers) — any string unique per logical operation; a UUIDv4 is the obvious choice. The server guarantees the action **executes at most once per key**:

- The first request with a key executes normally; its response (status + body) is stored for 24 hours.
- A retry with the same key and same body receives the stored response verbatim, without re-executing — safe to fire blindly after a timeout or lost response.
- The same key with a different body or different action is a client bug and gets **409** `ActionError`, with `data.reason` set to `idempotency_key_reused`; so does a retry that arrives while the original is still executing. The key check answers before boundary validation, so the 409 wins even when the mismatched body would also fail validation. Read the marker rather than the message: this refusal cannot improve on a retry, so a client that keeps trying will keep failing, and the only ways out are to send the body the key was spent on or to re-issue the operation under a fresh key.
- No header → no idempotency behavior; the request is processed exactly as always.

Keys are scoped per credential (API key, or user for browser sessions), so key strings never collide across callers, and both credential types behave identically. Sessionless actions (`register`, password resets) have no credential to scope to and ignore the header. The replayed body is a snapshot of the original outcome — a retried `cart` add returns the cart as it looked at execution time. Client convention: attach the header in the networking layer for every mutating action call, generating a fresh key per logical operation and reusing it only for retries of that operation. A request body has to be reproducible byte for byte to be retried under its key, which is worth checking when any part of it is encrypted: sealing draws a fresh nonce each time, so a body built afresh per attempt is a different body. Build it once and keep it with the operation.

Stored outcomes live in `aik_api_idempotency_keys` (the raw key is never stored, only its SHA-256) and are purged past the 24-hour window by the **Purge Idempotency Keys** scheduled task.

**Responses built from protected content are stored encrypted.** When the request that produced the response opened Sealed Vault content — reading mail on a protected domain, a protected chat turn — the cached body is sealed to that owner (`docs/sealed_vault.md` § The hot-turn rule) rather than cached in the clear. Three consequences for a client:

- A retry made while the owner's vault is unlocked replays the body exactly as always. Nothing changes.
- A retry made while it is locked, or after a request that involved more than one owner's protected content, gets **409** `ActionError` with *the original response for this Idempotency-Key is not retained*. The action was **not** repeated — duplicate suppression is intact. Retry while the owner's vault is unlocked, re-issue the operation under a fresh key, or query the resource for the outcome.
- Retention is unchanged: sealed rows expire on the same `idempotency_key_retention_hours` window as any other.

### Locked state (sealed mailboxes)

Mailbox actions over a protected (Private) domain follow the
locked-state contract (`plugins/mailbox/docs/overview.md` § Security levels):
they return **cleartext metadata plus a `locked` flag**, never an error, so a
client renders sealed placeholders and triggers the native unlock ceremony
rather than a failure state.

- `mailbox/thread_list` and `mailbox/thread` include `locked: true` when any row
  in the payload is sealed-and-unreadable (a locked window or a relay-sealed
  pending-parse row). Threading, unread, labels, folders, times, and sizes stay
  populated; sender/subject/body render a neutral placeholder.
- `mailbox/mailboxes` carries each mailbox's `security_level`, its
  `protection_addons` (the names of the domain's add-ons in force, as the picker
  words them — "Seal at the relay", "Only send while I'm signed in", or "Only
  send while I'm signed in (unfinished)" — shown beside the level), and
  current `locked` state for the switcher.
- `mailbox/send` returns `locked: true` instead of sending when a compose from
  a domain with send protection on has no open window — run the unlock ceremony, then resend.
- `mailbox/thread_action` (mark/star/delete) operates on cleartext metadata and
  keeps working while locked.
- `mailbox/message_timeline` (`message_id`, optional `refresh_delivery=1`)
  returns `{events, notes, locked}`: the lines it can read plus `locked: true`
  when header hops or sealed attempt fields were omitted — the panel shows what
  it has and offers the unlock. Each event is `{time, kind, title, detail,
  meta}` with `time` in UTC `Y-m-d H:i:s` or null for a timeless state line.

The CRUD surface follows the same contract. A single-object GET, PUT, POST or DELETE whose sealed
content nobody present can open answers **423 `VaultLocked`** — the record
exists and the caller may read it, so "unlock and retry" is actionable. A
**collection GET** includes such a row rather than omitting it: its sealed
fields are null, its plain columns populated, and it carries
`content_locked: true` so the client renders its locked placeholder.

The unlock ceremony is the platform passkey `vault-kek` derivation over
`/api/v1` (`vault_unlock_options` → `vault_unlock_passkey`), opening the same
server-side window. **`vault_heartbeat`** keeps that window alive: the site-wide
presence beacon (`assets/js/vault-presence.js`, included on every page for
signed-in users) posts it on a ~25s interval while a window is open, so the
window survives navigation anywhere on Joinery; it returns `{"alive": false}`
once no window is open (the client then stops). The window also ends on explicit
`vault_lock`, session end, network-identity change, and the per-level
idle/absolute caps.

### What is *not* contract

An action's `data` is contract only where its keys are documented (in this file or the owning plugin's docs). Several actions serve web pages first and return their page variables — live PHP objects that JSON-serialize as `{"key": N}` husks. Those husks, and any undocumented key, carry no compatibility promise; each action's payload becomes contract when it is documented as an API surface. The management namespace (`/api/v1/management/*`) is an internal management node consumed only by server_manager and is versioned with it, not with app clients.

## Authentication

Key-authenticated requests use the same two custom headers:

```
public-key: {your_public_key}
secret-key: {your_secret_key}
```

Send them with hyphens. The server also accepts `public_key` / `secret_key`, but Apache drops header names containing underscores before they reach PHP-FPM, so on a site served that way the underscore spelling arrives as no key at all.

There is one auth story with **four credentials**: three key types, distinguished by `apk_type` in the shared `apk_api_keys` table, plus the browser session for page JavaScript. Key headers always take precedence — the browser-session path only runs when a request carries no key headers.

| | Machine keys (`machine`) | Session keys (`session`) | App credentials (`app_password`) | Browser session |
|---|---|---|---|---|
| Sent as | Key headers | Key headers | The app-access headers (`X-Joinery-App-Secret`, `X-Joinery-App-Username`), relayed by the program's gateway | Web session cookie + `X-Joinery-Csrf` header |
| Provisioned by | An administrator via **Admin > API Keys** | The user, via `POST /api/v1/auth/login` or by approving a computer's link code ([less reach](#a-linked-computers-key)) | The person, through `app_password_create` (browser session + step-up), for one declared purpose and one named device | Logging in on the website; the page emits the CSRF token as a `<meta name="joinery-api-csrf">` tag |
| Identity | The user account the admin attached | The user who logged in | The person who made it | The web session's user, exactly as pages see it (login-as included) |
| Secret hashing | Slow hash (phpass) — appropriate for admin-chosen secrets | SHA-256 — the secret is a random 256-bit value, so a slow KDF buys nothing and would cost on every request | SHA-256, as session keys | n/a — the token is compared constant-time against the session's stored value |
| Permission | Chosen by the admin (1–4) | Always 4; per-record authorization (the owner, else the model's class level — see [Per-record authorization](#per-record-authorization)) is the effective gate | Its purpose: only actions declaring that `app_purpose` | Same as a session key: full capability (4); the user's role and per-record authorization are the effective gates |
| Expiry | Optional, set by the admin | Always set, from the `api_session_key_lifetime_days` setting (default 365) | None; it ends when its purpose's plugin is deactivated | The web session's lifetime |
| Revocation | Admin API Keys page | `auth/logout`, the profile **App Sessions** page, the admin API Keys page (type filter), and automatically on password change | `app_credential_revoke`, the profile **App Sessions** page and the purpose's own page, and automatically on password change | Website `/logout` (the API `auth/logout` refuses browser sessions) |
| Management API | Allowed (with superadmin owner) | **Never** | **Never** | **Never** |

Four channels are not keys at all and do not appear in that table. The **server rollout channel**, `/api/v1/rollout/{script,hello,bundle,agent,secret,born,failed}`, is how a server this site creates with a first-boot script (a mail relay, say), or one its owner brings and runs one command on, fetches what it needs and reports that it is ready; its credential is the run's one-time token in `X-Joinery-Rollout-Token`, the report and the one-time secret are taken only from the server's own address, and the payload adds its own checks (a relay's report is signed by its identity key and believed only after a pinned ping answers). It is dispatched before key authentication, metered in its own bucket, and exists on every site. See [Server Rollouts](server_rollouts.md). The other is the **agent channel**. `/api/v1/agent/*` is how a managed node's Go agent takes work from its management node, and it authenticates with an Ed25519 signature over a canonical message rather than a shared secret — the plane stores only the node's public key, so it holds nothing that could act as the node. It is dispatched before key authentication, has its own rate limit (`api_agent_rate_limit_requests`, counted per node for a signed request and per address for the rest), and exists only where the `server_manager` plugin is active. See [Server Manager § The agent channel](../plugins/server_manager/docs/overview.md#the-agent-channel). The third is the **backup broker**, `/api/v1/broker/{begin,sign,finish,abort}`: a Managed node's backup run asks its management node for a signed link per write, with the token of the one broker run its job carries in `X-Joinery-Broker-Token`; it is dispatched before key authentication, metered in its own bucket, and exists only where the `server_manager` plugin is active. See [Server Manager § The backup broker](../plugins/server_manager/docs/overview.md#the-backup-broker). The fourth is the **strict script policy report channel**, `/api/v1/csp-report`, takes what a browser reports the strict script policy refused: a POST with no credential at all, dispatched before key authentication and metered in its own bucket (per network), on every site. See [Settings § The strict script policy](settings.md#the-strict-script-policy).

A password change revokes **all** of the user's session keys and app credentials (the lost-phone path), and ends the user's other browser sessions ([Account Security](account_security.md)); machine keys owned by the same user are untouched. Session keys are not IP-restricted — devices roam networks by design; the App Sessions view's device label and last-used time are the compensating visibility.

### Browser sessions (page JavaScript)

Page JavaScript calls `/api/v1` with the web session it already has — no key provisioning. The session's CSRF token reaches the page two ways: a `<meta name="joinery-api-csrf">` tag on signed-in pages, and the `joinery_api_csrf` mirror cookie on every response (signed-in or not). The cookie exists because anonymous pages can be served from the static page cache — shared HTML that must never embed a per-visitor token — while cookies are per-visitor regardless of how the HTML was produced. Validation always compares the header against the raw session value; the cookie is distribution, never the trust anchor.

Page JS never hand-rolls this transport. `assets/js/joinery-api.js` is loaded on every page (`PublicPageBase::global_includes_top()`) and exposes the single implementation:

```js
// Resolves with the success envelope's `data`; rejects with an Error carrying
// .status, .errorType, .data, .validationErrors and .errorRef on an error
// envelope or network failure. Logic-level soft failures the action returns
// inside `data` (e.g. {ok: false}) resolve.
const data = await joineryApi.post('contact_preferences', { ... });

// A notice that reports a failed call appends the "Report a problem" link:
// an <a> element when the error was recorded and the visitor is signed in,
// otherwise null.
const link = joineryApi.reportLink(err);
if (link) notice.appendChild(link);

// Takes an action's name, '{plugin}/{action}' for a plugin's, or an address
// under /api/v1/ (letters, digits, '_', '-' and '/'). Anything else is refused
// without a request:
await joineryApi.post('store/checkout_apply_coupon', { code: code });

// joineryApi.csrf() exposes the token read (cookie first — it tracks the
// CURRENT session, resynced on every response; the render-frozen meta tag is
// the fallback) for the rare non-JSON call, e.g. a multipart upload:
fetch(url, { method: 'POST', headers: { 'X-Joinery-Csrf': joineryApi.csrf() }, body: formData });
```

**An action is named in the script, never in the page.** A script that serves several actions keeps a fixed list of them, each with the fields it sends, and the page only says which one (`joineryApi.listed(list, name)` answers the action, or nothing when it is not on the list). The calendar grid, the slot picker, the search select, the image selector, the remote validation rule and the progress row (`ceremony-batch.js`) each hold such a list; a plugin with an action of its own for one of them, the progress row apart, adds it in its own script with the line the file gives. `tests/unit/page_scripts_fixed_actions_test.php` holds every script to it.

The session cookie proves who the visitor is; the header proves the call came from our own page (an attacker's page can read neither the meta tag nor the cookie). Missing or wrong token → 403 even with a valid cookie. The token is session-wide and distinct from FormWriter's per-form CSRF tokens.

**Stale-token recovery.** A page left open past server-side session expiry holds a token the server no longer knows, so the first call from it draws the 403. That failing request itself starts a fresh session — re-syncing the mirror cookie and restoring sign-in from the remember-me cookie — so on a 403 `AuthenticationError` the transport re-reads the cookie and, if the value changed, retries the request once with the new token. The idle-then-resume case heals invisibly; a genuine denial leaves the cookie unchanged and is surfaced without a retry. The refusal of a session that began with the request reads "Your session ended. Reload the page and try again.", which is what a page calling `fetch` on its own, without the transport's retry, shows. A request still arriving on a session id the site replaced within the last two minutes (a sign-in changes the id) is the one exception: the browser already holds the successor, so that request is refused with no session cookie and no mirror cookie (`SessionGuard::rotate()`, `SessionGuard::retired()`). A 401 after this on a page rendered for a signed-in visitor means the session is truly gone (no remember-me), and so does the no-credential 400 `AuthenticationError` such a page draws when its session cookie never arrived and there is no remember-me cookie either (a browser restart dropped the session while the tab stayed open). A page whose session cookie is missing but whose remember-me cookie is present sends its `X-Joinery-Csrf` header, so the server starts the session, restores the sign-in, and answers the 403 above; the retry then succeeds. In both signed-out cases: the transport marks the rejection `err.signedOut`, words it as signed out, and shows one notice at the top of the page with a **Sign in again** link to `/login?return=` the current page. A caller that shows its own error line uses `err.message` when `err.signedOut` is set.

**Guests (the anonymous principal).** A session with a valid CSRF proof but no signed-in user authenticates as the *anonymous principal*: same-origin page JS, no identity. It is denied 401 everywhere except actions whose descriptor declares `allow_guest` (see [Declaring endpoint authorization](#declaring-endpoint-authorization)) — every other route family (CRUD, forms, auth, app, management) refuses it outright. This is how session-state pages like guest checkout call the API: the logic runs without session simulation and sees the visitor's natural session, where state like the cart lives. Guest requests have no idempotency scope, so an `Idempotency-Key` header is ignored for them.

Mechanics worth knowing: the API *reads* the session and releases the session lock as soon as identity is resolved, so parallel page JS calls do not serialize; an action that must persist `$_SESSION` writes (the cart) declares `session_write` in its `auth` block, which re-opens the session for that action only. Browser-session requests carry no `client_app` headers, so client version minimums never apply to them; requests without any credential fail exactly as key-less requests always have.

**Forward rule:** new features expose their logic as API actions (`_logic_descriptor()` opt-in) and page JavaScript calls `/api/v1` with this credential. `/ajax/` is legacy — no new endpoints there; existing ones migrate opportunistically when touched.

**Provider webhooks are the one standing exception to the forward rule.** The rule exists because `/api/v1` authenticates with a session or API-key credential — and payment-provider webhooks can't carry one: they are machine-to-machine calls authenticated by payload signature (Stripe signature header, PayPal verification API, Apple signed JWS, Google OIDC bearer), with no session or CSRF. Provider webhooks therefore live in `plugins/store/ajax/` — `stripe_webhook.php`, `paypal_subscription_webhook.php`, `app_store_webhook.php`, `play_rtdn_webhook.php` — each verifying its signature before touching any state and using `WebhookLog` for idempotency. An event whose handling failed is answered 500 and is not counted as seen, so the provider sends it again.

### Key Properties

| Property | Description |
|----------|-------------|
| `public_key` | Public identifier sent in requests |
| `secret_key` | Secret, verified against a stored hash (scheme per key type, above) |
| `type` | `machine`, `session` or `app_password` |
| `is_active` | Key must be active to authenticate |
| `start_time` | If set, key is rejected before this time (UTC) |
| `expires_time` | If set, key is rejected after this time (UTC) |
| `last_used_time` | Updated by the auth path at most once per hour, or when the address changes |
| `last_used_ip` | The address the key was last used from (`inet`, IPv4 or IPv6), stamped beside `last_used_time` |
| `purpose` | An app credential's purpose (see [App credentials](#app-credentials)); null for machine and session keys |
| `reach` | How far a session key reaches: null is all its person reaches, `drive` is Drive alone (see [A linked computer's key](#a-linked-computers-key)). Set when the key is made; a save that changes it is refused |
| `ip_restriction` | Comma-separated allowed callers (optional, machine keys): addresses in any spelling, prefixes of either family (`198.51.100.0/24`, `2001:db8:abcd:1::/64`) or IPv4 wildcards (`104.23.*`), compared as addresses. An IPv6 caller moves inside its /64, so give it its /64; a dual-stack caller needs both families listed. The admin page refuses a malformed entry |
| `permission` | Access level (see Permission Levels below) |
| `scope` | Comma-separated entries (machine keys only; empty = unscoped): action names, and `Model:verb` record entries. A scoped key can do only what they name — see [Scoped machine keys](#scoped-machine-keys) |

A key also stops working while its owner's account is deleted or disabled. A disabled account's keys get 401 for as long as it stays disabled and work again if it is re-enabled; they are not revoked. The browser-session credential of a disabled or deleted account is refused 403 with the reason, since it names a known person rather than a missing session.

A machine account (`usr_is_machine`, see [Account Security](account_security.md#machine-accounts)) accepts only machine keys: a session key or app password it owns gets 401.

### A linked computer's key

A computer linked by its code ([Drive § Device linking](drive.md#device-linking)) never signed in: a person approved it on the website. Its key is a session key made by `ApiKey::CreateDriveKey()`, with `apk_reach` = `drive`, and opens Drive and nothing else of the account:

- the actions the Drive app calls, `ApiKey::DRIVE_ACTIONS`;
- `drive_upload/{token}`;
- `auth/session` and `auth/logout`;
- `vault_client_probe` for Drive's vault alone.

Inside those actions it has Drive's own files and nothing else: `drive_list` refuses it `view=source` and answers with no `other_sources` and no `site_storage`, and `drive_upload_init` and `drive_upload_complete` refuse it every [upload purpose](#uploading-something-that-is-not-a-drive-file) but Drive's. The bytes of a file the person has elsewhere on the site do not count as already stored for its uploads: it sends them.

`ApiAuth::refuseOutsideReach()` asks `ApiKey::reaches()` once in `apiv1.php`, before any route family runs, and answers 403 for the rest: records, forms, `app/*`, the web-session bridge, `device_key_enroll` and every other action. A reach no code knows opens nothing.

An action the Drive app gains is added to `DRIVE_ACTIONS`; where it can also give or take what is not Drive's, it asks `ApiKey::caller_reaches_beyond_drive()`, since `reaches()` sees the path alone. `tests/unit/linked_computer_reach_test.php` reads the names out of the app's source (`sync/`) and fails while the two differ. `ApiKey::CreateSessionKey()`, whose key has no such limit, is for a person's own sign-in alone.

### Scoped machine keys

A machine key that sits on another machine should be able to do one job and nothing else. `apk_scope` lists what a key may do, one entry per item, comma separated. Three kinds of entry:

| Entry | Example | Reaches |
|---|---|---|
| An action name | `dns_filtering/resolver_snapshot` | `POST /api/v1/action/{name}` for that action |
| A model and one verb | `EventRegistrant:read` | that model's record endpoints for that verb: `read` is `GET /{Class}/{id}` and `GET /{Class}s`, `create` is `POST`, `update` is `PUT`, `delete` is `DELETE` |
| A model, one verb, and `own` | `Order:read:own` | the same endpoints, for one member's own rows only. Only a sandboxed plugin's key carries one; its relay names the member in `X-Joinery-Sandbox-Viewer`, accepted only on such a key from this machine, and the request acts as that member. See [Sandboxed Plugins § Each member's own records](sandboxed_plugins.md#installing) |

A scoped key:

- does what its entries name, subject to the rest of each endpoint's contract (capability, user floor) and, on records, to per-record authorization as its owner. A key made on the API Keys page belongs to the admin who makes it, so it reaches every row of the models it names, as staff do;
- is refused 403 everywhere else: every other action, model and verb, forms, management, `auth/*`, `app/*`, `drive_upload` and the `GET /api/v1/actions` listing. The message names what the key lacked (`'Event:read' (read Event records)`, or the action) beside the scope it has, so the fix is one entry on a new key.

`ApiAuth::authorize()` makes the decision: action dispatch passes the action's name, and each record endpoint passes its model and verb as an argument of their own (never a contract key, so no descriptor can name a record). Forms and management pass neither, so no scope reaches them. Before any route family but action dispatch runs, `apiv1.php` calls `ApiAuth::refuseScopedKeyOutsideItsScope()`, which lets a key through only to a URL that is exactly a model its scope names (`Event`, or `Events` for the list), and only when that name is a model class on this site; that covers the families that never call `authorize()`. No model shares a name with a route family (`tests/unit/api_scoped_key_test.php` holds this). Sessionless actions (`requires_session: false`) run before authentication and never see a key; anyone may call them.

Only a machine key may be scoped. When a scope is set or changed, `ApiKey::save()` refuses one that names nothing and any entry that does not parse or whose model is not a model class here, naming it. A scope is not re-checked on later saves, so a key whose model has since gone (an uninstalled plugin's) can still be revoked.

**Making one.** An admin makes a scoped key on **Admin > API Keys > Add API key** by choosing "Only the actions and records chosen below": actions a machine key can call, and the exposed models for each verb. The key belongs to the admin who makes it and acts as them. Its permission is set to the lowest that lets every entry through the capability gate (`ApiKey::permission_for_scope()`), so it never contradicts the scope. A feature can also mint one for its own client (the dns_filtering plugin's DNS server access panel does).

**A scope is fixed for the key's life.** The edit page does not open a scoped key: what was handed out is what it can do, permission included. To change it, make a new key and delete the old one. An action whose descriptor later asks for more (a read action becoming a write) is then refused to a key made for the old one, until it is replaced.

Every key's `apk_permission` is one of 1 to 4 (`ApiKey::save()` refuses any other number) or empty, which the capability gate reads as read-only. Authentication stamps a key's last use with a targeted update, never a full save, so a stored row the model's validation would refuse still authenticates.

### App credentials

A program that cannot do a passkey sign-in — a mail app today — signs in with an **app credential**: one device, one purpose, revocable by the person. Two things are kept apart on purpose:

- **The purpose** — what the credential may do. A plugin declares it in its `plugin.json` under `appAccess` (`includes/AppAccess.php`):

  ```json
  "appAccess": {
      "mail": { "label": "Mail apps", "borrowsUnlock": true }
  }
  ```

  `label` is what the person sees. `linkPage` (a site path) makes it a purpose a program links itself: the program opens a device-link ceremony with `purpose` set (`POST /api/v1/auth/device_link`, [Drive § Device linking](drive.md#device-linking)), the person approves on that page, and the program collects the app password from the poll; such a purpose is never typed in, and `app_password_create` refuses it (`AppAccess::linkPage()`). `requiresSetting` names a declared setting that switches the purpose on: while it is off, no credential of the purpose is made, every one is refused, and none borrows a window (`AppAccess::isAvailable()`). `permission` says who may have one (a level or a `class:verb` such as `config:write`; any member without it), asked when a password is made and at every use (`AppAccess::mayHave()`). `borrowsUnlock` lets the credential read sealed content through a window it borrows from the person's website unlock ([Sealed Vault § Borrowed windows](sealed_vault.md#borrowed-windows)). A purpose two plugins claim is refused for both.
- **The kind** — how the program proves it is that device. The one kind is the **app password** (`apk_type = 'app_password'`), shown once as `jm-{public}-{secret}` and typed into the program. Browser sign-in (OAuth) would be a second kind in the same table, with the same purpose column.

Every rule is written against the purpose and the credential's `apk_api_keys` id, never against the kind; `tests/unit/app_access_kind_blind_test.php` fails if anything but `ApiKey`, `ApiAuth` and the mint/revoke logic names the kind.

- **Minting.** `POST /api/v1/action/app_password_create` `{purpose, device_name}`: browser session only, after a step-up (`requires_stepup` otherwise). An undeclared purpose, one with a `linkPage`, and an administrator in the account through **Log in as user** are refused. Answers the password once. A `linkPage` purpose is minted by its page's own approval action when a ceremony is approved.
- **Presenting.** The program speaks its own protocol to a gateway on this host, which calls the API over loopback with `X-Joinery-App-Username` (the name the program signed in as), `X-Joinery-App-Secret` (the password exactly as typed — `ApiAuth` resolves it; spaces and case are forgiven) and `X-Joinery-Client-Ip` (the program's address, believed only from loopback). An app credential sent in the ordinary key headers is refused.
- **Presenting it to a page of a plugin.** A program whose protocol the site speaks itself, on a route of a plugin, brings the password in that protocol (an address, a Bearer header). The page signs it in with `ApiAuth::authenticateProgram($password, $purpose)`, which makes the same checks and answers `refused` with the words to say, since how a refusal is written is the protocol's. A refusal is not held against the caller's address; its log rows (`app_program_auth`) are limited.
- **Reach.** It reaches only actions whose descriptor declares `'app_purpose' => '{purpose}'` (top level, beside `description`), and those actions admit nothing else — no browser session, session key, machine key, or credential of another purpose. Every other route family refuses it (`ApiAuth::refuseAppCredentialOutsideActions()`), including `auth/*` and the web-session bridge. `requires_person_credential` and `requires_browser_session` refuse it: an app credential cannot unlock, set up, rotate, approve a device or change a protection level.
- **Turning off.** A purpose stops being declared when its plugin is deactivated, and every credential of that purpose is refused from then on.
- **Revoking.** `POST /api/v1/action/app_credential_revoke` `{credential_id}` (browser session), any kind. Revoking ends the window the credential borrowed.

## Auth Endpoints

Session-key provisioning and lifecycle live under `/api/v1/auth/*`. HTTPS enforcement and both rate limiters apply to all of them.

### `POST /api/v1/auth/login` — unauthenticated

The one place passwords transit the API. Body (JSON or form):

| Field | Required | Description |
|-------|----------|-------------|
| `email` | Yes | The account's email or username (whatever the person signs in with) |
| `password` | Yes | Account password |
| `totp_code` | For an account that owes one | Authenticator code or backup code, for an account whose second factor is asked at every sign-in |
| `device_label` | No | Stored as the key name, shown in session lists (e.g. "Jeremy's iPhone") |

Success returns the key pair — **the only time the secret plaintext is ever returned** — plus expiry and the same user/tier summary `auth/session` returns:

```json
{
    "api_version": "1.0",
    "success_message": "Login successful",
    "data": {
        "public_key": "sess_…",
        "secret_key": "…64 hex chars…",
        "expires_time": "2027-06-11 17:00:00",
        "user": { "user_id": 5, "display_name": "…", "email": "…", "username": null,
                  "permission": 0, "tier": { "name": "…", "tier_level": 2, "features": {} } }
    }
}
```

Store the two strings and send them as the standard key headers on every subsequent request. An account that proves a second factor at every sign-in ([Account Security](account_security.md#second-factor-at-sign-in)) also sends `totp_code`, an authenticator code or a backup code. Without one the right password answers 401 `SecondFactorRequired` with `data.reason` `second_factor_required`, and the caller sends the request again with the code; a wrong code answers `second_factor_invalid` (or `second_factor_used`), too many answer 429 `second_factor_limited`, and an account whose factor is a passkey answers `second_factor_unavailable`: a password sign-in here cannot ask for one, so the person sets up an authenticator app on the website's Security page and sends its code, or signs in with the passkey (`auth/passkey_login`), which opens no account with a vault. Codes are counted with the website's. The right password from an address the account's allowed-address list does not hold answers 403 `AuthenticationError`, as the website's sign-in does.

Failed logins return 401 `AuthenticationError` (identical response for unknown email, deleted user, and wrong password) and count toward the failed-auth rate limit. The right password on a disabled account returns 403 `AuthenticationError` saying the account is de-activated, the same words the website's login uses. The right password on a machine account returns 403 `AuthenticationError`: a machine account has no password sign-in.

### `GET /api/v1/auth/session` — any credential

Returns the user summary: user id, name, email, permission, subscription tier, and tier feature flags. The "who am I / what may I do" call on app launch. It also carries `hold`: `null`, or `{"owed": "password_change"|"terms"|"second_factor", "settle": "/path"}` when the person owes something that makes the rest of the API answer 403 `AccountHold`. An app that opened the settling page asks here to learn that the hold is over. Settling a password change revokes every session key of the account, so the app's next call after it is a 401 and it signs in again.

### `POST /api/v1/auth/logout` — session-key-authenticated

Revokes the presented key (soft delete) and nothing else. Machine keys get 403 here — they are revoked from the admin page, not by themselves. Browser sessions also get 403 — they sign out on the website (`/logout`), which ends the web session and with it the API access.

### `POST /api/v1/auth/web_session` — session-key-authenticated

The web-session bridge for native app webviews: derives a web session from the presented session key so the app never shows a web login page. Only a key that reaches all its person reaches has one (`ApiKey::opens_web_session()`): a [linked computer's](#a-linked-computers-key) gets 403. Body: `{"target": "/profile/calendar"}` — a same-origin relative path (default `/`). Returns a single-use bridge URL with a 60-second TTL:

```json
{ "data": { "bridge_url": "/app_bridge?token=…", "expires_in": 60 } }
```

The webview loads `bridge_url`; the server validates the token, starts an **app-context** web session for the key's user, and 302s to the target. Bridged sessions render without site chrome and live only as long as the originating key — revoking the key (logout, App Sessions page, password change) ends them too. Machine keys and browser sessions get 403. Full flow: `docs/mobile_apps.md`.

### `POST /api/v1/auth/passkey_options` — unauthenticated

Begins an app's passkey sign-in ([Passkeys § App sign-in](passkeys.md#app-sign-in)). No body. Answers the WebAuthn request options for `navigator.credentials.get()` / Android's Credential Manager (user verification `required`, no credential list: the passkey is discoverable) and a one-time `ceremony_token`:

```json
{ "data": { "options": { "challenge": "…", "rpId": "example.com", "userVerification": "required", "allowCredentials": [] }, "ceremony_token": "…" } }
```

404 `ActionError` unless `passkeys_enabled` is on and `passkey_android_apps` lists an app; 429 `RateLimitError` over the `passkey_login` allowance.

### `POST /api/v1/auth/passkey_login` — unauthenticated

Finishes it. Body: `ceremony_token`, `credential` (the WebAuthn assertion JSON) and `device_label`. Success answers exactly what `auth/login` answers. A verified passkey is the second factor: no `totp_code` is asked. Refusals: 401 `AuthenticationError` when the assertion does not verify (expired or reused token, unknown passkey, an app the site does not vouch for, no user verification); 403 `AuthenticationError` for a vault holder (a passkey never signs one in) and for the account checks `auth/login` makes (disabled, machine, unactivated, address list), in the same words.

### `POST /api/v1/auth/device_link` — unauthenticated

Opens a device-link ceremony: how a desktop sync client acquires a credential without ever handling the user's password. Body: `{"device_name": "Studio PC", "platform": "windows", "device_pubkey": "<base64 X-Wing public key, 1216 bytes, optional>"}` — platform is one of `macos`, `windows`, `linux`.

```json
{ "data": { "link_code": "K4RT-9WZP", "poll_token": "…", "verify_url": "https://…/profile/devices/link?code=K4RT-9WZP", "expires_time": "…", "poll_after": 3 } }
```

The client shows `link_code` and opens `verify_url`. The user approves in a browser, where they are already signed in and where a step-up can be demanded. `device_pubkey` is the target for the encrypted-folder key handoff — omit it and the device simply never receives one. Ceremonies last 10 minutes.

### `POST /api/v1/auth/device_link/{poll_token}` — unauthenticated

Collects the outcome. `{"status": "pending", "poll_after": 3}` until the user acts; `{"status": "denied"}` if refused. On approval the **first** successful poll — and only the first — returns the credential:

```json
{ "data": { "status": "approved", "public_key": "sess_…", "secret_key": "…", "device_id": 12, "expires_time": "…", "sealed_vault_key": "…" } }
```

`sealed_vault_key` is present only when the user chose to share their encrypted folders: it is the drive vault secret key sealed to `device_pubkey` in the approving browser, opaque to the server. The row is scrubbed immediately after; a second poll gets 409. An unknown token and an expired ceremony both get 404, so neither confirms the other exists.

Both halves use their own rate bucket (`api_device_link_rate_limit_requests` / `_window`, default 600 per hour per IP) — polling every three seconds for ten minutes cannot share the deliberately small failed-sign-in allowance.

## App Endpoints

`GET /api/v1/app/navigation` — session-key-authenticated. The user's profile menu as a routing table for a native app's tab bar and More list: filtered entries (permission, visibility, setting gates; shell-owned auth entries excluded), each with a version-safe `destination` (`{type: "web", url}` today; `{type: "native", screen, fallback_url}` once a surface goes native), plus the `tabs` slug list pinned for the requesting `client_app` (from the `app_navigation` setting). Machine keys and browser sessions get 403. Response shape and semantics: `docs/mobile_apps.md`.

## Client Versioning

Apps send two headers on every request:

```
client_app: scrolldaddy-ios
client_version: 1.4.2
```

The `api_min_client_versions` setting holds a JSON map of `client_app` → minimum version (semver). If the request names an app with a configured minimum and its `client_version` compares below it (or is missing), every endpoint — including `auth/login` — responds **HTTP 426** with errortype `UpgradeRequired`; the client renders this as a blocking upgrade screen with a store link. Requests without client headers (machine integrations, curl) are wholly unaffected.

## Permission Levels

| Level | Read | Create/Update | Delete | Description |
|-------|------|--------------|--------|-------------|
| 1 | Yes | No | No | Read-only |
| 2 | No | Yes | No | Write-only |
| 3 | Yes | Yes | No | Read + Write |
| 4+ | Yes | Yes | Yes | Full access |

**Note:** Permission level 2 grants write access but blocks read operations (GET requests).

**This axis is non-monotonic** — level 2 is write-only, so it is *not* a simple "higher = more" scale. Authorization is therefore expressed as a **capability** (read / write / delete), not a minimum level:

- `read` → allowed unless `apk_permission == 2`
- `write` → allowed when `apk_permission >= 2`
- `delete` → allowed when `apk_permission >= 4`

## Two authorization axes

API authorization decisions involve two distinct axes — keep them separate when reasoning about access:

| Axis | Field | Meaning |
|------|-------|---------|
| **Key capability** | `apk_permission` | What a *key* may do on the CRUD axis (read / write / delete, non-monotonic — see above). |
| **User role** | `usr_permission` | The owning *user's* role floor (e.g. `5` = staff, `10` = superadmin). This is the value passed to per-record `authenticate_read/write` as `current_user_permission`, and the floor the management plane gates on. |

Both axes live in one class, `ApiAuth` (`includes/ApiAuth.php`), which owns the whole security boundary: `ApiAuth::authenticate()` resolves the principal from request headers, and `ApiAuth::authorize()` enforces every endpoint's authorization against a small contract — a key's scope, a `capability`, an optional `requires_machine_key` or its inverse `requires_browser_session`, an optional `requires_person_credential`, an optional `requires_scoped_key`, and a `min_user_permission` floor.

### Declaring endpoint authorization

Action, form, and management endpoints may declare their authorization contract in their descriptor's optional `auth` block. Each field falls back to the router's default (which equals that surface's standard requirement) when omitted, so most endpoints declare nothing:

```php
function catalog_logic_descriptor(): array {
    return [
        'description' => 'List blockable categories',
        'auth' => [
            'capability'               => 'read',  // 'read' | 'write' | 'delete' | null (no apk_permission check)
            'requires_session'         => true,    // run under session simulation as the key's user
            'requires_machine_key'     => false,   // require apk_type = machine
            'requires_browser_session' => false,   // inverse of machine_key: refuse ALL API keys, browser-session credential only
            'requires_person_credential' => false, // browser session or an app session key; refuse machine keys
            'allow_guest'              => false,   // accept the anonymous browser principal (valid CSRF, no signed-in user)
            'session_write'            => false,   // re-open the session so the action's $_SESSION writes persist (browser credential only)
            'min_user_permission'      => 0,       // required: a level or class:verb (docs/permissions.md) against the acting level: the session's for the browser credential, the key user's usr_permission for a key; 0 for a person's own rows (the model's owner rule is the gate)
            'requires_scoped_key'      => false,   // admit only a machine key whose apk_scope names this action
        ],
    ];
}
```

An action for one app purpose declares it at the top of its descriptor, beside `description`: `'app_purpose' => 'mail'`. It then admits that purpose's app credentials and nothing else (see [App credentials](#app-credentials)).

Resolution order for each field: explicit `auth` value → router default → `ApiAuth::authorize` built-in default. Surface defaults:

| Surface | Default contract |
|---------|------------------|
| Action (`POST /api/v1/action/*`) | `capability: write` |
| Form (`GET /api/v1/form/*`) | `capability: read` |
| CRUD verbs (`/api/v1/{Class}…`) | `read` for GET, `write` for POST/PUT, `delete` for DELETE |
| Management (`/api/v1/management/*`) | `requires_machine_key: true, min_user_permission: 10` (no `apk_permission` check) |

`requires_machine_key` and `requires_browser_session` are mutually exclusive opposites: the first admits only machine keys, the second refuses every API key so the action is reachable only through the browser-session credential (session cookie + CSRF; native apps ride the same bridge). Session-bound operations whose state is keyed to the session id — Sealed Vault and passkey management — set `requires_browser_session` so the boundary is declared, not left to incidental session-plumbing behavior.

`requires_person_credential` sits between them: it admits the two credentials a person holds in their own hands — the browser session and an app's session key (`apk_type = 'session'`, minted by `auth/login`) — and refuses a machine key. A [linked computer's key](#a-linked-computers-key) never gets as far. Key-holding device work uses it: a phone that holds a Fortress mail key opens rows, pages the sealed search text, parses relay-sealed mail and runs AI and mail rules on its own, and none of that needs a PHP session. Anything that unlocks, sets up, rotates or changes custody stays `requires_browser_session`, with one exception: [a phone that opens Private content](#a-phone-that-opens-private-content) does it with a key of its own.

`allow_guest` admits the anonymous browser principal (see [Browser sessions](#browser-sessions-page-javascript)); without it, `ApiAuth::authorize()` denies anonymous callers 401 before any other check, so contracts that never think about guests stay guest-free. Guest-reachable actions whose state lives in the web session (the cart) pair it with `requires_browser_session` — an API key has no session to act on — and with `session_write` when they mutate that state, since the browser credential otherwise releases the session lock after reading identity and later `$_SESSION` writes would not persist.

`requires_scoped_key` admits only a machine key whose scope names the action, and refuses an unscoped key and a browser session. Use it for an action meant for one machine client: an admin's ordinary key copied onto that machine would otherwise carry the admin's whole reach. The feature that owns the action mints the scoped key for its client (e.g. the dns_filtering plugin's DNS server access panel).

A management handler's `auth` block may **tighten** the default (e.g. raise the user floor or add a capability) but cannot loosen it — the machine-key + superadmin default is enforced before the handler resolves so unknown paths still fail closed.

## CRUD Endpoints

The CRUD surface has three independent authorization layers, each safe by default:
**resource exposure** (is this class an endpoint at all?), **row scope** (may this caller
touch this row?), and **field floors** (which columns may be read / written?). The
`apk_permission` gradient (1–4) sits above all three and decides which **HTTP verbs** a key
may use.

### Exposing a model: checklist

A new model is a CRUD resource only when you opt it in. Both API surfaces (REST and the AI
model surface) read the **same** declarations below, so you configure each fact once.

1. **Resource?** Set `$api_readable` / `$api_writable` (both default `false` → 404). Leave both
   off for credential, config, audit/log, and join tables.
2. **Row scope?** Declare the model's data class, `public static $access_class = 'personal';`
   ([Permissions](permissions.md)). The `SystemBase` rule is **the owner, else the class's level
   (deny)** and needs no other code:
   - Standard `{prefix}_usr_user_id` owner column → nothing to write.
   - Another owner column → `public static $owner_column = 'xyz_owner_user_id';`.
   - A user column that records who acted (a log) → `public static $owner_column = false;`.
   - No owner column → level-only; nothing to write.
   - Content the site shows visitors → set `$api_public_read = true` and say which rows are
     public (`is_public_row()`, `public_list_options()`; see below).
   - A real rule of its own (a conversation's participants, a board role) → override
     `authenticate_read` / `authenticate_write` and **throw to deny**.
   - **May the owner write it here?** A caller below the model's write level writes nothing
     through the record endpoints unless the model names the verb:
     `public static $api_owner_writes = array('create', 'update', 'delete');`. Name a verb only
     when every column left writable is the owner's own business to set (an address, a
     preference). A row that stands for something granted (a membership, a registration, an
     order) names none: its owner changes it through the action that carries its rules.
3. **Secret / privileged columns?** Add genuine secrets to `$api_unreadable_fields` and
   privileged-but-readable columns to `$api_unwritable_fields`. Skip anything matching
   `/_(password|secret|key|token|hash)$/i` — the regex floor catches those automatically. Both
   lists are honored by REST **and** AI.
4. **Custom `export_as_array()` injecting derived keys?** `export_for_api()` is fail-closed: it
   emits declared columns (minus the floor) plus only the keys you list in `$api_derived_fields`.
   Any computed/embed key not declared there is dropped. Embed a child model via its
   `export_for_api()` so the floor holds through the nesting.
5. **AI surface:** keep `$ai_excluded_fields` to relevance/noise trims only — never re-list
   secrets (the shared floor merges them in). `$ai_writable_fields` narrows writes under the
   unwritable floor.
6. **Doing content-visibility gating** (min-permission / group / tier on a served file)? That is
   `is_viewable($session)`, **not** `authenticate_read` — the latter now means API row ownership
   only.

The rest of this section is the reference detail behind each step. For a complete annotated
reference model that declares every property above (and the deletion/validation conventions), see
**`docs/example_class.php`** — the canonical data-model template.

### Resource exposure (opt-in)

A model is a CRUD resource only if it opts in, with two static booleans:

```php
class Foo extends SystemBase {
    public static $api_readable = true;   // exposed to GET /{Class}/{id} and GET /{Class}s
    public static $api_writable = true;   // exposed to POST / PUT / DELETE /{Class}
}
```

Both default `false` on `SystemBase`. Read and write are separate, so a model can be
read-only (`$api_readable = true; $api_writable = false;`). A class that is not exposed for a
given verb is indistinguishable from one that does not exist — the request gets a **404**.

> **Plugin models participate on the same terms as core models.** Discovery enumerates
> core `data/*_class.php` plus every **active** plugin's `plugins/{plugin}/data/*_class.php`;
> a plugin model that sets the opt-in flags is a CRUD resource like any other. Deactivating
> the plugin removes its models from the surface — requests to them 404. Behavioural
> endpoints (anything beyond CRUD) remain [Action Endpoints](#action-endpoints), namespaced
> `{plugin}/{action}`.

### Per-record authorization

Exposure decides which **classes** are endpoints; row scope decides **which rows** a caller may
touch. Before returning or mutating a row, the API calls `authenticate_read($data)` (on GET) or
`authenticate_write($data)` (on POST/PUT/DELETE), passing the acting user's identity:

```php
$data = ['current_user_id' => <acting user id>, 'current_user_permission' => <their level>];
```

**The `SystemBase` rule is the owner, else the class's level (deny).** A caller may touch a row
only if they own it — its owner column (`{prefix}_usr_user_id`, or the model's `$owner_column`)
equals `current_user_id` — or their level meets the model's level for the verb: read, write,
soft delete or permanent delete, from its `$access_class` in `permissions.json` and its per-verb
exceptions ([Permissions](permissions.md)). A model with no owner column is level-only. The
contract is **throw-to-deny**: the method throws `SystemAuthenticationError` to refuse, and returns nothing
to allow. (An explicit `false` return is also treated as denial.) It composes with both read
shapes: a **single** `GET /{Class}/{id}` of an unauthorized row returns an error, while a
**collection** `GET /{Class}s` simply **skips** rows the caller isn't authorized to see.

**Writing asks one thing more.** Owning a row lets a member read it; it lets them create,
update or delete it over the record endpoints only for the verbs the model lists in
`$api_owner_writes` (default: none). A caller below the model's write level asking for any
other verb is refused with a **403** before a row is read or made. `Address` lists all three,
`NotificationPreference` create and update, `Notification` update and delete, `User` and
`ConversationParticipant` update. A model whose row carries more than its owner's own details
lists the columns that are theirs in `$api_owner_writable_fields`, and an owner below the write
level sets only those: on `User`, the names, nickname, bio, time zone, organization, date of
birth, gender, profile visibility and contact preferences. A row a model's own `CreateNew()` hands back is put to
`authenticate_write` like any other before it is returned.

A model with no owner column that is not public is **listed** at its read level
only: below it the request is refused with a 403 before the query runs. A model
with its own read rule still answers for **one** row by its number: a member
reads `GET /Message/{id}` of a conversation they are in, and reads whole
conversations through the conversation actions.

Where a row in a list was refused by the model's own rule, `num_results` is the
number of rows in the answer, never the number the filter matched.

You override `authenticate_read` in two directions. To make a resource **public** there is a
declarative flag for the common case:

```php
public static $api_public_read = true;   // content the site shows visitors

/** The row its page shows a visitor. */
public function is_public_row(): bool {
    return (bool)$this->get('pst_is_published') && !$this->get('pst_delete_time');
}

/** What its listing passes the collection. */
public static function public_list_options(): array {
    return array('published' => TRUE, 'deleted' => FALSE, 'listed' => TRUE);
}
```

A public model is read over the API as the site shows it (`includes/PublicRows.php`). The page,
the listing and the API ask the model the same two things, so they cannot disagree:

- **Someone at the model's read level** reads and lists every row, as in the admin.
- **Anyone below it** gets a row when `is_public_row()` says so or when the model's own read rule
  admits them (a post's author reads their draft). Any other row is a 404, as if it were not there.
- **A list** for them is `public_list_options()` laid over their own filters, with each row checked
  against `is_public_row()` as a backstop. `num_results` counts those rows. A listing may show less
  than a page opens: an unlisted event is read by id and is in no list.
- **What the page holds back** is held here too. A model names the fields a subscription tier
  gates in `public static $tier_gated_fields`; below the tier they come back `null` with
  `tier_locked: true` on the row. A model with another reason writes
  `fields_held_from($session)`, returning field => the value to send in its place (an event's
  notes for registrants; a session's links).

- **A held field is not a filter.** For a caller below the read level, a list filtered or sorted
  by a field in `$tier_gated_fields` or `$held_fields` is a 400. `fields_held_from()` may hold only
  fields the model lists in `$held_fields`.
- **A switched-off area is gone.** A model names the switches its pages need in
  `public static $public_area_settings` (`array('blog_active')`); with one off, a row and the list
  are a 404 below the read level.

A listing rule has to hold in the query itself, because `num_results` is the query's count: write
`public_list_options()` with the option keys the collection implements itself where it has them,
and bracket any OR a collection option writes. `public_rows_test.php` checks both for every public
model.

`$api_public_read` on a model that does not say both is not honored: the model is read as any
other is. `tests/functional/api/public_rows_test.php` fails on one. Lookup lists with no hidden
state (event types, product groups) answer `true` and `array()`.

When false (the default), reads are the owner, else the read level. Audit/log/credential tables simply stay
unexposed (`$api_readable = false`).

The rare opposite is tightening to **owner-only**: a model whose rows are personal credential
material overrides `authenticate_read` to throw for everyone but the owner, staff included
(`Passkey` does this — admin surfaces manage users, not credentials). On the collection path
unauthorized rows are skipped, so any caller at any permission receives only their own rows.

**Ownership integrity.** Three rules keep the owner column itself trustworthy on writes:

- **PUT authorizes the loaded row before applying input** — you may only update a row you already
  own (the check runs against the row as stored, not as mutated by the request).
- **The owner column is unwritable** — `{prefix}_usr_user_id` is dropped from CRUD input, so
  ownership can never be reassigned through a field write.
- **POST stamps the owner server-side** — created rows are owned by the caller by construction;
  a supplied owner in the body is ignored. For a caller below the model's read level, the
  **collection** query is owner-filtered in SQL, so `num_results` reflects only the caller's rows
  (no count disclosure).
- **The record surface runs as its caller** — the session is the API caller at the level the
  request was authorized at (`set_api_user()`), so the model's own write-path check
  ([Permissions](permissions.md)) sees the same person the endpoint authorized.

### Field floors (read and write)

Row scope decides **which rows**; the field floors decide **which columns** of a row may leave the
server (read) or be set over the API (write). Both floors are single definitions **shared with the
AI model surface**, so "secret" and "privileged" mean the same thing everywhere.

**Read — the unreadable floor.** A column is never exported if **either** its name matches
`SystemBase::CREDENTIAL_FIELD_PATTERN` — `/_(password|secret|key|token|hash)$/i`, so a new
`*_password` / `*_secret` / `*_key` / `*_token` / `*_hash` column is protected the moment it is
added — **or** it is listed in the model's `$api_unreadable_fields` (the explicit list for genuine
secrets whose names don't match the pattern):

```php
// data/users_class.php
public static $api_unreadable_fields = array(
    'usr_authhash', 'usr_remember_tokens', 'usr_totp_backup_codes',
);
```

CRUD reads return `export_for_api()`, which is **fail-closed (an allowlist)** — the same paradigm as
the AI read surface, which selects only `$field_specifications` columns. A key is emitted **only** if
it is either a **declared column** that survives the unreadable floor, **or** a key on the model's
`$api_derived_fields` allowlist. Anything else an `export_as_array()` override injects — a computed /
derived key — is **dropped by construction**, so a derived secret cannot leak under a name the
credential pattern did not anticipate:

```php
// data/users_class.php — computed keys export_as_array() injects that may leave over the API
public static $api_derived_fields = array(
    'key', 'display_name', 'usr_day_since_register', 'usr_days_since_last_email',
    'contact_preferences', 'phone', 'address',
);
```

A derived key is exposed only by deliberate opt-in (default: none) — the same shape as resource
exposure. The allowlist is still subject to the unreadable floor, so a credential-named derived key
cannot be allowlisted back into the open. (Internal/admin/webhook code that needs the full row keeps
calling `export_as_array()`, which is unchanged.) An override that **embeds a child model** exports
it via the child's `export_for_api()`, so the floor holds through nested embeds, and the parent emits
the embed key only when it is on `$api_derived_fields`.

**Write — the unwritable floor.** The exact mirror. A column is never written over the API if
**either** its name matches the same credential pattern, **or** it is listed in the model's
`$api_unwritable_fields` — the explicit list for privileged, non-credential columns:

```php
// data/users_class.php — usr_permission is readable but must never be set via the API
public static $api_unwritable_fields = array(
    'usr_permission', 'usr_is_disabled', 'usr_disabled_time', 'usr_is_machine',
    'usr_email_is_verified', 'usr_password_recovery_disabled',
);
```

Unwritable fields are **silently dropped** from POST/PUT input (strong-params style) — the column
keeps its stored value (PUT) or model default (POST), and a full-object round-trip still works.
This is what makes a model like `User` safely writable: the dangerous column (`usr_permission`) is
blocked at the field layer, not the whole model.

A column a create may set but an update must never change goes in `$api_create_only_fields`. It
is accepted on POST and silently dropped from PUT, on the AI update surface too. `User` lists
`usr_email`: the sign-in address changes only through the account page, behind a second-factor
re-check and a confirm link mailed to the new address.

```php
public static $api_create_only_fields = array('usr_email');
```

The AI surface composes over the same floors: `$ai_excluded_fields` trims **reads** for
relevance/noise on top of the unreadable floor, and `$ai_writable_fields` is an allowlist that
narrows **writes** under the unwritable floor. Neither can re-expose a floored field.

### Read Single Object

```
GET /api/v1/{ClassName}/{id}
```

**Example:** `GET /api/v1/User/123`

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "User found.",
    "data": {
        "usr_user_id": 123,
        "usr_first_name": "Jane",
        "usr_last_name": "Doe",
        "usr_email": "jane@example.com"
    }
}
```

### List Objects (Collection)

```
GET /api/v1/{ClassName}s?page=0&numperpage=10&sort=field&sdirection=ASC
```

Add a trailing **s** to the class name for collections.

**Pagination Parameters:**

| Parameter | Default | Description |
|-----------|---------|-------------|
| `page` | 0 | Page number (0-based), a whole number of at most nine digits. Anything else, an empty value included, is a 400 |
| `numperpage` | 3 | Items per page — pass it explicitly to list a whole collection |
| `sort` | (none) | Declared column of the model; the prefix may be omitted. Anything else is a 400 |
| `sdirection` | ASC | Sort direction: `ASC` or `DESC` (any other value is read as `ASC`) |

Any additional query parameters are passed as filter options to the Multi class. Check the specific Multi class to see which filter keys it accepts. Each value is bound as a parameter, never written into the SQL (the collection layer refuses any condition text that is not written in the class's source; see [Plugin Developer Guide](plugin_developer_guide.md#writing-a-multi-collection-class)). A yes/no filter takes `true`/`false` or `1`/`0`. A filter on an unreadable column is a `400`, and so is a value the database refuses for its column: text where a number belongs, something that is not a date.

A filter on a declared column also takes a list of values, and matches a row whose column is any of them: `?pro_product_id[]=4&pro_product_id[]=9`. At most 200 values (the page cap); a keyed list (`pro_product_id[a]=4`), a list inside a list, or a list on an option the Multi class implements itself (which takes one value) is a `400`.

**Example:** `GET /api/v1/Users?page=0&numperpage=20&sort=usr_id&sdirection=DESC`

**Example:** `GET /api/v1/Products?numperpage=50&pro_product_id[]=4&pro_product_id[]=9&pro_product_id[]=12`

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "",
    "num_results": 100,
    "page": 0,
    "numperpage": 20,
    "data": [ ... ]
}
```

> **⚠️ Raw CRUD writes are not recommended.** `POST`/`PUT`/`DELETE` write a model's columns
> **directly** — they bypass all business-logic validation, side effects, and workflow. Creating
> an `Order` this way produces an order with no payment, cart, or receipt; registering for an
> `Event` skips capacity and waitlist checks. **Use the corresponding action endpoint (checkout,
> event signup, registration, account edit) for anything with a workflow** — it is the supported
> write path. CRUD write is a raw escape hatch for simple records, not the front door.
>
> Credential and privileged columns (anything matching the credential pattern, or listed in a
> model's `$api_unwritable_fields` — e.g. `usr_permission`) are **silently dropped** from CRUD
> writes and can only be changed through the action that owns them. Do not rely on CRUD write to
> set them.

### Create Object

```
POST /api/v1/{ClassName}
Content-Type: application/json

{"field1": "value1", "field2": "value2"}
```

The fields may also come as form fields (`application/x-www-form-urlencoded`).

Input is sanitized at the API boundary before anything is created — unwritable fields (the write
floor) and the owner column are dropped, and the owner is stamped from the session. If the model
defines a `CreateNew()` static factory it is called with that sanitized input; otherwise a new
object is created and the sanitized fields are set from the POST body.

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "New User successful.",
    "data": { ... }
}
```

Every write (create, update, delete) answers with the row as a read gives it. For a model the API
may write and not read (`$api_readable = false`, as the outbox's `QueuedEmail`), `data` holds the
row's number alone.

### Update Object

```
PUT /api/v1/{ClassName}/{id}
Content-Type: application/json

{"field1": "value1"}
```

Fields to update are a JSON object body, or query string parameters
(`PUT /api/v1/{ClassName}/{id}?field1=value1`) when the request sends no JSON. The row is authorized **as stored**
before any input is applied (you may only update a row you already own), and unwritable fields
plus the owner column are dropped from the update.

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "User update successful.",
    "data": { ... }
}
```

### Soft Delete Object

```
DELETE /api/v1/{ClassName}/{id}
```

Sets the delete timestamp on the object. Does not permanently remove data.

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "Deletion successful.",
    "data": { ... }
}
```

## Available Models

Any **core** SystemBase model class is available via the API (plugin models are not — see
[Per-record authorization](#per-record-authorization)). Class names are case-sensitive and use
PascalCase. Which **rows** a key may read or change within a model is governed by that model's
`authenticate_read`/`authenticate_write` — see [Per-record authorization](#per-record-authorization).

Common models include: `User`, `Product`, `Event`, `EventRegistrant`, `EventSession`, `Order`, `OrderItem`, `Group`, `GroupMember`, `Post`, `Page`, `Email`, `Message`, `File`, `CouponCode`, `SubscriptionTier`, `Location`, `Video`, `Comment`, `Survey`, `SurveyAnswer`, `Question`, `QuestionOption`, `MailingList`, `MailingListRegistrant`, `Passkey`.

`Passkey` (`GET /api/v1/Passkeys`) is read-only, owner-scoped: an enrolled WebAuthn
credential's label, created/last-used times, and PRF capability. Rename and
revoke are actions, not CRUD writes — see [Passkeys](passkeys.md).

## Error Handling

### Error Response Format

```json
{
    "api_version": "1.0",
    "errortype": "AuthenticationError",
    "error": "Description of what went wrong",
    "data": {}
}
```

### Error Types and HTTP Status Codes

| Status | Error Type | Meaning |
|--------|-----------|---------|
| 400 | AuthenticationError | Missing headers, invalid key, deleted user, missing login fields |
| 400 | TransactionError | Object not found, validation failure, a value the database refused, invalid object name. The message is the model's own refusal, or one fixed sentence for a value the database refused; the database's own text never leaves |
| 423 | VaultLocked | The record's content is sealed and nobody who can open it is present: unlock, then retry |
| 500 | ServerError | A fault on this site: recorded, with an [`error_ref`](#error-references) |
| 400 | RequestBodyIncomplete | The request declared a body (`Content-Length`) that did not arrive in full: the connection stalled or the sender went away. Nothing was changed; send it again |
| 401 | AuthenticationError | Wrong secret, bad login credentials, IP restricted, inactive/expired/revoked key |
| 403 | AuthenticationError | Insufficient permission; machine key on `auth/logout`; session key on `management/*` |
| 401 | SecondFactorRequired | `auth/login` on an account that proves a second factor at every sign-in: `data.reason` says what is missing or wrong (429 when too many codes were tried) |
| 403 | AccountHold | The person owes a password change, terms or a second factor: `data.owed` names it (`password_change`, `terms`, `second_factor`) and `data.settle` is the page that settles it. Only `auth/*` and the settling actions answer until then ([Account Security § Navigation gates](account_security.md#navigation-gates)) |
| 413 | RequestTooLarge | The body is over the server's `post_max_size`, so PHP discarded it before any code ran. Nothing was changed |
| 426 | SecurityError | HTTPS required |
| 426 | UpgradeRequired | `client_version` below the configured minimum for this `client_app` |
| 429 | RateLimitError | Rate limit exceeded |

### Error references

When a request fails because something went wrong on the server, the error is recorded
in `err_general_errors`, and the envelope carries a reference to the recorded row:

```json
{
    "api_version": "1.0",
    "errortype": "ActionError",
    "error": "Something went wrong while doing that.",
    "data": {"reason": "action_failed"},
    "error_ref": {"id": 92058, "hash": "e44d85d33874577ce1edd1fe657780dd", "report_url": "/report_problem?ref=92058&from=%2Fapi%2Fv1%2Faction%2Fexample"}
}
```

| Key | Meaning |
|-----|---------|
| `id` | The `err_general_errors` row. An administrator finds the error by it. |
| `hash` | The grouping hash: the same fault has the same hash on any site. |
| `report_url` | The page where the signed-in member can report the problem. Absent for a guest, who cannot send a report. |

An expected refusal (a validation failure, a permission denial, a rate limit) records
nothing and carries no `error_ref`. An exception that escapes an action's logic is
recorded like any uncaught error; the caller is told a user-safe message: the message
itself when the exception is a `Displayable*` one, the user message of a displayable
`BaseException`, the raw text when the site shows errors (`show_errors`), and a generic
sentence otherwise. Whatever the action, that refusal carries `data.reason` set to
`action_failed`: the action broke, not the request, so a client that acts on reasons
tries it again. See [Error Handling and Problem Reports](error_handling.md).

## Rate Limiting

Who is counted depends on the credential:

| Limit | Counted per | Threshold | Window | Setting |
|-------|-------------|-----------|--------|---------|
| General requests (machine keys and keyless) | IP address | 1,000 | Per hour | `api_rate_limit_requests` / `_window` |
| Requests from a signed-in browser session | User | 5,000 | Per hour | `api_session_rate_limit_requests` / `_window` |
| Requests on a session key (a linked desktop, a phone app), on every route | User, all their devices together | 20,000 | Per hour | `api_device_rate_limit_requests`; window `api_session_rate_limit_window` |
| Failed auth attempts | IP address | 10 | Per 15 minutes | `api_auth_rate_limit_requests` / `_window` |
| Failed sign-ins at `auth/login` | Network, name as typed, and account, counted together with the website's sign-in | 10 each | Per 15 minutes | fixed |
| Account lookups at `store/checkout_check_email` | Network | 10; past it every address reports `exists: false` | Per 15 minutes | fixed |
| Requests on an app credential | User, all their app credentials together | 20,000 (`ApiAuth::APP_REQUEST_LIMIT`), or the browser limit when higher | Per hour | `api_session_rate_limit_requests` / `_window` |
| Failed app sign-ins (`app_access_auth`) | Source network (IPv4 address, IPv6 /64); and username | 60; 600 | Per 15 minutes | — |
| Agent channel, device link, Drive upload | IP address | own buckets | Per hour | `api_agent_*`, `api_device_link_*`, `api_upload_*` |
| Guest requests to a plugin action that declares `guest_rate_limit` | IP address, or the caller its `per` method names | the plugin's settings | the plugin's settings | named in the descriptor |

A person's browser, their devices and their app credentials are three separate budgets, each counted on the requests made with that kind of credential. A desktop's first sync of a large folder (about two requests a file) or a mail program's first download of a mailbox slows itself when it reaches its budget and leaves the person's website working. The budget is per kind, never per key: linking another device or adding another app password buys no more requests.

An app password is 256 random bits, so the app sign-in limits bound load, not guessing. The per-username limit sits far above the per-network one so that a stranger who knows an address — or the person's own device retrying a revoked password — cannot lock the person's other devices out. Only an action request is app-shaped: the app-access headers switch no limiter off on any other route, and a sessionless action refuses them.

The general, failed-auth, agent, device-link and upload limits count each address separately, IPv6 included: servers in one data center share an IPv6 /64, and counting them as one caller would let one busy server use up the others' allowance. The limits that guard an account on the website (sign-in, second factor, password reset, sign-up and the like) count by network instead: an IPv4 address, or an IPv6 /64 (see [Account Security § Sign-in limits](account_security.md#sign-in-limits)), as the app sign-in limit does.

A request shaped like the browser-session credential (no key headers, a session cookie, an `X-Joinery-Csrf` header) is metered **after** it authenticates, against its user — a person's own pages, the mail reader, the vault presence beacon and its background work are one caller, and several people behind one address are several. The anonymous browser principal, having no user, is metered by address. A request on a session key — a person's own device: a linked desktop, a phone app — is metered the same way on every route, after its key authenticates, against that person's device budget; an action request on a machine key is metered by address once its key authenticates. A key request is both key headers; a public key alone is not one, and a request that authenticates with no user (the anonymous browser principal, a guest) is metered by address whatever headers it came with. A key header switches no limiter off before authentication: a sessionless action, which runs before any key is checked, meters a keyed request by address, and every other route meters keyed and keyless traffic by address before authentication.

**A plugin action's own guest budget.** A page a guest keeps open and that polls (a call, say, at one request every few seconds) would spend the address's general budget in under an hour and lock the guest out of the rest of the site. A plugin action may give guests a budget of its own in its descriptor, beside `auth`:

```php
'guest_rate_limit' => [
    'requests_setting' => 'joinery_calls_guest_rate_limit_requests',
    'window_setting'   => 'joinery_calls_guest_rate_limit_window',
],
```

Both names must be settings the same plugin declares in its `plugin.json`; otherwise the key is ignored and guests stay on the general budget. Core names the bucket, `action:{plugin}`, and a guest's requests to every action of that plugin that declares a budget are counted and written under it, the action's own refusals included. A signed-in member's requests to the same action stay on their own browser budget. The key does nothing for a core action or a sandboxed plugin's.

Guests sharing one address (an office, a household) would still share that count. An action may also name who is asking with `'per' => 'Class::method'` inside `guest_rate_limit`: a public static method of the plugin's, given the request's input, returning a name for a caller it recognises (Calls returns the person a live call token belongs to), or null. A named caller is counted on its own, in the bucket `action:{plugin}:each`, under a key core derives from the name; null leaves the request on the address count, so a made-up caller buys nothing. The 429 then says "This browser" in place of "This address".

An address's count leaves out the traffic metered per person (browser sessions, session keys, app credentials), on every route the general limit guards: it counts machine keys, keyless and guest requests, and every request that failed or presented no credential. A household's own devices never fill their address's budget, and each person's own budgets bound them instead.

A failed auth attempt is a credential that did not verify: a wrong password, an unknown, expired or revoked key, a bad CSRF token. A session key is the exception: it carries 256 random bits, so a refused one guessed nothing, and it is most often a person's own device after its key was revoked. It counts toward no limit and is never refused for what others at its address failed, so a working device keeps working beside one that was revoked. It is logged as `session_key_auth`, up to the failed-auth limit per address in each window. A request that presents no credential at all (no key headers, and either no session cookie or a signed-out one with no `X-Joinery-Csrf` header) gets the same 400 but guessed nothing, so it counts against the general address limit, not the failed-auth one. The same holds for a browser call whose session began with the request: the page's session ended and its token with it, nobody guessed at a credential, and the 403 is logged as `api` / `session_ended` against the general address limit.

When a limit is exceeded the API returns HTTP 429 `RateLimitError` with a `Retry-After` header and a message that says what was counted, the limit, and how long until the next request will be accepted — the wait is until the oldest of the requests that put the caller over the limit leaves the window, not the whole window. The same numbers are in `data`:

```json
{"errortype": "RateLimitError",
 "error": "Your account has made 5,000 API requests in the last hour; the limit is 5,000. Nothing is wrong — try again in 4 minutes.",
 "data": {"limit": 5000, "window_seconds": 3600, "count": 5000, "retry_after_seconds": 212}}
```

## HTTPS Requirement

All API requests must use HTTPS. Requests over plain HTTP are rejected with HTTP 426 (Upgrade Required).

This can be disabled for development by setting `api_require_https` to `false` in the site settings.

## CORS

CORS is disabled by default. To enable it, set `api_allowed_origins` in site settings to a comma-separated list of allowed origins:

```
https://example.com,https://app.example.com
```

Preflight `OPTIONS` requests are handled automatically when CORS is configured.

The `X-Joinery-Csrf` header is deliberately absent from the CORS allow-list: the browser-session credential is same-origin by design (the token comes from a meta tag or the `joinery_api_csrf` cookie, both readable only by same-origin pages). Cross-origin callers use API keys.

## Security Headers

All API responses include:

```
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
X-XSS-Protection: 1; mode=block
Referrer-Policy: no-referrer
```

## Action Endpoints

Actions execute multi-step business logic (registration, event signup, payments, etc.) rather than raw CRUD operations. All logic functions that have been opted in via a metadata companion function are available.

### Making a Logic Function Available via API

Add a descriptor companion function to your logic file:

```php
// In logic/your_action_logic.php

function your_action_logic_descriptor(): array {
    return [
        'description'      => 'What this action does',
        'requires_session' => true,   // default: true
        'requires_setting' => 'drive_active',  // optional — feature gate
        'mutates'          => true,
        'input'            => [
            'email'   => ['type' => 'email', 'required' => true],
            'message' => ['type' => 'text',  'required' => false],
        ],
    ];
}
```

That's it — no registry file or mapping needed. The one declaration drives the
discovery endpoint (including the typed `input` schema), boundary validation,
and the AI action surface (`describe_actions` / `invoke_action`).

**Boundary validation.** When the descriptor declares an `input` schema, the
request body is coerced and validated against it (`DescriptorValidator`)
before the logic runs: a hard failure — missing required field, uncoercible
type, out-of-bounds value — returns `422` with errortype `ValidationError`
and the logic never executes, without claiming an `Idempotency-Key` (though a
key that already conflicts or replays resolves first, before validation). Coerced
values (typed, defaults applied) overlay the raw input; fields the schema
doesn't declare pass through untouched. The logic file's own validation
remains the backstop. See `includes/DescriptorValidator.php` for the type
vocabulary (`string`, `int`, `float`, `bool`, `email`, `text`, `password`,
`date`, `datetime`, `array`, `object`) and per-field options (`enum`, `min`/`max`,
`max_length`, `items`).

**Feature gating.** An action belonging to a feature the operator can switch
off declares that setting as `requires_setting`. The name is a single setting;
the action exists only while it is truthy. Enforcement happens at dispatch —
before authentication and before the logic runs — and answers `403` with
errortype `ActionError` and a message naming the setting. The discovery
endpoint omits the action entirely, the same way it omits actions belonging to
inactive plugins.

This is the API face's counterpart to `check_setting` on a `serve.php` route,
which gates the feature's pages. An action of a gated feature declares
`requires_setting`; the page route declares `check_setting`. Every `drive_*`
action declares `'requires_setting' => 'drive_active'`, except the six
device actions (`drive_device_link_info`, `_approve`, `_deny`, `drive_devices`,
`drive_device_rename`, `drive_device_revoke`): a linked device is also a phone
reading end-to-end mail on a site with Drive off. The three link actions
answer whenever `DeviceLink::linking_available()` has something to hand over;
the three management actions always answer, each for the caller's own devices.

**No descriptor, no endpoint.** An action with a `{action}_logic()` function
but no `{action}_logic_descriptor()` is not exposed, and asking for it answers
with an error naming that as the fix rather than a bare `Unknown action` — the
action exists on this deployment, it just is not published.

### Action Request Format

```
POST /api/v1/action/{action_name}
Content-Type: application/json
public-key: {key}
secret-key: {key}
Idempotency-Key: {uuid}          (optional — see Contract § Idempotent writes)

{ "field": "value", ... }
```

Sessioned actions require API key write permission (level 2+) and run under session simulation as the key's user. With an `Idempotency-Key`, the action executes at most once per key — retries replay the stored response ([Contract § Idempotent writes](#idempotent-writes)).

**File uploads.** An action that needs to accept files (rather than JSON-only
fields) is posted as `multipart/form-data` instead — no `ApiLogicEndpoint`
change is required: a multipart POST leaves the raw body empty, so the
dispatcher falls back to `$_POST` for the text fields and PHP fills `$_FILES`
natively for the file parts. Two shipped actions take this transport:
`joinery_ai/chat_send` (field `attachments[]`, chat file uploads) and
`mailbox/send` (field `attachments[]`, compose attachments).

### Plugin Actions

Plugin actions are addressed as `{plugin}/{action}`, where `{plugin}` is the plugin directory name:

```
POST /api/v1/action/dns_filtering/device_edit
GET  /api/v1/form/dns_filtering/device_edit
```

The name resolves directly to `plugins/{plugin}/logic/{action}_logic.php` (no theme chain — themes do not override plugin logic) and follows the same metadata-companion opt-in contract as core actions. Only **active** plugins resolve; an inactive or unknown plugin returns the same `Unknown action` 404 as a missing action, so responses do not reveal which plugins are installed. The namespace makes collisions structurally impossible — a plugin action can never shadow a core action or another plugin's.

Request logs and error messages use the full namespaced name (e.g. `action dns_filtering/device_edit`). See [Plugin Developer Guide](plugin_developer_guide.md) for the plugin-side conventions.

**A sandboxed plugin's actions** are addressed the same way, `{plugin}/{action}`, and run through the same steps (authorization, the input schema, `Idempotency-Key`, the request log, the answer). The site never includes their files: each descriptor is read from `src/logic/{action}_logic.php` at install and kept, and the logic function runs in the plugin's fence. Only the fields the descriptor declares reach it. A call the plugin never ran (it was busy, or cannot run on this server) answers 503 and releases its `Idempotency-Key`; a timeout answers 504. A sandboxed action has no form definition. A sandboxed plugin's sessionless action is a webhook: called with no key, run only once an admin approved it, and held to limits of its own (see [Webhooks](sandboxed_plugins.md#webhooks)). See [Sandboxed Plugins](sandboxed_plugins.md#its-own-api-actions).

**Sessionless actions** (`requires_session => false`: `register`, `password_reset_1`, `password_reset_2`, …) are dispatched **without** key headers — a first-launch client has no credentials yet. HTTPS enforcement and both rate limiters apply unchanged, and failures log like other auth-adjacent traffic. The matching rule for fetching those actions' form definitions is in the Form Definition Endpoint section.

### Action Response Formats

**Success (HTTP 200):**
```json
{
    "api_version": "1.0",
    "success_message": "Action 'register' completed successfully.",
    "redirect": "/page/register-thanks",
    "data": { ... }
}
```

- `redirect` is included when the action would have redirected in the web UI (informational — the API consumer decides what to do with it)
- `data` contains any output data from the logic function

**Validation error (HTTP 422):**
```json
{
    "api_version": "1.0",
    "errortype": "ValidationError",
    "error": "Please correct the errors below",
    "validation_errors": {
        "field_name": "Error message for this field"
    },
    "data": {}
}
```

**Action error (HTTP 422):**
```json
{
    "api_version": "1.0",
    "errortype": "ActionError",
    "error": "This feature is turned off",
    "data": {}
}
```

### Available Actions

The actions most used from outside. `GET /api/v1/actions` lists every action the site offers, with its
inputs. A plugin's action is named `{plugin}/{action}` and answers while that plugin is active.

| Action | Description | Session |
|--------|------------|---------|
| `register` | Register a new user account | No |
| `password_reset_1` | Request password reset email | No |
| `password_reset_2` | Set new password via reset code | No |
| `password_reset_dns` | Ask for a DNS account recovery: returns the TXT record to publish and the private link | No |
| `password_reset_dns_check` | Check the published record (`action=check`) or finish after the wait (`action=finish`, answers `redirect` to the reset page) | No |
| `password_reset_dns_cancel` | Stop a waiting DNS account recovery, by the mailed code or, signed in, by `wait_id` | No |
| `dns_recovery_status` | Whether a DNS account recovery of the caller's account is waiting; `action=cancel` stops it | Yes |
| `recovery_review` | What a DNS account recovery changed on the caller's account; `action=mine` or `not_mine` is the earlier holder's answer, from a browser session in which a passkey older than the recovery was confirmed | Yes |
| `password_set` | Set a first password, for a signed-in account that has none | Yes |
| `password_edit` | Change password (logged in) | Yes |
| `change_password_required` | Forced password change | Yes |
| `contact_preferences` | Update contact preferences | Yes |
| `account_edit` | Update profile fields | Yes |
| `address_edit` | Update address | Yes |
| `phone_numbers_edit` | Update phone numbers | Yes |
| `store/change_tier` | Change subscription tier; `product_version_id` names the price, and is required when the product is sold at more than one | Yes |
| `survey` | Submit survey response | Yes |
| `bookings/booking_slots` | The open times of a booking type (`slug`) between `start` and `end`, in UTC. It books nothing: a booking is made on its page | No |
| `store/cart` | The caller's cart; `r` takes out the line at that position, `rc` a coupon. It adds nothing | Yes |
| `store/cart_clear` | Clear cart | Yes |
| `event_manager/event_register` | Where to register for an event: `is_registered`, `tier_locked`, `registration_message` and `register_urls` (`label`, `link`). It registers no one; a recurring event needs `instance_date`, and without it `redirect` is the next date's page | Yes |
| `event_manager/event_withdraw` | Withdraw from event | Yes |
| `event_manager/event_waiting_list` | Join event waiting list, signed in or as a guest | No |
| `event_manager/event_sessions` | The sessions of an event the caller is registered for; anyone else gets `error_message` | Yes |
| `event_manager/event_sessions_course` | One session of such an event, by `session_number` | Yes |
| `store/orders_recurring_action` | Recurring order action | Yes |
| `passkey_login_options` | Begin passwordless passkey sign-in (WebAuthn request options) | No |
| `passkey_login_verify` | Complete passkey sign-in and establish the browser session | No |
| `passkey_register_options` | Begin passkey enrollment (WebAuthn creation options); requires a recent step-up when the account has a passkey or another second factor, and the current password for a first passkey on an account that has one. `confirm_with_unlocker` says that the step-up comes with `passkey_register_verify`, as its unlocker; `with_root` also asks the new passkey for the root vault's secret, which the browser keeps | Yes |
| `passkey_register_verify` | Complete passkey enrollment and persist the new credential. `unlocker` also lets it open the vault, with `derivation` (its answer to `vault_add_passkey_options`) when creating it made no secret; an unlocker that is a passkey's answer is the recent step-up too | Yes |
| `passkey_stepup_options` | Begin passkey step-up confirmation (WebAuthn request options scoped to the current user, and the names of the passkeys that can answer). `credential_id` asks for that one passkey only | Yes |
| `passkey_stepup_verify` | Complete passkey step-up confirmation, marking the session recently re-verified | Yes |
| `stepup_recovery_code` | Confirm with a one-time vault recovery code (the account half of its key, derived in the browser): spends the code, marks the session recently re-verified, opens no vault | Yes |
| `totp_setup_passkey_options` | Begin the touch that, with the password, lets an account whose keys can only be touched set up an authenticator app; any other account gets `second_factor_required` | Yes |
| `totp_setup_passkey_verify` | Check that touch and `current_password` together; proves the app's set-up and nothing else | Yes |
| `passkey_rename` | Rename an enrolled passkey | Yes |
| `passkey_revoke` | Revoke an enrolled passkey (a consumer's unlocker floor may veto); `sign_out_elsewhere` also ends every other browser, app session, app password and linked device | Yes |
| `vault_setup_options` | Begin Sealed Vault setup (WebAuthn PRF request options); requires an existing account password | Yes |
| `vault_setup_verify` | Complete vault setup: keypair, recovery codes, open the unlock window | Yes |
| `vault_status` | Report the current user's vault setup/unlock status and enrolled unlockers | Yes |
| `app_unlock_start`, `app_unlock_finish` | Set up the phone an app runs on to open Private content by itself ([below](#a-phone-that-opens-private-content)); the app's session key only | Yes |
| `app_unlock_options`, `app_unlock_confirm` | The page `/unlock_app` of that set-up: a passkey, or the passphrase (and the authenticator code) | No |
| `app_unlock_status`, `app_unlock_open`, `app_unlock_lock` | Whether this phone is set up and open, open it with the phone's own key, lock it | Yes |
| `vault_unlock_options` | Begin unlocking the vault with a passkey (userVerification required); also returns the names of the passkeys that can answer | Yes |
| `vault_unlock_passkey` | Complete unlocking the vault with a passkey | Yes |
| `vault_unlock_recovery` | Unlock the vault with a one-time recovery code | Yes |
| `vault_unlock_passphrase` | Unlock the vault with the enrolled passphrase | Yes |
| `vault_lock` | Explicitly lock the vault for the current session | Yes |
| `vault_add_passkey_options` | Begin adding a vault wrapping for another PRF-capable passkey; the verify step takes a fresh unlocker | Yes |
| `vault_add_passkey_verify` | Complete adding a vault wrapping for another PRF-capable passkey | Yes |
| `vault_regenerate_codes` | Invalidate all recovery codes and issue a fresh set; requires a recent step-up and a fresh unlocker in the same request, and an unlocker that is a passkey's answer is both | Yes |
| `vault_passphrase_enroll` | Enroll or replace the vault passphrase, for an account whose passkeys cannot hold a key; requires a recent step-up and a fresh unlocker in the same request | Yes |
| `vault_passphrase_remove` | Remove the vault passphrase; requires a recent step-up | Yes |
| `vault_rotate_options` | Begin vault key rotation (WebAuthn PRF request options) | Yes |
| `vault_rotate_verify` | Complete vault key rotation: fresh keypair, consumer re-seal, recovery codes replaced | Yes |

See [Passkeys](passkeys.md) for the WebAuthn ceremonies behind the `passkey_*` actions, and
[Sealed Vault](sealed_vault.md) for the `vault_*` ones.

### A phone that opens Private content

The app on a phone can open its person's account vault with a key it keeps behind Face ID or a fingerprint ([Sealed Vault § A phone that opens the vault](sealed_vault.md#a-phone-that-opens-the-vault)). Five actions take the app's session key and no other credential:

| Action | Input | Answer |
|---|---|---|
| `app_unlock_start` | `platform` (`ios`, `android`), `return_scheme`, `host` (the site address the app is signed in to), `x_public` (X-Wing public key), `chip_public` (P-256 point, left out without a security chip) | `request`, `page_url` to open in the phone's browser sheet, `expires_in` |
| `app_unlock_finish` | `request`, `code` (from the link the page returned to), `holder` | `set_up`, `unlocked`, `ends_time` |
| `app_unlock_status` | none | `vault` (the person has one), `phone` (`fingerprint`, `sealed`, `chip_ephemeral`; null while the phone is not set up), `unlocked`, `ends_time` |
| `app_unlock_open` | `answer` (the KEK), `sealed_hash` (SHA-256 of the sealed bytes it answers, hex), `holder` | `unlocked`, `ends_time` |
| `app_unlock_lock` | none | `locked` |

Keys and answers are base64url without padding. `holder` is the SHA-256, in hex, of a secret the app draws for this window and keeps in memory only. It sends the secret itself as **`X-Joinery-Unlock`** with every request that should read Private content. Without the header, or with another window's secret, the request is answered as any request of a locked vault is: never an error, `locked: true` where the content would be. `ends_time` is when the window ends at the latest (UTC).

`fingerprint` is the SHA-256, in hex, of the two public keys joined, so an app can tell that the row is for the keys it holds.

`app_unlock_options` and `app_unlock_confirm` belong to the page `/unlock_app` alone: same-origin calls, signed in or not.

A refusal is a 422 with a sentence for the person in `error` and a `reason` for the app in `data`:

| `reason` | What the app does |
|---|---|
| `expired` | the set-up took too long or was ended: start again |
| `ask_again` | the sealed bytes have changed: `app_unlock_status`, then once more |
| `set_up_again` | this phone opens nothing any more: drop its keys and offer the set-up |
| `try_again` | trouble on the server, nothing was used up: offer a retry |
| `wait` | too many tries: say the sentence |
| `code` | the authenticator code is missing or wrong (on the page) |
| `refused` | say the sentence |

### Drive actions and the chunk-upload endpoint

The member Drive exposes its verbs as sessioned `drive_*` actions —
`drive_folder_create`, `drive_rename`, `drive_move`, `drive_trash`,
`drive_restore`, `drive_delete_forever`, `drive_list` (each file it can show in
the page carries `preview_kind`, and each the caller can edit there `text_editor`), `drive_shares`,
`drive_share_sync`, `drive_link_create`, `drive_link_revoke`, `drive_versions`,
`drive_version_restore`, `drive_version_delete`, `drive_changes`, and the two
upload actions below.
**`file_text`** (`file_id`) answers a stored file's words, for any file the caller may
download; see [Document Text](document_text.md#the-preview-window).
Uploads use a resumable protocol rather than a single multipart POST:

- **`drive_upload_init`** opens an upload (or dedup-completes immediately when the
  client's `sha256` matches a blob the caller already possesses through their own
  files/versions), returning `{upload_token, chunk_bytes}`.
- **`PUT /api/v1/drive_upload/{token}`** — a raw-body binary endpoint (not an
  action; a pre-CRUD branch in `apiv1.php`). Chunks are **sequential**: the request
  carries `Content-Range: bytes <start>-<end>/<total>` and `<start>` must equal the
  server's `received_bytes`, else **409** with `{received_bytes}` to resume. `GET`
  returns `{received_bytes, expected_bytes}`. These requests use a dedicated
  **`api_upload`** rate-limit bucket (`api_upload_rate_limit_requests` /
  `api_upload_rate_limit_window`) so a multi-GB upload never exhausts the general
  1,000/hr budget; the transport logs each request's actual outcome into that
  bucket (success on 2xx, failure with status code otherwise).
- **`drive_upload_complete`** verifies the bytes, enforces the storage quota at
  the boundary, and ingests (retry-safe via `Idempotency-Key`).

#### Uploading something that is not a Drive file

The transport above is the only way a file larger than one web request reaches the
server, so it is not reserved for Drive. A subsystem that registered a purpose
opens its uploads with **`upload_init`** (a required **`purpose`**, plus `name`,
`size_bytes`, optional `sha256` and `mime_type`, and whatever the purpose's
`authorize` hook reads) and finishes them with **`upload_complete`**. Both are
ungated, so a site with Drive switched off still takes the upload. The purpose
names an entry in `UploadPurposeRegistry`, which supplies the policy: who may
upload, what origin tag the resulting `File` carries, and what happens once it
exists. Both refuse a Drive upload; Drive's own `drive_upload_init` and
`drive_upload_complete` keep their `drive_active` gate.

The bytes travel over the same `PUT /api/v1/drive_upload/{token}` transport, whose
name is historical.

A non-Drive purpose takes the same three steps and skips everything Drive-specific:
no quota, no folder, no encryption, no dedup short-circuit. The purpose is recorded
on the upload at init (`fup_purpose`), so an upload cannot be opened under one
purpose and completed as another to borrow its policy. `upload_complete`
returns `{file: {id, name, size_bytes, mime_type, source}}` for these.

Shipped purposes: **`mail_import_archive`** (a mail archive being imported into a
mailbox — see the [Mailbox plugin](../plugins/mailbox/docs/overview.md)) and
**`boards_attachment`** (a file attached to a board card — see the
[Boards plugin](../plugins/boards/docs/overview.md)). A plugin adds
one with an entry under `contracts.upload_purpose` in its `plugin.json` (the
fields are in `includes/UploadPurposeRegistry.php`); see
`specs/implemented/chunked_upload_purposes.md`.

`drive_share_sync`'s `grants` body field is a JSON **object** (grantee → role), so
it is validated in the logic and passes through the descriptor boundary untouched.
See [Drive](drive.md) for the full protocol and access model.

Plugin action surfaces are documented with their plugin (e.g. the DNS filtering surface in [plugins/dns_filtering/docs/overview.md](../plugins/dns_filtering/docs/overview.md)) and appear in the discovery endpoint below.

### Action Discovery Endpoint

```
GET /api/v1/actions
```

Returns a list of all available actions with descriptions. Useful for API consumers to programmatically determine what actions are available. Actions from active plugins are listed under their namespaced name (`{plugin}/{action}`) with the same fields.

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "Available actions",
    "data": {
        "register": {
            "description": "Register a new user account",
            "requires_session": false,
            "input": null,
            "has_form": true
        },
        "event_manager/event_withdraw": {
            "description": "Withdraw the current user from an event registration.",
            "requires_session": true,
            "input": {
                "evr_event_registrant_id": {"type": "int", "required": true, "label": "Event registrant ID"},
                "confirm": {"type": "bool", "required": true, "label": "Confirmation flag"}
            },
            "has_form": false
        }
    }
}
```

`input` is the action's typed input schema from its descriptor — the same
schema the action endpoint validates against; `null` when the descriptor
declares none. `has_form` indicates whether the action
exposes a server-driven form definition (below).

## Form Definition Endpoint

```
GET /api/v1/form/{action_name}
```

Returns the action's form as a JSON **definition** — fields, labels, prefilled values, validation rules, visibility rules — built by the action's form builder function and rendered through `FormWriterV2JSON`. Native apps render the definition with a generic form renderer and submit through the normal action endpoint; the schema reference, builder convention, and supported field types are documented in [docs/formwriter.md](formwriter.md#11-json-output-mode-server-driven-forms).

`visibility_rules` may appear on `drop`, `checkbox`, `radio`, and radio `checkbox_list` fields. The native renderer reads the current rule key by the trigger's type — a `drop`/`radio` keys on the selected option value, a `checkbox` keys on `checked`/`unchecked` — matching web behavior exactly (see [FormWriter §6](formwriter.md#6-field-visibility)).

A form is served iff the action's logic file defines **both** `{action_name}_logic_descriptor()` and `{action_name}_logic_form()` (reflected in the discovery endpoint's `has_form` flag).

**Authentication mirrors the action's `requires_session` declaration:**

- Sessioned forms require the standard key headers; the definition is prefilled with the acting user's data. Like other reads, write-only keys (permission 2) get 403.
- Sessionless forms (`register`, `password_reset_1`, `password_reset_2`) are served **without** key headers — a first-launch client has no credentials yet. HTTPS enforcement and both rate limiters apply unchanged.

Query parameters are passed to the builder as request context (e.g. `GET /api/v1/form/password_reset_2?act_code=...` round-trips the reset code into the form's hidden field).

**Response:**
```json
{
    "api_version": "1.0",
    "success_message": "Form definition for 'account_edit'",
    "data": {
        "schema_version": 1,
        "form": {
            "name": "account_edit",
            "submit_to": "/api/v1/action/account_edit",
            "submit_label": "Submit"
        },
        "fields": [
            {"type": "text", "name": "usr_first_name", "label": "First Name",
             "value": "Jeremy", "maxlength": 255},
            {"type": "drop", "name": "usr_timezone", "label": "Your Time Zone",
             "value": "America/Chicago", "options": {"America/Chicago": "America/Chicago"}}
        ]
    }
}
```

Submissions go to `POST /api/v1/action/{action_name}` with a JSON body whose keys match the web form's POST exactly; validation failures return the standard 422 response with the field-keyed `validation_errors` map.

**Errors:** unknown action, action without a form builder → 404; non-GET method → 405; missing/invalid key on a sessioned form → standard authentication errors; a builder using a non-serializable construct → 500 `ActionError`.

## Management API (Read-Only)

The `/api/v1/management/*` namespace is a separate **read-only** surface used by the server_manager management node to observe managed nodes (stats, version, backup files, error log). It is **not part of the public CRUD API**: endpoints don't map to SystemBase models and have their own convention.

### Authorization

Management endpoints reuse the existing `apk_api_keys` table unchanged. Two gates, both checked before the endpoint is resolved:

- **Machine keys only.** The key's `apk_type` must be `machine`. Session keys minted by `auth/login` get 403 here regardless of who owns them — a superadmin logging into a phone app must not hold a management-node credential. This boundary is pinned by a dedicated test in `tests/functional/api/session_keys_test.php`; treat that test as load-bearing.
- **Superadmin owner.** The key's owning user must have `usr_permission >= 10`.
- `apk_permission` (1–4 CRUD gradient) is NOT a gate here — it is **orthogonal** to the management check. A superadmin's machine key with `apk_permission = 1` (read-only CRUD) can call management endpoints; a permission-5 admin's key cannot, regardless of `apk_permission`.
- All other existing auth checks (active, not deleted, not expired, IP restriction, secret verification) apply unchanged — management dispatch only happens after `apiv1.php`'s full auth chain has passed.

### Endpoints

All under `/api/v1/management/`, all `GET`, all return the standard success envelope.

| Endpoint | Description |
|----------|-------------|
| `health` | Liveness probe: `{ok: true, version: "…"}` — used by `JobCommandBuilder::probe_api_health()` |
| `stats` | Disk, memory (inside a container, the site's own cgroup out of its limit), load, uptime, PostgreSQL liveness, Joinery version, DB list, cron health, and a `backups` block reporting each backup profile (`site`, `manager`) — whether it is scheduled, its last run and outcome, whether that run reached the bucket, and the fingerprint of the recovery key it sealed to |
| `version` | System version, schema version, per-plugin versions |
| `databases` | List of PostgreSQL databases accessible to the site |
| `errors/recent` | Last N error.log lines that record a PHP error, a warning or an uncaught exception (default 20, cap 200) |
| `backups/list` | Files in `/backups/` with size and date |

Discovery: `GET /api/v1/management` lists every endpoint with its method and description. Parallels `/api/v1/actions`.

### Adding a management endpoint

Convention-based, mirrors the action-endpoints layout. A single file defines two functions:

```php
// includes/management_api/my_thing_handler.php

function my_thing_handler($request) {
    return ['value' => 42];   // non-null array → router wraps with api_success()
}

function my_thing_handler_api() {
    return [
        'method' => 'GET',
        'description' => 'What this endpoint does',
    ];
}
```

`$request` is an associative array: `method`, `path`, `query` (`$_GET`), `body` (decoded JSON for non-GET), `headers`. Handlers should use `$request` rather than touching `$_GET`/`$_POST` directly. A handler returns an array; the router wraps it in the success envelope.

Nested paths mirror subdirectories: `includes/management_api/backups/list_handler.php` → `GET /api/v1/management/backups/list` → function `backups_list_handler()`.

**Key naming.** Handlers currently differ on names for shared concepts (`version` vs `system_version` vs `joinery_version`; `db_list` vs `databases`). Because the dashboard reads nodes that upgrade on their own schedules, a key rename requires the server_manager reader to accept both names until every node is current — so renames are never worth a standalone change. When you modify a handler for other reasons, align its keys with its siblings and update the server_manager readers in the same change.

### Writes? Not here.

The management API is permanently read-only, so a stolen key cannot change a site. An operation that changes a node (a backup, a restore, an upgrade, a deletion) is a primitive its own agent runs: see [Adding a New Job Type](../plugins/server_manager/docs/overview.md#adding-a-new-job-type).

## Error Types

### CRUD Error Types

| Status | Error Type | Meaning |
|--------|-----------|---------|
| 400 | AuthenticationError | Missing headers, invalid key, deleted user, missing login fields |
| 400 | TransactionError | Object not found, validation failure, a value the database refused, invalid object name. The message is the model's own refusal, or one fixed sentence for a value the database refused; the database's own text never leaves |
| 423 | VaultLocked | The record's content is sealed and nobody who can open it is present: unlock, then retry |
| 500 | ServerError | A fault on this site: recorded, with an [`error_ref`](#error-references) |
| 401 | AuthenticationError | Wrong secret, bad login credentials, IP restricted, inactive/expired/revoked key |
| 403 | AuthenticationError | Insufficient permission; machine key on `auth/logout`; session key on `management/*` |
| 426 | SecurityError | HTTPS required |
| 426 | UpgradeRequired | `client_version` below the configured minimum for this `client_app` |
| 429 | RateLimitError | Rate limit exceeded |

### Action Error Types

| Status | Error Type | Meaning |
|--------|-----------|---------|
| 404 | ActionError | Unknown action name or action not available via API |
| 405 | ActionError | Wrong HTTP method (actions require POST) |
| 409 | ActionError | `Idempotency-Key` reused with a different body/action, or its original request is still in progress |
| 422 | ActionError | Business logic error (e.g., feature disabled, invalid state) |
| 422 | ValidationError | Input validation failed — check `validation_errors` for field-level detail |
| 429 | ActionError | An action's own rate limit (the mailbox read budget on a program's credential): `data.retry_after_seconds` says when to try again and is sent as `Retry-After` |

An action's refusal is 422 unless its error data names another status in
`http_status` (400 to 599); a 429 that carries `retry_after_seconds` also sends
it as the `Retry-After` header.

## Request Logging

All API requests are logged for audit purposes. Logs include: feature, action, IP address, user ID, success/failure, HTTP status code, response time, and — once authentication has passed — the API key type (`rql_api_key_type`), so audit queries can separate machine from session traffic. Secret keys, passwords, and request bodies are never logged.

Logs are retained for a configurable period (default: 90 days) and automatically cleaned up by a scheduled task.
