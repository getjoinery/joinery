# Account Security

The one place the platform's identity-and-access doctrine is written down: what
gets a user *in*, what each credential is allowed to open, and what every
sensitive action demands. The mechanics live in their own docs —
[Passkeys](passkeys.md) for the WebAuthn ceremonies, [Sealed
Vault](sealed_vault.md) for the encryption capability — this doc owns the
rules that tie them together. When a new feature needs to decide "what should
this action require?", the answer comes from here.

## The two doors

An account has up to two doors, and they are deliberately different:

- **The session** — proves *identity*. Opened by password sign-in (or passkey
  sign-in where allowed, below). A session reads and does everything that is
  not sealed.
- **The vault** — proves *presence*. Opened only by a live unlocker ceremony
  (a passkey assertion with user verification, a one-time recovery code, or —
  only where no passkey can hold a key — a passphrase). One touch opens every
  vault the person holds, the account vault and the browser-held ones alike.
  Content sealed to the vault — and nothing else — is behind this door. See
  [Sealed Vault](sealed_vault.md) and its [One vault](sealed_vault.md#one-vault).

Everything below follows from keeping those doors separate.

**An account signs in with its email or its username.** An account has an
email, a username, or both (`User::check_identifiers()`, on every save). A
username is 3 to 32 letters, digits, dots, dashes or underscores and never holds
an `@`, so every sign-in box takes either: text with an `@` is an email, text
without is a username. Each is unique regardless of capitals, and a deleted
account's identifiers stay taken, so a closed account's username is never handed
to someone else. Every sign-in path that starts from typed text (web and API
sign-in, passkey sign-in with a name typed, both password resets) finds the
account with `User::GetByLogin()`, which never returns a deleted account, nor
any for text that holds a NUL or is not UTF-8. An
account with no email is created activated: activation proves an address, and
there is none. A member changes either identifier on their account page behind a
recent step-up; a new email takes effect when the link mailed to it is used
(`/email_change`, a one-click confirm, so a mail scanner opening the link spends
nothing). An API update never changes either (`User::$api_create_only_fields`).

**A page that needs a member sends a visitor to `/login?return=<page>`.** The
sign-in form keeps that page in the session's return slot
(`SessionControl::set_return()`), and both doors out of the form read it: a
sign-in redirects there, and a registration started from the form's own link
lands there too, because a new account is signed in from birth. Only a local
path is kept — no scheme, no protocol-relative host, no backslash, space or
control character (a browser reads `/\host` as `//host`), never `/login` — and the
same rule (`SessionControl::is_safe_return()`) is applied again when the slot
is read back, so the slot can never become an open redirect. A signed-in
member handed a return goes straight to it. Pinned by
`tests/account_security/login_test.php` and `registration_test.php`.

**Email activation gates every session-opening path.** When
`activation_required_login` is on, an unactivated account with an email is refused a session
by web sign-in with a password (`login_logic`) or a passkey
(`PasskeyService::verifyAuthentication()`) and by the apps' sign-in with either
(`ApiAuth::attemptLogin()`, `attemptPasskeyLogin()`) alike — same setting, same
gate, and all but the password form ask it in one place with the other account
checks (`ApiAuth::accountRefusal()`: a disabled account, a machine account, the
allowed addresses). Each refusal re-sends the activation email, and is only
issued after the password or the passkey verifies, so it discloses nothing about
account existence. A password reset opens no session, so it is not held. Pinned
by `tests/account_security/login_test.php` (web),
`tests/account_security/passkey_ceremony_test.php` (the website's passkey) and
`tests/functional/api/session_keys_test.php` (API).

**A disabled or deleted account acts nowhere.** Web sign-in, remember-me and
API login refuse it (API login only after the password verifies). A session
it already holds ends at its next request (`SessionControl`), and lifting the
bar does not bring that session back. The save that disables it (by the person or an admin)
also drops every remembered browser and ends every other session
(`User::save()` calls `SessionControl::end_other_sessions()`), so re-enabling
the account later signs no browser back in: each signs in afresh. Every key it owns — machine, session
key, app password — is refused by `ApiAuth` for as long as the bar stands. A
disabled account's keys are refused, not revoked, so re-enabling it brings
them back. Pinned by `tests/functional/api/browser_session_test.php` (web
session) and `tests/functional/api/session_keys_test.php` (keys and login).

**A password change ends every other way back in.** Beyond the session keys
and app passwords it revokes, it moves the account's session generation on
(`usr_session_generation`, which each browser session stamps at sign-in), so
every other browser session ends at its next request, and it forgets every
remembered device but the one making the change
(`SessionControl::end_other_sessions()`). A change made on the website keeps
the browser that made it; one made with an API key, or by an admin or a reset
link, keeps none. Removing a passkey can end the same things: the dialog on
the Security page offers **Remove**, which leaves signed-in browsers and apps
as they are (a phone it had [let open Private content](#a-phone-that-opens-private-content)
stays signed in and stops opening it), and **Remove and sign out everywhere else**, for a device that is
lost or stolen (`passkey_revoke` with `sign_out_elsewhere`). Asked from a page
inside the phone app, that ends the app's own sign-in too. A browser that
another sign-out had ended while its request waited is not kept. A document open in the Drive editor ends in every browser,
this one too: its next save is refused with the reason, and the document is
opened again. The silent hash upgrade at sign-in is not a change. Pinned by
`tests/functional/api/browser_session_test.php` § 8.

**A sign-in something else vouched for still owes the account's own rules.** Two doors open a session without the password form: the emailed activation button, and an arrival from the account's home site where the Single Sign-On plugin is on ([Joinery Single Sign-On](../plugins/joinery_sso/docs/overview.md)). Both ask `Login2fa::mayBeVouched()` (good standing, a person's account, an allowed address) and then sign in through `Login2fa::signInVouched()`, which leaves the sign-in pending at `/verify-totp` ([below](#second-factor-at-sign-in)) when the account owes a second factor (`Login2fa::owesFactor()`: one held on the `every_login` cadence, or any factor when the caller says so). Single sign-on changes nothing about an existing account until those are met, and asks any factor the account holds before linking it to a home site for the first time. An account at staff level or above never arrives from another site.

**The address an account had is told when it changes.** `User::save()` sends the `email_changed_notice` template to the old address for every change of `usr_email` on an existing account, whoever made it (the member's confirmed change, a staff edit, the account's home site at a single sign-on), with the new address masked. A notice that cannot be sent is logged (`[EMAIL_CHANGED_NOTICE]`) and never fails the save.

**An address a staff member types onto an account is not a confirmed one.** The edit clears `usr_is_activated` and `usr_email_is_verified`; the owner confirms it by the activation email, or an admin marks it verified on purpose.

## The role split: a passkey never opens both doors

**A passkey never opens both the session and the vault on the same account.**

- An account **without** a vault may use a passkey for passwordless sign-in,
  verified by it where the account also has a password —
  there is nothing behind the second door, so the single credential guards a
  single door.
- Activating a vault flips it: setup refuses to start until the account has a
  working password, and from then on `passkey_login_verify` rejects
  passwordless sign-in for that account. The passkey remains fully usable as
  a step-up confirmation and as the vault unlocker — only passwordless
  sign-in is withdrawn. (Mechanics: [Sealed Vault § The vault-activation
  flip](sealed_vault.md#the-vault-activation-flip).)

The point is theft math: whoever steals the one object that unlocks the vault
must still produce a different credential to get a session at all.

## A phone that opens Private content

The Joinery app on a phone is the one place where a sign-in and a way into the
vault live together: once set up, the phone and its owner's face or finger are
enough. ([Sealed Vault § A phone that opens the
vault](sealed_vault.md#a-phone-that-opens-the-vault) has the mechanics.)

- **Letting a phone in is a change of credentials.** It takes a passkey that opens
  the vault, which is both proofs in one, or the passphrase and, on an account
  with a second factor, the authenticator code. The person gets an email naming the kind of phone.
- **Nobody signs in on the page.** `/unlock_app` opens in the phone's browser
  sheet, which shares cookies with the browser. The app's request names the
  person, so the page works with nobody signed in there, and a person signed in
  as somebody else changes nothing. It signs nobody in either: all it gives is a
  link back to the app, and the code in it is worth something only with the app's
  own sign-in. The page tells the person to go on only if they just started this
  in the app.
- **A copied sign-in opens nothing.** The window is open for requests that carry
  a secret only the running app has.
- **Lock now** on the website ends every phone's window, from a locked browser
  too. The phone opens again with the next Face ID. To stop a phone for good, the
  person revokes its sign-in on the Security page, where the line *Opens your
  Private content* says which phones these are.
- **It is no way back in.** A phone confirms no change, does not count as a
  second factor, and does not keep the last passkey or recovery codes from being
  needed.

## Step-up confirmation

Any feature can demand "re-confirm your second factor before this". Passkey and
TOTP step-ups share **one** short-lived verified marker (bound to the session and
to the account that confirmed, stored server-side in `pks_passkey_ceremonies`, kind
`stepup`, the account in `pks_purpose`): a passkey step-up writes it via
`PasskeyService::verifyStepUp()`, a TOTP step-up via
`SessionControl::stamp_second_factor()`. The row
names the session by a fingerprint of its id (`PasskeyCeremony::sessionKey()`), so
reading the table opens nobody's session. Every reader asks
`PasskeyCeremony::isStepUpOf()` or compares `pks_purpose` with the acting account's
id, because one session can act as two accounts: an API key's request runs as the
key's owner in the session of the browser that sent it. Step-up proves the account owner is
present at *this* keyboard *now*; a stolen session cookie cannot mint one.

`SessionControl::require_recent_second_factor($return_url)` is the shared gate a
sensitive **administration** action calls: it returns a redirect to the
`/profile/verify-stepup` ceremony (which confirms with a passkey, a TOTP/backup code or
[a vault recovery code](#confirming-with-a-recovery-code), stamps the marker, and returns to `$return_url`) when no recent confirmation
exists, or proceeds otherwise. An API action, which must answer a caller rather
than redirect, asks `SessionControl::step_up_outstanding($user, $ttl)` and
replies `requires_stepup` in the error envelope's `data` so the page can run the
ceremony and retry.

**A key that can only be touched confirms nothing here.** Step-up requires the
passkey to verify its user, which an old U2F key, or one with no PIN, cannot do
([Passkeys § Keys that can only be touched](passkeys.md#keys-that-can-only-be-touched)).
When every factor of an account is such a key
(`SessionControl::only_touch_factors()`), `/profile/verify-stepup` says so and
leads to setting up an authenticator app
([Enrollment is guarded](#enrollment-is-guarded)); an account with no password
and no vault recovery codes is sent to the site's administrator. The passkey stays on offer under "I have set a
PIN on this key": an answer that verifies its user is a step-up like any other.

A form that posts a gated action carries `data-stepup="KEY"` on its form tag
(`getFormWriter($id, ['data-stepup' => KEY])`, KEY unique on the page), and the
page prints `PageScript::json('form-stepup', $session->form_stepup())` and loads
`passkeys.js`, which needs no more than that; a page with a script of its own
passes the same three facts to `JoineryPasskeys.confirmForms()`. They are whether
a confirmation is owed now, how many seconds the one given still counts, and
whether the person has a passkey to give it with. The form is then
confirmed with a passkey before it posts, again when the page stood open until
the confirmation ran out. A form of which only some fields are gated names them,
`data-stepup-when="usr_email_new usr_username"`, and is confirmed only when one of
them was changed. Without a passkey, the redirect to
`/profile/verify-stepup` carries the form across: back on the page with the
confirmation given, it is submitted again, or, if it held a password field
(never kept), refilled and the secret asked for once more. A person back from
that page has half an hour for it; anyone else on the page again, three minutes.
An unmarked form reaches the redirect and comes back empty. A page that is
nothing but a password form (`/profile/password_edit`) sends a person who has no
passkey to confirm before it shows the form, so nothing is typed twice.

Both are a no-op for an account with no second factor enrolled — there is
nothing to step up with, and `/profile/verify-stepup` returns immediately for exactly
that reason. A gate built on the bare "was there a recent confirmation?"
question instead of the outstanding-debt question refuses such an account
**forever**: the page sends the user to the ceremony, the ceremony sends them
straight back, and no amount of confirming will satisfy it. Ask
`step_up_outstanding()`, never `has_recent_second_factor()` alone. The line the gate draws:
**the vault gates plaintext redirection; the second factor gates
administration.** Every protection-level change is gated this way — Drive
folders, mail domains and mailboxes, chats — through `ProtectionLevelChange`
([Protection Levels](protection_levels.md)); the same helper is how the
remaining sensitive-administration actions adopt the gate.

### Confirming with a recovery code

Someone whose passkey is lost, reset or on another device can press "Use a
recovery code" on `/profile/verify-stepup`. The browser derives the code's key
and posts only its account half (`stepup_recovery_code`); the code is spent with
its root twin (`VaultCeremonies::confirmWithRecoveryKek()`), the marker is
stamped, and the account is emailed. It opens no vault, ends no window and
leaves linked devices alone. The last unused code is refused and stays unspent:
with every passkey lost it is what lets a new one open the vault. The page then
says so in place of the button, with the way back in for a lost passkey. Wrong codes share the count of
`vault_unlock_recovery`: ten in fifteen minutes. It is not offered to an account
whose codes were made on the server (`VaultCeremonies::codesLeft()`), nor
for the review of a [DNS recovery](#dns-account-recovery), and it is refused in a
session held to adding a new second factor (`AccountHold`).

### Naming the passkeys before the browser asks

The browser's prompt names no passkey, and one on another device, on a security
key that was reset, or made for an address the site has left, only fails there
("this security key doesn't look familiar"). So `JoineryPasskeys.stepUp()` first shows the names of the passkeys
that can answer (`Passkey::names_that_confirm()`), saying of one built into a
single computer or phone that it works only there
(`Passkey::only_on_its_device()`), and of one whose address is not recorded that
it may not work here (`Passkey::address_known()`), with "Use a passkey" and "Confirm another way", which goes to `/profile/verify-stepup`. A browser in which
one of the account's passkeys has already answered goes straight to the prompt;
a prompt that fails there brings the names back the next time.

## Navigation gates

A signed-in person who owes something is held on the page that settles it: a
forced password change (`/change-password-required`), terms acceptance
(`/terms-accept`), the new factor owed after a
[DNS account recovery](#dns-account-recovery) or a lost passkey that had to be
kept, the first-login setup wizard (`/setup`), and the two second-factor gates
below, in that order. `SessionControl::enforce_navigation_gates()` holds
them all, each naming the paths it leaves alone. The router runs it for every
signed-in page request, and `check_permission()` runs it too, so a page whose
logic checks only `is_logged_in()` cannot step around a gate. JSON and file
surfaces (`/api/`, `/ajax/`, `/uploads/`, assets) are not navigation and keep
their own rules; a CLI run has no request and meets no gate.

**The password change, the terms and an owed second factor hold the API too.**
A person who owes one is refused 403 `AccountHold` on their own credential
(their browser session, a session key of an app or linked device), with
`data.owed` (`password_change`, `terms` or `second_factor`) and `data.settle`,
the page that settles it (`AccountHold`, asked in `api/apiv1.php` before any
record or action). `/api/v1/auth/*` still answers (who am I, sign out, the
web-session bridge an app opens the settling page with). For a password change
or terms, so do the actions that settle the debt
(`AccountHold::SETTLING_ACTIONS`). A second factor is owed by an administrator
with none where administrators must have one, a vault holder with none, and an
account whose only passkey was made for an address the site has left; it is
settled on `/profile/security`, which enrolls through `/api/v1`, so what that
page and the wizard's sign-in step call is answered
(`AccountHold::ENROLLING_ACTIONS`, and a read of the person's passkeys). An
account in the days after a [DNS account recovery](#dns-account-recovery) that
removed its authenticator app owes one too.
Changing a vault's key and moving rows between custodies are not: they run
each vault consumer's own actions as well, so they are refused from their
first step. Nor are the page's cards that add no factor (the site's backup
recovery key, the Private content choice). A machine key and an app credential are not a person at a screen
and are not held. The setup wizard is an introduction a person may dismiss,
not a debt, and holds only pages.

Which terms a person owes is `TermsOwed`'s answer, read by the gate, the terms
page and the password pages alike. A member owes the site's own terms
(`terms_url`, `privacy_url`) and nothing when the site names none. A hosted
site's operators (permission 10) owe getjoinery's terms, fixed in `TermsOwed`
rather than read from the site's settings; a self-hosted site's operators,
including one renting only getjoinery's services, owe none.

## Signing in before HTTPS

A site with no certificate yet runs on plain http, and its owner still signs in
there to run the setup wizard. The sign-in is allowed. `PlainHttpPassword`
decides whether a request carried a password across the internet unprotected:
a web request, not secure (`LibraryFunctions::isSecure()`), and not from the
server itself (loopback over IPv4 or IPv6, so an SSH tunnel to the box is a safe
way in).

- **The mark.** `User::check_password()` succeeding in such a request, and
  `User::save()` storing a new password chosen in one (a change, a reset, the
  wizard, a new account), set `usr_password_exposed_time`. A real password
  change made any other way (HTTPS, the server itself, the console) clears it.
  The column is unreadable and unwritable through the API.
- **The ask.** Over HTTPS, `must_change_password()` is true for a marked
  account, so the first navigation gate holds the person on
  `/change-password-required`, which says why and refuses the same password
  again; a reset link refuses it too. On plain http nothing is asked: a new password typed there would cross
  unprotected in turn.
- **The clean-up.** The change that clears the mark ends every other session,
  revokes API session keys, drops every remembered device (this browser's too),
  closes every vault window and gives this browser a new session id, since
  those cookies crossed unprotected as well.
- **The notice.** `/login` tells anyone signing in on plain http from outside
  the server that the password is sent unprotected and that a new one will be
  asked for, with a link to `/https-status` when the site has a domain.

Pinned by `tests/account_security/plain_http_password_test.php`.

## Admin second-factor requirement

`totp_require_admins` sends every admin (permission 5 and above) who holds no
usable second factor to `/profile/security` until one is enrolled
(`SessionControl::must_enable_totp_for_admin()`), exempting that page,
`/setup`, `/logout` and every `/api/v1/` request so the enrollment ceremonies
can run. A usable factor is an authenticator app or, while passkey sign-in is
enabled, one live passkey (`user_has_second_factor()`): the requirement exists
against a stolen session, and a passkey resists the relayed-code phishing an
authenticator code does not, so a passkey holder is never pushed onto an app
to pass it. A managed deployment is born with the requirement on — the
node-side hosting script switches it on the first time the deployment becomes
managed, and only then — and a self-hosted one starts with it off.

Whether or not the requirement is on, `AdminSecondFactorNotice` shows on every
admin page while any admin has no second factor: it names them, offers "Enrol
yours" to a viewer who is one of them, and offers a superadmin a one-button
"Require one of every admin" (`/admin/admin_require_second_factor`, a POST
that switches the setting on). It is information, never a gate, and silent
when every admin holds a factor. Machine accounts are not counted.

## Machine accounts

Some accounts belong to a program, not a person: the provisioning pipeline's
service user, or an account that exists so alerts reach a shared mailbox. Such
an account is marked `usr_is_machine` (`User::is_machine_account()`), and then
no door gives it a session:

- **Website.** `SessionControl::store_session_variables()`, which every website
  sign-in passes through (password, second-factor completion, passkey,
  remember-me cookie, the native app bridge, sign-in at checkout, "Log in as
  user"), refuses it. `validate_account_standing()` signs out a session the
  account already holds at its next request, so marking an account ends its
  sessions. "Log in as user" is not offered for it and refuses it before
  writing its audit row.
- **API.** `POST /api/v1/auth/login` refuses it with 403 after the password
  verifies, and `ApiAuth::authenticate()` accepts only its machine keys: a
  session key or app password it owns is refused.

What keeps working: its machine API keys, its email, and its place in the
`admins` and `superadmins` notification audiences (a machine account is not
disabled; disabling would refuse its keys and drop it from those audiences).

Since no password, passkey or app password can sign it in, a password alone
opens nothing, so `AdminSecondFactorNotice` leaves it out and it needs no
second factor. A password reset can still set its password; no door takes it.

A superadmin (level 10) marks or unmarks an account on its edit page, never
their own. The column is unwritable through the CRUD and AI surfaces. The
server_manager provisioning service user is made as a machine account, and an
existing one is marked when its credentials are set up and by migration
`sm_029_mark_provisioning_machine_account`.

## Vault re-enrollment after an administrative reset

An account that holds an encrypted vault but has no second factor at all is
blocked from every page until one is enrolled
(`SessionControl::must_enroll_2fa_for_vault()`), redirected to
`/profile/security` with the same surface and exemptions as the admin gate —
that page, `/setup`, `/logout`, and every `/api/v1/` request, the last being what
lets the enrollment ceremonies on that page actually run. Vault existence is
cached per session and per user; the factor check is a live read, so enrolling
clears the gate on the next page load rather than the next sign-in.

The same state follows setting up a browser-held vault with a passphrase on an
account that has no second factor. The setup ceremony says so before it runs, and the setup action drops the
cached vault answer (`SessionControl::forget_vault_posture()`), so the gate takes
the account from its next page.

The gate accepts any factor at all: it exists to undo a zero-factor state, not
to raise the account's posture.

## Re-enrollment after a domain move

A passkey belongs to the domain it was made on, and one made for an address the
site has since left counts nowhere ([Passkeys](passkeys.md)). An account whose
second factor was such a passkey signs in with its password alone, so it is
blocked from every page until it enrolls a new passkey or an authenticator app
(`SessionControl::must_reenroll_after_domain_move()`), with the same redirect,
surface and exemptions as the vault gate above, vault or not. It applies while
the account holds a live passkey of another domain and no second factor that
works here; removing the old passkey without adding one leaves the account on
a password alone, which is the account's own choice. It is off while passkeys
are switched off and on a site with no `webDir`. `manage_domain.sh` says before
a move who this will stop.

## Administrative factor reset

A superadmin can strip sign-in factors from another account on the admin user
page (`/admin/admin_user?usr_user_id=N`), in the Sign-in Security card. It is a
recovery lever, not an administration surface: the phone is gone, the security
key is gone, and the account is otherwise unreachable.

Four actions, each a single-button POST confirmed in a modal:

| Action | Effect |
|---|---|
| Remove a passkey | Soft-deletes the credential through `PasskeyService::adminRevoke()`, cleans up its vault wrapping, ends every unlock window the user holds, and rotates the device-trust HMAC key |
| Disable the authenticator app | `User::disable_totp()` — clears the secret, the enabled time, the backup codes and the replay counter, rotates the device-trust key, and ends every unlock window. No current code is asked for; the user no longer has one, which is the point |
| Let them sign in without it | For an account whose lost passkey may not be removed (the stranding floor below) and that has no authenticator app. For `DnsRecovery::WAIVER_DAYS` (7) days the password signs in past the passkey, held to setting up an app, as after a [DNS recovery](#dns-account-recovery) (`DnsRecovery::waiveFactor()`). Confirming with a passkey the account still has ends it. Ends every unlock window, rotates the device-trust HMAC key, and is confirmed by typing `RESET` |
| Sign out trusted and remembered devices | Rotates the device-trust HMAC key alone, which also voids every remember-me proof: each browser asks for the factor at its next sign-in. Enrolled factors and unlock windows are untouched |

**The acting admin must clear three gates.** Permission 10; a second factor
enrolled on their *own* account; and a fresh step-up confirmation. The
own-factor requirement is not redundant with the step-up:
`require_recent_second_factor()` deliberately stands aside for an account with
no factor, so without it an admin who enrolled nothing could reset everyone
else's factors holding only a stolen session cookie. A deleted target is
refused.

**The vault stranding floor is absolute here.** Removing a passkey that is a
vault's last unlocker, with fewer than three unused recovery codes remaining, is
refused on this path exactly as it is on the user's own — the message says so,
and nothing was changed when it appears. There is no override, because the data
behind that vault cannot be recreated.

**The possession-factor invariant is warned, not refused.** Removing a vault
holder's final factor is allowed, behind a typed-phrase confirmation
(`RESET`) that says what it costs: the account signs in with a password alone
until the user enrolls a replacement, and they are required to enroll one
before reaching anything else. The exposure closes at their next page load
through the vault re-enrollment gate above.

**Every action emails the account holder** — naming what was removed, and
telling them to change their password if they did not request it. It is sent
unconditionally and best-effort: a delivery failure is logged and never blocks
the action, because in the compromised-admin case this message is the victim's
only signal. Each action also writes an `[ADMIN_2FA_RESET]` log line carrying the
action, the acting admin, the target, the credential, and whether it completed
or was refused.

**There is no administrative enrollment.** An admin can take a factor away and
never add one. Enrolling stays self-only through `/profile/security`, where the
first passkey costs the account password and every later one costs a fresh
step-up. When a superadmin views their own user page, the card links there
instead of offering anything.

## Second factor at sign-in

Whether a second factor is asked at password sign-in is the account's **2FA
cadence** (`usr_2fa_cadence`): `every_login` asks it on each sign-in;
`sensitive_only` signs in password-only and defers the factor to the step-up
gate above. When it is asked, the sign-in stashes a pending-login state and
diverts to `/verify-totp` (the **"Confirm it's you"** interstitial), which
offers **either** a TOTP/backup code **or a passkey**
(`login_2fa_passkey_options`/`_verify`) — both finish through the same
`Login2fa::completePendingLogin()`. The passkey must verify its user, except one
that can only be touched, whose touch beside the password signs in and marks no
step-up. The divert fires whenever the
account holds *any* usable second factor (`user_has_second_factor()` — TOTP,
or a live passkey while `passkeys_enabled` is on), so a passkey-only account is
asked for its passkey at sign-in rather than silently skipping the second
factor. Passkeys stop counting while passkey sign-in is disabled site-wide, so
turning the setting off drops a passkey-only account to password-only sign-in
instead of stranding it at a factor prompt it cannot complete. This is separate
from the vault: a
passkey used here confirms *presence for the session*; it does not open the
vault (that is a distinct user-verification ceremony).

**A sign-in that waits on its factor stands for ten minutes, and only while it
still would.** `Login2fa::leavePending()` is the one way to leave one, and
`Login2fa::pendingUser()` the one way to read it: it is over when the account's
sessions were ended since (its password was changed), when the account was
disabled, or when it may no longer sign in from this address. The sign-in then
starts over at `/login`.

**A touch can be the first step, with the authenticator code as the second.** An
account with no password, whose key can only be touched and which has an
authenticator app, signs in with the touch and then the code: the pending
sign-in takes no passkey (`Login2fa::pendingCodeOnly()`).

**An account whose only factor is one passkey is told what that means.** Losing
that passkey locks its person out, password or not. The security page and the
setup wizard's Sign-in security step ask for a second passkey or an
authenticator app while there is only one (`Passkey::ONLY_ONE_WORDS`), and
`/verify-totp` and `/profile/verify-stepup` (for an account with no vault recovery
code to confirm with) say how to get back in without it
(`Passkey::lost_words()`): a member asks the administrator to
[let them back in](#administrative-factor-reset), an administrator is also told
of the [server's reset](#reset-from-the-server), except on a hosted site, whose
administrators have no server to run it on. `/profile/verify-stepup` names the
passkeys that can answer, because a person adding a new key may offer that one:
not a key that can only be touched, nor, for the review of a DNS recovery, one
made since the recovery.

**The app sign-in asks the same factor.** `POST /api/v1/auth/login` mints a
session key for an `every_login` account only with a valid `totp_code` beside
the password (an authenticator code or a backup code, counted in the same
allowance as `/verify-totp`); an account whose only factor is a passkey links
its device from the website instead (`ApiAuth::attemptLogin()`,
[API § auth/login](api.md#post-apiv1authlogin--unauthenticated)).

**One exception: the days after a DNS account recovery.** An account whose
authenticator app a [DNS account recovery](#dns-account-recovery) removed, or
whose factors were [cleared from the server](#reset-from-the-server) but for a
passkey its encrypted content needs, signs in with its password alone for up to
7 days, at the form, from a remembered browser and in an app, even while it
still holds a passkey (`Login2fa::owesFactor()`), and is held to enrolling a new
factor.

**The divert runs on every request, and exempts its own hand-off.** The pending
state is stashed by the sign-in itself and by the remember-me cookie path
(`get_user_from_cookie()`), so a browser remembered on an account that owes a
factor is diverted on each request until the factor is proved — including after
the trusted-device cookie is gone, which is what forgetting trusted devices
leaves behind. Four requests are exempt, because they *are* how the factor is
proved or abandoned: `/verify-totp`, the two passkey actions that page calls,
and `/logout`. Diverting any of them is an infinite redirect. The pending state
is stashed once per pending login rather than per request, because stashing
rotates the session id that carries it.

**Remember me carries a sign-in on; it is not a new one.** A remember-me cookie
(`tt`, `SessionControl::save_user_to_cookie()`) lasts `REMEMBER_DAYS` (30) from
its issue and is never renewed. When the sign-in that set it proved the second
factor (`Login2fa::completePendingLogin()`), its row in `usr_remember_tokens`
carries `factor`: an HMAC over the token, signed with the account's
`usr_second_factor_hmac_key`. A browser signed back in from that cookie is the
same sign-in going on, so `every_login` asks nothing; a cookie set by a sign-in
that proved no factor (a password-only sign-in on `sensitive_only`, or before a
factor was enrolled) carries no proof and asks. Every factor-removal event
rotates the key, which voids every proof: the next sign-in carried on from an
older cookie asks, and proving the factor there puts the proof back on that
cookie (`SessionControl::prove_remember_token()`, the row of this account the
browser's own cookie names, expiry unchanged), so it asks once. A proof is bound
to its own token and is no use on another.

What a proved cookie grants, plainly: whoever holds it is signed in as that
person for up to 30 days without the second factor, the same grant a trusted
device has. Sensitive actions still ask for a fresh factor (step-up is keyed to
the session, and a cookie-restored session has a new one). It ends with sign-out
on that browser, a password change (every other device's cookie is dropped),
**Forget Trusted and Remembered Devices**, removing a factor, or the 30 days. The
key is minted once, by a conditional UPDATE, never a full save
(`User::ensure_second_factor_hmac_key()`), and the token list is appended to and
updated in single statements, so a password change landing mid-sign-in cannot be
undone by it.

**Trusted devices.** The interstitial offers a default-checked **"Trust this
device for N days"** checkbox (N from `totp_remember_device_days`; 0 never
offers it), and `Login2fa::completePendingLogin()` issues the trusted-device
cookie (`sf_trusted`) only when it was checked — trust is an explicit choice,
never a side effect of proving the factor. The cookie's HMAC is signed with
`usr_second_factor_hmac_key`, a per-user key minted lazily by the first trust
grant and independent of any factor *method* — a passkey-only account trusts
devices exactly like a TOTP account. Rotating the key
(`User::rotate_second_factor_hmac_key()`) is the revocation, and every
factor-removal event rotates it: forgetting trusted devices, turning off the
authenticator app, and revoking a passkey. Removing a factor is the moment
device trust re-earns.

**Second-factor secrets are sealed at rest.** The authenticator app's shared
secret (`usr_totp_secret`) and the trusted-device key are SecretBox blobs,
declared in `settings.json` `sealed_secrets`; `User::totp_secret()` and
`User::second_factor_hmac_key()` open them. A key that can no longer be opened
(the database moved to a site with another `secret_box_key`) reads as not set:
trusted devices ask for the second factor again and the next trust grant mints a
new key; an authenticator app has to be enrolled again.

**Enrollment flips the ask.** When enrolling a passkey makes
`user_has_second_factor()` flip from false to true, the enrollment response
carries `became_second_factor` and the security page says so inline — the
account starts being factor-prompted at password sign-ins, and that change is
stated at the moment it happens, not discovered at the next sign-in.

**Dual-role passkeys.** Any live passkey may complete the second-factor step
at sign-in — there is no per-credential role scoping — so a vault-active
passkey necessarily also serves as a sign-in factor. The mitigations are
structural, not advisory: vault unlock always demands device user
verification (a stolen device without its PIN/biometric opens neither gate),
and the possession-factor invariant keeps a second factor enrolled at all
times.

## Enrollment is guarded

**The account's email address is confirmed first.** A passkey, an authenticator
app and a recovery address outlive a password reset. Whoever registers with
somebody else's address therefore gets none of them: that person can take the
account over by a password reset and be alone in it. `User::confirm_email_first()`
is the one rule, and every door asks it: `PasskeyService` (the options and the
key's answer), `security_logic` (starting and confirming the app, setting a
recovery address) and `recovery_verify_logic` (the link mailed to that address).
The Security page and the setup wizard's sign-in step say so in place of the
controls, with a button that mails the link again (`Activation::resendConfirmation()`,
three in 15 minutes). An account whose address was proved is not asked
(`usr_is_activated` or `usr_email_is_verified`), nor one with no email, nor
anybody on a site that cannot send mail (`EmailSender::canSendMail()`): there is
nothing to prove, or no way to ask. Everything else such an account might hold
ends with its password: browser sessions, remembered devices, app sessions, app
passwords and the links mailed to change the account. Pinned by
`tests/account_security/confirm_email_first_test.php`.

The Security page is open to an account that owes a second factor and is not
confirmed, so the way on is there. Where the mail does not arrive because the
address is wrong, an administrator corrects it or marks it verified
(`/admin/admin_user`, Activate User). Pressing "Verify my email" confirms the
account whoever made it: a person mailed about an account they did not make leaves
the button alone, or resets its password.

Adding a credential is itself a sensitive action — a session thief must not
be able to quietly enroll their own key:

- **First passkey** on an account: requires the account password re-entered.
- **Additional passkeys**: require a recent step-up, by a passkey or the
  authenticator app. Someone replacing a lost passkey holds only the app, so
  the security page tries a passkey on this device first and otherwise sends
  them to `/profile/verify-stepup`. Revoking a passkey and deactivating one for the
  vault work the same way, which is how the lost one is taken off the account.
- **An authenticator app** on an account that holds a passkey: requires a
  recent step-up with that passkey, both to start setup and to confirm it
  (the confirm step allows 15 minutes). An account with no second factor
  enrolls with nothing to prove, and so does one in the days after a
  [DNS account recovery](#dns-account-recovery), whose holder may have no
  passkey left. Pinned by
  `tests/account_security/totp_enroll_stepup_test.php`.
- **An authenticator app where every factor is a key that can only be touched**:
  requires the account password **and** a touch of the key, given together
  (`totp_setup_passkey_options`/`_verify`). Either alone is refused: with the
  `sensitive_only` cadence a password opens a session without the key. The proof is a row of its own
  kind (`app_setup`), bound to the browser session and the account, good for 15
  minutes and removed once the app is on. Only starting and confirming that
  set-up read it (`PasskeyService::appSetupProven()`); it is never a step-up.
  An account with no password cannot add an app this way, nor choose a first
  password at `/password-set`, which asks for a step-up when the account holds a
  factor: the site's administrator helps. Pinned by
  `tests/account_security/touch_only_key_test.php`.
- **Vault unlockers** (another passkey wrapping, regenerated recovery codes,
  a passphrase): require an unlocker the vault already has (a passkey, the
  passphrase or a recovery code) presented in the same request as the change,
  and code regeneration and passphrase changes additionally require a recent
  step-up. The security page asks for the step-up before either ceremony
  (`vault_status` reports `step_up_outstanding`), and the unlocker's own
  ceremony opens the root on the way, so a regeneration is two prompts. When
  the window is open at enrollment, a capable authenticator activates for the
  vault inside the creation ceremony itself ([Passkeys § Creation-time vault
  activation](passkeys.md)), one prompt instead of two.

**The `/setup` wizard mounts these same ceremonies.** The first-login setup
wizard's sign-in and encryption-key steps drive the identical API actions
(`passkey_register_*`, the TOTP enrollment actions, `vault_setup_*`), so every
guard above applies there unchanged. When an action answers that a second
factor must be confirmed first (an account with an authenticator app adding its
first passkey), the wizard sends the person to `/profile/verify-stepup` and back to the
step, as the security page does. `/setup` is exempt from the admin and
vault 2FA navigation gates for the same reason `/profile/security` is: it
is a place where the required factor gets enrolled. It is not exempt from the
new factor owed after a recovery: that is an authenticator app, which the
wizard does not set up.

**Possession-factor invariant:** an account holding a vault always keeps a
second way to sign in — TOTP or at least one live passkey; a passkey alone
satisfies it. It guards sign-in, not the vault: no second factor opens a vault.
Both mutation points enforce it: disabling TOTP is refused when no live passkey
remains, and revoking the last passkey is refused while TOTP is off.

## The unlock window

One unlocker ceremony opens the vault for a bounded window
(`VaultUnlock`, in the RAM store, keyed to the browser session):

- **Opens** on any successful unlocker ceremony. Passkey unlocks demand
  device **user verification** (biometric or key PIN), not merely presence.
- **Extends** on activity; idles out after `vault_unlock_idle_minutes`
  (default 30).
- **Ends** at the idle timeout, on the lock chip's explicit **Lock now**
  ([Sealed Vault § The lock chip](sealed_vault.md)), or with the
  browser session — the window is keyed to the session and never survives
  it. `VaultUnlock::lock()` / `lockAll()` are the generic wipe surface policy
  events call.
- **Presence beacon.** Presence means "on Joinery": every page includes
  `assets/js/vault-presence.js` for signed-in users, and while a window is open
  it stamps `vault_heartbeat` every ~25s (hidden tabs keep beating at the
  browser's throttled cadence). `PublicPageBase` emits a
  `joinery-vault-window` meta flag when a window is open at render time;
  in-page unlock ceremonies start the beacon via `JoineryVaultPresence.start()`
  or a `joinery:vault-unlocked` event. A read that finds the beat stale beyond
  `VaultUnlock::HEARTBEAT_MAX_STALE_SECONDS` (300s, sized above worst-case
  background-tab throttling) ends the window — checked at read time, no cron.
  So navigating anywhere on the site keeps the window alive; only a browser
  that is genuinely gone (closed, asleep, machine off) goes stale.
- **Network identity change.** The session address check (see
  [Where a session is used from](#where-a-session-is-used-from)) also ends that
  session's window.
- **Mail caps.** Beyond the idle timeout, a window carries caps from what the
  user's mail holds (`VaultUnlock::capsForUser()`, recorded with the window and
  checked at read time): a user with a **hardened** domain (relay sealing or the
  sending lock on) gets `VaultUnlock::HARDENED_*_CAP_SECONDS` — the window ends
  2h after the last content decrypt (idle) and unconditionally 24h after arming
  (absolute); a user whose protected mail is plain **Private** carries a 7-day
  absolute backstop.
- **Credential events end every window everywhere** (`lockAll()`) — the remote
  kill switch. A password change, a 2FA method change (disabling TOTP, revoking
  a passkey or deactivating it for the vault), app-session revocation, and a
  recovery-code unlock all wipe every session's window for the account and
  alert it. Adding a passkey or an authenticator app mails the account too
  (`SecurityAlert::changed()`). So a user whose laptop just walked away changes their password from
  their phone and every window dies with it.

## Two-factor cadence

One account setting, two values (`usr_2fa_cadence`, `User::two_factor_cadence()`):

- **`every_login`** (default) — the second factor is asked on each password
  sign-in.
- **`sensitive_only`** — sign-in is password-only; the factor is asked at
  sensitive actions instead (the step-up gate above). Sound, not a loophole,
  because every escalation from a bare session is independently gated: sealed
  content needs a vault unlocker (a passkey, the passphrase or a recovery
  code); password/email/2FA changes need a step-up; routing changes need an
  open window. A phished password on this posture sees the mailbox's shape —
  counts, times, labels, placeholders — and opens nothing; a phished password
  together with a phished passphrase or recovery code opens the vault. The
  setting's own change is a step-up action, and choosing it carries the
  one-line consequence.

## Unlockers, ranked

- **Passkey** — the everyday unlocker: one tap, user verification required.
- **Recovery codes** — one-time, for disasters: a code is what someone who
  lost their passkey holds, so it opens the vault on its own. **One set opens
  everything**: the codes are made in the browser, and the server only ever
  sees a one-way derivation of each, so a code opens end-to-end content too
  ([One vault](sealed_vault.md#one-vault)). On use it **ends every open window
  everywhere** (`VaultUnlock::lockAll()`), refuses every tab's saved reload
  key, clears the vault keys of every linked device (each links again), then
  opens one only for the recovering session, and emails a security alert to
  the account — so a *stolen* code is announced to the owner the moment it is
  used.
  Consuming one drops the vault into a *regenerate recommended* state once
  fewer than 3 remain unused. **A recovery code signs nobody in**: it answers
  "give me my data," never "log me in." To a person already signed in it is
  also a way to [confirm a sensitive change](#confirming-with-a-recovery-code),
  which spends the code and opens nothing.
- **Passphrase** — only for an account whose passkeys cannot hold a key
  (`Passkey::userNeedsPassphraseFallback()`: at least one passkey, and every
  one provably incapable; see [Sealed Vault § When a passkey cannot hold the
  key](sealed_vault.md#when-a-passkey-cannot-hold-the-key)). An account with a
  working passkey has none — recovery codes cover a lost device — and a
  passkey unlock removes one the account no longer qualifies for, with notice.
  One phrase opens everything, derived in the browser with Argon2id; the
  server receives only a one-way half. What it costs: a server that has been
  broken into can guess the phrase offline, so for these accounts end-to-end
  content is as safe as the phrase is hard to guess, and the form says so. It
  opens the vault on its own, like a passkey or a recovery code.

**The unlocker floor:** any change that would leave a vault with fewer than 1
passkey wrapping *and* fewer than 3 unused recovery codes (for a content vault
that opens through the root, the root's) is refused at the
point of change — passkey revocation is vetoed
(`PasskeyRevocationVetoException`), wrapping deletions are blocked — and the
refusal names what to enroll first. Losing every unlocker loses the sealed
content permanently; the floor exists so no single careless click can get an
account there.

## Recovery readiness

`/admin/admin_recovery_readiness` (superadmin) lists every secret that must
exist **outside** the platform to prevent permanent data loss, derived live
from system state, and gives each a verify tool and a canonical
password-manager label (fingerprint included). Items come from a registry
(`includes/RecoveryReadiness.php`): core contributes the site's backup
recovery key and one console-access attestation per backup target
(`includes/BackupReadinessItems.php`, on every site whatever its plugins), and
the signed-in user's vault recovery codes per scope; plugins declare providers
of their own under `recoveryReadiness` in `plugin.json`. Each card carries its
item key as an anchor, so the Backups page's Verify opens
`/admin/admin_recovery_readiness#backup_recovery_key`.

Verify tools, by kind:

- **Ceremony** (backup recovery key): the in-browser WebCrypto possession
  check — the pasted private key opens a sealed challenge entirely client-side
  and never reaches the server.
- **Dry run** (vault recovery codes): the code is checked exactly as the real
  recovery flow would, but **nothing is consumed** — `uew_is_used` is never
  touched. With the root vault in place there is one card for the one set, and
  its check runs in the browser against the root's wrappings
  (`assets/js/recovery-readiness.js` + `vault-crypto.js`), reporting only
  pass/fail; a vault with no root vault is checked server-side.
- **Attestation** (bucket console logins): a timestamped honor-system
  checkbox; the page says plainly that the platform cannot check it.

Every attempt appends to the verification ledger
(`rcv_recovery_verifications` — pass/fail, method, user, time; never the
secret). Items warn when never verified, when last verified more than
`RecoveryReadiness::STALE_DAYS` (180) days ago, when the last check predates the
newest live recovery code (regenerated codes, or a client-custody key rotation,
retire the codes a check proved), when unused recovery codes run low, or when a
vault scope has content but no passkey. The server_manager
dashboard shows a one-line attention summary linking here. Verify actions are
step-up gated and rate-limited so no verify tool is a better guessing oracle
than the recovery flow it mirrors.

## Password reset

A password reset re-issues the **session, never the vault**: an authorizer
proves control of the account and yields a signed-in session, but sealed
content still demands an unlocker ceremony the resetter cannot fake. An
admin-assisted reset has the same shape — it can restore the account, and
structurally cannot open the vault. Every reset is a **credential event**: on
completion it ends every open window everywhere (`lockAll()`) and alerts the
account — so even a hostile reset lands the attacker in a re-locked vault.

**Sign-ups are their own switch.** `register_active` (factory off) decides one thing: whether a stranger may register. Resetting a password, by any of its routes, and setting a first password on an account an admin made work either way, so a site that takes no sign-ups still lets its members back in. The register link on the welcome and sign-in pages follows the switch.

**Nobody signs up by another way while it is off.** A booking, a waiting list, a
newsletter and an order each make an account for the address they are given, and
choosing a first password on one is signing up. The account shows by itself that
nobody has signed up with it (`User::never_signed_up()`): no password, no passkey
ever, no authenticator app, no level. There is no mark to set or clear.

| | Sign-ups off | Sign-ups on |
|---|---|---|
| What the site mails them (receipts, reminders, newsletters) | arrives | arrives |
| Booking or ordering again with the address | as a guest, on the same account | sign in first |
| "Forgot password" | their mailbox is told that sign-ups are closed | mails the link that sets a password |
| The button in a signup email | confirms the address | confirms it and goes on to `/password-set` |
| Any website sign-in | refused | as for any member |

Turning the switch on lets every one of them choose a password, with nothing to do
for any one. While it is off, four things let one person in (`User::let_in()`, which
stores a password nobody knows, so "Forgot password" works for them as for any
member): a paid order, for the buyer and each person a line that cost money is for;
**Let this person sign in** on their user page, which also mails them the link; an
admin or a staff API key adding them; and an arrival by Single Sign-On where that
site makes accounts for new people. An admin's **Log in as user** enters such an
account, lets nobody else in, and does not choose its first password.

The question is `User::waits_for_sign_ups()`, asked in `store_session_variables()`,
by a remembered browser, and where a mailed code sets a password. A page that asks a
visitor to sign in to the account they typed asks `User::needs_sign_in_by()`. Code
that makes an account passes `'let_in' => true` to `User::CreateNew()` only when its
own rule decided that the person may sign in. Pinned by
`tests/account_security/sign_ups_closed_test.php`.

**Activation is a button.** Opening the activation link verifies nothing:
`/login?act_code=` (the link the activation email carries) and
`/profile?act_code=` send the code to `/verify-email`, which shows a "Verify my
email" button. The button's POST verifies the address and fires
`account.email_verified` (method `activation`). It also activates an account whose
address was proved but which is not active. Mail scanners open the links in
incoming mail, so a link that verified on a page view would verify, and confirm
whatever verifying confirms, without the person. Pinned by
`tests/account_security/activation_button_test.php`.

**The button signs in, for a short while and once.** A signed-out member who
presses the button on a link mailed within `Activation::SIGN_IN_MINUTES` is
signed in by it. The code is spent as it does so, so the email is a sign-in
once; the account's IP restriction applies, and an account that holds a second
factor on the `every_login` cadence goes to `/verify-totp` first. A link older
than that verifies and asks for a sign-in. A member with no password yet lands on
`/password-set`, and an older link sends them to "Forgot password". The press must carry the form token this browser's session issued, as a
sign-in form's does: without it another site's page could press the button with
a code of its own, and the page shows the button again. Either way the member lands where
they belong: a plugin claims its own members with a public static method
`(User): string` named under `contracts.activation_landing` in its
`plugin.json` (it returns a local path, or `''`), and a member nobody claims lands where a sign-in does.

**A reset code and a signup code are different kinds.** The password reset
link (and the code every other reset path hands to `/password-reset-2`) is an
`Activation::PASSWORD_RESET` code; the signup verification link is an
`Activation::EMAIL_VERIFY` code. `/password-reset-2` takes only the first and
the verify page only the second, so a 30-day signup link never sets a password
and a reset link opens nothing on the verify page. A completed reset also
confirms the account's email when the code carries that address, which only two
do: the one in the mail sent to it, and the one a
[DNS account recovery](#dns-account-recovery) issues, since whoever controls the
domain's DNS controls where its mail goes. The copy sent to the recovery address
has a code of its own, and a passkey or authenticator reset names no address:
each sets the password and leaves an unconfirmed email unconfirmed.

**A code is spent once, everywhere.** An activation or reset code is a bearer
token: for as long as it resolves, it *is* the account. Consuming one
(`deleteTempCode`) therefore has to end it for every caller, not only the flow
that consumed it — `checkTempCode`, `getIdFromTempCode`, and `getTempCodeInfo`
all treat `act_deleted` as part of what makes a code valid. This matters because
`Activation::ActivateUser()` resolves a code without a separate validity call and
is reached from the activation button (`verify_email_logic`), where an account
with no password set is signed in and sent to `/password-set`. A resolver that honoured a spent code
would make an already-used activation email a live credential until its expiry.
Codes are never invalidated merely by being *read*, so re-clicking a link that
was never completed still works.

**A code is in the mail and nowhere else.** The table holds its SHA-256 digest,
so a copy of the database, or a page that lists the row, opens no account. Where
the same person is handed their link a second time (Finish, pressed again in a
DNS account recovery), `Activation::renewCode()` puts a new code in the row's
place: the first link ends, and the new one is good no longer than it was.

**A new password or address ends the links mailed before it.** Every open
email-change, password-reset and recovery-address code of the account, and the code
a site being connected to it collects its key with, ends when its password or its
email changes, whoever makes the change (`User::save()` calls
`Activation::endAccountLinks()`; the silent rehash at sign-in is not a change).
Asking for another email change ends the link of the one before. A new email
also ends a signup link mailed to the old one, which would confirm an address it
never reached, and a recovery address changed or removed ends every open reset,
one of which may have gone there.

**Reset authorizers.** "Forgot password" offers whichever the account holds,
each routed through the one completion path
(`PasswordResetAuthorizers::issueResetUrl()` mints a single-use account code
consumed by `password_reset_2_logic`, never anything vault-scoped):

- **Email link** — the reset link mailed to the account email (and to a
  verified recovery address, if set). An account with no email gets only the
  recovery-address copy, if it has one; the page's single answer for every
  outcome says so, and points it to the passkey and authenticator resets.
- **Passkey** — a sessionless ceremony
  (`password_reset_passkey_options`/`_verify`), reusing the passwordless
  sign-in dispatch. **For a vault holder the passkey is not enough on its own**:
  the ceremony additionally requires an *independent* second factor (TOTP, or a
  passkey other than the one that authorized the reset) at `/password-reset-2fa`
  — without it a stolen authenticator could reset, sign in, and unlock with one
  key, the collapse [the role split](#the-role-split-a-passkey-never-opens-both-doors)
  forbids. A vault holder with no independent factor accepts passkey-alone as
  their floor, consistent with declining 2FA everywhere else. Where the passkey
  is all that authorizes the reset, it must verify its person (a PIN, a
  fingerprint, a face), whatever other factors the account holds: a touch alone
  shows only that somebody has the key, and password sign-in and the app set-up
  take that touch beside the password. A key that can only be touched is pointed
  to the reset by email and the site's administrator; any other is asked again.
  For the same reason a touch alone opens no session of an account that has a
  password
  ([Passkeys](passkeys.md#keys-that-can-only-be-touched)),
  `/change-password-required` asks such an account for its current password, and
  a reset code mailed to a mailbox of this site sets no first password for one
  that has none.
- **TOTP alone** — for accounts **without** a vault only
  (`password_reset_totp_logic`); a vault holder is refused and steered to the
  passkey path *before* any code is verified, so a denied reset never burns a
  backup code. Ten wrong codes a day are taken for an account and for a typed
  name ([Sign-in limits](#sign-in-limits)).
- **External recovery address** — an out-of-band inbox the reset link is also
  sent to (`usr_recovery_email`, confirmed by the button the mailed link
  opens, `recovery_verify_logic`; opening the link confirms nothing;
  set/removed under step-up in `security_logic`, and by no API update, staff's
  included). The confirmation belongs to the address: `User::save()` clears it
  when the address changes. **Vault recovery codes are
  never account-reset authorizers** — they answer "give me my data", never "log
  me in". One is spent by opening the vault, by adding an unlocker to it, or by
  confirming a sensitive change in a session that is already signed in.

**Population 2 — the login email is a hosted mailbox (the circular case).**
Making one of the user's own hosted addresses the account (login) email would
send every future reset link into the very inbox a locked-out user cannot
reach. So it requires holding a **non-email reset path** first (a passkey,
TOTP, or a verified recovery address) — enforced when the login email is
changed (`account_edit_logic.php`) and when a hosted address is chosen at
**account creation** (`register_logic.php`, via
`InboundEmailDomain::isHostedEmailAddress()`), stated at the moment the address
is chosen, not during the crisis.

### Reset from the server

Every authorizer above is remote — an email, a passkey, a code. A day-one site
holds none of them: no mail provider is configured yet, and on most cloud
providers outbound port 25 is blocked at the account level, so a local MTA
cannot deliver either. Someone who chooses a password at the forced first-login
change and then loses it would otherwise be reduced to editing Postgres.

`maintenance_scripts/sysadmin_tools/reset_admin_password.php` is the floor under
that. Whoever holds the server can already read the database and rewrite any
row; the tool is not a new privilege, it is a safe way to exercise one.

```bash
sudo php /var/www/html/{sitename}/maintenance_scripts/sysadmin_tools/reset_admin_password.php
```

- **CLI only.** It lives outside the web root, and refuses to run under any SAPI
  but `cli`. It is deliberately not in `public_html/utils/` — `/utils/<name>` is
  web-routable and the router applies no permission check of its own, so a
  forgotten guard there would be an internet-facing account takeover.
- **The password is never an argument.** Read from a prompt with echo off, or
  from `--password-file=PATH`. A positional password would land in shell history
  and in `ps`.
- **`--email=ADDRESS`** selects the account. With no `--email` it targets the
  sole permission-10 account, and refuses when there is more than one.
- **`usr_force_password_change` is set**, so what is typed here is a way in, not
  a permanent credential. `--chosen` leaves it clear: a password the owner
  picked on a deploy form and that nothing wrote down is theirs to keep, and
  the install passes it for exactly that case. Changing the password also
  revokes every active API session key for that user, like any other password
  change.
- **The second factor survives by default.** `--clear-second-factor` removes
  every passkey (`PasskeyService::adminRevoke()`, so its vault wrapping goes
  with it), turns TOTP off and rotates the trusted-device key, signing every
  "remember this device" grant out at once. The new password then signs in on
  its own. It is opt-in because losing a password often means losing the
  factor with it — same phone, same laptop — but wiping a factor should be a
  decision, not a side effect of a routine password change.
- **Passkeys the account's encrypted content still needs are kept**
  (`VaultUnlock::passkeysToKeep()`). With fewer than 3 recovery codes left,
  every passkey that opens it stays, because the tool cannot know which one is
  lost. The tool names them, and the password signs in past them for 7 days,
  held to setting up an authenticator app (`DnsRecovery::waiveFactor()`), as
  after a DNS account recovery. Confirming with one of them ends that.
- **Use is logged** to the site error log: the address and the user id, and,
  when the second factor was cleared, how many passkeys were removed and kept.
  No mail is sent: whoever runs it holds the server, and a site being installed
  has no mail yet.

Fresh installs also get their admin password this way. `_site_init.sh` generates
one per site and applies it through this same tool, so no release ships a shared
default and the seeded account's password hash has no known plaintext.

## DNS account recovery

The last resort for a person who lost their password and cannot read the
reset email, the usual case being an account whose email address is a mailbox
this site hosts. They publish one TXT record on the domain of their account's
email address, wait, and set a new password. Whoever can change that domain's
DNS could already redirect its mail, so the record proves what a reset email
proves. `DnsRecovery` holds every rule; the pages are `/password-reset-dns`
(ask), `/password-reset-dns-check` (check and finish) and
`/password-reset-dns-cancel` (stop), linked from the reset page's "check your
email" message.

**It never opens encrypted content.** A recovered account signs in. Its
vaults still open only with a passkey, the recovery phrase or a recovery code,
and no vault, wrapping or passkey row is read or written anywhere in the
recovery. The vault key file is refused to a recovered session until a new
second factor is enrolled. Every page of the flow says so.

**The setting** is `dns_recovery`: `password_and_factor` (the factory
default), `password`, or `off`.

| | `password` | `password_and_factor` |
|---|---|---|
| Account with no second factor | one-hour hold, then a new password | the same |
| Account holding a second factor | one-hour hold, then a new password; sign-in still asks the factor | three-day wait, then a new password and the authenticator app removed |

**Who may use it.** A live, unsuspended person's account with an email
address, whose password recovery is not turned off
(`usr_password_recovery_disabled`). The address counts by how it is written
(`LibraryFunctions::IsEmailShaped()`): whether its domain still takes mail is
not asked. Never a machine account. Getting past a
second factor further needs the address to be verified and unchanged for 30
days (`usr_email_changed_time`); an account that fails either gets the
one-hour hold and keeps its factor.

**Asking.** The person types the account's email address (a username is not
accepted) and is shown the record and a private link:

```
_joinery-recovery.example.com   TXT   joinery-recovery=<64 hex characters>
https://site/password-reset-dns-check#address:secret
```

The secret is 32 random bytes, shown once; the record's value is its SHA-256,
and the site stores a differently derived SHA-256 of the secret, never the
secret and never the published value, as a one-time code
(`Activation::DNS_RECOVERY`, 48 hours). The page answers the same way for
every address, and keeps a row only for an account that may use the recovery.
The address and secret ride after the `#`, which a browser sends to no server;
the page's script posts them. All three pages send `Cache-Control: no-store`
and declare `credential_in_address`.

**The proof.** The site asks the domain's own nameservers directly, never a
resolver, so no cache can answer for them (`DnsRecovery::proof()` over
`AuthoritativeDns::probeAddresses()`).

- Starting a wait and finishing one need the record on **every** nameserver
  host of the domain: each host must give a clean authoritative answer carrying
  the value from at least one of its addresses. A silent host fails it.
- A clean answer is authoritative, complete and for the name itself. An alias
  (CNAME), a referral, a truncated answer and an error are not clean.
- An address is never asked when it is private, loopback, link-local, shared
  (100.64.0.0/10), reserved, multicast or documentation space, in IPv4 or
  IPv6, including an IPv4 address wrapped in IPv6 (mapped, NAT64, 6to4). A host
  with no other address counts as silent.
- At most 8 addresses are asked; a domain with more than 8 nameserver hosts
  has 8 picked at random before any of their addresses is looked up. Finding
  the nameservers and asking them share one budget of 10 seconds: past it no
  further lookup or question begins, and a host not reached counts as silent.
  Hosts that share an address are all answered by it.

**The wait.** One wait per account at a time and two started per account per
day (`DnsRecoveryWait`, table `drw_dns_recovery_waits`). When it starts, the
account's email address and its recovery address are mailed, the account's
apps are sent a push, and for a three-day wait every top administrator
(permission 10) is mailed too. Each mail carries a Cancel link. While it runs:

- A signed-in account sees a banner with a Cancel button on every page, and
  every `/api/v1` answer to its own credential carries
  `notices.recovery_pending` (`wait_id`, `until`,
  `removes_authenticator_app`); `dns_recovery_status` reads it and stops it.
- Top administrators see every three-day wait as an admin notice
  (`dns_recovery`) with a Cancel button.
- `DnsRecoveryWatch` asks the nameservers hourly. One nameserver showing the
  record keeps the wait going. A clean answer without it stops the wait, and
  so do 24 hours with no confirmation. Finish holds the wait to the same
  limit and to the 48 hours below, so a site whose scheduled tasks stand still
  finishes nothing the task would have stopped.

**What stops a wait.** Any of these, at any moment before the new password
is saved:

| Event | Stops |
|---|---|
| The account signs in: its password (with the factor it owes), a passkey, Single Sign-On, the button of a mailed activation link | any wait |
| The account proves a factor: a step-up, any passkey assertion, a vault unlock | any wait |
| The account, or a top administrator, presses Cancel | any wait |
| The Cancel link in a warning mail (a button on the page it opens) | any wait |
| Another top administrator opens a session by any door | every three-day wait |
| The account's email address changes | any wait |
| A new password is set on the account | a one-hour hold (a three-day wait is for a lost factor, which a password does not bring back) |
| The record leaves the nameservers, or goes unconfirmed for 24 hours | any wait |
| The setting is turned off, or to `password` for a three-day wait | the waits it no longer allows |
| The account stops being eligible | any wait |
| Nobody finishes within 48 hours of the wait's end | any wait |

A remembered browser carrying an old sign-in on, an app sign-in refused for
want of the factor, and **Log in as user** are not sign-ins by the account and
stop nothing. A stopped wait mails the same people, and the requester's page
says it was stopped; after an administrator's arrival it says to ask them.

**Finishing.** After the wait, Finish checks the record once more by the
every-nameserver rule and hands over the ordinary reset page with a one-time
code (15 minutes). That code opens the password page only: `/verify-email`,
which signs an account in on a fresh code of the same kind, refuses it.
Nothing on the account has changed at that point. Saving
the new password is the recovery: in one transaction it completes the wait
and, after a three-day wait, removes the authenticator app and its backup
codes and rotates the trusted-device key. Like every password reset it ends
every other session, remembered device and session key, and closes every
vault window. Passkeys are not touched. A wait stopped between Finish and the
save takes its code with it (the code is read from the row as it is stopped,
and the password page refuses any code whose wait is no longer waiting), and
a code that lapses unused leaves the wait waiting for another Finish. Finish
asks the nameservers before it locks the wait, so a Stop never waits behind
them.

**After a three-day recovery, a new factor.** For 7 days
(`usr_factor_recovery_until`) the account's password signs in without the
passkey it may still hold, at the website and in apps, and the account owes a
second factor: the session is held on `/profile/security`
(`SessionControl::must_enroll_after_recovery()`), and the API answers 403
`AccountHold` with `owed: second_factor`. The message that holds the session
names the last day (`DnsRecovery::enrolMessage()`). Setting up an authenticator app there
asks no step-up. Registering a passkey is not excepted, since a passkey added
by whoever recovered the account would stand beside the vault's own. Enrolling
the app ends the 7 days at once; unused, they lapse and sign-in asks for the
old passkey again.

**And 30 days of care.** For 30 days (`usr_dns_recovered_until`) the factor
enrolled after the recovery cannot be used to strip what the account held
before. Each of these is refused (`DnsRecovery::brakeMessage()`) until the
person who held the account before answers the recovery's review (below):

- revoking a passkey, deactivating one for the vault, removing the passphrase,
  regenerating recovery codes, removing or replacing a browser-held vault's
  unlockers
- changing the 2FA cadence, setting or removing the recovery address, changing
  or removing the account's email address
- setting up a vault (one made by whoever recovered the account would shield
  a passkey they added from removal)
- giving anyone a mailbox that holds mail or has a holder, forwarding its mail
  somewhere new, or renaming, switching off or deleting it or its domain, which
  frees its address ([Mailbox](../plugins/mailbox/docs/overview.md))
- linking the account to another site by Single Sign-On, and taking a changed
  email from one it is linked to
- for an administrator: resetting another account's factors, changing any
  account's email address or level on the admin edit page, setting another
  account's password, deleting an
  account, every-mailbox oversight, and **Log in as user** (in another
  administrator's session none of these refusals would apply)

**The review.** A passkey older than the recovery is the person who held the
account before. When one answers, by sign-in or by a confirmation, password
sign-in stops getting past the factor at once and that browser session is
marked as the earlier holder's for an hour (`DnsRecovery::holderPresent()`; a
`dns_holder` row in `pks_passkey_ceremonies`, carried across the sign-in's
new session id). The 30 days do not lift there: they lift for the whole
account, whoever recovered it included, so the holder is first shown what the
recovery changed. The marked session sees a banner on every page and answers
at `/profile/recovery_review`, which lists when the recovery completed, the
authenticator app enrolled since and the passkeys added since:

- **That was me** lifts the 30 days and changes nothing else.
- **That was not me** replaces the password the recovery set with a random one
  nobody knows, removes the authenticator app and every passkey added since
  the recovery, ends every session key, app password, other browser session
  and remembered device, and does it all again until no such passkey is found
  (a second one could sign in while the first is removed); it lifts the 30
  days, mails the account, its recovery address and every top administrator,
  and hands the holder a one-time link to set their own password. Earlier
  passkeys and the vault are not touched. A passkey whose removal is refused
  is named, and the 30 days stay.

Any other session of the account reads the same facts there and is sent to
confirm with a passkey; `/profile/verify-stepup` does not skip itself for that
return address on a recent confirmation by another factor. A passkey proved
through an app's session key marks nothing: the review is answered in a
browser.

Two more rules keep the 30 days whole. No administrator resets the factors
or changes the email address of an account in its own 30 days, or deletes it, so a second
administrator account cannot do what the recovered one may not. And a second
recovery inside the 30 days gets the one-hour hold and keeps every factor:
were it to remove a factor again, the day "a passkey older than the recovery"
is counted from would move past a passkey added in between.

**The site never publishes the record.** `DnsReconciler` refuses to create,
change or adopt any record whose name carries the `_joinery-recovery` label
at any depth or whose value starts with `joinery-recovery=`, however the
value's strings are quoted or split (`DnsRecovery::isRecoveryRecord()`), so no
feature that manages DNS for a domain can answer the proof for it. Every call
that hands a record to a DNS driver asks `DnsRecovery::refuseRecord()` first,
and the test suite reads the tree for one that does not. A site that hosts a domain's DNS can
still be told by its operator to publish anything; the three-day wait and its
warnings are the guard there.

**Limits and the log.** Asking is limited to 5 in 15 minutes per network,
checking to 10, stopping to 20. A check is counted before its work, so
checks sent together do not all pass. Every state change is one `[DNS_RECOVERY]`
line in the error log naming the account, the domain and the wait, never the
secret or the record's value. Pinned by
`tests/account_security/dns_recovery_test.php`.

## Vault-gated routing settings

Sealing protects *content at rest* — it does nothing about a setting that
redirects a sealed mailbox's *future* mail before it is ever sealed. A
filter's "Forward to" action, an alias's destination list, or its delivery
mode all act at receive time on the plaintext parse, upstream of sealing
entirely — a management-node bypass that leaves the content encryption
technically intact while quietly routing around it. So once a mailbox is
sealed (its single owner holds a Sealed Vault), a mutation to any of these is
refused unless the owner has an **open unlock window** — proof of active,
in-the-moment consent to the routing change, not just a permission check.

This is enforced where the mutation happens (`plugins/mailbox/logic/
mailbox_filters_logic.php`'s `_filter_require_unlock()`,
`admin_mailbox_alias_logic.php`'s `_mailbox_alias_require_unlock()`), not as
a new platform mechanism: both call the existing `VaultUnlock::isOpen($owner_id)`.
Because that check is scoped to the *calling* session, it can only ever be
satisfied by the owner's own logged-in session — an admin managing someone
else's sealed mailbox structurally cannot open that owner's vault, so the
mutation is refused with a clear message rather than a raw permission error.
A domain-wide filter scope (no single owner) and a brand-new alias (no
established owner/grant relationship yet) are never gated. **Outbound relay SMTP
settings** (`mailbox_forwarding_smtp_*`) — repointing the relay routes future
outbound plaintext through an attacker's box — are gated too: the core
settings-save (`adm/logic/admin_settings_logic.php`) refuses a change to any
setting a plugin declares in its `vaultGatedSettings` manifest list
(`VaultGatedSettings`) while the acting account holds a vault with no open
window, saving the rest and prompting the user to unlock and save again. The
list is plugin-declared, so the closed set of reroute settings never becomes a
core dependency on any one plugin.

## Where a session is used from

A signed-in session remembers the address it signed in from, and every request
is compared with it (`SessionControl::_is_major_ip_change`). The comparison is
of networks, not addresses, so a phone or a home connection handed a new
address by its ISP stays signed in:

- **IPv4:** the first 16 bits (a /16).
- **IPv6:** the first 32 bits (a /32), roughly one ISP's allocation; a phone or
  home router may be handed a new /64 inside it at any time.

Both lengths are a judgement, kept as two constants on `SessionControl`. Some
home ISPs hold IPv6 allocations wider than a /32, so a re-issued prefix can
cross a /32 boundary; the `IP_VIOLATION` lines in the error log are where that
would show, and the IPv6 constant is the one to widen.

The session keeps one address per family. A browser on a dual-stack
connection may reach the site over IPv4 on one request and IPv6 on the next,
and nothing relates a machine's IPv4 address to its IPv6 one, so the first
request from the other family is let through and its address is kept beside the
sign-in address. After that each family is compared with its own address. The
sign-in address is never replaced. The first address seen in the other family
is kept whoever sent it, so if someone else reaches a session over IPv6 before
its owner does, the owner's first IPv6 request is the one challenged, and the
`IP_VIOLATION` line names the owner's own address as the current one; signing
in again regenerates the session id, which ends the other copy. An IPv4 address
written in IPv6 form (`::ffff:192.0.2.1`) is IPv4.

The address the check reads is the auth-grade one (`get_client_ip(true)`):
`CF-Connecting-IP` is believed only from a Cloudflare edge and
`X-Forwarded-For` never, so a forwarding header cannot carry a victim's address
past the check. Behind Cloudflare or a host's proxy it is still the visitor,
because mod_remoteip has already put the visitor in `REMOTE_ADDR`.

When the check fires, a staff session (any level above a member's,
`Access::staffLevel()`) is signed out before it answers anything, pages and API
calls alike (`SessionControl::end_staff_session_elsewhere()`), and its vault
window closes. The browser is remembered no longer ("Remember Me" is a
sign-in too), but its push notifications stay on. A member stays signed in, so a phone moving between Wi-Fi and
mobile data does not have to sign in again: only their vault window closes, and
`get_permission()` answers 0, which is a member's own level.

### Sign-in limits

Failed web sign-ins are counted three ways, each 10 in 15 minutes, and any
refuses: from the caller's network (an IPv4 address, or an IPv6 /64, which one
subscriber holds whole); for the email or username typed, so a caller with many
networks cannot aim them all at one account; and for the account it names, so
typing its email and its username does not buy two allowances. One failure row
carries both the typed text's key and the account. The typed text's count is
kept whether or not an account has it, and every refusal reads the same, so the
limit says nothing about which accounts exist. Nor does the time a
refusal takes: a sign-in naming no account still spends a password check's time
(`User::spend_password_check()`), on the website and on `auth/login`.

Someone who knows an account's email can fill its count by failing on purpose.
That does not keep the owner out of a browser the owner has used: a browser
that signs in to an account (password, second factor or passkey) is given the
`kd` cookie, signed with the account's device-trust key and good for 180 days
(`SessionControl::mark_known_device()`). The website's sign-in form counts a
known browser's wrong passwords on a count of its own, ten in fifteen minutes
across all of the account's known browsers
(`RequestLogger::known_device_key()`), and does not hold it to the account's
or the typed text's count. The cookie opens nothing and skips no factor; it
survives sign-out, and rotating the device-trust key forgets every browser. A
password change does not forget a browser: one that signed in before keeps its
separate count and nothing else. A known browser's wrong password is logged
under the known browsers' key and carries no account id, so a query of failed
sign-ins by account does not include it. A
browser the account has never seen, and `auth/login`, are held to the
account's count; passkey sign-in keeps its own count and still works.

A page that asks a signed-in person for the current password again (changing it,
adding a first passkey) goes through `User::confirm_password()`: ten wrong ones an
account in fifteen minutes, one count for all such pages and apart from the
sign-in counts, so a session in the wrong hands is no way to guess the password
and filling the count keeps nobody from signing in.

Every other limit that guards an account — second factor, step-up, password
reset, sign-up, passkey sign-in, vault unlock, recovery checks, device-link
codes — counts by network too (`RequestLogger::check_attempt_limit`). A count is
only as good as its rows, so none of these limits, nor the count of wrong
passwords a signed-in person types (`RequestLogger::account_limit_state()`),
allows an attempt while the request log takes no rows
(a full disk, a database that is read-only): nothing is checked. The sign-in form
and `auth/login` (503) say so, other pages answer as they do when a limit is full,
and the reason is in the error log. The
passkey at `/verify-totp` has a count of its own, ten failures in five minutes,
so a passkey that keeps failing leaves the authenticator code usable. Asking for
the passkeys of a typed name counts whatever the answer, 40 in 15 minutes, so
nobody runs through a list of names.

A Drive share link's password (`/s/{token}`) is counted twice, each 10 wrong in
15 minutes: from the caller's network, and for the link, so many networks buy
no more guesses at one link. Past either, the page refuses before the password
is tried. Someone holding the link can shut it for 15 minutes by failing on
purpose; its owner can make a new link.

**Wrong authenticator and backup codes count for the account too.** A 6-digit
code has a million values and a window of three is accepted at a time, so a
count by network alone leaves an account open to a caller with many networks.
Every page that takes such a code (`/verify-totp`, the app sign-in,
`/verify-stepup`, turning the app off on the Security page,
`/password-reset-2fa`, `/profile/test-authenticator`, `/password-reset-totp`)
checks it through one class, `SecondFactorCode`, whose table holds each door's
limits. Ten wrong codes in fifteen minutes refuse the next for that account,
from any network and before it is tried. `/password-reset-totp` asks no password
first, so its count is ten in a day, for the account and for the name typed,
whether or not an account has that name; the mailed reset and the passkey reset
stay open meanwhile. A page that takes a code never calls
`User::verify_totp()` or `User::verify_backup_code()` itself.

### Allowed sign-in addresses

An admin can limit an account to some addresses (Allowed Login IPs on the user
edit page). Each entry is an address in any spelling (`2001:DB8::1` matches a
request from `2001:db8:0:0::1`), a prefix of either family (`104.23.0.0/16`,
`2001:db8:abcd::/48`, bit-exact at any length) or an IPv4 wildcard
(`104.23.*`, `104.2*`). An entry of the other family matches nothing (except
an entry of stars alone, which admits everyone), so a computer on a
dual-stack connection needs both of its families listed or it is refused
whenever its browser picks the missing one. A malformed entry — a bad address,
a prefix length out of range, a zone id, brackets, an IPv4 prefix written in
IPv6 form — is refused when the page is
saved, naming the entry. `IpAddress::matchesEntry()` and
`IpAddress::entryProblem()` are the one reading of an entry.

The list is read wherever the account signs in (`User::is_ip_allowed()`): the
password form, a passkey sign-in, a remembered browser's cookie (which stays,
for when the browser is back on a listed address), the emailed activation
link, and the app sign-in (`POST /api/v1/auth/login`). It is read at sign-in,
not on each later request.

## What each action requires

| Action | Requires |
|---|---|
| Sign in | Password — or passkey, only while the account has no vault, and verified (PIN, fingerprint, face) where the account has a password |
| Sign in from another site (Single Sign-On) | A sign-in at the account's home site, on this site's accept list, and the person's one-time agreement there; never for a staff account; opens the session, never the vault |
| Second factor at sign-in | Asked when cadence is `every_login` and the account holds any factor: a TOTP/backup code or a passkey (user verification, or a touch from a key that can give no more, which confirms nothing sensitive) — skipped on a device the user chose to trust (`sf_trusted`) |
| Read sealed content | Open unlock window |
| Open the window | Unlocker ceremony (passkey + user verification / recovery code / passphrase); the same touch opens every browser-held vault |
| Enroll first passkey | Session + password re-entry + a confirmed email address. First means first that works here: one made for an address the site has left does not count |
| Enroll additional passkey | Session + recent step-up; at most `PasskeyService::MAX_PASSKEYS` (50) an account; for a vault holder, one touch of a passkey that opens the vault is the step-up and lets the new passkey open the vault |
| Add a vault unlocker | Open window (+ step-up for codes/passphrase); a passphrase only where no passkey can hold a key |
| Deactivate a passkey for the vault | Session + recent step-up; refused if it breaks the unlocker floor of any vault it opens; ends all windows |
| Revoke a passkey | Session + recent step-up; refused if it breaks the unlocker floor, if it is a vault holder's last passkey while TOTP is off, or if nothing else opens the account (no password, no other passkey, no email address that can set a password); ends all windows; trusted devices re-earn; on request, also ends every other browser session, app session, app password and linked device |
| Change another user's password or email address, or one's own on the Users pages | The page's level; + recent step-up when the acting admin's account holds a factor; another user's password never by an account in its 30 days after a DNS recovery |
| Change a user's level | Permission 10; + recent step-up when the acting admin's account holds a factor |
| Change a setting the sign-in protections hang on (whether passkeys work, the site's address, whether administrators need a second factor, recovery through DNS, the Android apps that sign in with passkeys) | Permission 10; + recent step-up when the acting admin's account holds a factor, asked before anything is saved (`step_up` in [Settings](settings.md)) |
| Make or change an API key, give one a new secret, or bring a deleted one back (Admin > API Keys) | Permission 10; + recent step-up when the acting admin's account holds a factor. Deleting a key asks for none. In a session that came into an account through Log in as user, no key of that account is made, changed, given a new secret or brought back |
| Log in as another user | The page's level; + recent step-up when the acting admin's account holds a factor; refused for a machine account and to an account in its 30 days after a DNS recovery. The session keeps the administrator as the person really there (`$session->get_user_id(TRUE)`), whom a record of what they do names. Nothing that lasts past the visit can be made in it: no passkey, authenticator app, app password, linked device, API key, linked services site, handover code, DNS server key or push notifications, and no sign-in to another site through single sign-on (`ApiKey::visitorRefusal()`) |
| Set up an authenticator app | Session + a confirmed email address; + recent step-up when the account holds a passkey; the password and a touch in its place when every factor is a key that can only be touched |
| Turn off the authenticator app | Session + a current TOTP/backup code; refused for a vault holder with no live passkey, or on a site where passkeys are switched off; ends all windows; trusted devices re-earn |
| Test the authenticator app | Session only (`/profile/test-authenticator`, reached from the Actions menu on the Security page). Accepts a 6-digit code, never a backup code; a match consumes the time step exactly as a sign-in does, so a tested code cannot be replayed |
| Forget trusted devices | Session; rotates the device-trust HMAC key so every skip-second-factor cookie dies — no session ends, factor methods untouched |
| Remove another user's passkey | Permission 10 + a factor on the acting admin's own account + recent step-up; refused if it breaks the unlocker floor; the last-factor case is allowed behind a typed confirmation; ends the target's windows, trusted devices re-earn, target is emailed |
| Disable another user's authenticator app | Permission 10 + a factor on the acting admin's own account + recent step-up; no code from the target; ends their windows, trusted devices re-earn, target is emailed |
| Sign out another user's trusted devices | Permission 10 + a factor on the acting admin's own account + recent step-up; factors and windows untouched, target is emailed |
| Enroll a factor for another user | Never — enrollment is self-only: refused in a session that came into the account through Log in as user |
| Link a sync device | Session + recent step-up; the browser mints the device's credential, so an unattended unlocked browser must not be enough. Refused in a session that came into the account through Log in as user |
| Unlink a sync device | Session; revokes the device's session key in the same step |
| Make an app password (a mail app) | Session + recent step-up; for one purpose an active plugin declares. Refused in a session that came into the account through Log in as user |
| Revoke an app password | Session; ends the window it borrowed |
| Read sealed mail in a mail app | An open window borrowed from the person's own website unlock; the app cannot open one |
| Rotate the vault key | Live PRF assertion from an enrolled passkey |
| Password reset | An authorizer — email link, passkey, TOTP (no-vault only), or verified recovery address; never opens a vault |
| Password reset through DNS | A TXT record on every nameserver of the account's email domain, then a one-hour hold; never opens a vault |
| Get past a lost second factor through DNS | The same record, held for three days that the account and every top administrator are told of and can stop; removes the authenticator app, never a passkey; `dns_recovery` must allow it |
| Strip a factor in the 30 days after a DNS recovery | The earlier holder's answer to the recovery's review, from a session in which a passkey older than the recovery was confirmed |
| Passkey reset on a vault account | Passkey **plus** an independent second factor (TOTP or a different passkey), when one is enrolled |
| Set / verify an external recovery address | Session + recent step-up + a confirmed account email address; a hosted-domain or over-length address is refused |
| Choose a first password | Session + recent step-up when the account holds a factor |
| Change the account password | Session + recent step-up; ends all windows + alerts |
| Change the account (login) email | Session + recent step-up, then the link mailed to the new address; a hosted address needs a non-email reset path first |
| Change or remove the username, or remove the email | Session + recent step-up; an account keeps at least one of the two |
| Regenerate 2FA backup codes | Session + recent step-up |
| Change 2FA cadence | Session + recent step-up |
| Change a domain's security level | Session + recent second-factor step-up |
| Confirm it is you (every "recent step-up" in this table) | A passkey that verifies its user, a TOTP/backup code, or a vault recovery code, which is spent and emailed about; the review of a DNS recovery takes only a passkey from before it |
| Unlock the vault with a recovery code | Session + the code; ends all other windows + alerts. No sign-in second factor |
| Unlock the vault with a passphrase | Session + the phrase's account half, derived in the browser. No sign-in second factor |
| Open a browser-held vault (Drive's Fortress folders, the password vault, Fortress mail) | Opens with the vault: the one unlock opens the root vault in the browser, and the root opens each. No sign-in second factor |
| Change a sealed mailbox's filters or alias routing | Session + open unlock window (the owner's own) |
| Read a mailbox you hold no grant on (every-mailbox oversight) | Permission 10 + a factor on the acting admin's own account + a step-up on this browser session younger than `mailbox_oversight_stepup_minutes` (at most 60); without them the account reads only the mailboxes it holds. Every such read is written down (`mail_foreign_read`, shown to the holder) and counts against the read budget |
| Download a finished mailbox export | Session + recent step-up |
| Give someone a mailbox already in use, or forward its mail somewhere new | Permission 8 (or, for a filter, holding the mailbox); refused to an account in its 30 days after a DNS recovery, as is renaming, switching off or deleting such a mailbox or its domain; an admin who does not hold it confirms the change first. Every such change is written down (`mail_access_change`, shown to the holders), and so is a mailbox that stops getting the mail of its address |
| Send as a protected identity domain | Open unlock window, via the mailbox compose path only — ambient/transactional senders are refused outright |
| Protect a domain / stage or cut over a DKIM rotation | Admin session + open unlock window (the key seals to the owner's vault) |

Consumers of the vault (mail, chat) define their own *content* policies —
what they seal, what their locked state looks like — on top of these rules;
see each consumer's own doc.

## Native app: sessions and TOTP

The iOS member app's Security screen
(`ios/joinery-kit/Sources/JoineryMemberKit/SecurityScreen.swift`, reached
from Settings) renders app sessions and TOTP status natively, backed by two
`/api/v1` actions:

- **`security_overview`** (read) — TOTP enabled flag and enrollment time,
  backup-codes-remaining count, the app-session list (device label, created
  time, last-used time, an `is_current` flag on the key that made the
  request), passkey count, and vault-active flag. It is the only read
  surface for `ApiKey` — the model gets no CRUD exposure; this payload is it.
- **`security`** (mutation) — the same TOTP and app-session actions the web
  security page uses: `start_enable` / `confirm_enable` / `cancel_enable` /
  `regenerate_backup_codes` / `disable` for TOTP, `revoke_app_session` /
  `revoke_all_app_sessions` for sessions. The enable flow's response carries
  the `provisioning_uri` (an `otpauth://` string) the native screen renders
  as a QR with `CIFilter.qrCodeGenerator` — the same value the web page's SVG
  QR encodes. Between the two steps the pending key is kept by `TotpSetup`: in
  the session for a browser, under the phone's own session key for an app, whose
  calls need not send a cookie back. There it lasts 15 minutes; after that
  `confirm_enable` answers with an error saying to start again.

Revoking the session key that made the request signs the native app out
immediately through the client's existing 401 handling
(`SessionController.sessionInvalidatedHandler`) rather than leaving a dead
session in the UI.

**Passkey and Sealed Vault management stay web-only.** WKWebView does not
expose platform WebAuthn to an embedded webview, so the only possible native
path is `ASAuthorizationPlatformPublicKeyCredential` (with PRF for the
vault) — a policy decision of its own (`passkey_register_options`,
`passkey_rename`, and `passkey_revoke` currently require the browser-session
credential; see [API](api.md) § Two authorization axes). The native Security
screen shows passkey count and vault status from `security_overview` and
links out to the web security page for management; native enrollment and
revocation belong to a dedicated future
`mobile_native_security_credentials` spec.

## Sync devices

A computer running the desktop sync client is listed on `/profile/security`
under **Sync Devices**, separately from App Sessions. A machine that
continuously syncs the user's files is a different thing to reason about than
a phone that has signed in, and it carries facts a bare credential does not:
when it last checked in, and how far through the change feed it has got. Its
underlying session key is hidden from the App Sessions list below, so one
computer never appears as two things signed in.

Linking is the browser ceremony described in `docs/drive.md` § Device linking;
the client's half of it is in [Drive Sync Client](drive_sync.md#linking-a-device).
It is gated on a recent step-up, because approving one mints a standing
credential for a machine — the same bar as adding a vault unlocker, and for the
same reason.

Unlinking revokes the device's session key in the same operation. Anything the
device already downloaded stays on that computer; what stops is future access.
The blanket sweeps still apply — a password change revokes every session key,
which cuts off every linked device at once.

The check-in time comes from the device's own change-feed polling rather than a
separate heartbeat, so there is no client that can forget to send one. A device
that has quietly stopped syncing shows a stale "last synced" instead of looking
healthy.

## App passwords

A program that cannot do a passkey sign-in — a mail program such as Thunderbird — signs in with an **app password**: a core app credential for one device and one purpose (`mail`), listed under **App Sessions** with its purpose, when it was made, and when and from where it was last used. See [API § App credentials](api.md#app-credentials).

It is a narrow door on purpose:
- **Making one** needs the website session and a recent step-up. Leaving a standing credential behind is a credential change, the same bar as linking a sync device. An administrator in the account through **Log in as user** cannot make one: it would outlast the visit, and what it read would be recorded as the member's own reading.
- **It reaches only its purpose.** It reaches the actions that purpose's plugin declares, and nothing else: no page, no CRUD, no `auth/*`, not the web-session bridge.
- **It never opens a vault.** `requires_person_credential` and `requires_browser_session` refuse it. It cannot unlock, set up, rotate, approve a device or change a protection level. For a Private mailbox it reads through a window **borrowed** from the person's own website unlock ([Sealed Vault § Borrowed windows](sealed_vault.md#borrowed-windows)). The program's checks keep that window open up to its absolute cap (7 days, or 24 hours with a hardened add-on), and the person is told so before making the password. **Lock** on the website ends it, and signing out of one browser does not.
- **It ends with its plugin.** Deactivating the plugin that declares the purpose refuses every credential of it at once, and uninstalling the plugin deletes them. A password change revokes every app password with the session keys.
- **Failed sign-ins** are limited per source network and per username in their own bucket.
