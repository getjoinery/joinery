# Mailbox

## Overview

The Mailbox plugin (`/plugins/mailbox/`) is the platform's
self-hosted email subsystem — the receiving counterpart to outbound sending
(`SystemMailer`). Its first feature is **forwarding**: admins create aliases
(e.g., `info@example.com`) that forward incoming email to real addresses.

Postfix receives inbound mail, pipes it to a PHP handler, which looks up the
alias and relays it through the selected outbound provider (see
[Forwarding relay](#forwarding-relay)).

**Self-hosting here means inbound.** The plugin owns receiving — MX, Postfix,
the pipe handler, the mail checker (rspamd). Everything it sends (forwards, replies,
composed mail) leaves through the platform's configured outbound provider, the
assumed path for all outbound mail (see the outbound doctrine in
[Email System](/docs/email_system.md)). Delivering directly from this box's own
port 25 to recipient mail servers is an advanced setup a deployment must
deliberately pursue (cloud egress unblock, PTR, IP reputation) — never a
required step of mailbox setup.

**Features:** multiple domains, multiple destinations per alias, catch-all addresses, SRS for SPF compatibility, inbound authentication results (SPF/DKIM/DMARC) read from the verifying MTA / provider, outbound DKIM signing (rspamd), per-alias and per-domain rate limiting, RBL spam filtering, inbound email logs with admin viewer, live DNS validation.

> **Putting a domain on hosted mail:** the sender-identity layout, the record
> set, the cutover order, and the provider and DNS behaviours that produce a
> setup which looks correct and is not — see
> [Bringing a Domain onto Hosted Mail](domain_onboarding.md).

## Installation

### Prerequisites

Postfix (with the `postfix-pgsql` map driver) and rspamd are
installed and configured by `provisioning/install_email.sh` — run it once per
deployment (see Server Setup below). It assumes one Joinery site per host; that
host may be a Docker container or bare metal.

> **Setup status on the Plugins page.** Once activated, this plugin declares three provisioners, so the admin Plugins page (`/admin/admin_plugins`) reports whether its runtime dependencies are working: a missing inbound mail server shows **Needs setup** with the `provisioning/install_email.sh` fix command; a down or misconfigured outbound relay shows **Needs setup** with the reason; and missing MX/SPF DNS records on any enabled inbound domain show **Needs setup** listing the affected domains. See the "Declaring Host Provisioners" section of `docs/plugin_developer_guide.md`.

### Removal

`provisioning/remove_email.sh` is the plugin's declared `host_remover`: a site removal (`remove_account.sh`) runs it as root before the site's folder goes, and a plugin uninstall runs it through the `run_plugin_remover` root request. It takes off what the installer put on the machine for this site and nothing else. **What goes:** Postfix stops looking the site up (`virtual_mailbox_domains`, `virtual_transport`, the recipient lookup in `smtpd_recipient_restrictions` and `proxy_read_maps`, the `joinery` pipe service, the two pgsql map files under `/etc/postfix/`), and a running Postfix is reloaded; every `iemap_*` lookup role granted CONNECT on one of the site's databases (its own and its test database) has its grants revoked in each with `DROP OWNED BY` and is dropped, this site's `iemap_<dbname>` included; the DKIM signing keys of the site's domains under `/etc/rspamd/dkim/` go and the signing list is rewritten without them, when the domains table can still be read (at a plugin uninstall it is already gone, and the keys are left, said, for a reinstall to pick up); the relay helpers `/usr/local/sbin/joinery-mail-listener`, `/usr/local/sbin/joinery-dkim-remove`, `/usr/local/sbin/joinery-dkim-add` and `/etc/sudoers.d/joinery-relay` go when present. **What stays:** the packages, Postfix itself running with its hostname, TLS certificate, renewal hook and milter settings, the spam scanner's configuration and the firewall's 25/tcp rule; a later site's installer runs over them. In a site container it exits 0 with nothing to do. A `DROP ROLE` that fails is reported with PostgreSQL's message naming the database that still grants to the role: that is a copy or restore of this site's database on the same cluster (`createdb -T` keeps the grants), not a defect, and the role goes when that database does.

### Enabling

1. Activate the plugin in **Admin > System > Plugins**
2. Run **update_database** from admin utilities to create tables and run migrations
3. **Mailbox** appears under **Emails** in the admin sidebar — it opens on the
   **Setup** tab

### The receive-mode choice (relay or direct)

One deployment-wide fact shapes every domain's DNS prescription: does mail come
straight to this server, or does a relay front it so the server's address stays
hidden?

**It is a setting, not a gate.** An undecided deployment receives directly and
works. The relay itself decides it: **Enable relay** in the Server tab's Relay
section sets `relay`, **Disable relay** sets `direct`, and either can be changed
at any time. A new relay starts enabled, so its arrival sets `relay` too.

`mailbox_receive_mode()` (`includes/receive_mode.php`) resolves the mode:

1. A site container has no mail server of its own
   (`mailbox_site_has_mail_server()`), so it is always `relay`.
2. The stored choice (`mailbox_receive_mode` setting) → its value.
3. Live domains with no stored choice → the mode reports what the deployment is
   actually doing (live relay row → `relay`, else `direct`).
4. Otherwise `''` — undecided, which every consumer treats as direct.

### Setup & verification (mailbox-first)

The **Setup** tab (`Emails > Mailbox > Setup`) verifies one mailbox at a time.
Pick a registered mailbox (from the Accounts tab) in the dropdown; the checks
scope to that mailbox and split into two groups:

- **Receiving** (always): the mailbox's domain DNS verified for *correctness*,
  not just presence (MX target actually resolves to this server, SPF authorizes
  the IP, DMARC published), that the domain is registered, that inbound mail is
  being authentication-verified (by rspamd), that the alias
  resolves, and an **end-to-end** proof — send a real message and watch it land
  in the logs. For an **IMAP-source** mailbox there is no MX/host stack, so this
  group instead reports the feed's connection state and last fetch.
- **Forwarding** (only when the mailbox forwards to an address off this site):
  the outbound relay, SRS, and DKIM signing — the checks that matter when mail
  is forwarded back out. A mailbox that forwards only to mailboxes on this site
  sends nothing, so it has no Forwarding group; it has a **Sending** group only
  if it keeps mail too.

Copy-ready DNS records and exact fix commands appear inline on any failing
check, along with one-click actions to enable the plugin or register a domain.
The tab cannot create DNS records or set reverse DNS for you (those live with
your registrar / VPS provider) — it detects, instructs, and verifies.

Every enabled hosted domain carries a **Test message to a receiver** row
(`domain.test_message`, neutral) with a **Send test message** button: one fixed
message from the domain to the probe mailbox, whose receiver records its SPF, DKIM
and DMARC verdicts in the message's `Authentication-Results` header. Its subject
carries a code (`Joinery mail check {16 hex}`) that finds it there. `MailTestProbe`
sends it: an ordinary domain's through `EmailSender`, from
`joinery-mail-check@{domain}`; a protected domain's through the signed-in compose
path, from the pressing person's first mailbox at that domain, as all of its mail
must leave. It is refused while email test mode or dry run is on (the probe would
never reach a receiver) and more than once per domain every ten minutes, a record
kept in the site's `cache/mail_test_send/`. The probe mailbox is
`test@dev.getjoinery.com` (`MailTestProbe::PROBE_ADDRESS`).

#### The read-only check engine

`InboundEmailSetupCheck::readOnly()` builds an engine that changes nothing and
calls nothing outside the machine but DNS. A full run has three deliberate side
effects, and the read-only engine skips each: on a fleet-relay deployment it asks
the fleet service for claim state, re-verifies pending claims and files a missing
one; it asks each mail provider's API for its DKIM and sending-domain state; and it
records the relay cutover verdict as a setting. Rows that needed the fleet or a
provider come back UNKNOWN, and `notAsked()` names which (`fleet`,
`provider_api`).

The agent's `mailbox_status` word, given one of the site's hosted domains, runs this
engine (`maintenance_scripts/sysadmin_tools/mailbox_status.php`, as the web user, so
a file-readability row reads as the Setup tab sees it). It returns each domain row's
id, status, severity and label, and which kinds of fix Setup offers for it (`fix`:
`action`, `command`, `dns_record`, `link`, `text`, or `none`) with a button's compiled
name (`fix_action`); never the summary, the detail or what the fix holds, which can
name a recipient or carry values to publish; the domain's flags (enabled, protected, send
lock asked for, sealed key present, selector, forwarding subdomain, owner set, owner
has a vault); and a fixed list of the domain's DNS names (MX and SPF at the domain,
`_dmarc`, `mail._domainkey`, the sealed key's selector, the forwarding subdomain's MX
and SPF), each read through the machine's own resolver, with the cached copy's time
left, beside each of the zone's authoritative nameservers, with a verdict (`agree`,
`node_differs`, `nameservers_disagree`, `zone_unreadable`, `node_error`) and which of
the two the Setup tab reads. A cached "no such name" has no readable time left and
shows as no answer with the time unknown. A name the site does not host is refused
before any lookup. Given no domain, the word lists the site's hosted domains beside
the spam-learning counts.

Below a focused domain's checks sit the things it does not lead with: the
**Sending identity** box (send protection, once asked for) and, once nothing is
left to fix, the domain's DNS publish box. Opening the send-protection ceremony
lifts the Sending identity box to the top of the page until it is left.

#### The automated mail identity (machine sender)

The site's automated mail — reminders, receipts, notifications, everything
sent with nobody signed in — can send from its own subdomain identity
(`mail.<domain>`) instead of the bare domain, keeping the bare domain reserved
for people. The **Automated mail identity** card
(`domain.machine_sender*`, in the Sending group and the domain-focused view)
owns this:

- **On/off is derived, never a toggle**: the machine sender is on when the
  `defaultemail` setting's domain is a proper subdomain of the focused domain.
  The setting that controls where system mail sends from IS the switch, so the
  card can never disagree with what happens at send time.
- **Off, and eligible**: a grey OPTIONAL card on the domain system mail sends
  as, offering the setup. Other domains show nothing.
- **Off, and blocked**: when `EmailSender::transactionalSendBlocker()` reports
  the system sender can never send (a protected identity, typically), the card
  is a REQUIRED FAIL — mail is being dropped and nobody chose that. An empty
  or invalid `defaultemail` matches no domain view, so that blocker surfaces
  as a `plugin.system_mail` row in the Server tab's health checks instead.
- **On**: the sub-checks are REQUIRED — provider registration in a *usable*
  state (registered-but-unverified fails), the provider's DKIM records live in
  DNS, SPF on the machine domain with the provider mechanism and a strict
  `-all` terminal (extra mechanisms pass; a softer terminal fails), the
  machine domain not itself protected, and an informational Reply-To row
  (`defaultreplyto` unset is a hint, never red). A **Send a test email**
  action proves the whole ambient path with one real send to the operator;
  with `email_dry_run` on it says so instead of reporting a suppressed send
  as proof.
- v1 verifies providers that implement `DkimRecordSource` (Mailgun, SES);
  other transports render guidance rather than fabricated verdicts.

The card's **setup ceremony** (`?machine_setup=1`, opened from the card)
walks: register `mail.<domain>` at the provider (one button when the provider
implements `SendingDomainRegistrar` — DKIM authority stays on the subdomain so
its keys align strictly), publish its DNS records (they join the domain's
publish-box plan while the ceremony is open), then switch system mail — a
local-part field (prefill `notifications`) plus `defaultreplyto` prefilled
with the domain's primary mailbox and saved unless cleared. The switch is
offered only once the earlier steps verify, and the action re-verifies
server-side. The subdomain is fixed to `mail.<domain>`, which is what lets
the ceremony hold no state: after any reload, progress is re-derived by
probing the provider and DNS. A custom subdomain takes the manual path
(register at the provider dashboard, point `defaultemail` at it).

The send-protection ceremony's readiness rows include **System mail has
somewhere to go**: a warning when `defaultemail` still sends as the domain
being protected, since protection will refuse every automated send. It warns
rather than blocks — proceeding past it is an explicit act.

#### Topology-aware prescriptions

Every prescription derives from the deployment's **receive topology**,
resolved from the `MailboxRelay` row: **colocated** (no relay row, or one its
owner disabled — the box is the MX), **self-hosted relay**
(`mrl_is_hosted = false`), or **hosted fleet slot** (`mrl_is_hosted = true`). A
relay row flips every prescription to relay targets, a hosted slot not switched
on yet included: the checklist walks the user to the relay end state, so
mid-cutover guidance already names the relay. **Disable relay** stores the
receive mode `direct` beside the flag, and a disabled relay under that mode is
not in front: every prescription names this server, so the checklist walks the
mail back here, and enabling the relay turns them round again. A site with no
mail server of its own stays behind its relay either way. Topology is
deployment-level; the security level is per-domain.

Under a fronted topology:

- **MX** must string-equal the relay's MX hostname (`mrl_mx_hostname`) and
  resolve to the relay's public IP. The box's address is never prescribed.
- **SPF** prescribes the outbound provider's mechanism alone
  (`v=spf1 <mechanism> -all`, from `EmailServiceProvider::getSpfMechanism()`)
  — a record naming the box FAILS, because it publishes the address the relay
  hides. Local-sendmail outbound gets no record prescription: that row
  prescribes switching to an API provider.
- **Relay identity rows** (the MX hostname's A record, the relay IP's PTR)
  replace the box's own A/PTR rows. On a fleet slot they are operator-published
  and render as neutral INFO when missing; on a self-hosted relay the tenant
  owns the zone, so they are REQUIRED with the fix.
- **Domain ownership** (fleet only, `domain.ownership`): the fleet accepts no
  mail for a domain until a TXT proof is published. The row behaves like every
  other DNS row — the challenge is filed automatically (at enrollment for
  every registered domain, and at domain registration while a slot exists),
  re-verified on every check pass, and shown with the copy-ready TXT record
  until it goes green. There are no buttons and no claim/verify vocabulary.
- **Cutover progress** (`plugin.relay_enable`): relays are born enabled, so
  this row reports how far the DNS move has come — INFO with the first
  incomplete reason while MX records move, PASS once every hosted domain's MX
  targets the relay (and every ownership proof is published). The one bad
  state — cutover complete while the relay sits disabled (mail
  arriving with no consumer) — is a REQUIRED FAIL, and the only row a relay
  disabled to receive directly gets. Every evaluation records
  its verdict in the `mailbox_relay_cutover_complete` setting, which is what
  the outbound doctrine enforcement and the origin-hidden health check read —
  a fronted deployment keeps sending the legacy way until the cutover verdict
  flips, so nothing breaks mid-move and nothing leaks after it. An evaluation
  whose lookup did not answer records nothing: the last verdict stands. Once
  the relay is disabled or deleted, the mail server check and the Relay section
  say that mail still goes to it for as long as the domains' MX records name it
  and its name points elsewhere (`mailStillGoesToGoneRelay()`, which asks the
  DNS again each time while the verdict says so).

Fleet state (slot + ownership proofs) is read live from the fleet service once
per check run — never cached; if the service is unreachable, the ownership row
renders one UNKNOWN naming the error and the rest of the page is unaffected.

#### The Server tab

What belongs to the whole mail server rather than one mailbox lives on the
**Server** tab (`/plugins/mailbox/admin/admin_mailbox_server`), which needs nothing chosen first: the
**Relay** section, this server's **mail identity** — the FQDN
(`mailbox_mail_hostname`, used as the MX target, HELO name, and PTR name) and
public IP — and the **health checks**: every layer (Postfix/pipe transport/domain
map/rspamd/Spamhaus/port 25, mail identity, plugin config, end-to-end), then
Domain DNS grouped by domain, a domain with nothing to act on folded to one line.
A bare-metal install sets the mail hostname to the site's own domain unless `install.sh site --mail-hostname=NAME` names another, so the MX record points at a name that already resolves here and whose certificate the mail server uses; `reconcile_site.sh` (run by `manage_domain.sh set` and by restores) moves it with the domain when it was unset or the old name, and `manage_domain.sh` re-runs the host installers so Postfix answers under it. A name of its own (`mail.example.com`) is set here and kept. `install_email.sh` gives an empty mail hostname the site's own domain (`webDir`) on a site receiving directly, with no relay, so a site installed without one gets it at its next setup run. Saving a new name here runs the mail setup again as a root request (`run_plugin_installer` for `mailbox`, the Plugins page's **Run setup again**), and Postfix answers under the new name about a minute later. Everything else is autodetected. The inbound
**provider** picker (`mailbox_provider`) is on the Settings tab. A check row's
one-click fix works the same on either tab (`includes/setup_fix_actions.php`),
and both tabs draw rows through `includes/setup_check_render.php`.

### The Accounts tree

**Emails > Mailbox > Accounts** is the single place to see and manage routing:
every domain, the mailboxes (aliases) nested under it, how each mailbox routes
(stored / forwarded / both), and any IMAP feed pulling mail into it. A domain is
either MX-hosted (mail pushed in) or an **IMAP source** (mail pulled in per
mailbox — e.g. `gmail.com`, no MX needed); both nest identically. The tree is the
overview and entry point; **+ Domain** and every **Edit** open the per-object editor
with context pre-filled. Under an **IMAP-source** domain the mailbox *is* its feed:
**Edit** opens one combined editor that manages the mailbox name, its reader, its
protection level and the IMAP feed together — there is no separate feed object.
Hosted (MX) domains keep a distinct **+ IMAP feed** per mailbox, which opens the
connect wizard — the feed is created there, attached to the hosted mailbox.

**+ Connect a mailbox** is how a pulled-in mailbox is created, and the only way
(`/plugins/mailbox/admin/admin_mailbox_connect`); **+ Mailbox** on an IMAP-source domain leads there too.
See *Connecting a mailbox* below.

### Adding a Domain

The Setup tab can register a domain for you (a one-click action on the
"Domain registered" check). To manage domains directly: on the **Accounts** tab
click **+ Add Domain**, enter the name
and save — Postfix picks it up immediately (the inbound domain list is read live
from the database; no host command, no per-domain Postfix config). Then use the
Setup tab to verify and publish the domain's DNS records. **+ Add Domain**
creates hosted domains only: an IMAP-source domain (`gmail.com`) comes into
existence through the connect wizard, together with its first mailbox.

### Adding an Alias (mailbox)

1. On the **Accounts** tab, click **+ Mailbox** on the hosted domain you want
2. Enter the alias name, delivery mode, and destinations (for forwarding)
3. Save

### Connecting a mailbox

A mailbox whose mail lives somewhere else — Gmail, Microsoft 365, Yahoo/AOL, iCloud,
Fastmail, or any IMAP host — is created by the connect wizard
(`admin_mailbox_connect`, permission 10), reached from **+ Connect a mailbox** on the
Accounts tab. It is one page in four states, chosen by what is known rather than by a
step in the URL:

| State | Shown when | Asks |
|---|---|---|
| `provider` | nothing chosen yet | where does this mail live — nothing else |
| `register` | the chosen sign-in is OAuth and this site is not registered with that provider | that provider's app credentials, inline, plus the callback URL to paste |
| `signin` | the provider is ready | sign in; who reads the mailbox; what protection it gets |
| `configure` | a connected feed exists | the real folder list, how much history to bring in, what to call it |

**The easiest sign-in comes first.** The signin step offers the preset's default
method — an app password wherever the host honors one, with a guided **How do I
get this?** modal linking to the host's own app-password pages. A password
sign-in proves itself against the mail server before anything is created: a
refused credential fails on the signin form with the server's reason, and no
mailbox exists until the login has succeeded (the OAuth path is verified by its
consent round trip). A host that also
supports OAuth (Gmail) keeps it behind **Other options** (`method=oauth2`),
because OAuth costs a one-time app registration in the provider's developer
console; the register step, when it appears, offers the app-password way back.
Microsoft is OAuth-only — outlook.com retired basic auth.

The order is the point: each question is asked at the first moment it can be answered.
The folder list is a fact about a connected account, so it comes after signing in; the
provider registration is asked for only when it is missing, and only for the provider
being used.

**Consent creates the mailbox.** The flow payload carries the operator's *intent* —
provider, reader, protection level — and no ids, because none of those rows exist yet.
`InboundImapOAuthConsumer` creates the mailbox on success through
`ImapFeedProvisioner::provision()`, which is the one path a pulled-in domain, alias,
grant and feed come into being by; the combined editor edits what it made. A grant that
carries `account_id` instead is a **reconnect**, and stores the token on the feed that
already exists. A mailbox asked for at Private that already holds mail, or records of sent
mail, in the clear is left at Standard, and the operator is told to raise it from its editor,
where the ceremony seals what is there.

**The address comes from the provider.** Google and Microsoft report which account
consented (`OAuth2Client::fetchIdentity()`), and that answer is authoritative — it is
the address the IMAP session will authenticate as, so a typed one that disagrees is
simply wrong. Where a provider cannot say, the wizard asks, with the grant already held
in the session; losing the convenience never loses the connection.

**Someone else can sign in.** Choosing that creates the mailbox with no token: it
appears on the Accounts tree switched off with its normal **Connect** button, finished
later by a permission-10 admin on the owner's device.

**Protection is asked before the import, deliberately.** Sealing happens per message at
store time, so a mailbox set to Private *before* its archive is imported seals every
message as it lands, at no extra cost. Set afterwards, the same end state means the
backlog pass rewriting every stored row, 200 at a time, from the browser.

The feed is created **disabled** and starts fetching when the configure step is
finished, so an abandoned flow leaves a mailbox that is visibly not enabled rather than
one quietly collecting mail nobody finished asking for.

**A connected account is not a hosted domain.** Connecting `name@gmail.com` creates a
domain row for `gmail.com` marked as an IMAP source — bookkeeping for the mailbox, never
an identity this deployment owns (`InboundEmailDomain::is_authoritative()` answers no).
Nothing treats it as hosted here: anyone can still register or set a recovery address
`@gmail.com`, no DNS is checked or prescribed for it, no Joinery Direct signing identity
is minted for it, and the messenger does not treat its addresses as local. Mail from the
mailbox leaves **only** through the connected account's own SMTP: when the feed is
disabled, unauthorized, or a generic IMAP host with no SMTP, the reader's compose shows
the reason before anything is written, the Setup tab's Sending row says the same, and a
send refuses with the same words — it never falls through to the site's provider or the
relay (`MailboxSender::sendCapabilityFor()` is the one answer all three read). The setup
wizard's Email step counts a syncing connected account as a complete receiving
arrangement ("connected account", green), and "connection paused" when the feed is off.

**Plus-tagged addresses cannot be connected.** A mailbox local part admits no `+`, so
`name+tag@gmail.com` is refused with the base address named; connect `name@gmail.com` —
the provider delivers the tagged form to the same inbox, so nothing is lost.

**The configure step asks about sync too.** The discovery connection that lists the
server's folders also detects its sync capabilities, so when the server can keep two
copies in step the wizard offers the same **Keep in step with the original** choice
(Off / Read-only / Two-way, with the deletion and compose toggles) that the mailbox
editor carries — see [Sync](#sync-read-only-and-two-way). When the server cannot, the
step says plainly that the feed is a one-way import that never changes the original.

## Server Setup

On an apt-based server with its own mail stack, run
`provisioning/install_email.sh` as root, once per deployment. (A site container
has none and receives through a relay: see
[A site container has no mail server](#a-site-container-has-no-mail-server).)
It installs Postfix, `postfix-pgsql` and rspamd and
applies the **fixed** base configuration, idempotently:

- the `joinery` pipe transport in `master.cf`;
- `virtual_transport = joinery`, `inet_interfaces = all`, a safe
  `mydestination`, and `smtpd_recipient_restrictions`: the Spamhaus block
  lists, then the recipient lookup (see **Unknown recipients are refused
  during the SMTP conversation** below);
- `queue_minfree` at 512 MB: while the disk that holds Postfix's queue has less
  free, a connecting server is answered `452` and tries again later. A site whose
  `smtp_host` is its own Postfix cannot send then either; what is handed to
  `sendmail`, or to an outside provider, still goes. The router puts arriving mail
  off in the same way while the disk of the site's `uploads` folder has under
  512 MB free (`DiskAllowance::isFull()`);
- `mailbox_size_limit` at 50 MB, for one system account's own file under
  `/var/mail`;
- `virtual_mailbox_domains` wired to a PostgreSQL map (see below) so Postfix
  reads the live inbound-domain list straight from the database;
- rspamd, the one program that checks mail — a milter on `localhost:11332`
  that strips every `Authentication-Results` line a message arrives with,
  stamps its own SPF/DKIM/DMARC verdicts and the `X-Spam` headers, and signs
  what this server sends for a domain that has a key. It never refuses or
  delays mail (see **Content spam filtering** and **DKIM signing** below). It
  comes from its makers' own package source (see **Where rspamd comes from**
  below);
- Postfix's two milter lists, each naming rspamd alone: `smtpd_milters =
  inet:localhost:11332` for arriving mail and `non_smtpd_milters =
  inet:localhost:11332` for what this server sends, with
  `milter_default_action = accept` so a stopped rspamd never blocks mail;
- `myhostname` held equal to the configured mail hostname. rspamd stamps its
  verdicts under the name Postfix gives it, and that is the name the app
  trusts (see **Inbound authentication** below).

It runs again on every upgrade and every daily converge, and restarts Postfix
only when what Postfix runs on differs from what it was last started on there:
every `/etc/postfix/*.cf` (`main.cf`, `master.cf`, the pgsql maps) and the
STARTTLS certificate and key `main.cf` names, or when Postfix is not running.
The record is `/var/lib/joinery/postfix.applied`, written once a restart leaves
Postfix running, so a run that died before its restart is restarted by the
next. A restart drops each SMTP session in progress; an unchanged run drops none.

The only genuinely per-deployment work left is DNS, and per-domain DKIM keys.
Adding or removing an inbound domain needs **no host action** — see below.

### Inbound authentication (SPF / DKIM / DMARC)

**The app never computes these verdicts itself.** SPF and DMARC are *structurally
impossible* to compute at the PHP layer: SPF is a function of the connecting
client IP evaluated against the sender domain's record, and the inbound Postfix
pipe (`utils/inbound_email_handler.php`) only ever receives the raw MIME on
stdin plus the envelope recipient — the connecting IP is known only to `smtpd`,
before the pipe. So the verdicts come from whoever ran the inbound MTA, in one
of two trusted forms, resolved by `InboundEmailRouter::readAuthResults()` in
precedence order:

1. **Webhook provider verdicts.** A provider that received and verified the
   message upstream (Mailgun, SendGrid, SES) returns its SPF/DKIM/DMARC results
   from `handleInbound()` as an `auth` array. The webhook dispatcher threads
   that into `processDelivery()`, which routes the message to each address the
   provider names (SES sends one notification for all of them) with
   `processEmail()`, and the router records it with
   `iem_auth_source =` the provider key (`mailgun` / `sendgrid` / `ses`).
2. **Authentication-Results header.** For the self-hosted Postfix path, rspamd
   evaluates SPF/DKIM/DMARC on receipt, as Postfix's milter, and stamps one
   `Authentication-Results` header under the mail hostname.
   `AuthenticationResults` (in `includes/`) parses that header and the router
   records `iem_auth_source = 'milter'`.
3. **Relay stamps.** Under a fronted topology the relay is the verifying MTA: its
   own rspamd evaluates the message on receipt, and the sealer carries every
   `Authentication-Results` line into the `.meta` sidecar.
   `InboundEmailRouter::authFromRelayMeta()` reads them when the message is
   pulled and records `iem_auth_source = 'relay'`. The DMARC policy named on the
   same line as the dmarc verdict travels in the same sidecar, so the auth rule
   applies identically on the milter and relay paths.

Either way the verdicts land in `iem_spf_result` / `iem_dkim_result` /
`iem_dmarc_result`, and the policy in `iem_dmarc_policy`. Each provider normalizes its native field values to the same
token set the header parser produces: `pass | fail | softfail | neutral | none |
temperror | permerror`. A method a source does not assert reads `none`. Only SES
reports a real DMARC verdict; Mailgun and SendGrid report SPF and DKIM only, so
their `dmarc` reads `none`.

**Trust model.** Provider verdicts are trusted only because they ride that
provider's authenticated delivery path: Mailgun's HMAC-signed POST (verified in
`MailgunProvider::handleInbound()`), SES's SNS message signature (verified
against AWS's signing certificate, taken only from `https://sns.<region>.amazonaws.com/`
with a real region name: a storage bucket's address ends the same way) on a notification from the operator's own topic (`ses_inbound_topic_arn`:
Amazon signs every customer's topics with one certificate per region, so the
signature alone does not say whose mail it is; a blank setting rejects all
inbound, and only that topic's subscription is confirmed), and a shared secret on the Destination URL for SendGrid Inbound Parse
(which does not sign its requests — a blank `sendgrid_inbound_secret` rejects
everything). A forged `X-Mailgun-Spf`, `SPF`, or `receipt` blob on mail that did
**not** arrive through the matching provider is never honored: the `auth` key
only exists when that provider object handled the request. For the header path,
a message can carry attacker-supplied `Authentication-Results` lines from
upstream hops, so the parser honors **only** a line whose authserv-id is the one
belonging to the MTA that actually verified this message. Lines stamped by
anyone else are discarded, and the trusted name differs by path:

- **Colocated:** Postfix's `myhostname`, which rspamd stamps under and which
  `install_email.sh` converges on `mailbox_mail_hostname`. They must match or
  verdicts are ignored.
- **Relay (self-hosted or fleet slot):** the relay's own mail hostname, resolved
  by `MailboxRelay::authservId()` and passed in by `RelaySpoolConsumer`. That is
  `mrl_authserv_id` when recorded, falling back to `mrl_mx_hostname`. The two
  differ on a hosted fleet slot, where the MX hostname is a per-tenant record
  (`<slug>.<zone>`) and the shard stamps under its own hostname — so the slot
  carries the shard's name in `authserv_id` from the fleet coordinates. On a
  self-hosted relay they are the same host. This pairs with the relay's rspamd
  stripping every `Authentication-Results` line a message arrives with before
  it stamps its own — so the one
  authserv-id accepted here is the one name a sender cannot smuggle in. The
  deployment's own `mailbox_mail_hostname` is **not** trusted on a pulled
  message; nothing on the relay strips lines carrying it.

**What a result line is worth.** The line also repeats words the sender chose: the
envelope address and the greeting name of the sending server. So a pass counts only
on a line written the way a verifier writes one (no stray quote or backslash, SPF and
DMARC answered once each); on any other line only a `fail` is taken. And a DMARC `pass`
vouches for the domain it names (`header.from=`), not for the message: when the `From`
line shows an address outside that domain, or names no single sender, `iem_dmarc_result`
is `none` (`InboundEmailRouter::forShownSender()`). A webhook provider names no domain,
and its pass stands while the line names one sender. Mail the relay sealed to a Private
mailbox shows its `From` line only when it is opened; the verdict is settled then.

**The `unverified` state is normal, not a failure.** When neither a provider
verdict nor a trusted `Authentication-Results` header is present — rspamd
stopped or not installed, or mail that arrived some other way — the verdicts read
**`unverified`** and `iem_auth_source = 'none'`. A hand-rolled `fail` is
**never** emitted; an honest `unverified` is safer than a confident-but-wrong
verdict. Misreading a provider field is fail-safe the same way: an unrecognized
value falls through to `none` (or, when no verdict field is present at all,
`unverified`) — never a synthesized `pass`. The valid `iem_auth_source` values
are `milter`, `relay`, `mailgun`, `sendgrid`, `ses`, and `none`.

**One place turns a source into a readout.** `InboundEmailMessage::authIsVerified()`
answers whether a row's verdicts mean anything (derived from the source→name map,
so it can never lag the router's list), and `authReadout()` turns them into a
plain-language state every display surface shares:

| `state` | Headline | When |
|---|---|---|
| `verified` | Sender verified | DMARC `pass`; where the service that took the mail in reports no DMARC (Mailgun, SendGrid), SPF and DKIM both `pass` |
| `failed` | Sender could NOT be verified | DMARC `fail`, or no DMARC verdict with SPF and DKIM both `fail` |
| `partial` | Sender partly verified | a trusted source, mixed results |
| `unchecked` | Sender not checked | no trusted source — with the reason: imported from an archive, collected over IMAP, or simply never received here |

It is a **readout, not a disposition** — what a verdict does to a message is
`InboundEmailRouter::classifySpam()`'s call alone, and the states above are
deliberately coarser than the filing rule. The Mailbox reader renders the
headline plus who checked it (`Sender verified · checked by your mail relay`)
with the acronyms on hover; the admin message detail page shows the headline
*and* the three raw verdicts, because an operator chasing a delivery problem
needs to see which one failed. Neither ever renders a bare red `fail`. The
reader payload carries the whole readout under `auth`, so native and API
consumers say the same thing without reimplementing any of it.

#### Verification-capability warning (Setup tab)

The Setup tab runs an **Inbound authentication verified** check
(`host.inbound_verification` in `InboundEmailSetupCheck`) so a missing or broken
verifier surfaces as an explained warning rather than a silent `unverified`:

The check reads the topology first, because which verifier to interrogate
follows from it. Under a fronted topology inbound mail never reaches this box's
rspamd, so its state is not evidence of anything and is not probed — the
question is whether the relay's stamps are arriving.

- **WARN** — the selected provider has no inbound verification path at all,
  **or** the provider is Postfix but verification is broken (rspamd stopped,
  not in `smtpd_milters`, unreachable on its port, or Postfix naming itself
  something other than the mail hostname). Fix: **Run mail setup again** on the row (a root request that runs `install_email.sh`; the root command where this machine has no root actor), then send a test
  message to confirm an `Authentication-Results` header appears.
- **WARN (fronted)** — mail is arriving from the relay but none of it carries a
  verdict. The relay is delivering while its stamps are being refused, which is
  what an authserv-id that is not the relay's mail hostname looks like, or a
  relay whose own rspamd is stopped. Fix: re-run the relay provisioner on the
  relay host, then send a test message. This case is called out separately
  because the alternative — reporting it as *nothing has arrived yet* — hides a
  live defect behind a to-do.
- **INFO** (neutral) — the verifier is in place, but no verdict-carrying mail has
  arrived **yet** to confirm it. For Postfix, a webhook provider
  (Mailgun/SendGrid/SES) or a relay it simply means no message stamped with that `iem_auth_source` has
  been received yet. We legitimately can't tell yet — not an alarm.
- **PASS** — recent mail carries verdicts (`iem_auth_source` = `milter` for
  Postfix, `relay` under a fronted topology, or `mailgun` / `sendgrid` / `ses`
  for a webhook provider). The behavioral signal (verdict-carrying mail actually
  seen) is authoritative, because a milter can be wired-but-unreachable; for
  Postfix the config probe only enriches the reason.

#### End-to-end delivery check (Setup tab)

The **End-to-end delivery** check (`e2e.test_message`) is the only proof that
the outside world can actually reach an address: that inbound port 25 answers on
a colocated deployment, or that the relay is reachable and its spool is being
pulled on a fronted one.

It asks both places an arrival is recorded, because the two ingest paths record
in different ones. The colocated path writes a transaction row per message
(`iel_inbound_email_logs`) and the check reports its status and time. The relay
path stores the message and writes no transaction row — the relay already made
the forwarding decisions, so there is no local transaction to log — and the
check falls back to the stored message (`iem_inbound_email_messages`). Asking
only the log would leave a relay deployment permanently warning that nothing has
ever arrived while its mailbox fills up.

### The inbound-domain list is live, never "installed"

`install_email.sh` writes `/etc/postfix/joinery-domains.cf`, a `postfix-pgsql`
map (`640 root:postfix`), and sets:

```
virtual_mailbox_domains = pgsql:/etc/postfix/joinery-domains.cf
```

For every inbound recipient, Postfix asks the database whether that domain is
an active inbound domain. Adding, removing, enabling, or disabling a domain
in the admin UI is therefore effective immediately — no SSH, no root, no
re-run, and no drift. `install_email.sh` creates a dedicated least-privilege
PostgreSQL role for its maps — it can `SELECT` the inbound-domain list and the
four alias columns the recipient lookup reads, and nothing else, never the
application's superuser — and writes the maps. The role may hold at most 10
connections, so a flood of lookups answers "try again later" rather than
exhausting the site's database. Its password lives only in the map files and is
kept while they are intact; delete them and re-run `install_email.sh` to rotate
it.

If Postfix's `smtpd` / `trivial-rewrite` services run chrooted, `install_email.sh`
wires the map as `proxy:pgsql:...` instead (proxymap runs un-chrooted). Modern
Debian/Ubuntu ship these services un-chrooted, so the bare `pgsql:` map is used.

### Unknown recipients are refused during the SMTP conversation

Mail for an address the site does not have is refused while the sending server
is still connected (`550 5.1.1`), so the real sender's own mail system tells
them and this box sends nothing. A refusal after acceptance would make Postfix
mail a bounce to the message's sender, which on spam is a forged stranger
(backscatter) and a fast way onto a block list. The hardened ingest relay
answers the same way from its merged access map (see **Map sync** below). It
accepts `postmaster` on a refusing domain too; with no alias for it, the sealer
stores it under the tenant's transport key, and the site's pull consumer files
a report and drops anything else, as the router does.

`install_email.sh` writes a second map, `/etc/postfix/joinery-recipient-access.cf`,
and ends `smtpd_recipient_restrictions` with
`check_recipient_access proxy:pgsql:/etc/postfix/joinery-recipient-access.cf, reject`:
this server takes mail for the addresses the lookup names, and for no other.
Every smtpd process asks it, so it is always read through proxymap, which
shares a few connections between them. It reads the rows
`InboundEmailRouter::processEmail()` reads and answers as the router would decide:

| Recipient | Answer |
|---|---|
| an `SRS0=` bounce address on one of our domains or forwarding subdomains | accepted (the router's SRS handling owns it) |
| an enabled alias | accepted |
| `base+tag` where `base` is an enabled *handler* alias | accepted (an alias without a handler is never sub-addressed; see [Email handlers](#email-handlers-and-personal-addresses)) |
| any address on a domain whose catch-all stores, or forwards to an address | accepted |
| `postmaster` (every mail domain must accept it; the DMARC `rua` we prescribe points at it) | accepted |
| anything else on a domain with `ied_reject_unmatched` on | refused, `550 5.1.1` |
| anything but an SRS bounce on a forwarding subdomain | refused, `550 5.1.1` |
| anything else on one of our domains (it discards unmatched mail) | accepted, and the router discards it |
| an address on no domain of ours | no answer, so it is refused (`reject` comes next) |

A connected Gmail/Outlook feed's anchor domain (`gmail.com`, `ied_is_imap_source`)
is in neither map: this box does not receive that domain's mail, so Postfix
refuses it as a relay attempt, and the router does not route it
(`InboundEmailDomain::is_authoritative()`).

The query is in `render_pgsql_map.php` (`recipient_access_query()`), and the
role is granted exactly the columns it reads. `install_email.sh` runs the
freshly rendered lookup once as that role before it replaces the installed one
or points Postfix at it, and stops without changing either if it cannot. A
probe refused only because the role is at its connection limit (Postfix is
holding them all) leaves the installed lookup as it is and lets the run carry
on. A lookup that cannot complete when mail
arrives (the database is down, a grant is missing) is a
`451 4.3.5 Server configuration error`, and the sender retries. Postfix then
leaves the database alone for its pgsql `retry_interval` (60 seconds), so
answers come back within a minute of the database returning.

After acceptance nothing bounces:

- The router's own refusals (exit 67) stay as a backstop. With the lookup in
  front none should happen; the pipe handler logs each one as a mismatch
  between the lookup and the router.
- `postmaster` with no alias on a refusing domain, and an SRS bounce address
  while SRS is off, are accepted by the lookup, so the router drops them (a
  deliverability report to `postmaster` is filed first) instead of refusing.
- Content, the store cap and filters store, drop or defer (exit 75). A
  deferral still standing when Postfix's `maximal_queue_lifetime` ends would
  be bounced, so the pipe passes `${queue_id}` and the handler, on the
  message's last retries (the final two `maximal_backoff_time` of its queue
  lifetime, or its second half when the lifetime is shorter than that, timed
  from the `Received` header naming that queue id, else the topmost `Received`
  header), drops it and logs it to the domain's routing log instead of
  deferring (`InboundDeferralExpiry`).
- The handler never exits with a status Postfix would bounce: everything that
  can fail, the database included, runs inside its `try`, and a fatal error PHP
  cannot catch (out of memory) is turned into the same deferral by a shutdown
  guard. What it cannot reach is Postfix killing it at `command_time_limit`:
  Postfix defers that itself, and a message that times out on every retry is
  bounced at the end of its queue lifetime.

### DNS (per domain)

```
@                 MX   10  mail.yourserver.com.
@                 TXT  "v=spf1 ip4:YOUR_SERVER_IP -all"
mail._domainkey   TXT  "v=DKIM1; k=rsa; p=YOUR_PUBLIC_KEY"
```

### Postfix reference (non-apt systems)

`install_email.sh` is the supported installer. On a non-apt system, apply the
equivalent fixed config by hand. In `/etc/postfix/main.cf`:

```
virtual_transport = joinery
virtual_mailbox_domains = pgsql:/etc/postfix/joinery-domains.cf
inet_interfaces = all
mydestination = localhost, localhost.localdomain

# Mail this box sends leaves over IPv4: the box's IPv6
# address has no reverse DNS and no SPF entry, and receivers refuse it.
smtp_address_preference = ipv4

# rspamd is the only milter; a stopped rspamd never blocks mail.
milter_default_action = accept
smtpd_milters = inet:localhost:11332
non_smtpd_milters = inet:localhost:11332

smtpd_recipient_restrictions =
    permit_mynetworks, reject_unauth_destination,
    reject_rbl_client zen.spamhaus.org=127.0.0.[2..11],
    reject_rhsbl_helo dbl.spamhaus.org=127.0.1.[2..99],
    reject_rhsbl_sender dbl.spamhaus.org=127.0.1.[2..99],
    check_recipient_access proxy:pgsql:/etc/postfix/joinery-recipient-access.cf,
    reject
```

Spamhaus is the only list rejected on. Zen and DBL are built for it — low
false positive, and Zen deliberately excludes the shared outbound ranges ESPs
send from. Lists that do cover those ranges (SpamCop, Barracuda) list an IP on
a brief automated trigger and de-list hours later, so rejecting on them bounces
ordinary mail from Mailgun, SendGrid or Google at random, and permanently: a
5xx tells the sender never to retry. A weaker signal belongs in content
scoring, not at RCPT time.

Each list name is followed by the answers that mean "listed" (zen
`127.0.0.2`–`127.0.0.11`, dbl `127.0.1.2`–`127.0.1.99`). A bare list name
refuses a sender on **any** answer, and Spamhaus answers `127.255.255.x` to a
DNS resolver it will not serve (a public resolver, or one over its free quota)
— every sender would be refused. With the filter such an answer refuses
nobody, and the Server tab's **Spamhaus blocklist answering** row
(`host.spamhaus`) warns "Spamhaus is not answering this box": it asks
Spamhaus's permanent test entry, `2.0.0.127.zen.spamhaus.org`, which always
answers `127.0.0.2`. A relay reports the same thing as `spamhaus` in its
status (`answering`, `refused` or `no_answer`), and a deployment behind one
shows it as its own row (`host.relay_spamhaus`). It is a warning only; mail
still arrives and is still scored.

`myhostname` must equal your mail hostname (== `mailbox_mail_hostname`):
rspamd stamps its verdicts under that name. rspamd's own configuration is the
set of `local.d` files `provisioning/rspamd_stateless.sh` renders; see
**Content spam filtering** below.

**Where rspamd comes from.** rspamd reads every stranger's mail, so it has to get
its security fixes. Its makers ship them from a package source of their own,
`https://rspamd.com/apt-stable/`; the build Ubuntu carries gets none. Every
server that checks mail, a site's own and a relay, takes it from there through
`rspamd_install_package()` in `provisioning/rspamd_stateless.sh`, which writes
four files:

| File | What it does |
|---|---|
| `/etc/apt/keyrings/joinery-rspamd.asc` | The makers' signing key, carried in the script and never downloaded. It is trusted for this source alone. A new key from them is a change to the script |
| `/etc/apt/preferences.d/joinery-rspamd.pref` | Lets apt see the package `rspamd` in that source and no other (every other package there has priority -1) |
| `/etc/apt/apt.conf.d/53joinery-rspamd` | Lets the nightly automatic updates take it |
| `/etc/apt/sources.list.d/joinery-rspamd.sources` | The source itself, written last |

On a site's own mail server the daily run of `install_email.sh` brings a newer
version, and so do the nightly automatic updates where it needs no other new
package. A relay has the nightly updates alone. One that waits longer than a day
shows as a security fix waiting (see *Security fixes waiting* in the Installation
guide). A version that would remove another package, such as Postfix, is not
installed.

If the source cannot be read, a server keeps the rspamd it has, and a new server
gets Ubuntu's build until the makers' can be had. The source stays listed while
apt only warns about it, and on a relay always. One that makes `apt-get update`
fail (an error page in its place, or a first list signed by another key) is taken
off a site's server, where other installers depend on that command, and the next
run writes it again. `provision_spam_scanner.sh status` prints the version and
whose build it is (`rspamd_version=`, `rspamd_source=makers|distribution`).

`/etc/postfix/joinery-domains.cf` (the pgsql map). `install_email.sh` creates
the dedicated role and writes this file automatically; on a non-apt system,
create the role by hand — `CREATE ROLE "iemap_<dbname>" LOGIN PASSWORD '...';`
then `GRANT SELECT ON ied_inbound_email_domains` and
`GRANT SELECT (iea_ied_inbound_email_domain_id, iea_alias, iea_is_enabled, iea_delete_time) ON iea_inbound_email_aliases`
to it — and write both maps as that role, printing them with
`IEMAP_PASSWORD=... php provisioning/render_pgsql_map.php iemap_<dbname> /path/to/Globalvars_site.php domains`
(and `recipient_access` for `/etc/postfix/joinery-recipient-access.cf`). Each is:

```
hosts    = localhost
user     = iemap_<dbname>
password = <the role's password — lives only in this file>
dbname   = <db name>
query    = <the query the renderer prints>
```

Add to `/etc/postfix/master.cf`:

```
joinery   unix  -  n  n  -  5  pipe
  flags=DRh user=www-data
  argv=/usr/bin/php /var/www/html/SITENAME/public_html/plugins/mailbox/utils/inbound_email_handler.php ${recipient} ${queue_id}
```

(Use the PHP CLI path for your system — `install_email.sh` resolves it
automatically; the official `php` Docker images ship it at `/usr/local/bin/php`.)

Mail a server sends leaves over IPv4. `install_email.sh` sets
`smtp_address_preference = ipv4`, and the Setup tab's "Mail leaves over IPv4" row reads it back (`host.outbound_ipv4`). It is a
preference: a receiver that publishes only IPv6 mail servers is still reached
over IPv6.

### DKIM signing

rspamd signs what this server itself sends. Postfix hands it every outgoing
message (`non_smtpd_milters`, and `smtpd_milters` for mail submitted from
localhost), and it adds a DKIM signature when the domain in the `From` header
has a key, with selector `mail`. A domain with no key is sent unsigned; mail
arriving from outside is never signed. rspamd adds no spam or
`Authentication-Results` headers to mail this server sends.

A domain's key is a directory, `/etc/rspamd/dkim/<domain>/`, holding
`mail.private` (readable by rspamd and the web server's group, nobody else)
and `mail.txt` (the DNS record). **The directory is the truth:** a domain
signs exactly while its key is there. `/etc/rspamd/dkim/signing.map` lists the
domains for rspamd, one `<domain> <key path>` line each, and is always written
from the directory. rspamd re-reads it on its own within seconds, so adding or
removing a key restarts nothing. `MailboxDkimSigner::localKeyFile()` is the
one place the app knows the path.

`milter_default_action = accept` guarantees a stopped rspamd never blocks or
defers mail; while it is stopped, mail this server sends leaves unsigned, and
the Setup tab's **rspamd (mail checking and signing)** row (`host.checker`)
says so.

Generating a key is a **per-domain** step (a key file on disk plus a DNS record
cannot be a database lookup). `provisioning/provision_dkim.sh` does the whole
host side in one idempotent command:

```bash
sudo bash plugins/mailbox/provisioning/provision_dkim.sh example.com
```

It generates the key with `rspamadm dkim_keygen`, rewrites `signing.map` from
the key directory, and prints the DNS TXT record to publish
at `mail._domainkey.example.com`. Re-running for a domain that already has a
key is a no-op that just reprints the record. The Setup tab's "DKIM signing
key" check offers this exact command as its fix, and the following "DKIM record
published" check then hands you the TXT record as a copy-paste DNS fix.

Forwarding works without a DKIM key; only outbound DKIM signing is affected.

**The Setup tab's DKIM rows follow the signing path** (specs/mailbox_provider_dkim.md):
the local signing key above is prescribed wherever something on this box signs
with it — rspamd as the mail leaves through local Postfix (colocated
deployments), or the app itself on a relay-fronted main box, which signs an
ordinary domain's mail with the same key before handing it to the provider
(`MailboxDkimSigner::signsStandardInApp()`). When composed mail rides an API
provider — always the case on a relay-fronted deployment, and additionally on
colocated deployments whose active provider is API-class — the provider's own
DKIM record is prescribed as well, and the row verifies exactly that: providers implementing
`DkimRecordSource` (Mailgun, SES — see
[email_system.md](../../../docs/email_system.md#provider-dkim-records-optional-capability))
report their required records from their own API, and the Setup tab renders one
row per record, each checked against live DNS with a copy-paste fix. A domain
not registered at the provider gets a row saying so. For a provider that
refuses a From domain it does not hold (`RefusesUnregisteredSenderDomains`:
SMTP2GO) the row is a required failure, because none of the domain's mail
leaves, members' own mail included; for one that signs as its own domain
instead (Mailgun) it is a warning that the mail fails DMARC alignment. Either
row offers **Register {domain} at {provider}** (`register_sending_domain`) when
the provider implements `SendingDomainRegistrar`, and otherwise names the
provider's dashboard. For a refusing provider the records alone are not
enough: the provider must also have verified the domain on its side, so a
**Sending domain verified** row reads its state (`getSendingDomainState()`):
active passes; anything else is a required failure with **Ask {provider} to
check {domain} again** (`verify_sending_domain`, the provider's
`verifySendingDomain()`). A provider without the capability gets generic guidance
naming it.

### Firewall

On a server with its own mail stack, `install_email.sh` runs `ufw allow 25/tcp`
when ufw is active, and that server's Postfix owns port 25.

A starter host and a Managed site's server open no port 25: their sites run in
containers with no mail server (below), and receive through a slot on the
operator's relay fleet, which the site's plan grants (see *Two ways a slot is
granted*).

### A site container has no mail server

A site in a Docker container carries no Postfix and no rspamd. The base image
is built without them, and `install_email.sh`, which the container's start
command runs for every active plugin through `_plugin_installers_start.sh`,
installs and starts nothing there: it says the site receives mail through a
relay and exits 0. Where the site runs comes from `deployment_environment` in
the site config, which the installer writes.

**A bare-metal server can be installed without one too.** `install.sh server
--no-mail-server` installs no Postfix and binds no mail directories, and
`install.sh site --no-mail-server` writes `local_mail_server = none` in the
site's config. `install_email.sh` reads that and installs nothing, at install
and at every later converge, upgrade and "Run setup again", so port 25 is
never opened. `mailbox_site_has_mail_server()` reads the same line, so such a
site is treated exactly as a container is everywhere below: only a relay can
take its mail in, and it enrols itself with the hosted relay where its
operator seeded the fleet settings. A Managed site sold through Server Manager
is built this way.

So mail that arrives by SMTP reaches a container site only through a relay
(`mailbox_needs_relay()`). The relay takes the mail in, checks it (SPF, DKIM,
DMARC and spam), and the site collects it from the relay's spool. A webhook
provider (Mailgun, SES, SendGrid) and an IMAP feed need no mail server, and
work in a container as anywhere else. Sent mail leaves through the configured
provider, which signs it.

**A container's relay hides nothing.** The box's address is shared with its
neighbours and published in their DNS, so the hidden-origin rules of a
relay-fronted server do not apply: SPF names the sending providers (never the
box), and needs nothing at all when they send with their own return-path domain
(SMTP2GO, Joinery services); no provider is refused for compose; Joinery Direct
is served from the site's own web host; and `checkOriginHidden` does not run.

On the Server tab, for a container whose mail arrives by SMTP:

- the receive mode is relay whenever it would otherwise be direct;
- the host layer is one row, **How mail reaches this site**: red with no relay
  while a domain receives here, red with the relay disabled, green behind an
  enabled one. There are no Postfix, port 25, rspamd or HELO-name rows, and no
  **This server's mail identity** box;
- a sending setting aimed at this box's own mail server (an SMTP provider or
  forwarding SMTP host on localhost, or no provider at all) gets a red row,
  **Where sent mail goes**, since that mail never leaves;
- with no relay, each domain's MX row says a relay is needed, and the DNS plan
  prescribes no MX and no A record for the box. A managed domain's mail step
  publishes the rest and stays open until a plan carries an MX;
- the Local mail listener box never shows, and its actions are refused;
- the provisioning check asks for an enabled relay instead of port 25.

On a **systemd host**, `install_email.sh` runs `systemctl enable`, so Postfix
and rspamd restart on boot.

## Settings

Delivery-policy settings — spam filtering, forwarding limits, the forwarded-From
display, and retention/storage caps — are edited on the **Settings** tab, along
with the inbound provider. This server's mail identity (hostname/IP) and the relay
live on the **Server** tab.

| Setting | Default | Description |
|---|---|---|
| `mailbox_enabled` | `0` | Master switch |
| `mailbox_mail_hostname` | (empty) | FQDN of this mail server — MX target, HELO, PTR (set on the Server tab) |
| `mailbox_public_ip` | (empty) | Optional public-IP override; empty = autodetect |
| `mailbox_srs_enabled` | `0` | SRS envelope rewriting for forwarded mail; the Server tab asks for it only once something forwards off this site (a mailbox or catch-all forwarding to an address that is not a mailbox here, or a filter with Forward to) |
| `mailbox_srs_secret` | (empty) | Signs the rewritten addresses. While it is empty, or cannot be opened, SRS is off whatever the switch says (`SRSRewriter::ready()`) |
| `mailbox_forwarding_max_destinations` | `10` | Max destinations per alias |
| `mailbox_forwarding_rate_limit_per_alias` | `50` | Forwards of one alias per window; `0` is no limit |
| `mailbox_forwarding_rate_limit_per_domain` | `200` | Forwards of one domain per window, its catch-all's included; `0` is no limit |
| `mailbox_forwarding_rate_limit_window` | `3600` | Rate limit window (seconds) |
| `mailbox_log_retention_days` | `30` | Days the inbound delivery log is kept. `0` keeps it indefinitely. |
| `mailbox_trash_retention_days` | `30` | Days mail stays in Trash before it is permanently deleted. `0` keeps it indefinitely. See [Trash and retention](#trash-and-retention). |
| `mailbox_unmatched_retention_days` | `90` | Days stored mail for an address no mailbox claims is kept. `0` keeps it indefinitely. See [Trash and retention](#trash-and-retention). |
| `mailbox_forwarding_smtp_host` | (empty) | Dedicated SMTP relay for forwarding. **When set, it forces the SMTP relay path** (overriding provider relay); falls back to base `smtp_*` for any field left blank. See [Forwarding relay](#forwarding-relay). |
| `mailbox_forwarding_smtp_port` | (empty) | Falls back to `smtp_port` |
| `mailbox_forwarding_smtp_username` | (empty) | Falls back to `smtp_username` |
| `mailbox_forwarding_smtp_password` | (empty) | Falls back to `smtp_password` |
| `mailbox_spam_filtering_enabled` | `1` | Move suspected spam to the Spam view. The one spam question; on by default. See [Spam filtering](#spam-filtering). |
| `mailbox_spam_learning_enabled` | `1` | Learn from what users mark as spam and reply to: teaches the deployment's spam corpus. Clamped off whenever filing is off. See [Teaching](#teaching). |
| `mailbox_sender_fingerprint_key` | (minted) | Managed. Key for sender fingerprints; minted on first use, never replaced. |
| `mailbox_spam_token_key` | (minted) | Managed. Key for corpus token hashes; minted on first use, never replaced. |

## Plugin Structure

```
/plugins/mailbox/
├── plugin.json
├── data/          — Domain, Alias, Log models (auto-create tables)
├── includes/      — InboundEmailRouter (processing), InboundEmailHealth,
│                    InboundEmailSetupCheck (guided-setup verification engine),
│                    MailboxSpamPolicy (derived spam posture), SRSRewriter
├── utils/         — Postfix pipe script (inbound_email_handler.php),
│                    spam_policy.php (spam posture readout for shell sessions),
│                    managed_domain_prepare.php (make a domain mail-ready and
│                    print its DNS plan, for a management node over SSH)
├── provisioning/  — Host setup: install_email.sh, provision_spam_scanner.sh,
│                    render_pgsql_map.php
├── admin/         — Admin pages (setup, aliases, alias edit, domains, logs)
├── logic/         — Logic files for admin pages
├── tasks/         — Scheduled tasks (relay reconcile, IMAP poll, imports, filters)
└── migrations/    — Settings and menu entry
```

**Tables:** `ied_inbound_email_domains`, `iea_inbound_email_aliases`, `iel_inbound_email_logs`

**How forwarded emails appear to recipients:**
- **From:** `"Original Sender via Site Name" <info@your-verified-domain.com>` — uses the site's verified sending address for deliverability
- **Reply-To:** `original-sender@their-domain.com` — hitting Reply goes to the right person
- **Subject:** Preserved from the original email

This approach is required because SMTP services (Mailgun, SendGrid, etc.) require the From address to be on a verified domain. Sending with an arbitrary external From would be silently dropped.

## Email handlers and personal addresses

A plugin can receive email addressed to one of its features. Three small pieces
make that possible; none knows anything about the plugin that uses it.

### Handler aliases

A handler alias is an ordinary **store-mode** alias that also names a plugin
handler (`iea_handler`). The router stores each message exactly as it stores any
mail, then hands the stored row to the plugin, so spam checks, duplicate
detection, attachment Files, raw retention, the message timeline, sealing rules
and retention all apply unchanged. If the handler fails, the mail is still
readable in the mailbox.

A plugin lists its handler in `plugin.json` under `contracts`, in a contract the mailbox owns:

```json
"contracts": {
    "mailbox.inbound_handler": [ { "key": "boards", "class": "BoardsInboundHandler", "label": "Boards" } ]
}
```

and the class implements `InboundAddressHandler`:

```php
interface InboundAddressHandler {
    /** Return true when the message was handled; false for "not mine". */
    public function handle(InboundEmailMessage $msg, ?string $tag): bool;
}
```

`InboundHandlerRegistry` reads the declarations from active plugins.

- **One alias per handler per domain.** The local part is the handler key
  (`boards@clubA.org`, `boards@clubB.org`). `ensureAlias($key, $domain)` creates
  it or re-enables it, and is idempotent. It never moves or deletes an alias, so
  an address already given out keeps working. It refuses, and returns the
  reason, when the local part belongs to another mailbox, when the domain seals
  its content, or when the domain's mail arrives through a relay older than
  `RelayVersion::ACCEPTS_SUBADDRESSES`.
- `eligibleDomains()` lists the domains where a new alias would not seal content
  (lowest id first); `defaultDomain()` is the first of them; `aliasFor($key,
  $domain)` returns the alias on a domain or `null`.
- **A handler alias takes no member grants.** Everything sent to it is stored in
  its mailbox, which for a feature like Boards holds content from invite-only
  boards. The grant layer refuses a grant on one; superadmins read it through the
  all-mail view. The alias editor says so.
- **It stores only.** `prepare()` refuses a forwarding mode on a handler alias.

### Sub-addresses

A handler alias accepts `base+tag@domain`: the mail is stored under `base`, and
`tag` is handed to the handler. An alias without a handler is never
sub-addressed. The rule is one function, `InboundEmailAlias::resolveRecipient()`,
which `InboundEmailRouter::lookupAlias()` and `InboundEmailAlias::GetByAddress()`
both call, so the pipe, webhook, relay-pull and deferred-ingest paths agree.

The same rule is applied at the two places that refuse mail before the router
sees it:

- **This site's mail server:** `recipient_access_query()` accepts `%u` when the
  part before `+` names an enabled alias with `iea_handler` set. Postfix's
  `recipient_delimiter` is not used: on a domain that refuses unknown addresses
  the full address `boards+tag` is answered 550 first, which Postfix treats as
  final, and the delimiter would make every mailbox accept `+tags`.
  `install_email.sh` grants the map role the `iea_handler` column once
  `update_database` has created it.
- **The relay:** the exported routing map marks a handler alias's recipient entry
  `accepts_tag`, and the relay's `resolve()` falls back to the base for a
  `base+tag` address only when that entry carries it. The relay also writes an
  accept line for the base's `+tag` addresses into its recipient access map. The relay's Postfix has `recipient_delimiter` empty (Ubuntu ships it as `+`, which would make the
  access map accept `plain+anything@` from `plain@`'s entry), so only that accept line takes a `+tag`. A
  relay older than `RelayVersion::ACCEPTS_SUBADDRESSES` ignores the marker, so
  `ensureAlias()` refuses a relay-fronted domain until the relay reports that
  version.

### The hand-over

After a handler alias stores a message, the router (`handOver()`):

1. Withholds it from an alias that seals its content (the mail stays stored).
2. Withholds it when the spam decision filed it as junk for a hard reason: failed
   authentication (`auth`) or the scanner's high-score rule (`scanner`). Junk from
   the learned guesses (`sender_history`, `bayes`) is still handed over: nobody
   trains a handler alias's mailbox, so a wrong guess would silently drop a
   genuine message.
3. Calls the handler with the stored row and the tag (null for the bare address).

A duplicate (the Message-ID dedup returns before a second store) is never handed
over twice. Every outcome is written to the routing log as a `handler` line:
`<key>: handled`, `<key>: not mine`, `<key>: handler not available`,
`<key>: withheld (...)`, or `<key>: error` with the exception message. A thrown
exception is caught, the stored message stays, and there is no retry; a handler
that needs one keeps its own queue.

IMAP-polled accounts, archive imports, Joinery Direct and relay user and client
deliveries never reach a handler alias; they mirror or carry someone else's
mailbox.

**Health.** An alias takes its level from its domain, so a handler alias on a
domain raised to Private keeps storing but stops handing over. The
`handler_alias_levels` check names each such address; a plugin's own panel reads
`seals_content()` and says its email is off.

### Personal addresses

`InboundPersonalAddress` (`ipa_inbound_personal_addresses`) is a secret,
unguessable address that stands for "this person, about this thing", for example
`boards+r7k2…@example.org` for "Alice, about board 7". It is a sub-address of the
plugin's handler alias, so the token arrives as the handler's `$tag`.

| Method | Does |
|---|---|
| `addressFor($handler, $user_id, $ref_type, $ref_id, ?$domain_id)` | Returns `handler+token@domain`, creating the row on first use. The domain is the one given or the registry's default; `null` when the handler has no alias on it. The token is 26 characters of random base32 and is not tied to a domain. |
| `resolve($handler, $tag)` | The live row for that token and handler, or `null` (unknown, malformed, revoked, or another handler's). |
| `revoke(...)` / `revokeAllFor($handler, $ref_type, $ref_id)` | Soft-deletes one address, or every address for a thing. Resetting an address is revoke then `addressFor`. |

The same person and thing always reuse one live address (a partial unique index
over live rows). Revoked rows are purged after `mailbox_personal_address_retention_days`
(default 90, `0` keeps them) by the core `RetentionSweep`. Deleting a person
removes their addresses.

**The standard check a handler makes**

1. `resolve()` the tag.
2. `InboundPersonalAddress::senderIs($msg, $user)`: the address in `iem_sender`
   is the member's account email or verified recovery email (any case), **and**
   the message is attested (below).
3. `InboundPersonalAddress::userIsActive($user)` (a soft delete leaves the
   address rows), then the handler's own permission: may this person still act on
   this thing? That check runs at the moment of use, so an address held by
   someone who has since lost access is harmless and addresses are not revoked on
   access loss.

Mail that fails any step is left stored and not acted on; the handler decides
whether to tell the member. A token alone would let anyone holding a copied or
forwarded address act as the member, and the `From` header alone is forgeable;
together a forger needs both the secret address and a message that passes
authentication for the member's own address.

`InboundEmailMessage::senderAttested()` is the one attestation rule, built on the
verdicts recorded at ingest: DMARC `pass`; or, for providers that report no DMARC
verdict, DKIM `pass` signed by the From domain, or SPF `pass` for a Return-Path in
the From domain. Where the verdict came from our own milter or the relay, the
signing domain is read from that server's Authentication-Results line, so a forged
`DKIM-Signature` header naming the From domain beside a valid signature for
another domain proves nothing. Where a provider gave only a verdict, the
`DKIM-Signature` and `Return-Path` headers stand in. A sealed row, a message with
no readable From, or one that is merely unverified is not attested.

### Buttons on a message in the reader

Plugins add a button to a message's menu in the reader by declaring it in
`plugin.json`:

```json
"contracts": {
    "mailbox.message_action": [
        { "key": "boards_make_card", "label": "Make a card", "icon": "tasks", "url": "/profile/boards/from_message" }
    ]
}
```

`MailboxMessageActions::declared()` reads them once per page into the reader's
mount data (`messageActions`), and `mailbox_reader.js` renders each after the
built-in items, opening `{url}?message_id=N` in a new tab. The url is a
same-site path.

- **Standard-level mailboxes only.** The reader hides the buttons on a message
  with no mailbox, on a sealed row, and on a mailbox whose level is not Standard.
  Putting decrypted text into a plugin's tables would break the promise of the
  level, and a sealed attachment is a blob a plugin's own File could never open.
- **The target page opens the message with
  `MailboxMessageActions::openForAction($viewer, $message_id)`.** It applies
  `MailboxViewer::canReadMessage()` and refuses a deleted message, a message with no
  mailbox, and a mailbox that seals its content, returning a sentence for the person
  on refusal. An action never widens access to a message.
- **`MailboxViewer::canReadMessage($message)`** is the one rule for "may this viewer
  read this stored message": a grant on the message's mailbox reads it, and a
  message that belongs to no mailbox is readable only by an all-access viewer. The
  reader's export (`/profile/mailbox/original`) uses it too.
- **Opening a message from another feature.** `/profile/mailbox/mailbox?open=N` opens that message's conversation in the member reader, when the viewer holds a grant on its mailbox; for any other message it opens the mailbox as usual and says nothing about whether the message exists (`profile_mailbox_logic` hands the reader `openMessage`).
- **Attachments.** A plugin adopts a stored attachment without copying bytes:
  `File::createFromExistingBlob()` shares the refcounted blob and returns a new File
  the plugin gates itself.

## Forwarding relay

**The site forwards; no machine of ours sends on port 25.** On a colocated
install the pipe hands the message to `InboundEmailRouter`; behind a relay the
relay spools it sealed to the transport key and the pull
(`RelaySpoolConsumer`, every scheduled-task pass) opens it and hands it to the
same router, so a relay-fronted forward leaves minutes after arrival rather
than seconds. Either way the copy goes out through the site's email service and
counts against its sending allowance. An entry the pull routed is marked on its
log lines (`iel_relay_spool_id`), so a re-pull after a lost ack forwards
nothing twice.

**A destination that is a mailbox on this site is delivered here.** When a
mailbox's destination, or a domain's catch-all address, is a live mailbox on
this site (`InboundEmailAlias::is_here()`: its domain is one this site
receives for, never a connected Gmail or Outlook mailbox, and an enabled
mailbox answers it), the message is routed again for that address, as if it
had been sent to it (`InboundEmailRouter::deliverHere()`). It is never asked to
confirm, never rewritten and never relayed, and that mailbox's own mode,
level, filters, spam rules and contacts judge it, so a message judged spam
lands in its Spam view. It comes before the forward-side gates and does not
count toward the forwarding rate limits: the forwarding mailbox's log line is
`stored`, "delivered here to ...". The addresses a message is passing through
are kept while it is delivered, so a mailbox never delivers to itself, a loop
(a to b to a) ends in the last mailbox on it, which keeps the message, and a chain (a
to b to c) arrives. Each mailbox that took it is marked, so a retry delivers
only to the rest. Only the remaining outside destinations take the forward
path below. An address on one of this site's domains that no mailbox answers
(a typo, say) is forwarded as any outside address is. A filter's Forward to is
the exception: it relays even to a mailbox here.

**A destination must confirm.** Nothing is forwarded to an address until the
person at it agrees, unless it is a mailbox on this site, which is never asked
(`ForwardConfirmation::may_receive()`). A new destination — a mailbox's, the catch-all address, or
a filter's "Forward to" — receives one message naming the address whose mail
would be forwarded, with a link to `/mailbox/forward-confirm` (a name page, so no area word moves it), a page that confirms
only when its button is pressed (a mail scanner following the link confirms
nothing). The mailbox and domain editors send it on save, list each
destination's state under the form, and offer Resend (at most once an hour); a
destination that reaches a forward path some other way is asked by the first
message. Until it confirms, forwards skip it and log `unconfirmed`; while none of a
mailbox's destinations has confirmed, the mailbox keeps the mail (see
[Mail that cannot be forwarded is kept](#mail-that-cannot-be-forwarded-is-kept)). One
confirmation covers every way one mailbox's mail reaches that address
(`InboundForwardDestination`, keyed by domain, mailbox — none for the
catch-all — and address; `ForwardConfirmation`).

**Never off the site where the server cannot read the mail.** At Fortress, or
on a domain with Seal at the relay, a forward would hand the receiving provider
a readable copy, which is what those levels exist to prevent
(`InboundEmailAlias::forwarding_offered()`, `InboundEmailDomain::forwarding_offered()`).
Such a mailbox offers Store, or **Forward to a mailbox on this site**: one
destination, a live mailbox here that keeps mail at least as safe — its level
is the same or higher, and where the first mailbox's domain seals at the relay,
so does its own (`InboundEmailAlias::handoff_target()`,
`keeps_mail_as_safe_as()`). Its mail is then that mailbox's mail, sealed as
mail sent to it is: the relay map gives the address that mailbox's seal target
(`RelayMapExporter::recipientSealTarget()`, following `handoff_end()` along a
chain; a loop hands off to nothing, and each mailbox on it keeps its own mail),
the pull files an entry sealed to it there, unopened, with the address it came
to as its recipient (`RelaySpoolConsumer::ingestOne()`; an entry the relay
sealed to the address's own owner before the handoff was set stays in its own
mailbox), a Joinery Direct preflight answers as that mailbox
(`MailboxDirectConsumer::resolveAddress()`), and mail the server opens on
arrival is delivered there (`deliverHere()`). Nobody is asked to confirm and
nothing is relayed. A message sent to both addresses and pulled sealed is filed
twice in that mailbox, once per address it came to; opened on arrival, once.
Mail the relay sealed under a handoff that has since been taken off, where the
two mailboxes have different owners, is kept but cannot be opened, as any
entry sealed to a key no holder of its mailbox has. The editor refuses any other forward on such a
mailbox and says why; one saved with another forwarding mode before the level
was raised stores its mail instead, and the log line says so. A catch-all
address on such a domain is never forwarded to: unmatched mail is stored.

Forwarding relays the message through the **selected outbound provider**
(`email_service`, the same provider ordinary outbound mail uses) when that
provider can relay raw MIME with a chosen envelope sender — reusing the one
credential the operator already maintains. There is no separate forwarding
SMTP password to configure or let go stale.

The router resolves one of two paths once, in `resolveRelayProvider()`:

1. **Provider relay** — the active provider implements the optional
   `RawMessageRelay` capability **and** no `mailbox_forwarding_smtp_host`
   override is set. The original message bytes are relayed faithfully through
   the provider's API (Mailgun `messages.mime`, SES `sendEmail` with
   `Content.Raw`) or native SMTP, reusing the provider credential. Providers
   that implement it: **Mailgun, SMTP, SES**.
2. **SMTP fallback** — every other provider (Postmark, SendGrid, Brevo,
   Mailjet, Resend), or whenever `mailbox_forwarding_smtp_host` is set.
   Relays over raw SMTP using the forwarding-specific
   `mailbox_forwarding_smtp_*` settings, falling back to base `smtp_*`.
   This is also the path for operators who deliberately point forwarding at a
   dedicated relay.

When the provider relay is the primary path, any destination it fails is
**retried over the SMTP relay** — the same primary→fallback the outbound
`EmailSender` uses. Only the failed destinations are retried, so a partial
provider success never double-sends. The retry is skipped when it could not
help: when no base `smtp_host` is configured, or when the active provider *is*
the SMTP relay (same transport). A message that fails on both paths is logged
`STATUS_ERROR` where the mailbox has its copy, and is kept where it has none (next
section).

All forward paths — alias forward, `forward_and_store`, and the domain
catch-all forward — go through this resolver, so the catch-all forward
preserves attachments and MIME structure exactly like the alias forward.

### Mail that cannot be forwarded is kept

The sender of an accepted message is told it arrived, so what is not judged spam is
always somewhere. A
`forward_and_store` mailbox has its copy before anything is sent on. A mailbox that
only forwards, and a domain's catch-all, store the message themselves when the
forward cannot go out:

| Why | Words in the log |
|---|---|
| the address's or the domain's forwards per window are used up | `the limit of forwards for ... was reached` |
| no `From` header | `it has no From header` |
| it is an automatic forward, or a loop between mailboxes here | `Forward loop guard: ...` |
| none of the destinations has confirmed, and no mailbox here has it | `not confirmed yet: ...` |
| the mail service refused it for a destination | `the mail service refused it for ...`, and who got it |

`InboundEmailRouter::forwardBlocked()` answers the first three for both paths. The
message is stored as any other: by the mailbox's protection level, filters and volume
cap, under the address it was sent to. A catch-all's goes to the domain's mail for
addresses nobody created. Its log line is `kept`, with the reason and the message it
stored, and the message's own history says so. One copy is kept however many
destinations were refused. A destination that has not confirmed is not waiting for
the message, so nothing is kept for it alone while another destination gets it, outside
or in a mailbox here. Where some destinations got a message and others were refused it,
a `forwarded` line names the first, and the limits count it. Mail judged spam is not
kept by an address that only forwards: it is logged `spam_held` before any forward.

When the message can be neither sent nor stored (a full disk, a protected mailbox
with nobody to seal to), the answer is 75 and the sender, or the relay's next pull,
tries again. When one of several destinations already has it, a retry would send it
to them twice, so the answer is 0 and an `error` line says who is without it.

**Who is told.** The `TellKeptForwards` task (every run) raises `mailbox.forward_kept`
for each address with `kept` lines nobody was told of (`iel_told_time`), at most once
in 24 hours for one address (`KeptForwards`): to the people who have the mailbox, or
to the superadmins where nobody has it and for a catch-all. That notice is mailed as
well, and its mail can come to an address that cannot be forwarded: it is stored there
with a `stored` line, which nobody is told of (`KeptForwards::isNotice()`, by the
`X-Joinery-Signal` header of notification mail). The address's settings
page shows what was kept in the last 30 days, and the Accounts tab offers **Read** on a
forward-only mailbox that holds mail. A domain goes to Fortress only when such a mailbox
has its one owner, as every mailbox with mail must.

### Forwarding off a protected domain

A domain at Private promises its mail cannot be read without the
owner's key. A forwarding filter breaks that promise by design: the copy leaves
over SMTP in clear text, permanently out of the vault's reach. That is allowed,
but only as an informed choice.

Saving a filter with a forwarding address on a protected domain requires ticking
an acknowledgment that names the destination. The acknowledgment is stored with
the address it was given for (`ief_forward_ack_time`, `ief_forward_ack_destination`,
`ief_forward_ack_usr_user_id`), so repointing the filter somewhere else needs
fresh consent rather than inheriting the old one.

**Raising the domain's security level revokes every acknowledgment on it.**
Agreeing to send a Standard domain's mail out in clear text is not agreement for
what Private promises. Affected filters keep matching, labelling, starring and
filing — only the forward stops, and the address stays in the box so
re-acknowledging is one tick. Each suppressed forward is logged, naming the
filter and the address.

A filter with no forwarding address needs no acknowledgment, and forwarding off
a Standard domain is unaffected.

### The forward loop guard

No forward path relays a message that is itself an automatic forward. Every
forward the router builds carries `X-Forwarded-By: Joinery Inbound Email` and
`Auto-Submitted: auto-forwarded` (an original that already declares itself
auto-submitted keeps its own declaration), and before relaying — alias forward,
`forward_and_store`, catch-all forward, and the filter "Forward to" action —
`InboundEmailRouter::forwardLoopRefusal()` reads the arrival headers for
three signals: our own marker, a foreign `Auto-Submitted: auto-forwarded`, or
`FORWARD_MAX_HOPS` (30) `Received` headers. Any one refuses. Other
`Auto-Submitted` values (`auto-replied`, `auto-generated`) do not: a bounce or
a vacation reply still reaches the owner.

A refused message is never bounced, because a bounce to a forwarder is the same
loop by another route. It is in the mailbox: a `forward_and_store` mailbox has its
copy and logs the refusal `rejected`, and a mailbox that only forwards keeps it, as does
the catch-all (next section). The filter action reads the message as it arrived, which ingest hands
it; without that it reads the raw the row keeps, or its retained header block
(`iem_raw_headers`), so a lean record is guarded too.

The **SRS bounce notification** (`handleSRSBounce`) is not a relay — it is a
freshly generated delivery-failure message, sent through the normal provider
send path (`EmailSender`), which also reuses the provider credential. It is sent
only for a real delivery report (`multipart/report` with
`report-type=delivery-status`) and says the same words every time: nothing of
the incoming mail is in it, since anybody can write to an SRS address they have
seen. Anything else sent to such an address is discarded and logged.

**SRS, per path.** On the **SMTP fallback** path the SRS-rewritten envelope
sender is honored as `MAIL FROM` (we are the MTA and own the return-path), so
SPF aligns at the destination and bounces route back through us for SRS
decoding. On the **provider relay** path, providers that own bounce handling
(Mailgun, SES) align their own SPF/DKIM with their sending domain and manage
bounces, so the SRS envelope is best-effort there and SRS bounce-decoding does
not apply — the From-header rewrite to the verified address is what carries
deliverability either way.

The **Sending route** check verifies the *resolved* path forwarded mail takes:
when provider relay is active it confirms the provider's own credential is
configured (so a healthy API key reads PASS even with empty `smtp_*`); on the
SMTP fallback path it connects to the SMTP host and closes. Only forwarded mail
takes this route (a mailbox that forwards, a catch-all forward, a filter's
Forward to action), so while nothing forwards the row is INFO and nothing is
probed. A mailbox or catch-all that forwards only to mailboxes on this site
does not count (`InboundEmailHealth::forwardingCounts()`), and neither does it
for the SRS row. It has nothing to do with the ingest relay described under
[The receive-mode choice](#the-receive-mode-choice-relay-or-direct).

## Knowing a mailbox is unfinished

The Setup tab tells you whether a mailbox is configured correctly, but only if
you go and ask it. The Accounts listing badges the ones worth asking about, so a
half-finished mailbox does not sit broken until somebody happens to open the
page that would have said so.

The reader answers the same question where an operator is already reading, and
it answers it exactly: opening a mailbox asks `mailbox/setup_status`, which runs
the Setup tab's own checks for that mailbox and returns its verdict. Anything the
tab paints amber or red banners the reader in place of the first conversation,
naming the offending check and linking to the tab. A mailbox that is all green
shows nothing at all — silence is the normal state, so the banner means something
when it appears.

Both surfaces run the same grouping code (`mailbox_setup_scope.php`), so the
banner and the tab cannot disagree: `mailbox_setup_scoped_rows()` builds the
Receiving/Forwarding groups and `mailbox_setup_verdict()` grades them. A check
that could not run (unknown), one that is legitimately undecidable yet (info),
and a capability nobody turned on (optional) are all silent — a verdict that
flaps with a DNS hiccup gets ignored.

The checks cost DNS lookups and host probes, so the verdict is remembered per
operator rather than re-resolved on every mailbox click. Freshness comes from
writing it wherever the checks have genuinely just run: **rendering the Setup tab
stamps the verdict for the mailbox it just checked**, so fixing a record there and
going back to the mailbox clears the banner immediately — no waiting out a cache.
The five-minute expiry is only the backstop for a mailbox nobody has looked at,
the reader's Refresh control forces a re-run, and a reader left open in another
tab re-asks when it regains focus. An `unknown` result never overwrites a real
answer: one failed lookup should not make the banner flap.

It is admin-only (permission 5+) and scoped to mailboxes the caller can already
see: members reading their own mail never receive a verdict, and the member mount
has no Setup page to link to.

A badge is a **navigation hint, not a verdict**. It says go and look; the Setup
tab re-runs everything live and is the only thing that claims a domain is
correct or broken. That is why the copy reads *needs attention* rather than
*broken*, and why nothing else in the platform reads these signals — they never
gate sending, provisioning or cutover.

Three signals feed it, tiered by cost, assembled in
`plugins/mailbox/includes/mailbox_setup_hints.php`:

| Tier | Signal | Cost |
|---|---|---|
| Free | domain that asked for the sending lock and never finished the protect ceremony; protected domain with no sealed signing key; domain switched off | Already on the loaded row |
| One query | No mail has ever arrived at this address (badged *no mail yet*, since the Setup tab can be all green while nothing has been sent yet) | Two lookups bounded by the mailboxes on screen |
| Persisted | A required DNS record was missing when last checked | A column read |

The arrival lookup asks both `iel_inbound_email_logs` and
`iem_inbound_email_messages`, because the colocated path writes a transaction row
per message while the relay path stores the message and writes none — asking
only the log would report a relay deployment's whole estate as having never
received anything. It filters `iem_direction = 'inbound'`, since `iem_recipient`
is a plain routing address only on an inbound row; on a composed row it is sealed
content. Both tables carry a `LOWER()` expression index for these queries:
stored addresses are genuinely mixed-case, so a plain index on the raw column
would not be used.

The addresses asked about come from `mailbox_setup_hint_addresses($domain,
$aliases)`: a domain's enabled aliases, lowercased, none for an IMAP-source
domain. The lookup is `mailbox_arrivals_ever($addresses)`, which returns the
addresses that have ever received mail, or null when the lookup fails; the badge
reads null as every address having received mail, so a brand-new install is not
badged all over. The agent's `mailbox_status` word counts the same addresses
with the same two functions, plus `mailbox_arrivals_recent($addresses)`: messages
in the last seven days and when the newest arrived, each counted once (every
stored inbound message, plus every log row that stored none, whatever its
status). The word asks that per domain, once per ask, never on a page view.

The persisted tier comes from the **Check inbound domain DNS setup** scheduled
task (`CheckDomainSetup`, daily), which runs the DNS-only check entry point
against each enabled non-IMAP domain and stores `ied_setup_status` plus
`ied_setup_checked_time`. Two rules keep it worth reading:

- **Only a required failure flags a domain.** A missing DMARC record is graded
  *recommended* — real advice, but a domain receiving mail perfectly well should
  not wear a badge saying otherwise.
- **A check that could not run is not a failure.** An unanswered resolver would
  otherwise make every badge flap with the first DNS hiccup, and flapping badges
  get ignored. When nothing could be evaluated at all the previous verdict is
  left alone rather than overwritten with an absence of information.

A stored verdict older than seven days is not displayed: pointing at a domain
that was fixed last week wastes exactly the attention the badge is buying.

See `specs/mailbox_setup_verdicts.md`.

## Testing

Test without Postfix by piping raw email to the handler:

```bash
echo "From: alice@gmail.com
To: info@example.com
Subject: Test

Hello" | php plugins/mailbox/utils/inbound_email_handler.php info@example.com
echo $?   # 0 = success, 67 = unknown alias, 75 = temp failure
```

## Troubleshooting

**Email not arriving:** Check inbound email logs (Mailbox > Logs tab), verify alias and domain are enabled, check SMTP settings, check `error.log`.

**Email not reaching Postfix:** Verify MX records (`dig MX domain`), port 25 open, Postfix running. Confirm `virtual_mailbox_domains` is wired to the pgsql map (`postconf -h virtual_mailbox_domains` should show `pgsql:/etc/postfix/joinery-domains.cf`); the Domains page Server Status panel reports this. If a pgsql lookup fails because the database is down, Postfix returns a temporary error and the sender retries — mail is deferred, not lost.

**"User unknown in local recipient table":** The domain is in Postfix's `mydestination` setting, which takes priority over `virtual_mailbox_domains`. The admin domain edit page detects this conflict and shows a red "Conflict" badge. Run `install_email.sh` to fix — it sets `mydestination = localhost, localhost.localdomain`.

**Landing in spam:** Enable SRS, verify rspamd running and a DKIM key generated and its DNS record published, check SPF includes server IP, verify rDNS/PTR record, check IP at mxtoolbox.com.

## Delivery Modes

Each alias has a **delivery mode** (`iea_delivery_mode`):

- **`forward`** (default) — relay to one or more destination addresses; no copy is kept locally, except of a message that cannot be forwarded (see [Mail that cannot be forwarded is kept](#mail-that-cannot-be-forwarded-is-kept)). Each destination receives forwards only once the person at it confirms, or at once when it is a mailbox on this site, which is delivered here (see **Forwarding relay**), and a mailbox at Fortress or under Seal at the relay forwards only to one mailbox here that keeps its mail as safe (see **Never off the site where the server cannot read the mail**).
- **`store`** — persist the message to `iem_inbound_email_messages` for inspection in the admin Mailbox tab. Nothing is relayed. Destinations are not required.
- **`forward_and_store`** — relay AND keep a faithful copy of the original message.

Each domain also has a **catch-all mode** (`ied_catch_all_mode`):

- **`forward`** — send unmatched recipients to `ied_catch_all_address`, once the person at it confirms, or at once when it is a mailbox on this site, which is delivered here. With no catch-all address, `ied_reject_unmatched` decides: on, they are refused during the SMTP conversation (see **Unknown recipients are refused during the SMTP conversation**); off, they are accepted and dropped.
- **`store`** — persist every unmatched recipient on the domain to the local mailbox. This is the equivalent of a Mailgun wildcard `forward()` route. `ied_reject_unmatched` is ignored when catch-all mode is `store`.

A domain is created with catch-all mode `store` by every path that creates one: the Domains page's form, the setup wizard, the Setup tab's add-domain fix and `mailbox_provision_domain()`.

**What an unclaimed address gets is one answer.** `InboundEmailDomain::unmatched_policy()` returns it as a word, and the router routes by it, the `mailbox_status` agent word reports it and the Setup tab's own-mail row reads it:

| Word | When |
|---|---|
| `store` | catch-all mode is `store`; or a catch-all address is set on a domain that may not forward (`forwarding_offered()` is false) |
| `forward` | a catch-all address is set and has confirmed, or is a mailbox on this site |
| `forward_unconfirmed` | a catch-all address is set, is not a mailbox on this site and has not confirmed: the mail is kept on the site until it does, and not forwarded |
| `refuse` | no catch-all address, `ied_reject_unmatched` on |
| `drop` | no catch-all address, `ied_reject_unmatched` off |

The method only reads. An address that was never asked to confirm is asked when mail arrives for it (`ForwardConfirmation::partition()`), not when the word is read.

**The server's own mail.** Mail a scheduled job or a system notice sends to `root` is addressed to `root@` Postfix's `myorigin`, which on a site whose mail hostname is its mail domain is the site's own domain. The Setup tab's **This server's own mail** row (`domain.own_mail`, recommended, on that one domain, where the site has its own mail server) says whether that mail has anywhere to go. It passes when a `root` mailbox keeps the mail or forwards to an address that has confirmed or is a mailbox on this site, or, with no `root` mailbox, when `unmatched_policy()` is `store` or `forward`. Otherwise it warns, saying whether the mail is refused, thrown away, or kept here unforwarded, with the page that fixes it.

## Local Mailbox

Locally-stored inbound messages are read in the **Mailbox Reader** at
`/profile/mailbox/mailbox` (see [Mailbox Reader](#mailbox-reader)), a
Gmail-style reader. The admin section (`Emails > Email setup`) is
configuration only: its **Accounts** tab is the landing tab, with a **Read
mail** link at the top and a **Read** button on each mailbox that keeps its
mail, which opens the reader on that mailbox (`?mailbox=N`; `?mailbox=unmatched:D` opens
the mail of domain D for addresses nobody created). The
conversation list updates in place after mutations
(`specs/implemented/mailbox_reader_list_persistence.md`): an action that takes rows out of
the current view (delete, restore, spam, archive-from-Inbox) removes exactly
those rows, and anything else (read/unread, star, folder moves) re-reads the
same view without blanking it first — scroll position and still-applicable
checkbox selections survive, and only mailbox/view switches and searches
rebuild the list from scratch. Each message
shows the parsed plain-text body, a sandboxed iframe rendering of the HTML body
(no scripts, no top-nav), and a per-attachment download. Each attachment is a
private `File`, streamed through a single gated endpoint for every transport (see
**Attachment & message storage** below). The reader's Download .eml serves the
stored original where there is one, and otherwise rebuilds the whole message from
those parts (see **The message kebab**).

Stored bodies are fully attacker-controlled — admins should never paste a
captured token into a non-admin page or feed an untrusted body to an AI
agent without the platform's untrusted-input markers (see
`specs/implemented/joinery_ai_untrusted_input_markers.md`).

**Settings:**
- `mailbox_max_per_window` (default `0`, which disables the cap) — max non-deleted stored messages per domain inside the forwarding rate-limit window. A store above the cap is deferred, not dropped: the delivery is temp-failed (Postfix retry / webhook 503) so the sender redelivers once the window rolls, and it is logged once as `store_capped`.
- `mailbox_relay_orphan_grace_days` (default `30`) — how long the relay pull *holds* recoverable-but-not-yet-storable mail on the relay before aging it out. A blob whose domain is disabled/unconfigured, or whose relay-sealed mail has no resolvable owner yet, is held (not deleted) so re-enabling the domain or restoring the grant lets the next pull store it; past the grace window it is dropped with a line in the mail log. Mail that waits for something of this site's own (the volume cap, a full disk, a mailbox with no key) is held without an end. What waits, and why, surfaces on the relay health as "No mail held on relay".

A `store`-only deployment does not need the outbound forwarding relay
provisioner — the `outbound_forwarding_relay` check may legitimately
report "Needs setup" without actually preventing inbound mail from being
captured.

**Test workflow:**

1. Add an inbound domain (e.g. `inbox.dev.getjoinery.com`) with catch-all mode **store**.
2. Publish its MX record pointing at this host and an SPF record; let the Setup tab confirm them green.
3. The test sends application mail to `whoever@inbox.dev.getjoinery.com`.
4. The test queries the store:
   ```sql
   SELECT * FROM iem_inbound_email_messages
   WHERE iem_recipient LIKE '%whoever%'
   ORDER BY iem_received_time DESC LIMIT 1;
   ```
5. Tests extract links / verify content from `iem_body_plain` / `iem_body_html`.
6. The retention task handles cleanup — no manual DELETE needed.

Dedup is enforced at the DB layer by a UNIQUE constraint on
`(iem_message_id_header, iem_recipient, iem_direction)`. A retry with the
same Message-ID header succeeds silently (no duplicate row). Direction is
part of the key because mail between two hosted mailboxes legitimately
produces two rows for the same Message-ID and address — the sender's
outbound (Sent) copy and the recipient's inbound copy. Messages with no
Message-ID header are always inserted (NULLs are distinct in Postgres
unique constraints).

The recipient half of that key is meaningful only where `iem_recipient` holds
the plain routing address — inbound rows. On a sealed mailbox a composed row's
recipient is ciphertext (see [Sealed Vault](../../../docs/sealed_vault.md)),
so the constraint cannot recognize a provider-filed copy of a locally-composed
send. Every IMAP store path therefore dedups by Message-ID alone against the
alias's outbound/draft rows before storing (`ImapIngestor::storeMessage`): on
a hit the composer's copy adopts the IMAP locator and the folder membership,
and no new row is stored. That includes a **self-addressed** send: its
appearance outside the Sent-role folder is the delivered copy of a message the
composer's row already holds, so it reconciles there and the row is marked
`iem_self_delivered` (see *Mail addressed to yourself* below). Where a
Sent-folder sighting promotes an
already-stored inbound row to outbound on a sealed mailbox, the row's
plaintext recipient becomes a sealing debt (`iem_reseal_pending`), paid
in-window by the `mailbox_promoted_reseal` deferred-work consumer
(`PromotedRowRepair`), which also retires an outbound duplicate of a
composer's copy when one exists: the composer's copy adopts the locator, the
duplicate is stripped of its remote binding (so the trash push can never
relocate the provider's copy) and soft-deleted.

### Mail addressed to yourself

A message sent from a hosted mailbox to that same mailbox is **one row**, not a
Sent copy plus a delivered copy. `MailboxSender` writes the row at send time;
when the message completes the trip out through MX and back in through Postfix,
`InboundEmailRouter::storeMessage()` finds that row — by Message-ID scoped to
the mailbox, since the `(Message-ID, recipient, direction)` key differs in
direction by construction and is blind to a sealed row's ciphertext recipient —
stamps `iem_self_delivered` on it, adopts the delivery's DKIM/SPF/DMARC verdicts
where the row still holds placeholders, and stores nothing. Repeating the
delivery reconciles again rather than forking a row. `storeDirectMessage()`
applies the same rule, since Direct discovery can resolve a domain this
deployment hosts.

`iem_self_delivered` is what the Inbox reads: the view is otherwise "not
outbound", and the flag is the one exception, so the message lists once in the
Inbox and once in Sent, as it does in any mail client. Opening the conversation
shows one message.

A delivery stores its own row as usual when there is nothing to reconcile onto:
mail from outside, a self-send composed in another client, a self-send whose Sent
copy the member discarded (the delivery is then their only copy), and a matching
row that belongs to a different mailbox.

## Attachment & message storage

A stored push message is a **lean record**: the database holds the small, searchable
parts — headers, the decoded text bodies (`iem_body_plain` / `iem_body_html`), and the
attachment manifest — while every non-text MIME part (real attachments *and* inline
`cid:` images) is extracted at ingest into its own **private `File`**. The bytes live
in exactly one place — the `File` — so nothing is stored twice, and each attachment
inherits the `File` layer's bucket offload, small-VPS drain, and gated serving for free.
On the happy path **no raw RFC822 is retained** — except its **header block**,
kept in `iem_raw_headers` (capped at 64 KB, sealed like the body on
a sealing mailbox): the wire truth (Received chain, `Content-Type`/charset, DKIM
as sent) that no parsed column preserves, and what the reader's Show original
renders for a lean record (`specs/mailbox_show_original_coverage.md`). It is kept
as text, so it is UTF-8: every line that arrived as UTF-8 or ASCII is byte for byte,
and a line an old client wrote in raw Latin-1 is read as Windows-1252
(`MailHeaderText::block`). Every header value the parser hands on is made text the same
way, so the routing log's From, the Message-ID, the thread key and the address-list names
are UTF-8, and each is cut to its column width between characters.

**The manifest is the glue.** Each `ima_` row keeps the email-specific MIME metadata
(filename, content-type, size, MIME section, encoding, content-id, inline flag) and, for
file-backed rows, `ima_fil_file_id` pointing at its `File`. Dispatch everywhere keys on
**presence of `ima_fil_file_id`**, not the transport:

| Manifest row | Where the bytes live | Serve / forward |
|--------------|----------------------|-----------------|
| `ima_fil_file_id` set | a private `File` (push mail, lean record) | read the `File` |
| no `ima_fil_file_id`, driver `remote` | the IMAP source | fetch the part on demand (`ImapIngestor::fetchPart`) |
| no `ima_fil_file_id`, stored raw | inside the raw (legacy / fallback row) | `getRawMimePart($section)` |

#### Taking a message apart

`MimeParse::parseMessage()` goes through the message itself and gives back the mail
library's part tree. It has limits, far above any honest mail: 50 levels of parts
inside one another, 1,000 parts, and a ceiling on the describing lines and on the
bytes the parts hold together. A message over a limit throws
`MimeParseHazardException`. So does a multipart that holds text and no part, because
its border is missing or is not the one its header names: nothing is left out
silently. Nothing in the platform gives a whole message, or its header block, to the
library.

Such a message still arrives. `InboundEmailRouter` stores the text its plain
splitter finds, and one attachment, `original-message.eml` (`ima_mime_part` =
`original`): the message as it came, byte for byte, sealed like any other attachment.
A message with more than 250 attachments (`MAX_FILES`) is kept the same way. Of the
attachments of one message the first 50 (`TYPES_ASKED`) have their type worked out
from all their bytes; the files of the others are typed by their first bytes, or kept
as unknown bytes. The list shows the type the sender gave for every one.

Adopting bytes for an attachment that is already listed never uses that one
attachment: a copy that cannot be taken apart fills no row, and neither does a
last part that may be cut off (`MimeParse::isCutOff()`). The parts of a copy are
matched against every attachment of the message, the ones that have their file
included, so of two with one name and type neither is taken for the other.

The program Postfix starts for a message, and a relay pull on the command line, each
run with 512 MB of memory at most.

**A part is inline when the HTML body shows it.** `ima_is_inline` is true exactly
when the message's HTML references the part's Content-ID with a `cid:` URL
(`InlineParts`, read the way the reader resolves it: URL-decoded, angle brackets
trimmed, any case of `cid:`). Content-Disposition plays no part: inside
multipart/related a reader is told to ignore it (RFC 2387 § 4), Gmail puts a
Content-ID on ordinary attachments, and some senders label a picture the body shows
`attachment`. So a picture the body shows renders in place and leaves the attachment
list, and a part the body never shows, a Content-ID or not, is listed. Every ingest
path decides it this way (the file-backed split and the raw fallback in
`InboundEmailRouter`, the IMAP manifest in `ImapIngestor`), the browser parser does
the same for relay-sealed mail (`MailboxMime.inlineIds` / `isInline` in
`mailbox_mime.js`, mirrored in the phone apps' MIME parsers), and a Fortress message's
inline parts are decided from its opened body each time it is shown.
`ima_inline_by_body` marks a row decided this way. Older rows are decided once:
unsealed mail by the plugin migration `inl_001_inline_flag_by_body`, and sealed
(Private) mail by the `mailbox_inline_flag_backfill` deferred-work consumer
(`InlineFlagBackfill`), which opens each body inside its owner's unlock window.

**Inline images are body content and are always file-backed.** The reader's
cid: rewrite (`MailboxService::resolveInlineImages()`) serves only file-backed
rows, so the IMAP ingest fetches the bytes of each image part the body shows
(5 MB cap) beside the body fetches and adopts them at store time
(`AttachmentByteCustody::adoptBytes()`, sealed iff the message is). Inline
image rows that are still reference-backed are turned file-backed by the
`mailbox_inline_backfill` deferred-work consumer (`InlineImageBackfill`) — from
the IMAP source for `remote` rows, from the stored raw (in-window when sealed)
otherwise, retried at most daily per part (`ima_adopt_attempt_time`).

**Local bytes win.** A reference is what the platform has when it does not have
the bytes, so any path that turns up the message's raw bytes for a
reference-backed row takes them and the row becomes file-backed
(`AttachmentByteCustody::adopt()`). Concretely: a message ingested over IMAP
keeps only a manifest; importing an archive that holds the same message
deduplicates the message *and* adopts its attachment bytes; a live SMTP
delivery (Postfix or webhook) that dedupes against an IMAP-fed row — a combined
alias — hands its bytes over the same way from `storeMessage`'s dedup return;
and a Joinery Direct delivery does too (`adoptParts()` — Direct delivers
decoded parts rather than a raw document, so its parts are matched by
Content-ID or filename+type). The reverse order already keeps them — the
ingester only adds a server locator and leaves the manifest alone — so
connecting a mailbox, importing an archive, or receiving the same mail live
reach the same end state in any order, and the user never has to know which to
do first. Adoption streams each part to disk (never a whole-attachment string)
and is a bonus on top of dedup, never a condition of it.

The upgrade only touches rows whose bytes genuinely live elsewhere: a row with no
`File` on a message whose raw is stored locally is a **section pointer into that
raw**, so its bytes are already local and copying them out would duplicate
custody. A soft-deleted message is never upgraded, and a part that cannot be
matched to a manifest row **uniquely on both sides** — by Content-ID, then MIME
section plus type, then filename plus type — is skipped and logged rather than
guessed at, because attaching the wrong bytes to a row is worse than leaving a
working reference alone. Identity columns are never rewritten; `ima_size_bytes`
becomes the decoded size, which is what it means on every file-backed row.

**Attachment access has one rule.** The member download endpoint
(`/profile/mailbox/attachment`) and the admin one authorize by **mailbox grant**
for both backings: the viewer may access the alias of the attachment's message
(`MailboxViewer`; a NULL-alias catch-all message is superadmin-only) — an
attachment is exactly as private as its message, so every grantee of a mailbox,
including permission-0 members and shared-mailbox teammates, downloads its
attachments. In the site's file library an attachment `File`, and an uploaded
mail archive, is its owner's alone (`owner_only` in `contracts.file_source`):
its `/uploads/` address opens for the file's owner (the single grantee of an
individual mailbox; a shared or catch-all alias is owned by
`User::USER_SYSTEM`) and at no staff level, and the admin Files page does not
name it. No image variants are generated — attachments are served as their
original.

**Ingest is all-or-nothing per message.** Every non-text part is minted as a `File` via
`File::createFromBytes()` and linked in the manifest; the text bodies are extracted as
today. If any `File` write fails (disk full — the pressure this design relieves), the
message's Files are rolled back and it **falls back** to persisting the whole raw with a
section-pointer manifest — the raw-storage shape below. The degradation chain is **lean
record → raw-to-disk → inline-in-DB**, and the fallback logs a distinct
`INBOUND_ATTACHMENT_EXTRACTION_FAILED` marker so an operator sees disk pressure. Each step
runs behind a savepoint (`DbConnector::savepoint()`): a statement PostgreSQL refuses breaks
the whole transaction it is in, and the commit of a broken transaction answers yes and keeps
nothing. Where none of the three can be written the store throws, nothing of the message
stays, and the sender is asked to come again. The pictures an IMAP fetch takes over
(`ImapIngestor::adoptInlineParts()`) keep the same rule.

**Download** streams the bytes by where they live (see the table): a file-backed row
reads its `File`; `remote` fetches the one part from IMAP; a legacy/fallback row
extracts it from the stored raw. Retrieval and streaming (original `ima_filename`,
attachment disposition, `nosniff`) are the shared helpers in
`includes/attachment_retrieval.php`, used by both download endpoints — each endpoint
gates first with its own authorization posture, then retrieves. A whole message is
rebuilt from these parts where no original is stored (`MessageRebuild`; see **The
message kebab**).

**Download all.** A message with two or more attachments shows **Download all** beside
its attachment count. The reader fetches each attachment exactly as its chip would
(an end-to-end one is opened on the device, a Private one after the vault opens),
zips them in the tab with `assets/js/zip-writer.js`, and saves one zip named after
the subject. An attachment that cannot be fetched is left out and named in
`NOT INCLUDED.txt` inside the zip.

**Preview reads an attachment without opening it.** Beside every attachment the platform
can turn into text, the reader draws an eye button; it opens a modal containing the
document's **words as plain text** and nothing else — no page is rendered, no markup
becomes a document, no font is loaded, no URL is fetched. The endpoint is
`mailbox/attachment_text` (POST `attachment_id`), gated on the **same mailbox-grant rule
as the download** (a preview is exactly as private as the file), throttled at 30 per five
minutes per IP because each one costs a subprocess — refusals count against the throttle
too — and ceilinged by `mailbox_preview_max_bytes` (15 MB) from the attachment's recorded
size before any byte is fetched or decrypted. Parsing itself is
[`DocumentText`](../../../docs/document_text.md), in a subprocess under the parser jail
(the `joinery-jail` user: no network, no forking, no config, no key) — PDF, Word, Excel, PowerPoint,
Word 97-2003 (`.doc`), OpenDocument, EPUB, RTF, XML/SVG, forwarded `.eml`, calendar invites, the whole text
family, and a name-and-size manifest for a `.zip`. Whether the button appears is decided
from the declared type **and** the filename, because most real PDFs arrive declared
`application/octet-stream`; that is a UI hint only, and the extractor re-sniffs the bytes
regardless. A scanned document, an encrypted one, and one too large to read each get
their own sentence rather than a shared failure line.

**A PDF opens on its pages.** A PDF attachment's eye button shows its pages, drawn as
pictures in the browser by pdf.js (`assets/js/joinery-pdf-pages.js`, which loads the
vendored library from `assets/vendor/pdfjs/` on first use): no script, link or form
field in the file runs. **Show text** switches to the PDF's words, also read in the
browser, with Copy. The bytes come as a picture's do (the gated download endpoint, after
the unlock on a locked Private thread; opened on the device on Fortress), so a PDF
previews the same way on every level, Fortress included. A scanned PDF has pages and no
words, and says so.

**A picture gets the other kind of preview.** There is no text inside a photo to pull out, so an image attachment opens as the picture itself — the one preview that really is decoded, by the browser's image decoder. It is offered because the alternative it replaces is worse: downloading the file and opening it on your own computer. The modal says so plainly rather than repeating the text preview's promise. The bytes come through the same gated download endpoint and are given an image type in the browser, so a sender's declared type never decides how the response is treated, and a file that is not really a picture simply fails to decode. SVG is deliberately not in this path: it is markup wearing an image's name, and it previews as text. Which kind of preview an attachment gets — `pdf`, `text`, `image`, or none — is [`FilePreview::kindFor()`](../../../docs/document_text.md#the-preview-window), and the reader carries it as `preview_kind` on each attachment. On a protected mailbox the bytes
are sealed, so a locked vault answers `{locked:true}` and the modal offers the one-tap
unlock. Nothing is cached: extracted text from a sealed message is exactly as sensitive
as the sealed body, and re-reading costs milliseconds.

**Open in editor saves a copy to Drive.** A Drive opener that declares `available` (the
document editor) is offered in the reader config as `attachmentOpeners`
(`DriveHelper::opener_offers()`), and an attachment whose extension one takes gets a
second chip button beside the eye, titled with the opener's label; greyed with the
opener's reason where the member's plan has no editing, absent on a locked Fortress
placeholder. Pressing it saves a copy of the attachment into the member's Drive, in a
top-level **Mail attachments** folder (made Standard on first use), and opens the copy
in a new tab; the email's own attachment is never changed. The copy is an ordinary
Standard Drive file the server can read, so on a Private or Fortress mailbox (or mail
with no mailbox of its own) the member is first asked, naming the file; a Standard
mailbox does not ask. The bytes always travel through the browser
(`MailboxFortress.attachmentBytes()` on Fortress, the download endpoint otherwise, after
the unlock on a locked Private thread) and go up with the Drive page's own transport
(`assets/js/drive-upload.js`, `JoineryDriveUpload.send`), so every Drive check (size,
quota, room, name) applies. A name already in the folder offers **Open that one** or
**Save another copy** (*Budget (2).xlsx*, counting up). A Private or Fortress "Mail
attachments" folder stops the copy with a sentence: the editor opens Standard files only.
The editor's tab is opened empty on the press, because a browser blocks one opened after
the upload; it says what is happening while the copy is saved, closes on any way out of
the dialog, and where it was refused or closed the dialog ends with an Open in editor
link. On a locked Private thread the vault is unlocked first, from the focused page the
passkey prompt needs, and a second press opens the tab. A vault lock closes the dialog
of an end-to-end attachment and its tab.

**Forward** re-attaches the original's parts in one manifest-driven loop dispatching per
row: a file-backed row reads its `File`, `remote` fetches from IMAP, a legacy raw row
extracts the section. An inline (`cid:`) part is **re-embedded** with its original
Content-ID via `EmailMessage::attachInlineData()` so the forwarded HTML body's `cid:`
references still resolve in the recipient's client; every other part attaches normally.
The message is rebuilt fresh (forwarding re-signs DKIM/SRS), so byte-exact replay was
never on the wire.

**Inline images in the readers.** `MailboxService::resolveInlineImages()` — the
single `cid:` rewrite implementation, shared by the Mailbox Reader thread
action (`logic/thread_logic.php`), the single-message detail page
(`admin_mailbox_message.php`), and the native transport
(`withSignedTransport()`) — resolves each `cid:<id>` reference in an HTML body
to a short-lived **signed URL** (`docs/file_signed_urls.md`, 1-hour TTL for the
web readers) for the manifest row whose `ima_content_id` matches `<id>` **in
that message only** — a Content-ID can never reach another message's parts.
Signed URLs are required, not optional: the body renders inside a sandboxed
`srcdoc` iframe whose opaque origin attaches no cookies to subresource
requests, and mailbox visibility is a grant decision (`MailboxViewer`) that
`File::is_viewable()`'s owner rule cannot express — so a session-gated
`/uploads` URL can never authorize inline images for any reader. Minting is the
authorization statement: the resolver runs only on messages the caller has
already scope-checked (the viewer's grant scope, or the admin permission gate).
A link that outlives its TTL renders broken until the message is reopened,
which mints fresh ones. Unmatched `cid:` references are left as-is (broken).
This applies to file-backed inline parts; a purely on-demand IMAP (`remote`)
inline part is not resolved here.

### Raw storage (fallback, legacy, and IMAP)

When a message is stored as a raw (the extraction fallback, or a legacy row), the heavy
raw RFC822 lives in the cheapest durable store for its transport, **not** in the
`iem_raw_message` column. A per-row **storage descriptor** (`iem_raw_storage_driver`) says
where, and one accessor resolves it so callers are tier-blind:

| Driver | Where the raw lives | Set by |
|--------|---------------------|--------|
| `inline` | `iem_raw_message` (the column) | lean records (empty), legacy rows, and the local-write-failure fallback |
| `local` | a file under `{site_root}/storage/`, keyed by `iem_raw_storage_key` | the extraction fallback (raw-to-disk) |
| `cloud` | an object in the verified-private store, the **same** key | the shared cloud-offload engine; reversible |
| `remote` | no platform copy — parts fetched on demand from the IMAP source | the IMAP poller (`storeExtracted`) |

`iem_raw_storage_key` is a single **tier-invariant** relative key,
`mailbox/{yyyy}/{mm}/{message_id}.eml` (received-month shard). The local tier
prepends `{site_root}/storage/`; the cloud tier prepends the shared bucket's
`{site_template}/` prefix automatically — so offload is a flag flip + byte copy with no
key rewrite. `RawMessageStore` (the mail `StorageProfile`) owns the key scheme and the
request-time `write` / `read` / `delete`. `InboundEmailMessage::getRawMessage()` returns
the whole raw and `getRawMimePart($section)` one decoded part, dispatching on the driver
(`inline` reads the column, `local` the file, `cloud` pulls the private object to a unique
temp and unlinks it, `remote` yields null so the caller fetches from IMAP). A transient
cloud outage surfaces a clean "temporarily unavailable", never a fatal.

**The cloud tier is the platform's verified-private store**, reached only through the
shared offload layer's server-side `get()` behind a permission gate — never a public URL
or presigned link. Both attachment `File`s and any fallback raw declare
`visibility = 'private'` and inherit the private store, the privacy gate, the offload
engine, and the admin lifecycle from the cloud-storage layer (see
[Cloud Storage](../../../docs/cloud_storage.md)). Until a private store is configured,
bytes stay `local` on disk forever — the feature degrades cleanly to local-only. Offload
runs through the platform's single `CloudOffloadRun` tick; `RawMessageStore` is declared
under `storage_profiles` in `plugin.json`. Because the plugin owns a `private` profile,
**uninstalling** it requires the mail store drained back to local first (the offload
layer's drain-before-uninstall rule); deactivation alone is safe.

**Durability.** `{site_root}/storage/` is durable runtime data on par with `uploads/`
and `backups/` — it **must** be backed by a persistent Docker volume (`{site}_storage`),
or a container rebuild destroys stored mail. The install layer provisions and persists
it; `upgrade.php` never touches runtime data dirs, so `storage/` survives upgrades. The
directory and the private bucket are **never** web-served. Permanent delete / purge of a
message reclaims its attachment `File`s **and** any stored raw through the message's
hard-delete hook (the single reclaim path); soft delete leaves everything in place (the
row is recoverable).

## Security levels

**Protection attaches to the identity that owns the mail.**

For **hosted mail** that identity is the domain: MX, SPF, DMARC and DKIM are
domain-level facts, so the level lives on the domain (`ied_security_level`) and every
mailbox under it inherits. It is chosen on the domain editor as a required three-card
picker, **Standard**, **Private** or **Fortress** (outcome language only, default
**Standard**), with an **Extra protection** block of add-ons under Private and Fortress
(below). The mailbox editor shows the same cards open, the one in force marked, each
other card a link to the domain editor with that level chosen
(`ProtectionLevelPicker::renderLinked()`), so the level is decided in one place.

For **pulled-in mail** — a mailbox collected over IMAP — that identity is the mailbox.
`gmail.com` is not an identity this deployment holds; it is somebody else's domain that
we hold one account on, and two people pulling their own Gmail into one site have
nothing in common to share a setting with. So a pulled-in mailbox carries its own level
(`iea_security_level`), chosen in the mailbox editor, and its provider domain carries
none at all: it is forced Standard, its picker is hidden, and the Accounts tree shows no
badge on it. **The add-ons are domain-only** — they are identity and arrival
guarantees (relay-side sealing, inverted DNS, in-app signing), and none of them exists
for mail on somebody else's server; a pulled-in mailbox offers Standard and Private.

This is deliberately *not* a general per-mailbox override. A hosted domain keeps exactly
one answer, because its DNS-shaped guarantees cannot vary per mailbox.

`InboundEmailAlias::security_level()` / `seals_content()` are **the** resolver — own
value when set, the domain's otherwise. Every content-sealing decision asks the alias;
nothing else reads `iea_security_level`, and nothing else reimplements the inherit rule.
Domain identity — DKIM, the protected sending identity, the DNS shape, the relay map —
keeps asking the domain.

The level switch itself is the same either way, and so is the ceremony: raising or
lowering a pulled-in mailbox runs the checklist, the server-side re-verification, the
receipt card and the backlog sealing that a domain does, scoped to that one mailbox.
There is no second ceremony.

| | **Standard** | **Private** | **Fortress** |
|---|---|---|---|
| Meaning | No encryption | Your emails are encrypted in the database | Full end-to-end encryption |
| Stored bodies/subjects/attachments/search index | plaintext | sealed at rest | sealed to a key only the owner's devices hold |
| Search | SQL | in-window FTS | a sealed word index in each browser |
| Best for | mailboxes without sensitive data (customer service, clubs, newsletters) | most users | mail that must stay private even from a hacked server |
| Team features (shared mailboxes) | yes | no | no |
| Phone apps | yes | the list without sender, subject or text; reading is in the browser | yes, once a computer hands the phone the key |
| Mail apps (Thunderbird, any IMAP/SMTP program — the `mail_apps` plugin) | yes | yes, while the vault is unlocked on the website | no |
| Contacts (the mailbox's address book) | plaintext | sealed to the adding member's vault, opened in their window | the same — server custody, not end to end; the card says so (§ Contacts) |

**Extra protection — the add-ons on a Private domain**
(specs/protection_levels_platform.md § Add-ons). The domain editor renders the level
cards and the add-on switches through `ProtectionLevelPicker` (mail flavour, add-on
keys `relay_seals_to_owner` and `send_lock`, submitted as
`ied_security_level_relay_seals_to_owner` / `ied_security_level_send_lock`), so the
card and add-on copy is the catalog's; the editor adds only mail-specific notes (where
the sending lock leads, and a link to set up a relay when none exists — the relay
switch is disabled until one does). Each add-on is inert below Private: a save at
Standard ignores the switches and leaves the stored flags as they are, so raising
again restores them. Lowering to Standard is refused while the sending lock is
enforcing (`ied_is_protected_identity`) — switching the lock off comes first, because
it has its own DNS consequences.

| Add-on | Flag | Protects | Costs |
|---|---|---|---|
| **Seal at the relay** | `ied_relay_seals_to_owner` | A hacked server can't read mail that arrives while you're away — the relay seals fresh mail to the owner's vault key (pending-parse until unlock). Offered once a relay fronts the deployment. | New mail waits to be processed until you sign in. |
| **Only send while I'm signed in** | `ied_send_lock_requested` (asked for); `ied_is_protected_identity` (finished) | Nobody can send mail as you, even from a hacked server — in-app, session-gated signing with strict DMARC. | This domain can only send while you're signed in; automated mail moves to a Standard subdomain. |

Either add-on **hardens** its holders (`InboundEmailDomain::userHasHardenedDomain()` —
a domain they own, or the domain of a live mailbox they hold a grant on): the unlock
window is capped at 2 hours idle / 24 hours absolute
(`VaultUnlock::HARDENED_*_CAP_SECONDS`, from the plugin's declared window-cap
provider, `MailboxVaultHooks::windowCaps()`). Neither add-on asks for a second factor. Plain Private keeps the 7-day
absolute cap. Wherever the level is shown — the reader's level chip, the Accounts
badges, the mailbox editor's cards (`InboundEmailDomain::addon_labels()`, `protection_addons` on
`mailbox/mailboxes`) — the add-ons in force show with it, by their catalog names, with
" (unfinished)" on a sending lock asked for but not finished. An enforcing sending lock
is labelled at any level, so the labels and `is_hardened()` always agree.

The key-owner candidates for the sending lock (`mailbox_protect_candidate_owners()`)
are the domain's stored owner and every mailbox holder. A key is sealed without asking
only when the acting user is the sole candidate — the domain has no stored owner or is
already theirs — so a stored owner is never replaced by a guess. Making the key
(`protect_generate`) and switching the lock on (`protect_activate`) need a Private
domain; lifting it works at any level. The signing-stage DNS records (the sealed key's
DKIM record and the forwarding subdomain) are prescribed only while the lock is asked
for or on — a cancelled request's stored key publishes nothing.

`LEVEL_FORTRESS` is end-to-end mail (§ Fortress: end-to-end mail, below): the domain's mail
seals to the owner's browser-held `mail` vault, and the server never holds its key.
`set_security_level()` accepts it and stamps `ied_level_set_time`. A row holding the
value with no stamp is a legacy row from before mailbox migration
`ied_003_private_with_addons` (`is_unconverted()`): it reads as Private with both add-ons
on, and the raw SQL sealing predicates keep matching it until that migration has run.
The first write to such a row stores that conversion before applying the caller's
change, so a flag the caller clears stays cleared. A single mailbox is Fortress on its
own when `iea_security_level` says so.

**Where the level switches behavior:**

- **Ingest** — every store path resolves one answer through
  `InboundEmailRouter::resolveSealTarget()`: the MAILBOX's posture decides, and mail
  with no mailbox asks the domain. A Standard mailbox stores plaintext even when its
  owner has a vault. A sealing mailbox that cannot produce a key **declines the
  message** rather than writing it in the clear — see *A sealing mailbox always has
  someone to seal to* below. This covers pushed mail (`storeMessage`), Direct
  (`storeDirectMessage`) and IMAP-polled mail (`storeExtracted`) alike. Composing
  is an ingress path too and asks the same resolver, through
  `MailboxSender::sealTargetFor()` — used by the send and by the draft autosave, so
  a draft and the message it becomes can never disagree about being sealed.
- **Relay seal target** — `RelayMapExporter::sealTargetForAlias()` seals to the owner's
  vault key **only** for a domain with the Seal at the relay add-on in force
  (`relay_seals_to_owner()`): the server key (`key_kind=user`, producing pending-parse
  rows) at Private, the mail vault's key (`key_kind=client`, `key_scope=mail`) at
  Fortress. Every other domain seals to the ambient transport key, which Joinery opens
  at pull and re-seals per the domain's own level. A mailbox that hands its mail to
  another mailbox here takes that mailbox's target (`recipientSealTarget()`).
- **Setup/health DNS shape** — `InboundEmailSetupCheck` expects the inverted protected
  shape (SPF without the box, `p=reject; aspf=s; adkim=s`, DKIM matching the sealed
  key) for a domain whose `ied_is_protected_identity` flag is set, and for that
  domain only. The **enforcement flag is the branching key, not the security
  level**: the shape instructs the world to reject anything the sealed key did not
  sign, and `MailboxDkimSigner` signs with that key only once the flag is on, so
  prescribing it when the sending lock is merely asked for would hand the domain a
  record set that rejects its own outgoing mail. The ceremony asks for the shape
  explicitly while it runs (`dnsPlan($domain, true)`), which is the one exception.

**Turning send protection on.** The Sending identity box's ceremony runs the
completion order: publish the signing-stage records (the sealed key's DKIM record and
the forwarding subdomain), start signing (`ied_is_protected_identity`), then publish
the strict SPF and DMARC. When the site's system mail (`defaultemail`) sends as the
domain, the ceremony opens with that warning (`domain.system_mail_readiness`) and its
**Set up the machine sender first** button: the machine sender steps open above it,
and leaving or finishing them returns to the ceremony. It is a warning, not a block.
Where the domain's DNS host takes an API key (Cloudflare,
for one), the ceremony is **one press** (`mailbox_protect_press()`): the box shows
every record it writes or replaces, from `protectPressPlan()`, and the press
publishes `signingReadinessPlan()`, waits up to 30 s until every one of the zone's
nameservers that answers serves it (`AuthoritativeDns::lookupAll()`; an address that never
answers, such as an IPv6 one from a box with no IPv6 route, is skipped for the rest of the
press) and the readiness rows pass, proves that a signature
from the sealed key verifies against the published record
(`MailboxDkimSigner::proveKeyMatchesRecord()`), sets the flag, and publishes
`strictStagePlan()` (apex SPF and `_dmarc` only). The confirmation's consent is a
token per row binding the record to the live values shown beside it
(`mailbox_protect_consent_token()`), so a record, or a value it replaces, that
changed since the page was shown stops the press before any write. The press is
offered only where it can finish: the sealed key must open for the person pressing
(only its owner's vault opens it), every row must have been checked, and nothing
may be removed or move mail (an MX or address record already in use); otherwise the
page says why and keeps the two presses. It stops when the apex holds more than one SPF record
or `_dmarc` more than one DMARC record, and treats a strict record that was skipped
as not done. It stops at the first step that does not finish, and every stopping
point is safe: before the flag nothing changed, after it the domain signs with
ambient DNS. It removes nothing: destroying the old on-disk key is a button on the
page it lands on, and the old provider's DKIM record is left up for mail already
on its way. A DNS host signed into with OAuth, or one with no driver, gets the
records as one ordered table (`mailbox_protect_record_list()`, rendered by
`includes/protect_record_table.php`): group 1, *Publish now*, the signing-stage
records with what is live, then group 2, *Publish after signing is on*, the strict
SPF and `_dmarc`, greyed out and not looked up until the flag is set. Below it sit
the publish box for group 1 where a host can take it, and **Check DNS and turn on
send protection**, drawn disabled until the activate gate would pass. While
anything is outstanding, `assets/protect_records.js` asks the API action
`mailbox/protect_record_list` every 30 seconds (and on **Check now**), repaints each
status from the zone's own nameservers, and enables the button when
`signing_ready`. Once signing is on, the same table shows in the box with group 2
active until both records are live.
A locked vault does not take either button away: each waits behind an **Unlock your
vault** button that opens the vault in place (`VaultGate`), and shows the moment it
opens, with no reload; the press and the activate handler check the vault again.
Only a person with no vault is sent to `/profile/security`, to set one up.

**Raising a level or switching an add-on on runs the protection ceremony**
(specs/mailbox_protection_ceremony.md, `includes/protection_ceremony.php`).
Choosing Private above the current level, or ticking an add-on, reveals a
prerequisite checklist beside it on the domain editor — every row a verdict with an in-place fix — and the save is
refused server-side until every required row passes (the button state is a
convenience, `mailbox_protection_rows()` re-verification at save is the
enforcement):

- **One reader per mailbox** — protected mail seals to one person's key; a
  shared mailbox renders its holders with inline remove-access buttons, a
  holderless one an add-owner link.
- **Every reader holds a vault** — evaluated per HOLDER (the sealing target),
  never the admin running the save. The session user's own missing vault links
  to `/profile/security?return=…`, which bounces straight back after setup;
  another holder's names them (an admin cannot create someone's zero-knowledge
  vault).
- **Unlock by touch** (recommended) — a PRF-capable passkey per holder.
- With the `passkeys_enabled` kill switch off, one required blocker row says
  so — vault setup itself runs through a PRF passkey.
- **Seal at the relay** adds a relay-fronted required row;
  **Only send while I'm signed in** adds an info row announcing the DNS/protect
  stage. `mailbox_protection_addon_rows()` gives each add-on's rows on their own
  (the editor renders them beside the switch); `mailbox_protection_rows($facts,
  $target, $acting, $addons)` folds them into the level's list for the save-time
  gate. Switching the sending lock on records the request, seals the key when the
  owner is unambiguous, and routes into the verify-gated protect ceremony on the
  Setup tab. Any change of level or add-on asks for a recent second factor. A
  level change runs the platform's one sequence
  ([Protection Levels](../../../docs/protection_levels.md)) with the domain
  (`MailboxDomainLevel`) or a pulled-in mailbox (`MailboxAliasLevel`) as the
  scope; the checklist rows are that scope's prerequisites, and the seal and
  unseal batches below are its converge passes.

**A raise lands on the receipt card** (specs/mailbox_raise_receipt.md,
`mailbox_protection_receipt_render()`), the same surface that guided the raise
in. Its title states the event ("This domain is now Private"), its green-dot
rows state the completed facts (earlier messages sealed with the real count,
new mail seals on arrival, reading takes the holder's unlock), and one button
opens the mailbox. Sealing is per-row, so earlier mail was stored plaintext —
the card converges history in place: page JS loops the `mailbox/seal_batch`
API action (bounded batches via `mailbox_protection_seal_batch`, 200 rows per
pass — sealing needs only the holder's vault PUBLIC key, so any admin session
drives it), counting the progress row down until the backlog is empty, then
resolves it into the sealed-count fact. The backlog is the messages and the
send attempts recorded while the mailbox was Standard, which name whom each
message went to (`MailboxSendAttempt::sealExisting()`); the fact counts the
messages (`sealed_total`). Messages in Trash are part of both: one can be
restored, and Trash can be kept for good. A batch that seals nothing while rows
remain (a holder's vault deleted after the raise) stops the loop with a red
row pointing at the Setup tab; without JS a noscript form runs the same
batches one page load at a time. Mail that came in at Standard keeps each
attachment as a file of its own: once the text is sealed, each is stored again
sealed and the file in the clear is deleted
(`InboundEmailMessage::sealPlainAttachments()`); one in the trash is sealed there and
can still be taken out. A raise on a domain that asked for the sending
lock, before send protection is on, renders the card as a handoff — the title stays honest
("Earlier messages sealed — one step left") and the button continues into the
protect ceremony. The Setup tab carries a per-domain **Mail sealed at rest**
row, which separates the two states that wear the same not-sealed-yet flag.
A message the pass *can* seal — the mailbox has one holder and that holder
has a vault — is a RECOMMENDED WARN counting how many are waiting: every
message is briefly unsealed between arriving and being sealed, so a failure
there would fire on ordinary delivery. A message no pass can ever seal — no
holder, several holders, or a vault deleted after the raise — is the REQUIRED
FAIL, naming the mailbox, because that is protection silently degrading.
Relay-sealed rows awaiting parse (`iem_pending_parse`) count as neither: the
relay already sealed them to the owner's vault public key, and they open at
the owner's next unlock. PASS says so when any are in flight. A sealed message
whose original copy the pass had to leave unencrypted, one with an attachment
that could not be read, a message a raise to Fortress could not move, and one it
moved whose original copy could not be deleted have a WARN of their own, with the
message numbers. With every message
sealed and send attempts from before the raise left, the row is a RECOMMENDED
WARN counting those. The editor
resumes the sealing pass on its next visit whenever a backlog exists. A
message the pass could not finish is left alone for an hour, so it does not hold up
the rest.

The pass takes a message's attachments out of its original copy, then deletes
that copy. One that may be cut short, or that no parser can take apart
(`InboundEmailRouter::rawFallsShort()`), holds what is nowhere else: it is
sealed whole, as it is, under the message's key, and stays
(`InboundEmailMessage::sealStoredRaw()`). For a message that was sealed earlier
that key opens only in its owner's unlock window, so such a copy waits for a
pass that runs in one. Fortress keeps no original copy, so there the message
does not move.

The routing log is not sealed, so a mailbox that seals writes lines with the
envelope sender's address alone and no subject. The raise takes both out of the
lines written before it (`InboundEmailLog::clearSealedContent()`).

**A lowering converges history back out**
(specs/mailbox_lowering_unseal.md). Leaving a sealing level lands on the
lowering receipt card — "This domain is now Standard" — which unseals earlier
messages in place. Unsealing is the asymmetric twin of sealing: it needs each
row's DEK, which unwraps only inside the sealed owner's browser-session
unlock window, so convergence is always caller-scoped
(`mailbox_protection_unseal_batch`, driven by the `mailbox/unseal_batch`
action; the lowering save's vault-open gate guarantees the acting user's own
rows can converge immediately). Rows sealed to other holders wait for those
holders: the reader mount quietly runs the same batches for any signed-in
user with sealed rows on non-sealing domains, so each holder's next unlocked
visit finishes their share. Pending-parse rows (a lowered relay-sealed domain's
blobs) drain through `DeferredIngest` first and unseal on a later pass.
`unsealAndPersistContent()` is recovery-safe: plaintext writes back
per-file/per-flag and the key wrapping clears last, so an interrupted pass
always leaves a still-sealed row for the next pass, never a stranded
ciphertext. A pass stopped between putting an opened copy (the raw, an
attachment) in the sealed one's place and saying so leaves an opened copy the
row calls sealed: it is recognised for what it is, reads with the vault
open, and the next pass finishes the row; a copy that is neither sealed nor
the whole message fails and is left as it is. The row says that a lowering has
begun before its first file is opened (`iem_unseal_attempt_time`), so a mailbox
that is raised again after a stopped lowering counts such a message in its
backlog, and the raise settles it first, with no window: an opened attachment
is stored again, sealed, and an opened original copy is sealed or goes
(`InboundEmailMessage::settleStoppedLowering()`). Search follows the scope's actual sealed content
(`scopeSealedContentActive()`): the sealed FTS index serves a scope only
while a mailbox in it seals or sealed rows remain — a fully-converged lowered
mailbox searches plain Postgres FTS with no unlock. The Setup tab carries an
INFO **Sealed leftovers** row naming any not-yet-converged count.

**Protected-domain invariants enforce at the mutation points**: on a domain
that seals content, the alias editor refuses a second member on a mailbox and
refuses a memberless mailbox (`mailbox_protected_grant_error()`), so the
raised state cannot be corrupted afterward.

**Protection badges.** Every domain row on the Accounts tree shows its level
as a badge linking to the domain editor (the badge IS the path to raising
protection); mailboxes on protected domains carry the badge on their Accounts
rows, and in the reader (both the staff reader and `/profile/mailbox/mailbox`) as
a chip beside the name of the open mailbox in the conversation-list header. The
chip states the level of the one mailbox being read, so the all-mail view — which
spans mailboxes that may differ — shows none. Each unmatched box states its own
domain's level, which it can do honestly because it holds one domain's mail.

**Rows are sealed per-row** (`iem_content_sealed`): mail sealed under one posture stays
readable after the domain's level changes — the read hooks key off the row, not the
domain. Lowering a level changes future ingest only, and never unseals: sealed
rows stay sealed and readable in-window.

**Group-collaboration mailboxes are Standard-only** (the one-operator/one-key model every
protected level rests on doesn't cover multi-reader sealing); the domain editor refuses
to raise a domain whose alias has more than one live grant.

### Fortress: end-to-end mail

A Fortress mailbox is sealed to the owner's **`mail` vault**, a client-custody scope
(docs/sealed_vault.md § Client-custody scopes): the key is opened only in the owner's
browser, and the server stores and serves ciphertext it cannot open. Routing,
threading, spam verdicts and the operational metadata stay server-readable
(recipient, Message-ID, thread key, auth verdicts, spam score, size, times,
direction, labels, flags); `iel_from_address` on a sealing mailbox is the envelope
sender address only.

**Which key a row takes.** `InboundEmailMessage::sealScopeForWrite()` answers `mail`
when the row's mailbox resolves to Fortress and `user` otherwise, so every store path
(push, Joinery Direct, the Sent copy, the raise) seals with the same code and only the
vault differs. A Fortress mailbox whose owner has no `mail` vault is a missing seal
target and its mail is held, as at Private. `InboundEmailMessage::isBrowserSealed()`
(the key's scope is client custody, `VaultCrypto::clientCustodyScope()`) is the one
predicate every server reader checks; `mailKeySql()` is its SQL spelling.

**The row.** Every sealed field is `v1.edge.` under the row's DEK (AD
`mail:{id}:{field}`), the DEK `v2.edgeseal.mail.…`. Three more sealed fields are
written with it: `iem_search_text` (the folded search text, at most 32,768
characters, `gz:`-compressed when that saves a third), `iem_snippet` (the list
preview) and `iem_attachment_manifest` (`[{id, filename, content_type, content_id,
mime_part, inline, size}]`). The `ima_` name, type and content-id columns are empty;
each part's bytes are one AES-GCM box under the message DEK (AD
`mail:{mid}:att:{mime_part}`), stored as an `application/octet-stream` File. No raw
message is kept: when extraction fails the message is deferred, never stored with a
raw. `iem_search_written_time` records when the search text was written, in the same
UPDATE, so browsers catch up by it.

**Arrival.** Without the relay add-on the pipeline is the Private one: the server
parses, runs mail rules on the in-memory plaintext, scores spam, and seals to the mail
key, writing no plaintext. A server compromised while mail arrives can read what
arrives then; the Fortress card says so. With **Seal at the relay** the relay seals
each message for the browser before this server sees it (below).

**The reader** (`mailbox_fortress.js`, `window.MailboxFortress`, loaded where
`mailbox_reader_fortress_visible()` says a Fortress mailbox, a lowering backlog or a
waiting relay row is in view). `thread_list` and `thread` return a Fortress message in
the sealed-for-browser shape with `fortress: true` and empty clear fields; the browser
opens it with `JoinerySealed.open`, names attachment chips from the manifest, fetches
part bytes as ciphertext and opens them with the row's DEK, and rewrites `cid:` images
to blob URLs before the sandboxed iframe renders the HTML. Another person's Fortress
rows on an admin view carry `sealed.foreign` and read "Only the mailbox owner's devices
can open it". A lock blanks every body, revokes the blob URLs, ends the search worker
and returns the list to placeholders. A vault a tab opened reopens after a reload of
that tab (docs/sealed_vault.md § Sessions and the lock).

**A Fortress attachment's text preview is read on the device.** The server holds only
ciphertext, so `mailbox/attachment_text` refuses a Fortress attachment, and the eye
button on one is the browser's: `JoineryDocText` (`assets/js/document-text.js`, loaded with the
Fortress scripts) reads Word, Excel and PowerPoint (OOXML), Word 97-2003 (`.doc`), OpenDocument and the plain-text
family out of the bytes `MailboxFortress.attachmentBytes()` opened, and
`MailboxFortress.attachmentText()` hands the reader the same answer shape the endpoint
gives. Each format's reader follows `DocumentText`'s line for line, under the same limits
(12 MiB per zip entry counted as it inflates, 40 MiB in all, 200:1 above 1 MiB, 400
parts, 50 sheets; `MailboxService::previewMaxBytes()` and `FilePreview::MAX_CHARS`, sent in the
reader config as `previewMaxBytes` and `previewMaxChars`). Its XML reader refuses any
`<!DOCTYPE`; an encrypted zip entry or an OLE file (a password-protected Office document)
reads as secured. PDF, RTF, HTML, saved emails, calendar files, EPUB and zip listings are
not read here and offer no eye on Fortress mail. A declared type it cannot read (some
mailers declare every Office file `application/zip`) gives way to the filename, as the
server's sniff would. An XML part is read in its byte-order mark's or declared encoding
(UTF-16 is legal in OOXML). It does not check zip CRCs, refuses ZIP64, and does not
refuse what libxml alone refuses (nesting past 256, raw control characters, duplicate
attributes), so a damaged file the server calls unreadable may show text here; no file
an office program writes reads differently. Trimming and the character cap walk the
text once, so no whitespace run a sender chooses costs more than its length. The modal
says "Text only, read on this device", sends nothing anywhere, refuses a part over the
limit from its recorded size before fetching it, and closes when the vault locks.
`tests/unit/document_text_browser_gate.sh` holds the browser reader's output to the
server's over `tests/unit/fixtures/doc_text/` (rebuilt from PHP with `node tests/unit/document_text_browser.mjs --write`).

**Search** runs in the browser. Each browser builds a sealed word index of the
owner's Fortress mail once, in IndexedDB (`jy_mailsearch_{user_id}`), and afterwards
adds only new mail. It keeps the Private index's rules (whole words, no text, no
positions) with dense per-browser numbering, a list or a bitmap per word, no word over
40 characters, and 256 gzip+AES shards; about 52 MB per 100,000 messages. Its key is
one random key per user, sealed to the `mail` scope (`MailboxSearchKey`,
`msk_mailbox_search_keys`, create-only); a rotation re-seals it and no browser
rebuilds. `mailbox/search_entries` pages the rows' search text (`order: 'new'` after a
cursor with ten minutes of overlap, `order: 'old'` for the first build, newest first);
`thread_list` takes the hits as `device_hits` and unions them with the server's own
search. The first search in a new browser downloads each message's search text once
(a few hundred MB for 10 GB of mail) and indexes in the background for a few minutes;
results show as it goes. "Rebuild" and "Remove from this browser" sit on the line above
a Fortress search's results. **What the server learns:** when every mailbox in view is
Fortress the reader sends `device_only` and no search term, so the server sees only the
ids. In a view mixing Fortress and server-searchable mailboxes the term goes with the
ids, since the server searches its half, so the server learns which Fortress messages
in view hold that word; it never sees their content.

**Compose.** A send is plaintext to the server, which signs it and hands it to the
next hop as at any level. The Sent copy is sealed to the mail key with its search
text, snippet and manifest, and no plaintext copy is written. Drafts are sealed in the
browser: `draft_save` takes the plain columns first and the sealed fields second
under one DEK for the draft's life, draft uploads are sealed before upload, and the
server never opens a draft; on send the browser re-posts the parts it holds.

**What the server does not do** on Fortress mail: AI recipes (AI over Fortress mail is
the person's browser and their own model, below), the server search index
(`MailboxIndex` skips the rows), mail rules after arrival, the header view in the
message timeline, the deliverability-report intercept, and the server-custody repair
tools. `fortress_server_readers_test.php` pins every one.

**Changing level.** A domain goes to Fortress only when the acting admin owns every
mailbox on it and none has an IMAP feed (the server would hold a password that reads
the whole source mailbox) or more than one holder. Choosing Fortress on the domain
editor opens the owner's mail vault first (made on first use), then saves.

- **Raise.** The level flips at once, so new mail seals to the mail key; earlier
  mail moves in the owner's unlock window as deferred work `mailbox_fortress_raise`
  (100 rows or 64 MiB of parts a pass, `MailboxFortressLevel::convertRow()`: same
  DEK, fields re-framed, parts re-stored nameless, search text and manifest written,
  the raw dropped). A row that fails is stamped `iem_fortress_move_attempt_time` and
  passed by for an hour. The Fortress receipt and the mailbox banner count what is
  left (`mailbox/fortress_backlog`), and the receipt lists the messages whose move
  failed (`MailboxFortressLevel::notMoved()`: date, and sender and subject where they
  can be shown). Each has a button that keeps it as it is, at the level it is stored
  at (`fortress_keep_message` on the domain editor, own messages only, behind the same
  second factor as the level change): the stamp becomes the last day there is
  (`MailboxFortressLevel::KEPT`), no pass takes it, and the move counts as finished.
  The Setup tab's "Mail sealed at rest" row then passes and says how many are kept and
  how they are stored. A domain that leaves Fortress forgets it, so a later raise tries
  every message again. Standard → Fortress seals straight to the mail
  key in one pass.
- **Lower.** The level flips first, then the owner's browser moves each row's DEK to
  the server key (`JoinerySealed.changeCustody('mail')`, the core custody-change
  batch); the receipt runs it, and a closed tab resumes from the mailbox banner.
  Before the vault opens the browser asks whether the owner made the change,
  naming each mailbox and the level it is at now
  (`MailboxFortressLevel::loweringChanges()`, carried on the receipt and the
  banner as `data-changes`) and how many stored messages go to the server; anything but yes
  moves nothing, and the banner says so and to tell the site admin
  (docs/sealed_vault.md).
  Deferred work `mailbox_fortress_lowered` puts the manifest's names back on the
  parts and clears the Fortress-only columns. Fortress → Standard is that, then the
  unseal pass.

**Rotation.** The mail vault opens through the root vault, so rotating it needs only
the root open and takes one `root` wrapping (Security page → Vault Keys). The walk
re-seals every message DEK, waiting relay rows and the search key; `mailbox-reseal.js`
re-MACs the relay pins. With the relay add-on on, commit is refused until the relay
holds the current map and a pull has drained since it was pushed
(`RelayMapSync::rotationRefusal()`, `mrl_last_pull_drained_time`), so nothing sealed
to the old key is left behind.

**Seal at the relay, at Fortress.** Offered once the relay reports version 3.2
(`RelayVersion::SEALS_FOR_BROWSERS`); an older relay keeps the transport key.
A post-quantum (1216-byte X-Wing) key goes into the map only once the relay reports
3.16 (`RelayVersion::SEALS_POST_QUANTUM`): an older relay refuses the whole fragment
over one such key, so `RelayMapExporter::relayTakes()` leaves that mailbox on the
transport key until then, for the vault key of Seal at the relay too. The relay is
rebuilt from the support bundle the site's own release carries, so a site upgrades
first and its relay's Update follows.

- The map names the mail vault's key (`key_kind: client`, `key_scope: mail`, its
  generation). The relay seals the whole message for the browser (`sealEdge`: a
  fresh DEK, the body `v1.edge.` with AD `mail:relay:{spool_id}`, the DEK
  `v2.edgeseal.mail.`). Joinery Direct into such a mailbox stays on the transport
  key and is sealed to the mail key at pull.
- The pull stores it as a waiting row (`iem_pending_parse`,
  `iem_relay_sealed_raw`, the DEK in the key column). An entry sealed to a key no
  vault on the mailbox holds is stored unopenable at generation 0 and the reader
  says so; an entry not in the browser's format is held.
- **A waiting row lists nowhere.** No spam check, rule or folder has run on it,
  so it is in no view (Inbox, All Mail, Spam, labels, the IMAP folders) and no
  unread count until it is parsed and filed (`MailboxService::awaitingDeviceSql()`).
  The reader's waiting line says how many wait: every list read carries
  `fortress_pending` (the owner's own count, `MailboxFortressParse::pendingCount()`),
  and `MailboxFortress.showPending()` shows it and, with the vault open, starts
  the drain, so mail arriving while the page is open is opened then. An
  unopenable row (generation 0) still lists, so it can be deleted.
- When the mail vault opens, the reader drains waiting rows newest first
  (`mailbox/fortress_pending`): it opens the body, parses it (`mailbox_mime.js`,
  pinned by `mime_parser_gate.sh`), seals the fields and parts under the same DEK,
  and posts them as one bundle to `mailbox/fortress_parse_store`, which classifies
  spam from the relay's own headers. The first device to open a row parses it; a
  second post is a no-op.
- **Mail rules run on the device that parses.** Before the post, the device
  fetches the mailbox's enabled rules (`mailbox/device_rules {alias_id}`: each
  rule's criteria and whether it forwards, never its actions), matches them on
  the parsed plaintext (`mailbox_filter_match.js` in the browser, the same port
  in each phone app; `filter_match_cases.json` pins all of them to
  `InboundEmailFilter::matches()`), and posts the matching ids as
  `rule_matches`. The server checks each is an enabled rule in the row's scope
  (a stray id refuses the whole parse) and applies the rules' own actions in the
  parse's transaction, after the spam verdict (`InboundEmailFilter::
  applyDeviceMatches()`). A device picks among the owner's rules; it never
  names an action. A matched forward needs the message itself: the device posts
  the opened RFC 822 as `forward_raw`, and the server relays it after commit and
  keeps nothing.
- **"Also apply to existing mail"** walks end-to-end rows on each owner's device
  too: `requestApplyExisting()` stamps `ief_device_backlog_requested_time`, and each
  owner's place in that request is a row of `ifp_inbound_email_filter_device_progress`
  (rule, owner, request time, cursor, done — a domain-wide rule reaches several
  owners' mailboxes, and each needs a place of its own). `mailbox/rule_backlog` hands the device one
  rule and a page of the caller's own parsed rows past their cursor (sealed fields
  only), and `mailbox/rule_outcomes {rule_id, through_id, matched_ids}` applies the
  rule's actions to the rows the device matched (never a forward) and moves that
  owner's cursor; a `through_id` past the rows in reach is refused, and an empty
  page closes that owner's walk. Each place is written with one upsert. A matched id naming a
  rule of the row's own scope that was switched off after the device fetched the
  rules is skipped; one outside the scope refuses the parse. The browser runs it after the pending drain, whenever the mail
  vault opens (`MailboxFortress.drainRuleBacklog()`).
- The spam verdict reads the relay's scanner headers and the auth verdicts; the only
  relationship it can see is a reply to mail the user sent (noted at pull time from
  the Message-IDs the relay carries). There is no content for the corpus, and a
  correction on a Fortress row is never taught.
- **The relay pin.** The browser checks which key the relay seals to. The relay
  signs a statement per mailbox (`GET /relay/seal-target`, Ed25519 under its
  identity key, prefix `joinery-relay:seal-target:v1`); `mailbox/relay_seal_target`
  passes it through byte for byte. The browser verifies it against the relay
  identity pinned for the mailbox (`iea_relay_identity_pin`: the identity and a MAC
  under a key derived from the vault secret, so the server cannot make a pin the
  browser accepts) and checks the key named is one it derived itself from the
  secret it holds (a pending key counts only once opened through the root). The
  first check pins (trust on first use; each device also keeps its own record, so
  a pin deleted on the server is noticed). Each check sends a one-time challenge
  (`challenge`, 18 random bytes, base64url) that the relay (3.18 and later) signs
  into the statement as its last field, so an answer is good for the one check that
  asked for it and a kept answer cannot be shown again. An answer carrying no
  challenge, or another one, is refused as an old answer, however recent its
  `signed_at`; a relay older than 3.18 therefore alarms on every check until it is
  updated. A bad signature, another key, an old answer, a moved pin, or a new
  relay that fails the check stops with a dialog that says in plain words what
  happened and what to do, with both codes, and offers nothing to press but Close.
- **A new relay.** Every relay update re-images the relay, and the rebuilt relay
  has a new identity key; nothing the browser can see tells an honest rebuild from
  one the server built with its own code, so the owner decides. A new relay that
  signed this check's challenge and names this vault's key gives one popup for all
  of the owner's mailboxes it covers, with one **Trust the new relay** (one
  step-up, then a pin per mailbox). The popup marks what this device checked with
  ✓ and what the site reports with ⓘ "This site says…": the answer carries
  `update`, the server rollout that gave the relay its identity, which the relay
  row names (`mrl_sro_server_rollout_id`; `MailboxRelayPin::updateFor()`: who
  started it, when, its status). A done run
  gives "Your mail relay was updated" with the time it finished and who ran it, a
  run still going or failed gives "is being updated" / "update did not finish",
  and each says to trust it if you know of the update and to contact the site
  admin first if you do not. No such run gives "changed without an update", which
  says to contact the site admin and puts its Trust behind "I have checked with my
  admin". The site's account only picks the words. The popup shows the new relay's
  key; the code people compare (`MailboxRelayPin::fingerprint()`:
  SHA-256 over the raw public key, 16 bytes as hex in groups of four) is the
  relay's own and the one check outside the site: the relay writes it into
  `/etc/issue` (`provision_relay.sh`), so the provider's console shows it on the
  login screen. A browser that started the update (the note `relay_grant.js`
  writes once the page shows the run started, `joinery-relay-update:<relay id>`,
  good for a day and used up by the trust) gets its own ✓ line. When no update
  explains the change, the popup also says when this browser last saw the old
  relay answer as it should (`joinery-relay-pin-time:<alias id>`).
- **After an update, the Relay section** shows the new code and, for each viewer
  with mailboxes pinned to another relay (`MailboxRelayPin::trustBox()`), a box that
  links to their mail, where the popup trusts them all in one press, and says how
  many other people's mailboxes will ask their owners. A mailbox with no pin yet is
  not counted: its first check pins without asking. An admin with none of their own
  gets only the code and that count. The box's calm words ("You started this update
  from this browser") need that browser's note, which is written only for the person
  who started the run. Every popup tells the owner to ask "your site admin" for the
  code, never a name from the site's record. The dismissed run of a failed update
  is still the site's account.

**Phone apps.** The iOS and Android apps read, search, draft and reply to
Fortress mail. The phone is handed the mail key once from a computer — enrollment
bound to the app's own session key (`device_key_enroll`) — and keeps it behind its
biometric lock; it opens rows, parts and drafts itself (parts through signed URLs to
their ciphertext), parses relay-sealed mail and runs the mailbox's rules on it, and
judges mail on the person's own model. See `docs/mobile_apps.md` § Fortress mail,
drafts, search and notifications in the native mail modules.

### A sealing mailbox always has someone to seal to

A mailbox that seals encrypts to **exactly one holder**, and that holder must have a
vault. With neither, sealing has no key — and a message stored in plaintext on a
protected mailbox is the worst outcome available, because the read path dispatches on
the row's own `iem_content_sealed` column, so a row that lands plaintext renders
plaintext forever.

Two things hold the rule, and between them the bad state is unreachable rather than
repairable:

- **`InboundEmailMailboxGrant::sync_for_alias()`** refuses any change to a sealing
  mailbox that would leave other than one holder, or a holder without a vault. Every
  grant-writing surface goes through it — the alias editor, the combined mailbox editor,
  headless provisioning, the ceremony's inline fixes. The one write that does not is the
  user-delete cascade, so deleting the sole holder of a sealing mailbox is refused too,
  at the moment the deletion is attempted.
- **Store time declines rather than downgrades.** If a sealing mailbox somehow cannot
  produce a key, the message is not stored — and declining always means *try again
  later*, never a bounce: the Postfix pipe exits tempfail, the webhook answers 503, the
  IMAP feed leaves the message on the source and reports why it stopped, a Direct
  delivery is held with its parts, and the relay blob stays on the relay un-acked. Once
  the mailbox is repaired, the held mail flows in on its own.

The Setup tab's **Protected mail can be sealed** row
(`InboundEmailHealth::checkSealingMailboxHolders()`) names any mailbox in that state,
so it is seen well inside the shortest sender retry window rather than after it.

There is no sweep and no janitor: with the invariant enforced there is nothing to sweep.

**Automated mail on a domain with send protection** uses the subdomain pattern: put the
automated senders on `mail.<domain>` at Standard. Under the strict DMARC alignment the
Standard subdomain's keys cannot sign as the bare domain, so the split is safe by
construction.

### The locked-state surface contract

Logged in but locked is the state a Private user sees most often, so it is
defined once for every surface: **every surface shows cleartext metadata; every content
action becomes a one-tap unlock prompt, and the original action resumes after unlock
without re-navigation.** A sealed or relay-sealed pending row renders the neutral
placeholder `Sealed message` (`MailboxService::SEALED_PLACEHOLDER`) — never a visible
third state — while threading, unread, labels, folders, times, and sizes render
normally.

- **Web reader** (`mailbox_reader.js`) — `listThreads()`/`getThread()` carry a top-level
  `locked` flag; opening a sealed thread or searching sealed mail shows an inline
  *Unlock to read* button that runs the shared platform ceremony
  (`JoineryVaultLock`, [Sealed Vault § The lock chip](../../../docs/sealed_vault.md))
  and re-runs the original request. Explicit lock lives on the platform lock chip; the
  reader listens for the platform's `joinery:vault-locked` / `joinery:vault-unlocked`
  events, so a lock or unlock from the chip re-seals or reveals content in place.
- **Native `/api/v1`** — `mailbox/thread_list`, `mailbox/thread`, and `mailbox/mailboxes`
  return metadata plus `locked` (per-mailbox on the switcher, with each mailbox's
  `security_level` and `protection_addons`). Each conversation of `thread_list` and
  each message of `thread` also carries its own `locked`, true only where an unlock
  would open it: a damaged column shows the same placeholder and is not locked. A
  request on an app's session key reads Private mail only with the secret of the
  phone's own unlock window (`X-Joinery-Unlock`, `docs/sealed_vault.md` § A phone that
  opens the vault). Neither phone app sends one, so Private mail is locked there; it says so and opens the site's mail page in the browser
  (`docs/mobile_apps.md` § Private mail in the phone apps); `mailbox/send` returns `locked: true`
  instead of sending when a compose from a domain with send protection on has no open
  window (`MailboxLockedException`); `mailbox/thread_action`
  (mark/star/delete) is cleartext metadata and keeps working while locked.

### AI processing

Recipes read mail through the `query_model` tool (`InboundEmailMessage` is
`$ai_readable`, with sender/subject/body wrapped as untrusted input). The model's
read level is 10 (`$read_permission`), the reader's all-access level, so a chat
below it reads only the messages its account owns (its grant, its sealed
owner), as `docs/permissions.md` § The REST API and the AI chat says. A level-10
chat reads across users only with the reader's oversight confirmed: a second
factor confirmed in its browser session within the oversight window
(`MailboxViewer::withOversight()`, the same marker the reader checks); without it
the query is refused before any row is read, with the reader's words for what to
do. A recipe runs in no browser session, so it never reads mail across users: it
reads its owner's own mail, whoever owns it. On a protected
domain a locked row is **excluded** from AI results (never a placeholder) and stays
pending for post-unlock catch-up; `query_model` reports the excluded count so the model
knows the result set is partial. The LLM provider is a disclosure, not a level gate.

### Notifications (native contract)

The phone apps learn of new mail by polling: a background check the OS schedules
(iOS `BGAppRefreshTask`, Android `WorkManager`) compares each mailbox's
`newest_unread_id` from `mailboxes` with the highest id it last notified. A
notification names the mailbox; a Standard mailbox's also carries the newest row's
sender and subject, fetched with the session key. Private and Fortress name the mailbox
only: the session key opens no server window, and the Fortress key is not held in the
background. See `docs/mobile_apps.md` § Fortress mail, drafts, search and notifications
in the native mail modules.

## Encryption at rest

A mailbox seals when its **posture** says so — Private, resolved per
mailbox — *and* its **single owner** (the alias's one grantee — a shared or
catch-all mailbox is never sealed) holds a Sealed Vault (`docs/sealed_vault.md`, the
platform's per-user X-Wing key hierarchy and unlock window). Mail is the vault's first
consumer: it supplies its own AD row-binding convention and content, and reuses every
generic vault mechanism — key hierarchy, unlock window, the File decrypt hook, the
sealed-field model hook, rotation, revocation. See the [Passkeys](../../../docs/passkeys.md)
and [Account Security](../../../docs/account_security.md) docs for the sign-in and
unlock ceremonies themselves; this section covers only mail's own participation.

**What's sealed.** `InboundEmailRouter::storeMessage()` resolves the owner's vault
*before* the insert: a sealing row is written with **empty** content columns from the
start (`iem_sender` / `iem_subject` / `iem_body_plain` / `iem_body_html`), then a fresh
per-message DEK seals each field and the row is UPDATEd — no plaintext is ever written,
even transiently, and the insert + seal UPDATE run as **one DB transaction**, so no
empty-content row can ever survive a seal failure (a failed delivery tempfails and the
MTA's retry re-inserts from a clean slate instead of hitting the dedup constraint).
`iem_sealed_key` (the DEK, sealed to the owner's vault public key),
`iem_key_generation` (0 = never sealed), `iem_sealed_owner_user_id` (whose vault, recorded
at seal time — decryption resolves the owner from the row itself, so later grant or alias
changes can never strand sealed mail), and `iem_content_sealed` (true once the UPDATE
lands) mark the row. Attachments seal under the **same** DEK
(`InboundEmailRouter::extractAttachmentsToFiles()`), AD-bound to their MIME part id — no
chicken-and-egg with the manifest row's serial id, which doesn't exist yet at seal time —
and each manifest row records its own `ima_is_sealed`: sealed state is a per-file fact
about the stored bytes, never an inference from the message's flags. If attachment
extraction fails for a sealed mailbox, the whole raw is preserved **sealed** (one AEAD
blob under the same DEK, `iem_raw_sealed = true`, opened in-window by
`getRawMessage()`) with a section-pointer manifest — the same durability a plaintext
mailbox gets from the raw fallback, with nothing written in the clear.
A composed outbound row (`MailboxSender::storeOutboundRow()`) seals identically (same
one-transaction insert + seal), and also seals `iem_recipient` — an outbound row's
recipient list is real content (who you emailed; stored untruncated — the column is
`text`), unlike an inbound row's `iem_recipient`, which is the receiving alias address
(routing metadata, never sealed regardless of the row's sealed state). Standard-tier
mail (no vault) is unaffected: `iem_content_sealed` stays false and every column holds
plaintext, exactly as before this package.

**Who else it went to.** Every row also carries the message's **To and Cc lists**
in `iem_to` / `iem_cc`, sealed on every direction (a received message's other
recipients are as much the owner's content as the people they wrote to). Each
ingest path fills them from what it has — the parsed headers on the SMTP push and
relay paths, `$msg['headers']` on the IMAP-extracted path, the header part on
Joinery Direct, the typed lists on a composed row — through one parser,
`MailAddressList`, so the stored shape is the same whichever way the message
arrived: `"Ford, Tom" <tford@example.com>, "Beltran, Luis" <lubeltra@example.com>`
(names always quoted, addresses always in angle brackets, entries joined by
`, `; a reader that respects double quotes can split on commas without splitting
a name). An empty list is NULL. A row stored before the columns existed answers
from its retained `iem_raw_headers` at read time (`MailboxService::addressListsFor`,
parsed in memory, never written back); a row with neither answers `''`.

**Where replies go.** The message's **Reply-To** list is kept the same way, in
`iem_reply_to` (sealed like `iem_to`, filled on every ingest path through the same
parser, NULL when the message named none; an end-to-end message's browser parse
seals it as well). A row without it answers from its retained header block, as
above, so older mail honours Reply-To too; a locked one answers `''`. The reader
shows a **Reply-To:** line when it names someone other than the sender, and
**Reply** addresses it instead of the sender (a mailing list, the support address
behind a no-reply sender, the person who filled in a form); **Reply All** puts it
in To and copies everyone else the message named, minus the mailbox and the
sender. A Reply-To naming only the mailbox itself, or nothing that is an address,
is ignored, and Reply goes to the sender.

**Reading.** `InboundEmailMessage::$sealed_fields` + `decryptSealedField()` /
`decryptSealedFieldStatic()` are the Sealed Vault's generic model read hook: any
`$msg->get('iem_body_plain')` on a loaded model decrypts automatically when the owner's
window is open, and throws `VaultLockedException` when it isn't. `MailboxService`'s raw
SQL reads (`listThreads()`, `getThread()`) batch-decrypt through
`decryptSealedFieldStatic()` directly (mirroring
`plugins/joinery_ai/includes/ModelQueryExecutor.php`'s raw-row hook), catching a locked
vault into a `[locked - unlock your vault to view]` placeholder rather than an error.
Attachments decrypt through `InboundEmailMessage::openSealedAttachment()` — the one
opener, which dispatches over **two sealed shapes** and plaintext, in that order:

| Shape | Flag | Key | Opened by |
|---|---|---|---|
| Self-sealed `File` | `fil_content_sealed` on the `File` | the File's own DEK (`fil_sealed_key`), wrapped to the owner's vault | `DriveSealed::fileKey()` + `SealedFileContainer` |
| Message-DEK blob | `ima_is_sealed` on the manifest row | the owning message's DEK (`iem_sealed_key`) | `VaultCrypto::openField()` |

The two are never both set on one attachment. The self-sealed shape is the same
one Drive and every other consumer uses, and it is the only one that can be
**written without an open window** — sealing needs a public key, so a background
import can seal bytes onto protected mail with nobody signed in. That is what
makes byte adoption possible on a sealed mailbox at all. An attachment is sealed
only when its message is, so a plaintext message keeps plaintext bytes even on a
mailbox whose current policy would seal new mail.

Because a self-sealed attachment answers ranges, the plugin also declares a **streaming**
decryptor (`contracts.file_decrypt_stream`, `MailboxVaultHooks::openAttachmentStream()`)
which hands back a `DriveSealedStream`; it returns `null` for the other two shapes,
so they fall through to the whole-bytes hook. Resolving the key in `prepare()` is
what turns a closed vault into a clean `423` before any header is written, rather
than a `200` full of container bytes.

The opener is reached five ways, and every one of them goes through it rather than
inspecting a flag itself — which is what stops any of them handing back a sealed
container as a successful read: the generic `File` decrypt hook
(`MailboxVaultHooks::openAttachment()`, declared in `plugin.json` under
`contracts.file_decrypt`, called by `File::serve_from_path()` between
reading the on-disk ciphertext and streaming the response), the per-attachment download
endpoints (`includes/attachment_retrieval.php` opens explicitly after
`File::read_bytes()`, which bypasses the serve hook), a forward's re-attach path
(`MailboxSender::readOriginalPartBytes()`), the forward message synthesis
(`InboundEmailRouter`), and the unattended attachment digest
(`EmailAttachmentDigest`, a defensive catch that should never meet sealed bytes).
Each passes the `File` it already holds, purely to save a re-load — a caller that
does not still gets plaintext, because the opener resolves the `File` from the row.
A locked vault becomes a generic
`423 Locked` on the serve path and a clean "Unlock your vault" message on the download
endpoints — never a raw error or leaked ciphertext. The admin single-message
viewer (`admin_mailbox_message.php`) gates on the same key-possession rule as anyone
else — a permission-10 admin (including via login-as) with no open window for the
message's *owner* sees a `[locked]` placeholder, never real content; permission is not a
bypass.

**Vault hooks.** What the vault asks of mail is declared in `plugin.json` under
`contracts` and written in `plugins/mailbox/includes/MailboxVaultHooks.php`: the two
File decrypt hooks, the key-rotation re-seal, the window-close wipe, the window caps,
the `mail` scope's rotation listener and commit guard, and the eleven deferred-work
consumers, in the order they run. The models re-sealed the ordinary way
(`vault_reseal_model`) and the `mail` client re-seal (`vault_client_reseal`) are in
the manifest alone. No code runs to register any of it ([Sealed Vault](../../../docs/sealed_vault.md#registering-a-consumer)).

**Search.** A sealed mailbox's content columns are ciphertext, unsearchable in SQL.
`plugins/mailbox/includes/MailboxIndex.php` is a disposable, per-owner SQLite FTS5
index — sender, subject, both bodies, and attachment *filenames* (never attachment
contents) — held **only** in RAM, in the `mailfts` folder of the site's own `RamStore`
directory (`/dev/shm`, mode 0700, never touches disk in the clear, never shared with
another site of the same machine)
for the lifetime of the unlock window. The table is contentless (`content=''`) and
positionless (`detail=none`), keyed by the message id as its rowid: a search returns
ids and nothing else, so the text is never read back, and every query is single
tokens ANDed, so positions are never consulted — the working copy is about an eighth
of what storing both would cost (~105 MB for a 101k-message mailbox). `PRAGMA
user_version` carries `MailboxIndex::FORMAT`; a working copy or restored blob of any
other format fails to open and is rebuilt from the sealed rows, so a shape change is
one rebuild per owner, never a migration. `contentless_delete` needs SQLite 3.43+,
which the provisioning check `checkSearchIndexEngine()` verifies with the real DDL.

Folding is batched, checkpointed, and bounded
(`specs/mailbox_search_incremental_fold.md`): every id is delete-then-insert (so
re-folding is harmless), the high-water mark advances per completed batch, and
`fold()` takes an optional deadline plus a non-blocking per-user PostgreSQL
advisory lock (`MailboxIndex::FOLD_LOCK_CLASS`, the user id) so exactly one fold runs at a time — a second caller
searches what is already indexed and reports the backlog instead of contending. The
search request folds at most `MailboxService::SEARCH_FOLD_BUDGET_SECONDS`; a backlog
beyond that (a bulk import, a long-offline owner) drains in-window through the
`mailbox_fts_fold` deferred-work consumer, and until it catches up the response
carries `search_indexing: {remaining, total}` and the reader shows a non-blocking
"still indexing" banner. A failed SQLite write stops the pass with the mark at the
last contiguous success — the mark never advances past a message that is not actually
in the index.

A fold that completed or processed refolds re-seals and persists the working copy to
**one path per owner** — `{site root}/cache/mailfts/{uid}.bin`, sealed into
`{uid}.bin.tmp` and renamed over it (seal-after-fold; the bookkeeping — high-water
mark, blob coverage, sealed DEK — lives in `imi_inbound_mailbox_search_index`). One
name per owner is the storage invariant: a persist that fails anywhere leaves at most
that one temp file to overwrite next time, and a second copy has no name it could
take. `cache/` is in the backup engine's always-skipped set, so a regenerable
multi-megabyte file per owner never rides in an archive. A fold
mid-backlog persists every `PERSIST_MIN_ADVANCE` messages, so a window close costs at
most one chunk of re-folding rather than a per-slice rewrite of a multi-hundred-
megabyte blob. The blob records the mark it covers (`imi_blob_high_water`) and a
restore resets the live mark to it, so a blob that lags the mark can never open a
silent coverage gap. A fold that changed nothing persists nothing, so repeated
searches over unchanged mail never rewrite the blob. Sealing and
restoring stream path-to-path as a `SealedFileContainer` bound to the index's AD
(`VaultCrypto::sealFieldFile`/`openFieldFile`), so memory stays proportional to a
chunk — never to the mailbox — at any index size. A container cut short exactly at a
chunk boundary opens shorter rather than failing; the SQLite copy then fails to open
and is rebuilt. Missing, stale, corrupt, or in any other sealed shape → `rebuild()`
from the sealed message rows; the cache is never the source of truth. `InboundMailboxSearchIndex::sweepWorkingCopies()` is the
passive-close safety net for a working copy the wipe callback missed (an idle store
expiry, a PHP-FPM restart); it is declared as that class's `$retention_policy` and runs
in the daily retention sweep, so worst case a copy lingers until the next sweep.
Two things keep that invariant honest. `InboundMailboxSearchIndex::permanent_delete()`
removes the owner's file with their bookkeeping row, and the `usr_users` rule runs
through the model, so deleting a user takes their index with them.
`InboundMailboxSearchIndex::sweepPersistedIndexes()` — run by the same retention sweep
— removes an index whose bookkeeping row has gone and a temp file older than an hour.
`InboundMailboxSearchIndex::sweepLegacyBlobs()` — the same sweep again — reclaims an
index copy from when each persist uploaded a private File: bytes in the private upload
directory named `mailfts_{uid}_{token}.bin` that no File holds. A blob row with that
name that no File or file version references is released through `FileBlob::release()`
until it is reclaimed (bytes, local or bucket, and row); a file with that name that no
blob row or File names is unlinked. Anything younger than an hour, and anything a row
holds, is left alone.
The provisioning check `checkSearchIndexStorage()` is the count that says so out loud:
it fails naming any stray the sweep would take, any unheld File-era copy, and any
`fil_files` row carrying the search index's source, with what the indexes occupy. It is
declared `fleet_report`, so the node's hourly Plugin health report records it and a
management node shows it with the node's status, where a failure fails the node's health.

`MailboxService::listThreads()`'s `q` path consults the **viewer's** index for
whatever part of the scope the viewer holds a grant for — one mailbox or all of
them (`sealedIndexScope()`) — and unions those hits with the plain Postgres
`tsvector` search, which answers for the rest of the scope (another member's
unsealed mailbox under an all-access view, unmatched mail) and simply never
matches a sealed row's ciphertext — so its GIN index (`iem_fulltext_unsealed_idx`)
is partial on unsealed rows, and every full-text query carries the same predicate
(`MailboxService::FULLTEXT_INDEX_PREDICATE`) so the planner uses it. Locked surfaces as `search_locked` in the
response, not a silent empty result, and the Postgres half still runs so unsealed
hits show under the unlock prompt; a scope with no sealed content left needs no
unlock and no index.

The index covers **every stored message** in the owner's mailboxes — trashed ones
included, drafts excepted — and the **read scope decides what a search returns**: hits
are intersected with the caller's scope, so a mailbox search never surfaces trashed
mail and a Trash search finds it. One rule, in one place. The Inbox tab is not a
search scope: a query typed there covers All Mail — archived and sent included — and
the response carries `search_scope: 'all_mail'` so the reader labels the widening;
explicit scopes (Trash, Spam, Drafts, a label) bound their own searches. Coverage cannot be narrowed by
filtering the fold, because the high-water mark advances past every row a pass *saw*: a
row the fold skipped is skipped permanently, and a rebuild runs the same query. Pruning
follows the row's existence rather than a flag — `MailboxIndex::enqueueRefold()` queues
an id whose row is about to go, and the refold pass re-inserts only if the message is
still there. The queue also carries content that appears *behind* the mark: a
pending-parse row folds as a no-op (its content fields do not exist yet) and
`parsePendingMessage()` enqueues its refold when the fields land; and a mailbox a person
is newly given access to holds mail older than their mark, so saving the grant enqueues
all of it (`MailboxIndex::enqueueMailbox()`). Processed refolds
leave the queue only after a persist has carried them (or when no blob exists), so a
restore of an older blob can never revive a stale entry.

**Key rotation and window close.** Mail's re-seal (`MailboxVaultHooks::reseal()`) re-seals
every message on the generation being drained (`iem_key_generation =
old_key_generation` — the only generation the ceremony's old secret can open; idempotent,
so a retry skips already-flipped rows), purges the FTS blob (sealed under the
now-superseded key; the next unlock rebuilds it), and **throws** if any row failed —
per the vault's re-seal contract, so the ceremony never retires a generation whose mail
is still sealed to it. Its wipe (`MailboxVaultHooks::wipe()`) clears the `/dev/shm`
working copy on an explicit lock, a credential event, or `lockAll()` — the persisted
sealed blob is untouched, so the next unlock restores it without a rebuild.

**No sideways copies.** The inbound log viewer (`iel_inbound_email_logs`) never carries
subject or body — every write passes an empty subject, sender/recipient addresses are
logged as routing metadata only. Content-derived AI processing
(`plugins/joinery_ai/pipeline_jobs/EmailSecurityScanJob.php`) excludes sealed rows from
its candidate pool outright: it runs unattended with no unlock window, so a sealed
message is simply never a scan candidate, not a retried failure. Spam learning teaches
a sealed row's correction only inside its owner's window (`SpamLearning`), reading it
through the model and writing nothing but corpus counts and sender counters.

**Per-page cost.** The reader reads `iem_inbound_email_messages` by mailbox on every
page load — the Inbox list, the rail's unread badge, the per-mailbox totals — and the
message class declares two partial indexes for exactly those reads (live rows by
mailbox with the archived/read/spam/direction columns the queries filter on, and trashed
rows by mailbox). The queries are shaped to them: the Inbox filter is `iem_is_archived =
false` (the column is NOT NULL; `IS NOT TRUE` is not a btree operator), and totals and
unread are two queries so the totals run index-only. A page of threads opens only the
content it shows: the sender of every message, the subject/body/summary of the newest
per thread, and the HTML body only when the plain part yields no preview.

**Provisioning.** `ext-sqlite3` (with FTS5 compiled in) backs `MailboxIndex` and has no
fallback — without it, search on a sealed mailbox is simply unavailable (the reader
surfaces this, not a 500). `InboundEmailHealth::checkSearchIndexEngine()` verifies both
the extension and FTS5 support. The unlock window's own host-hardening facts (the RAM
store on tmpfs, swap, coredumps) are the vault's own `VaultHealth` check
(`includes/VaultHealth.php`), not repeated here.

### Mail that belongs to no mailbox

The catch-all accepts mail for addresses nobody created — `postmaster@`, a typo,
an address a spammer guessed. That mail is stored with no alias, so it has no
mailbox and therefore no mailbox owner.

On a sealing domain it seals to the **domain's owner**
(`ied_owner_usr_user_id`, the same person whose vault seals the domain's DKIM
key). It arrived for the domain, so the domain's owner is whose it is. One key
covers every such address, and no mailbox has to be created per address.

`InboundEmailMessage::sealOwnerUserId()` is the single answer to "whose key does
this message seal to", used by both delivery and the backlog pass so the two can
never disagree. The fallback applies **only** to mail with no mailbox: a mailbox
with no owner, or with several, still has no single key and stays unsealed until
an operator fixes the mailbox. Sealing one of those to the domain owner would
hand someone else's mail to a third party.

Two consequences worth knowing. Only the domain owner can read unmatched mail —
other all-access admins still see the rows but cannot decrypt them. And a domain
cannot sit at Private without an owner who holds a vault: the
protection ceremony makes it a required prerequisite, with an inline control for
the acting admin to claim ownership.

### Letting AI read a sealed domain's mail

The AI email features (triage, security scan, calendar extraction) cannot read
mail that is encrypted at rest unless the owner is signed in with their vault
open — and only while the domain allows it.

`ied_ai_processing_enabled` is the domain's switch. It is on by default and
makes the features available; nothing reads any mail until a member turns a
feature on for their own mailbox in the AI panel. It appears on the domain form
for Private and Fortress domains (at Standard the server already reads the
mail, so there is nothing to permit). On Private it lets the server read during
the owner's unlock window; on Fortress it lets the member's own browser send
the mail to the model they registered, and the server still never reads it.
Turning it back on for an existing domain requires a recent identity
confirmation; turning it off never does — withdrawing permission must not be
harder than giving it.

A mailbox sealed at a protection level of its own (a pulled-in mailbox set to
Private on its IMAP account's form, whatever its domain's level) has a switch
of its own, `iea_ai_processing_enabled`, under its protection choice on that
form. It is off until turned on, and the domain's switch does not reach it:
the domain's answer was given for the domain's mail, never for a mailbox
protected separately. Turning it on for an existing mailbox asks the same
identity confirmation. A mailbox inheriting its domain's level answers with
the domain's switch. `InboundEmailAlias::ai_processing_allowed()` is the one
rule (`ai_switch_is_own()` says which switch applies), and
`MailboxAliasConfig`'s level, sealed-at-rest and AI answers ask the mailbox,
so a sealed mailbox on a Standard domain needs its reader's window like any
other. How far the mail may travel stays the domain's consent, below.

With the switch off, the AI panel on the mailbox shows only its heading,
greyed; hovering it names the mail (the domain's, or the one mailbox) and says
the administrator turned AI off. For an operator who can change it
(`config:write`), clicking the heading opens the page where the switch is: the
domain's settings, or the mailbox's IMAP account form
(`MailboxAliasConfig::aiOffSwitch()`).

A second, separate answer — `ied_ai_processing_consent` — says how far the
domain's mail may travel to be read by a model: `local` (hardware the operator
controls), `trusted` (a vendor the operator has accepted), or `cloud`. It shows
at **every** security level, Standard included, because where mail is sent to
be read is a different question from whether it is sealed on disk: a stranger's
message leaving the box for a hosted API is exactly what the setting refuses.
It starts at `local`, loosening it needs the same identity confirmation, and a
recipe that would need more than the domain allows is refused with a message
naming this page.

With the switch off, saving a recipe pointed at a mailbox on that domain is refused, and
the message names the domain and the setting. The refusal happens at save time
rather than at run time, so the failure mode is an explanation rather than a
recipe that silently does nothing.

What it buys, stated plainly: with it on and a feature turned on, the server
reads a Private domain's mail during an unlock window and sends it to the
configured model host. Overnight
processing remains impossible on a sealed domain — summaries appear shortly
after the owner opens their mail, never before they arrive.

### AI on Fortress mail: the person's browser and their own model

A Fortress mailbox is one the server cannot read, so the AI recipes bound to
it (`email_triage`, `email_security_scan`) never run on the server: the
candidate query excludes browser-sealed rows and every server reader refuses
them (`fortress_server_readers_test.php`). The person's browser does the
judging, against a model they name, after the one unlock — the way search
works on Fortress mail. The server pages the work, stores the sealed results
and records that an item was done. Person-facing setup notes are in
[Using your own model](using_your_own_model.md).

**Where the model answers.** `MailboxDeviceAiHost` (`mdh_mailbox_device_ai_hosts`,
one row per user) holds the origin of the model's base URL, in the clear.
`mailbox/device_ai_host {origin}` sets or changes it under a fresh step-up
(the gate `vault_client_add_wrapping` uses, refusal `requires_stepup`);
removing it, or re-saving the same origin, asks nothing. `normalizeOrigin()`
keeps scheme, host and port only, and accepts plain http only for `localhost`
and private or tailnet IP literals (`hostIsPrivate()`: 10/8, 172.16/12,
192.168/16, 100.64/10, 127/8, ::1, fc00::/7); a hostname over plain http is
refused. The Email settings page (`/profile/mailbox/settings#your-model`,
the settings half of `mailbox_device_ai.js`) takes the address, the key and the model
name in one form, opened by *Enter a different model* (the site's own model,
when offered, is the primary button): the address's origin goes to the
server, the path, key and model stay in the browser. The mailbox page
adds exactly that origin to its `connect-src`
(`$page->allow_connect_origin()`, `PublicPageBase::csp_policy($extra_connect)`),
so the page can reach that host and no other; `csp_header_test` pins the
shape with and without a registered origin.

**The site's own model, offered.** `MailboxDeviceAi::siteModel($operator)`
names the joinery_ai local provider (`joinery_ai_local_base_url`, and
`joinery_ai_local_offer_model`: the chat default when that server lists it, else
the first local model chat offers) when a browser could call it: the host is a private
or tailnet IP literal — never loopback, which is the server's own machine —
and no `joinery_ai_local_api_key` is set, since the platform's keys never
reach a browser. The settings page hands it to the script as `site_model`
({origin, path, model, host, operator}), shows *Use this site's model*
whenever the registered origin is not already the site's, and starts the
form filled with it when the site's origin is registered and no model is
saved in this browser (`siteOffer()`). The click registers the origin like
any other (`MailboxDeviceAi.registerOrigin()`: the step-up, the CSP pin) and
saves the path and model in this browser. The offer tells a
member (`operator` false) that the operator runs that machine and could see
mail sent to it; the Fortress promise is not loosened by the platform, only
by a choice the person makes with that said.

**What stays in the browser.** `localStorage` `jy_device_ai:{user_id}` holds
`{origin, path, key, model}`; an entry with a key in it is named
`jy_key:jy_device_ai:{user_id}`. Every sign-out page loads
`assets/js/signed-out.js`, which deletes each entry whose name starts with
`jy_key:`, and Remove deletes this one (`MailboxDeviceAi.store()`). A saved entry for a different origin is not used
against the registered one. The platform's own provider keys never reach a
browser.

**Test, in Email settings.** The settings page names the registered origin
in its CSP like the mail page, and *Test* (beside the registered address) sends the model saved in
this browser what a real judgement sends: it posts
`mailbox/device_ai_test_prompt {mailbox}` (the caller's scan recipe's system
blocks, else the default, plus a made-up 4096-character digest — never real
mail) to `{origin}{path}/chat/completions` and names the gate that stopped a
call: the browser's Local Network Access permission (`prompt` or `denied`), a
CORS refusal (Ollama's origins line), a bad key (a "no such model" answer is
checked against `GET {base}/models`: 401/403 there means the key), a missing
model, or a context overflow shown verbatim. Saving a new key or model for
the origin already registered changes only this browser and asks for no
step-up; a new origin does. With an origin registered and no model saved in
this browser, the form opens on its own.

**The panel section.** `mailbox_device_ai.js` builds "Your AI, your model" and
the mail page docks it in the AI panel as its `hostSection`. It is hidden
unless the open mailbox is Fortress, and empty while all is well. It speaks
only when the person has something to do, one line each with the fix: a
device recipe on for the mailbox and no model in this browser (a link to
Email settings); the drain stopped by the model or a failed pass, with
*Check again*, which lets the drain start over (an unreachable model is named
by the same gates Test names, the browser's Local Network Access permission
first); a consent refusal; or a model graded below a bound
recipe's `min_tier` (`gradeModel()` grades the name as `AiEndpointRegistry`
does: the reference list's globs, else the size its tag announces). The
queue itself is a job in flight: `deviceQueues()` counts each enabled device
recipe's unjudged messages (`pendingCount()`, the same WHERE the drain pages)
and `AiPanelService::jobs()` lists each, with its `recipe_id`, so the
recipe's row in the panel shows "N to go" under it, counted in the panel's
job number, once a model is registered. The API's recipe cards still carry
the device's own history as `last_run` — "Last judged on your device N
minutes ago" (`MailboxDeviceAi::lastJudgedOnDevice()`, the newest device log
row, the ones with no run id), or "Runs on your device while this mailbox is
open; nothing judged yet" (`runsOnDeviceFor()`).

**Consent.** `MailboxDeviceAi::originTrust()` classes the registered origin as
`local` (a private host, or a `.ts.net` name over https), `trusted` (the host of `joinery_ai_fireworks_base_url`)
or `cloud`, and `consentRefusal()` compares it with the domain's
`processingConsent()`. The panel shows the refusal; `entries()` pages nothing
the domain forbids, and nothing when no origin is registered; the verdict
write re-checks it.

**The server's half** is `MailboxDeviceAi`, behind four actions, each
authorised the same way (`authorize()`: the recipe is the caller's own and
`deviceCapable()`; the row is the caller's, sealed to the `mail` vault
(`v2.edgeseal.mail.`, never a lowered row's `v2.edgeseal.user.`), and on a
mailbox the recipe covers):

- `mailbox/ai_device_recipes {mailbox}` — the caller's device-capable
  recipes on that mailbox, each with the **full** `system_blocks` of
  `PipelineRunner::buildSystem()` (judge framing, date, prompt, output
  instruction, untrusted-input block) under a fresh nonce, the
  `verdict_descriptor`, `max_tokens` (4096), `min_tier` and the
  `reasoning_effort` a server run would send (the recipe's thinking level,
  `off` as `none`; `MailboxDeviceAi::reasoningEffort()`), so a device run
  judges with exactly the words and the same reasoning control a server run
  would. The device budget is a quarter of the server's, so an answer spent
  entirely on reasoning (empty content, `finish_reason` `length`) is asked
  again once with `reasoning_effort` `none` before anything is recorded; the
  Test button always sends `none`, since it asks only whether the model can
  be reached and answers.
- `mailbox/device_ai_entries {recipe_id, alias_id?, before_id?}` — 100
  unjudged Fortress rows per page, newest first by id cursor, with the same
  filters as `EmailJobCandidates` (live, not spam, inbound only, parsed,
  unread, lookback) and no `aip_recipe_item_log` row for the recipe. Each
  entry carries its clear authentication results and its sealed columns
  (`ENTRY_COLUMNS`: sender, subject, bodies, raw headers, attachment manifest,
  recipient) inside `sealed` with the row's `sealed_dek`, so one judgement
  never fetches a thread.
- `mailbox/device_ai_verdict {id, recipe_id, fields, danger_score?}` — writes
  the sealed fields through `SystemBase::acceptBrowserSealedFields()`, the
  clear `iem_ai_danger_score` and `iem_ai_scan_time` (the server's clock) for
  the scan, and the recipe's `done` log row, in one transaction. The log
  insert runs first, `ON CONFLICT DO NOTHING`, so a second tab's late post
  writes nothing; the one exception is a `done` replacing an `error` (on
  demand is how such a message is judged again).
- `mailbox/ai_device_record {recipe_id, item_key}` — records `error` only,
  for an answer the model gave that failed validation after the retry. A
  transport failure records nothing, so the item is offered again next time.

**The browser's half.** `assets/js/email-digest.js` ports
`EmailSecurityDigest` and `EmailAttachmentDigest` (headers from the opened
`iem_raw_headers`, `AUTHENTICATION` from the clear results, `URLS FOUND`,
`BODY` and every other part at the same greatest lengths, `ATTACHMENTS` from the
manifest's metadata);
`device_ai_digest_parity_test.php` requires byte-equal output against
`EmailSecurityDigest::buildFromColumns()` and
`EmailAttachmentDigest::buildFromManifest()`. `assets/js/verdict-check.js`
ports the envelope wrap and marker neutralising under the issued nonce, the
one retry with the validator's error, the `<think>` strip, the
first-balanced-JSON extract, descriptor coercion and each job's
`validateVerdict()`. `MailboxFortress.judgeEntry(entry, recipe, endpoint)`
opens the entry, digests, calls the model, validates, seals the verdict under
the row's DEK with the AD `mail:{id}:{field}`, and posts it; a lock epoch
taken at the start is re-checked before the post, so a vault lock mid-call
drops the item. The drain in `mailbox_device_ai.js` runs while the mailbox
is open, the vault unlocked and the tab visible, in the one tab holding the
Web Lock `jy-device-ai-drain`, newest first, 200 items per page load ("200
judged; more next time"), pausing on lock and page hide. `messageActions(m)`
is the Summarize / Scan now bar `mailbox_reader.js` appends under an opened
Fortress message: the same one-item path, with a fresh nonce fetched per
run, and the result shown at once.

**What is stored.** `iem_ai_summary` holds the bare summary string, sealed;
`iem_ai_scan` the JSON `{verdict, red_flags, summary, model, recipe_id}`,
sealed, with the score kept out of it — the shape `recordVerdict()` writes
for Private mail, so every row decodes the same way. Both are
`$browser_appendable_fields`. The list and thread carry them (and
`iem_raw_headers`) in `sealed` for `MailboxFortress` to open, with the clear
score and time beside them; the danger banner says "judged by <model>"; the
summary carries no model. The setup check's row `address.device_ai` is INFO
and device-independent, since the server cannot see a browser's settings.

**Tests.** `tests/vault/accept_browser_sealed_fields_test.php` (db);
`plugins/mailbox/tests/fortress_device_ai_test.php`, `device_ai_host_test.php`,
`device_ai_panel_test.php`, `device_ai_digest_parity_test.php` and
`device_ai_drain_test.php` (the browser side under the harness's stub model:
the request shape, the wrap, the retry, a sealed verdict opening to what the
model said, a lock mid-call dropping the post, `error` after two invalid
answers, a 401 stopping with nothing recorded, an opened message becoming a
queue entry); `fortress_server_readers_test.php` stays green.

### Parsing the backlog

Mail sealed at the relay that arrived while the owner was logged out is stored unparsed.
`DeferredIngest` turns it into readable fields, and is registered as a
[deferred-work consumer](../../../docs/sealed_vault.md#deferred-work-in-the-window),
so the backlog drains wherever the owner is on the site with their vault open —
not only when they open the mailbox. It parses newest first, so the most recent
mail becomes readable first, and because the AI jobs skip unparsed mail and also
take the newest first, the two never work against each other. A message whose parse
failed comes after those not tried yet, so mail that cannot be parsed never fills a
pass while other mail waits.

The mailbox list never parses. One parse includes the spam scan, which can wait
seconds on the scanner's network lookups, so a list that parsed first would hold
the whole mailbox back behind the night's mail. The list shows a pending row with
the sealed placeholder and answers `parsing: true` while the viewer's open window
has mail waiting; the reader then starts a foreground drain
(`JoineryVaultPresence.drainNow()`, past the beacon's quiet period, in short slices) and re-reads
the list each time a drain reports `mailbox_parse` done
(`joinery:vault-work-done`). Opening a thread parses that thread's pending rows
first (`DeferredIngest::parseMessages`), so the mail someone clicks is readable
when it shows. Each parse holds a per-message advisory lock and re-reads the row
under it, so the drain, a thread open and a second tab never parse one message
twice.

## Outbound send protection

Encryption at rest protects *reading* stored mail while locked; outbound send
protection protects the *sending identity*. A domain flagged
`ied_is_protected_identity` is a **protected sending identity**: while no unlock
window is open, no credential on the box can produce a DMARC-passing message with
a `From:` header at that domain. The enforcement point is other people's mail
servers applying the domain's published DMARC policy — infrastructure a
compromised (even root) box does not control.

**The invariant holds by closing every ambient send path:**

- **Sealed DKIM key, signed in-app.** The domain's DKIM private key is generated
  in-session, sealed to the owner's vault public key (`ied_dkim_sealed_key`, a
  `v2.seal.` envelope — the same one message DEKs use), and stored in the
  database. The plaintext never touches disk and is never given to rspamd. At
  compose time, inside an unlock window, `MailboxDkimSigner::resolveFor()` unwraps
  it and PHPMailer signs with it as an in-memory string (`DKIM_private_string`),
  zeroized (`sodium_memzero`) as soon as the send returns. Core send code names
  no mailbox symbol: `SmtpProvider` and `EmailSender` read two methods the
  plugin declares for `MailIdentityGuard` in `plugin.json` (`contracts.mail_identity`: a protected-domain
  predicate and the DKIM signer resolver, memoized per request). A locked window
  makes the resolver throw, and the compose path prompts a one-tap unlock rather
  than sending unsigned.
- **Protected compose submits through the box's own SMTP transport.** A hosted
  alias on a protected domain resolves an `SmtpProvider` on the forwarding SMTP
  coordinates (`OutboundTransport::forHostedAlias()`), never the ambient
  platform provider — that transport is where the in-app signer runs, and the
  injected transport is what marks the send as the session-gated compose path.
  DMARC acceptance rides the strict-aligned DKIM signature alone; the domain's
  SPF excludes the box by design.
- **Box out of SPF; strict alignment.** The protected domain's SPF (`v=spf1
  -all`) does not authorize the box, and its DMARC is `p=reject; aspf=s; adkim=s`.
  Strict alignment is load-bearing: it stops the box-authorizing forwarding
  subdomain from aligning the bare domain.
- **SRS envelope on the forwarding subdomain.** Alias forwarding runs while
  logged out, so its SRS envelope leaves from `ied_forwarding_subdomain` —
  strictly per-domain, always a subdomain of the protected domain (e.g.
  `fwd.<domain>`), set on the Protect page. Its SPF authorizes whatever sends
  the forwarded message with that envelope (below) and its MX points back at the
  box, or at the relay in front of it (Postfix accepts it via the pgsql domain map), so
  forwarded mail passes SPF and delivery-failure notices (DSNs to the SRS
  envelope) route back to the router. The forwarded message's `From:` is the
  original sender's own domain, so forwarding never needs the user's identity.
  Who sends decides the SPF (`InboundEmailSetupCheck::forwardingSpfPlan()`). Where
  the box is the mail server it is the box, plus the forwarding provider's terms.
  Behind a relay, or in a site container, it is the email service alone, because a
  relay sends nothing: an SMTP service is named by its own terms; Mailgun and
  Amazon SES send with a return address of their own, so the subdomain needs no
  SPF record; a service whose addresses are not known here gets a note and no record.
  The SRS bounce notification sends from the platform's default identity — the
  one the ambient provider is verified for — so the notice itself is
  deliverable.
- **Ambient senders refused.** `EmailSender::send()` refuses any transactional
  (no injected transport) send from a protected From-domain; only the
  session-gated mailbox compose path (which injects a transport) may send as the
  identity.

**rspamd keeps checking arriving mail, and stops signing for the domain.**
`provision_dkim.sh --remove <domain>` destroys the domain's on-disk key (a
resting key is a resting send capability) and takes it off rspamd's list of
signing domains, leaving the in-app per-send signer as the sole signer.
Inbound verification is unaffected.

**Setup verification inverts for a protected domain.** The Setup tab checks that
SPF *excludes* the box, DMARC is strict, the published DKIM record matches the
sealed key's public half (`ied_dkim_public_dns`, cleartext so it verifies while
locked), the forwarding subdomain's SPF authorizes whatever sends its mail and its
MX resolves to the box or its relay, and the domain is not relay-provider-verified. These are REQUIRED, so
`InboundEmailHealth` gates on them and activation blocks until the whole shape —
forwarding subdomain included — is published. One assembly
(`InboundEmailSetupCheck::protectedShapeResults()`) feeds both the Setup tab and
the ceremony's pre-activation verify, so they can never disagree.

**Send protection is the *Only send while I'm signed in* add-on, and it has two
states.** Asked for (`ied_send_lock_requested`) and finished
(`ied_is_protected_identity`). A Private domain that never asked is finished as it
is; nothing nags it. Switching the add-on on in the domain editor records the
request and seals a DKIM key (`mailbox_protect_seal_new_key()`, when the owner is
unambiguous), defaulting `ied_forwarding_subdomain` to `fwd.<domain>`. **A domain
that asked and has not finished** is one anyone can still impersonate, and the raise
receipt (*one step left*), the `domain.send_protection` check row and the Accounts
hint (`send_lock_outstanding()`) all say so. That row is REQUIRED, so an unfinished
lock reads `attention`. Switching the add-on off runs the one deactivation path,
`mailbox_protect_lift()`, which clears both flags and takes the strict records down.

Unfinished is a **transit** state, never a resting one. It cannot be made
simultaneous with the switch — finishing needs published DNS and a vault unlock —
so the interface declares the lock in progress rather than pretending either that
it is done or that the remaining step is optional.

The guided box carries a single *Finish Only send while I'm signed in* entry for a
domain that asked, gated on the domain's MX being where it should be (and, with Seal
at the relay on, on the relay being live) — offering the sending half before mail is
arriving would ask an operator to finish what has not started — and it disappears the
moment protection is on.

The cost is real and is stated where the offer is made: every interactive send
needs an unlock, and automated mail must move to a Standard subdomain. Those are
reasons not to switch the add-on on, not reasons to leave it half-on.

**Send protection has no page of its own — the Setup tab's Sending identity box
is its whole surface.** `includes/protect_identity.php` owns the state transitions
and nothing else; `mailbox_protect_handle_action()` runs any `protect_*` action
posted to Setup and redirects back to the focused domain with a flash. The
*Sending identity* box holds the entire arc: who the signing key belongs to (asked
when the raise could not guess, and changeable until protection is on), what send
protection buys and what it costs, the publish step, the pre-flight verification,
the switch, and afterwards the lifecycle (replace the key, switch over, cancel,
turn off, and the return address behind a disclosure). It leads the page while it
is the task — the ceremony is open, or the owner is still to be chosen — and sits
at the foot of the focused domain's setup otherwise; either way it carries the
`#sending-identity` anchor. Making the key carries `protect_setup`, so the next
step opens at once. The domain editor only states who owns the key and links
here; saving the editor with the sending lock switched on lands here too, and the
`domain.send_protection` row's fix links to the same place. All three take the
address from `InboundEmailDomain::send_protection_setup_url()`: the ceremony,
opened, once the key exists, and the `#sending-identity` box while the owner is
still to be chosen.

The ceremony opens on an explicit gesture (`?protect_setup=1`). Only inside it
does `dnsPlan($domain, true)` prescribe the protected shape; the DNS records and
the verification are not re-rendered anywhere else, and `protectedShapeResults()`
remains the single assembly.

**Ordering is load-bearing: no step may cause silent rejection.** Publishing the
strict records first tells the world to reject anything the sealed key did not
sign, while the sealed key is signing nothing — so mail leaves, the provider
accepts it, and the recipient discards it with no bounce anyone sees. The order
is therefore:

1. **Publish the DKIM record.** Changes nothing; asks nobody to reject anything.
2. **Start signing** — `protect_activate`, gated by `signingReadinessChecks()`
   (the sealed key's record plus the forwarding subdomain) and a vault unlock.
   DNS is still ambient, so mail passes on either signature. The cost lands here
   as a *visible* refusal: a locked vault stops the send with a message.
3. **Publish the strict SPF and DMARC.** The signature they demand is already on
   every message.

This is why `protectedShapeApplies()` branches on the enforcement flag: the flag
means *signing*, and the strict shape is prescribed exactly once signing is live.

**`domain.send_protection` reports the whole state in one row** — finished
(PASS); not signing (FAIL, the requested lock is unfinished); signing without the strict
records (WARN, forgeries not rejected yet); and strict records without signing
(FAIL), which is not a gap but an outage: the domain is rejecting its own mail.
That last state also shows for a domain whose lock is off, as long as it still
holds a sealed key, publishes the strict records and has no ordinary signature
known to work; its link opens the DNS difference. A lookup that failed is never a
reason to say it.

**Lifting protection does not strand the DNS.** `protect_disable` clears the
flag and then computes the ambient shape, because leaving the strict records up
drops the domain into that fourth state. DNS credentials are ephemeral, so
nothing writes them in the background: the operator — who has just pressed the
button — is told exactly which records must change and is landed on the publish
diff, and the check row holds at FAIL until they do. The confirm states every
consequence first, including that this server, and anyone who breaks into it,
can send as the domain again.

**The old on-disk signing key is a checked state, not a remembered command.**
Send protection means only the domain's sealed key should be able to sign as it —
but an ordinary signing key at `/etc/rspamd/dkim/<domain>/` can still
sign for that domain with no vault and no unlock involved. Nothing destroys it on
its own. So for a domain with send protection on, `domain.local_signing_key`
(RECOMMENDED/WARN) reports that the key is still there and says what it means, and
keeps reporting it until it is gone.

Beside the row is a **Destroy the old signing key** action, gated on send
protection being on **and** every required row of the protected shape passing. It
has root run a fixed-verb helper — `/usr/local/sbin/joinery-dkim-remove
<domain>`, installed by `provision_relay_main.sh` and asked for through the
site's root request queue (`RootRequest::helper()`), the
domain validated against the registered set on both sides, and a `DKIM_REMOVED`
marker the caller demands — then confirms the file is actually gone before
reporting success. Where the helper is not installed the row falls back to the
manual `provision_dkim.sh --remove` command. **It never runs automatically**:
deleting key material is irreversible from a browser, so it happens because a
person pressed it.

**Switching send protection off puts a key back.** Once the sealed key stops
signing, the domain's ordinary key signs again, so where it was destroyed
`mailbox_protect_lift()` makes a fresh one through the sibling helper —
`/usr/local/sbin/joinery-dkim-add <domain>`, asked for the same way, which writes `mail.private` and `mail.txt` in the layout `provision_dkim.sh`
uses, keeps a key already there, and answers `DKIM_ADDED`. The DNS plan then
prescribes its `mail._domainkey` record and the switch-off lands on the DNS
difference. Where the helper is not installed, the switch-off message names the
`provision_dkim.sh <domain>` command instead.

**Every box with a mail server has the add helper.** The mail installer
(`install_email.sh`) runs `provision_relay_main.sh --dkim-add-only`, which
installs `joinery-dkim-add` alone; a site with a relay, or whose own listener is
recorded as decommissioned, gets it with the other two helpers (`relay_helper_set`). The web user holds no sudo rule for any of them. The helper
only adds: a key already there is kept, so the
site can neither remove nor replace one through it. Its callers are the
switch-off above, the DKIM row's **Make a signing key**, and
`utils/managed_domain_prepare.php`, which runs as the web user and makes a
managed domain's key this way.
The same helper backs the DKIM row of an ordinary domain with no key on disk:
where it is installed the row offers **Make a signing key** (`make_local_key`,
refused for a protected domain, whose sealed key signs); elsewhere it shows the
`provision_dkim.sh <domain>` command.

**Proof of presence sits on enforcement, not on key creation.** Sealing needs
only the owner's vault public key, and a key that exists publishes nothing and
changes no mail, so `generate` and `rotate` run without an unlock window.
`activate` and `activate_rotation` require one: those decide what the rest of
the world will accept as this domain.

The **Setup tab is that ceremony's parent surface**. Its *Still to set up* box
lists what a Private domain cannot be complete without — the vault, under Seal at
the relay the relay, and once those are in place a requested sending lock's
*Finish* step —
and the ceremony page's breadcrumb and footer link return there. The box carries
outstanding work only and does not render at all when there is none. Switching the sending lock on lands on
Setup focused on that domain, not on the ceremony. The ceremony keeps its own
page rather than becoming a Setup card because it holds destructive actions
(rotate, disable, re-generate) that do not belong on a diagnostics surface.

Setup focuses either a mailbox (`?alias_id=`) or, for a domain that has no
mailbox yet, the domain itself (`?domain_id=`) — a domain is registered before
its first address, and all of this setup is domain-level, so the domain state
renders the guided steps and the DNS publish box and skips the per-address
checks. The picker lists a domain only while it has no enabled alias; once one
exists the mailbox entry reaches the same guidance.

**Rotation is staged.** On an enforced domain, *Rotate key* seals a fresh key
under the next selector (`mailk{n}`) into the pending columns
(`ied_dkim_pending_*`) while the live key keeps signing; *Verify & cut over*
swaps pending → live only after the pending selector's published DNS record
matches, and *Cancel rotation* abandons the staged key. The live key is never
overwritten or destroyed until its replacement is proven in DNS. A vault key
rotation re-seals the DKIM keys — live and pending — alongside the message DEKs
(`MailboxVaultHooks::reseal()`), for every protected-domain owner regardless
of mailbox grants, on the same fail-loud contract. The same callback moves mail still waiting to be
parsed (`iem_pending_parse`: the relay sealed it whole to the owner's key, Seal at
the relay): each blob the old key opens is sealed to the new key with a
compare-and-swap, since it records no generation for the per-generation pass to
find. A waiting blob sealed to a key since retired is moved to the
current key through the vault's retired keys and parsed; one nothing opens is left
quietly rather than retried on every page ([Sealed Vault § Key rotation](../../../docs/sealed_vault.md)).

**Automated mail** (lists, receipts, notifications) that must run around the clock
lives on a dedicated **non-protected** sending subdomain (e.g. `mail.<domain>`),
signed ambiently by `provision_dkim.sh` as usual. Under the bare domain's
`adkim=s` that subdomain's key can never sign as the bare domain, so a locked box
can send as `list@mail.<domain>` but never as `you@<domain>`.

## Hardened ingest relay

A deployment runs one of three receive topologies:

- **Colocated** (the default, the cost floor): the MTA stack runs on the Joinery
  box itself, exactly as `install_email.sh` builds it. Zero extra infrastructure.
- **Relay-fronted, self-hosted**: a minimal, hardened, disposable VPS at
  the public MX fronts every hosted domain. It buys a hidden origin, edge-sealed
  ingest, and a shrunken main box.
- **Relay-fronted, hosted fleet slot**: the same relay stack, run by the
  platform operator as a shared fleet. The deployment enrolls for a slot,
  points its domains' MX at a per-tenant hostname, and gets the same
  edge-sealed ingest and hidden origin with zero extra infrastructure. See
  [Hosted relay fleet](#hosted-relay-fleet).

The relay runs Postfix + verify milters + a small Go sealing binary, and
nothing else — no PHP, no database, no web, no application. It accepts mail,
verifies it, **seals it to the recipient's public key at the moment of
acceptance**, and spools ciphertext. Each tenant's plane pulls its own sealed
blobs. Its own IP appears in no mail DNS.

A relay is **a relay without a shell** (`provision_relay.sh`,
`specs/relay_without_a_shell.md`):

- Postfix on 25 and the sealer binary's `relay-serve` mode on 443 (and, from
  relay 3.11, on 993 and 465 for the mail apps pass-through below), and no
  other way in — no sshd, no
  tunnel, no tenant Unix accounts, no sudoers rules, and no credential held
  by the platform. It is born configured by its provider's first-boot
  user-data (`provisioning/relay_first_boot.sh`, rendered by the plane), fetches
  the release's support bundle from the plane, builds itself, generates an
  Ed25519 identity whose SPKI fingerprint the plane pins, and reports in over
  HTTPS. From then on the plane reaches it only through the signed `/relay/`
  API (`RelayProtocol`): spool listing, fetch and ack, fragment push with the
  merge verdict in the response, the health ping, Direct egress, and the
  operator-signed tenant routes. Every operation on the machine is a provider
  act: **create**, and **update** (drain the spool through the API, then
  re-image the same instance from the current bundle). The row carries
  `mrl_identity_fingerprint`, and that column is the switch: `RelayClient`
  (one pinned curl handle, `CURLOPT_PINNEDPUBLICKEY`, every request signed
  with the deployment's **relay client identity**, `RelayClientIdentity`, an
  Ed25519 key sealed at rest like a Direct identity) serves the spool pull, the
  map push, the health ping and Direct egress for such a row. A failure is
  classed - refused, unreachable, timeout, pin mismatch, signature refused -
  and the class is recorded on the row (`mrl_last_health_failure`) because it
  is the diagnosis. A hosted slot whose shard was updated, replaced or
  changed sees a pin mismatch, a refused signature or no answer; it re-fetches
  its coordinates from the fleet once in the request, retries on the same pull
  when they differ, and sends its address map to the new shard on the next
  push (`MailboxRelay::withApi()`, `FleetClient::applyCoordinates()`).

  **Birth.** A relay is a [server rollout](../../../docs/server_rollouts.md)
  payload (`RelayRolloutPayload`, key `relay`; a fleet shard is
  `RelayShardRolloutPayload`, key `relay_shard`). The rollout renders
  `relay_first_boot.sh` with the plane URL, a one-time run token, the bundle's
  and the agent kit's sha256 and the deployment's client public key, and hands
  it to the provider as its first boot. The relay fetches the run's own copy of
  the bundle (`GET /api/v1/rollout/bundle`), builds itself, has the sealer sign
  a birth report and posts it (`POST /api/v1/rollout/born`), the token in
  `X-Joinery-Rollout-Token` from a root-only header file; a boot that stops
  posts the end of its log (`POST /api/v1/rollout/failed`). The plane believes
  the report only when the token is live and unspent and the report names AND
  arrives from an address the provider gave (the rollout's checks), and its
  signature verifies against the identity key it carries and a pinned ping to
  that address answers (the payload's `verifyReport()`); then the row is
  written, the map push is the gate, reverse DNS is requested and the run is
  done (`RelayRolloutPayload::complete()`).
- **A relay row with no identity pin** cannot be reached: it predates the
  relay API, every consumer reports it as such (`no_identity`), and the remedy
  is to create a new relay and delete the row.

**It also serves Joinery Direct** for its tenants, from the same binary. On a
relay-fronted deployment the relay has to: an SRV record pointing at the origin box would
advertise the address the relay exists to conceal. It terminates the public
endpoint on 443 (with an ACME certificate obtained in-process — still no web
server), writes verified deliveries into the same spool as `.direct` entries,
and proxies a tenant's box-signed egress request so it leaves from the relay's
address. The relay authenticates and never signs; the box authorizes at
unlock. See [Joinery Direct](../../../docs/joinery_direct.md).

**The relay stack is tenancy-native, and a self-hosted relay is a fleet of
one.** Every tenant on a relay has its own spool directory and its own
root-owned registry entry (Ed25519 public key, domain allowlist, shard-policy
limits). A self-hosted relay is simply a relay with one tenant (slug
`main`, allowlist `*`, created by the build); a fleet shard is one with a tenant
per enrolment. One codebase, one code path — N=1 is the degenerate case.

**Health is the only window into a relay.** There is no door, so
`GET /relay/ping` carries everything a person would have learned from a shell,
under one rule: service state is not tenant data, and anything per-tenant
(spool, Postfix message counts, the journal excerpt) is reported only when the
relay has exactly one tenant. A root timer on the relay collects the
privileged facts every thirty seconds; the listener, which never gains root,
merges them with what it measures itself.

**`GET /health` says whether the relay is receiving mail, to anyone.** It needs
no signature. The listener connects to its own Postfix over the loopback, reads
the greeting and says QUIT; a 220 answers 200 `{"status":"ok"}`, anything else
503 `{"status":"degraded"}` with the reason in `smtp`. Disk and memory ride along
under the names Server Manager folds (`NodeHealthProbe::MACHINE_KEYS`). The
answer is cached for thirty seconds, and the self-test's loopback connections
are left out of the ping's connection count. It tells a stranger nothing port 25
does not. It cannot see a provider firewall dropping inbound 25, because the
loopback never crosses one. Server Manager watches a relay here
(`RelayRolloutPayload::uptimeCheckFor`, from `RelayVersion::ANSWERS_HEALTH`,
3.7), because no machine of ours dials port 25.

Once a relay fronts a deployment it is the MX for **all** that deployment's
hosted domains (a mixed MX would leak the origin). The security level controls
where mail is *sealed*, never where it is *routed*.

**The mail apps pass-through (relay 3.12, `RelayVersion::PASSES_MAIL_APPS`; on a shared shard 3.13, `PASSES_MAIL_APPS_SHARED`).** `relay-serve` also listens on 993 and 465 for the mail_apps plugin (`mailapps_pass.go`). On a self-hosted relay (one tenant, no operator key) a mail program connects to the relay's own mail host name. On a shard (it has an operator key) each tenant's programs connect to its slot's mail name, which only the operator assigns: the signed `tenant-add` carries `mx_hostname` (`FleetService::applyTenant`), root keeps it in the tenant's registry entry (`tenants/<slug>/mx_hostname`), and the shard's own name passes nothing. The reconcile re-adds an active slot whose shard keeps names but not yet its own (`FleetService::mailNameOwed()`, `mft_mx_hostname_applied`). The relay reads the server name in its TLS hello without opening it, and passes the connection to the tenant's server on IPv4 (`mail_apps_origins` in the fragment, which `RelayMapExporter` fills with `mailbox_public_ip` while mail apps are on through this relay and empties otherwise), after a PROXY protocol v1 line naming the program's address. IMAP goes to the server's 993 and submission to its 10465: cloud providers block a machine's outbound 25, 465 and 587, so 465 is never dialed onward, and the mail gateway serves submission on 10465 to the relay alone. Any other name, a self-hosted relay with more than one registered tenant, and a tenant with no origins are closed. Caps: 20 connections per program address (IPv6 by /64), and 1,000 in all; on a shard also 300 per tenant (counted once the hello names it), with the total raised to 300 for each tenant. A program has 5 seconds to send its hello. On a shard a hello with no name reaches nobody, a tenant the operator has named nothing is reached by no name, the shard's own name is no tenant's, and one name has one tenant (a tenant-add naming another tenant's name is refused). The plane reads each shard's running version from its ping at every fleet reconcile (`FleetService::settleShardVersions()`), and records a delivered name with its shard (`<shard id>:<name>`). The server's gateway holds a certificate for the relay's name: it makes the key and a request, and `POST /relay/mail-apps/certificate` (tenant-signed; `RelayClient::mailAppsCertificate`) has the relay complete the ACME order with its own Let's Encrypt account, answering TLS-ALPN-01 on 443 ahead of autocert, for a request that names exactly the caller's mail name (the shard's operator-assigned slot name, or a self-hosted relay's own hostname), at most once every 12 hours per tenant (`mailapps_cert.go`). The ping's `mail_apps` group is the calling tenant's own: its mail name, the listeners, the origins count, connections passed and refused in the last hour, the last refusal, the last certificate issued or failed, and `reaches_server`: whether the server answered on each port the relay dials onward, checked each minute while the pass-through has origins. On a shard the operator's ping carries the whole pass-through instead (relay 3.14): each tenant's mail name, origins count, open connections and last hour by slug, the connections open against the total cap, and the refusals that reach no tenant's ping (a hello with no name, a name no tenant has, the total and per-source caps). See plugins/mail_apps/docs/overview.md.

### The sealing binary

`provisioning/relay-sealer/` is a single static Go binary, prebuilt at publish
into `provisioning/bin/relay-sealer-<uname -m>` and installed by
`provision_relay.sh` to `/opt/joinery-relay/relay-sealer`. It replaces the PHP
pipe on the MX path as the Postfix `joinery` transport (raw on stdin,
`${recipient} ${sender}` as argv). The same binary is the relay's **map merge
unit** (`relay-sealer merge-maps` — see [Map sync](#map-sync-fragment-push--shard-side-merge)),
its API listener (`relay-serve`), the root applier and collector behind that
listener (`apply-requests`, `collect-status`), and its birth report
(`birth-report`); the binary's README documents each mode.
For each accepted message it:

- Looks up the recipient's public key + routing in the merged `routing.json` (no
  database). Every entry names its owning tenant; the tenant's block carries the
  spool directory, transport key, and the shard-policy limits (the spool
  quota). A tenant over its quota is refused at RCPT with `452 4.2.2` until it
  drains: `collect-status` rewrites the `joinery-deferred` access map every
  thirty seconds, so the mail waits on the sending server, which tells its own
  sender if it gives up, rather than in the relay's queue.
- Seals the **entire raw message** to that public key
  (`SealedBox::openDek`-compatible): `v2.seal.` (X-Wing, then AES-256-GCM) to a
  1216-byte key; a key of any other size makes the relay refuse the tenant's map —
  recipients on a domain with
  Seal at the relay to the owner's vault key, Standard/Private to the ambient transport key Joinery holds.
- Writes `<spoolid>.seal` (ciphertext) + `<spoolid>.meta` (cleartext operational
  metadata only — recipient, Message-ID, thread inputs, size, the milter-stamped
  Authentication-Results; never subject or body) via write-tempfile → fsync →
  atomic rename, returning the Postfix exit code only after the fsync. The
  sealer itself writes no plaintext. Postfix does: it saves each accepted
  message to its queue on the relay's disk before it starts the sealer, and
  removes it when the sealer returns, so readable mail sits on the relay's disk
  for the length of that handoff (longer while a delivery is being retried).
- **Forwards nothing.** Every recipient a site names is spooled, a forwarding
  mailbox and a forwarding catch-all included; the site forwards at pull through
  its own email service (see [Forwarding relay](#forwarding-relay)). The merge
  rejects a pushed fragment that asks for a forward and keeps the last accepted
  one. Where that one asks for a forward itself, its stored mail still flows and
  the rest is answered `450` at RCPT, so it waits at the sender.
- **Sends nothing.** Every merge drops outbound port 25 at the firewall and sets
  Postfix's `default_transport` and `relay_transport` to an error, which also turns any bounce Postfix
  would generate into a double bounce for the local postmaster
  (`relay_outbound.go`).
- Stores SRS bounces: a delivery-failure notice returning to `SRS0=…@forwardingdomain`
  is accepted (a Postfix regexp map), transport-sealed, and spooled; the pull
  consumer routes it through the same `handleSRSBounce` path colocated ingest uses,
  so the original sender gets the NDR (never a stray stored message).

### Map sync: fragment push + shard-side merge

The relay holds no database, so `RelayMapExporter` compiles this tenant's
routing — its domains, recipients, forwarding domains, and its transport key —
into **one JSON fragment**,
and `RelayMapSync` pushes it to the relay as a signed `PUT /relay/fragment`,
where a root path unit performs the merge, and reads the validation verdict
in-band. Never root, never `/etc/postfix`. IMAP-source domains are excluded — their mail arrives by IMAP
poll, not MX, and listing them would make the relay wrongly authoritative for
e.g. `gmail.com`. The fragment carries no forward instructions: every recipient
is `store`, a forwarding catch-all is a `store` catch-all, and there are no
destinations, no forward From identity and no SRS secret. The forwarding
domains stay, because the bounces of forwards the site sends return to them.

The relay-side merge (`relay-sealer merge-maps`, root, triggered by the path
unit — never a resident daemon) is **where the domain-claim boundary is mechanically
enforced**: every domain a fragment names must sit inside that tenant's
root-owned allowlist (`/opt/joinery-relay/tenants/<slug>/allowed_domains` — `*`
on a self-hosted fleet of one, the explicit TXT-verified list on a fleet
shard), and must not be claimed by another tenant on the relay. Every name in it
must be a plain one: a domain, or an address whose local part has the letters an
alias may have (`InboundEmailAlias::prepare()`), for each becomes a line of a table
all tenants of the relay share. Names are checked in the form they are written in,
lower case. A fragment
violating any of this is rejected whole — nothing from it is installed, and the
tenant's **last accepted** fragment keeps serving so a bad push never erases
working routing (an accepted one that holds a name of another form serves without
that name). A domain stands for itself: a name below it is the relay's only when it
is listed too (`parent_domain_matches_subdomains` is empty). From the validated fragments the merge derives all the Postfix
artifacts — `relay_domains`, `check_recipient_access` (preserving
`reject_unmatched`: listed aliases, and `postmaster@` on every refusing domain,
match before a domain REJECT, so no backscatter), `transport_maps`, the SRS-bounce accept `regexp` map — plus the
merged `routing.json`, installs atomically, and runs `postmap` + `postfix
reload` only when the output changed. Shard-policy limits
(`tenants/<slug>/limits.json`) are stamped into the merged tenant block here,
so a fragment can never raise its own caps.

The tenant-side push is content-hashed and skipped when unchanged. The stored
hash (`RelayMapSync::pushedHash()`) includes the relay's identity pin, so a map
pushed to one machine is owed again to another: a slot moved to a different
shard sends its addresses there on the next pass. The
verdict echoes the pushed fragment's version so the sync knows the merge saw
this push. Every routing change (alias/domain/grant write, via a data-layer
hook) triggers an immediate best-effort push, and the `SyncRelayMap` scheduled
task reconciles every cron pass as the backstop — so a newly created alias
reaches the relay before it can bounce.

The Setup tab's relay card grades map freshness accordingly
(`InboundEmailHealth::checkRelayMapFresh`): a map that differs from the last
push while the reconcile task is alive and succeeding (a run within the last
15 minutes) is **pending** — an amber wait ("address changes are queued"),
because every domain/alias/system-sender change passes through that window
for up to one tick. It is a red failure only when the task will not converge
it: never ran, errored on its last run, or missed the window. Pending rides
`ProvisioningCheckPending`, a subclass of `ProvisioningCheckFailed`, so every
surface that cannot render the middle grade still treats it as unmet.

### Spool pull + deferred ingest

The pull (`RelaySpoolConsumer`, phase 2 of the `MailboxRelayReconcile`
scheduled task) dials out to the relay and copies new entries from **its own
spool directory** (a signed `GET /relay/spool` listing and per-entry fetches),
stores each durably keyed on the spool id (an idempotent re-pull is a no-op),
and acks the entries it stored (`POST /relay/spool/ack`; ids only — the relay
resolves them inside the tenant's spool and rejects anything with a path
separator) — the delete-after-store is the ack. Standard/Private
blobs are opened at pull with the ambient transport key and run through today's
ingest. Owner-sealed blobs cannot be opened while the owner is logged out, so they
land as **pending-parse** rows: operational metadata + the sealed blob, so
threading and unread counts work while subject/sender/body/attachments do not
exist yet. At the next unlock, `DeferredIngest` unseals each blob, runs the
full pipeline (parse, filters, attachment split, seal fields under a fresh
per-message DEK), and clears the pending state — as background work, with the
list showing the row sealed until it lands (see [Parsing the backlog](#parsing-the-backlog)).

**No entry stands in the way of the others.** Every entry is written down in
`mrw_relay_waiting` (`RelayWaiting`) before it is fetched, and its row goes when
the relay has confirmed it. A row still marked as begun tells the next pull that
the program ended on that entry. The order of a pull is: entries stored here whose
confirmation got lost (confirmed again, nothing fetched); new mail, oldest first;
mail that waited and is due again; then Joinery Direct deliveries, new ones
before those due again, at most 200 or 30 seconds of them, and only when everything
stored before was confirmed. Of what is due again, the one due longest comes first.
Stored entries are confirmed in groups of 50, or every 10 seconds.

| Why an entry is not stored | What happens to it |
|---|---|
| **This site**: the volume cap, a full disk or allowance, a protected mailbox with no key, the database away | Stays on the relay, asked for again within ten minutes, without an end |
| **The name**: the domain is disabled or unknown, the owner does not resolve; for Direct also a kind this site does not serve, and an address whose waiting deliveries have reached a spool cap | Stays on the relay for `mailbox_relay_orphan_grace_days`, then ends with a line in the mail log |
| **A Direct sender's key is not in its DNS** | Stays for three days from when it was first seen here; then it ends with a line in the mail log, if the sender's DNS answers and still has no such key. When that DNS does not answer, it ends as in the row above |
| **The message itself**: it cannot be opened, or storing it fails | Tried again after 2 minutes, 4, 8, up to an hour. After a day and six tries it is set aside, if other relay mail was stored meanwhile; otherwise the fault may be this site's, and it is set aside after three days |
| **The program ended on it**, in the timed pull (work on one entry is limited to 120 seconds of the program's own time) | Tried again the same way; after three times it is set aside without being opened again. A page that ended on it (*Refresh*) is no strike: the timed pull reads it next |

The router says which of these it is beside its answer of 75
(`InboundEmailRouter::whyLater()`). Text the database refuses does not reach this
table: the message is stored with its text cut to 60,000 characters a part, a line
saying so, and its original whole.

**Set aside** means: the sealed file is written to `{site root}/storage/relay_set_aside/`
(`RelaySetAside`), checked and flushed to the disk, and only then confirmed to the
relay. The operator is told by `mailbox.relay_mail_set_aside` and the Setup tab. The
timed pull tries it again every day and after every new release, and deletes it
after 30 days. The folder holds at most 1 GB; what no longer fits stays on the
relay.

Tests: `relay_steps_aside_test.php`, `relay_spool_hold_test.php`.

The reader's Refresh button runs the same pull on demand (`mailbox/check_mail`
API action) before re-reading the list, so a user waiting on a message waits on
one click, not on the cron interval. A per-relay advisory try-lock inside
`RelaySpoolConsumer::pull()` keeps a click and the scheduled pass from racing
(the loser reports `skipped`), and a short cooldown on the relay's last-pull
time absorbs rapid clicking. On a direct-MX deployment the relay lane is a fast
no-op — mail is pushed at SMTP time and there is nothing to pull.

`check_mail` covers the other pull lane too: it fetches the enabled IMAP feeds
bound to the viewer's accessible mailboxes (`ImapFetch::run` — the same full
cycle the scheduled poller runs), bypassing each account's poll interval.
Most-starved accounts go first, a few per click, and an atomic 15-second claim
on each account's last-poll time collapses rapid clicks to one fetch; the
per-account advisory fetch lock inside `ImapIngestor::poll()` keeps a click
and the scheduled poller off the same account at once.

**A click is answered in bounded time.** A browser, and the proxy in front of
it, waits only so long for a request, so both lanes work to one absolute
deadline, `ImapFetch::INTERACTIVE_BUDGET_SECONDS` after the click. The relay pull
stops between entries once it passes, and what it did not reach stays on the relay
for the scheduled pass. The IMAP lane hands the deadline to every account: a cycle
stops between folders and between messages once it passes — nothing
already started is cut — with the folder cursor held below the first message
not walked, so nothing is skipped, only left. An account the deadline stopped,
or one the lane never reached, is left **due** (`ImapFetch::leaveDue` clears its
last-poll stamp) so the scheduled poller finishes it at its next tick rather
than a full interval later. The response reports each lane's `took_ms` and the
IMAP lane's `deferred` count. The admin **Fetch now** action runs under the
same budget and says when it stopped early.

Degradation is safe: relay down → senders' MTAs retry for days; the plane unable
to reach the relay → the relay keeps spooling sealed blobs until the next pull.
Neither loses mail.

### Outbound sending

The relay is **inbound-only**: it accepts, verifies, seals and spools inbound
mail, and sends none — no forwards and no compose sends. Compose sends leave
through the deployment's configured outbound provider over an HTTP-API raw-message
path. SMTP submission would stamp the main box IP into the sent message's first
`Received:` header; an API submission's `Received:` chain begins inside the
provider, so the origin stays hidden. `OutboundTransport` builds a fully formed,
in-app-signed message (`RawRelayComposeTransport`) and hands it to the active
provider's `relayRawMessage()` — the `ApiSubmissionRelay` capability (Mailgun's
`messages.mime`, SES's `Content.Raw`). An API provider passes by construction;
an SMTP provider carries hidden-origin sends only once the origin-leak probe
has round-tripped clean within its window (`InboundEmailHealth::hiddenOriginSendAllowed`),
and is refused otherwise with the probe named as the remedy — an operator
running their own Postfix strips the submission `Received:` line, runs the
probe, and sends. None of this applies to a site container, whose relay hides
nothing (see [A site container has no mail server](#a-site-container-has-no-mail-server)). DKIM signing stays in-app: a protected domain signs with its
vault-sealed key, a standard domain with the filesystem key rspamd signs with
on a colocated deployment, and the envelope (MAIL FROM) routes through the forwarding subdomain so the
protected domain's own `v=spf1 -all` never touches the envelope. Generated
headers (`Message-ID`, etc.) derive from the mail hostname — which points at the
relay — never `gethostname()` or the box IP.

Outbound confidentiality is bounded by the recipient's provider anyway: every
message to an external address is delivered in plaintext to the recipient's
mailbox provider, so a provider carrying it in transit adds a second reader to a
set that already has one. Mail whose transit privacy genuinely matters is the
encrypted-interop path, which is ciphertext before it leaves the box and stays
ciphertext through any transport. The asymmetry lives on **inbound**, which lands
in the operator's own archive under the user's keys — and inbound keeps the relay.

**The relay never carries sent mail.** It is inbound only: a tenant key can
read its own spool and write its own routing fragment, nothing more, so a
compromised relay can send nothing as this deployment.

The relay's outbound health checks are the provider's: `checkOutboundTransportClass`
reads the same verdict as the send gate, and an out-and-back origin-leak probe
is offered: `sendOriginProbe()` sends a marked message from the first enabled
store-mode alias on a Standard or Private domain to itself — a listed alias
because the relay's SMTP-time recipient validation rejects anything else,
store-mode so the delivered copy lands in `iem_inbound_email_messages`, and
on a domain without Seal at the relay so that copy is server-readable — out via the provider, back via
the relay MX, and `checkOutboundOriginLeak` scans the delivered headers for the
box IP or hostname on token boundaries. A clean probe within the freshness
window (`ORIGIN_PROBE_FRESH_DAYS`) is what clears an SMTP path.

### Provisioning

`provisioning/provision_relay.sh` is the self-contained build the relay runs on
itself at first boot: idempotent, zero prompts, root on a fresh minimal
Debian/Ubuntu image, driven by the first-boot user-data
(`provisioning/relay_first_boot.sh`, rendered by the plane). It installs the
prebuilt sealer from the bundle beside it, wires Postfix + rspamd (taken from its
makers' package source, kept current by the nightly updates; it strips
forged Authentication-Results lines, stamps the SPF/DKIM/DMARC verdicts and
scores content), creates the relay's identity, registers tenant `main` from the client
public key in the user-data (or nothing, `--skeleton-only`, for a fleet shard
with the operator's key), writes the three `systemd` units (`joinery-relay-serve`,
the `joinery-relay-apply` path unit, the `joinery-relay-collect` timer),
enables `systemd-timesyncd`, turns on unattended-upgrades' automatic reboot at a
fixed hour, opens 25 and 443 and nothing else, and writes the signed birth
report. rspamd writes the one stateless configuration in `rspamd_stateless.sh`
(the same files a deployment's own scanner writes): static rules only, Bayes
classifier and autolearn off, no redis — learned state on a shared relay would be
one model trained on every tenant's mail (a cross-tenant privacy leak and a
poisoning vector). Each tenant learns in its own application. `--keep-sshd` exists for one thing, a hand run
on a box you can watch, and is refused without a terminal.

Once sshd is gone, the first-boot script installs the Joinery agent unjoined,
from the agent kit the plane hands the run by the hash in the user-data
(`GET /api/v1/relay/agent`, the release's agent artifact and its release
statement), and then the support bundle through it, which checks the bundle's
signature and its place in the public log. The bundle's host converger runs
every minute from then on: it looks for security fixes every hour, installs a
critical one at once, and takes the package fixes we build ahead of Ubuntu,
signed packages installed with no press, as Ubuntu's own nightly ones are. The
agent takes no jobs, makes no connection and opens no port. The relay's code
changes only with a relay update: its agent and bundle are the ones it was born
with, so after a release key rotation it refuses the newest list of early fixes
until it is updated, and a key rotation includes a relay update. Its status
answer carries `security_fixes` (when the hourly check last ran, critical fixes
waiting, early fixes installed, a newer list refused), which the mail page's
**Relay security fixes** row reads. A run whose release carries no agent
artifact, or a kit that does not arrive, leaves a relay with no agent.

Tenant lifecycle on a relay is `relay-sealer tenant-add | tenant-set-domains |
tenant-remove` — the same functions the operator-signed tenant routes call — so
a tenant is a spool directory, a fragment drop and a registry entry (public
key, allowlist, limits): no account, no peer, no sudoers rule. `tenant-remove`
refuses while the tenant's spool holds undrained sealed mail, unless the
operator sends it with `force` (`--force` at the command line), which removes
the tenant with what its spool still holds. Removing a tenant that is not
registered answers ok: the removal is already done. An empty
`tenant-set-domains` list leaves the tenant allowed nothing.

The main box's half is `provisioning/provision_relay_main.sh`, which the mail
installer runs on every pass (each deploy, once a day, and Run mail setup again): it installs three narrow root helpers, which the site asks for through its root request queue —
`joinery-mail-listener`, the guarded local-listener switch,
`joinery-dkim-remove` and `joinery-dkim-add`. With `--dkim-add-only` it installs
the last alone, which is what a site with no relay gets. Nothing about a relay lives on the main box's disk: the
relay client identity and the relay's pin are rows in the database.

The **Server tab's Relay section** is the dashboard. It shows the relay's
name, address and state; one sentence on what that means; its health in one
line ("The relay is healthy", or a list of the checks that are not: reachable,
mail pickup, nothing held, address list current, origin hidden, the sending
route, no leaks in sent mail, and spam scanning when spam filtering is on); and
an **Update relay** control whenever the relay runs an older release than this
site ships. **Test Relay Health** asks the relay for a fresh health answer and
sends the out-and-back origin-leak probe. **Disable relay** (or **Enable
relay**) is beside it, and is also how the server's receive mode is chosen:
disabling sets it to direct, enabling to relay, and the domain DNS checks
prescribe from that. The technical facts (identity pin, last ping,
address-list version, everything the relay reported) sit behind a Details
disclosure. **Delete relay** appears only once the relay is disabled, in the
Disable button's place, and a relay still enabled is not deleted. The section also holds the create path when there is no
relay. Every confirmation here is the system modal, and the provider permission
an update or a create needs (a cloud account Server Manager holds, Approve at
Linode, or a pasted one-time token) is asked in the same modal, so neither
starts without it.

#### Is the relay still scanning?

Everything else the relay does leaves evidence in the tenant's database. Its
scanner does not, reliably: rspamd stamps a spam header only when it
**flags** something, and `milter_default_action = accept` means a dead scanner
lets mail through rather than deferring it. Mail from a dead scanner reads
"unverified", but so does mail from a sender with nothing to verify, so stored
mail cannot say for certain which relay it came through. Warning on "no
message carried a content verdict in N days" reports every quiet mailbox behind
a healthy relay as broken.

So the relay is asked. `GET /relay/ping` (signed, pinned) answers one JSON
object whose first keys are the scanner verdict:

```json
{"status":"ok",
 "services":{"rspamd":"active","postfix":"active",
             "joinery-relay-serve":"active","joinery-relay-apply.path":"active","joinery-relay-collect.timer":"active"},
 "milters":{"rspamd":true},
 "contract":true,"spamhaus":"answering","provisioned":"3.8","slug":"main","sole":true,"queue":0,
 "build":{}, "identity":{}, "service_detail":{}, "listeners":{}, "tls":{}, "clock":{},
 "machine":{}, "firewall":[], "postfix":{}, "spool":{}, "direct":{}, "auth":{}, "log":[]}
```

`services` is unit state from the relay's root collector (a thirty-second
timer; before its first pass every unit reads `unknown`, never active);
`milters` is read from `postconf -h smtpd_milters`; `contract` is the header
contract — the build writes `local.d/milter_headers.conf` and
`local.d/actions.conf` itself and records their digest in
`/opt/joinery-relay/contract.sha256`, so the collector re-hashes and returns a
boolean rather than PHP modelling rspamd's config format. A relay whose contract
drifted scans perfectly and stamps nothing `InboundEmailRouter::readSpamHeader()`
can parse, which is why service liveness alone is not the question. The
remaining groups are everything else a person would have learned from a shell —
build, identity, listeners, certificate, clock, machine, firewall rule set,
Postfix counts, spool, Direct, signature failures, the relay's own journal — and
the Server tab's Relay section renders them behind a disclosure, because health is the only
window into a relay.

**Service liveness only, per tenant where it is the asker's.** A shared fleet
shard serves several deployments, so the answer carries queue depth, message
counts, spool sizes and the journal excerpt only when the relay has exactly one
tenant; on a shard those keys are absent, never zero. Service state is not
tenant data.

`MailboxRelay::readHealth()` turns one answer into a state (`ok`,
`not_delivering`, `legacy`, `unreadable`, `unreachable`) plus a reason (`dead`,
`unwired`, `drift`). `pollHealth()` runs the ping and caches the answer on the
relay row (`mrl_last_health_json` / `mrl_last_health_time`); an unreachable
result is deliberately not cached, because overwriting the last real answer
destroys the only information available during an outage.

`MailboxRelayReconcile` polls once per pass, and
`InboundEmailSetupCheck::checkRelayScannerHealth()` reads the cached answer,
so no page render pays for a round trip. **Test Relay Health** in the
Relay section forces a fresh one for an operator mid-incident. This server never
scans mail itself, so the relay's scanner is reported on its own:

| Relay | Result |
|---|---|
| delivering usable verdicts | PASS |
| not delivering — dead, unwired, or drifted | FAIL — the scanner's rules are not being applied; this server's own filter still runs |
| no identity pin | FAIL — the row predates the relay API and cannot be reached |

A dead scanner and a drifted contract share a severity on purpose: different
faults, one finding (the verdict is not reaching the tenant) and one remedy
(update the relay). Which it was survives in the detail text. A relay row with
no identity pin reports its version as unknown too; both are the one finding —
this relay predates the current relay — so the scanner row names the same
**Update relay** control rather than offering a parallel fix.

**Relay findings reach only mailboxes whose domain needs a relay.** A WARN or FAIL
scanner is promoted from the Server tab to a Receiving card, and the relay's two state
cards render, only for a mailbox on a domain with **Seal at the relay** on — the
add-on the relay is load-bearing for. A deployment may run a relay at any level, and
the Relay section stays available to set one up, but on a domain without the add-on
the relay does nothing for that mailbox, so its health is not that mailbox's verdict. Promoting it
unconditionally turned one deployment-wide fault into an `attention` banner on every
mailbox on the deployment.

The reconcile pass also raises the change on the signal bus —
`mailbox.relay_scanner_down` and `mailbox.relay_scanner_recovered`, both
topic-subscribable — **on transition only**, comparing against the cached state,
so a relay that stays broken is announced once rather than every pass. A finding
that lives only on the Server tab is found by opening the Server tab, which nobody
does until mail already looks wrong.

**Provisioning paths**, primary first:

- **The customer's own cloud account**: the section's form takes a mail
  hostname, a provider (every one `ComputeDriverRegistry` has a driver for:
  Linode, Hetzner) and a region there; the plan is the provider's smallest
  with the 1 GB a relay needs. **Create the relay** opens the
  **just-in-time credential step**, which offers: a cloud account Server
  Manager already holds, when it is active (the run names the account and no
  token is copied); with a `linode` OAuth client configured (Admin > OAuth
  Providers) and a Linode server, a single **Approve at Linode** button
  (consent lands via `RelayCloudConsumer`, purpose `relay_cloud`); and, the
  universal floor, a short-lived API token the customer mints for this one
  act at the chosen provider (a numbered walkthrough per provider), verified
  live with a cheap read call and sealed onto the run. Nothing is configured
  beforehand. The platform never deletes a customer's running server —
  removing a cloud relay's instance happens at the provider, by the customer;
  a relay's Delete here removes only the deployment's row and hides the
  relay's own Server Manager node, `admin_mailbox_relay_hide_node()`, leaving
  any node not marked as a relay alone. Its notice says what hiding left
  behind or why a hide failed, and says the server stays (naming
  the machine and the MX that still points at it). The run is a server
  rollout (`ServerRollout`, payload `relay`), **born configured**, moved by the
  core Advance server rollouts task: `ready` copies the support bundle onto the
  run, mints a one-time run token, renders `relay_first_boot.sh` and creates the
  server with it as its first boot (on Linode the Metadata service, or a private
  StackScript with the same fields in a region without it) - no SSH key
  installed, no root password recorded; `booting` polls for running plus an
  address (both one-call steps also advance on every Setup page load);
  `provisioning` waits for the birth report. The relay fetches the run's bundle
  copy, builds itself, posts its signed report, and the payload pins the
  identity only after the provider's address answers a pinned ping, registers
  the `MailboxRelay` row **born enabled** (pulling and address-list pushes start
  immediately, so the relay is ready before any MX points at it; Disable is an
  emergency stop, and doctrine effects key off the recorded cutover verdict, not
  this flag - carrying `mrl_cloud_provider`/`mrl_cloud_instance_id`,
  `mrl_identity_fingerprint` and the run that made it, `mrl_sro_server_rollout_id`), pushes the address list as the gate, attempts
  reverse DNS through the provider API (refused until the hostname's A record
  resolves; the PTR check carries it from there; while the name does not point at
  the relay, the Relay section offers the record in the DNS publish box,
  `admin_mailbox_relay_address_plan()`) and, with Server Manager
  active, attaches a `ManagedNode` in the disposable posture, its uptime checked
  at `https://<mail hostname>/health`. A relay silent
  past the birth timeout, or whose first boot reports a failure, is failed and
  its server deleted within the grant. An **update** drains the spool through
  the API (`RelayRolloutPayload::beforeRebuild()`), then re-images the same
  server, keeping its address. At a provider whose rebuild cannot carry a new
  first boot, a new relay server is made beside the old one: at Hetzner the
  old one is drained and the two swap addresses, so the MX keeps pointing at
  the same address; elsewhere the new server takes the mail at once, the old
  one stays the relay's drain source (`MailboxRelay::drainSource()`, which the
  spool pull also collects from), and the Relay section asks for the mail
  hostname's A record (and its AAAA record, where it has one) to point at the
  new server, with the DNS publish box beneath that publishes the change where
  the zone's host has a driver; until then the old server keeps the address
  list it had. Once the name answers only the new server's addresses and
  the record's time to live has passed, the old server is pulled empty and
  deleted (`RelayRolloutPayload::handOver()`). A relay that serves other
  deployments is never replaced. An update still draining, or waiting on the
  name, has **Cancel the update**: draining has touched nothing, and a name
  move keeps both servers, the old one for the owner to delete.
  **Grant-per-act custody**: the provider token, the run token and the bundle
  copy live on the run row and are erased at every terminal state.
- **A server the owner already has**, at any provider: the section's second
  form takes the mail hostname and a tick for the notice that the server's SSH
  access will be removed, then shows one command and a code (a
  [brought server rollout](../../../docs/server_rollouts.md#a-server-the-owner-brings)).
  The server prints a short code; the owner confirms the server showing it,
  and the relay builds itself and reports in as a created one does. Such a
  relay's **Update relay** drains it, then shows a new command: re-image the
  server at the provider and run it there.

#### Is mail being picked up?

A relay keeps **accepting** mail while this server cannot collect it: senders
are told their message was delivered, and it sits sealed on the relay's spool
until something pulls it. So the reconcile pass treats a pull that cannot
reach the relay as an outage, not as "does not apply" — a relay row with no
identity pin answers *error* from both the spool pull and the map push — and
announces the outage itself rather than waiting to be found:

- **`mailbox.relay_pickup_stopped`** is raised **once** when a pull fails and
  no pull has reached the relay for `MailboxRelay::PICKUP_STALL_SECONDS`
  (30 minutes, the same threshold as the Setup tab's *Mail pickup* check), or
  ever. The pass stamps `mrl_pickup_alarm_time` so a relay that stays broken
  is not re-announced. The notification says what stopped, when mail was last
  collected, that senders are being told it was delivered, and what to open.
- **`mailbox.relay_pickup_recovered`** is raised once when a pull reaches the
  relay again while the alarm stands — an empty spool counts, because reaching
  the relay is the fact — and the stamp is cleared.
- **`mailbox.relay_mail_set_aside`** is raised when a pull took a message it could
  not store off the relay and keeps it on this server. It names the entries, why,
  and the folder, and goes to every superadmin.
- `MailboxRelay::pickupTransition()` is the pure rule the first two come from; a pull
  that was *skipped* (another pull running, no address yet) says nothing
  either way.

Two surfaces read the same stored facts, so an operator learns of the outage
wherever they are:

- **Every admin page** carries `MailboxAttentionNotice` through the admin-
  header registry (`AdminNotices`, `docs/admin_pages.md` § Admin header
  notices): *Mail is not arriving* while the alarm stands, *This server cannot
  reach the relay* while the last ping (`mrl_last_health_failure`) failed, and
  nothing otherwise. It never pings or probes.
- **The reader's setup banner** (*This mailbox needs attention*) is the Setup
  tab's verdict for the open mailbox, and the relay's *Receiving* card is part
  of it for a domain with Seal at the relay. The reader
  (`/profile/mailbox/mailbox`) shows it to a viewer at permission 5 or above,
  since that is where operators read mail. Members never see it.

Tests: `relay_pickup_alarm_test.php`.

#### Keeping a relay's code current

A relay runs code that ships with the platform — the sealing binary, the
rspamd configuration — so it goes out of date when the platform moves on. The
Relay section reads the version out of the relay's own health answer (the ping
reports `provisioned`), compares it against `RELAY_VERSION` in
`provision_relay.sh` with `version_compare()`, and offers an upgrade when the
relay is **behind or silent**. A relay that has never answered reads as
unknown, which offers the update. A relay **newer** than the deployment offers
nothing: the deployment is the thing to update. A change a running relay must get,
a new Go release or module in the sealer's `go.mod` included, therefore comes with a
`RELAY_VERSION` bump; `relay_upgrade_test.php` pins that file.

**Nobody holds a shell credential to a relay, by design.** A relay has no sshd
at all (the first-boot script removes it), no tenant accounts and no sudoers
rules; the platform installs no key and records no root password, and the
account holder's only door is the provider's own console. A relay cannot be
logged in to and patched - its contents are replaced instead.

The route depends on what the platform can reach:

| Relay origin | Upgrade route |
|---|---|
| Cloud (the customer's own account) | **Update** — the same grant-per-act ceremony as provisioning, with two states in front: **draining** over the relay API, then **rebuilding**, which re-images the same instance with fresh user-data and a fresh run token; the relay is born again and its new identity pin lands on the same row |
| Run by hand | The Relay section states the version and says to rebuild the machine from a fresh image and run `provision_relay.sh` again. That customer built the box and is the one who can act on it |
| Hosted fleet slot | Operator-managed. The slot says so and offers no control |

**An update drains before it wipes.** The re-image destroys every byte on the
machine, so `handleDraining()` pulls the spool until it is empty. Messages that
fail here, and Joinery Direct deliveries that wait, are set aside on this server
first (`RelaySpoolConsumer::setRestAside()`) and do not stop the update. It refuses to
advance while ordinary mail is **held** for this site or for a name, and says what
it waits for, or when a message could be neither stored nor set aside. An
upgrade is elective, and losing mail to it is not a trade the platform makes on
the customer's behalf.

**A relay somebody else lives on is never wiped.** A deployment can see only its
own tenancy, so the ping answers `sole` — is the asking tenant the only one
here? A `false` renders no control, refuses a hand-posted upgrade, and refuses
again at drain time (re-asked live, because a tenant can have been added since the
relay last spoke). Anything short of a confirmed count of one answers `false`,
including an unreadable tenant registry. A relay too old to answer reports
`null`, which is not consent: the upgrade proceeds only with an explicit
acknowledgement that the relay serves this site alone, which the confirmation
asks for whether the platform or the owner re-images the server. Without the guard, one
tenant clicking Update would destroy every other tenant's mail, registry entries
and allowlists — the drain empties only the asking tenant's spool.

**The wipe is a re-image in place, not a recreate.** `rebuildInstance()` replaces
every disk while keeping the instance and its public IPv4 — the address an MX
record points at — and the relay is born again from fresh user-data with a new
identity pin. A destroy-and-create would turn a few minutes of downtime into a
DNS change plus propagation. Port 25 is gone for the whole run; SMTP senders queue
and retry for days, so the visible effect is mail arriving late.

A failed update **destroys nothing**. `destroyInstanceQuietly()` refuses on an
upgrade run: the instance is the customer's working relay, not the run's to throw
away. That refusal lives at the single choke point every cleanup path funnels
through.

**Postfix's own queue is lost with the machine.** It holds mail Postfix accepted
but has not handed to the sealer — normally empty, and unreachable by the drain
because the tenant credential cannot read the queue. So the ping reports its
depth and the update control states it, blocking nothing. That count is emitted
**only on a relay with exactly one tenant**: on a shared shard the queue is shared,
and its depth would read out every other tenant's mail volume. Absent is not zero
— a relay that could not measure its queue reports nothing rather than a reassuring
`0`.

**The operator's half** is the fleet console. A shard is born like any relay —
a skeleton-only cloud run in the operator's own account, the operator
identity's public key in its registry — and its birth report stamps its version
into `mfs_provisioned_version`; a shard that has not reported in reads as
unknown, never as up to date. A shard holds every tenant's undrained mail, so
nothing re-images one: a new shard is born and tenants move to it.

**Moving a shard's tenants** (the console's per-shard Move tenants,
`FleetService::moveShardTenants()`) is how a shard is renewed, and loses no
mail. Every live slot goes to the chosen shard, which must be taking tenants,
have reported in and have room; the shard left takes no new tenant
(`mfs_is_active` off). Each step waits for the one before it:

1. **The new shard registers the tenant** (`add_tenant`, at the press where it
   answers, by the reconcile otherwise; `mft_needs_shard_add`). A suspended
   slot is registered too, with an empty allowlist. Until then the site is
   still given the shard it left.
2. **The site picks up the new shard.** An enrolled site asks for its
   coordinates once an hour (`FleetClient::refreshCoordinates()`, the
   reconcile's Hosted slot phase). The answer names the new shard and, under
   `drain`, the shard left (`mft_moved_from_shard_id`); the site keeps that on
   its relay row (`mrl_drain_public_ip`, `mrl_drain_identity_fingerprint`,
   `mrl_drain_authserv_id`), sends its address map to the new shard, and
   collects from both each pass (`RelaySpoolConsumer`'s second argument: same
   tenant and keys, the old shard's address, pin and stamp name, and the relay
   row's pickup times untouched). The plane records the pick-up
   (`mft_move_seen_time`).
3. **The operator points the slot's mail name at the new shard.** The console's
   Moves in progress table says when, and DNS to publish shows each record's
   standing.
4. **The old shard lets the tenant go** (`FleetService::finishMove()`, each
   fleet reconcile pass): once the mail name has resolved to the new shard and
   not the old (`mft_move_dns_time`) for `FleetService::MOVE_HOLD_HOURS` (24),
   an unforced remove, which the shard refuses while mail is waiting; after
   `mailbox_fleet_release_drain_days` from that time, with what is left, raised
   as discarded mail. A released slot is taken off without waiting for its name.

A slot still provisioning was never registered on the shard it leaves, so it
only changes shard. A shard cannot be retired while a slot is still leaving it
(`MailboxFleetShard::leavingCount()`), and no second move starts from a shard
holding a slot that is still finishing one. A site running code without the
hourly question follows when the old shard stops answering for it.

**Retiring a shard** (the console's per-shard Retire, `MailboxFleetShard::retire()`)
takes the shard and its managed node off together: the shard row is
soft-deleted and its node is hidden from the Server Manager dashboard
(`ManagedNode::hide()`, restorable), which clears the node's incidents and ends
its uptime monitoring. It is refused while any tenant holds a live slot on the
shard (an evicted or released slot does not count), while a slot moved to
another shard is still leaving it, and while the shard's birth run is still in
flight. The platform never destroys the server: the operator
deletes the instance in the cloud account and removes its DNS records.

### The shrunken main box

With every domain fronted, the relay is the sole mail listener: the main box's
Postfix is decommissioned and port 25 closed — the box holding
the data no longer exposes a mail listener. **rspamd stays installed**: the
decommission leaves it alone, so restoring the listener puts the milter straight
back in the mail path. Learning is unaffected either way — the corpus is in the
application's database. The relay scores
(`provision_relay.sh` installs rspamd unconditionally, stateless) and stamps
its X-Spam header inside the sealed raw. The setup/health checks retarget to the relay
(`checkRelayReachable`, `checkRelaySpoolDraining`, `checkRelayMapFresh`) and add a
deployment-wide origin-hidden check (`checkOriginHidden`) that fails if the main
box IP appears in any hosted domain's mail DNS.

**Decommission is a guarded platform action, never manual host surgery**
(`includes/listener_admin.php`). The Server tab's Relay section shows the offer
only when it is actually possible: once every guardrail passes, an amber
**Uninstall local mail** block appears (one sentence — the relay makes the
local mail software unnecessary and a security risk — plus the button); while
any guardrail fails, nothing renders at all (the Setup rows already walk the
missing pieces), and the server-side re-check on POST remains the
enforcement. The button runs `/usr/local/sbin/joinery-mail-listener off`, a
narrow root helper installed by `provision_relay_main.sh`, which stops and
disables Postfix and closes 25/tcp at the firewall. Where the helper is not on
the server yet, the block says the server has to be set up first and its button
is **Run mail setup again**. After an uninstall the block goes quiet while a
relay is still receiving mail — reinstalling would reopen attack surface no
mail would use — and returns only once no enabled relay remains, as an amber
warning that this server has no way left to receive mail plus **Reinstall
local mail** (`on`, the always-safe inverse; it has no guardrails of its own).
The one exception is a setting/reality mismatch: if port 25 answers or
Postfix runs while the record says uninstalled, a red block appears regardless of the relay. With a
relay enabled it offers both **Uninstall local mail** and **Reinstall local
mail**, which records that local mail is here to stay; with none it offers only
the reinstall, because the uninstall would be refused. The failing
`host.postfix` and `host.port25` rows name the same buttons.
The guardrails: an enabled relay exists, DNS has fully cut over
(`InboundEmailSetupCheck::relayCutoverState()`, the same evaluation behind the
cutover-completion row), the spool pull is healthy
(`checkRelaySpoolDraining`), and outbound does not lean on the local Postfix
(no provider, or SMTP aimed at localhost). The outcome is **recorded, not
inferred**: the `mailbox_local_listener` setting (`active` |
`decommissioned`) is written only on a successful helper run, and the
`host.port25` / `host.postfix` / `host.checker` setup rows and
`InboundEmailHealth::checkInboundMailServer()` compare it with reality — under
`decommissioned`, an answering port 25 is the failure, and silence is the
healthy state while a relay is enabled; with none, `host.port25` fails and says
that no mail can arrive. Root runs the helper on the deployment's own box when the site
asks for it through its root request queue; the request's id is kept from the
moment it is queued (`mailbox_listener_request`), and if the page never hears
the answer its outcome is recorded when it comes (`mailbox_listener_settle()`),
so standalone tenants get the same button with no server_manager dependency.

### Hosted relay fleet

The platform operator runs a shared fleet of hardened relays as a service
(`specs/mailbox_relay_shared_fleet.md`). A **shard** is exactly the self-hosted
relay stack fronting many tenants; a **slot** is one tenant deployment's place
on a shard. The trust statement is published plainly: the fleet operator stands
at the plaintext-arrival moment for inbound transit mail and could read it
while actively compromised — the same position any hosted MX occupies. It can
never reach the tenant's archive, keys, drive, passwords, or sending identity
(DKIM keys never leave the tenant's app). The exit ramp: point your MX at your
own relay whenever you want — same stack, nothing else changes
(`fleet_release`). Release revokes the slot's domain claims immediately, so
the domains' next home (a new slot here or another fleet) can claim them
before the old slot finishes evicting.

**Tenant side** (any deployment): every tenant-facing hosted-relay surface —
the Server tab Relay section's Hosted relay block, the Settings connection box, and
the live fleet-status fetch — is gated behind
`mailbox_hosted_relay_offered()` (`includes/receive_mode.php`), which is off:
the hosted offering is not customer-facing yet, and the choice card/Relay
section describe only the run-your-own path. The fleet API actions and the
operator console are unaffected. When offered, the Settings tab's *Hosted
relay connection* box takes the operator's service URL + the customer
account's API key
(`mailbox_fleet_service_url` / `mailbox_fleet_api_public_key` /
`mailbox_fleet_api_secret_key`, a declared sealed secret stored encrypted
wherever the box has a `secret_box_key`); enrollment itself is a button in the
Server tab's Relay section. `FleetClient` is the core `ServiceClient` — the one
tenant-side shape for any service another deployment runs (an API key pair in
`public-key` / `secret-key` headers, a JSON POST to
`/api/v1/action/{plugin}/{action}`, the remote `error` text on refusal) — with
the relay's own actions on top. It calls the operator's
`/api/v1/action/mailbox/fleet_*` actions: `fleet_enroll` sends this box's
relay client public key and returns the slot coordinates (per-tenant MX
hostname, the shard's identity pin and address, spool directory), which fold
into the deployment's `MailboxRelay`
row (`mrl_is_hosted`) — after which every relay consumer runs exactly as
against a self-hosted relay. Hosted vs self-hosted differs only in where the
coordinates came from. Each domain must pass a **DNS TXT ownership proof**
(`_joinery-fleet-challenge.<domain>`) before the fleet accepts a single
message for it, and one slot at a time can have proved a domain (a partial
unique index). A claim that is not proved blocks nobody: several slots may hold
one, and the DNS record decides. Verification writes the domain
into the tenant's shard-side allowlist, which the map merge enforces on every
subsequent sync. The proof is fully automated on the tenant side: challenges
are filed at enrollment and at domain registration
(`FleetClient::fileDomainClaims()`), the Setup tab's `domain.ownership` row
shows the copy-ready TXT record and re-verifies on every check pass, and the
Relay section shows a read-only **Ownership proofs** state table. The
`fleet_claim_domain` / `fleet_verify_domain` API actions are what that
automation calls — they are not user-facing steps.

**Operator side** (the deployment with `mailbox_fleet_service_enabled` +
`mailbox_fleet_mx_zone` set): the fleet service is the brain — `FleetService`
assigns shards (least-loaded born shard with capacity), issues and verifies
domain claims, and checks entitlement (a hosted site's plan, or the `mailbox_fleet_slot` tier feature; see *Two ways a slot is granted* below).
The relay reconcile walks each slot down the core `ServiceTenantLadder` — the
grace-then-suspend ladder every rented service shares: a lapse starts a
`mailbox_fleet_grace_days` window, suspension past it empties the tenant's
shard allowlist, and a subscription that returns at any point reactivates the
slot in place. The slot's `provisioning | active | suspended | released`
states are the ladder's vocabulary; `evicted` is the fleet's own last rung.
What a shard may accept for a slot is `MailboxFleetSlot::shardDomains()`: its
verified domains while it is provisioning or active, and nothing once it is
suspended or released, so senders are refused at once instead of the shard
keeping mail nobody collects. A suspended slot keeps its verified claims, and
reactivation sends them again. Release (`FleetService::releaseSlot`) revokes
the slot's claims, stamps `mft_release_time` and empties the shard's list;
the next passes remove the tenant once its site has collected what is
waiting. A spool still undrained `mailbox_fleet_release_drain_days` (default
30) after the release goes with a forced remove, and the operator is told
(`mailbox.fleet_slot_mail_discarded`). A `set_domains` counts as sent once
the shard has installed its maps, even when the site's own map no longer fits
the narrower list: the shard then takes nothing from that map until the list
fits it again (a reactivated slot's map comes back with no push) or the site
pushes one that does. A shard older than relay 3.20 cannot force a removal;
the reconcile says so in its message until the shard is renewed.
Every decision is effected as
one operator-signed request to the shard's tenant routes
(`FleetService::applyTenant`) from the relay reconcile task, the slot's status
moving on the verdict. The operator's control panel is the
**relay fleet console** (`/plugins/mailbox/admin/admin_mailbox_fleet`, reached
from the Server Manager dashboard — operator infrastructure, so it never
appears in the tenant mailbox tabs): the service switch + MX zone, shard
registration (a skeleton-only birth in the operator's cloud account: the
operator's box is not a tenant of its own shards), shard retirement, and the
DNS-to-publish table. Each tenant's MX hostname
(`<slug>.<mailbox_fleet_mx_zone>`, slug format `t<id>` — deliberately
anonymous so DNS names no tenant) is an operator-controlled A record, so
re-sharding a tenant or replacing a burned shard is an A-record change —
tenants never touch DNS after setup. The operator's half of that guidance is
the fleet console's **DNS to publish** table: every record the fleet zone needs —
each shard's A record and PTR expectation, and one A record per live slot MX
hostname — with a live resolution verdict and copy fields. (PTR records are
set where the shard's IP is hosted, not in the DNS zone.)

**Selling slots — order-time auto-enrollment.** The fleet console's *Relay
Hosting product* box creates the sellable product — *Relay Hosting*, linked
`relay-hosting`, on a tier named *Relay* when it has to make one — in one click (store +
server_manager required): a subscription tier whose features grant
`mailbox_fleet_slot` (an existing slot-granting tier is reused) and an
inactive `customer_cloud`-fulfilled product on it — pricing and activating it
are the operator's explicit acts on the product edit page. When a paid order
then provisions the buyer's server, `ProvisionCustomerCloud` hands the
finished site to `FleetProvisionSeeding` (mailbox side) once its agent has
paired: if the fleet service is on, the store is this deployment, and a slot
is granted, it mints a machine API key for the buyer's account (read+write)
and dispatches ONE `fleet_enroll` job on the site's own agent carrying the
three values — the setting names are compiled into `utils/fleet_enroll.php`
on the site, the secret rides the job row redacted and is blanked once the
node answers, and nothing opens a shell. The owner's Server tab then lands on
one-click Enroll; the DNS TXT ownership proofs and the MX edit stay manual by
nature (the customer proving domain control at their own DNS provider).

**A site that can receive only through a relay enrolls itself.** A site with
no mail server of its own (a site container, `mailbox_needs_relay()`) that
holds the three fleet settings enrolls on the relay reconcile's first phase
(*Hosted slot*, `FleetClient::autoEnroll()`), with no person. Each pass looks
at the end state and does whatever is missing: enrolled, `mailbox_receive_mode`
relay, its own domain (from `webDir`, `FleetClient::siteDomain()`) registered
for receiving, and that domain's ownership claim filed and proven (it asks the
fleet to check the TXT record). Its hosted relay row is born enabled, since it
has no other way in; the *Relay cutover* row reports the DNS still to move. A
pass that leaves something undone (a refusal, a claim not yet proven) records
`mailbox_fleet_auto_enroll_failed_time` and the next waits
`FleetClient::AUTO_ENROLL_RETRY_SECONDS` (5 minutes); once everything is in
place it records `mailbox_fleet_auto_enroll_done_time` and does nothing more.
Seeding is best-effort: a failure alerts the ops address and leaves the
provision done — the owner can always enter the credentials manually on the
Settings tab.

**Two ways a slot is granted.**

- **A hosted site's plan.** A sold site we host, on our own account (hosting
  mode operator), gets a slot of its own (`FleetService::site_plan_grants_slot()`):
  a site with no mail server of its own, which is a Starter site in a
  container on a shared host (or a site built with `cvp_no_mail_server`). A
  Managed site, installed on a server of its own, runs its own mail server
  and takes no slot. A site on its buyer's own cloud account has none from
  its plan. Its key is named for its
  provision (`Fleet enrollment #<id>`) and recorded there
  (`cvp_fleet_apk_api_key_id`); re-seeding the site retires only that key.
  The Starter worker and the instance processor queue the seeding when the
  site is built (`cvp_fleet_seed_state`). The slot records its site
  (`mft_cvp_customer_cloud_provision_id`) and is entitled while the site is
  built, not removed, and its hosting not shut down
  (`FleetService::site_entitled()`); one buyer's sites never share a slot, and
  one site's hosting ending leaves the others' slots, keys and mail as they
  are. When the site is removed (its provision or node deleted, or its row
  purged, which leaves `-1` on the slot), or moved to its buyer's own cloud
  account (hosting mode transferred), the reconcile releases its slot
  (`FleetService::siteGone()`, `releaseSiteSlot()`; a site that cannot be
  looked up, server_manager inactive, is not gone): its domain claims are
  revoked, so the buyer's next site can claim the same domain, and the
  buyer's keys for removed sites are retired.
- **The buyer's tier** (the `mailbox_fleet_slot` feature), for any other
  site. Its key is named `Fleet enrollment`; re-minting deactivates the
  buyer's previous one. A subscription carries one slot, so one seeded site
  per buyer: seeding a second such site is refused, naming the site that
  holds the slot (re-seeding that same site is a key rotation). A site that
  has been decommissioned holds nothing — its node row is soft-deleted — so
  the slot is free for the account's next site.

Either key's scope is `FleetProvisionSeeding::KEY_ACTIONS`, the five fleet
actions `FleetClient` calls, so it reaches nothing else of the buyer's account.

A site's own domain then needs an MX naming its slot's mail name and the
ownership TXT while its claim is pending (`FleetService::site_inbound_records()`);
the operator's provisioning publishes them on a name it registered and lists
them for the buyer otherwise (server_manager's `ProvisionSiteInboundMail`). It
never overwrites a record it did not set: one in the way is reported to the
operator on every pass until it is cleared.

Every `fleet_*` action finds the caller's slot from the API key the call is
signed with (`FleetService::callerSlot()`): a site's key (named for a site,
or recorded on one, `FleetService::isSiteKey()`) answers only for that site's
slot, and for nothing once the site no longer counts; any other key answers
for the buyer's tier slot. The reconcile's entitlement ladder asks the same question
of each slot (`FleetService::slotEntitled()`).

**Rebuild carries the spool across the wipe.** The scheduled shard rebuild
closes port 25, flushes the Postfix queue for a bounded window, copies the
per-tenant spools and any still-deferred queue files aside, re-runs the full
provisioning, and restores with a validating pass (strict `<id>.seal` /
`<id>.meta` name pattern, owning tenant's directory, correct ownership, no
exec bits) before reopening 25 — so **no accepted message is ever lost in a
rebuild**; mail not yet accepted waits at senders' MTAs. Self-hosted rebuilds
use the same sequence; N=1 is the same job.

## Mailbox Reader

The Mailbox Reader is a two-pane Gmail-style reader over the stored messages:
a left rail (the mailbox switcher and its folders) and a single main pane that
shows either the conversation list or an opened conversation full-width. It is
a vanilla-JS client (`assets/mailbox_reader.js` + `.css`, cache-busted by file
mtime) talking to the scoped AJAX/API actions listed under **API Surface**.

The reader lives at `/profile/mailbox/mailbox`
(`views/profile/mailbox.php` + `logic/profile_mailbox_logic.php`, mounting
`includes/mailbox_reader_mount.php`) in the theme's chrome. It is the one
place mail is read, by staff and members alike:

- What a viewer sees is their granted mailboxes; a superadmin who has
  confirmed oversight sees every mailbox plus **All mail** and **Unmatched**.
- `?mailbox=N` opens on that mailbox instead of the last one viewed, when the
  viewer's rail holds it (the admin Accounts tab's **Read** buttons use it);
  `?open=N` opens a conversation, and `?compose=ADDRESS` a new message to that
  address (Messages uses it for **Send an email instead**).
- `/plugins/mailbox/admin/admin_mailbox_reader` redirects here, carrying
  `mailbox` and `open`, so admin links land in the reader.
- The page is for any signed-in member. A member with no grants gets a short "no mailboxes are assigned to your
  account" state. Attachment chips point at the member endpoint. The
  plugin's `profileMenu` declares the "Email" entry that puts the page in the
  member menu on every theme and in the apps' navigation. A **gear** at the
  right of the page header holds what the mailbox needs that is neither reading
  nor writing mail: **Filters** (`/profile/mailbox/filters`), **Email settings**
  (`/profile/mailbox/settings`) and **Import old mail**
  (`/profile/mailbox/import`).

The page hands the reader its endpoint URLs (via `window.MAILBOX_READER`);
the endpoints themselves scope every read and write via `MailboxViewer`.

The page also mounts the joinery_ai area AI panel
(`JoineryAiPanel.mount`) into the right column's top slot, where the signed-in
user sees what the AI is doing for that mailbox, approves what it is waiting
on, and switches their AI recipes on or off for the mailbox open in the rail.
Below 1100px the reader has no right column: the panel moves itself into a
slide-over, and an **AI** button appears beside the gear to open it. At widths
that have the column there is no button — the panel is already on the page. The reader exposes the host surface the panel
reads — `window.MailboxReader.currentAddress()` plus a
`joineryareacontextchange` event on every rail switch. There is no panel
or button on a page with no model to run against — none this site can reach
(`AiEndpointRegistry::anyAvailable()`) and no model the member registered for
Fortress mail; they appear once one is set up. See
`plugins/joinery_ai/docs/overview.md` § The area AI panel.

### Phone layout

Below 768px (the kit's header breakpoint) the reader shows one pane at a
time. The conversation list is the default screen; an opened conversation
replaces it, with its own Back arrow; the rail is a drawer that slides over
the list on request. A **scope bar** above the list header names the mailbox
and folder the list is showing with the mailbox's unread count — it is fed
from the same state as the rail highlight — and tapping it opens the drawer.
Picking a mailbox or folder in the drawer closes it; so does its close button,
a tap on the scrim, or Back.

Back (the browser button, a phone's hardware key, an edge-swipe) undoes the
last in-reader step: it closes the drawer if one is open, otherwise it returns
an open conversation to the list, and only then leaves the page. Each step
pushes a marked history entry (`mbxRail`, `mbxReading`) with no URL change; a
reload lands on the list.

The page title, the page padding and the site footer are absent on a phone:
the reader takes the whole screen. Search, the AI button and the gear menu
sit as icons at the right of the scope bar (the reader moves the app bar's
action nodes there, and back, as the viewport crosses the breakpoint); the
search icon reveals the search line under the row, and closing it with a term
in the box cancels the search. The scope bar reads as a dropdown (a caret after
the folder name) and carries the protection chip; the member section nav is
behind the header's hamburger. The list toolbar appears only for a selection
(its bulk actions) or an open search — there is no select-all or Refresh on a
phone — and New message floats as a pill over the foot of the list. Rows are two lines on a phone: sender and time, then subject and
snippet. The row markup is the desktop row's, placed by CSS grid. The contacts panel is not
shown below 1100px. The native apps load this page in their webview in app
display mode (no site header), where the scope bar is the only mailbox
switcher.

### Mailbox-per-address model

**A mailbox IS an address (alias).** `beth@` and `legal@` are two mailboxes
because they are two aliases — there is no separate container entity. Because the
router stores **one `iem` row per (message, recipient)**, every stored row
belongs to exactly one mailbox via `iem_iea_inbound_email_alias_id`.

### Grants and the switcher

Access is an explicit **grant** of a user to an alias, stored in
`ieg_inbound_email_mailbox_grants` (`InboundEmailMailboxGrant`). One alias can be
granted to several users (a shared team `legal@`); one user can hold several
mailboxes. Any user can hold a grant, a member as well as staff: a member reads
the mailbox under **Email** on their profile. Grants are managed on the **alias
editor**: "Users with access" lists every staff user and everyone who already
holds a grant, with a tick to keep or take away each, and "Give another user
access" searches every user of the site (`/api/v1/action/user_search`) and adds
the one picked. On save the editor calls `InboundEmailMailboxGrant::sync_for_alias($alias_id, $user_ids)`,
which diffs the set (insert added, delete removed). Grants cascade-delete with
either the alias or the user.

**Opening a mailbox in use is confirmed first, and every change is written down**
(`MailboxAccessChanges`, `includes/MailboxAccessChanges.php`). Two things hand a
mailbox's mail to someone: a grant, and a forwarding address on the mailbox or in
a filter. A third takes it from the people who have it: the mailbox stops getting
the mail of its address, because it or its domain is renamed, switched off or put
in the trash, or it moves to another domain. That one is written down and not
asked.

A mailbox is *in use* once somebody holds it or it has mail. When an admin who
does not hold it saves a new grant or a new forwarding address, or changes which
mail a forwarding filter matches, the alias editor and the Filters page come back
unsaved, say who uses the mailbox and what the change does, and ask for a tick;
the Gmail filter import asks on its preview, and Enable on a switched-off
forwarding filter asks as its button is pressed. Restoring a mailbox or its domain
from the trash, and switching a mailbox on, write down where it forwards and ask
nothing; a mailbox in the trash is not edited until it is restored. The tick
carries the key of the change that was shown, so it confirms that change and no
other. A filter for every mailbox in a domain asks when one the admin does not
hold is in use.

The models write the record, in the transaction of the change, so a change whose
record cannot be written is not made: a grant's `save()` and `permanent_delete()`
for each person added or removed, `InboundEmailAlias::save()` and
`InboundEmailFilter::save()` for each address that mail starts going to
(`new_forwards()`, `new_forward()`), and `InboundEmailAlias::save()` or
`InboundEmailDomain::save()` for the mailbox's own address once its mail no longer
arrives there. So do `InboundEmailAlias::permanent_delete()`, and
`InboundImapAccount::save()` for a mailbox whose outside account is pointed at
another. The relay is told of the change once, after the commit
(`MailboxAccessChanges::together()`). The record is one `mail_access_change` row
in the general event log with the note `alias={id} domain={id}
change={given|removed|forward|stopped}` and `user={id}`, `to={address}` or
`address={address}`; `alias=0` is a filter for the whole domain. A change with no
signed-in person behind it (an install script) writes none. The holders read the
last 90 days under *Changes to who gets your mail* in their Email settings, admins
at the foot of the alias editor. The editor of a connected (IMAP) mailbox, level
10, writes the same record and asks nothing.

In the 30 days after a [DNS account recovery](../../../docs/account_security.md#dns-account-recovery)
the recovered account gives nobody a mailbox in use, forwards none of its mail
somewhere new, and takes no mail away from it: the mailbox and its domain are not
renamed, switched off or deleted, and its outside account is not pointed at
another. Any of those would leave the address free for a new mailbox, or for the
domain's catch-all, that sends the mail elsewhere. The same models refuse it
before anything is written (`MailboxAccessChanges::recoveryRefusal()`).

The reader's **left rail** is a switcher over the addresses the viewer has been
granted, each independently badged with its unread count, each with its folders
beneath it. Selecting one scopes the whole reader to that mailbox.

The rail lists **where mail lives, and nothing else**. Everything that belongs to a
mailbox sits inside it rather than beside it: the selected mailbox's folders (Inbox,
its own Drafts, All Mail, any tracked IMAP folders, Spam, Trash) are indented under it,
and its contacts are the right-hand panel. An all-access viewer additionally sees one
**Unmatched** box per domain that holds unrouted mail — per domain because catch-all mail
seals to the domain's owner, so a single lumped box could hold mail sealed to several
different people and could state no honest protection level. A box is offered whenever it
holds anything live **or discarded**, since hiding an emptied box would also hide the only
route to its own Trash.

Selecting rows in the list and acting on them sends the whole selection to
`thread_action` as `thread_keys[]`, which expands each key **under the caller's
own scope** and unions the resulting message ids. A key the caller cannot see
contributes nothing, so naming a conversation can never reach it — the same
guarantee the single-`thread_key` path carries, and the mutations re-check scope
in SQL besides.

A debounced search box sits in the conversation-list header. It runs a single PostgreSQL
full-text query (`websearch_to_tsquery`) over the sender, subject, and both
plain and HTML body fields at once, backed by the `iem_fulltext_idx` GIN index
on the matching `to_tsvector` expression. Searching the HTML body directly is
safe: PostgreSQL's text-search parser classifies markup as `tag` and skips it, so
an embedded stylesheet contributes no lexemes and an `<a href>` indexes only its
link text. The expression lives once in `MailboxService::FULLTEXT_SQL` and the
migration builds the index **from that constant** — the index serves the query
only while the two match byte for byte, and a silently-unused index is
indistinguishable from a slow one. Each column in the expression is
`left()`-capped (250 KB per body) because a `tsvector` has a hard 1 MiB limit
and the index is evaluated on INSERT — uncapped, a message with more text than
that is not merely unsearchable but **unstorable**, failing the insert itself. A mailbox whose IMAP feed has discovered
folders also lists them **indented under the selected mailbox** (an "All Mail"
root for the folder-unfiltered view, then each tracked folder); see the Sync
subsection for how membership drives folder contents.

### Threading and shared state

Threading is by `iem_thread_key`, computed at store time by
`InboundEmailRouter::computeThreadKey()` (References first token → In-Reply-To →
own Message-ID → null; a null key is a singleton, keyed client-side as `m:<id>`).
Subject-based grouping for header-less mail is a deliberate non-goal.

**What a page costs does not grow with the size of the mails on it.** The size of a body is
asked before the body is read. For a preview the list reads a body whole only up to 512 KB; of a
larger readable one it reads the first letters, and a larger sealed one shows `Large message`. An
opened conversation carries bodies and address lists from the newest message back, 12 MB in all
(`MailboxService::textsLeftOut()`). A message that did not fit says so where its text would be and
carries `text_left_out` (`size_bytes`, `alone`); with `alone` true the reader offers **Show this
message**, which asks for it by `message_id`. Of such a message a list of addresses over 4 KB stays
behind too, so a reply asks for the message first. One over 8 MB is not shown. Nothing that is
stored is cut.

The row's **preview** is the plain body when there is one, and otherwise the
reading text of the HTML via `MailboxHtmlSanitizer::toReadableText()`. That is a
DOM walk, not a `strip_tags()`: received bulk mail carries its stylesheet inside
the document, and stripping tags keeps the CSS between them, so the preview
would read `a.cta_button{-moz-box-sizing…`. The walk runs in the parser jail
([`DocumentText::parseWithMany()`](../../../docs/document_text.md#sandbox-parsers),
one subprocess for the whole page of rows), never in the request: received HTML
is a stranger's bytes and libxml2 is a C parser. The walk drops `<style>`, `<script>`,
`<head>`, `<title>` and comments with their contents, treats block edges as word
boundaries (table-built mail otherwise reads as `benefitTerms apply`), keeps link
text without the URL, and removes the invisible characters — zero-width joiners,
soft hyphens, combining grapheme joiners, non-breaking spaces — that senders use
to pad a preheader. An image-only message previews as empty, which is honest.
`toPlainText()` remains the separate, faithful plaintext copy of mail *we*
composed, and does render links as `text <url>`.

The **sealed search index** reduces an HTML body the same way, so a sender's
stylesheet is never searchable — otherwise a search for `container` or
`sans-serif` matches every newsletter in the mailbox. Changing what
`MailboxIndex::rowContent()` indexes changes what a stored index holds:
`purgePersisted()` the affected owners so the next unlock rebuilds, or the old
text keeps matching.

A list row also carries a **paperclip** between the subject line and the time
when any message in the thread has a real attachment — `has_attachment` on the
thread payload, from one id-only query over the page's messages
(`MailboxService::messageIdsWithAttachments()`). Inline `cid:` parts do not
count: they are body content, not something the reader would go looking for, so
a message whose only "attachment" is an embedded signature image shows no clip.

Read/star state lives **on the message row** (`iem_is_read`, `iem_is_starred`,
`iem_read_time`) — not in a per-viewer table. On a shared mailbox this means read
state is **shared** among everyone with access (team-inbox semantics: you see
what a colleague already handled). Opening a thread marks it read for everyone on
that mailbox, and so does the reload of the open thread after a send, which can
bring in a reply that arrived while yours was being written. In an open thread the
newest message and every unread one are expanded; the rest are collapsed. Read/star state is a property of the mailbox row, shared by everyone
granted access to it.

### Sender names

`iem_sender` holds who a message is from, as `"Name" <addr>` or the bare address.
One rule reads it on every road a message comes in by, `MailAddressList::oneSender()`:
a `From` line names exactly one address, or it names none.

- Quoted text and comments are blanked first, and the address is what is left: one
  `<...>`, or one bare address. `From: "Support <billing@paypal.com>"
  <thief@evil.example>` is from `thief@evil.example`; so is the same line with the
  false address in a comment behind the real one, or in an encoded word. Decoding
  comes last.
- Two addresses, two `From` lines that differ, a quote or comment that never ends, or
  a space, hidden mark or sign that draws nothing inside the address: the line names no
  single sender. `iem_sender` is then `(unreadable sender)`, the message itself is kept
  as it came (Show original), and the address is empty for everything that would use it:
  reply, contact lookup, sender record, a forward's `Reply-To`. A forward carries the
  line on as `X-Original-From`. A mail rule that files or removes mail looks at the line
  as it came as well; one that lets mail through does not.
- An address may have its front in quotes (`"ab..c"@x.example`), as long as nothing in
  the quotes could be taken for more than that.
- `senderText()` writes the stored text. The name is a stranger's: quotes, angle
  brackets, backslashes, control characters and the marks that turn or hide text
  (U+202E and its kind) are taken out of it, and a name that is the address is
  dropped. At 496 bytes it is the name that is cut, never the address.

| Road | What is read |
|---|---|
| Postfix, provider webhook, relay, archive import | the `From` header, in `parseEmail()` |
| Collected mail (IMAP) | the `From` header of the fetched header block |
| Joinery Direct | the address the sending site signed (the envelope's), with the name from the header part; an envelope address not written as one is stored as `(unreadable sender at DOMAIN)` and never counts as a contact |
| Fortress mail from a relay | the `From` header, by the browser or phone that opens it: `assets/mail_addresses.js`, `MailSender.swift`, `MailSender.kt` |

`tests/fixtures/one_sender_cases.json` is the list of lines all four copies of the rule
must read alike; change them together.

What is shown comes back through a stricter reading (`storedSender()`), because a stored
text may also be a decoded line, in which a quote or bracket out of the name looks like
one of the line's own. It takes what `senderText()` writes, a plain name before one
bracket with no other address in front, or a bare address; a text longer than 496 bytes
was cut, and shows no address. Contacts read their addresses the same way. Name and address stand in a `<bdi>`
each, so nothing in a name can turn the address beside it, and a name that is itself
written as an address gives way to the real one in the list.

The reader's list column shows the name and keeps the address on the row's hover
title. With no display name at all, the **sending organization** is the label —
`hello@fireworks.ai` reads as `Fireworks`, since the local part of automated mail
(`no-reply`, `meet`, `product`) identifies nothing. The organization label is the
last host label below the public suffix, which drops infrastructure subdomains for
free (`accounts.google.com` → `Google`). The exception is a consumer mail
provider, where the person is the only identity available, so the local part is
used instead (`jeremy.tunnell@gmail.com` → `Jeremy Tunnell`, never `Gmail`).

That exception covers only what could actually be somebody's mailbox. A **role
address** — `no-reply@`, `support@`, or anything carrying a no-reply marker
(`AmericanExpress-no-reply`) — is infrastructure, and an address **below** a
provider's own domain is the provider writing rather than one of its users, since
a personal mailbox never lives at a subdomain. Both fall back to the organization:
`no-reply@notify.proton.me` reads as `Proton`, not `No-Reply`.

All four lists live at the top of `mailbox_reader.js`. The same rules are mirrored
in the native mail kits (`MailDisplay` in `ios/joinery-kit/.../MailModels.swift`
and `android/joinery-android-mail/.../MailModels.kt`) so one message reads the same
in the app and the browser — change them together. Each of the three has its own
guard: `plugins/mailbox/tests/sender_name.mjs`, `MailParsingTests.swift`, and
`MailParsingTest.kt`.

An open message shows the name **and** the address (`senderFull()`). A display
name is only ever as trustworthy as the domain behind it, and the domain is the
part that survived DKIM.

### The viewer seam

`MailboxViewer` (`includes/MailboxViewer.php`) answers *who is looking and what
may they touch*:

- `accessibleAliasIds()` — for an all-access viewer, **every** alias
  (oversight: every mailbox plus a merged "All mail" view that also surfaces
  unmatched NULL-alias mail); otherwise the aliases the viewer holds a grant
  for. **All-access is deliberate**: `isAllAccess()` is true only for a level-10
  account with a second factor enrolled and a step-up marker on this browser
  session younger than `mailbox_oversight_stepup_minutes` (1 to 60; the marker
  itself lives one hour, so 60 is the ceiling). `fromSession()` decides it from
  the live session (`withOversight()`); a viewer built with `forUser()` has no
  session and is never all-access, so a board, a recipe or a mail program acting
  for a level-10 person reads the mailboxes that person holds. `oversightState()`
  says why a viewer is not all-access (`needs_stepup`, `needs_second_factor`,
  `none`), the switcher payload carries it, and the rail offers *Every mailbox
  (confirm it is you)*, a link to `/profile/verify-stepup?return=`, or the way to add a
  factor. The forensic page sends an unconfirmed level-10 viewer to confirm; a
  download of a mailbox they hold no grant on answers `requires_stepup`.
- `scopeAliasIds(?int $aliasId)` — the **single** place audience becomes a query
  filter: an accessible alias → `[id]`; a null selection → the full accessible
  set; a non-accessible alias → `[]` (matches nothing). The superadmin "All mail"
  unconstrained case is handled in `MailboxService`, gated by `isAllAccess()`.

`MailboxService` funnels **every** read and mutation through the viewer's scope,
so a crafted id/thread/alias for an un-granted mailbox returns nothing and mutates
nothing. `MailboxViewer::forUser($user_id, $permission)` builds a viewer
independent of the session.

**Reading mail you hold no grant on is written down.** A read is *foreign* when
an all-access viewer reaches a message's content without holding it
(`MailboxViewer::holdsMessageRow()`: no grant on its mailbox, not its sealed
owner, not the draft's author), or the message belongs to no mailbox. Each such
read lands as one `mail_foreign_read` row in the general event log
(`MailboxReadAudit`, `includes/MailboxReadAudit.php`), one row per mailbox
touched, with the note `alias={id} domain={id} surface={word} count={n}
ids={list}`: metadata only, never a subject, an address or a body. The code that
authorized the read writes it, after the scope decision and before the content
leaves: `getThread()` (surface `thread`), `listThreads()` (`list`, the previewed
messages), the source, original, attachment, attachment-text, forensic and
sender-context pages, a saved draft opened in the composer (`draft`), a download
started (`export`, with the count) and `query_model` over `InboundEmailMessage`
(`ai_query`; the worker of a chat turn is told who sent it). The attachment retrieval
helper itself never writes one: it does not authorize and unattended work calls
it too. The reader is the person really there (`Access::person()`): an
administrator who came into the holder's account with **Log in as user** is
written down under their own name, unless they hold the mail themselves. A grant
holder is never written down, a member cannot reach a foreign message at all, and `mail_fetch` builds a grant-only viewer so a program never
can either. The write runs under `SystemBase::server_initiated_write()` and is a
declared content-free write (`SealedEgressGuard::contentFree('mail_read_audit')`),
so a page that has already opened sealed mail still records the row.
`MailboxReadAudit::parseNote()` reads a note back with every value checked, and
`forMailbox($alias_id, $days)` lists a mailbox's reads over the
`(evl_event, evl_create_time)` index; the member's Email settings page shows
them under *Who has looked at your mail*, by person and day, for the last 90
days. Nothing on that page deletes a row.

**A person's hour of mail content is bounded.** Every surface that hands a
viewer message content, foreign or not, first notes it with `MailReadBudget`
(`includes/MailReadBudget.php`): the thread (`thread_logic`), a page of previews
(`thread_list_logic`), the source, the original, an attachment and its text, the
forensic page, a download started (as its message count), `query_model` rows
(against the acting person) and a mail program's `mail_fetch` (whole messages
one each, a header fetch one page). The ledger (`MailReadLedger`,
`mrb_mail_read_ledger`) holds one row per person, credential kind, hour and
message, written `INSERT … ON CONFLICT DO NOTHING`, so a message opened ten
times in an hour is one; the window is the current hour and the one before.
Three credential kinds are metered apart (browser, device, app), so a program's
first sync never spends the browser's budget. Sealed mail counts like plain
mail: the count is taken at the viewer surface, which the search fold and the
drains never cross, so it bounds a stolen session's use of an open window
without touching the unseal daemon's rule. The thresholds are the plugin's
settings `mailbox_read_budget_soft` (notify the account once per window and log
`mail_read_budget_soft`), `mailbox_read_budget_hard` (the browser pauses),
`mailbox_read_budget_app_hard` (devices and programs together pause) and
`mailbox_read_budget_pages_hard` (browser list pages); 0 turns one off. A pause
writes no ledger row and one `mail_read_budget_hard` event row per window. On
the browser it answers `requires_stepup` and the reader goes to confirm and
comes back; a fresh step-up stamp restarts the count from the stamp for that
session. An account with no second factor is told to wait for the hour, and
where a second factor is added. A program's pause is a 429 with `Retry-After`
(the action names its status with `http_status` and `retry_after_seconds` in
the refusal's data), which the mail gateway turns into `NO [LIMIT]`, so the
program backs off and nothing is served in a message's place. Unattended work
never calls the budget: the cron export build, the deferred-work consumers, the
DEK prefetch, the re-key and the rebuild hand no content to a viewer. The
ledger is kept `mailbox_read_ledger_retention_days` (two) and swept.

**What each view holds** is defined once, in `MailboxService`:
`viewScopeSql(int $aliasId, string $view, ?int $labelId = null)` answers one
WHERE fragment over `iem_` for `inbox`, `sent`, `drafts` (the viewer's own),
`archive`, `spam`, `trash`, `all` or `label`, built from the same fragments
(`INBOX_SQL`, `SENT_SQL`, `ARCHIVE_SQL`, the spam and label conditions) the
reader's list composes its own query from. Other readers of a mailbox's folders
— the `mail_apps` plugin's IMAP folders — ask it, so "what Inbox means" cannot
drift.

**Mail a program composed.** `MailboxSender::sendRaw(InboundEmailAlias $alias,
string $raw_mime, string $mail_from, array $rcpt_to)` sends a whole MIME message
and envelope as the mailbox, through the same pipeline as a reader send: the
message is carried over part for part into an `EmailMessage` (From must be the
mailbox; the envelope decides the recipients, extras becoming Bcc; the
Message-ID kept when it names the mailbox's domain), so it leaves signed as this
mailbox. A message signed or encrypted as a whole (PGP/MIME, S/MIME) is refused.
`MailboxSender::storeRawOutbound(InboundEmailAlias $alias, string $raw_mime)`
stores one as Sent without sending, through the same store an archive's Sent
mail takes. `MailboxDrafts::saveDraft()` takes a part given as bytes (`name`,
`type`, `bytes`, `content_id`) as well as an HTTP upload, for a program's draft
parsed from its MIME.

### Permissions

The endpoints (`ajax/mailbox_*.php`) require a **signed-in session** — any
member — and `MailboxViewer` is the sole authority on which mailboxes a viewer
touches: grants partition mailboxes per user, and permission-10 superadmins are
all-access (every mailbox plus "All mail" and the per-domain "Unmatched" boxes). The admin page itself
stays permission-5, and grant management (the alias editor) is admin-only.
Reply/Reply-All/Forward are gated by `MailboxViewer::canCompose()` — a grant
means full access to the mailbox, reading it and sending as it, so any viewer
with at least one accessible mailbox may compose; per-alias send scope is
enforced inside `MailboxSender`.

### Endpoints

All endpoints are `/api/v1` actions (POST, browser-session credential: session
cookie + `X-Joinery-Csrf`). The reader consumes the response envelope's `data`.

| Action | Purpose |
|--------|---------|
| `mailbox/mailboxes` | switcher: accessible mailboxes + unread |
| `mailbox/thread_list` | thread list (`alias_id`, filters, `page`) |
| `mailbox/thread` | messages in a `thread_key` (with bodies), or one of them by `message_id` |
| `mailbox/thread_action` | mark read/unread, star/unstar, delete — accepts `ids[]`, a `thread_key`, or a whole selection as `thread_keys[]` — each expanded server-side |
| `mailbox/send` | multipart: send a reply / reply-all / forward / new message AS the mailbox; stores the sent copy (`sent`, `outbound_id`, optional `warning`) |
| `mailbox/message_source` | the original RFC822 source of one message, for **Show original** |
| `mailbox/message_timeline` | everything recorded about one message as an ordered event list, for **Show logs** (`refresh_delivery=1` re-asks the carrier) |

HTML bodies stay sandboxed — stored mail is fully attacker-controlled. The
reader's frame carries `sandbox="allow-popups allow-popups-to-escape-sandbox"`
and nothing else: no `allow-scripts` and no `allow-same-origin`, so no script in
a message runs and the frame reaches neither the session nor the page around it.
The two popup grants are what make a link in an email clickable — `allow-popups`
lets the frame open a tab at all, and `allow-popups-to-escape-sandbox` keeps the
opened site from inheriting the frame's restrictions and loading broken. The
reader splices `<base target="_blank">` into the message document (after the
sender's `<head>`/`<html>`/doctype, so the frame stays out of quirks mode), which
sends every link to a new tab rather than navigating the message frame itself.
Browsers imply `rel=noopener` on `target=_blank`, so the opened tab gets no
handle back on the reader. The admin detail page
(`admin_mailbox_message.php`) is a forensic view and grants nothing: its
`sandbox=""` frame leaves links dead on purpose.

### The message kebab: Show original, Download .eml, Print, Show logs

Every message card carries a kebab (⋮) in its top-right corner, on both mounts:

| Item | What it does |
|------|--------------|
| **Show original** | the message exactly as it arrived, headers and all, in a modal with a Copy button (`mailbox/message_source`) |
| **Download .eml** | the whole message as a `message/rfc822` file, named from the subject: the original where one is stored or can be fetched, otherwise a rebuild marked `X-Joinery-Rebuilt: yes` |
| **Print** | a print sheet — addressed header block, body, attachment names — opened in a new tab and printed on load |
| **Show logs** | the message timeline — every recorded event about the message, oldest first (`mailbox/message_timeline`); see [The message timeline](#the-message-timeline) |

Every one of them scopes the read to the caller's own grants exactly as the
reader does (a NULL-alias catch-all message stays superadmin-only), so a member's view
and a superadmin's all-access view give the same answer through one route. The two exports live at `/profile/mailbox/original`
(`logic/profile_original_logic.php` gates, `includes/message_export.php`
renders); `format=print` picks the sheet, and the `.eml` download is the default.

**Where the original comes from.** The thread payload's `original_source` says
what each message can answer with, and the menu follows it rather than offering
dead ends (`specs/mailbox_show_original_coverage.md`):

- **`stored`** — a whole RFC822 original is stored here (a raw-storage
  fallback shape, or a legacy inline row). Both items show.
- **`imap`** — a reference-backed message (`iem_raw_storage_driver` =
  `remote`) whose source account is still connected: the true original is
  fetched live from the source mailbox by its locator (Message-ID fallback if
  UIDVALIDITY changed), passed through, and never persisted. Both items show;
  a message since expunged at the source gets an honest message instead.
- **`headers`** — a lean record: push ingest splits attachments into Files and
  discards the raw, but retains the wire header block in `iem_raw_headers`
  (sealed like the body on a sealing mailbox). Show original renders the
  headers plus the decoded text body and labels it a reconstruction. Rows
  stored before header retention have no header block and answer `none`.
- **`none`** — no Show original; Print always appears — it works from the
  parsed body.

**Download .eml is on every message the server can read**, whatever its
`original_source` (`mailbox_message_bytes()` in `includes/message_export.php`):
the stored original, else the original fetched live from a connected source,
else a full rebuild from the retained header block (or headers made from the
row's fields), the bodies and every attachment — `MessageRebuild`, the same
bytes a mail program is served (`plugins/mail_apps/docs/overview.md` § Whole
messages). A rebuild carries `X-Joinery-Rebuilt: yes` at the top, so it is never
mistaken for the original; the sender's DKIM signature does not verify against
it. A reference-backed row whose source can no longer answer is rebuilt from
what is kept here. A sealed message with the vault shut gets an honest page
asking for the unlock, and an end-to-end (Fortress) message has no server
download — its owner's browser builds it in a mailbox download (**Downloading a
mailbox**).

Two more limits worth knowing: Show original cuts off past **1 MB** and names the
full size (a message with attachments is mostly base64, and the whole of one
belongs in the download); and a sealed stored original or header block on a
protected mailbox needs an open unlock window, where a locked one answers
`{locked:true}` and the modal offers the one-tap ceremony before asking again —
the same contract as reading a sealed body. The live IMAP answer needs no
window: the seal protects the local copy at rest, and those bytes come straight
from the source mailbox to a viewer already scope-checked for the message.

**The print sheet is the one place received HTML is not sandboxed.** It cannot
be: a browser prints only the visible slice of a scrollable frame, and the
frame's opaque origin is exactly what stops us measuring its content to size it.
So the sheet inlines the body through `MailboxHtmlSanitizer::sanitizeForPrint()`
— run in the parser jail, like every read of received HTML — an allowlist that
keeps what an email's layout is made of (tables, alignment
attributes, inline styles) and drops everything that executes, fetches, or
escapes the attribute, including `<style>` blocks and any style value carrying
`url()` / `expression()` / `@import`. Images survive only with an `http(s)` src;
`cid:` parts are already signed URLs by then. The response then carries a
`Content-Security-Policy` allowing no script beyond the sheet's own nonce'd
print call and no network fetch beyond images, so a miss in the sanitizer is
still not an execution. `plugins/mailbox/tests/print_sanitizer_test.php` holds
that contract.

### Reply / Forward / New Message

From an open conversation, **Reply**, **Reply All**, and **Forward** compose a
message sent **as that mailbox**, threaded into the conversation, with the sent
copy stored so the thread reads as a back-and-forth dialog (outbound messages are
labelled "Sent"). A **New message** button (the reader's list header, and the
mailbox screen's toolbar on iOS) starts a conversation from scratch instead —
see "New message" below for what differs.

- **Which message is answered.** The chips at the bottom of the conversation
  answer its latest message. Every message also has its own reply arrow (beside
  its time) and Reply / Reply all / Forward at the top of its ⋮ menu, which
  answer that message: it is quoted, and the threading headers name it as the
  parent. The compose opens at the bottom of the conversation either way, with a
  line under its title naming the message ("Replying to Ann, 3:14 PM"). Replying
  to your own Sent message addresses the people it went to, not the mailbox.
  An end-to-end message not yet opened in this browser offers none of these.
- **Compose UI.** A single `FormWriter` form is rendered once in the reader
  (hidden) and the reader's JS shows it, populates To/Cc/Subject and the quoted
  context, and submits it by `fetch` so the page never reloads.
- **The quote in the composer.** A reply or forward opens with the message it
  answers below the writer's text: a reply's folded behind **Show quoted text**
  (the "On Tue, Dec 1, 2026 at 10:00 AM EST, … wrote:" line and the message in a
  blockquote), a forward's open (its header, Cc included when the original had
  one, and the message). The date is written in the browser's time zone, which
  the send posts as `quote_tz` so the server's quote says the same time. It is read from the conversation as this browser holds it
  (an end-to-end message once opened here) and rebuilt in an inert document from
  the tags the server's sanitizer keeps, layout blocks as lines; scripts,
  styles, frames, forms, images and media are left out, an image keeping its alt
  text. While the quote is exactly as placed, the send and the draft carry the
  writer's text alone (`quote=original`) and the server adds the original with
  its formatting and images, as for any client that sends no quote. Once the
  writer edits or deletes it, or writes below it, they carry the whole body
  (`quote=in_body`) and the server adds nothing but the quote bar on its
  blockquotes; a forward's inline images then go as ordinary attachments, since
  the body no longer shows them. A draft keeps which: an untouched one gets its quote
  placed again when it reopens, from its conversation; an edited one reopens as
  written. **Reply All**
  puts the sender in To and everyone from the message's `to` + `cc` lists in Cc,
  minus the mailbox's own address and the sender; a row with neither list
  stored offers only its routing address. The open message shows a `to` line
  and, when the message carried one, a `Cc:` line, each entry in its own span. The form is
  rendered with `csrf => false` (FormWriter's single-use, 2-hour token would
  break a second compose in a long-lived reader); the send is an API action, and
  carries the browser session's `X-Joinery-Csrf` header as every one does.
- **Identity & transport.** The `send` action (`logic/send_logic.php`, through `MailboxSender`) resolves the mailbox to a
  transport with `resolveOutboundTransport()` and sends through the one
  `EmailSender` pipeline. An **IMAP-source** mailbox (a connected account) sends
  through the feed's own SMTP as the feed address; a **hosted alias**
  (`alias@our-domain`) sends through the platform's active provider as the alias,
  with the domain's DKIM/SRS. Sending is gated by the same grant that governs
  reading the mailbox.
- **Threading.** Replies set `In-Reply-To`/`References` on the wire from the
  replied-to message; the stored outbound row reuses the conversation's
  `iem_thread_key` (a singleton original is given a real thread key on first
  reply so the two group). A forward starts a fresh external thread (no reply
  headers) but still files into the conversation locally.
- **Forward attachments.** The original's attachments are re-attached: an
  IMAP-source original loads its `ima_` manifest and fetches each part on demand
  (`ImapIngestor::fetchPart`); a hosted original parses `iem_raw_message` with
  `Horde_Mime`. If a reference-backed original is no longer in the source mailbox,
  the forward fails with a clear message rather than sending an empty body.
  User-uploaded attachments ride along in every mode.
- **Uploading new attachments.** `POST
  /api/v1/action/mailbox/send` accepts the identical multipart
  `attachments[]` field (a multipart POST leaves `php://input` empty, so the
  dispatcher falls back to `$_POST` and PHP fills `$_FILES` natively — no
  transport change needed), and the iOS reply/forward sheet attaches from
  Photo Library or Files the same way. Every surface enforces the same caps
  (`MailboxSender::MAX_UPLOAD_FILES` / `MAX_UPLOAD_BYTES` / `MAX_TOTAL_BYTES` —
  10 files, 10 MB per file, 25 MB total including any re-attached forward
  originals); a cap breach fails the whole send so a partially-attached email
  never goes out. On success each upload persists as a private `File`
  (`fil_source = email_attachment`, owned by the sending user) with an `ima_`
  manifest row on the new outbound message, so the sent copy shows what was
  attached in every reader (web, admin, iOS) with no separate rendering path.
  Downloads authorize the same way as any other mail attachment: via the
  message's mailbox grant, not `File` ownership.
- **The stored copy.** Each successful send is persisted as an
  `iem_direction = 'outbound'` row (sender = mailbox address, recipient = the
  To/Cc list, `iem_is_read = true`) so the conversation renders from the local
  row immediately — no poll needed. A failed send stores **no** row and surfaces
  the error inline; the draft stays in the panel to fix and resend. On a
  sealing mailbox the row is inserted with empty content, sealed, and only then
  given its Message-ID and thread key: a reply or forward has opened the sealed
  original by then, and `SealedEgressGuard` refuses a long plain string on an
  INSERT but accepts it on a row sealed to the same owner.
- **The result.** `mailbox/send` answers `sent: true` with the row's
  `outbound_id`. Once the carrier has taken the message nothing fails the send:
  a Sent copy that cannot be stored comes back as `sent: true`, `outbound_id: 0`
  and a `warning` the reader shows (the message has left; the copy is in the
  account's Sent folder and arrives with the next sync, or there is no copy and
  the person is told not to send again). A failure before the hand-off says the
  message was not sent. Both name a short reference (`mbx-` plus six hex digits)
  that appears beside the cause in the error log.

### New message

A fourth compose mode, `mode=new` (`MailboxSender::MODE_NEW`), starts a
conversation with no source message to reply to or quote:

- **Identity.** `alias_id` (not `source_id`) picks the sending mailbox,
  gated by the same `MailboxViewer::canAccess()` grant every other mode
  uses — a grant means full access: read the mailbox and send as it. The
  web reader's From selector and the iOS From picker are both populated
  from the viewer's already-loaded mailbox list (no extra fetch) and
  always show, even with a single grant, as a plain statement of the
  sending address rather than a control to hunt for.
- **Subject and body.** Sent exactly as entered — no Re:/Fwd: prefix, no
  fallback subject, and no quote block (there's nothing to quote).
- **Threading.** No `In-Reply-To`/`References` headers go out. The stored
  row's `iem_thread_key` is the new message's own Message-ID — the same
  "singleton thread" rule inbound ingest uses for a first-contact message
  — so when the recipient replies, their `In-Reply-To` resolves back to
  that key and the reply files into this same conversation, not a new one.
- **Uploads.** `attachUploads()` runs in every mode, so a new message can
  carry attachments with no extra work.

### Rich text, Bcc, and inline images

The composer body is a vanilla `contenteditable` editor with a small toolbar
(bold / italic / underline, bulleted & numbered lists, link, clear formatting).
On send the client posts `body_html`; the server sanitizes it against a strict
allowlist (`MailboxHtmlSanitizer` — `p br div b strong i em u a[http/https/mailto]
ul ol li blockquote img[cid:]`; everything else unwrapped, every other attribute
stripped) and derives `iem_body_plain` from the sanitized HTML. The plaintext
`body` param still works unchanged for degraded clients, so the `send` contract
stays backward-compatible.

**Bcc** hides behind a toggle next to Cc. It is delivered as true envelope Bcc and
stored on the outbound row in its **own sealed column `iem_bcc`** — never merged
into `iem_recipient`, so a reply-all on your Sent copy can never re-leak a bcc'd
address. The Sent view shows a separate "Bcc:" line.

**Inline images** paste or drag into the editor. Each rides in `attachments[]` with
an `inline_manifest` (local-id → filename); the server embeds it with a minted
`Content-ID`, rewrites `cid:{local-id}` in the stored/sent HTML, and persists it as
an `ima_is_inline` manifest row — so the Sent copy's inline art renders through the
same `resolveInlineImages()` path as received inline images.

### Drafts

Drafts are `iem_inbound_email_messages` rows with `iem_direction='draft'` — no new
table (`MailboxDrafts`). A draft carries the From alias, subject/body, `iem_recipient`
(To + Cc), `iem_bcc`, and a sealed JSON `iem_draft_state` (`{mode, source_id, to, cc}`, plus
`quote: in_body` when the body holds a quote the writer edited)
that restores the exact fields on reopen. The composer autosaves (debounced, on close,
and on `beforeunload`); the first save creates the row, later saves update it.

**A draft is personal compose state, owned by its author** (`iem_draft_author_user_id`):
every read/write is scoped to that user, so a co-grantee of a shared mailbox and an
all-access superadmin can neither see the draft in the Drafts rail/count nor open, edit,
send, or delete it, nor read its source, timeline or attachments by its number
(`MailboxViewer::canReadMessage()`). The author column is cleared when the draft morphs to an outbound row.

The compose panel closes two ways: the **× is save-and-close** (the panel is always safe
to close — it persists and keeps the draft), and a separate **🗑 discards** after a
confirm (hard-deletes the row, its attachment manifest, and the backing Files). On send
with `draft_id`, the draft **morphs into the Sent row** in place — direction flips, the
final From alias/domain are written (a mid-draft From change files the Sent copy in the
right mailbox), and the already-uploaded attachments are reused — or the draft is deleted
in the Gmail pending-Sent-ingest case. One request at a time sends a draft. A send that
names a draft which is no longer there sends nothing (`MailboxDraftRefusal`), since
without the row it would leave out the attachments saved with it: HTTP 422 with
`data.reason` `draft_sent` (it already went), `draft_gone` (sent or deleted elsewhere, or
not this person's) or `draft_sending` (another request is sending it). What was typed
stays in the compose window, which names the files to attach again and, once the writer
confirms, sends the rest as a new message by leaving `draft_id` out. `draft_get` answers
`draft_sent` and `draft_gone` the same way: a Fortress compose, which opens the draft's
saved files itself before it sends, asks there when they cannot be fetched.

Attachments persist onto the draft on save; the save response returns the authoritative
attachment list so the client never re-uploads bytes it already sent, and a saved chip's
× removes one part (`draft_attachment_delete`). Pasted **inline images** persist as inline
manifest rows carrying their local id as Content-ID; reopening a draft resolves each
`cid:{id}` to a signed URL so the image renders in the editor, and sending re-embeds the
stored bytes under the same Content-ID. Removing an image from the editor prunes its
stored part on the next save.

A sealed draft re-seals its content under the SAME per-draft DEK on every save (reused
in-window) so its attachments stay readable; autosave never blocks on the unlock window
(a fresh public-key seal needs no window). Sending a sealed draft unwraps that DEK once,
up front — a closed window fails loudly before anything reaches the wire (`locked:true`,
prompting a one-tap unlock), never delivering a message shorn of its sealed attachments.
A From change from a sealed to a standard mailbox clears `iem_content_sealed` but retains
`iem_sealed_key`, so the draft's already-sealed attachments stay decryptable.

Each mailbox has its own **Drafts folder** in the folder rail, beneath its Inbox, carrying
that mailbox's draft count. Every draft is bound to a From mailbox at save time
(`MailboxDrafts::save()` rejects one with no alias), so a draft always has exactly one place
to live and none can be stranded. The folder lists via `thread_list` `drafts=1` with the
mailbox's `alias_id`; passing no alias keeps the cross-mailbox form. An unmatched box has no
From identity and so gets no Drafts folder. Every other view/query, the FTS index, IMAP
dirtiness, and AI triage/scan/schedule exclude `direction='draft'`.
Because a morphed draft keeps its message id (now below the FTS high-water mark), each
mailbox owner's search bookkeeping carries a **refold queue** (`imi_refold_ids`) — the
sent message is explicitly re-indexed on the next fold so it becomes searchable.

### Signatures

Each grantee sets a per-mailbox compose signature (`ieg_signature` on the grant —
sanitized HTML, **not sealed**: a signature is a cleartext template on every outgoing
message). They are written on the **Email** settings section
(`/profile/mailbox/settings`, the plugin's one row in the member settings rail
and a gear-menu item on the mailbox): one rich editor per mailbox the member
holds a grant on, saving through
`mailbox/signature_save` (own grant only), which sanitizes the HTML and answers
with what it stored — so the editor shows what a message will actually carry.
A mailbox two people share carries a signature for each of them.

The `mailboxes` payload carries each mailbox's signature; on compose open the client
inserts it into the editor above the quote, where the user sees and can edit it before
sending — the server does no injection.

### Contacts + recipient autocomplete

A contact store (`imc_mailbox_contacts`, `MailboxContact` / `MailboxContacts`) holds the
addresses a user chose to keep. **Mail traffic never writes to it.** The only two ways in
are a hand-add (`imc_source` `manual`) and a vCard / Google CSV import (`import`); sending
and reading file nobody. That is deliberate: anyone who can send you mail could otherwise
put themselves in your address book, and a list that fills itself with spam senders is no
use for what it is for — offering the people you meant to write to. `MailboxContacts`
enforces this in its shape, exposing only `manualAdd()` and `import()` as writers, and the
`contacts` test asserts that public surface so a traffic-driven writer cannot creep back.

Contacts belong to **one mailbox** (`imc_iea_inbound_email_alias_id`), not to the account:
composing from a work address never suggests what is kept in a personal one. The same
person added on two mailboxes is two rows, which the store treats as normal — it is a
cache, not a person record. An add lands in the mailbox it was made from, and one naming
no mailbox is refused rather than stored where no mailbox-scoped read would surface it.
Scope is a property of the row, not of the sealing: a row seals to the **adding user's**
vault, so two grantees sharing one mailbox each keep their own contacts, readable only by
them.

**A contact has no level of its own: it takes its mailbox's.** A row is sealed
(`imc_address` / `imc_display_name` under a per-row DEK, to the adding user's vault) when
that user holds a vault **and** the mailbox seals content (`InboundEmailAlias::seals_content()`,
Private or Fortress); on a Standard mailbox a vault holder's contacts are plaintext, because
the mail beside them is. Dedup is `imc_address_hash` — a keyed blind index on a sealing
mailbox (never leaks the sealed address), plain SHA-256 otherwise. The hash covers the
**mailbox and the address together**, which is what makes the existing `(hash, user)` unique
constraint mean one row per (user, mailbox, address) without a composite key over an
encrypted column.

A mailbox's level change takes its contacts with it. `MailboxContactConvergence`
(`includes/MailboxProtectionLevel.php`) converges every row whose seal state disagrees with
its mailbox's posture, in **each adding user's own window**, in both directions: the digest
is keyed only on a sealing mailbox, so it is rewritten with the content (the keyed form needs
the user's index key, the plain form the decrypted address), and a sealed row beside a plain
digest would hand an attacker with the database a dictionary attack on the address. The
driver is the vault's deferred work (consumer `mailbox_contact_level`), so the rows converge
wherever the adder is next unlocked; a row that fails is stamped (`imc_level_attempt_time`)
and passed by for an hour; a row whose new digest matches one the user added after the flip
is merged into it (use counts summed). The raise and lowering receipts name the contacts
still to converge. Under a Fortress mailbox the contact list stays server custody — opened in
the adder's window, readable by the server then — and the Fortress card says so; the
alternative, contacts in the `mail` client-custody vault, would stop autocomplete, the contact
panel and the Joinery Direct contact gate from answering server-side.

The composer fetches the whole (small) decrypted list for one mailbox and filters it
client-side for To/Cc/Bcc autocomplete (no server prefix-search over ciphertext); a locked
vault makes autocomplete silently absent. Changing the **From** selector re-fetches the
list for the newly chosen mailbox, so suggestions always follow the address being written
from. Addresses already typed are left alone — only the suggestion list changes.

Because nothing files itself, a row's mere presence means the user put it there — there is
no seen-vs-saved distinction to report. `MailboxContacts::lookup()` returns how the row got
there (`manual` or `import`) and when. Adding an address already held bumps the existing row
rather than inserting a second: a hand-add re-stamps an imported row `manual` and fills a
display name the import never carried. An add that cannot be written — a sealed store whose
vault window has closed has nowhere to put the address — returns false, so the reader reports
a failed add instead of appearing to have saved it.

### The right column

The aside on the right is a stack of panels, one per slot: `#mbx-context-ai`, which a
plugin docks its own panel into (the joinery_ai panel, when that plugin is active), and
`#mbx-context-people`, the reader's own contact panel below it. The column shows while
**either** slot holds something and narrows to a labelled spine only when **every** panel
in it is collapsed, so one open panel keeps the column its full width. It is not shown
below 1100px at all.

A docked panel and the column know two things about each other and nothing else: the panel
marks its root `data-collapsed` and fires a bubbling `joinerypanelcontent` event when what
it holds changes; the column answers by setting `data-spine` on each slot when it has
narrowed. That is the whole contract — see `plugins/joinery_ai/docs/overview.md` § The area
AI panel.

### Contact panel

The reader's own panel in that column is where contacts live — the left rail lists **where
mail lives**, and a contact store belongs to a mailbox rather than sitting beside one. The
panel has two states over the same element:

- **On the list view** — the selected mailbox's contacts, each with a pencil that opens it
  on the [Contacts page](#contacts-page), and a pencil in the header that opens that page
  for the mailbox. A sealed store with the window shut shows a quiet note and an Unlock
  button. **Collapsed by default**, since it is reference material rather than the task at hand;
  the open/closed choice is remembered across visits. A view with no one
  mailbox behind it (All mail, or an unmatched box) has no single store to show, so the
  panel steps aside entirely.
- **On an open conversation** — the correspondent's card, expanded
  (`mailbox/sender_context`). The client sends the **message id, never an address**, so the
  endpoint can't be a membership oracle: the server re-derives the counterparty from a
  message already in the caller's scope, and that scope binds admin and non-admin alike.

The card names the correspondent, shows their address, and states whether they are **In
Contacts** or **Not in Contacts** — the latter with a one-click **+ Add** that posts the
address (with the display name from the message) to `mailbox/contacts_import` and re-renders
from the server. Because contacts are per-mailbox, the answer is about **this mailbox
alone**; the same address may be kept in another. Mail belonging to no mailbox has no store
to add to, so the Add control is absent rather than offering a save that cannot land. For a
known contact the card also shows when it was added or imported, and a link that searches
the mailbox for all mail with that address — the store itself knows nothing about how much
mail was exchanged, having never watched the traffic. A sealed contact store with no open
window can answer neither way, so the card says **Contacts locked** and offers Unlock rather
than asserting "not a contact".

Under the card, **Also on this message** lists everyone else the message names — its To
and Cc lists (`iem_to` / `iem_cc`, or the retained header block on a row stored before
those columns existed), minus the mailbox's own address and the counterparty — who is
**not yet in this mailbox's contacts**, each with the same one-click **+ Add** and a
To/Cc marker. The server returns every such person as `others`, with each one's
contact-store answer; the client lists only those with no entry, since someone already
kept needs nothing from the panel, and a locked store lists no one.

The message headers carry the same add in place: every address a header names — From, To,
Cc, and a Sent copy's Bcc — has a small add-to-contacts icon beside it that posts the address
(with its display name) to `mailbox/contacts_import` for the mailbox the message belongs to.
An icon starts hidden and shows only once that mailbox's `mailbox/contacts` list says the
address is not in it; the reader keeps that list per mailbox for the session and re-reads it
after any add made in the reader. A locked store answers for no one, so its
icons stay hidden. The viewer's own mailbox addresses never get an icon, and neither does mail
belonging to no mailbox. An add from an icon or from the panel refreshes both, along with
compose autocomplete.

Below the card, a **Site account** section is **admin-only** (permission 5+), because member
records, orders and registrations are operator data: it resolves the address with
`User::GetByEmail` and shows the joined date and a link to the admin edit page, or "No
account on this site", followed by what plugins record about the member (recent orders,
event registrations, hosted sites: the staff answers of the core contract `user_facts`,
[What a plugin records about a user](../../../docs/plugin_developer_guide.md#what-a-plugin-records-about-a-user),
five rows a section) and the conversation count. For a non-admin the server never looks,
returns `account_visible:false`, and the client omits the whole section — so an absent
section reads as "not disclosed to you", never as "no account". The panel is lazy,
session-cached, collapsible, and hidden below a width breakpoint.

### Contacts page

`/profile/mailbox/contacts` (`views/profile/contacts.php`, `mailbox_contacts_page_logic`,
`assets/mailbox_contacts.js`) is where contacts are managed, one mailbox at a time: the
mailboxes the member holds a grant for, plus the one named in `?mailbox=` when they may open
it (an all-access reader arriving from that mailbox's pane manages their own contacts for it,
as the pane shows). It offers **Add a contact** (name and email, `mailbox/contacts_import`
with `name`), **Import** (.vcf / .csv), **Download vCard** and **Download CSV**
(`mailbox/contacts_export`, beside the list's heading), and the list, sorted by name and
shown 200 to a page under a heading that counts them all, each row with a pencil
that opens an edit dialog: **Save** (`mailbox/contact_save`) and **Delete**
(`mailbox/contact_delete`, after a confirm). `?edit=ID` shows the page of the list that
contact is on and opens its dialog on arrival, which is what the pane's pencil beside a
contact links to. Every change reloads the page, so the list is always what is stored.

A changed name keeps the row, re-sealed under its own DEK when sealed. A changed address is a
new blind-index entry on the same mailbox, so `MailboxContacts::updateContact()` stores it
the way a hand add does — joining a contact that already holds that address — with the given
name, and deletes the old row. A sealed store with the vault window shut lists nothing and
the page offers Unlock (`JoineryVaultLock.unlock()`), then reloads. Linked from the mail
page's gear menu and from Email settings.

### Contact files: import and export

Contacts come in and go out as the same two formats, and a downloaded file imports back as
it was (the `contacts` test proves both): exactly for the vCard, and up to spacing for the
CSV, whose First and Last Name rejoin with one space. A contact is a name and an address, so
that is all either format carries; everything else in an imported file is left out.

- **vCard 3.0** (`MailboxContacts::toVcard()`): one card per contact with `FN` (the name as
  stored), `N` (the same name cut at its last space into family and given) and
  `EMAIL;TYPE=INTERNET`. A contact with no name carries its address as `FN`, which vCard
  requires, and reads back as no name. Lines fold at 75 octets, never inside a UTF-8
  character (`IcsHelper::foldLines()`). Reading unfolds first, unescapes `\, \; \\ \n`,
  accepts a byte order mark, a group prefix (Apple writes `item1.EMAIL` for an address with a
  custom label) and a quoted parameter value holding a colon. vCard 2.1's `QUOTED-PRINTABLE`
  values are decoded, soft line breaks included, and a value in another `CHARSET` is converted
  to UTF-8; one that is still not UTF-8 (desktop Outlook writes raw Windows-1252 with no
  `CHARSET`) is read as Windows-1252. An `FN` that is one of the card's addresses is no name,
  and a card with no `FN` takes its name from `N`.
- **Google Contacts CSV** (`MailboxContacts::toGoogleCsv()`): a UTF-8 byte order mark, then
  `First Name`, `Last Name`, `E-mail 1 - Value` — the columns of Google's own export, cut at
  the last space as for `N`. Every cell goes through `CsvWriter`, so a name that starts with
  `= + - @`, a tab or a carriage return opens in a spreadsheet as text, not as a formula: a
  display name can come from a stranger's mail; a cell whose own apostrophes stand before one
  of those gains one more. Reading goes through `CsvReader`, which parses whole records (a
  quoted line break in Google's Notes column stays in its row), reads a UTF-16 file by its
  byte order mark and a file that is not UTF-8 as Windows-1252 (desktop Excel and Outlook),
  and takes one defusing apostrophe off again. The name is the `Name`, `Display Name` or `Full Name` column, or else
  `First`, `Middle` and `Last Name` joined (`Given`, `Additional`, `Family Name` in Google's
  older export; `First`, `Middle`, `Last` in Yahoo's); the address is every `E-mail N - Value`
  column (Outlook's `E-mail Address`, `E-mail 2 Address`; Yahoo's `Email`), split on ` ::: `.

An import's `imported` and `skipped` count what was stored: a card or row with no valid
address is skipped, and so is one whose write fails, which never stops the rows after it. A
sealed store with the vault window shut refuses the file, as it refuses an export.

`mailbox/contacts_export` returns the file in its response (`filename`, `content_type`,
`content`) and the page saves it as a download, so nothing is written on the server. It
reads every contact the caller keeps for the mailbox (`listForMailbox()` with no limit), and
a sealed store with the window shut is refused rather than exported empty.

### The message timeline

**Show logs** answers "what happened to this message?" with one ordered list,
built only from facts the platform holds or the carrier states — never a
guess. Where a question has no answer the panel says so in a note ("Gmail
handled delivery — no delivery status is available here").

What a line can be, and where it comes from:

| Line | Source |
|------|--------|
| Left the sender's server / Passed through / Received by | the `Received:` chain in the message's stored headers (`MailboxMessageTimeline::parseReceived()`); readable only in-window on a sealing mailbox |
| Arrived at *alias* / Arrived over Joinery Direct / Collected from *provider* | `iem_received_time`, `iem_transport`, the source account and its folder, `iem_create_time` |
| Authentication | `InboundEmailMessage::authReadout()` over the stored SPF/DKIM/DMARC verdicts and their source |
| Spam check / You marked this… / Safety scan | `iem_spam_verdict`, `iem_spam_score`, `iem_spam_corrected_time`, `iem_learned_verdict`, `iem_ai_danger_score` |
| Routed to … — stored / Forwarded on / Held as spam / Filters applied / … | the `iel_inbound_email_logs` rows whose `iel_iem_inbound_email_message_id` names the message (`InboundEmailRouter::logTransaction()` writes the link) |
| Sealed / Opened / Labelled / Starred / Archived / Moved to trash | the row's own state columns; the labels are the current `ilm_` members |
| Sent as … / Forwarded / Send attempt failed / Forward failed | `mst_mailbox_send_attempts` rows that produced the message or answered it (`about_message_id`) |
| *Carrier* accepted the message | the attempt's receipt — what the carrier said when it took the message (`SendReceiptSource`) |
| Delivered over Joinery Direct | the attempt's Direct-delivered recipients: delivery *is* the send |
| Copy filed in Sent | the attempt's `mst_sent_copy_filed` |
| Delivered to … / Delivery failed / Delivery delayed | the carrier's events by Message-ID (`DeliveryEventSource`), with the receiving server's own words |

**Send attempts.** Every send the reader makes writes one `MailboxSendAttempt`
row (`compose`), whether the carrier took the message or refused it; every
forward the router relays for a message that has a stored copy writes one
(`forward`). The row records the transport and its label, the outcome (`sent`
when every recipient was taken, by the carrier, Joinery Direct or both;
`failed`; `partial` when some were and others refused or failed), the
carrier's error text, its receipt, the recipients, and — asked later — the
delivery status. On a Private mailbox the
recipients, the error, the Direct list and the carrier's delivery events seal
to the owner's vault with the rest of the mail; a sealing mailbox with nobody
to seal to records the attempt without them. Attempts recorded while the
mailbox was Standard are sealed by its raise: to Private by the seal pass, to
Fortress by the raise's deferred work, with the messages.
The long plain facts — Message-ID, From, transport label, receipt — are
written onto the row after it is inserted and sealed, the order
`SealedEgressGuard` accepts from a send that has opened sealed mail.
Where Joinery Direct delivered to some recipients and the carrier then failed
for the rest, the attempt is `partial` and the sender is told by name who has the
message and who does not, so sending again does not reach anyone twice.
Writing the record never fails or delays a send: both writers run after the
transport has answered and swallow their own errors. An attempt on a message
that was never stored (a pure-forward alias) is not written — no timeline could
show it.

**Delivery status per transport.**

| Sent through | The timeline can say |
|---|---|
| Mailgun (hosted alias) | accepted → delivered / delayed / failed, from the Events API by Message-ID, with the receiving server's response line |
| Joinery Direct | delivered — the receiving instance confirmed receipt at send time |
| A connected account (Gmail, M365, …) | accepted by that provider's SMTP (its `250` line); the provider handled delivery and no status is available here |
| Self-hosted Postfix / other SMTP | accepted, with the queue id from the `250 … queued as` line; delivery status is not available |
| Any other provider | accepted; "Delivery status is not available from *provider*" |

The carrier is asked when someone opens the panel, never during the send, and
the answer is cached on the attempt (`mst_delivery_status`, `mst_delivery_detail`,
`mst_delivery_checked_time`). A status still in motion (`unknown`, `accepted`,
`deferred`) is re-asked at most every two minutes; `delivered` and `failed` are
settled and re-asked only by the panel's **Check again** button. A carrier that
cannot be reached leaves the cache standing and says so, and one that no longer
keeps a message's events takes back nothing it said before.

On a Private mailbox an answer that arrives while the window is closed is
cached bare: when and what happened, without the recipient or the receiving
server's words (`MailboxSendAttempt::cacheDelivery()`). The next look with the
window open asks the carrier again and seals the full answer.

Reading the timeline needs exactly the grant reading the message needs; a
NULL-alias message stays superadmin-only. A closed vault window drops the
header hops and the sealed attempt fields (who a message went to, over
Joinery Direct or through the carrier, and what was said about them), returns `locked: true` beside the
rest, and the panel offers the one-tap unlock.

## API Surface

The mailbox is exposed to API clients (the native mobile mail screens,
`docs/mobile_apps.md`) as actions under the plugin namespace,
`POST /api/v1/action/mailbox/{action}`, session-key authenticated:

| Action | Purpose |
|---|---|
| `mailboxes` | The viewer's granted mailboxes with unread/total counts, folder rails, per-mailbox `signature`, `own` flag and `drafts` count, plus `can_compose`; for an all-access viewer also `all_mail` and `unmatched` — an array of one entry per domain holding unrouted mail (`domain_id`, `domain`, `security_level`, `unread`, `total`, `trashed`) |
| `thread_list` | Paged threads for a mailbox view — params `alias_id`, `q`, `unread_only`, `starred_only`, `spam`, `inbox`, `folder_id`, `drafts`, `page`; same row shapes as the web reader's list endpoint. `alias_id` takes a mailbox id, `unmatched:{domain_id}` for a domain's catch-all box, or nothing for all accessible mail |
| `thread` | One full thread: messages with plain/HTML bodies, attachment manifest, and the thread's folder ids |
| `thread_action` | The reader's full mutation set: `mark_read`/`mark_unread`, `star`/`unstar`, `archive`/`unarchive`, `delete`, `mark_spam`/`mark_not_spam`, `set_membership`, `create_folder` — targets `ids[]`, a `thread_key`, or `thread_keys[]` (the list's multi-select); `delete_label` takes no targets, just `folder_id` (the label) and `alias_id` |
| `send` | Reply / reply-all / forward / new message as the mailbox — `source_id` or `alias_id`, plus optional `bcc`, `body_html`, `inline_manifest`, `draft_id` (morph a draft; one already sent or deleted is refused, `reason` `draft_sent`, `draft_gone` or `draft_sending`); plain JSON or multipart `attachments[]`; forwards re-attach the original's parts server-side |
| `draft_save` / `draft_get` / `draft_delete` | Create/update, reopen, and discard a compose draft (multipart attachments + `inline_manifest` on save; save returns the persisted `attachments`/`inline` lists) |
| `draft_attachment_delete` | Remove one saved attachment from a draft — `draft_id`, `attachment_id` (author-scoped, non-inline) |
| `signature_save` | Save the caller's compose signature for one of their mailboxes |
| `contacts` / `contact_delete` / `contacts_import` / `contact_save` / `contacts_export` | List (decrypted, ranked) / delete / import-or-add / change / download the caller's contacts for ONE mailbox — `contacts`, `contacts_import` and `contacts_export` require `alias_id`, since a contact belongs to a mailbox; `contacts_import` takes an optional `name` apart from the address; `contact_save` takes `contact_id`, `address`, `name`; `contacts_export` takes `format` (`vcard` or `csv`) and returns `{filename, content_type, content}` |
| `mail_export_start` / `mail_export_list` / `mail_export_delete` / `mail_export_fortress_page` | Ask for a download of a mailbox or one folder (`alias_id`, optional `folder`; a fresh second factor first), list the caller's downloads with progress and links, delete one, and page a Fortress run's rows to the owner's browser as ciphertext — see **Downloading a mailbox** |
| `sender_context` | Resolve a thread counterparty (by message id) to the caller's contact-store entry, list everyone else on the message with theirs, plus (admins only) the counterparty's member record and what other plugins record about them (`sections`) |

Each action is a `logic/{action}_logic.php` with a `_logic_descriptor()` opt-in that
builds a `MailboxViewer` for the key's user and goes through
`MailboxService` / `MailboxSender` — the same shared brain the web AJAX
endpoints wrap, so scoping, threading, view semantics, and send side effects
live in exactly one place. There is no authorization logic in the actions
themselves: viewer scope is the single authority, and out-of-scope ids
silently affect nothing (same guarantee as the AJAX layer).

**Signed URL transport.** Sessionless clients can't fetch attachments with
web cookies, so the `thread` action enriches its payload via
`MailboxService::withSignedTransport()`: every file-backed attachment carries
a short-lived signed download URL (`docs/file_signed_urls.md`), and each HTML
body has its inline `cid:` references rewritten to signed URLs for that
message's inline file-backed parts. Minting happens only after the
viewer-scope check that gated the thread fetch; the serving path validates
signature + expiry with no session at all. Attachments whose bytes are not a
private File (IMAP on-demand / raw-section parts) carry `url: null` and
stream only through the sessioned member endpoint. A Fortress message's parts,
inline ones included, and a Fortress draft's parts (`draft_get`, `draft_save`)
carry a signed URL to their stored ciphertext
(`withFortressPartUrls()`): the mail decrypt hook serves a browser-sealed row's
part unchanged, no serve grant is minted, and the app that holds the key opens
the bytes under the row's DEK and the part's AD and resolves the body's `cid:`
references itself.

**New-mail polling.** Each `mailboxes` row carries `newest_unread_id`, the
highest id among the rows its `unread` count counts that were never read
(`null` when none; a message marked unread again is not new). New mail raises
it and reading lowers or clears it, so an app polling in the
background compares it with the highest id it last notified for that mailbox.

**The app route flip.** The plugin's `profileMenu` entry declares
`"nativeScreen": "mailbox"`, so the app navigation endpoint serves the Email
entry as `{type: "native", screen: "mailbox", fallback_url:
"/profile/mailbox/mailbox"}` — clients with the native mail module
render these actions' screens; older builds keep loading the web reader.

## Spam filtering

Spam is a **first-class verdict on the message**, `iem_spam_verdict` (`ham` /
`spam`; NULL = not evaluated). It is what the reader filters on, so one Spam view
works identically for locally-received mail and IMAP-polled mailboxes. There is no
folder membership — the verdict is the disposition.

Gated by `mailbox_spam_filtering_enabled` (default **on**), toggled on the
**Settings** tab as *Move suspected spam to the Spam view*. When off, the verdict
stays NULL and nothing changes. Default-on is safe because the disposition is
reviewable — spam is moved, never rejected, bounced, deleted, or forwarded — and
because the auth verdicts it acts on are recorded for every message regardless.

### The verdict, in order

`InboundEmailRouter::classifySpam()` is the one decision. It reads facts that
`spamDecision()` gathered while the plaintext was in hand, evaluates these steps top
down, and the first that answers wins. The deciding step is stored in
`iem_spam_reason`:

| # | Step | Verdict | `iem_spam_reason` |
|---|---|---|---|
| 0 | Filing off | NULL | — |
| 1 | The auth rule (`InboundEmailMessage::authRuleSaysSpam`) | spam | `auth` |
| 2 | An rspamd score ≥ `SCANNER_FLOOR` (15, rspamd's own reject level) — only a score rspamd produced, never a webhook provider's scale | spam | `scanner` |
| 3 | A relationship with the sender (below) | ham | `reply`, `contact`, `correspondent`, `rescued` |
| 4 | The sender record: taught spam at least twice and never ham, on this mailbox | spam | `sender_history` |
| 5 | The corpus is voting and p ≥ 0.99 | spam | `bayes` |
| 6 | The corpus is voting and p ≤ 0.01 | ham | `bayes` |
| 7 | The scanner signal (milter/relay `X-Spam`, webhook provider flag) says spam | spam | `scanner` |
| 8 | Otherwise | ham | `none` |

Mail rules run after the verdict and are final (`never_spam` / `mark_spam`, reason
`rule`), with one exception: `never_spam` does not lift a message its sender's domain
disowned (below). Joinery Direct's verified-contact path files as ham with reason `contact`.

**The auth rule.** The router acts on the SPF/DKIM/DMARC verdicts it already records
(it never computes them — see [Inbound authentication](#inbound-authentication-spf--dkim--dmarc)):

- **DMARC `fail` → `spam`, unless the domain publishes `p=none`.** DMARC is
  alignment-based and subsumes SPF and DKIM. A `p=none` domain has asked for no
  action on failures, so its failure is not filed on its own; it reaches the
  corpus as the `dmarc_monitored_fail` meta token instead (see Meta tokens below).
  A fail with the policy unknown is still `spam`.
- **No DMARC verdict, and SPF *and* DKIM both `fail` → `spam`.** The fallback for
  providers that supply SPF/DKIM but no DMARC field (Mailgun, SendGrid). Both must
  fail: raw SPF/DKIM lack DMARC's alignment, so a single failure has too many
  legitimate causes.

No relationship overrides it: a failure means the `From` is unattested, so no claim
about the sender can rescue it.

**A disowned message.** A DMARC `fail` under `p=quarantine` or `p=reject` (or a policy
that could not be read) means the `From` domain's owner has said the message is not
theirs (`InboundEmailMessage::senderDomainDisowns()`). Nothing lifts it out of Spam: not
*Always allow*, not any `never_spam` rule (live or in the backfill), and not *Not spam*
(`setSpamVerdict` skips it; the reader offers no *Not spam* on a conversation made only of
such messages). The message stays readable in Spam. A rule keyed on the
`From` address would let anyone forging that address through. When such a rule matches,
the filter log records `never_spam_refused`.

**The floor.** A score high enough that rspamd itself would reject is spam whatever
else is known. Bayes cannot rescue it — good phishing looks like normal mail — and
neither can a relationship: thread-hijack phishing replays real Message-IDs, and a
compromised contact's account passes DMARC.

**Always allow a sender.** The Spam view's *Always allow `<address>`* writes an
explicit `never_spam` filter scoped to that mailbox, flagged for the "also apply to
existing" backfill, and clears the messages in hand. It is the deliberate way past
steps 1 and 2, except for a disowned message: visible on the Filters page and
reversible by deleting the rule. A message filed by the auth rule carries a banner
offering it. A disowned message's banner explains instead (`spam_disowned` on the
reader row), and `allow_sender` refuses it, writing no rule and reporting it in
`disowned`. Any other filing shows one line in the Spam view saying which step decided.

**Forward suppression.** A judged-`spam` message is **never relayed** — forwarding
spam burns the platform's sending reputation and can relay abuse. The forward is
suppressed and logged with status `spam_held`, for a mailbox's forward and the
catch-all forward alike. A `forward_and_store` alias still stores the message
(with its `spam` verdict) so it stays reviewable.

**IMAP-polled mail** is neither classified nor taught: the source's Junk folder is its
verdict. A message ingested into a folder whose `iif_role` is `junk` is marked `spam`,
and a `spam` row that arrives in INBOX (taken out of Junk at the source) is cleared. A
correction on a polled row moves it here without touching the corpus; on a **Two-way**
feed the sync also moves it into or out of the source's Junk folder, so the provider's
own filter learns from it (see [Sync](#sync-read-only-and-two-way)).

**Reader.** The default inbox (and the mailbox unread badges) exclude `spam`-verdict
rows; a **Spam** entry in the per-mailbox folder rail shows only them. Per
conversation, **Report spam** (inbox) / **Not spam** (Spam view) set the verdict.
The message timeline shows the deciding step in plain words ("Not spam: a reply to
mail you sent", "Spam: learned from your corrections", "Spam: the scanner's score was
very high"); `InboundEmailMessage::spamReasonText()` is the one source of those words.

### Relationship signals

A relationship other than `reply` counts only when DMARC passed
(`iem_dmarc_result = 'pass'`), so a spammer cannot borrow a contact's address, and
any spam teaching for the sender cancels it:

| Code | Fires when |
|---|---|
| `reply` | A Message-ID in the message's References / In-Reply-To is one of this mailbox's own: an outbound row's Message-ID, or a composed send the carrier took (`mst_mailbox_send_attempts`). Never the thread key — in a thread someone else started that is the stranger's ID, and on a list it is public. Needs no DMARC: knowing a private Message-ID is the proof. |
| `contact` | The sender's fingerprint is on a contact row for this mailbox (`imc_sender_fingerprint`). Works on sealed mailboxes. |
| `correspondent` | The sender record shows at least one composed send to this address. |
| `rescued` | The sender record shows at least one ham teaching. |

### The sender fingerprint and the sender record

`SpamSenderRecords::fingerprint(address)` is `HMAC-SHA256(key, lowercase(trim(address)))`,
64 hex characters, under the per-deployment `mailbox_sender_fingerprint_key`. It is
computed wherever the plaintext address is in hand: at ingest from the header From
(`iem_sender_fingerprint`), on a composed send from each recipient, and on a contact
add or import (`imc_sender_fingerprint`). Fortress mail's From is never seen by the
server, so it has no fingerprint and no relationship but `reply`, which
`storeRelayPending()` notes from the Message-IDs the relay carries in the clear.

`isr_inbound_sender_records` holds one row per (mailbox, fingerprint):
`isr_sent_count` / `isr_last_sent_time` (composed sends — never a forward),
`isr_spam_taught` / `isr_ham_taught` (written in the teaching transaction), and
`isr_first_seen_time` / `isr_last_seen_time` / `isr_message_count` (inbound history).
They are counters, not counts of message rows, so what the user taught survives trash
retention purging the messages. Every write is a single upsert.

`iem_sender_recorded` marks a row whose facts are in the record. Ingest and sending set
it; `SpamSenderBackfill` fills rows and contacts stored before: clear ones in bounded
batches on each `LearnSpamFeedback` cron pass, sealed ones in their owner's window (the
`mailbox_spam_backfill` deferred-work consumer). A forward is never a send: its Sent copy
is settled at send, and an older one is known by the `Fwd:` prefix the composer gives a
forward's subject. IMAP-polled rows are settled with nothing counted. A row that cannot
be read is passed over rather than left first in every pass.

### The corpus

`SpamBayes` is a Bayes classifier over one deployment-wide corpus,
`ibt_inbound_bayes_tokens`.

- **Tokenizer.** From the parsed message, never a rebuilt email: subject and body
  (the plain part, or the HTML's readable text) lowercased into words of 2–40
  characters, every word and every pair of words up to 4 apart, the hosts of URLs
  in the body, the sender's domain and display name, and the meta tokens — capped
  at the first 2,000 distinct tokens. Each is stored as the first 8 bytes of
  `HMAC-SHA256(mailbox_spam_token_key, token)`, a bigint; the totals live on the
  reserved row `ibt_token = 0`. `SpamBayes::TOKENIZER_VERSION` is stamped on each
  message taught (`iem_learned_tokenizer`).
- **Meta tokens** turn weak signals into tokens whose weight the corpus learns from
  the user's own teaching: `first_contact`, `catch_all`, `dmarc:…`/`spf:…`/`dkim:…`,
  `scanner:<source>:<band>` (the score in 2-point bands, tagged with who produced it,
  so scales never mix), `burst` (one sender reaching 5 or more of this
  deployment's mailboxes in 10 minutes, from the routing log), and
  `dmarc_monitored_fail` (a DMARC fail under a `p=none` policy, which the auth rule
  does not file on its own). They are computed at
  ingest from clear facts and stored in `iem_spam_meta` with whether the corpus was
  voting, so teaching later uses the facts the verdict saw.
- **Scoring.** Robinson's per-token probability with Fisher's chi-square combining
  over the 150 most decisive tokens. The corpus votes only once it holds 50 spam and
  50 ham messages, and only past 0.99 / 0.01; a young corpus lands between and defers
  to the scanner. The Settings page shows the totals and how many more examples it
  needs before it votes.
- **Pruning.** The weekly `PruneSpamCorpus` task drops tokens seen at most once that
  nothing has carried for 60 days, then the oldest low-count tokens past 2M rows, and
  sender records with no sends, no teachings and no message in 180 days.

### Teaching

`mailbox_spam_learning_enabled` (default on, *Learn from what users mark as spam*,
offered whenever filing is on) turns learning on. It works on every deployment,
webhook-only included.

A row is taught whenever `iem_train_verdict` (what the user's behaviour says)
differs from `iem_learned_verdict` (what the corpus has learned). NULL means no
evidence, so an ingest verdict is never taught and the classifier never trains on
its own output.

| User action | `iem_train_verdict` |
|---|---|
| Mark as spam | spam (also stamps `iem_spam_corrected_time`) |
| Not spam | ham (same) |
| Always allow sender | ham, on the messages in hand |
| A reply the user sends to the message | ham |

Deleting from the Spam view, reading, archiving and forwarding teach nothing. Only
inbound mail that arrived here takes evidence; IMAP-polled and outbound rows never do.

`SpamLearning::teach()` is one transaction: a compare-and-set of the learned marker
from the value it read (another request that taught the row first makes this one a
no-op), then the subtraction of the class it was taught before (skipped for the tokens
when its tokenizer version differs; totals and counters are still adjusted and clamp
at 0), the addition to the new class (totals row first, tokens ascending, so two
teachings never deadlock), and the sender record's counters. No per-message token list
is stored: unteaching retokenizes the message.

Rows stored in the clear are taught in the request that records the action
(`SpamLearning::recordEvidence()`). Rows sealed to a member's vault are taught in that
member's window by the `mailbox_spam_learn` deferred-work consumer, reading through the
model and writing only counts. Fortress rows are never openable here and are marked
handled. The `LearnSpamFeedback` cron pass is the backstop for clear rows a request did
not finish.

Whether corrections reach the corpus is answered in counts by `SpamLearning::status()`:
rows marked spam or not spam in the last `STATUS_DAYS` (7) days, split into taught (or
handled), waiting for the keyless pass, waiting for their owner's window, and never
taught because they were polled over IMAP; the corpus's token count, newest token and
spam and good message totals; and the two policy switches. A management node asks for
it with the agent's `mailbox_status` word given no domain, which runs
`maintenance_scripts/sysadmin_tools/mailbox_status.php`; nothing in it names a
message, a sender or an address.

### What the spam filter keeps readable

The relationship signals and the corpus work on sealed mailboxes at ingest, with no
window open, because their state is clear on every mailbox, sealed ones included:

| What | What someone holding the database (and the keys, which are in it) can learn |
|---|---|
| `iem_sender_fingerprint`, `isr_inbound_sender_records` | For a guessed address: did it write to this mailbox, how often, when; has the mailbox written to it; how the owner taught its mail. The envelope sender is already clear in `iel_inbound_email_logs`; this adds the header From. |
| `imc_sender_fingerprint` | For a guessed address: is it one of this mailbox's contacts. |
| `iem_spam_reason`, `iem_spam_meta` | How a message relates to its owner (a reply to their mail, a contact, a first contact), with no address. |
| `ibt_inbound_bayes_tokens` | For a guessed word, word pair or URL host: how often it appeared in mail taught spam or ham across the deployment, sealed mail included. Aggregate only, with no link to any message, mailbox or time. It is in backups and site copies. |

Fortress mail contributes only `reply` reasons and its meta tokens; its corrections
are never taught. See [Sealed Vault § Derived content](../../../docs/sealed_vault.md#derived-content).

### Content scanner (rspamd)

rspamd is the one program that checks mail. It is a header-stamping milter with **one
stateless scanning configuration**, written from
`provisioning/rspamd_stateless.sh` on a deployment's own box and on relays alike:
static rules (phishing, malformed MIME, fingerprints, URL lists, auth-aware scoring),
the SPF/DKIM/DMARC verdicts in one `Authentication-Results` line (every such line a
message arrives with is stripped first: `routines { authentication-results { remove = 0; } }`),
`add_header` only (**never** rejects), dead DNS lists off, Bayes and autolearn off, no
redis, and the milter worker on `11332`, **on the loopback only** (a milter client states
the connecting address itself, so a milter reachable from another machine could be told a
local one). One file goes in `override.d` rather than `local.d`, because a `local.d` list
is added to rspamd's own and never replaces it: `options.inc` sets
`local_addrs = ["127.0.0.0/8", "::1"]`, so "local" means this box and no private range,
and `gtube_patterns = "disable"`, so the GTUBE test string refuses nothing. rspamd signs
local mail and leaves its `Authentication-Results` lines alone, which is why "local" has
to be that narrow. A deployment's own box adds one more file,
`dkim_signing.conf`, so rspamd signs what the box sends (see **DKIM signing**); a relay
sends nothing and gets none. `classifier-bayes.conf` stays (with
`enabled = false`) because rspamd's stock `statistic.conf` still declares a
redis-backed classifier. The app never talks to rspamd; it reads what rspamd stamped.

The scanner signal is read per ingest path (`InboundEmailRouter::resolveContentSpam()`):

- **Postfix / relay.** rspamd, Postfix's only milter, stamps `X-Spam: Yes`
  on a spam verdict and `X-Spam-Status: Yes|No, score=…` on every scan;
  `readSpamHeader()` reads the flag and the score, trusting them on the same basis as
  the `Authentication-Results` line. Source `rspamd`.
- **Webhook providers.** Mailgun, SendGrid and SES supply their own spam signal in the
  authenticated payload. SES's `spamVerdict` and Mailgun's `X-Mailgun-Sflag` are binary;
  SendGrid's `spam_score` is compared to `sendgrid_inbound_spam_threshold` (default
  `5.0`). Source: the provider key.

`iem_spam_score` records the score as reported, for display; the verdict order reads it
only for an rspamd score at the floor and for the scanner meta token.

| topology | provider | scanned before this box by | this box's own scanner |
|---|---|---|---|
| colocated | postfix | — | the milter, in Postfix's chain |
| relay / fleet | postfix | the relay's rspamd | none in the mail path |
| any | webhook | the provider | none in the mail path |

**Provisioning.** `provisioning/provision_spam_scanner.sh install|remove|status` owns
the scanner. `install_email.sh` calls `install` unconditionally, and the host converger
re-runs `install_email.sh` when the deployed release changes, so a box picks up a new
configuration with no hand step. `install` installs `rspamd` without its recommended
`redis-server`, writes the six managed `local.d` files (the five scanning files and
`dkim_signing.conf`), writes the list of signing domains from the key directory, deletes
`redis.conf` and `worker-controller.inc` when present, stops and purges `redis-server`,
and reloads rspamd, then sets both of Postfix's milter lists to
`inet:localhost:11332` alone — **only when Postfix is present and rspamd is answering on
the configuration just written** (a configuration `rspamadm configtest` rejects is never
handed to it). It reloads rspamd when anything changed (a reload keeps the milter
listening; rspamd is started only when it is not running). `redis-server` is purged only
once rspamd is confirmed on the new configuration. It is idempotent, and re-running it is
the repair for drift. `tests/spam_scanner_gate.sh` pins the five scanning files' settings by hash:
relays are only rebuilt, never updated in place, so a settings change needs a
`RELAY_VERSION` bump. `remove` (an operator escape hatch the platform never runs)
unwires the milter, deletes the managed files and purges rspamd and any
`redis-server`. `status` prints machine-readable markers. `utils/spam_policy.php show`
prints the resolved posture and the corpus totals. rspamd queries DNS RBLs while
scanning, so the host needs outbound DNS egress.

**Health.** The `content_spam_scanner` provisioner
(`InboundEmailHealth::checkContentSpamScanner`) checks a deployment with no relay and no
webhook provider: the milter must be in Postfix's chain and answering on 11332. Relay
and webhook deployments have no local scanner in the mail path and are not checked; a
relay's own scanner is reported by the relay scanner health row.

## Deliverability reports

Mail providers send machine-generated reports about a domain's mail — DMARC
aggregate XML (who sent as the domain and whether it aligned), TLS-RPT JSON
(where TLS to the domain failed), and ARF feedback-loop complaints (a recipient
marked the domain's mail as spam). They arrive as ordinary email because the
domain's published policy asked for them. `DeliverabilityReportIngest`
(specs/deliverability_report_ingest.md) detects them during ingest and files
them instead of delivering them.

**Detection is by content, never by address.** Two of three signals must match
— the RFC 7489 attachment filename shape, the `Report Domain: … Submitter: …`
subject shape, and the payload structure itself — so a misaddressed report is
still caught and an ordinary message carrying a zip is never touched. ARF is
recognised by its `multipart/report; report-type=feedback-report` content
type. Detection runs at every moment the pipeline holds plaintext: receive
time (`InboundEmailRouter::processEmail`, before the alias branch, and the
relay pull path in `RelaySpoolConsumer`), and deferred parse at unlock
(`parsePendingMessage`) for relay-sealed mail — sealed domains get the same
inventory as everyone else because extraction happens while content is in
hand, never against stored sealed rows.

**A recognised report is filed, not delivered.** No mailbox message is
created (or, on the deferred path, the pending row is removed), so message
counts, unread badges and quotas keep describing human mail. What persists is
derived data: one `dvr_deliverability_reports` row per report and one
`dvs_deliverability_report_sources` row per source line — IP, count,
disposition, SPF/DKIM alignment verdicts, identity domains. Source rows never
expire; they are the domain's long-term answer to "who has sent as us?". A
parsed report's raw is discarded (the rows carry everything it said); a report
that fails to parse keeps its raw in the report row for diagnosis (cut at 4 MB,
and `dvr_raw_cut` says so), and a kind with no parser is recorded and counted
rather than dropped. Every filing is a `report_filed` row in the transaction log.

**Anybody can mail a report, so a day has a limit.** Of one report the 1,000 sources that
sent the most are kept (`dvr_source_count` is the real number). A hosted domain files
50 reports in 24 hours, 10 of them unread ones, and 5,000 source rows
(`DeliverabilityReportIngest::withinDay()`). A report over that goes the way of any other
mail to the address: into the mailbox that takes it, or nowhere when none does.

**An unread report says why.** `dvr_unread_reason` holds one compiled word for
what happened to the last candidate part tried: `no_candidate_part`,
`part_empty_or_too_big`, `jail_failed`, `not_extractable` (not zip, gzip or
plain within the ceilings), `unknown_structure` (opened, but not a document a
parser knows), `parse_exception` or `no_parser`. Beside it, the same part's
shape: `dvr_payload_name` (capped at 255), `dvr_payload_type` (capped at 100),
`dvr_payload_size` (its real size, so a part over the cap shows),
`dvr_payload_magic` (its first four bytes as hex), and `dvr_sender_domain` (the
From's domain, when a hostname). With no candidate part the shape columns are
empty. `dvr_parse_error` states the same reason in words. Name, type and
sender are a stranger's text and are escaped wherever shown. The
`mailbox_status` agent word reports these as `unread_reports`: counts per
hosted domain per reason word over 7 days, and the newest five in closed
shapes the script checks itself; it never reads the kept original or the
free text.

**Report content is untrusted input.** Payloads are size-capped before and
during decompression (zip and gzip both stream against a ceiling), XML with a
DOCTYPE is refused outright and external entities are never resolved, and a
report naming a domain this platform does not host is discarded without
granting it anything. A failure anywhere files or falls back to ordinary
delivery — it never aborts ingest of the carrying message.

**Surfaces.** The reports view (`/plugins/mailbox/admin/admin_mailbox_reports`) is the sender
inventory — sources over a chosen window, unaligned senders first, plus the
report list with parse status. It has no tab of its own (the same reasoning as
the relay: a diagnostic, not a daily workspace) — it is reached from the Setup
tab's "Deliverability reports" row, which sits beside the DMARC row and shows
reports actually arriving (the only proof the published `rua` address is
right), from the new-sender notification email, and via the `report_filed`
lines on the Logs tab. Beside a report not parsed it shows the reason and shape
and a **Download original** button (`DeliverabilityReportDownload`): the kept
original can be someone's mail, so the action needs `personal:write` (Admin,
level 8) where the page needs `personal:read`, writes an event-log row
(`mailbox_report_original_downloaded`, who and which report) per download, and
serves the bytes as `application/octet-stream`, `nosniff`, attachment
`report-<id>.eml`. Only a live row not parsed on a live hosted domain is
served. The first time a report names an unaligned source never
seen for the domain, the domain owner gets one email — the source is then
known and updates the inventory silently, with one escalation notice if its
volume later jumps sharply.

## Trash and retention

Deleting mail from the reader is a **soft delete**: `MailboxService::softDelete()`
stamps `iem_delete_time` and nothing else. Trash is a **view over that column**, not a
label or a folder — the same shape as the Spam view — so nothing has to move and a
restore has nothing to reassemble.

**Exactly one view sees a trashed row.** Every read scope pins `iem_delete_time IS
NULL`; `MailboxService::trashScopeSql()` inverts that pin, branch for branch (a single
mailbox, an all-access "All mail", a superadmin per-domain "Unmatched" box). The Trash
view is also the one view that ignores the spam verdict, so mail a filter trashed on
arrival is not invisible in both places. `listThreads()` takes a `trash` filter,
`getThread()` / `messageIdsInThread()` a `$trashed` flag; the reader passes them from
its Trash rail entry.

**Exactly two mutations reach a trashed row.** `restoreFromTrash()` clears the column;
`purgeFromTrash()` deletes for good. Both resolve targets through
`trashMutationScopeSql()` and are its only callers — the `IS NULL` pin that every other
mutation carries is what keeps discarded mail out of the read/star/archive/spam/label
paths, so it is not a parameter those methods can be handed. Restore needs no
bookkeeping: trashing never touched read, star, archive, spam verdict or label
membership, so the message returns exactly as it left. Beside these, raising a mailbox's
protection seals what is in its Trash, so a restored message is sealed already. Lowering
opens live messages only: a sealed one stays sealed in Trash, and is opened after it is
restored.

**A purge reclaims everything or it is not a purge.** Both the reader's *Delete forever*
and the scheduled task go row by row through `InboundEmailMessage::permanent_delete()`,
which frees the file-backed attachment `fil_` Files and the stored raw object (local file
or cloud object). A bulk `DELETE` would drop the row in one statement and leak both. Each
id is queued for refold first, so the owner's sealed search index drops the entry at their
next fold. Sealed mailboxes purge **locked**: `permanent_delete()` works on columns and
storage keys, never on plaintext, so a sealed mailbox needs no unlock window.

**The window.** `InboundEmailMessage::purgeExpiredTrash()` is declared in that class's
`$retention_policy` and runs in the platform's daily retention sweep, purging what was
trashed longer than `mailbox_trash_retention_days` (default 30) ago. `0` means nothing
purges. A per-run cap (500) keeps a large backlog draining over several runs rather than
one enormous transaction, and says so in its result message. The Trash view states the
window once, at the top of the list; each row shows its received date like every other list.

**Unmatched mail ages out on its own window.** Mail stored for an address no alias claims
sits in no member's mailbox, so nobody ever trashes it and the window above never sees it.
`InboundEmailMessage::purgeExpiredUnmatched()` is the second rule in the same
`$retention_policy` list, deleting stored unmatched mail received longer than
`mailbox_unmatched_retention_days` (default 90) ago; `0` keeps it indefinitely. It reads
its own setting because the two questions are different: a member decided about their
Trash, and nobody ever decided about mail addressed to nobody. Read state is deliberately
not consulted — unmatched mail is unread by definition, so exempting unread rows would
exempt the category. Three kinds of NULL-alias row are excluded: already-trashed ones
(the Trash window owns those, on its own clock), outbound rows (a compose belongs to a
member, not a mailbox), and pending-parse rows (still on their way to an alias at the
owner's next unlock). Reclamation and the per-run cap are shared with the Trash purge.

**IMAP-backed mailboxes are one-way.** `ImapSyncer::pushTrash()` moves the source copy
into the account's Trash folder and repoints the locator (which doubles as the
already-trashed marker). Restore and purge act **locally**: a restored message returns
here while the source copy stays in the provider's Trash, and a purge deletes this row and
these bytes without expunging anything remote. Providers run their own 30-day Trash purge,
so the remote copy goes on its own schedule; the reader's Trash view says so on a mailbox
that has a feed.

## AI security scan

A **danger score** (0-10) plus specific **red flags** and a one-line **summary**,
generated by the `email_security_scan` pipeline job (see
`plugins/joinery_ai/docs/overview.md` § Registered jobs) for mail that passes
the spam/auth filters above but is malicious in *content* — attacker-triggered
notifications sent through a legitimate provider's own infrastructure
(`dmarc=pass`) whose payload is an open-redirect sign-in link, which
authentication-based filtering structurally cannot catch. The scan runs after
delivery and only annotates; nothing is deleted, moved, or forwarded by it.

**`EmailSecurityDigest`** (`includes/EmailSecurityDigest.php`) is the
deterministic, LLM-free reduction of one stored message to the bounded
evidence the job's checklist prompt needs — a fixed-section plain-text digest
(`=== EMAIL DIGEST ===` header block, decoded `FROM`/`REPLY-TO`/`RETURN-PATH`/
`TO`/`DATE`, the stored `AUTHENTICATION` verdicts plus the DKIM signing
domain, every extracted `URLS FOUND` — each with its visible anchor text when
it differs from the href, so the classic link-text/destination mismatch
survives tag-stripping, preceded by a `DOMAINS:` per-host count summary (top
15, most frequent first) so a small model never has to aggregate the raw URL
list itself — and the decoded `BODY`). Every part has a greatest length, so one
mail has a greatest price: 1,024 characters of subject, 4,096 of body, 1,000 of
each other header line, 20 links of up to 2,048 characters, and past 16,000
characters of links together 100 of each further one, which still names its
host. A value cut short ends in `[cut]` with no space before it, so a cut link
is never taken for a whole one. A raw header that is not proper UTF-8 is read in
the encoding its bytes suggest, each by itself. Headers not
already stored as columns (Reply-To, Return-Path, Date) are read from the raw
message when available; From/To/Subject fall back to the already-decoded
`iem_sender`/`iem_recipient`/`iem_subject` columns when raw is unavailable
(a `remote`-driver IMAP row). Whitespace and invisible-character runs of 4+
collapse to one space, with the removed count annotated once it exceeds 200 —
turning obfuscation itself into citable evidence instead of context filler
that can blow a small model's attention. Subject and body are each size-capped
(1024 / 4096 characters) with a `[truncated, N characters total]` marker;
URLs are capped at 20 with a `(+N more)` marker. `EmailSecurityDigest::build()`
is a pure function of an `InboundEmailMessage` — no LLM concepts in the class.
Its format is corpus-validated for this job (any change requires a full
re-score against the labelled corpus), so `email_security_scan` reads it
alone, unaugmented, until that re-score happens.

**`EmailAttachmentDigest`** (`includes/EmailAttachmentDigest.php`) is a
sibling builder the `email_triage` and `email_schedule` jobs append after
`EmailSecurityDigest::build()` — an `ATTACHMENTS (N):` section listing every
non-inline attachment (up to 10, then a `(+N more attachments)` marker):
a metadata line always (`filename — content-type, size bytes`, filename
whitespace-collapsed and capped at 120 characters), plus, for file-backed
parts only, readable text — a `text/plain` body (collapsed, capped at 2000
characters per part) or a `text/calendar`/`.ics` invite parsed with
`IcsImporter::parse()` and rendered as a deterministic `ICS EVENT:` block
(title, start with its timezone, end, location, organizer). For an invite of
whole days the block says `last day:` where others say `end:`, with the last day
the event is still on. All attachment
text combined is capped at 4000 characters, with the same
`[truncated, N characters total]` marker style `EmailSecurityDigest` uses. A
section-pointer or IMAP (`remote`) part gets its metadata line only — no
on-demand IMAP fetch from an unattended job. Any read failure degrades to
`[content unreadable]` and a malformed `.ics` to
`[calendar attachment could not be parsed]`, each after the metadata line,
never failing the item. `EmailSecurityDigest` stays untouched and
corpus-frozen; opting the scan job into attachment evidence is possible but
only alongside a corpus re-score.

**Verdict fields**, written only by the job's `recordVerdict()` (not
`$ai_writable_fields` — there is no other write door):

- `iem_ai_danger_score` (`int2`, 0-10)
- `iem_ai_scan` (`jsonb`: `{verdict, red_flags, summary, model, recipe_id}`)
- `iem_ai_scan_time` (`timestamp`)

All three are `NULL` until a pipeline recipe scans the message. Re-scoring
after a mis-score is an admin deleting the recipe's `aip_recipe_item_log` row
for that message — the run picks it up again on the next pass.

**Reader surface.** The thread list shows a compact badge — amber "Caution"
for a danger score of 5-6, red "Danger" for 7-10 — silent below 5 since an
unremarkable inbox is the common case (`danger_score` is the max across the
thread's messages). The message view shows a banner with the score, the
summary, and the red-flags findings, in a green `safe`, amber `caution`, or
red `dangerous` tier taken from the score itself rather than the stored
verdict word, so a message scanned under an earlier band mapping still reads
under the current one. It renders as a sibling of the message body (not
inside it) so it stays visible even when the message is collapsed.

## Email summaries

A one-line **summary** per message, generated by the `email_triage` pipeline
job (see `plugins/joinery_ai/docs/overview.md` § Registered jobs) — the
recipe is called "Email summaries" on the recipes page and in the reader's
AI panel. It shares its mailbox-selection config, access check, and source
digest (`EmailSecurityDigest::build()`) with the `email_security_scan` job
above; the two run as independent recipes with their own
`aip_recipe_item_log` rows, so either can run on a mailbox without the
other, or both together. The job never labels, moves, or otherwise files a
message: where mail goes is the owner's decision (labels, filters), never
the model's.

**`MailboxAliasConfig`** (`includes/MailboxAliasConfig.php`) is the shared
mailbox-alias config helper the AI pipeline jobs bind through: the option map
of enabled, store-capable mailbox addresses (`aliasOptions()`), address
resolution to an alias id (`resolveAliasId()` / `resolveActiveAliasId()`), the
`mailbox_aliases` checkbox-list descriptor field (`descriptorListField()`),
the normalized stored list (`listedAddresses()`), the live resolution of what
a recipe covers right now (`resolveBoundAliases()` — grant held, alias
enabled, domain enabled, re-checked on every read), and the owner-grant check
a recipe's `validateConfig()` runs per listed address at save time
(`validateOwnerGrant()`). It lives in this plugin, not `joinery_ai`, because
it is mailbox-domain knowledge — the dependency points this plugin →
`joinery_ai`, never the reverse.

**Verdict field**, written only by the job's `recordVerdict()`:

- `iem_ai_summary` (`varchar(280)`) — the one AI-authored message field this
  job writes. Content in miniature, so it is a sealed field alongside the
  message body on a protected domain (see Encryption at rest, above). The
  reader's inbox list shows it as the thread's preview line (italic,
  replacing the body snippet) once a message has been summarized; a thread
  without one still shows its body snippet.

`NULL` until a pipeline recipe summarizes the message; re-running on one
message is an admin deleting the recipe's `aip_recipe_item_log` row for
that message, same as the security scan job.

Its sibling `email_schedule` job (same mailbox-selection config and
digest, its own `aip_recipe_item_log` row) reads for a real, dated event
and puts it on the recipe owner's calendar — see
`plugins/joinery_ai/docs/overview.md` § Calendar access. When the digest's
ATTACHMENTS section carries an ICS EVENT block (an invite attached to the
email), that job takes the invite's own title/start/end/last day/timezone as
authoritative instead of inferring them from prose.

## Filters

Rules that match incoming mail and apply actions to it automatically — the
inbound-email equivalent of Gmail's *Filters and Blocked Addresses*. Managed
**one mailbox at a time**: a mailbox picker scopes the list, and *Create filter*
is pre-scoped to the picked mailbox. The picker lists **only mailboxes where
filters can actually fire** — those that store locally-received mail (delivery
mode store / forward-and-store, and not IMAP-backed); IMAP-polled and
pure-forward mailboxes are omitted because the filter hook never runs for them.

**Two mounts, one code path.** The **Filters** admin tab (between Accounts and
Logs) is the operator surface: every mailbox on the deployment, plus each
domain's *All mailboxes in `<domain>`* bucket for domain-wide rules. The member
page at `/profile/mailbox/filters`, reached from the gear menu on the mailbox and
from the Email settings section, offers the mailboxes that member holds grants
for and no domain buckets —
a rule that acts on every mailbox in a domain is an operator's to write. A filter
can only be opened, toggled, deleted or saved from a mount whose picker offers
its scope, so an id typed into the member URL reaches nothing of anybody else's.
Both mounts render `includes/mailbox_filters_panel.php` from
`logic/mailbox_filters_logic.php`; the mount passes its own base URL and whether
it is the operator surface.

**Scope.** Filters run on **freshly-received** mail only — the Postfix milter path
and the provider-webhook path, both of which funnel through
`InboundEmailRouter::storeMessage()`. Because `storeMessage` is the single such
path, the ingest hook there covers Postfix and webhook identically with no per-path
branch.

Two ingest paths are exempt, for the same underlying reason: the mail did not just
arrive, so acting on it would fire forwards and notifications for messages nobody
received today.

- **IMAP-polled feeds** mirror an upstream account that already applies its own
  filters, and the reader's two-way sync treats the remote as the source of truth
  for flag/label state. They use `storeExtracted()`, which has no filter hook at
  all, so the exemption is structural.
- **Archive imports** pass `run_filters => false` to `storeMessage()`. An archive
  already reflects whatever filtering its source applied, and a decade of mail run
  through live rules would act on all of it at once.

**A filter has two parts** (Gmail's split):

- **Criteria** — From, To, Subject, *Has the words*, *Doesn't have*, Size
  (greater/less than a value + unit), and *Has attachment*. From/To accept
  comma-separated terms (any one matches); *Has the words* requires every word, and
  *Doesn't have* excludes any. A filter matches when **all** non-empty criteria
  match. At least one criterion is required.
- **Actions** — apply a label, star, mark read, *Skip the Inbox* (archive), mark as
  spam, never send to spam, forward to an address, delete.

**Scope of a rule.** A filter belongs to a mailbox, or to *all mailboxes in a
domain* (a domain-wide rule). A label belongs to one mailbox, so only a mailbox's
rule can apply one: its *Apply the label* dropdown lists that mailbox's labels and
offers **Create new label…** to mint one inline. A domain-wide rule shows the control
disabled, saying why, and its save refuses a label; the rule's other actions are
unaffected. At apply time a rule's label is applied only to a message of the label's
own mailbox.

**Engine.** The match and action logic lives on the `InboundEmailFilter` model.
`runForMessage()` loads every in-scope enabled filter (the mailbox's own plus the
domain-wide ones), runs `matches()`, accumulates the actions of all that match, and
applies them once in a fixed order so multi-filter interactions are well-defined:
*never-spam → mark-spam → label/star/read/archive → forward → delete*. An explicit
*never send to spam* always beats *mark as spam*. It runs at ingest **after** the
spam verdict is set, so a filter is the last word on disposition; it writes the state
columns and label memberships directly (system authority), reusing the same primitives
the reader uses. A forward action relays a copy through the same path alias-forwarding
uses; a delete soft-deletes the stored copy last, so a forwarded copy still went out.

**Archive ("Skip the Inbox").** The reader's default mailbox view is the **Inbox**
(non-archived, non-spam, non-deleted); an **All Mail** rail entry shows everything,
archived included. The open-thread toolbar offers **Archive** in the Inbox and **Move
to Inbox** in All Mail — the manual counterpart to the filter's archive action.

**Sent.** A **Sent** rail entry lists every conversation carrying an outbound row —
like Spam and Trash it reads a column (`iem_direction`), not folder membership, so it
works for local and IMAP mailboxes alike. Row-level filter, thread-level effect: the
thread's list row is its latest sent message and opening it shows the full history.
A list row whose shown message the member sent names who it went to ("To: Ana Ruiz,
Bob") where a received row names its sender: the row carries `recipients`, the
message's To list in stored form (its whole recipient list where it kept no To list,
never the Bcc), and `''` on any other row. On an end-to-end row the list travels
sealed with the subject and the browser fills `recipients` in.
Trash still wins (a discarded sent message is in Trash and nowhere else), a search in
Sent is bounded to sent mail (an explicit scope), and spam reporting is not offered
there — a verdict on the member's own outbound mail means nothing.

**Timestamps coarsen with age.** Both places the reader prints a message time —
the list row and the open message header — run the same ladder: `just now` and
`N minutes ago` under an hour, `3:45 pm` under twelve hours, `3pm Jan 3` under
six months, `Jan 3, 2020` beyond. The hour and meridiem are composed rather than
delegated to `toLocaleTimeString`, which would render 24-hour under some locales
and disagree with the rung below it; the month name stays locale-aware
(specs/mailbox_timestamp_ladder.md).

**Sent, Drafts and Trash are ordered by time alone.** Every other list is sectioned —
unread first, then starred, then the rest — which answers *what still needs me?*
Trash is discarded mail, where the member looks for something they just threw away,
not for what needs them. On mail the member sent or wrote there is no such question
either: an outbound row's unread flag is whatever the source's `\Seen` said when it
was pulled, or the ingest default of false, and never something the member decided.
So those three views drop the sectioning and read strictly newest-first, the way every mail
client shows sent mail. The **mailbox unread badge** excludes outbound rows for
the same reason, and because the Inbox it lands on has never listed them
(specs/bugfix_sent_view_ordering.md).

**Apply to existing.** A filter saved with *Also apply to matching existing mail*
sets a pending flag drained by the `ApplyInboundEmailFilters` scheduled task, which
pages through that mailbox's locally-received, non-deleted history in bounded
batches and applies the same matcher and actions (forwarding is never re-applied to
historical mail), resuming across runs via a per-filter cursor. End-to-end rows,
which the task cannot read, are walked by the owner's device instead
(§ Fortress: end-to-end mail, `ifp_inbound_email_filter_device_progress`). The
task writes only its own two columns when a batch ends, never the whole rule.

**Logging.** Each ingest that matches at least one filter writes a `filtered` line to
the inbound transaction log (the **Logs** tab) recording the matched filter ids and
the actions taken.

**Importing from Gmail.** The Filters list has an **Import filters** button that
ingests Gmail's `mailFilters.xml` export (*Gmail → Settings → Filters and Blocked
Addresses → Export*) into the picked mailbox. The file is uploaded and answered with a
**preview** — one row per Gmail filter with its synthesized name, mapped criteria,
mapped actions, and a *Skipped* column for anything that has no platform equivalent —
then confirms to create the checked rows. An imported filter is an ordinary
`InboundEmailFilter`; import adds no new behavior.

- **Criteria** map directly: `from`, `to`, `subject`, `hasTheWord` → *Has the words*,
  `doesNotHaveTheWord` → *Doesn't have*, `hasAttachment`, and `size`.
- **Actions** map directly too: archive, mark-read, star, trash → delete, never-spam,
  and forward. Gmail's `label` action **find-or-creates one of the mailbox's labels**
  by name (a nested `Parent/Child` name is kept verbatim); new labels are created on
  confirm and their count is shown in the summary. Imported into a domain-wide scope,
  a filter keeps its other actions and loses its label, and one that only applied a
  label is skipped; the summary says how many of each.
- **Skipped:** importance (`shouldAlwaysMarkAsImportant` / `shouldNeverMarkAsImportant`),
  categories (`smartLabelToApply`), and chat exclusion have no platform concept and are
  dropped visibly, listed per row in the preview.
- **The size default caveat:** Gmail emits a default `sizeOperator`/`sizeUnit` on every
  exported filter even when no size is set, so a size criterion is imported **only when
  a `size` value is actually present** — otherwise every filter would gain a bogus
  "size < 0 MB" rule.

An entry is importable only when it has at least one criterion **and** at least one
action (a label counts). Re-importing the same file is safe: a candidate whose criteria,
actions, and resolved label already exist in the scope is skipped and reported as
*already present*.

## Inbound Providers

Inbound mail is **provider-based** and composes with the platform's
outbound `EmailServiceProvider` model. A single provider class may
implement both `EmailServiceProvider` and `InboundEmailProvider`
interfaces — Mailgun is the canonical example.

```
includes/email_providers/MailgunProvider.php
    implements EmailServiceProvider, InboundEmailProvider

includes/email_providers/SmtpProvider.php
    implements EmailServiceProvider       (outbound only)

includes/email_providers/PostfixProvider.php
    implements InboundEmailProvider       (inbound only)
```

One inbound provider is active at a time, selected by the
`mailbox_provider` setting. All providers feed the same
`InboundEmailRouter::processEmail()`, so delivery modes, dedup, rate
limits, and the Mailbox tab all work identically regardless of which
front door let the message in.

### Shipping providers

- **PostfixProvider** (default, `postfix`) — local Postfix accepts mail
  via MX and pipes it to `utils/inbound_email_handler.php`. The Setup
  tab's Host / Mail-host / per-domain DNS checks come from this provider.
- **MailgunProvider** (`mailgun`) — Mailgun accepts mail via MX and
  POSTs to `ajax/inbound_email_webhook.php?provider=mailgun`. Reuses
  the outbound Mailgun settings (`mailgun_api_key`, `mailgun_domain`,
  `mailgun_eu_api_link`) and adds an inbound-only
  `mailgun_webhook_signing_key`. Configure a Mailgun route with
  `match_recipient(".*@your-domain")` → `forward("https://.../ajax/inbound_email_webhook?provider=mailgun")`,
  set to deliver `body-mime` (raw MIME).

### Adding a provider

Adding inbound support to an existing outbound provider is one diff to
one class — append `, InboundEmailProvider` to its `implements` clause
and add the interface methods (`getInboundSettingsFields()`,
`getSetupChecks()`, `getDnsRecords()`, `isWebhook()`, `handleInbound()`).

Adding a new HTTP-based provider is one new file in
`includes/email_providers/` implementing `InboundEmailProvider`.
`isWebhook()` returns true; `handleInbound()` verifies the request and
returns `['raw_mime' => ..., 'recipient' => ...]`. No router changes, no
Setup-tab changes, no new endpoints — the generic dispatcher handles
routing via `?provider=<key>`.

## Receiving by IMAP poll

Besides the push transports above (Postfix MX→pipe, Mailgun webhook), the platform
can receive mail by **polling an existing mailbox** over IMAP — Gmail, Microsoft
365, Yahoo, iCloud, Fastmail, or any IMAP host. Paired with the generic **SMTP**
outbound provider, this gives a complete **bring-your-own-mailbox** path (SMTP out
+ IMAP in, same account) with no self-hosted MX and no webhook service. It targets
the low-volume user who already has a mailbox and wants the platform to read it.

> **One account, both directions.** The same connected account also powers
> **outbound**: selecting the **Connected Email Account** provider sends all site
> mail through this account's SMTP (Gmail/M365 via XOAUTH2, app-password hosts via
> SMTP AUTH), reusing the same stored grant and `iia_needs_reauth` health flag — one
> Reconnect fixes both inbound and outbound. The connect flow requests both the IMAP
> read scope and the SMTP send scope, so connecting once enables both directions. See
> [Email System → Two send modes](../../../docs/email_system.md#two-send-modes--smtpconfig).

IMAP feeds are managed from the **Accounts** tree, attached to the mailbox they
fill. They are **additive**: any number run alongside whatever the system's single
push transport is, and adding one never changes that transport. Each feed binds to
an inbound **alias** (the mailbox it populates), so fetched mail lands in
`iem_inbound_email_messages` and appears in the **Mailbox Reader** like any other
stored mail, honoring the same grant model. **No MX/DNS is needed** for an
IMAP-sourced mailbox — the mail is already in the remote mailbox.

A polled mailbox is modeled as a normal `alias@domain`: the address you poll
*is* the mailbox. So a Gmail you read becomes the domain **`gmail.com`** with the
`ied_is_imap_source` flag set (Setup skips MX/DNS for it) and `me@gmail.com` as a
mailbox under it, fed by an IMAP feed. Multiple polled Gmail accounts sit as
sibling mailboxes under the one `gmail.com` domain.

### Per-host matrix — who needs OAuth vs. an app password

| Provider | IMAP host | Auth |
|----------|-----------|------|
| Gmail / Google Workspace | `imap.gmail.com:993` | app password (default) or OAuth2 |
| Microsoft 365 / Outlook.com | `outlook.office365.com:993` | **OAuth2** (basic auth retired) |
| Yahoo / AOL | `imap.mail.yahoo.com:993` | app password |
| iCloud | `imap.mail.me.com:993` | app-specific password |
| Fastmail | `imap.fastmail.com:993` | app password |
| Generic IMAP | user-supplied | password |

Connection details are **data, not code**: the `InboundImapAccount::PRESETS`
catalog is the single inventory of every supported host (host/port/encryption/auth
and, for OAuth hosts, the OAuth provider key). A row's `auth` is the **default**
sign-in — the easiest one that works for that host — and a row carrying an OAuth
provider key supports OAuth besides (`authMethodsFor()`); each account records
which method *it* signed in with (`iia_auth_method`, stamped by the credential
setters). Adding a host is a one-line edit there. Authentication is a single
branch in `ImapIngestor`: `password` LOGIN vs. `XOAUTH2` with a bearer token. The
IMAP library (`horde/imap_client`) is wrapped entirely behind `ImapIngestor`.

Every connection is encrypted and authenticated: implicit TLS (`ssl`, port 993)
or STARTTLS (`tls`); there is no plaintext mode. The server's certificate is
verified against the host name the operator entered (Horde's socket layer would
otherwise skip verification), and a certificate that fails — wrong name,
self-signed, expired — is reported as such, with nothing sent to the server. The
host is resolved once and the connection pinned to that address, and a host that
resolves inside this server's own network (loopback, private, link-local,
metadata) is refused at save and at connect (`InboundImapAccount::resolveImapHost()`).

### OAuth accounts (Gmail / Microsoft)

OAuth accounts use the platform's [OAuth2 Core](/docs/oauth2.md) — the IMAP
transport is its first consumer (purpose `inbound_imap`). Register the Google/Azure
app **once** and paste its client id/secret on `/admin/admin_oauth_providers`; that
is documented in the [OAuth2 Core guide](/docs/oauth2.md) and not repeated here.
Then: on an IMAP-source domain, **+ Mailbox** → enter the address as the username →
save → click **Connect** on the mailbox row in the Accounts tree (on a hosted
domain it is **+ IMAP feed** on the mailbox instead). That begins a consent flow through the shared
`/oauth_callback`; on return, `InboundImapOAuthConsumer` stores the granted tokens
(encrypted) on the account. The poller keeps the access token fresh via
`OAuth2Client::ensureFresh`. IMAP-specific scopes requested at consent:

- **Google:** `https://mail.google.com/`
- **Microsoft:** `https://outlook.office365.com/IMAP.AccessAsUser.All offline_access`
  (`offline_access` is required for a refresh token).

The token grants full mailbox **read** access; secrets (IMAP passwords and OAuth
refresh tokens) are stored encrypted at rest with [`SecretBox`](/docs/secret_box.md)
and never logged or echoed.

**A grant is checked before it is stored.** Signing in and being allowed into the
mailbox are separate permissions on the consent screen, and a provider will grant
the first without the second — leaving a valid token that no IMAP session can log
in with. `InboundImapOAuthConsumer` therefore grades what came back
(`InboundImapAccount::missingMailScopes()`) and refuses a grant missing the mail
scope: nothing is stored, the feed keeps whatever state it had, and the operator
is told to allow email access on the way through. A provider that reports no scope
at all is not treated as having refused — only what the provider actually says is
acted on. A feed already holding such a grant reports it as
`mailAccessRefused()`, which the Setup tab names in its own right rather than as
an expired authorization.

### The poll cadence

The **PollImapAccounts** scheduled task is the heartbeat. It runs every cron pass
(`every_run`) as a **floor**; each account's own `iia_poll_interval_seconds`
(default 300) is the **actual cadence** — the task self-throttles per account, and
claims each account with an atomic stamp so two runs can't race the same cursor.
Two on-demand paths sit beside it, both running the same `ImapFetch::run` cycle:
the reader's Refresh button (`mailbox/check_mail`, the viewer's own feeds) and
the admin **Fetch now** row action. Every path funnels through the per-account
advisory fetch lock inside `ImapIngestor::poll()`, so concurrent fetches on one
account fail fast rather than racing the cursors. The on-demand paths run under
`ImapFetch::INTERACTIVE_BUDGET_SECONDS` (see the reader's Refresh, above); the
poller runs unbounded.
**Every cycle is timed.** The ingestor keeps a ledger of where the wall clock
went — connect, prepare, pull, each folder's seek / fetch / store, push — and
`ImapFetch::run` writes it into `iia_last_status` after the counts
(`… · took 4.2s: connect 0.5s, pull 1.1s, INBOX 2.1s, All Mail 1.8s, push 0.1s`),
so the last fetch of any feed says which seconds it spent where. The run record
carries the same ledger with per-folder detail, and a fetch that failed reports
how long it ran before it did.
**Feed health is announced, once.** Every fetch path reports its outcome to the
account (`InboundImapAccount::observeFetchOutcome()`), which keeps the last
announced state on the row (`iia_health_state`, `iia_consecutive_failures`,
`iia_broken_since`) and raises `mailbox.imap_feed_broken` /
`mailbox.imap_feed_recovered` on the signal bus **on transition only** — the
relay scanner's pattern. A refused credential (`iia_needs_reauth`: the token
refresh was refused, or the server rejected the login) breaks the feed at once,
since it never self-heals; any other failure breaks it after
`HEALTH_FAILURE_THRESHOLD` (3) polls in a row; the first successful fetch
recovers it. Both signals carry a `notify` block (in-app + email to admins),
saying what stopped arriving, why, since when, whether sending through the same
connected account is affected too, and what to press. A disabled feed takes
part in no transitions. The same state feeds the provisioning check
`InboundEmailHealth::checkImapFeeds()` ("Connected mailboxes are fetching"), so
a broken feed shows anywhere provisioning status is shown, and the reader's
"needs attention" banner and the Setup tab read the row as before.

**Reconnect** (the OAuth consumer) stores the fresh token, then runs the same
connection test the Accounts tab's Test button runs before it says Connected —
a token that still cannot open the mailbox is reported on the spot, with the
error, and the feed stays flagged. A denied or errored consent lands back on the
Accounts tab with the cause translated: for Google's `access_denied`, that the
account is not a test user on the OAuth app or the app sits in Testing mode with
an expired consent, and what to change in the Google console. A Google OAuth app
left in Testing mode expires its authorization every 7 days; publishing it to
production is the operational answer to weekly reconnects.

**Existing mail** is a per-mailbox choice (`iia_import_scope`) on the feed
editor — how far back into the source the feed reaches:
- **Future only** (default) — the cursor seeds to the folder's current high UID,
  so a 50 GB archive and an empty mailbox behave identically; only mail arriving
  after hookup is ingested.
- **Last N days** (`iia_import_days`, default 30, capped at `IMPORT_DAYS_MAX`) —
  the cursor seeds to the boundary between mail inside the window and mail older
  than it, and the window backfills oldest-first. The window is anchored when the
  feed starts reading, not rolling.
- **Full history** — the cursor starts at 0 and the whole mailbox backfills
  oldest-first.

**Finding the day boundary.** `ImapIngestor::seekCursorForCutoff()` first asks
the server outright — one `UID SEARCH SINCE` returns exactly the in-window UIDs,
so the cursor is one below their minimum. Not every server cooperates (Gmail
advertises ESEARCH yet rejects the `UID SEARCH RETURN (...)` form Horde emits),
so any refusal or unusable answer falls through to bisection: IMAP assigns UIDs
in strictly ascending arrival order (RFC 3501 §2.3.1.1), so the UID space is
sorted by INTERNALDATE and can be bisected. The bisection probes narrow UID
bands (`SEEK_BAND`) asking only for INTERNALDATE, on the same numeric `UID FETCH`
path the ingest window uses — bands rather than single UIDs because deletions
leave gaps a lone probe would land in. `SEEK_MAX_PROBES` bounds the seek; an
inconclusive one falls back to the best lower bound reached, importing somewhat
more than asked rather than silently importing nothing.

**The cursor decides where to look; the scope decides what to keep.** The seek
is fail-open, so on a sparse UID space (a decades-old Gmail folder is mostly
deleted UIDs) the cursor can land far below the true boundary. What keeps that
from filling the mailbox with out-of-window mail is a storage-time guard: during
a day-scoped backfill, a walked message whose INTERNALDATE predates the window
is skipped and counted (`out of scope` in the run record), with the cursor
advancing past it — a conservative cursor costs walk time, never scope. The
guard governs only the backfill: `iif_seed_high_uid` records the folder's high
UID at seed time, and above it no date filter applies, so a message the member
later moves into a tracked folder (a fresh, higher UID) is ingested whatever its
age. An unreadable INTERNALDATE counts as in-window — the same fail-toward-
keeping direction the seek uses (specs/imap_seed_scope_guard.md).

**A draft on the source is not mail.** A message carrying the `\Draft` flag is
skipped and counted (`source drafts` in the run record), in every folder. Not
tracking the Drafts folder is not enough on its own: Gmail files every draft in
`[Gmail]/All Mail` as well, and replaces it on each autosave — old UID expunged,
a fresh higher one appended — so a coverage pass meets each half-written revision
as new mail above its cursor. Left unfiltered, writing one email over half an
hour lands one incoming message from yourself per poll, each with its own
Message-ID, which no dedup can collapse. The flag travels with the message, so
asking it covers the Drafts folder, the coverage view and a label alike. An
unreadable flag list counts as ordinary mail — the same fail-toward-keeping
direction as the scope guard (specs/bugfix_imap_draft_ingest.md).

The choice is editable at any time. **Any** change to it — a different scope, or a
different day count — rewinds every folder cursor of that feed
(`InboundImapFolder::rewindCursors()`) so the next fetch re-seeds: widening
reaches further back, narrowing skips forward to the new boundary. The per-folder
`iif_` cursor is what the ingester reads, so rewinding the account-level one alone
would leave the feed positioned and skip the re-seed entirely. Dedup keeps a
re-walk from storing a second copy of mail already in the mailbox, and
already-imported mail is never removed by narrowing.

Whatever the scope, each fetch walks **one bounded UID window** (`(cursor+1):(cursor+max_per_account)`,
a numeric `UID FETCH` range — the walk never depends on `SEARCH`, since Gmail
rejects the form Horde emits; the boundary seek's `SEARCH` attempt is exactly
that, an attempt with a fetch-based fallback), so a backfill of a large mailbox
imports in batches across successive fetches rather than one enormous fetch. A UIDVALIDITY change re-seeds per the same
choice. Failures are per-account and non-fatal: one unreachable mailbox or expired
token never stops the rest, and the reason is recorded in the account's last status
(`iia_needs_reauth` is set when a token refresh/auth fails, surfacing a Reconnect).
A feed that keeps failing is polled less often: its interval doubles with each
consecutive failure, up to six hours (`InboundImapAccount::DUE_SQL`), so a revoked
password or a provider block is not hammered at full cadence.

**Messages that will not import.** A message that fails to store holds the folder
cursor just below it, so the next poll retries it — but only three times
(`InboundImapIngestFailure::MAX_ATTEMPTS`, counted per folder, UIDVALIDITY and UID
in `ifl_inbound_imap_ingest_failures`). After that it is marked skipped and the walk
moves past it; the Accounts page shows how many messages were skipped, with a
**Retry** that re-imports exactly those. A message the client cannot parse fails
alone: a batch fetch that errors is split until the bad UID stands by itself. A
dropped connection, a throttle or a missing folder is never counted against a
message, and neither is a store collision or a sealing mailbox with no key — those
hold the cursor until they clear.

**What the fetch trusts from the server.** The highest UID comes from `UIDNEXT`,
or, when a server leaves it out, from the last message by sequence number. A
folder whose server reports no `UIDVALIDITY` is not read. A folder whose
`UIDVALIDITY` changes three times within a day is paused rather than re-seeded on
every poll (`iif_sync_paused_time`); the Accounts page names it with a **Resume**.
A text body is fetched only up to the 2 MB body ceiling, and every stored header
and body is cut on a character boundary (`DocumentText::clip()`). A message's date
is its `Date` header, or — when that is missing, unreadable or more than a day in
the future — the server's `INTERNALDATE`. A message with no Message-ID is
deduplicated by a hash of its header block (`iem_source_message_key`), which is
identical in every folder of the same server.

### The run record

`iia_last_status` and the scheduled task's last-run message are both overwritten
every pass, and a full-history backfill is hundreds of passes — so neither can
answer *what did the import lose two hours ago*. Every poll that did something
therefore leaves a durable row in `evl_event_logs` under the event
**`mailbox_imap_ingest`**, holding the counts (`seen`, `stored`, `duplicates`,
`out of scope` — the day-window guard's bucket — `source drafts` — the bucket for
a message the source still holds as a draft — and `failed`) and each distinct
failure reason with the number of messages it hit. Fifty messages failing the
same way read as one line, not fifty.

Two things make an otherwise-silent loss visible:

- **`unaccounted`** — `seen` counts every UID the window walked. If
  `stored + duplicates + out of scope + source drafts + failed` does not
  reconcile against it,
  the shortfall is named in the note and the row is marked unsuccessful. This is
  the only signal for a message that disappeared without anything reporting a
  reason. A scope-guard skip and a source-draft skip are first-class buckets for
  exactly this reason: provable-on-purpose, never unaccounted.
- **A UID the server returned no data for** is a counted failure rather than a
  skip, so the reconciliation above stays honest.

The note's last line is the cycle's timing ledger (`took 4.2s: connect 0.5s,
pull 1.1s, INBOX 2.1s (seek 0.3s, fetch 1.2s, store 0.6s), …`): seek is the
STATUS and window walk, fetch the bodies and inline images, store the
transaction. A run that stored one message in two minutes says which two
minutes. Messages a deadline left unwalked are `deferred`, never `seen`, so the
reconciliation still balances.

An **idle poll writes nothing** — a mailbox polled every five minutes forever would
otherwise bury the runs that matter under thousands of no-op rows. A backfill leaves
one row per batch, which is the progress trail. The same summary goes to the error
log prefixed `mailbox_imap_ingest:`, followed by one line per failed message (UID,
folder, reason) capped at `MailRunRecord::MAX_LOGGED_FAILURES` so a wholesale folder
failure cannot flood the log. Writing the row is best-effort: if it fails, the poll
still succeeds and the mail is still stored.

A failed message leaves the folder cursor below it, so the next poll retries it —
a permanently-broken message therefore records a failure every pass until it is
dealt with.

**A message and its attachment manifest are one write.** Both go in a single
transaction, so a poll interrupted part-way through leaves nothing behind rather
than a message that lists no attachments. This matters beyond tidiness: the
cursor has not advanced past an uncommitted message, so the retry stores it
whole, and every other path can treat "the message is here" as "its attachments
are here too". A collision the *database* raises — as opposed to one caught by
the pre-validate check before any insert — surfaces as
`InboundStoreCollisionException` rather than a reported duplicate, because
Postgres has aborted the transaction and the caller cannot carry on inside it.
The message rolls back, the UID retries, and the retry resolves the same
collision cleanly.

### Proving where a day-windowed feed started reading

A feed set to **Last N days** seeks the oldest message still inside the window
and starts just below it. That decision is made once per folder and it decides
what the user will and will not receive, so each seek writes a row to
`isp_inbound_imap_seed_proofs`: the cutoff and high UID that went in, the cursor
that came out, which method answered (`isp_method` — `search` for a server-side
`UID SEARCH SINCE`, `bisect` for the band-probe bisection), how many probes it
took, whether it converged or ran out of budget, and two boundary probes.

- **below** — the newest message at or under the cursor. Its date should be
  *older* than the cutoff. If it is not, the seek started too high and skipped
  mail, and the row is written to the error log as well.
- **above** — the oldest message over the cursor, which should be *inside* the
  window. This measures tightness, not safety: over-importing is the fail-soft
  direction and costs only time.

The boundary check is exactly that — a check of the boundary the bisection chose,
not a statement about the whole region beneath it. INTERNALDATE does not
reliably rise with UID, because a message copied or imported into an account
gets a fresh high UID carrying whatever date it already had. Proving the region
needs every date below the cursor, which is what
`maintenance_scripts/dev_tools/imap_window_audit.php` does on demand:

```bash
php maintenance_scripts/dev_tools/imap_window_audit.php --account=12
```

It reports, per folder, every message the feed has read past that has no stored
row, and every message below the cursor whose date falls inside the window.
Soft-deleted rows count as present — a Trash arrival is stored as a deleted row.
Deliberately expensive; it is the instrument for verifying a feed, not something
a poll does.

### Reference-backed storage + the attachment list

IMAP-sourced messages are **reference-backed**, not copied whole. Unlike a pushed
delivery (which is gone after one delivery, so the full raw must be kept), an IMAP
mailbox is a durable remote store. So the poller stores only what the reader shows
— headers + the `text/plain`/`text/html` bodies + an attachment **manifest** — plus
a locator (account + UID + UIDVALIDITY + folder) back to the message, and leaves
`iem_raw_message` empty. A 50 GB Gmail costs the platform kilobytes per message.

Every message view shows a clickable **attachment list** (filename, size,
type), built from the `ima_inbound_message_attachments` manifest. For **IMAP
(`remote`) mail the bytes stay on the server** — clicking one fetches exactly that
MIME part on demand (`FETCH BODY[<section>]`), decodes it, and streams it
pass-through with `Content-Disposition:
attachment` + `X-Content-Type-Options: nosniff`, and never with a script's type
(`File::served_type()`). For **push (Postfix/Mailgun) mail
the part is a private `File`** streamed the same way. Inline (`cid:`) parts belong to
the HTML body and are excluded from the list. The locator is checked before it is
used (`ImapIngestor::locate()`): its UIDVALIDITY must match and its UID must still
answer; otherwise the message is found by Message-ID in the same folder, then in the
feed's other tracked folders, and the locator follows it. A message the source no
longer holds anywhere is kept and marked `iem_source_gone_time`; the reader says so
above its attachments instead of failing on each click. When a folder could not be
searched, nothing is marked: the row forgets the UID that no longer answers, and the
next sight of the message gives it its place. The manifest +
endpoint + reader list are **transport-agnostic**: the download dispatches on where
the bytes live — a `File` for push mail, an IMAP fetch for `remote` mail, a raw
section for a legacy/fallback row (see **Attachment & message storage**) — through the
same endpoint, same table, same UI. The whole-message *.eml* is a separate
export, offered on every message the server can read — see **The message kebab**.

**Deleting a feed with mirrored mail.** Because a `remote` message's attachments
live on the source account, removing the IMAP feed — or permanently deleting the
mailbox that owns it — presents a **keep/remove** choice rather than silently
stranding those rows (`/plugins/mailbox/admin/admin_mailbox_imap_delete`). *Keep* materializes each
mirrored message into a self-contained local copy (fetch the full RFC822 while the
account is still connected, split attachments into private `File`s, drop the IMAP
locator) via `InboundEmailRouter::materializeRemoteMessage`, then removes the feed;
it requires the account be connectable, and refuses the delete if any message can't
be copied so nothing is lost. *Remove* permanent-deletes the mirrored rows (the mail
stays on the source server) and removes the feed. A feed with no reference-backed
mail deletes directly, no prompt.

### Setting up a Gmail account (end to end)

The live connect/fetch path is wrapped behind Horde; unit tests cover the platform
side (model + encryption, reference-backed store + dedup, manifest + grant parity,
poller summary). To connect a real Gmail account:

1. **Gmail prep.** In Gmail: Settings → Forwarding and POP/IMAP → **Enable IMAP** →
   Save.
2. **App password.** With 2-Step Verification on the Google account, create an app
   password at `myaccount.google.com/apppasswords` — the wizard's **How do I get
   this?** modal links every step.
3. **Connect.** **+ Connect a mailbox** on the Accounts tab → **Gmail / Google
   Workspace** → enter the address and the app password, choose the reader and the
   protection level → **Connect** → finish the configure step (folder, history,
   name).
4. **Verify.** Click **Test**, then **Fetch now**. The first fetch seeds the cursor to
   "now" and ingests nothing — send a **new** email to the Gmail afterward, **Fetch now**
   again, and confirm it appears under the mailbox in the reader (**Read** on its Accounts row); open it
   and download an attachment. For hands-off fetching, activate the **Fetch inbound IMAP
   mail** scheduled task.

**OAuth instead of an app password.** The signin step's **Other options** switches
to signing in at Google, which stores a token here rather than a password. That
path needs a one-time app registration, collected in place by the wizard's
register step: in Google Cloud's Auth Platform, create an OAuth client (**Web
application**), paste the callback URL the wizard shows under Authorized redirect
URIs, and copy the client ID + secret back. Two Google-side rules matter: while
the app's publishing status is **Testing**, only listed test users can consent
*and Google expires refresh tokens after 7 days* — publish the app to Production
for a durable connection. (No need to "enable the Gmail API" — IMAP uses
`imap.gmail.com` with XOAUTH2; the scope authorizes it.)

### Sync (read-only and two-way)

Each IMAP feed has a **Sync** mode, set per feed on the mailbox editor and **off by
default**:

- **Off** — one-time import. The source is never written to and local read/star/
  delete state stays in Joinery.
- **Read-only** — Joinery *follows* the source: a read/star/move/delete made in the
  native client is reflected in Joinery; Joinery never writes back.
- **Two-way** — full reconciliation: acting in either place is reflected in the other.

Read-only and Two-way require the server to advertise **CONDSTORE** (incremental
flag/membership pull via `CHANGEDSINCE`). Messages that *left* a folder are found the
same way on every server: the folder's current UIDs, listed by one `UID SEARCH`
(`ImapClient::uids()`), against the UIDs stored for it. A server with `ESEARCH` answers
that in ranges, so the size of the folder hardly matters. `VANISHED` is not used: the
IMAP library asks for it only when its own message cache is in use, and answers nothing
otherwise. A server without CONDSTORE offers only Off. Capabilities are detected
on connect/**Test** and cached on the feed. No OAuth re-consent is needed — the
granted IMAP scope already permits the `STORE`/`COPY`/`MOVE`/`APPEND`/`EXPUNGE`
writes. **Gmail is reconciled by the same folder model as every other host** — no
Gmail IMAP extensions are used.

**State mapped to IMAP.** Read ↔ `\Seen`, star ↔ `\Flagged`, custom label ↔ the
remote folder that mirrors it, deletion ↔ move to Trash, spam ↔ the Junk folder.
Standard state (read, star, spam, archive, deletion) is a column on the message; only
**custom** labels are folder memberships.

**Spam corrections.** On a Two-way feed, **Report spam** `MOVE`s the message into the
feed's Junk folder (a `COPY` on Gmail, which treats a copy into Spam as reporting it)
and **Not spam** `MOVE`s it from Junk to INBOX; the Junk folder need not be tracked.
A correction is unsent while `iem_spam_corrected_time` is later than
`iem_spam_synced_time`, and `ImapSyncer::pushSpam()` sets the second to the time of the
correction it sent once the move lands (or at once, when the message already sits where
its verdict says), so one made meanwhile is still unsent. Until then the source's folders do not override it: a Junk or INBOX arrival
changes the verdict only on a row with no unsent correction. On a Read-only feed a
correction stays local and is never sent.

**Custom labels are rows; folders are bindings.** A custom label is an
`ilb_inbound_email_labels` row of one mailbox (`ilb_iea_inbound_email_alias_id`), its
name (`ilb_label_name`) unique within that mailbox: only the mailbox's members see it,
and two mailboxes can each have a "Receipts". A message *has* a label iff it carries an
`ilm_inbound_label_members` row with `ilm_present_local` — the same truth for
locally-received and IMAP mail — and a message carries only labels of its own mailbox:
`InboundLabelMember::apply()` adds nothing else, whichever path asks (the reader, the
mobile apps, mail apps, filters, the archive importer). An IMAP folder
(`iif_inbound_imap_folders`) is a **binding** that mirrors one of its feed's mailbox's
labels to a remote folder on that feed (`iif_ilb_inbound_email_label_id`);
`ensureLabel()` binds the label of the folder's name, and replaces a binding to a label
that is gone or is another mailbox's. Pointing an account at another mailbox clears its
folders' bindings, so the next sync binds the new mailbox's labels; mail already stored
keeps its own mailbox's. Special-use folders (Inbox, Sent, Trash, Junk) and
the `\All` coverage view bind no label — their state is a message column, not a label.
The membership row is also the IMAP **shadow**: `ilm_present_base` records whether the
message was in the bound folder at the last sync, alongside the folder UID, so truth
and shadow share one row. Adding a label is a `COPY` (a Gmail label add) on a
multi-folder host or a `MOVE` on a classic one-folder host; removing is `STORE
\Deleted` + `EXPUNGE`; deleting is a `MOVE`/`COPY` to Trash. Operators pick which
folders are tracked on the mailbox editor; special-use folders are pre-selected.

**A UID is only good in its folder's generation.** A server can renumber a folder
(a restore, a migration, a folder recreated under the same name), announced by a new
`UIDVALIDITY`; after that, a stored UID names some other message. So every write the
sync makes — `STORE`, `MOVE`/`COPY` to Trash, `EXPUNGE` — and every pull match goes by
a UID of the folder's **current** `UIDVALIDITY`, asked of the server once per cycle.
A stored UID from another generation is re-found by Message-ID (exactly one match,
or the write waits) and written back; label memberships are re-found the same way,
a bounded batch per cycle, and a membership that cannot be re-found is kept, never
read as a removal. A moved message's locator carries the destination folder's
`UIDVALIDITY`. Removal by UID diff trusts the server's list only when it is as long
as the folder's `STATUS MESSAGES`, so a short or failed answer removes nothing. A
push the server keeps refusing (its folder deleted at the source) backs off —
doubling from a minute to a day (`iem_push_retry_after`) — instead of holding the
head of the queue. A message that vanishes from INBOX or another non-label folder is
looked for in the feed's other tracked folders and followed, or, when all of them could
be searched and none holds it, kept and marked gone from the source
(`iem_source_gone_time`). That is looked at when the folder changed, on servers with
**QRESYNC**, which raise a folder's change number for a removal too; 25 messages a
cycle. Elsewhere (Gmail) a stale place is caught when something is fetched from it.

**Changing labels from the reader.** The open-thread toolbar has a **Move to** (folder
icon, exclusive feeds) / **Labels** (tag icon, non-exclusive feeds, e.g. Gmail) control:
pick a folder to relocate the thread, or toggle label checkboxes. Each change applies or
removes the custom-label membership (`MailboxService::setMembership`, via the
`set_membership` action); when the label is bound to a Two-way feed the next sync
pushes the change to the source, and an unbound (local) label is pure membership that
never touches a remote.

The list's selection toolbar carries the same control for every ticked
conversation. Each list row arrives with `label_ids` (the custom labels any message
in the thread carries — the same union the thread endpoint's `folders` reports), and
a label's box reads the selection from them the way Gmail's does: ticked when every
selected conversation has the label, mixed (indeterminate) when some do, clear when
none does. Ticking puts the whole selection in, clearing takes it all out; the
rows in hand are updated and the panel stays open, so several labels can be set
in one visit. The one list change a label edit makes is taking the open label off
the selection, which removes those rows from that label's view.

**Creating a label/folder.** The same control has a **New label… / New folder…**
field, and is present on every mailbox — one with no labels yet shows the button
with just that field, since it is the one place a first label is made. Creating
one makes an `ilb_` label of the mailbox; on a mailbox with an IMAP feed it also makes
a tracked binding flagged `iif_pending_remote_create` (the remote folder does not
exist yet) and files the thread into it. The folder is materialized on the source
**during the sync push** — `ImapSyncer` issues the IMAP `CREATE`, clears the pending
flag, then `COPY`s the message in; pull/ingest skip a pending folder until it exists.
Creation is idempotent (a folder that already exists is adopted). Conversely, a label
created on the *source* is discovered each sync as an untracked folder — tick it on
the mailbox editor to start syncing it.

**Deleting a label.** Each row of the **Labels** panel carries a trash can at its right
edge, shown when the row is hovered (always shown on a touch screen). It opens a
confirmation that states the consequences and takes the label's name typed back before
the **Delete label** button enables; the act is not reversible. `delete_label`
(`MailboxService::deleteLabel`) removes one of the mailbox's labels: it comes off every
message that carries it (all of them the mailbox's; the `ilm_` rows are dropped) and out
of the mailbox's list, and the `ilb_` row is soft-deleted. Another mailbox's label is
refused with the same answer as an unknown one.
**No message is deleted.** Every feed folder bound to the label is unbound and untracked,
so the next sync neither re-materializes memberships nor re-mints the label from the
folder name (rediscovery never flips `iif_is_tracked` on an existing row); the
folder/label on the source itself is left as it is — nothing is deleted on a provider.
A list filtered to the deleted label falls back to the mailbox's Inbox. A filter whose
action applies the label keeps matching and simply skips the label. The name is free
again: the uniqueness index on (`ilb_label_name`, mailbox) covers live rows only, so
creating the same name afterwards makes a fresh label.

A label id that arrives with a request is the request's mailbox's or nothing:
`set_membership` changes only messages of the label's own mailbox, `delete_label` and a
`thread_list` `folder_id` refuse another mailbox's, and so do a filter's save and mail
apps' `label:<id>` folders. `ilb_name`, the column of the site-wide namespace labels
had before, is retired and read by nothing.

**The `\All` coverage view (Gmail All Mail).** An all-mail folder is tracked as a
**coverage source**, not a navigable label: it ingests every message — including
mail archived with no label — so nothing is missed, but it carries no label. It is
also where the source's own drafts surface, which is why the `\Draft` skip above is
folder-agnostic rather than a matter of leaving the Drafts folder untracked. In the
reader, the **mailbox root is the label-unfiltered “All Mail” view**, so messages with
no label are reachable there; the labels listed beneath it narrow to one label.

**Reconciliation.** Each cycle runs **Pull → Ingest → Push** on one connection.
Flags are a three-way merge keyed on a per-row dirty signal (a local change since the
last push wins over an incoming remote change). Custom-label membership is reconciled
through the single `ilm_` row: an element is dirty when `ilm_present_local` differs
from `ilm_present_base` — a column predicate a partial index covers, so the push scans
only the dirty rows. Each (message, label) bit is a conflict-free boolean merge; on a
one-folder host a divergent move converges to the local destination within two cycles
with no explicit tiebreak. A pushed change is re-read next cycle as a value-equal
no-op, so nothing loops.

**Deletion** (a separate **“Also sync deletions”** toggle): driven by the
`iem_delete_time` column, not a label. A local delete moves/copies the source message
to Trash (the locator follows, so it is never re-pushed); a message arriving in Trash
on the source soft-deletes the local row at ingest. Archiving (the `iem_is_archived`
column) is distinct from deletion and stays local.

**Compose / Sent** (the **“Enable compose / Sent sync”** toggle, on by default in the
connect wizard whenever sync is on, with the reader’s reply/forward feature): the
source Sent folder is ingested like any tracked folder,
so mail sent from the native client appears in Joinery. When a feed’s SMTP does not
auto-file sent mail (self-hosted / generic), Joinery `APPEND`s the sent copy to the
source Sent folder itself. Sent dedup is **by Message-ID only**: a compose send always
stores its own outbound row, carrying the Message-ID the message was sent with, and
the filed copy reconciles to that row on the next Sent ingest — adopting its IMAP
locator rather than inserting a second row.

A message filed in the source Sent folder reads as **sent mail** (`iem_direction =
'outbound'`) whichever folder stored it first: when the `\All` coverage pass wins the
race and stores it as an ordinary row, the Sent pass's dedup promotes that same row.
A **self-addressed** message is the exception — it stays inbound and shows in the
Inbox, exactly as the source mailbox files it. (A self-send this deployment
composed has no such row to promote: it reconciled onto the composer's copy at
ingest.) The promotion only ever lifts an
inbound row (outbound and draft rows are never touched) and stands down when a live
outbound row already holds the same `(Message-ID, recipient)` dedup key.

## Provisioning a mailbox in one call

`plugins/mailbox/includes/provisioning.php` exposes the headless provisioning
functions — register a domain, create a store-mode mailbox on it, and grant it
to a user, with no page or session plumbing:

- `mailbox_provision_domain($domain_name)` — ensures the domain row exists
  (files fleet domain claims on creation, exactly like a check row's
  add-domain fix). A hosted domain is created with a storing catch-all, as the
  Domains page's Add Domain form offers, so mail for an address nobody created
  (the server's own mail to `root`, `abuse@`) is kept in its Unmatched box.
- `mailbox_provision_mailbox($domain_name, $local_part, $user_id)` — domain +
  store alias + access grant in one call.

Both are **idempotent**: what already exists is reused, grants are added by
union (never overwritten), and re-running after a partial failure finishes the
rest. The protected-domain grant invariant is enforced at the mutation point;
the vault-unlock gate on routing changes does not apply because these only
create — they never edit an existing alias's destinations or mode. Callers own
authorization. The setup wizard's one-go apply (`wizard_provision` in
`admin_mailbox_setup_logic`) is the primary consumer.

### Preparing a domain for a management node

`plugins/mailbox/utils/managed_domain_prepare.php <domain>` is the CLI form of
the same idea, run **on this box** by a management node that just registered a
domain on the owner's behalf
([Server Manager § Managed Domain Registration](../../server_manager/docs/overview.md)).
It calls `mailbox_provision_domain()`, switches the mailbox on (`mailbox_enabled`:
off, every message for the domain is deferred until it expires), makes sure a DKIM signing key exists
(`provision_dkim.sh`, which never regenerates an existing key), and prints one
JSON line:

```json
{"ok":true,"dkim_ready":true,"records":[{"type","name","value","priority","note"}]}
```

The records come from `InboundEmailSetupCheck::dnsPlan()` — the same desired
state the Setup tab prescribes. That is the point of running it here rather
than computing the records remotely: this box is what knows its receive
topology, its SPF shape, its signing key and whether it speaks Joinery Direct,
and a record set computed anywhere else would be plausible and wrong. The
management node publishes what it gets; `dkim_ready: false` means the set is
usable but unfinished, so it publishes and comes back for the signing key.

Removals are omitted — a freshly registered domain has nothing to take away,
and an instruction about somebody else's record is not a new domain's business.

## Importing an existing archive

An IMAP feed pulls from a **live** account. An archive import reads a **dead** one:
a file the user already has — a Proton export, a Gmail Takeout, an mbox from
Thunderbird, a folder of saved messages. Between the two there is a way in from any
provider, including the ones that no longer exist.

The unit of work is an **import run**: pick a source file, say which mailbox it goes
into and which addresses were yours, choose what to bring, and let it grind. Runs are
resumable, reportable and reversible.

### Formats

| Format | Covers |
|---|---|
| mbox | Gmail Takeout, Thunderbird, Apple Mail |
| `.eml` / `.emlx` folder | Proton export, maildir, Apple Mail `Messages/`, any folder of saved mail |
| single `.eml` | one message |
| `.zip` | any of the above, zipped — which is how a folder actually arrives |
| `.tar`, `.tar.gz` | any of the above, from a Unix-side export |

`.pst` and `.olm` are **refused**, by magic bytes as well as by extension, so a
renamed one is still caught. Reading them needs an external binary, which would break
the zero-config install. The refusal names the way that does work: connect the account
as an IMAP feed, which also keeps working as new mail arrives.

**One archive is one run.** An export delivered as several parts is imported a
part at a time, which works as long as each part is self-contained. A part whose
mbox member was cut mid-message is not. The cut costs one message, silently, in
two halves: the earlier part still holds the message's separator and headers, so
it imports **truncated** — stored under its real Message-ID with however much
body the cut left it — and the later part's leading orphan bytes are **dropped**,
because `MboxSplitter` only starts a message at a separator. Nothing reports
either half, and the truncated copy is the worse one: it looks imported. Before
importing a multi-part export, check which shape it is:

```bash
php maintenance_scripts/dev_tools/takeout_parts_probe.php /path/to/export/
```

It lists every member with its uncompressed size, names any member appearing in
more than one part (those overwrite each other on extraction), and says for each
mbox whether it begins at a message boundary or part-way through one. Zips are
read from the central directory plus a 4 KB prefix; a `.tgz` gets one streaming
pass over the tar headers; a bare `.mbox` beside the parts is read directly.
Nothing is extracted, so it is safe to point at an export wherever it sits. It
exits `2` if it finds a cut. Reassembling a cut mbox is not built.

Saved messages inside a zip are read **in place** through `zip://` — a 50GB archive of
small messages is never expanded, which would otherwise double the disk this feature
needs. An mbox member is the exception: splitting one means seeking inside it and zip
streams cannot seek, so an mbox member is expanded into the run's working area once. A
tar is sequential-access only and is expanded whole. A working area is
`{site root}/cache/mail_imports/{run id}`, which no other account on the server can
open, and it is removed when the run finishes.

A container inside a container is **reported, not followed** — that way lies a zip
bomb, and no real export tool produces one. Files that are not messages are counted,
and the first five are named, in the run's note, so nothing is left out unsaid.

A maildir is read whole: `cur` and `new`, each message filed under the folder that
holds them (`.Sent/cur/…` is Sent). A message no mail program has shown yet has no
flags in its name, so in those two folders, and for any file without an extension, how
the file opens decides: a header line or a `From ` line is a message, and the server's
own index files (`dovecot-uidlist`, `maildirfolder`) are not.

Provider conventions are read where present and cost nothing where absent: Proton's
`<id>.metadata.json` sidecars, Gmail's `X-Gmail-Labels` header (where read state is
the *presence* of `Unread`), and maildir's `:2,` filename flags. A bare folder of
`.eml` files with none of these still imports correctly, just with less state.

#### Where a message lives, and what is merely laid over it

A message has one **location** and any number of **labels**, and an export gives both
in the same list. Telling them apart is what decides the whole import: a view like
Proton's *All Mail* sits on every message in the account, so reading one as a folder
files an entire archive under a single heading and loses the real one.

`MailArchiveReader::PROTON_LOCATIONS` is therefore an allow-list of the ids that name
a place — Inbox, Trash, Spam, Archive, Sent, Drafts, Outbox. Everything else numeric
is a view (*All Mail*, *Almost All Mail*, *All Sent*, *All Drafts*, *All Scheduled*,
*Snoozed*, the inbox category tabs) and is dropped. Dropping is deliberate on both
counts: a view is not a place, and an unrecognised number used as a name is how an
import ends up tagging thousands of messages with a label called `15`. Where two
locations somehow appear together, `PROTON_LOCATION_PRIORITY` decides — thrown away
beats filed away, so Trash and Spam win and the message stays out of an import that
did not ask for them.

The export's `labels.json` names every custom folder and label, and its `Type` field
says which is which — `3` for a folder, anything else for a label. A custom folder is
a location in its own right, so a message in one lands there rather than nowhere. A
custom label is applied as a label and leaves the location alone. Without the
manifest, custom entries are treated as labels: the name survives, the placement does
not, and a bare folder of `.eml` files still imports.

Formats that carry no folder information of their own — a lone mbox, a single `.eml`
— name the folder after the archive itself. That name is the one the **person typed**
(`mir_source_name`), never the path on disk: the file store appends a uniquifier to
keep names from colliding, and importing `Receipts.mbox` must not produce a folder
called `Receipts a7f3k2q1`.

### The two sources

Upload an archive, or pick a file already in your files. There is no server-path
option — pointing at a folder on the machine is not something a member can do, and an
uploaded archive becomes the user's own file the moment it lands, so an interrupted
run resumes against it rather than needing a re-upload.

**Uploading has no size limit.** The archive goes up through the platform's
resumable chunk transport under the `mail_import_archive` upload purpose
(`upload_init` / `upload_complete`, docs/api.md § Uploading something that is not a Drive file; Drive does not need to be on), so the bytes never
ride in a single request and `upload_max_filesize` never applies. A dropped
connection resumes from the server's byte count rather than starting the archive
again, which on a large export is the difference between a hiccup and an afternoon.

A file in an **encrypted** folder is listed but refused, with the reason. Drive
encryption is per-folder and inherited, and an encrypted file's plaintext exists only
in the browser — the server genuinely cannot read it. It is shown rather than hidden
because a user who cannot find their archive is worse off than one told why.

### One at a time

A person may have **one import going at a time**. While they do, the start form is not
on the page: in its place is a line naming the archive that holds the slot and what it
is doing. The form returns by itself when that run finishes — the page is already
polling, so no reload is needed.

A run counts as going in every state except `done`, `failed` and `undone`. That
includes `scanned`, where nothing is moving because the run has stopped to ask which
folders to bring: it resumes on the answer, so it holds the slot until it gets one.

The rule is scoped to **runs the caller started**, not to the mailbox. An operator
setting up somebody else's mailbox is still the person doing the importing, and two
grantees of one shared mailbox are two people.

`MailImportService::activeRun()` is the single answer to *is this person busy*. The
page render reads it, `mailbox/mail_import_status` returns it as `busy_run` so the
poller can flip the form back without re-deriving anything, and
`mailbox/mail_import_start` refuses on it — so a second browser tab cannot queue what
the first is already carrying.

### Where the form picks up from

Importing is rarely one archive. A Takeout arrives split across several files and a
provider migration means the same mailbox and the same address list over and over, so
the form opens on the **last run's answers**: the mailbox that run targeted, and the
addresses declared for it. An explicit `?alias_id` still wins, a mailbox the caller no
longer holds is not re-offered, and asking about a different mailbox falls back to the
suggestion for that one rather than carrying across a list written for another.

### Declaring your addresses

An archive carries no envelope. Without knowing which addresses were the user's, there
is no way to tell sent mail from received, and no way to know which of several
addresses a message actually reached. So the run asks — pre-filled from the last import
when there was one, otherwise from the account — and derives two things from the answer:

- **Direction** — mail from one of those addresses is mail you sent. The source's own
  filing outranks the headers: a message sitting in Sent was sent, even if its From is
  an address the user forgot to declare.
- **Delivery address** — the first of `Delivered-To`, `X-Original-To`, `Envelope-To`,
  then `To`/`Cc`, that names a declared address. Nothing matching falls back to the
  target mailbox's own address, which is the honest answer for a Bcc.

Sent mail records its first `To`, matching how mail sent from the reader is stored.

### Scan, then choose

The scan walks the source **once** and writes one `mie_mail_import_entries` row per
message. It stores no mail. That index is what makes any size work: nothing ever
re-parses the archive to find out what is in it, the preview counts are exact rather
than estimated, and resume is a `WHERE mie_state = 'pending'` query. A 500,000-message
archive means 500,000 narrow rows, which is unremarkable for Postgres and bought
cheaply — the scan writes them in bulk rather than one model save at a time.

On completion the run holds at `scanned` and the user picks folders, with **Spam and
Trash unticked**: an archive's spam folder is usually the largest thing in it and
almost never what anyone meant to keep. Anything left out is marked `skipped` rather
than deleted, so the final reconciliation can still account for every message found.

### Storing

Batches of entries, oldest first. Almost none of this is new code — live delivery
already parses bodies, splits attachments into private Files, computes thread keys,
seals content to the owner's vault, and treats a unique violation as a successful
dedup — so the importer points the existing store path at a different source of bytes.

Two properties of the schema carry the design:

**Dedup is free and correct.** Re-running an import over the same archive stores
nothing new, so resume-after-a-crash costs at most one batch, retry is safe, and "did I
already do this" needs no bookkeeping. The importer asks whether *this mailbox already
holds this message id in this direction*, which is stronger than the unique constraint
alone: on a protected mailbox a sent message's recipient is sealed content and cannot
be matched on a second pass.

**Filing and delivery address are independent.** `iem_iea_inbound_email_alias_id`
decides which mailbox the message appears in; `iem_recipient` records where it was
delivered. Mail can be gathered into one mailbox while each message still says
honestly which address received it.

Messages with no `Message-ID` get a stable synthetic one, `<sha256(raw)@import.invalid>`,
written into the stored copy so the row and its raw agree. It is derived from the bytes,
so the same message scanned twice produces the same id and still dedups; `.invalid`
(RFC 2606) can never collide with a real domain.

Imported mail carries its own `Date` header as its received time, so a decade of mail
sorts where it belongs instead of landing all at once at the import's clock. A folder
that is not one of the platform's own buckets becomes a label of the same name; the
standard buckets (Inbox, Sent, Spam, Trash, Starred, Archived) are columns on the
message and are handled by the store. Trash arrives soft-deleted, which is how the
platform models a bin.

Imported mail carries **no authentication verdict** — `unverified` across the board.
The stamps in an archived message were written by whichever server received it years
ago, and this deployment cannot vouch for them. The reader says so in as many words
("Sender not checked — imported from a mail archive, so it never arrived here to be
checked"), because on a deployment that has imported an archive this is the majority
of stored mail and reads as alarming otherwise.

### Attachments and where the bytes go

Every non-text part is split out into its own private `File` and linked from the
message's attachment manifest, exactly as live delivery does — the importer inherits
this by going through the same store path. Unlike an IMAP feed, which is
reference-backed and fetches parts from the source on demand, an imported message is
**self-contained**: the archive is the only copy of those bytes, so they are stored.
A large Gmail archive is therefore a real disk commitment.

A message the mailbox **already holds as references** — ingested over IMAP — gets its
attachment bytes too. The import still counts as a deduplication (no second copy of
the message, no run tag, so undo still cannot remove mail the run did not create),
but the bytes it was holding are kept rather than dropped. On a protected mailbox
they land sealed, which works even though an import runs in the background with
nobody signed in: sealing needs only the vault's public key. See **Attachment &
message storage** for the matching rules and what is deliberately never upgraded.

Those Files are tagged `email_attachment` (`fil_source`), which is what keeps them
out of the member's Drive listing and away from their Drive quota — an attachment is
not something the user filed in their Drive, and a thirty-thousand-message import
must not silently fill it.

The uploaded archive itself is tagged `mail_import_archive`: also not a Drive item,
because it is working material for one run rather than a file the member is keeping.
The file picker therefore offers Drive items **and** previously-uploaded archives,
which is what lets an interrupted run restart against the same file instead of
re-uploading gigabytes.

Undo reclaims all of it — attachment Files, manifest rows and any stored raw object
go with the message, through the model's own permanent delete.

### Any size

Both phases run in the **`RunMailImports`** scheduled task, because a 50GB scan cannot
happen inside a web request. Each pass claims one run with an atomic conditional
`UPDATE` — the same overlap guard `PollImapAccounts` uses — does **one bounded batch**,
and returns. A claim goes stale after 30 minutes, which is how a run whose pass was
killed gets picked up again rather than sitting claimed forever.

Scanning gets a time budget rather than a message count (it reads sequentially and
writes narrow rows), and hands back an opaque cursor the reader understands: a byte
offset for an mbox, a member index for a container. Storing gets
`mailbox_import_batch_size` entries. `mailbox_import_max_concurrent` caps how many runs
are underway deployment-wide so one enthusiastic user cannot starve the mail stack.

Progress is `mir_processed` against `mir_total_entries`. The counters are a count of
the entries, not a running sum: each entry's outcome is written the moment it is
decided, and after every batch `MailImportRun::recount()` sets the run's counters from
the entries' states in one atomic `UPDATE`, so a batch that dies part way leaves no
stored message uncounted. Every write to a live run is a targeted column update rather
than a model save, because the counters move underneath any model instance held for
more than an instant.

**Every entry is time-boxed.** `importBatch()` arms a SIGALRM watchdog
(`MailArchiveImporter::ENTRY_TIMEOUT_SECONDS`, 300s) around each entry, so a message
that sends a parser into a loop becomes one failed entry with a reason rather than a
cron worker pinned at 100% CPU holding the task's "already running" lock. The guard is
CLI-only by nature (pcntl does not exist under FPM), which matches where batches run.
Raw MIME parsing itself goes through core `MimeParse::parseMessage()`, whose cost is
bounded (see [Taking a message apart](#taking-a-message-apart)).

**The page shows when the next batch lands.** The import panel's poll carries
`next_batch` from `MailImportService::nextBatch()`: a countdown to the runner's next
pass (from the cron runner's own measured tick spacing,
`scheduled_tasks_cron_observed_interval`, plus its heartbeat) and how many messages
that pass takes (`mailbox_import_batch_size`, capped by what remains). When the
import task has been silent far longer than its cadence while a run is active, the
page reports the worker as stalled instead of counting down to a batch that will not
come.

### The run record

Per-entry failures are recorded on the entry with a reason and never abort the run —
one unreadable message must not cost the other thirty-five thousand.

Each batch that did something writes an `evl_event_logs` row under event
**`mail_archive_import`**, with failures rolled up by reason so four hundred messages
failing identically read as one line, plus bounded per-entry detail in the error log.
This is the same `MailRunRecord` machinery the IMAP run record uses, with one extra
bucket for what the user chose to leave out.

The reconciliation tripwire applies here too: `stored + duplicates + skipped + failed`
must equal what was seen. A shortfall is reported as `unaccounted` and marks the batch
unsuccessful, because a message that vanishes without a reason is exactly the failure a
set of counters alone hides. For the run as a whole, a finished run with any entry
still undecided shows that many as `unaccounted for` on the import panel.

**Every duplicate names what it duplicated.** A duplicate is not one outcome, and
the differences decide whether the message is actually in the mailbox:

| Reason | What it means |
| --- | --- |
| `Already in this mailbox` | The ordinary case. The entry carries the message id, and `— attachment bytes taken.` when the archive copy handed its bytes over. |
| `Stored by another process during this run` | The copy arrived between this entry's own check and its insert — a poll running alongside the import. Still here. |
| `Already stored on this site, in another mailbox` | The site-wide unique key collided with a row belonging to a **different** alias. This is the one that can mean the mailbox does not hold it. |
| `Already stored on this site — the colliding copy could not be identified` | The collision is real but the row cannot be resolved by lookup, which is what a sealed recipient looks like. |
| `The stored copy lists no attachments` | The stored copy has an empty manifest while the archive copy carries parts. The two disagree about what the message is. |

The last three are the report's **suspicious buckets**, defined once in
`MailImportEntry::SUSPICIOUS_REASONS` and matched by prefix so a reason can carry
the colliding id in its tail. A finished run holding any of them says so on its
row in the run list; the detail belongs to the reconciliation below.

### Proving nothing was lost

The counters above are self-consistent, but their denominator is the importer's
own scan — a message its reader never emitted is missing from all of them. The
denominator therefore comes from outside, and comparison is a two-step:

```bash
python3 maintenance_scripts/dev_tools/mail_archive_inventory.py archive.mbox -o inventory.jsonl
php maintenance_scripts/dev_tools/reconcile_mail_import.php --run=42 --inventory=inventory.jsonl
```

The inventory is Python because it must **not** be this codebase: it finds
message boundaries with the stdlib `mailbox` module and parses MIME with
`email`, so a bug in `MboxSplitter` or in Horde cannot hide from the report meant
to catch it. A disagreement between the two is itself a finding.

The reconciliation prints identifiers, never bare counts — a count comparison
passes whenever two errors cancel. It checks four things:

- **By Message-ID** — source ids with no row in the target mailbox. Soft-deleted
  rows count as present, since mail the source had in its bin is correctly
  stored as a deleted row.
- **By byte offset** — a message with no Message-ID is stored under a synthesized
  id derived from its bytes, which the inventory cannot reproduce, so those are
  matched by position instead: the inventory records each message's body offset
  and mbox locators are `offset:length` against the same file. This also
  localises exactly where the two splitters diverged. Offsets are unique only
  *within* a file, so an archive holding several mboxes needs `--member=NAME` to
  say which one the inventory covers; without it the comparison is skipped and
  reported as skipped rather than guessed at.
- **By attachment count** — per message present on both sides, the source's part
  count against the stored manifest's rows. Catches a dropped attachment on a
  message that is otherwise fine. Count, not filename: the two sides name and
  de-duplicate parts differently.
- **By ledger reason** — the suspicious buckets above.

It exits `0` when nothing is outstanding and `2` when there are findings, and
writes each full list to a file beside the inventory.

### Room to put it

An import writes considerably more than it reads, so free disk space is checked
against the size of the archive before a run is accepted, and again before every
batch while it works.

The estimate is **twice the archive**, and the reason it is not "the same size" is
that an archive is unpacked into more places than it came from: the RFC822 raw of
every message lands under `{site_root}/storage/`, every attachment is extracted
into its own File, and the message rows carry the headers and both body columns.
Attachments are therefore held twice over — once inside the raw, once on their
own — which alone takes a Gmail Takeout to roughly one and a half times its size
before the body columns are counted. `MailArchiveImporter::estimatedStorageBytes()`
owns that ratio; `DiskSpace` only ever answers whether a given number of bytes
fits.

Raw messages and attachments can sit on different filesystems, so both are
measured and the tighter one decides. A **1 GiB reserve** is held back on top of
whatever the job needs, because a disk with nothing spare stops Postgres
journalling and stops the error log recording why anything failed.

`MailImportService::startRun()` refuses an archive that will not fit, naming what
is needed, what is free, and how much to clear — a person is present at that
moment and can act on it. `RunMailImports` asks again each pass, because a run
lasting hours shares its machine with everything else: when a batch will not fit,
the run **holds** rather than fails. Its state, its pending entries and its stored
mail are untouched, the reason is written to the run, and the next pass continues
by itself once there is room. The task reports the hold as an error even though
the run is healthy — the machine is not, and a stalled import nobody was told
about is the outcome worth avoiding.

Where free space cannot be measured at all, the job is allowed. The check is a
safety net over the disks it can see, not an entitlement gate that a host hiding
`disk_free_space` could turn into a permanent refusal.

### What happens to the archive afterwards

The uploaded archive is **kept for a grace period after the run finishes**, not
deleted on completion. That is deliberate: undoing an import and running it again
is a normal thing to do — a reader improves, a folder turns out to have been
missed — and it needs the same bytes. Deleting them the moment a run completes
would be tidier and would quietly remove that possibility.

`PurgeMailImportArchives` (daily) collects archives whose run finished more than
`mailbox_import_archive_retention_days` ago, and a *Discard archive* button on any
finished run reclaims it immediately when the user knows they are done.

**An archive picked from the user's own Drive is released, never deleted.** It is
their file, it counts against their Drive quota, and they may well want it
afterwards — the importer only reclaims what the importer created, which is what
the `mail_import_archive` origin tag is for.

The run itself always survives losing its archive: the record of what was imported
outlives the file it came from.

Working directories (used only by formats that cannot be read in place — a zip
holding an mbox, a tar) are removed when a run finishes. The same task sweeps any
left by a run that ended some other way, which nothing else would collect.

### Undo

Available on a finished run. It permanently deletes every message carrying that run's
id — through the message model's own permanent delete, so attachment Files, manifest
rows, label memberships and stored raw objects all go with it — and removes labels the
import created that are now empty.

Mail that **deduped** against something already present was never tagged, so undo
cannot remove mail the import did not create; neither can it touch anything that
arrived afterwards. Labels that existed beforehand, or that still hold mail from
elsewhere, are left alone: undo reverses the import, not the user's filing.

The run itself moves to `undone` and keeps its entries, so the report of what happened
outlives the reversal.

### Surfaces

**Member** — *Import old mail* at `/profile/mailbox/import`.
**Admin** — the same tool in the Accounts tree beside IMAP feeds, at
`/plugins/mailbox/admin/admin_mailbox_import`, with a mailbox picker covering every
mailbox.

Both render the same panel and call the same logic; which mailboxes are offered is
decided by `MailImportService`. Mail goes into a mailbox the caller holds a live grant
on, or into any mailbox for whoever may change one (the level `InboundEmailAlias` is
written at, 8): imported mail reads like mail that arrived. Staff below that are members
here. The archive is always the caller's own file, whatever their level. The checks live
in the service, not in a view, so calling the API directly cannot bypass them.

Everyone who holds the mailbox sees that a run exists, its state and its counts. The
folders in the archive, the choice of what to bring in, undo and discard belong to the
person who started the run and to staff at the level that may change it
(`MailImportService::maySteer()`, 8).

A person who loses the mailbox before choosing what to bring in cannot open the run to
choose, so the next pass of `RunMailImports` ends it as failed, with that reason, and
nothing is imported. What was already chosen is imported to the end.

Actions are `mailbox/mail_import_start`, `mail_import_status`, `mail_import_select`,
`mail_import_undo` and `mail_import_discard` on `/api/v1`, with the browser-session credential. The start action
accepts `multipart/form-data` so an archive uploads in the same request that starts the
run.

### Settings

| Setting | Default | Purpose |
|---|---|---|
| `mailbox_import_enabled` | on | Master switch. Turning it off also stops runs already underway from advancing. |
| `mailbox_import_batch_size` | 1000 | Entries stored per task pass. Measured cost is roughly 150ms per message, so this is also how long a pass holds the cron runner. Below a few hundred, a large import spends most of its elapsed time waiting for the next cron tick rather than working. |
| `mailbox_import_max_concurrent` | 2 | Runs importing at once, deployment-wide. |
| `mailbox_import_archive_retention_days` | 7 | How long a finished run keeps its uploaded archive, so it can be undone and re-run. |

**Both tasks must be active** for imports to work: `RunMailImports` performs them
and `PurgeMailImportArchives` reclaims the archives afterwards. A task is
discovered from its manifest but activated in Scheduled Tasks — until then a run
sits at *Waiting to start*, which the import surface says plainly rather than
leaving it looking broken.

### Adding a format

One class extending `MailArchiveReader` (or `MailArchiveTreeReader`, if the format is a
tree of members) and one line in `MailArchiveReaderRegistry::READERS`. Order in that
list is priority: readers are asked in turn and the first to claim a file wins, so the
list runs from the most specific sniff to the loosest. A reader answers three
questions and no others — is this file mine, what messages are in it, and give me the
bytes at this position. The locator it hands out is private to it; nothing else ever
interprets one.

## Downloading a mailbox

A member takes a mailbox's mail out on **Download a mailbox**
(`/profile/mailbox/export`, linked from the reader's Settings menu; a superadmin
reaches any mailbox's from the **Download** button on the admin mailbox list). They
choose the whole mailbox, one folder, or one label, and get a **zip with one mbox
file per folder** — the format Thunderbird, Apple Mail and most providers import,
and that this plugin's own archive import reads back.

### What is in the zip

| Entry | Holds |
|---|---|
| `Inbox.mbox`, `Archive.mbox`, `Sent.mbox`, `Spam.mbox`, `Trash.mbox` | each message once, in the view it sits in — decided Trash, then Spam, then Sent (what the member sent), then Archive or Inbox |
| `{label}.mbox` | a single label's messages, when one label was chosen |
| `Messages not included.txt` | each message that could not be read, by folder, date and why |

Drafts are not exported: they are unsent work, and an import would file them as mail.
**Labels and state travel in each message's `X-Gmail-Labels` header**, the way Google
Takeout writes it: the view (`Inbox`, `Archived`, `Sent`, `Spam`, `Trash`), the
message's labels (a name holding a comma or a quote is quoted, its quotes doubled),
then `Unread` and `Starred`. The archive import reads that header, so a download
imports back with its folders, labels and read and starred state. Read and starred
also go in the headers mail programs read: `Status: RO` on a read message, and
`X-Mozilla-Status` (`0001` read, `0004` starred), so Thunderbird shows them too
(`MailExport::exportHeaders()`).

The mbox is mboxrd: a `From <sender> <asctime>` line before each message, and any line
of the message starting with `>`s and `From ` gets one more `>`. Each message is
`mailbox_message_bytes()`, as Download .eml serves it: the stored original byte for
byte, the original fetched from a connected source, or a rebuild marked
`X-Joinery-Rebuilt: yes`.

### Asking, and who may

`mailbox/mail_export_start` asks for a fresh second factor first
(`SessionControl::step_up_outstanding()`): years of mail in one file is the most a
stolen session could take. The caller exports what they can read — a mailbox they
hold a grant on, or any Standard mailbox for an all-access reader. A Private or
Fortress mailbox only its owner can download, since only their vault opens it.
Asking again while the same mailbox and folder is still being built returns that
build.

### How it is built, by level

| Level | Built by | Kept as |
|---|---|---|
| Standard | the `RunMailExports` task, one bounded slice per cron pass | plain mbox pieces under `{site root}/storage/mail_exports/{run id}/` |
| Private | the vault's deferred work (`mailbox_export`), a slice at a time while the owner is signed in and unlocked anywhere on the site | pieces sealed to the run's own key (`SealedFileContainer`), the key wrapped to the owner's vault on the run row; nothing plain on disk |
| Fortress | the owner's browser, on the download page | nothing on the server |

A run (`MailExportRun`, `mxr_mail_export_runs`) moves `queued → building → ready`
(or `failed`). A build writes whole pieces and records how far it got only once a
piece is on disk, so a pass killed halfway costs that piece and nothing more. **The
zip is put together as it downloads** (`/profile/mailbox/export_download?run_id=N`,
`MailExport::streamZip()`), deflated on the way out, so the server holds the mail
once; a Private download opens its pieces in the owner's window as they stream. Only
the person who asked can download it, after confirming it is them (a step-up in the
last five minutes): with a passkey on the page, else at `/profile/verify-stepup`,
which comes back to the page and starts the download (`#download-N`). When a build is ready the `RunMailExports`
task tells them (`mail_export.ready`, with their notification preferences; email by
default) — from cron, because a Private build runs in a request that has opened
sealed mail and writes nothing long outside a seal.

A message a build cannot read is left out and named in the note: one sealed to
another person's vault, one sealed with no window to open it, an end-to-end message
in a mailbox no longer at Fortress. A Private run's note is stored on its row in the
clear, so it names such a message by folder, date and number, never by subject.

A **Fortress** download is built in the tab (`assets/mailbox_export.js`):
`mailbox/mail_export_fortress_page` hands over each folder's rows as the reader's
thread payload carries them, ciphertext untouched; `MailboxFortress` opens them;
`MailboxMimeBuild` (`assets/mailbox_mime_build.js`) rebuilds each message exactly as
`MessageRebuild` would (a test builds the same messages both ways and compares the
bytes); `JoineryZip` writes the zip. Chrome and Edge write it straight to disk;
other browsers hold it in parts of about 500 MB (`{name}-part-01.zip`, …), each
saved with its own Save press. One mbox never crosses a part: a folder past 64 MB
continues in `Inbox (2).mbox` and on, which import files under the same folder. The
second factor given to start a Fortress run covers its paging for 12 hours.

### Keeping and deleting

A finished download waits for `export_retention_days` (default 7; 0 keeps it until
the member deletes it), and one that never finished is deleted the same many days
after it was asked for; the retention sweep removes the row and its pieces
(`MailExportRun::purgeExpired`). The member can delete one, or stop one being
built, from the page (`mailbox/mail_export_delete`). Deleting the mailbox or the
person deletes their downloads with it.
