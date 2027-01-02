# Joinery Single Sign-On

One account signs a person in on several Joinery sites. A site shows a button at the top of its sign-in page, **Sign in with other.site**; the person signs in at that site the way they always do, agrees once, and is back, signed in.

No site is the master, and logins are never copied between sites:

- **Every account has one home**: the site where its password, passkeys and second factor live.
- **A site vouches** for the accounts whose home it is, to the sites on its *signs its people in to* list.
- **A site accepts** people from the sites on its *accepts people from* list. Each gets a button on the sign-in page, above the form for people with a password on that site.
- Two sites may list each other. A site may be on both lists.

Only identity travels: a random name the home site gives the account, its name, its email and whether the email is confirmed. Each site keeps its own permission levels, sessions and vault.

## Setting it up

Admin → Single Sign-On (`/plugins/joinery_sso/admin/admin_sso_sites`, class `config`). Each side enters only the other's address:

1. On the site people sign in **at** (the home site): add the other site under *Sites this site signs its people in to*.
2. On the site people arrive **on**: add the home site under *Sites this site accepts people from*.

Adding a site to either list asks the administrator for a recent second-factor confirmation: a site accepted here can sign in as any member who has none.

An address is `https://host` (or `https://host:port`) and nothing else. Neither site holds a password, key or token for the other. Both must be on https.

The setting **Make an account for a new arrival** (`joinery_sso_create_accounts`, on) decides whether someone with no account on the arriving site gets one.

To make the home site the only place to sign up, turn off *Registration active* on the arriving site (Settings). People still arrive and still get an account; the arriving site's own sign-up page and its link are gone, so nobody ends up with a second login. Accounts already there keep signing in.

## The rules

- **Admins never arrive.** An account at staff level or above (`Access::staffLevel()`) on the arriving site is never linked or signed in from another site; it signs in there with its own password. A break-in on a home site therefore yields member sessions elsewhere, never an admin session.
- **A site vouches only for accounts whose home it is.** An account that itself arrived from another site is not vouched for onward, so accepting site B never means accepting the sites B accepts. An administrator in an account through **Log in as user** is not vouched for either: the other site could not tell them from the member.
- **An unconfirmed email matches nothing and makes nothing**, on either side.
- **The arriving account's own rules come first.** Nothing about an existing account changes until they are met. A disabled or machine account is refused and its allowed sign-in addresses are checked (`Login2fa::mayBeVouched()`) before any write. A second factor it owes is asked before the session opens, and the arrival waits in the browser's session until the factor is proved; `/joinery_sso/finish` then links the account and brings it up to date.
- **Linking an existing account needs no less than Forgot Password does.** The first link asks any second factor the account holds, whatever its cadence, and an account that does not allow a password reset by email is never linked.
- **The days after a [DNS account recovery](../../../docs/account_security.md#dns-account-recovery) link nothing.** For its 30 days an account is not linked to a home site, and a changed email there is not copied here.
- **The factor is proved in the sign-in that arrives.** A browser already signed in here that did not prove the factor when it signed in is asked for it at `/joinery_sso/finish` (`Login2fa::provedAtSignIn()`), and the arrival waits meanwhile.
- **An email follows the home site only past the factor.** An account holding a factor that an arrival did not ask for (the `sensitive_only` cadence, after its first link) keeps its email here.
- **The session, never the vault.** Arriving opens a session. A vault opens only with the person's own passkey, recovery code or passphrase, as on any sign-in.
- **Sign-out is per site.**
- **Suspended or deleted at home:** no new sign-in anywhere through it. A session already open on an arriving site runs until it ends; an admin there disables the local account to end it.

## Matching an arriving person to a local account

In this order (`JoinerySso::localAccountFor()`):

1. **Seen before:** the link (home site address, the home site's random name for the account) names the local account. A changed email on either side does not break it. The name is made the first time the home site sends the account anywhere (`SsoIdentity`) and is never its row number, so a home site rebuilt at the same address, or restored from an old backup, cannot hand a link to a different person: its people are matched again by confirmed email, as new arrivals.
2. **Email not confirmed at home:** refused.
3. **A local account has that email:** linked when it is live, confirmed here, below staff level, allows a password reset by email, and is not already linked to another home. Refused otherwise.
4. **No local account, or one nobody has signed up with** (`User::never_signed_up()`: a booking, a newsletter or an order left the address here): refused unless the setting makes accounts for new people. Then one is made, or that one is used: a member, email recorded as verified (`email_verify_user()`, method `single_sign_on`), no welcome or activation mail, and a password nobody knows (`User::let_in()`), whether or not the site takes sign-ups. Forgot Password sets one. The set-up wizard counts as left: it opens with this site's own passkeys and asks for a password first, and this person signs in at their home site. `/setup` stays open to them.

On every arrival the name and confirmed email are copied from the home site. An email another local account already has is left alone. A changed email is saved and then recorded as verified, which fires `account.email_verified` with method `single_sign_on`, and the address the account had is told, as for every email change.

A confirmed email at the home site means its owner proved it: an address a staff member types onto an account there stops counting as confirmed until the owner confirms it.

## The handoff

The authorization-code exchange with a proof key, which needs no shared secret:

| Step | Where | What |
|---|---|---|
| Start | `/joinery_sso/start?site=N` on the arriving site | Keeps a ticket and a proof in the visitor's session (10 minutes) and sends the browser to the home site with the ticket, this site's address and a hash of the proof |
| Approve | `/joinery_sso/approve` on the home site | The arriving site must be on the list. A visitor signs in first. Continue (a POST) is asked once per site and remembered; after that the page sends the browser straight on. Issues a one-time code: kept as a hash, good for 60 seconds, tied to the site and the proof's hash |
| Back | `/joinery_sso/callback` on the arriving site | The address is the listed address plus that path, never read from the request. The ticket must be in this browser's session, once |
| Redeem | `POST /api/v1/action/joinery_sso/redeem` on the home site | Sessionless. The arriving site posts the code, the proof and its own address. The code is claimed in one statement, the proof checked against the stored hash, the account checked as it stands now. Every refusal reads the same |
| Sign in | the arriving site | Finds the local account (`planArrival()`, reads only), checks its rules, then makes or links it (`completeArrival()`) and opens the session |
| Finish | `/joinery_sso/finish` on the arriving site | Only for an arrival that waited on a second factor: links and updates the account once the factor is proved |

The callback path is fixed and must stay fixed: the code is only ever sent to a listed site's own callback and is no use without the proof, which never left the session that started. The arriving site trusts the answer because it asked an address on its own list over verified https (`SafeHttpClient`, no redirect followed), and the answer names both the site that gave it and the site it is for.

The browser's form-action policy governs where a form's answer may redirect, through the whole chain. So the approve page names the listed site as an allowed destination for its own Continue form (`allow_form_action_origin()`), and a person who already agreed is sent on by a page with a `Refresh` header, not a redirect, since they may have arrived by a redirect from the sign-in form.

Callbacks that do not finish and codes that are not good are counted by network (`RequestLogger`, features `joinery_sso_arrive` and `joinery_sso_redeem`).

## Where the pieces live

| Piece | File |
|---|---|
| The whole handoff, both sides, and every write made with nobody signed in | `includes/JoinerySso.php` |
| The sign-in page's buttons (`contracts.site_link`, role `sign_in_option`) | `includes/JoinerySsoSiteLinks.php` |
| The two lists | `data/sso_sites_class.php` (`SsoSite`, roles `vouch` and `accept`) |
| One-time codes, remembered approvals, links to a home, this site's names for its accounts | `data/sso_codes_class.php`, `sso_approvals_class.php`, `sso_links_class.php`, `sso_identities_class.php` |
| Pages | `views/start.php`, `approve.php`, `callback.php`, `finish.php` with `logic/sso_*_logic.php` |
| The redeem action | `logic/redeem_logic.php` |
| Admin page | `admin/admin_sso_sites.php`, `logic/admin_sso_sites_logic.php` |
| Tests | `tests/joinery_sso_test.php` (both halves on one site, the call between them handed in) |
