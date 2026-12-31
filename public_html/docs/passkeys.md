# Passkeys

Core, platform-wide WebAuthn: passkey sign-in, step-up confirmation, and PRF-based
secret derivation. `includes/PasskeyService.php` is the single owner of every
ceremony — consumers never touch the underlying library or handle raw WebAuthn
JSON themselves.

Gated by the `passkeys_enabled` setting — an emergency kill switch, on by
default (vault setup and protected mailboxes depend on passkeys). Every
endpoint and UI entry point checks it and fails closed (404/hidden) when off.

This doc covers the *mechanics*. The account-level rules — which door a passkey
may open, when passwordless sign-in is allowed, what each sensitive action
demands — are defined once in [Account Security](account_security.md).

## Library

Wraps [`web-auth/webauthn-lib`](https://github.com/web-auth/webauthn-lib)
(pure-PHP, no Symfony framework pulled in), pinned to the **5.3** line —
`composer.json` declares `^5.0`; the exact installed version is `web-auth/webauthn-lib:5.3.17`.
This is the only maintained PHP WebAuthn library with first-class PRF support
(`Webauthn\AuthenticationExtensions\PseudoRandomFunctionInputExtensionBuilder`),
which is the deciding feature for secret derivation. Reference its docs at
webauthn-doc.spomky-labs.com for ceremony internals beyond what's summarized here.

The 5.3 API is built around `Webauthn\CredentialRecord` (not the older, deprecated
`PublicKeyCredentialSource`) and a `Webauthn\CeremonyStep\CeremonyStepManager` — a
pipeline of individual verification steps (challenge match, origin, rpId hash,
signature, counter, etc.) assembled once per request by `CeremonyStepManagerFactory`
and reused across every ceremony call in `PasskeyService`.

## The ceremonies

| Ceremony | Service methods | Purpose |
|---|---|---|
| Registration | `getRegistrationOptions()` / `verifyRegistration()` | Enroll a new credential on a signed-in session |
| Authentication | `getAuthenticationOptions()` / `verifyAuthentication()` | Passwordless sign-in on the website, after the account checks every sign-in door shares (`ApiAuth::accountRefusal()`) |
| Password reset | `getAuthenticationOptions()` / `verifyAccount($response, false)` | Names the account a passkey proves and opens no session |
| App sign-in | `useCeremonyToken()` + `getAuthenticationOptions(null, 'required')` / `verifySignInAssertion()` | Passwordless sign-in from an Android app the site vouches for (see [App sign-in](#app-sign-in)) |
| Step-up | `getStepUpOptions()` / `verifyStepUp()`; asked with `SessionControl::has_recent_second_factor()` | Re-confirm with an existing passkey before a sensitive action (user verification required) |
| Second factor at password sign-in | `getSecondFactorOptions()` / `verifySecondFactor()` | The passkey beside the password. User verification required, except of a key that [can only be touched](#keys-that-can-only-be-touched) |
| Authenticator app set-up | `getAppSetupOptions()` / `verifyAppSetup()` / `appSetupProven()` | A touch and the password together, for an account whose keys can only be touched |
| Secret derivation | `getDerivationOptions()` / `verifyDerivation()` | WebAuthn PRF extension — a stable 32-byte secret per (credential, context) that the server never holds at rest |
| Signing a statement | `getSigningOptions()` / `verifySigning()` | A passkey signs a caller's statement: the caller's 32-byte challenge is the statement's hash (user verification required) |

A derivation ceremony may be **scoped to named credentials**:
`getDerivationOptions($user, $context, $credential_ids)` restricts
`allowCredentials` to that subset. A caller acting on one particular passkey must
scope it, because the browser decides which credential answers an unscoped
prompt — the caller that adds a vault unlocker always does. An empty array means
"no opinion" and offers every live credential, never nothing: an empty
`allowCredentials` on an unlock path is a lockout.

Each `get*Options()` call but `getSigningOptions()` mints a random 32-byte challenge, stashes it in
`pks_passkey_ceremonies` keyed by a fingerprint of the browser-session id
(`PasskeyCeremony::sessionKey()`, never the id itself) and tagged with a
purpose string and a five-minute expiry, and returns a JSON-ready options array
for the browser. Each `verify*()` call reads the stashed challenge, **deletes it
immediately** (single-use — a replay finds nothing), and only then runs the
WebAuthn verification. A mismatched purpose or an expired stash raises
`PasskeyException`. Ceremony state lives in that table rather than `$_SESSION`
because browser-session API requests are read-only on the web session (`ApiAuth`
releases the session lock before dispatch); the step-up-verified marker, the
proof for an authenticator app's set-up (kind `app_setup`) and a sign-in's demand
for verification (kind `must_verify`) are rows of the same table. One ceremony is in flight per session and purpose — a new
options call replaces that purpose's pending challenge and leaves the others, so one
request can carry two answers (a new passkey's and an unlocker's) — and expired rows
are swept on every stash. A challenge is deleted as it is read, so of two requests
carrying one answer only one is taken.

RP ID and origin come from the site's own domain, in lower case as browsers send it
(`LibraryFunctions::get_absolute_url()`) — there is no separate RP-ID/origin
setting.

**A passkey belongs to the domain it was made on.** Each credential records its
RP ID (`pkc_rp_id`, stamped at registration). After the site moves to another
domain, a passkey made under the old one can never sign in or unlock anything
here, so it counts nowhere: `MultiPasskey` returns only passkeys made for the
current domain (`Passkey::works_here()`, `Passkey::current_rp_id()`), so it is
no second factor (`SessionControl::user_has_second_factor()`), no vault
unlocker for the unlocker floor, and not a factor in the admin second-factor
notice.

**A passkey with no RP ID recorded may not work here**
(`Passkey::address_known()`). It was enrolled before the column existed and has
not been used since, so it could be from an earlier domain of the site, or from
the site this database was copied from. It is still a second factor, so the
doubt lets nobody past one, but the unlocker floor and the recovery readiness
page do not count it as a way into a vault. The security page and the admin user
page say it may not work; "Check" in the security page's Actions menu asks for
that one passkey (`passkey_stepup_options` with `credential_id`), and any answer
here records the domain and settles it. It also settles every passkey made or
used since that one was made (`Passkey::settle_addresses()`): the site had this
domain already then.

The lists a person removes passkeys from ask for every one (`any_domain`, which
`PasskeyService::listCredentials()` and the security page's collection read
pass): the member security page and the admin user page show a passkey of
another domain as one that doesn't work here, naming the domain it was made for,
and offer only its removal, which the unlocker
floor never refuses. Moving a domain back makes them count again. An account left
with no working second factor by a move is held to enrolling a new one
([Account Security](account_security.md#re-enrollment-after-a-domain-move)).
The domain is the host of the `webDir` setting, lower-cased, never what a
request says; with no `webDir`, no passkey is judged by domain. `manage_domain.sh`
warns before a move what it would stop (`DomainBoundCredentials`), and
`reconcile_site.sh` warns when a restore gives a site a new name.

Attestation conveyance is `none`; the credential's public key algorithm
is restricted to ES256/RS256. Registration asks for a discoverable credential
(`residentKey: preferred` — usernameless sign-in with an empty `allowCredentials`
list only works with resident keys; `preferred`, not `required`, so old security
keys still enroll).

**Sign-in options never say who has an account.** For a typed name the
allow list is that account's passkeys; for a name with no account, or an
account with no passkey, it is one to three made-up credential ids
(`PasskeyService::decoyCredentialIds()`): worked out from the name with a key
only the site holds (`SecretBox::purposeKey()`), so the same name gets the
same ids on every ask, in the lengths real authenticators use. No
authenticator holds them, so nothing can be signed with one. With no name
typed the list is empty and any passkey on the device may answer. The
password-reset passkey door gives the same answer. Asking by name is limited to
40 in 15 minutes from one network, both pages together and whatever the answers
were (`PasskeyService::mayAskByName()`).

**A person's own list says how each passkey is reached.** The lists a signed-in
person is asked from (step-up, unlock, the second factor, the ones a registration
leaves out) carry WebAuthn's `transports` from `Passkey::reached_by()`, so the
browser asks for a phone, a computer or a key as fits. What was reported when the
passkey was added is widened where it was only how it was reached that day: a
security key added by cable may be tapped, and a passkey kept in an account may
be on a phone. The list for a typed name leaves it out, because it would tell a
real passkey from a made-up one.

**An account holds at most 50 passkeys** (`PasskeyService::MAX_PASSKEYS`): a
browser refuses a list of more than 64, which would leave none of them usable.

Sign-count regression is flagged, not fatal (`PasskeyFlaggingCounterChecker`):
synced passkeys (iCloud Keychain, Google Password Manager) legitimately report a
counter of 0 on every use, so only a genuine same-or-lower nonzero counter logs a
warning to the error log — no assertion is rejected on that basis alone.

**The vault-activation flip** (docs/sealed_vault.md): passwordless sign-in is
withdrawn from any account that has a [Sealed Vault](sealed_vault.md) —
`logic/passkey_login_verify_logic.php` hands `verifyAuthentication()` a check
that runs once the assertion has verified and before any session opens; for a
vault holder it refuses, pointing the user at their password, and the visitor's
session stays as it was, so the password form on the page still works.
The options step says nothing of it: a vault holder is told only after the
passkey is proved, so a typed name never reveals that its account has a vault.
Step-up and vault-unlock ceremonies are unaffected — only passwordless
sign-in is withdrawn.

## Persistence

`data/passkey_credentials_class.php` defines `Passkey` / `MultiPasskey` over
`pkc_passkey_credentials`. One row per enrolled credential:

- `pkc_credential_id` — base64url of the raw WebAuthn credential id; the lookup
  key on every assertion. A partial unique index enforces one *live* row per
  credential id (`WHERE pkc_delete_time IS NULL`) so a revoked credential can be
  re-enrolled.
- `pkc_source_json` — the library's serialized `CredentialRecord`. Authoritative:
  every ceremony round-trips through it. Never exported over the API
  (`$api_unreadable_fields`).
- `pkc_sign_count`, `pkc_transports`, `pkc_aaguid`, `pkc_prf_capable`,
  `pkc_discoverable`, `pkc_attachment`, `pkc_label`, `pkc_create_time`,
  `pkc_last_used_time` — denormalized-on-write conveniences for lookup, UI
  display, and capability detection.

The model is API-readable **owner-only** — `Passkey::authenticate_read` is
tightened past the owner-or-class-level default because passkeys are authentication
credentials: no one but the owner has a reason to read them, staff included
(admin surfaces manage users, not credentials). Any caller's collection read
returns only their own rows. Not API-writable — rename and revoke are actions
with their own authorization and side effects, not raw CRUD.

### Capability detection

A U2F-only security key enrolls as a passkey and signs in fine, but it can never
unlock a [Sealed Vault](sealed_vault.md): it can neither verify a user nor
evaluate hmac-secret. `Passkey::vault_capability()` is the one place that answer
is decided, and it returns one of three states derived on read from stored
signals:

| State | Means | Built from |
|---|---|---|
| `capable` | Has evaluated PRF at least once | `pkc_prf_capable`, which `verifyDerivation()` sets on the first success |
| `incapable` | The browser fell back to CTAP1 — can never unlock a vault | Either evidence set below |
| `unknown` | Not proven either way | Everything else |

Two independent evidence sets reach `incapable`, and either is sufficient. The
first is what registration records: PRF not reported, the credential explicitly
non-discoverable (`pkc_discoverable`), and attachment explicitly `cross-platform`
(`pkc_attachment`). **All three must be known and negative** — a null is the
absence of a signal, not a negative one. The second reads the serialized
`CredentialRecord`'s `uvInitialized`, a latch set at registration and raised by
the first assertion that verifies the user, which therefore reads false only for
a credential that has never verified a user in its life; paired with transports
that exclude `internal`, that is the same conclusion for credentials enrolled
before the two columns existed.

The distinction that makes this work: **a FIDO2 authenticator reports
`prf.enabled` at creation whether or not a PIN is set.** hmac-secret is a
capability of the key, not a permission granted by the PIN. So a key that reports
no PRF, made no discoverable credential, and is not built into the device is one
the browser could only reach over CTAP1.

`unknown` is deliberately **permissive** — the ceremony is still offered and still
allowed to run. Windows Hello omits `prf.enabled` at creation and evaluates PRF
fine at assertion, so registration-time reporting must never be the thing that
stops an attempt. Only `incapable` is acted on, and only in one direction:
withholding a vault action. The page never says why a key is `incapable`, because
it does not know: an old U2F key, an app that cannot hold a key, and a newer key
added with no PIN in a browser that reports no PRF all read the same, and the last
is cured by setting a PIN and adding it again. Withholding is provably safe,
because a credential that has never completed a derivation cannot hold a
wrapping — excluding it can never remove a working unlocker.

### Keys that can only be touched

An old U2F key, or a FIDO2 key with no PIN, answers with a touch and proves
nothing about who touched it. `Passkey::touch_only()` says whether a passkey is
one: it has never verified its user (`uvInitialized`, above), and it is a key of
its own. `pkc_attachment` decides the second part (`cross-platform` yes,
`platform` no); only where it is empty do the transports decide, and a
credential that records neither is not touch-only. It is not `vault_capability()`
`incapable`, which keys that can verify a user also reach. The first verified
answer ends it for good.

Where such a key is taken:

- **At password sign-in** a touch is enough. `getSecondFactorOptions()` asks for
  verification as `preferred` when the account holds such a key and `required`
  otherwise; a browser still asks a key that has a PIN for it.
  `verifySecondFactor()` requires verification of every other key, judged on its
  record as it stood before the answer. A key that can verify and did not is
  refused, and the next ceremony of that sign-in asks `required`. A step-up is
  marked only when the answer itself was verified, so a touch signs in and
  confirms nothing sensitive.
- **At "Sign in with a passkey"** only for an account that has no password, and
  only from such a key. Otherwise `verifyAuthentication()` refuses an answer that was only a touch, whatever
  key gave it: a key that can only be touched is told to sign in with the
  password and then the touch, any other is asked again with verification
  `required`. When the account has an authenticator app, the touch opens no
  session: `owesCode()` is true and the sign-in waits at `/verify-totp` for the
  app's code alone.
- **To set up an authenticator app**, together with the account's password, when
  every factor the account holds is such a key
  (`SessionControl::only_touch_factors()`). See
  [Account Security](account_security.md#enrollment-is-guarded).
- **Not for anything sensitive.** Step-up, the second factor of a password
  reset, signing and vault unlock require verification of every key, and so does
  a password reset that a passkey authorizes on its own.

An account whose only key records neither attachment nor transports cannot sign
in with its touch and is not offered the app set-up: its owner needs an
administrator to [remove the passkey](account_security.md#administrative-factor-reset).

`vault_capability` and `touch_only` ride along on the API export as derived
fields, so the owner's security page and the [lab](#diagnostics) read the same
answer rather than each re-deriving it.

## Consumer contract

Every PRF consumer today is a [Sealed Vault](sealed_vault.md) scope, one context
each: `vault-kek` (the server-custody account vault, whose KEK is sent to the
server), and the client-custody contexts — `vault-root-kek` (the root vault) and
one per content vault (`vault-mail-kek`, `vault-passwords-kek`, `vault-drive-kek`, …,
derived from the scope name) — whose
KEK is derived and used **only in the browser** and never transmitted. The
distinct per-scope context is what guarantees one scope's KEK can never unwrap
another's key.

**Two outputs from one touch.** `getDerivationOptions(..., $second_context)`
asks the authenticator for two PRF outputs in one assertion
(`prf.eval.first` and `prf.eval.second`). The vault's one unlock asks for
`vault-kek` and `vault-root-kek` together
([One vault](sealed_vault.md#one-vault)). `JoineryPasskeys.derive()` returns
the second output apart (`secondOutput`) and deletes it from the response it
hands back for posting; the server reads only `results.first` and refuses a
response that still carries a second (`VaultCeremonies::assertNoSecondPrfOutput()`).
An authenticator that returns only the first output is asked again with the
second context alone, which gives the same bytes.

**A context is DERIVED from its scope name, never declared.**
`VaultScopes::prfContext($scope)` returns `vault-{scope}-kek`, with the single
grandfathered exception `user` → `vault-kek`, and
`PasskeyService::allowedPrfContexts()` is computed over the registered scopes.
That is the isolation property, made structural rather than trusted: a declared
context is a footgun with no floor under it, because a developer who copies
another plugin's declaration and forgets to change the string silently merges
two scopes' unlocks — one tap would open both. Deriving from the name, which the
scope registry already keeps unique, makes that mistake unrepresentable.

Every derivation request sets `userVerification: required` (not merely
`preferred`, unlike sign-in), since a vault unlock demands device user
verification. A feature that wants a client-held encryption key beyond the vault
is a **PRF consumer** in the same shape:

1. Call `PasskeyService::getDerivationOptions($user, $context)` /
   `verifyDerivation($client_response_json, $context)`. `$context` must be one of
   `PasskeyService::allowedPrfContexts()` — declare a vault scope and its context
   follows. The context is hashed into a fixed, deterministic PRF salt, so the
   same context always evaluates the same secret for a given credential.
2. `verifyDerivation()` returns `[User $user, Passkey $credential, string $prf_output_32]`.
   The 32-byte output is per-**credential** — two enrolled passkeys derive two
   different secrets for the same context. A consumer holds one wrapping of its
   protected key per credential the user has activated for it
   (`PasskeyService::listCredentials($user)` to enumerate credentials).
   `pkc_prf_capable` is registration-time reporting and is never load-bearing:
   within whatever subset a caller scopes to, derivation options list **every**
   live credential (the ceremony itself is the capability test — some
   authenticators, notably Windows Hello, omit the creation-time report while
   evaluating PRF fine), and a successful `verifyDerivation()` upgrades a false
   flag to true from that evidence. The one credential a consumer may drop is
   one `Passkey::vault_capability()` reports as `incapable`, which by
   construction can hold no wrapping.
3. The derived secret is produced in the browser and transits TLS to the server,
   which uses it transiently (e.g. as a KEK) and holds it at most in session RAM —
   never at rest.

### Signing a statement

`getSigningOptions(User $user, string $challenge)` takes the caller's own 32 bytes as the challenge, normally the SHA-256 of a text the passkey is to sign. Nothing is stashed: the caller keeps what the challenge was made from, and owns its single use, because it often has no browser session to key a stash by (Joinery Sign's signer has only a link). The allow list is the user's live passkeys on this domain, with user verification required.

`verifySigning($client_response_json, $user, $challenge)` checks the assertion as a step-up does (origin, RP ID, challenge, user verification, signature, counter), refuses a passkey that is not the user's or was made for another domain, and sets no step-up marker. It answers what a third party needs to check the signature again without this site: the passkey's id, when it was enrolled, its public key as PEM (from the stored COSE key), and the raw authenticator data, client data and signature in base64url. The signature is over `authenticatorData || SHA-256(clientDataJSON)`, and the client data carries the challenge, so `openssl dgst -sha256 -verify` with that key checks the statement.

Both refuse with `PasskeyException` while `passkeys_enabled` is off. The consumer is Joinery Sign ([Passkey signers](../plugins/sign/docs/overview.md#passkey-signers)).

### Revocation veto hook

Before soft-deleting a credential, `PasskeyService::revoke()` consults a registry
of veto callbacks in registration order:

```php
PasskeyService::onPreRevoke(function (int $user_id, int $credential_id, array $context) {
    // throw PasskeyRevocationVetoException('reason') to block the revocation
});
```

A callback throws `PasskeyRevocationVetoException($reason)` to refuse the
revocation; `revoke()` re-throws it and does **not** delete the row. The message
surfaces to the user verbatim. `revoke()` throws the same exception itself for the
account's only way in: its last passkey, with no password and no email address
that can set one. This is a plain callback registry rather than the
platform signal bus (`SignalBus::dispatch()`) because the bus catches and logs
subscriber exceptions rather than propagating them — it cannot veto synchronously.
A consumer (e.g. the mail unlock floor) subscribes at bootstrap and vetoes when
deleting its wrapping for that credential would strand its protected key.

`$context` says who ordered the revocation. It is empty for `revoke()`, the
self-service path where the account holder removes their own credential, and
`['admin_reset' => true]` for `adminRevoke()`. A two-parameter callback is still
valid — PHP passes the extra argument to a user-defined callable without
complaint — so a consumer that draws no distinction ignores it.

### Administrative revocation

`PasskeyService::adminRevoke(int $credential_id, User $target, ?User $acting_admin = null)`
removes a credential from someone else's account: the superadmin's recovery
lever for a user who lost the authenticator holding it. The credential is
loaded as owned by `$target`, both registries run exactly as they do for
`revoke()`, and one `[ADMIN_2FA_RESET]` line names the acting admin, or
`server` when there is none: `reset_admin_password.php --clear-second-factor`,
run by whoever holds the server. Authority
is the caller's to establish — the service logs `$acting_admin`, it does not
check them. The admin user page is where that gating lives; see
[Account Security](account_security.md#administrative-factor-reset).

The two vetoes the vault registers answer `$context` differently, and the
difference is the whole point of passing it:

- **The unlocker floor ignores it.** Stripping the last unlocker from an
  encrypted vault destroys data that cannot be recreated, so it is refused on
  every path, with no override and no force flag.
- **The possession-factor invariant honors it.** Refusing to leave a vault
  holder without a possession factor is a posture rule, and kept strictly it
  deadlocks the very user an administrative reset exists to rescue. An admin may
  accept it knowingly, because the vault re-enrollment gate forces a replacement
  factor at that user's next page load.

## API surface

Ten descriptor-declared actions under `/api/v1/action/*` (see [API](api.md) for the
full table) plus the free CRUD read `GET /api/v1/Passkeys` for the credential
list — no bespoke listing endpoint. Enrollment waits for the account's email
address to be confirmed ([Account Security](account_security.md#enrollment-is-guarded)),
and always demands proof beyond the session cookie: a second (or later) passkey requires a fresh step-up,
and the very first passkey (nothing to step up with yet) requires the
account password (`current_password` in the `passkey_register_options` body).
Accounts with no password (e.g. OAuth-only) have only the session as an anchor
for the bootstrap enrollment. For a vault holder the answer that lets the new
passkey open the vault is that step-up: the page passes `confirm_with_unlocker`
to `passkey_register_options` and sends the answer to `passkey_register_verify`,
which enrolls nothing without it ([Sealed Vault](sealed_vault.md)).

Registration always requests both the PRF and `credProps` extensions, server-side
and unconditionally — there is no caller flag. PRF can only be enabled at creation
time and is inert on an authenticator that lacks it, so asking always costs
nothing and is what makes `pkc_prf_capable = false` mean one thing forever: were
the request caller-controlled, "did not report PRF" and "was never asked" would be
the same stored value.

**Creation-time vault activation.** When the enroller holds a user-scope vault,
registration also carries the `vault-kek` context as a PRF **eval input**. An
authenticator that evaluates at creation returns the derived secret inside the
same ceremony; given an unlocker the vault already has in the same request,
`passkey_register_verify` then wraps the vault's key under it (the same
guards as `vault_add_passkey_verify`) and reports `vault_activated: true` — the
credential is born a vault unlocker. Authenticators that only enable PRF at
creation, which most security keys do, ignore the inputs. A page that already
holds an unlocker asks the new passkey to be used once more and sends that answer
as `derivation` in the same request; one that does not asks for no unlocker then,
and offers the separate activation ceremony once the passkey is saved. A secret made without verifying the person is dropped, by the page and
again by `verifyRegistration()`: a key keeps one secret for a verified person
and another for a bare touch, and vault unlock always verifies. The owner of a
key that [only answered to a touch](#keys-that-can-only-be-touched) is told to
set a PIN on it and then activate it. A failed or refused wrap is never a failed
enrollment. The output alone opens nothing, so an enrollment by a session thief
still mints a sign-in-only credential.

## App sign-in

An Android app signs in with the site's passkeys through two pre-auth
endpoints, `POST /api/v1/auth/passkey_options` and
`POST /api/v1/auth/passkey_login` ([API](api.md#post-apiv1authpasskey_options--unauthenticated)).

- **Which apps.** `passkey_android_apps` lists each app's package and the
  SHA-256 fingerprints of its signing certificates.
  `PasskeyService::androidApps()` reads it (a malformed entry is dropped) and
  is the one source for both sides of the trust: `/.well-known/assetlinks.json`
  publishes the list with the `delegate_permission/common.get_login_creds`
  relation, so Android offers the app this site's passkeys; and the
  verifier allows each fingerprint's origin,
  `android:apk-key-hash:<base64url of the 32 bytes>`
  (`PasskeyService::androidOrigins()`). An app signed with any other key gets
  neither. The RP ID stays the site's host, so a passkey made on the website
  works in the app.
- **No browser session.** An app's ceremony is keyed by a one-time
  `ceremony_token` (`useCeremonyToken()`; only its SHA-256 is stored in
  `pks_passkey_ceremonies`), handed out with the options and sent back with
  the assertion. It answers once.
- **Verification.** User verification is required, so a verified passkey is
  the second factor and no code is asked after it.
  `verifySignInAssertion()` checks the challenge, the passkey and the
  signature and returns the account without opening a website session;
  `ApiAuth::attemptPasskeyLogin()` then runs the account checks every sign-in
  door shares (`ApiAuth::accountRefusal()`), refuses a vault holder
  ([The role split](account_security.md#the-role-split-a-passkey-never-opens-both-doors)),
  and mints a session key.
- **When it answers.** Only with `passkeys_enabled` on and at least one app
  listed; otherwise 404. Attempts count in the `passkey_login` allowance with
  the website's.

## JS helper

`assets/js/passkeys.js` defines `window.JoineryPasskeys`, a vanilla wrapper around
`navigator.credentials.create()/get()`:

```js
JoineryPasskeys.isSupported()       // -> bool: window.PublicKeyCredential + navigator.credentials present
JoineryPasskeys.isPrfLikely()       // -> Promise<bool>, best-effort - never load-bearing
JoineryPasskeys.register(options)   // -> Promise<JSON-ready attestation response>
JoineryPasskeys.authenticate(options) // -> Promise<JSON-ready assertion response>
JoineryPasskeys.derive(options)     // -> Promise<{response, prfOutput}> - response is POSTable, prfOutput is base64url
```

`options` is the JSON-ready object a `get*Options()` service call returns
verbatim (challenge, credential ids, and any PRF extension input are base64url
strings; the helper decodes them to `ArrayBuffer`s before calling the WebAuthn
API and re-encodes the browser's response back to base64url JSON). Page scripts
fetch options from the matching action, pass them through the helper, then POST
the returned object — wrapped as `{ credential: ... }` (register/step-up/login
verify) or `{ credential: ..., label: ... }` (register verify) — to the matching
verify action.

No feature may *require* PRF support: `isPrfLikely()` is a coarse, best-effort
probe (platform authenticator availability, or the client-capabilities API where
present) — a consumer branches its UI on it but must still offer a non-PRF
fallback (recovery codes, and a passphrase where no passkey can hold a key) since some authenticators only reveal PRF
support at the first real evaluation.

## Diagnostics

`/admin/admin_passkey_lab` (superadmin only) runs assertion ceremonies whose
request shape is chosen per run — user verification required or preferred, PRF
extension on or off, credential subset — against the signed-in superadmin's own
passkeys, so a misbehaving browser/authenticator combination can be isolated
one variable at a time. Its credential table shows each passkey's
[vault capability](#capability-detection) next to the raw signals behind it —
PRF reported, discoverable, attachment, and whether user verification has ever
been performed — because the lab is where someone goes when they do not believe
the badge on `/profile/security`. Every outcome is recorded in the request log under
feature `passkey_lab`, including browser-side rejections that never reach the
server (the page posts the error name back). Completing a lab ceremony grants
nothing: `verifyDiagnostic()` sets no step-up marker and unlocks nothing.
Backed by `PasskeyService::getDiagnosticOptions()` / `verifyDiagnostic()`.

Independently of the lab, the JS helper reports **every** ceremony rejection
(register or authenticate, any page) to `passkey_client_report`, which logs it
under request-log feature `passkey_client` with the surface path, error name,
elapsed milliseconds, and the document's focus/visibility state. Browser-layer
refusals such as `NotAllowedError` never reach a verify action, so this
telemetry is the only server-side trace they leave. A visitor who is still
signing in reports too, at `/login`, `/verify-totp` and a password reset: limited
to 20 in 15 minutes from one network, naming the account only when its password
was already given, and with the first part of the page's path alone, because the
rest can be a private link. The domain editor's
step-up interceptor additionally reports a `stepup-fallthrough` row when it
declines to run because the helper is absent.

## Settings

- `passkeys_enabled` (default `"1"`) — emergency kill switch for passkey
  sign-in, enrollment, and PRF derivation. Declared in core `settings.json`.
  Turning it off disables all passkey operations deployment-wide, including
  vault setup.

- `passkey_android_apps` (default `[]`) — the Android apps that may sign in
  with this site's passkeys: a JSON list of
  `{"package": "com.example.app", "sha256": ["AA:BB:…"]}`, one fingerprint per
  signing certificate (Play app signing, upload, debug). See
  [App sign-in](#app-sign-in).

No RP-ID or origin setting — both come from the site's own domain.
