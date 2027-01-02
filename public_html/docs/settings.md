# Settings System Documentation

## Overview

A setting is declared once, rendered by shared code, and validated on write
regardless of which page it came from.

Every setting lives in the `stg_settings` table, and every setting is described
by a **declaration** — an entry in `settings.json` at the `public_html/` root for
core settings, or in a plugin's `plugin.json` under `settings` for plugin-owned
ones. The declaration carries the setting's default *and* its field spec: label,
type, options, validation rules, whether it is a credential, whether it needs an
unlocked vault.

**If it is not declared, it is not a setting.** Three rules follow:

1. No page draws a settings field of its own. Pages ask `SettingsFieldRenderer`
   for a group.
2. Validation, credential handling and vault gating belong to the declaration,
   so every write path enforces the same rules.
3. A page may **wrap** declared fields with context — state lines, gating,
   conditional groups, connection tests — but may never introduce a field the
   manifest does not describe.

Duplication is allowed and total: the same declared group may appear on the core
settings tab and on a plugin's own page. That is one field shown twice, not two
fields that can drift.

There is no opt-out. Every non-`managed` setting renders on the settings pages,
so a declared setting always has at least one place it can be edited.

## How the Settings System Works

### Core components

| Piece | Job |
|---|---|
| `settings.json` / `plugin.json` | The declarations. The source of truth for what exists and what its rules are. |
| `SettingsDeclarations` | Reads the manifests and answers questions about them. |
| `SettingsFieldRenderer` | The only code that turns a setting into a form field. |
| `SettingsWriter` | Writes what an operator submitted on the settings page. |
| `Setting::put($name, $value)` | Writes one value from code — a setting the platform mints for itself. Refuses an undeclared name. |
| `Globalvars::get_setting()` | Reads a value, from the config file or the database. |
| `Setting` / `MultiSetting` | Row-level CRUD, used by the writers and by seeding. |

### Writing a setting from code

Some settings are not typed by anyone: a generated key id, the protocol the site
was last reached on, a cutover marker. `Setting::put()` is how code records one.

```php
Setting::put('backup_recovery_public_key', $b64);
```

The name has to be declared in `settings.json` or a plugin's `plugin.json`, and
`put()` throws otherwise — the same rule the settings page enforces. That
refusal is the point: an undeclared name writes a row nothing reads and no page
shows, so a misspelling becomes a setting that silently never takes effect.

Reading back is immediate: a write forgets what was read, so the next
`get_setting()` asks the table (see [How a setting is read](#how-a-setting-is-read)).

Raw SQL against `stg_settings` remains correct in two places, both marked with a
comment saying why: a conditional write whose `WHERE` clause is the point (an
idempotent no-op, a race guard), and installer or bootstrap code that runs
before declarations are loadable.

### The declaration

```json
{
  "name": "mailbox_forwarding_rate_limit_window",
  "default": "3600",
  "group": "forwarding",
  "label": "Rate-limit window (seconds)",
  "type": "number",
  "validation": { "number": true, "min": 1, "messages": { "min": "Must be 1 or more." } },
  "helptext": "Rolling window the per-alias and per-domain limits are counted over."
}
```

| Key | Meaning |
|---|---|
| `name` | The `stg_name`. Plugin settings must start with the plugin's directory name. |
| `default` | Seed value. Always a string — `"0"`/`"1"` for booleans, `"42"` for numbers. |
| `group` | Which box the field renders in. Pages request groups by name. Ungrouped core fields fall into `general`; ungrouped plugin fields fall into a group named after the plugin. |
| `label` | Field label. Required for anything renderable. |
| `type` | `text`, `number`, `checkbox`, `select`, `radio`, `password`, `textarea`, `color`, `user`. Drives the FormWriter call. A `radio` takes `options` like a `select` and may add `option_descriptions` (choice => one sentence shown under it). |
| `options` | Literal `value: label` map, for `select`. |
| `options_from` | `Class::method` returning a `value: label` map, for options that are discovered rather than fixed. |
| `options_include` | Path to the file defining that class, when it is not one of the always-loaded core classes. |
| `validation` | A FormWriter validation rule array, verbatim. |
| `show_when` | `{ "other_setting": "value" }`, or a list of values any one of which shows the field. Compiles to FormWriter `visibility_rules`. |
| `secret` | A credential: never emits its stored value; a stored one is a locked field with Reset (see Credentials below). |
| `vault_gated` | Changing it requires an open vault unlock window. |
| `access_class` | A class of `permissions.json` whose write level a change needs, on top of the page's own. `keys` (10) for a setting that would hand its writer more than level 8 holds: where a stored credential or the site's mail is sent (a server address, the email service, the address test mail is redirected to), what runs in every visitor's browser (`tracking_code` and the `Content-Security-Policy` settings), and which server the site's releases and its help come from (`upgrade_source`, `support_url`). `SettingsWriter` refuses a change below it, and the field is drawn locked. |
| `step_up` | A change is confirmed with the person's [second factor](account_security.md). For a setting the sign-in protections of every account hang on: whether passkeys work, the site's address, whether administrators must have a second factor, recovery through DNS. `SettingsWriter` saves nothing until the confirmation is there, keeps what was typed, and says where to confirm. |
| `managed` | Machine-written. Never rendered on a form. Mutually exclusive with `label`. |
| `rows` | Rows for a `textarea`. |
| `helptext` | Explanation shown under the field. |

Group headings come from a `settingsGroups` map alongside `settings` in the same
manifest:

```json
"settingsGroups": {
    "forwarding": "Forwarding",
    "retention": "Retention and limits"
},
```

A group of tuning most sites leave alone can start folded:
`"settingsCollapsedGroups": ["advanced"]` draws that box closed under its
heading, opened with a click. Its fields are in the form either way, so a save
writes them.

A plugin page can also show a group declared elsewhere, with
`"settingsMirrorGroups": ["inbound_provider"]`. The mirrored group is rendered
*and* writable from that page — it is the same field in a second place.

### Validation

`validation` is a FormWriter rule array, passed through unchanged and enforced by
`FormWriterV2Base::validate()`. Same code path, same vocabulary (`required`,
`min`, `max`, `minlength`, `maxlength`, `pattern`, `email`, `url`, `matches`,
`custom`, …), same error output as every other form on the platform. Anything
exotic registers through the static `FormWriterV2Base::registerValidator()`.

Three things fall out of that: rules declared once drive both the browser check
and the server check; failures render through the standard error path; and there
is nothing new to learn.

`SettingsWriter` seeds the rule set from the **declarations** for the names being
written, not from the fields the page happened to draw — so a page that never
rendered a field still cannot write past its rule. A `pattern` rule needs regex
delimiters (`"#^[a-z]+$#i"`), the same as anywhere else.

Only *changed* values are validated, on both sides. A settings form posts every
field on the page, so validating unchanged re-submissions would let one stored
value that predates its rule veto every save on that page. The writer skips
unchanged values, and the renderer marks each field with a rule
(`FormWriterV2Base::validateWhenChanged()`) so the browser checks it only once its
value differs from the one the page was drawn with.

Rules about a *combination* of settings (a plugin theme requires an active theme
plugin) and *side effects* of a change (a changed preview image bumps the
cache-busting index) are not per-field, and stay in the page's logic file.

### Credentials

A field declared `secret` never carries its stored value into the page. It is
drawn by FormWriter's stored-credential field (see
[FormWriter § Stored credentials](formwriter.md#stored-credentials)):

| State | The admin sees | Saving the form does |
|---|---|---|
| nothing stored | an empty field | stores what was typed; nothing when left blank |
| stored | a locked field showing dots, with a **Reset** button | keeps the stored value |
| stored, after Reset | an empty field, with **Undo** | stores what was typed; **removes** the value when left blank |

A locked field is disabled, so the browser does not submit it: a credential
missing from the request is kept. One that arrives blank is removed, and one
with text replaces what was there. `SettingsWriter` reads each submitted secret
through `FormWriterV2Base::process_secretinput()`, which is the whole rule.

**Level 10 changes a credential.** Below `SettingsWriter::SECRET_WRITE_PERMISSION`
(10) a credential is drawn locked with no Reset and a note saying who may change
it, and a save that sets, replaces or removes one is refused whole, naming the
field. CLI and scheduled tasks have no session and are not limited.

**Stored sealed.** A `secret` setting is stored sealed with
[`SecretBox`](secret_box.md), under its own name: `Setting::put()` and every
model save seal it (`Setting::sealForStorage()`; a value already sealed is
stored as it is), and `Globalvars::get_setting()` opens it again, so code
reads a secret setting like any other. One that can no longer be opened (its
key is not this deployment's) reads as no value. Every secret setting is
therefore a [sealed secret](sealed_secrets.md): one no manifest declares
otherwise is an `operator` secret, which the reconciler reports when it is
dead and seals when it finds it stored plain. With no `secret_box_key` on a
deployment a secret is stored as entered until there is one.

A `secret` normally renders as a password input. Declare `"type": "textarea"`
alongside it for a genuinely multi-line credential — a PEM private key, a
service-account JSON. It is drawn with the same three states, and the value is
withheld either way.

`SettingsFieldRenderer::secretField()` draws one credential. A page that draws
its own credential field calls it directly so the contract is the same
everywhere:

```php
SettingsFieldRenderer::secretField($formwriter, 'myplugin_api_key', 'API Key',
    $settings->get_setting('myplugin_api_key'));
```

The stored value is read only to decide whether anything is stored. It also
picks up the declared `validation` rules, so the browser check on that page
matches what the writer enforces on save.

A page that saves a credential outside `SettingsWriter` forwards the field only
when it arrived — `array_key_exists()`, never `$input[$name] ?? ''`, which turns
a locked field's absence into a blank that removes the value.

### Machine-written settings

A value written by code rather than by an admin is declared `managed`. It is
seeded and readable like any other setting, never appears on a form, and is
refused by the writer however the request arrives. Schema versions, cron
heartbeats, one-shot markers and keys minted on first use all belong here.

The managed-domain settings are the same idea across two machines. A
deployment whose domain was registered for its owner at checkout carries
`managed_domain_name`, `managed_domain_expiry_time`, `managed_domain_state`
and `managed_domain_manage_url`, written over SSH by the management node that
sold the domain and read by `ManagedDomainNotice` to decide whether — and how
urgently — to show the owner that the domain's renewal is about to become
theirs. Empty `managed_domain_state` renders nothing, which is what every
deployment that did not buy a domain this way has. Declaring them `managed`
is what keeps a local admin from editing a value only the management node can
know. See [Server Manager § Managed Domain Registration](../plugins/server_manager/docs/overview.md).

The outbound transfer count is one too. `outbound_transfer_month` holds what
this server has sent this month, as `OutboundTransferMeter` adds it up every
run of **Outbound Transfer Count** from the machine's own counters: the bytes
sent on the interfaces carrying the default routes, IPv4 and IPv6, from
`/proc/net/dev` (in a container, its own interface, which carries visitors'
downloads through the host's proxy; on bare metal, the machine's public
interface, so every site on it counts the machine). The reading is keyed by
the boot and the network namespace, so a reboot or a new container, which
start the counters again, count what is on them as new; an interface first
seen under the same boot is a baseline, since its counter holds everything
since boot. The first reading only sets the baseline. Past `outbound_monthly_notice_gb` (Admin → Settings →
Outbound transfer, 1000 by default, 0 for never) the admin header says so to
superadmins (`OutboundTransferNotice`) and one `site.outbound_transfer_high`
signal a month goes to them, with email on. The settings page shows the month
so far beside the figure. A site the operator hosts on its own account
(`hosted_plan_state` trial, subscribed, grace or shutdown) stays silent: the
management node watches that machine from the provider's figure.

`outbound_speed_ceiling_mbit` (Admin → Settings → Outbound transfer, empty by
default) is the site's own speed ceiling, and it can only slow the site down.
The machine holds every site to the lower of root's figure and this one
(`maintenance_scripts/install_tools/outbound_limits.sh`): the machine's
`joinery-limits` unit reads it from the site with
`utils/outbound_site_ceiling.php` and takes only a whole number, so a value
the site's own code writes cannot raise anything. The unit tells the site
what is in force in `/run/joinery/outbound_limits.site`, and
`OutboundCeiling` words it on the settings page: the server's figure, the one
in force, and how to go higher, which is a command on the server or, where
someone else hosts the site, a question for them. See
[Installation § The figures](installation.md#the-figures).

### Settings a management node writes

A deployment somebody else looks after carries settings its own admins do not
decide: the managed-domain notice, the hosting banner, the mail credentials the
management node minted for it. Each set is written by its own primitive, and
each of those carries **values only** — the setting names live in a script on
the node (`utils/managed_domain_notice.php`, `utils/hosted_plan_notice.php`,
`utils/hosted_mail_settings.php`, `utils/fleet_enroll.php`), where the
management node cannot reach them. The mail names are
`HostedMailSettingsMap::MAP`, one list on the node that the script and the
services enrol path (a self-hosted site's own Email step, writing the values
getjoinery answered) both write through.

**There is no general settings writer, and that is the design.** A primitive
that took a name and a value would let whatever is on the other end of that
channel write any row in `stg_settings` — which is where the credentials are,
and where the mail settings are. A site whose outbound mail can be redirected is
a site whose password-reset email can be redirected, so the ability to *name* a
setting is the ability to take over accounts on every node a management node
manages. Each new set of pushed settings therefore costs a small node-side
script and an entry in the agent's vocabulary. That cost is the feature.

**What that bounds, and what it does not.** Compiled names decide *which*
settings a management node can write. They do not decide *which nodes* it can
write them on: any deployment whose agent offers a primitive can be handed that
primitive's values by the management node it joined — a site the operator hosts,
a site on the buyer's own cloud account, or a site somebody self-hosts and
enrolled for management. The `hosted_mail_settings` primitive is the one where
that matters, because pointing a site's outbound mail somewhere else also points
its password-reset email somewhere else.

That reach is accepted deliberately. Enrolling a node already grants its
management node `apply_update`, the three restores and `decommission_site` — the
power to replace the site's code outright, which subsumes redirecting its mail.
The distinction weighed against it is that those powers are loud and a
redirected mail server is quiet, and the judgement made was that a node's
operator has already extended total trust to the management node it joined. It
is written down here so the acceptance is explicit rather than assumed.

Two consequences worth knowing:

- **A pushed setting is not automatically off-limits locally.** The mail
  settings are ordinary, editable fields: an owner who outgrows a hosted
  allowance moves to their own mail account by editing them. The operator writes
  them once; the owner owns them. Only the `hosted_plan_*` banner values are
  also `managed`, because nothing local has an opinion about them.
- **Every push converges rather than merges.** A value the management node stops
  sending is *cleared*, which is what retires a stale banner and what hands a
  site back to its owner's own mail account. A setting the primitive does not
  carry is never touched.

### Registrar credentials

The domain-registration leg's credentials
(`server_manager_namecheap_api_user`, `_api_key`, `_client_ip`, `_sandbox`,
`_promotion_code`, and `server_manager_domain_tlds`) are declared by the
server_manager plugin but entered on **Server Manager → Provisioning**, not on
the settings page — the card there writes the API key and the promotion code
through `ProvisioningSetup::writeSecret()` and shows the
account-eligibility and IP-allowlist constraints beside the field they apply
to.

### Blank number settings

A declared `number` setting that is stored blank, or missing, reads as its declared
default: `Globalvars::get_setting()` answers the default rather than the `''` that
`(int)` turns into 0. A stored `0` is a value and is read as stored. Clearing a number
field on a settings page therefore puts it back to its default.

A `number` setting saves digits only, whatever `validation` it declares: `3 months` and
`2.5` are refused where they are typed. One whose declared default has decimals (`"1.00"`)
takes them. A stored value that is no number is named under its box, which a browser
draws empty; a retention window that is one deletes nothing.

### Missing settings

`Globalvars::get_setting('name')` for a row that does not exist (and is not a declared
number with a default):

- returns an empty string (`''`)
- logs `Settings: Returning empty default for missing setting 'name'`
- does not remember the empty value by name, and does not throw

Pass the `$fail_silently` flag to suppress the log where absence is expected.

### How a setting is read

`Globalvars::get_setting()` answers from the site's config file when the file
sets the name. Anything else comes from `stg_settings`:

- **A web request reads the table once.** The first setting that needs the
  database loads every row with one statement, and every later setting in the
  request, present, blank or missing, is answered from that copy. A sealed
  secret sits in the copy sealed and is opened when it is asked for.
- **A command-line process reads one setting per statement.** A worker or an
  installer runs long enough to need a value another process wrote after it
  started, so a blank or missing setting is asked of the table every time.
- **A value that is not blank is remembered by name** for the rest of the
  process, in both. `forget_setting($name)` drops it.

The request's copy is dropped, so the next read loads the table again, whenever
the table may have changed under it: any statement that writes `stg_settings`
(the `Setting` model, `SettingsWriter`, raw SQL: all of it passes `GuardedPdo`,
which does the dropping), a rollback, `forget_setting()`, and a switch between
the live and test databases. Code that writes a setting and reads it back needs
to do nothing.

What a web request does not see is a setting another process changes while the
request is running: the next request does.

A command-line script that stands in for a web request (the request profiler, a
test) switches the web behaviour on with `Globalvars::read_whole_table(true)`.

`Globalvars::config_file_setting($name, $default)` reads the config file alone
and never asks the database, for code that runs while the database link is
being opened.

### The database link

`DbConnector` connects to PostgreSQL over its unix socket, which is faster than
TCP to `localhost`, and falls back to TCP on port 5432 when the socket is
missing or refuses the link. The socket's directory is the config-file setting
`db_socket_dir` (default `/var/run/postgresql`); set it blank to use TCP only. A
socket that could not be used is logged once and left alone for ten minutes.

### Reserved names

Not every field in a POST is a setting. The form machinery contributes a CSRF
token, submit buttons, captcha responses and the routing parameter, and the
General page renders `*_readonly` mirrors of paths that come from
`Globalvars_site.php`. `Setting::isReservedName()` names that boundary — the
fixed list, the `submit_*` and `clear__*` prefixes, and the `*_readonly` suffix.
Those names are never written and never created.

### Checking settings against their providers

Payment, Email and General Settings each have a **Run All Validations** button:
whether each Stripe and PayPal key opens and each Stripe webhook endpoint
carries the events the site needs, whether the mail services are set up and the
From domain's SPF, DKIM and DMARC records pass, and whether Composer is found.
A management node that sells hosting also checks that a hosted order can be
fulfilled.

The checks are functions in `SiteValidations` (core), which runs the checking
classes it names: `CoreValidations`, the store's `StoreValidations` and
server_manager's `ServerManagerValidations`; a class whose plugin is off is not
run. Each check answers a row: an id, a status (`pass`, `warn`, `fail`, `skip`),
one reason word, detail words and a sentence the settings page shows. A setting
never filled in is `skip`, and a provider that cannot be reached is
`unreachable`, never a refused key. Each provider call is a read with the
site's own keys.

`SiteValidations::run()` gives the same rows without the sentence, each held
to words the checking class declares as literal strings in its `CHECKS`
constant; anything else becomes `fail` / `error`. That is what the
`site_validations` agent word sends to a management node
(`maintenance_scripts/sysadmin_tools/site_validations.php`). A new check is a
case in its class's `run_check()` and an entry in `CHECKS`; a new checking class
is named in `SiteValidations::CLASSES`, and the `site_validations_gate` test
holds every one to the rule.

## Adding a setting

### Core

Add an entry to `settings.json`:

```json
{ "name": "my_feature_enabled", "default": "0", "group": "general",
  "label": "My feature enabled", "type": "select",
  "options": { "1": "Yes", "0": "No" } }
```

Run `update_database` from admin utilities to seed the row. It appears on the
settings pages automatically.

### Plugin

Add an entry to the plugin's `plugin.json` under `settings`. The name must start
with the plugin's directory name:

```json
"settings": [
    { "name": "myplugin_api_url", "default": "", "group": "connection",
      "label": "API URL", "type": "text",
      "helptext": "Base URL of the service." },
    { "name": "myplugin_api_key", "default": "", "group": "connection",
      "label": "API Key", "secret": true }
],
"settingsGroups": { "connection": "Connection" }
```

Run "Sync with Filesystem" from the admin Plugins page. The plugin gets its own
section on **Admin → Settings → Plugin Settings**, one independent form with its
own Save. Nothing else is needed — there is no form file to write.

The manifest is also the write scope: a save writes only the names the submitting
plugin declares.

### Available field types

| `type` | Renders as | Notes |
|---|---|---|
| `text` (default) | text input | |
| `number` | number input | declared `min`/`max` also drive the browser spinner |
| `checkbox` | checkbox | value is `"1"` or `"0"` |
| `select` | dropdown | needs `options` or `options_from` |
| `textarea` | multi-line box | `rows` sets the height |
| `color` | colour picker | stores the hex value |
| `user` | user search picker (`user_search`) | stores the user id; shows the chosen user by name; a save refuses an id that is no user |
| `password` | password input | never emits a value |
| plus `secret: true` | password input, or textarea with `type` | never emits a value; locked with Reset when stored |

A `checkbox` is drawn with a hidden `0` of the same name in front of it, so an
unticked box still submits. Without that, a browser sends nothing for an unticked
box, "absent" is indistinguishable from "not on this page", and the setting could
be turned on but never off.

### Options that are discovered rather than fixed

```json
{ "name": "mailbox_provider", "default": "postfix", "group": "inbound",
  "label": "Active inbound provider", "type": "select",
  "options_from": "InboundProviderRegistry::labels",
  "options_include": "plugins/mailbox/includes/InboundProviderRegistry.php" }
```

The method returns a `value => label` map. Adding a provider class adds its
option — nothing else changes.

Core lists live in `CoreSettingOptions`: themes, looks (the registered style
themes), theme plugins, timezones, site folders, homepage candidates, email
and mailing list services, email templates, connected mail accounts. Anything whose choices can be written down belongs in
the manifest as a literal `options` map instead.

An option list keys on **what gets stored**, which is whatever the code that
reads the setting looks the value up by. The email template settings key on the
template *name*, because `EmailTemplateRenderer` filters on `emt_name`; keying them on
the row id would produce a dropdown that reads correctly and stores a value no
consumer can resolve. Where a stored value is not in the list, `CoreSettingOptions`
keeps it and labels it rather than dropping it, so a wrong value stays visible
and survives a save instead of being quietly swapped for whichever option sorted
first.

### Conditional fields

Declare `show_when` on the field that should appear, naming the setting and value
that reveals it:

```json
{ "name": "comments_active", "group": "blog", "label": "Allow comments",
  "type": "select", "options": { "1": "Yes", "0": "No" },
  "show_when": { "blog_active": "1" } }
```

A field several choices share names them all:

```json
{ "name": "cloud_storage_region", "group": "cloud_storage", "label": "Region",
  "show_when": { "cloud_storage_provider": ["generic", "s3", "wasabi"] } }
```

The renderer inverts this into FormWriter `visibility_rules` on the trigger
field, across the whole page — so a picker in one box can reveal fields in a
later one — and over the whole group before a page's `only` narrows it, so a
page that draws a group one field at a time in its own order still gets the
picker's rules. Never hand-roll a JS toggle.

## Wrapping declared fields with context

Some pages reason about the deployment rather than about a field. The mailbox
settings tab decides whether a spam scanner is present, whether the deployment
receives through a relay, and what happens when outbound mode flips. None of that
is field metadata.

The split:

- **Value-driven visibility** — "show the SRS secret when SRS is on" — is
  `show_when` in the declaration, and behaves identically on every page.
- **Topology-driven gating** — "no scanner on this box, so disable learning" —
  stays in the page, which decides *whether to render a group at all*, may
  disable fields within it, and may print state lines around it.

```php
require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));

if ($scanner_present) {
    $page->begin_box(array('title' => 'Spam filtering'));
    echo '<p>' . htmlspecialchars($scanner_state) . '</p>';
    SettingsFieldRenderer::renderGroup($form, 'spam', array(
        'source'   => 'mailbox',
        'disabled' => $learning_available ? array() : array('mailbox_spam_learning_enabled'),
    ));
    $page->end_box();
}
```

A page may skip a group, gate a group, or annotate a group. It may not render a
field the manifest does not declare.

### What the renderer takes

| Method | Use |
|---|---|
| `renderGroup($form, $group, $options)` | one group, no heading — the page supplies its own box |
| `renderGroups($form, [$group, …], $options)` | several groups, each under its declared heading; this is how the settings tabs are built |
| `renderSource($form, $plugin)` | every group a plugin declares, in manifest order — what the Plugin Settings tab hands each plugin |
| `secretField($form, $name, $label, $stored)` | one credential, when a page needs it outside a group |

`$options`:

| Key | Effect |
|---|---|
| `source` | `core` or a plugin name |
| `only` | render just these names — a page splitting one group across two boxes calls `only` twice rather than declaring the group twice |
| `skip` | leave these out |
| `disabled` | render these, but not editable |
| `values` | show these values instead of the stored ones |
| `field_options` | extra FormWriter options per field, for page context. `helptext_append` is read by the renderer and adds to the declared help rather than replacing it; select fields also take `skip_options` and `option_labels` |
| `heading_level` | tag for `renderGroups` headings, default `h4` |

`only` and `skip` both narrow a set the manifest decided; neither can add a field.

### If a page draws one anyway

Every FormWriter render method funnels through `registerField()`, so that is the
one place that sees every field however its name was computed — the case a grep
cannot catch. Drawing a declared setting outside the renderer throws on a box
with `debug` on, naming the setting, its group, and the manifest file to edit. In
production it is logged and the field is drawn: a live site refusing to render a
settings page over a manifest problem would be the worse failure.

## Saving

Every settings page posts through `SettingsWriter`:

```php
$write = SettingsWriter::write($input, array(
    'page'   => 'admin_mailbox_settings',   // for the log and messages
    'source' => 'mailbox',                  // restrict to one plugin's declarations
));
SettingsWriter::reportTo($write, '~/plugins/mailbox/admin/~');
```

It returns what happened:

| Key | Meaning |
|---|---|
| `written` | names whose stored value changed |
| `refused` | submitted names that are not writable settings |
| `vault_blocked` | names held back for want of an unlock window |
| `errors` | `name => messages` from the declared validation |
| `cleared_secrets` | credentials removed: the field was unlocked with Reset and came back blank |

`reportTo()` turns that into the messages an admin sees. A refused name is a
manifest bug, not admin error, and it is said out loud — silence is how junk rows
accumulated for two years.

Behaviour worth knowing:

- **An unchanged value is not a write.** The forms post every field on the page,
  so writing unchanged values would re-stamp `stg_update_time` on a hundred-odd
  rows and destroy the only record of when a value actually changed.
- **A validation failure writes nothing at all**, rather than writing the valid
  half and leaving the admin to guess. The fields drawn in the same request show
  what was typed (`SettingsWriter::typed()`), except a credential, so a page
  answers a refused save by drawing itself, not with a redirect. A page that
  refuses before it calls `write()` hands the input to `SettingsWriter::keepTyped()`.
- **The vault gate blocks the change, not the save.** Everything else on the page
  still saves, and the admin is told what was held back. The settings page draws
  a vault-gated field marked Protected, and locked, saying where to unlock, while
  the acting admin holds a vault with no open unlock window
  (`SettingsWriter::heldForUnlock()`, the rule the writer applies). An admin with
  no vault is not held.

### Enforcement and shadow mode

`SettingsWriter::ENFORCE_SCOPE` controls whether an *undeclared* name submitted
to an unscoped save is refused or written-and-logged. It is a code constant, not
a setting — a setting governing settings writes is a circularity nobody wants to
debug.

With it off, an unscoped save behaves as it always did and logs what it would
have refused. That log is the evidence for turning it on: the set of names a
settings page can submit is not literal in its source (the Email tab builds its
fields from each provider's declarations), so no source sweep can answer the
question, but exercising the pages can.

Scope refusals — a name belonging to core or another plugin when the caller named
one source — are enforced unconditionally, in both modes.

## Using settings in code

```php
$settings = Globalvars::get_instance();

$url = $settings->get_setting('myplugin_api_url');

// Booleans are stored as the strings "1" and "0".
if ($settings->get_setting('myplugin_enabled') === '1') { /* … */ }

// Numbers need a cast, and a floor for the empty case.
$limit = intval($settings->get_setting('myplugin_limit')) ?: 100;

// JSON for structured values.
$config = json_decode($settings->get_setting('myplugin_config'), true) ?: array();
```

There is no `set_setting()`. Code that must write a setting goes through
`SettingsWriter`, or through `Setting` directly for a `managed` value.

## Plugin uninstall

Uninstalling a plugin deletes the rows it currently declares
(`Setting::unseed_declared()`). Rows from settings the plugin used to declare and
has since dropped are left in place by design — but they will then fail the
"every row is declared" check, so drop them in a migration when you drop the
declaration.

## OAuth provider settings

OAuth app credentials are core settings, shared across every consumer (inbound
IMAP, social login, outbound send), and are entered at **Admin → System → OAuth
Providers**:

| Setting | Notes |
|---------|-------|
| `oauth_google_client_id` | |
| `oauth_google_client_secret` | stored **encrypted** via `SecretBox` |
| `oauth_microsoft_client_id` | |
| `oauth_microsoft_client_secret` | stored **encrypted** via `SecretBox` |
| `oauth_microsoft_tenant` | `common` / `organizations` / `consumers` / a tenant id |

Client *secret* values are written through `SecretBox` before being persisted and
decrypted on read by the provider's `getClientSecret()`, so a secret is never
stored in plaintext. [`SecretBox`](secret_box.md) is keyed from `secret_box_key`
in `config/Globalvars_site.php`. See [OAuth2 Core](oauth2.md) for the OAuth
abstraction.

## System-managed settings

Some settings are changed through a dedicated screen rather than the settings
pages, because changing them has consequences the settings form cannot check.

| Setting | What it controls | Where to change |
|---|---|---|
| `theme_template` | Active page theme: the pages, their logic and styling | Admin → Settings, or Activate on System → Themes (`/admin/admin_themes`) |
| `theme_look` | The style theme applied over the page theme (stylesheets, fonts, images), or none | Admin → Settings, or Apply and Remove on System → Themes (`/admin/admin_themes`) |
| `active_theme_plugin` | Plugin that provides the theme | Admin → Settings |

Both theme slots are vault-gated, and the Themes page writes them through the
same path as the settings page, so Activate and Apply refuse while the vault
is locked exactly as the settings form does. A style theme never appears in
the active theme list, and the sync clears `theme_look` when the theme it
names is gone or has gained pages. See the
[Plugin Developer Guide](plugin_developer_guide.md#style-themes).

**Do not confuse `theme_template` with `site_template` in
`config/Globalvars_site.php`.** The latter is the site installation directory
identifier and is almost never changed after setup.

## Transport security headers

Every page sent through `PublicPageBase` (public views and, through `PublicPage`, the admin) carries a set of response headers that tell the browser what it may do with the page. They are emitted by `PublicPageBase::send_transport_headers()`, and most are switchable in the **protocol** settings group. A page the static page cache answers carries the same headers: the cache records them with the page (`StaticPageCache::TRANSPORT_HEADERS`) and sends them again on every serve, and each of these settings declares `clearsPages: ["/"]`, so changing one empties the cache. Under `protocol_mode = https_redirect` a plain-HTTP visit is never answered from the cache; the page is built, and redirects. `Strict-Transport-Security` is the one header decided per request: the cache records the site's value with the page and sends it only to a request that arrived over HTTPS, whichever way the saved copy was built.

| Header | Setting | Default |
|---|---|---|
| `Strict-Transport-Security` | `enable_hsts` (on every page reached over HTTPS, unless `protocol_mode = http`); `hsts_include_subdomains` adds `includeSubDomains` | on, this domain only |
| `X-Content-Type-Options: nosniff` | always sent | — |
| `X-Permitted-Cross-Domain-Policies: none` | always sent | — |
| `X-Frame-Options: SAMEORIGIN` | `enable_x_frame_options` | on |
| `Referrer-Policy: strict-origin-when-cross-origin` | `enable_referrer_policy` | on |
| `Content-Security-Policy` | `enable_csp`, `csp_report_only`, `csp_strict_scripts`, `csp_form_hosts` | on, enforced; strict policy enforced; no extra form addresses |

**A page whose address carries a credential** (a link made for one person: a share token, a one-time code from an email, a signing link) passes `'credential_in_address' => true` to `public_header()`. The header then sends `Referrer-Policy: no-referrer`, leaves out the site's analytics snippet (a script on the page can read the address whatever the referrer policy), treats the page as no valid page, so no page view stores the address, asks search engines not to index it, and builds the page for every visitor, so the page cache keeps no copy of it and no record of its address. A page that receives such a code only to redirect (`/login?act_code=`) needs none of it. `tests/functional/credential_in_address_test.php` lists every such page and pins each one. The web server's own access log still records each request's address, credential included: it is read only by those who can already read the database, the same boundary. `'consent_banner' => false` leaves the cookie banner out of a page in the same way `'tracking_code' => false` leaves the snippet out.

**Content-Security-Policy** names the hosts that may supply scripts, styles, fonts, frames and fetches, so an injected script or a leak to an unlisted host is stopped by the browser itself. The policy is `PublicPageBase::csp_policy()`: `'self'` plus the single-purpose vendors the platform itself embeds — Stripe and PayPal (scripts, checkout frames, their API calls, the PayPal redirect form), hCaptcha, YouTube and Vimeo players, Google Fonts, the Cloudflare Web Analytics beacon (injected at the edge by a zone that has it on, so the tree never shows it), and in `frame-src` only the embeddable products an operator pastes into content (Wistia, Loom, Twitch, Spotify, SoundCloud, Calendly, Typeform, Google Docs, Forms and Calendar, Eventbrite, OpenStreetMap, CodePen, Google Maps) — with `object-src 'none'`, `base-uri 'self'`, `frame-ancestors 'self'`, and a `form-action` that names the payment redirects and every OAuth provider's consent page (Chrome holds a redirect after a POST to `form-action`). Images and media may come from any https host, because operator content and the mail reader load them from everywhere. A frame is walled off from the page, which is why an embed host can be listed and a script host cannot: an embed snippet that is a script tag plus a placeholder (X, Instagram, Facebook, tag managers, chat widgets) runs that vendor's code on every visitor's page and stays out. Google's reCAPTCHA scripts are listed only while both of its keys are set, and by address (`https://www.google.com/recaptcha/api.js` and `https://www.gstatic.com/recaptcha/releases/`), never by host: both hosts serve many other scripts. There is no general-purpose script CDN in the list: allowing one would let an injected tag load any library that CDN hosts, including the ones written to defeat a CSP. Every library the platform uses ships under `assets/vendor` or the theme, and plugins load every asset locally. The standard policy keeps `'unsafe-inline'` for scripts and styles; for scripts, the strict script policy below takes its place, and only styles keep it.

Both settings ship on and enforcing.

`csp_form_hosts` lists further addresses this site's forms may post to, one exact `https://` origin per line (no path, no wildcard; the setting refuses anything else, and `PublicPageBase::site_form_origins()` drops it again when it reads the value). It is for a form an operator pastes into content, such as a Mailchimp sign-up posting to `https://NAME.us14.list-manage.com`. Each address goes into `form-action` on that site only, so anything injected into one of its pages could post there too, which is why it names an address and never a whole provider. The embed's script and stylesheet stay blocked; the theme styles the form.

The page admin view and the component editor warn, beside the content, about anything in it the enforced policy stops: a script written into the content, an action written into an element, a `javascript:` link, a script from an unlisted host, and a form posting to an address `form-action` does not list, with the setting to change for the last (`ContentScriptCheck`, which reads the policy the site actually sends). `csp_report_only` on sends the same policy as `Content-Security-Policy-Report-Only`, which blocks nothing and reports every violation to the browser console — the way to see what a page would lose before deciding. A page that needs a host the policy lacks is a platform change to `csp_policy()`, pinned by `tests/security/csp_header_test.php`, which also fails on any script CDN or a bare `https:` in `connect-src`.

### The strict script policy

`csp_strict_scripts` (off, report, enforce; enforce by default) controls a second policy under which the browser runs no inline script at all: only script files from the site itself and the vendor hosts the standard policy lists. Its `script-src` is the standard one without `'unsafe-inline'`, with no nonce and no hash, so an inline `<script>`, an inline event handler (`onclick="..."`) and a `javascript:` link are all refused, whoever wrote them, including a script that turns up inside stored content. Page code lives in files under `assets/` or the plugin or theme, and data reaches it through a `<script type="application/json">` block or `data-` attributes, which the browser never runs.

- **report:** the standard policy is sent unchanged, and the strict one goes beside it as `Content-Security-Policy-Report-Only`. Nothing more is blocked.
- **enforce:** the strict policy replaces the standard one. While `csp_report_only` is on, it is still sent report-only.

In both modes the strict policy carries `'report-sample'` and `report-uri /api/v1/csp-report`. The browser posts each refusal there, with no sign-in, and `CspReport` records it as a Warning row in the error list, for example *"Strict script policy would refuse an inline handler on /profile/security: doThing(1)"*. The address is its own channel with its own limit (3,000 requests an hour per network; a refused one leaves no trace), so a page full of refused handlers never spends the general API budget that sign-up and password reset share. Anyone can post to it, so it keeps little:
- only pages on the site's own host, by path;
- the blocked item as an origin at most, and a 40-character sample with no markup or quote characters;
- nothing a browser extension added (a source file or blocked item at an extension's address, such as Chrome's `chrome-extension`): the site has nothing to fix there;
- one row per page, directive, file and line an hour;
- at most 20 rows an hour from one network, and 100 an hour in total.

A report row never becomes an automatic problem report, since anyone can write one.

The site's own pages write no inline script and no inline handler, so under `enforce` every page works as it does under `off`. How a page passes code and data without them, and the `data-jy-*` attributes that cover the common cases, is in [Admin Pages § No inline script](admin_pages.md). A page the static cache holds is served with the headers it was built with; a deploy flushes the cache, and so does changing any of the settings above.

Two tests hold the tree to that:
- **The source sweep** in `tests/security/csp_header_test.php` fails on any inline handler, handler option passed to a writer (`'onclick' => ...`), inline script with no `src`, or `javascript:` URL, in PHP and JS outside vendor, tests and docs. Its ceilings file (`tests/security/inline_script_sweep_ceilings.json`) lists no file. A line that matches the patterns but isn't inline script says so with `jy-allow-script: why`. The same test checks that the enforced `script-src` holds only `'self'`, the vendor hosts, `'wasm-unsafe-eval'` and `'report-sample'`.
- **The page walk**, `tests/security/inline_script_walk_test.php`, does the same for each page as sent: it signs in as a member and as a superadmin and fails on any page that sends one (`inline_script_walk_ceilings.json` lists none). The pages it can't read (they need a record id, or redirect) are listed there too, and that list may only shrink; the sweep covers their source. It also checks that no response names a nonce in any CSP header.

The ceilings files stay: a file or page that gains an item fails, and a ceiling only goes down (run the test directly with `--lower`). A missing ceilings file fails; only `--baseline` makes a new one.

## Troubleshooting

### A setting does not appear on any page

Check that it is declared, and that it is not `managed` — a managed setting is
deliberately never rendered. Then check the plugin is active; a deactivated
plugin's rows persist but are neither shown nor writable.

### A setting does not save

Look in the error log for `SettingsWriter[<page>]`. A refused name is named
there. The usual causes: the name is not declared, it is declared `managed`, or
it belongs to a different source than the one the page named.

### A whole page refuses to save

Check the messages above the submit button: a declared validation rule failed, and
nothing is written until it passes. Only changed fields are validated, so the
offending field is one you just touched.

### A credential came back blank after a save

A locked credential is not submitted and is kept; only one unlocked with Reset
and saved blank is removed. If a value was lost without that, check two things:
that the setting is declared `secret` (the write path keys off the declaration,
not off the field type), and that a page saving outside `SettingsWriter`
forwards the field only when it arrived rather than defaulting it to `''`.

### A credential shows no Reset button

The field is drawn locked only when the page passes `stored => true` (the
renderer does this from the stored value). An empty credential has nothing to
reset. A field the page itself drew `disabled` or `readonly` shows the dots and
offers no Reset.

### A page throws saying it may not draw its own field

The page called a FormWriter method with a declared setting's name. Ask
`SettingsFieldRenderer` for the group the exception names, and move whatever the
page was saying about the field — its label, type, help text or validation — into
the manifest, where every other page showing that setting will pick it up too.

### A dropdown shows a value labelled "not a template name"

The stored value is not one of the choices. That is deliberate: the wrong value
is shown rather than dropped, because silently selecting the first valid option
would change which template the site uses on the next save. Pick the right one.

### Empty values after a fresh install

Confirm the setting has a `default` in its manifest, and that `update_database`
(core) or plugin sync ran. Seeding never overwrites an existing row.

## Best practices

1. **Prefix plugin settings** with the plugin's directory name. Sync enforces it.
2. **Declare the field spec, not just the default.** A declaration without a
   `label` renders with its raw name — legible to you, not to an admin.
3. **Put the rule on the declaration**, not in the page. That is what makes two
   pages agree.
4. **Mark credentials `secret`.** It is what keeps them out of page source and
   what draws a stored one locked, so a save that never touches it keeps it. A test enforces this by name: a setting
   called `*_secret`, `*_password`, `*_token`, `*api_key*`, `*private_key*`,
   `*signing_key*` or `*service_account*` must either be `secret` or be listed
   in `$public_by_design` in
   `tests/integration/password_field_no_value_test.php` with a reason. The
   allowlist is short on purpose — today it holds only the visible halves of
   credential pairs (Stripe's publishable key, PayPal's client id, Mailjet's
   public key).
5. **Mark machine-written values `managed`.** Otherwise they show up as editable
   fields nobody should touch.
6. **Group related settings** and give the group a heading in `settingsGroups`.
7. **Handle empty defaults in code** — `get_setting()` returns `''` for anything
   unset, so supply a floor: `intval(...) ?: 3600`.

## Tests

- `tests/integration/declared_settings_test.php` — every stored row is declared,
  every declaration is well-formed, a declared rule binds every page, and the
  behaviours the write path must keep.
- `tests/integration/password_field_no_value_test.php` — no password field emits
  a value, and a blank credential submission keeps the stored one.
- `tests/integration/plugin_settings_tab_test.php` — discovery, the shared tab
  list, rendered-is-declared, and write scope.
- `tests/integration/settings_reserved_names_test.php` — the boundary between a
  setting and the form plumbing that shares its POST.
