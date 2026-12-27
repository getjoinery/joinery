# Email System Documentation

## Overview

The email system consists of three focused classes that provide clear separation of concerns:

- **EmailMessage**: Fluent API for composing email messages
- **EmailTemplateRenderer**: Template processing (conditionals, variables)
- **EmailSender**: All sending logic with service selection and fallback

**Inbound email** is handled by the Mailbox plugin — see [Mailbox Plugin](/plugins/mailbox/docs/overview.md) for setup, admin usage, and server configuration. Its guided **Setup** tab verifies MX, SPF, DKIM, and forward-confirmed reverse DNS (PTR) for each inbound domain, using `DnsResolver` (including `DnsResolver::getPtr()` for reverse lookups). Locally-stored mail is read through a Gmail-style **Mailbox Reader** with a **grant-based mailbox model** — each address is its own mailbox, shareable among several users, with read/star state shared per mailbox. The reader is the member page at `/profile/mailbox/mailbox`, where staff and members read and answer the mailboxes they hold grants for; the admin section is configuration only and links each mailbox into it; see [Mailbox Reader](/plugins/mailbox/docs/overview.md#mailbox-reader).

**Inbound transports.** Mail can arrive three ways: a self-hosted **Postfix** MX→pipe, a **webhook** provider (Mailgun), or by **IMAP poll** of an existing mailbox (Gmail, Microsoft 365, Yahoo, iCloud, Fastmail, any IMAP host). The first two are *push*; IMAP is *pull* — a scheduled task polls the mailbox and ingests new mail. Combined with the generic **SMTP** outbound provider, IMAP-in gives a complete **bring-your-own-mailbox** pairing (SMTP out + IMAP in on the same account) for low-volume users with no self-hosted MX. See [Receiving by IMAP poll](/plugins/mailbox/docs/overview.md#receiving-by-imap-poll).

**Outbound doctrine: a mail provider is the assumed path.** All outbound mail — transactional, composed, and forwarded — leaves through a configured provider (Mailgun, SMTP relay/submission, SES, a connected account). Self-hosting inbound (running your own MX) does **not** imply self-hosting outbound: a box that receives its own mail still sends through a provider by default. Direct-to-recipient delivery from the box's own port 25 is an **advanced setup** a user must deliberately pursue — it requires provider-level unblocking of outbound port 25 (most clouds block it by default and lift it only by support ticket), a matching PTR, and owning the IP's sending reputation. Setup flows, health checks, and dashboards treat the provider path as normal and must not present direct self-hosted delivery as a required step or a default fork.

**One lane rides above the provider doctrine: Joinery-to-Joinery mail between established contacts.** When the recipient's domain advertises the Joinery Direct channel and the sender is in that recipient's contacts, the message delivers instance-to-instance over Direct's signed HTTPS exchange — no provider, no SMTP. Everything else about the doctrine is unchanged, because every non-`delivered` outcome (no capability record, not a contact, any failure) falls back to the provider path exactly as above. See **📖 [Joinery Direct](joinery_direct.md)**.

## Architecture

### EmailMessage Class

A clean, fluent API for email composition:

```php
// Create from template
$message = EmailMessage::fromTemplate('activation_content', [
    'act_code' => 'ABC123',
    'resend' => false,
    'recipient' => $user->export_as_array()
]);
$message->from('admin@example.com', 'Admin')
        ->to('user@example.com', 'John Doe')
        ->subject('Activate Your Account');

// Create manually
$message = EmailMessage::create('user@example.com', 'Subject', 'Body content')
                       ->from('admin@example.com');
```

**Key Methods:**
- `fromTemplate($name, $values)` - Create from database template
- `create($to, $subject, $body)` - Create simple message
- `from($email, $name)` - Set sender
- `to($email, $name)` - Add recipient
- `cc($email, $name)` - Add CC recipient
- `bcc($email, $name)` - Add BCC recipient
- `subject($subject)` - Set subject
- `html($content)` - Set HTML body
- `text($content)` - Set plain text body
- `attach($path, $name)` - Add an on-disk attachment by file path
- `attachData($bytes, $name, $contentType)` - Add an in-memory attachment (generated/fetched content, no file needed)
- `attachInlineData($bytes, $cid, $name, $contentType)` - Add an in-memory **inline (embedded)** image, rendered in the HTML body via a `cid:` reference (see [Inline / embedded images](#inline--embedded-images))
- `header($name, $value)` - Add a custom header. The name must be a header token and the value one line (no CR, LF or NUL); a header the message's own fields write (From, Sender, To, Cc, Bcc, Reply-To, Return-Path, Subject, Date, Message-ID, MIME-Version, Content-Type, Content-Transfer-Encoding, Content-Disposition, Content-ID, DKIM-Signature, Received) is refused, since the sender's guards read those fields. Throws `InvalidArgumentException`
- A subject or display name is kept to one line: CR, LF and NUL become spaces; so are an attachment's name and Content-ID, and an attachment type that does not start with type/subtype is `application/octet-stream`
- `messageId($id)` - Pin the outgoing Message-ID (angle-bracketed) instead of letting the transport auto-generate one
- `personal()` - Mark one person's own message (the mailbox compose and a mail program's send do). A message to several people then goes out as one, and everyone sees who is in To and Cc. Without it, Mailgun and SendGrid send each To address its own copy that names only them. A Bcc address is shown to nobody either way. Every other provider sends one message with the whole To line, so mail the site writes to several people goes through `sendBatch()` or one `send()` each

### EmailSender Class

Handles all sending operations with service selection:

```php
// Send a message
$sender = new EmailSender();
$result = $sender->send($message);

// Quick send (an HTML body goes in the blank inner template, inside the outer
// template the default_email_template setting names)
$result = EmailSender::quickSend(
    'user@example.com', 
    'Subject', 
    '<p>HTML content</p>'
);

// Send from template
$result = EmailSender::sendTemplate(
    'welcome_email', 
    'user@example.com',
    ['name' => 'John', 'recipient' => $user->export_as_array()]
);

// Batch send (uses provider's native batch API when available)
$recipients = ['user1@example.com', 'user2@example.com'];
$result = $sender->sendBatch($message, $recipients);
// Returns: ['success' => bool, 'failed_recipients' => string[]]
```

**Service Selection:**
- Primary service: `email_service` setting (mailgun/smtp)
- Fallback service: `email_fallback_service` setting
- Automatic fallback if primary fails
- A failed email is retried from its outbox row, with or without a fallback (see [The outbox](#the-outbox))
- **Neither set means nothing is sent.** No provider is substituted, so `send()` returns false with "no email service is configured" and keeps the message for its retry rather than reporting some provider's authentication error to a deployer who never chose that provider. Read the setting through `EmailSender::activeServiceKey()`, which returns `''` when nobody has chosen one — the honest answer, and the one every caller handles.

**Sending defaults.** A message with no From gets `defaultemail` /
`defaultemailname`. A message with no Reply-To gets `defaultreplyto` (when the
setting is non-empty) — this is what lets a deployment keep its transactional
From on an automated sending subdomain while replies land in a human mailbox
on the bare domain. The default Reply-To applies to ambient sends only: a send
through an injected transport is send-as-a-mailbox and never carries the
site-wide Reply-To. All three are edited on the admin Email Settings page.

**Protected identity domains.** A From address at a domain the Mailbox plugin
marks as a protected sending identity is usable **only** through the session-gated
mailbox compose path (`MailboxSender`, which sends with an injected transport).
For such a domain, `OutboundTransport::forHostedAlias()` resolves an
`SmtpProvider` on the box's own SMTP submission coordinates — protected mail
rides the box's SMTP path, never the ambient platform provider.
`EmailSender::send()` and `sendBatch()` refuse any transactional (no injected
transport) send from such a domain, and `SmtpProvider` DKIM-signs it in-app with a
key unwrapped only inside an open vault unlock window and zeroized after the
send. Transactional and notification mail therefore sends from the platform's
ordinary domain (or an automated sending subdomain), never a protected identity
domain. Core send code consults `MailIdentityGuard`; the mailbox plugin registers
the predicate and signer. See [Mailbox Plugin → Outbound send protection](/plugins/mailbox/docs/overview.md#outbound-send-protection).

**Machine sender doctrine.** Automated mail belongs on its own subdomain
identity — `notifications@mail.<domain>` — so the bare domain stays reserved
for people and can be protected without breaking reminders and receipts. The
mailbox Setup tab's **Automated mail identity** card walks the setup (register
the subdomain at the provider, publish its records, flip `defaultemail`) and
verifies the result; see
[Mailbox Plugin → The automated mail identity](/plugins/mailbox/docs/overview.md#the-automated-mail-identity-machine-sender).

**Eligibility — one check, called everywhere.**
`EmailSender::transactionalSendBlocker(?string $from = null)` answers why an
address cannot carry ambient/transactional mail right now — no address
configured, syntactically invalid, or a protected identity domain — or `null`
when it can. `$from` defaults to `defaultemail`. Its predicates are the same
calls the runtime guard in `send()` makes, so the config-time verdict never
drifts from send-time behavior, and it is pure read (no DNS, no provider API)
so any settings page can call it on render. **Standing rule: every UI that
enables a transactional email feature calls it during configuration and
renders the verdict beside the switch.** Current callers: the admin Email
Settings page (beside `defaultemail`), the Setup tab's machine sender card,
`/profile/calendar_settings`, and the booking type editor.

**Refused sends land in the event log.** When `send()` refuses a
protected-identity ambient send, it writes an `email_send_refused` row to
`evl_event_logs` (`evl_was_success = false`, note carrying From, recipients,
subject, and the reason) before throwing — deduped to once per From address
per UTC day, since the event-log table carries no retention policy. The red
Setup card, not the log, is the live signal; the log row is the durable
record.

**Sandboxed plugins send with these same classes.** Inside a sandboxed
plugin's fence `EmailSender::remote()` answers the fence's carrier, so `send()`, `sendBatch()` and
each template fill are carried to the site and run there by this class, with
every rule above. A message crosses as `EmailMessage::toTransfer()` /
`fromTransfer()` data, where an attachment is always its bytes. On the site
`EmailSender::$remote` is null and nothing changes. See
[Sandboxed Plugins § Mail](sandboxed_plugins.md#mail).

### EmailTemplateRenderer Class

Focused on template processing:

```php
// Direct template processing (rarely needed - use EmailMessage instead)
$template = new EmailTemplateRenderer('activation_content');
$template->fill_template([
    'act_code' => 'ABC123',
    'resend' => false,
    'recipient' => $user->export_as_array()
]);

// Get processed content
$subject = $template->getSubject();
$html = $template->getHtml();
$text = $template->getText();
```

## Development Patterns

### Recommended Approach

```php
// For new code - use EmailMessage + EmailSender
$message = EmailMessage::fromTemplate('welcome_email', [
    'user_name' => $user->get('usr_name'),
    'activation_code' => $code,
    'recipient' => $user->export_as_array()
]);

$message->from('noreply@example.com', 'Example Site')
        ->to($user->get('usr_email'), $user->get('usr_name'));

$sender = new EmailSender();
$success = $sender->send($message);
```

### Quick Send for Simple Cases

```php
// For simple emails
$success = EmailSender::quickSend(
    $user->get('usr_email'),
    'Welcome to our site!',
    '<h1>Welcome!</h1><p>Thanks for joining us.</p>'
);
```

`quickSend()` sends a body holding any `<...>` as HTML. A body that carries
words someone else wrote (a visitor's question, a site's report) goes through
`EmailSender::sendText($to, $subject, $body)`, which sends plain text whatever
the body holds.

### Template-based Sending

```php
// When you just need to send a template
$success = EmailSender::sendTemplate(
    'password_reset',
    $user->get('usr_email'),
    [
        'reset_link' => $reset_url,
        'user_name' => $user->get('usr_name'),
        'recipient' => $user->export_as_array()
    ]
);
```

**A blank recipient is "nothing sent".** An account may have no email (it signs
in with a username), so `sendTemplate()` and `quickSend()` given a blank
recipient return `false` and log one `[EMAIL_NO_ADDRESS]` line instead of
building a message. A malformed, non-blank address still throws. Code that must
reach the person checks `$user->get('usr_email')` first and says so when there is
none (checkout, mailing-list sign-up, the admin "Resend activation" action).

## Template System

### Default Templates

Templates are rows in `emt_email_templates`, edited by site admins on the email
templates page. The core templates every site starts with live in the repository,
in `public_html/email_templates/`:

- `email_templates.json` lists each one: `name`, `type` (1 outer, 2 inner,
  3 footer, as in `emt_type`), `subject` and `file`.
- One `<name>.html` per template holds its body.

`EmailTemplateDefaults` reads the folder. The install builder
(`utils/create_install_sql.php`) writes every listed template into
`joinery-install.sql`, so a new site starts with exactly these. `update_database`
runs `EmailTemplateDefaults::seed()`, which adds a listed template a site has no
row of that name for. It never changes an existing row, since the wording is the
site's own, and a soft-deleted row counts as present, so a template removed on a
site is not brought back. The renderer never sends a soft-deleted template.

The defaults are written for any organisation: they sign with `*site_name*` and
link only through `*web_dir*`. The install builder refuses to finish when its
output names Integral Zen, the site the platform grew out of, so one site's own
content cannot reach every new site.

- **A new core template** goes into the folder and the manifest. The seed adds it
  to every site, existing and new; no migration is needed.
- **Changing the wording of a default** takes the file (for new sites) and a core
  migration for sites that already hold the row. The migration replaces only rows
  still byte-for-byte the old shipped text, compared by a SHA-256 of it, and
  leaves any row an admin has edited (`migrations/email_templates_neutral_defaults.php`
  is the pattern).
- **Plugin templates** ship with the plugin: a plugin migration inserts each one
  when no row of that name exists, so they arrive when the plugin is activated.

**Who may write one.** A template is content: level 6 writes it. The ones that
mail carrying a private link is made of need level 10
(`EmailTemplate::PRIVATE_LINK_TEMPLATES`): the three that carry a one-time code
(`activation_content`, `forgotpw_content`, `email_change_content`), and the
frame, footers and blank template such mail is put in (`default_outer_template`,
`default_footer`, `blank_footer`, `blank_template`, and whichever template
`default_email_template` names). A template can print any value it is handed into
its subject or an image address, so its author can read that value. The rule is
asked by the name a template has and by the name it is given. A new template that
is handed a code or a private link goes on the list.

The welcome email (`new_account_content`) is told only `password_temporary`,
whether the member has a password of their own. The password is never one of its
values, so no template can mail it; a member with a generated password chooses
one through the password reset link.

### Template Processing

Templates support full conditional and variable processing:

**Template Structure** (the subject is the template's `emt_subject`, the body its
`emt_body`):
```
Subject: Welcome to *site_name*, *recipient->usr_first_name*!

{~resend}
<h1>Welcome!</h1>
<p>Thanks for signing up on *site_name*! Please click this link to verify:</p>
{end}

{resend}
<p>Please click the following link to verify your email address:</p>
{end}

<p><a href="*web_dir*/activate?code=*act_code*">Activate Account</a></p>
```

The outer template wraps the body at its `*!**mail_body**!*` marker, and its own
placeholders (such as `<title>*site_name*</title>`) are substituted on either
side of it.

### Variable Syntax

- **Variables**: `*variable_name*`
- **Object access**: `*recipient->usr_first_name*`  
- **Pipe qualifiers**: `*date|Y-m-d*`
- **UTM tracking**: `*email_vars*`

`recipient` is the person's exported row (`User::export_as_array()`). A template
prints their name, address, dates and preferences, and no column that needs more
than reading a person does (`User::for_template()`): passwords, authenticator
secrets, allowed addresses. `usr_authhash`, which every unsubscribe link carries,
is the one exception.

### Conditional Syntax

**Basic conditionals:**
```
{variable_name}
Content if variable is truthy
{end}

{~variable_name}
Content if variable is falsy (NOT)
{end}
```

**Complex conditionals:**
```
{recipient->usr_day_since_register >= 30}
<p>Content for a member of a month or more</p>
{end}

{template_name == "welcome"}
<p>Welcome-specific content</p>
{end}
```

**Braces and brackets that are only text.** Braces that hold no name, comparison, loop
or `end`, and brackets that hold no operation, are printed as they stand, so a pasted
email keeps its CSS rules and `<!--[if mso]>` lines. A word alone in braces is always a
condition: `{name}` with no `{end}` is refused when the template is saved
(`EmailTemplateRenderer::fault_in()`, asked by `EmailTemplate::prepare()`), and the edit
page says why and keeps the text. Write `&#123;` for a brace before a single word. An
outer template has no conditions; all its braces are text.

**Variable operations:**
```
{condition}
[counter=1]
[email_type="notification"]  
Content here
{end}
```

### Iteration Syntax

Loop over an array with `{loop array_path as item_name} ... {end}`:

```
{loop line_items as line}
- *line->product_name* x*line->quantity*
{end}
```

The `array_path` follows the same dot/arrow resolution as variables (e.g.
`order->items` reaches `$values['order']['items']`). Inside the loop body
the loop variable is in scope as a regular value: `*item_name*`,
`*item_name->property*`, and conditionals like `{item_name->is_gift}` all
work.

**Nesting:** loops nest with each other and with conditionals in any order.
Each iteration runs the full `loops -> conditionals -> variables` pipeline
on its body, so an inner loop sees the outer loop's iteration variable,
and a conditional inside a loop sees the loop variable.

```
{loop groups as group}
*group->name*:
{loop group->members as m}
- *m->name* {m->is_admin}(admin){end}
{end}
{end}
```

**Edge cases (lenient):** missing keys, non-array values, and empty arrays
all render the loop body zero times with no error.

**Caveats**

- `_expand_loops` runs *before* conditionals, so a loop cannot reference
  a variable set inside a `[var="..."]` operation block — by the time
  conditionals execute, the loop has already expanded.
- The `{loop ... }` directive must not contain `}` inside it.
- Templates without any `{loop ` marker bypass the loop pre-pass entirely;
  rendering behaviour is unchanged from pre-2026 templates.

### Subject Processing

The template's subject takes the same `*placeholders*` as its body, filled from
the same values; a placeholder with no value renders empty. Two ways to set it,
in priority order:

1. **Direct assignment** (highest priority), including the `$subject` argument
   of `EmailSender::sendTemplate()`:
   ```php
   $message->subject('Custom Subject');
   ```

2. **The template's subject**, for example `Reset your *site_name* password`.
   The blank templates' subject is `*subject*`, which renders the `subject`
   value the caller passes.

## Recipient-Group Providers

An audience is a **recipient-group provider** and a reference. Direct messages (below) name one; campaigns (the email_lists plugin's) name several, as **recipient groups**: each targeting row (`erg_email_recipient_groups`) stores a provider key (`erg_provider`) plus a reference id (`erg_reference_id`), with an add/remove direction. The final recipient list is (union of all *add* groups) minus (union of all *remove* groups), deduplicated at queue time.

Providers are the pluggable half — `includes/RecipientGroupProviderRegistry.php` defines the `RecipientGroupProvider` interface:

| Method | Role |
|--------|------|
| `key()` | Stable string stored in `erg_provider` |
| `label()` | Human label in the targeting UI |
| `options()` | `reference_id => label` choices for the admin picker |
| `resolve(int $reference_id)` | The reference expanded to a user-id list (`[]` if unresolvable) |
| `reference_label(int $reference_id)` | Display label for a saved targeting row |

Core ships two providers (`includes/recipient_group_providers/`): `group` (a Group's members) and `user` (one person — `resolve()` is the id itself, `options()` is empty so the campaign picker does not offer it). event_manager declares `event` and `event_waiting_list`, and the email_lists plugin `mailing_list` (a list's subscribers). A row whose provider is unknown (e.g. its plugin is inactive) resolves to an empty group — the email simply targets no one from that row, never errors.

To add a targeting source from a plugin, implement the interface in a class made with no arguments and declare it in `plugin.json`: `"contracts": { "email_audience": [ { "key": "my_audience", "class": "MyAudienceProvider" } ] }`. The entry's `key` is the value the class's `key()` returns; `group` and `user` are core's. Core's own providers are named in `registerCoreDefaults()`.

Campaign queueing and sending (`Email::queue()`, `CampaignSender`) are the email_lists plugin's; see [Email Lists](../plugins/email_lists/docs/overview.md).

## Direct Messages

A direct message is an admin writing to the people who belong to something, about it: one member ("Send email to user"), a group's members ("Email group"), an event's registrants or its waiting list ("Email registrants", "Email waiting list"). All four open `/admin/admin_users_message`. It is not a campaign: no list, no unsubscribe list, no scheduling.

```php
$message = DirectMessage::queue_to($sender, 'group', $group->key, $subject, $html,
    $settings->get_setting('group_email_inner_template'), array($sender->key));
```

`queue_to()` resolves the audience through its recipient-group provider (`user`, `group`, `event`, `event_waiting_list`, or any a plugin registers), adds the extra people named (the sender's copy; an event's leader), and writes one `dmg_direct_messages` row and one `dmr_direct_message_recipients` row per address, once per account and once per address. Nothing is sent in the request. The `SendQueuedEmails` task calls `DirectMessage::send_pending()`, which claims each waiting recipient, renders the message with the inner template, sends it through `EmailSender`, and records it sent or not sent; a message whose recipients have all been tried is marked sent. A pass that stops part way resumes at the next waiting recipient.

`/admin/admin_direct_message?dmg_direct_message_id=` shows one message: what it said, its audience, and each recipient's outcome.

### Listing the messages sent to an audience

`AdminPage::direct_messages_to($provider, $reference_id, $per_page, $offset)` returns an audience's messages, newest first, and `AdminPage::email_audience_table()` renders them as a box (subject, sender, status, sent of total, time). The group members page and the event admin page ("Emails to Registrants", "Emails to Waiting List") use them. The admin user page lists the messages a member received (`dmr_usr_user_id`) and sent (`dmg_usr_user_id_sender`).

## Service Configuration

### Email Services

**SMTP2GO Configuration:**
```php
// Settings
smtp2go_api_key = "api-abc123..."   // the only setting; the sending domain is the From address's
```

The API key is created in SMTP2GO under **Sending → API Keys**, where each key
carries per-endpoint permissions listed by group (SMTP2GO's own index at
`https://api.smtp2go.com/v3/api/index` is the authority on the grouping). Two
groups matter:

| Group | Endpoints used | Without it |
|---|---|---|
| **Emails** | `/email/send`, `/email/batch` | Nothing sends. |
| **Sender Domains** | `/domain/add`, `/domain/view`, `/domain/verify` | Sending works; the domain and its records are added in the SMTP2GO dashboard by hand. |

`Smtp2GoProvider::validateApiConnection()` asks `/api_keys/permissions`
(answerable by every key, whatever its scope) and names both what a narrow key
cannot do and the group to switch on — the group name, because that is the
label the operator is looking at.

SMTP2GO **refuses to send from a sender domain the account does not hold**, so
registration is part of setup rather than a refinement. It asks for three
CNAMEs and no SPF term: DKIM at its own selector
(`s1234567._domainkey.example.com`), a return path at an `em######` subdomain,
and — only with link tracking on — a tracking host. Because the return path
lives on a subdomain of the sending domain, SPF is evaluated against a record
SMTP2GO maintains behind that CNAME, so `getSpfMechanism()` returns `''` and
the From domain needs no `include:`.

**getjoinery (included email service):**
```php
// Settings — written by the enrol answer, never typed
email_service = "joinery_services"
smtp_host, smtp_port, smtp_username, smtp_password, smtp_sender, smtp_helo, smtp_hostname, smtp_auth
```

A self-hosted site connected to a getjoinery account can send through
getjoinery's own SMTP2GO account, inside a subaccount of its own, with an
SMTP user cut to that slice. `JoineryServicesProvider` is the SMTP provider with the
sending domain answered by the operator: choosing it on the setup wizard's
Email step shows the **Connect your getjoinery account** button on an
unlinked site (`ServicesClient::connectUrl()` → the operator's authorise page →
`/services_connected` trades the one-time code it carries for the key pair and seals it into `services_api_public_key` /
`services_api_secret_key`), and Save on a linked site is the enrol
(`createSendingDomain()` → `services_enroll`). An entitled answer carries the
send values, written through `HostedMailSettingsMap` — the same list a Managed
node's `utils/hosted_mail_settings.php` writes — and the DNS records for
`mail.<host>`, which the wizard's dns stage publishes like any provider's
(`getDkimStatus()`); `getSendingDomainState()` reads `services_mail_state`,
refreshed by every status call, and reports `active` once the operator says
the domain verified. A site enrols one domain, and the provider answers for the
names its signature counts for: those under the same main domain. Any other
domain is `not_registered`, and registering it says which domain the service
sends for. A site that is not entitled is told the operator's
sentence and its page on getjoinery, and nothing is written. The daily
`ServicesStatusPoll` task writes the site's standing into the five
`hosted_plan_*` banner settings under the `services` state.

Moving to your own provider is the same Email step: choose the provider, save
its credentials, send the test, press *It arrived* — and the getjoinery
service is released on that click (`services_release`), its subaccount closed
on the plane, the dead SMTP values cleared here, and the `mail.<host>` records
listed to remove. The new provider is proven before the old one is closed.
While a subscription that paid for the service still renews, the step says so
and links the page where its owner cancels it.

**Mailgun Configuration:**
```php
// Settings
mailgun_api_key = "key-abc123..."
mailgun_domain = "mg.example.com"
mailgun_eu_api_link = "https://api.eu.mailgun.net"  // EU endpoint (optional)
```

**SMTP Configuration:**
```php
// Settings  
smtp_host = "smtp.example.com"
smtp_port = 587
smtp_username = "user@example.com"
smtp_password = "password"
smtp_encryption = "tls"  // or "ssl"
```

**Service Selection:**
```php
// Primary service — empty on a new install, and empty means unconfigured
email_service = "mailgun"  // or "smtp"

// Fallback service
email_fallback_service = "smtp"  // or "mailgun"

// Default template for HTML emails
default_email_template = "default_outer_template"
```

### Included email

A site can send through the included Joinery email: the getjoinery services account (`email_service` = `joinery_services`), or, on a Managed site, an SMTP credential the management node minted on the operator's account. Its monthly allowance is meant for the site's everyday mail (resets, receipts, notifications). `EmailSender::usesIncludedMail()` answers whether the site is on it; a feature that would send in bulk asks before it sends.

Where the allowance runs out, the provider refuses every send until the month rolls over. The plan banner's email row (`HostedPlanNotice`) leads with **Connect your own email provider**, linking `/admin/admin_settings_email`, from 95%; the direct-message page shows the month's use and, from 95%, the same prompt (`HostedPlanNotice::emailUsePrompt()`); a direct message with copies the provider refused says how many went and how many did not, with the prompt.

For plain SMTP the answer comes from `included_mail_identity`, the `host|username` that `HostedMailSettingsMap::apply()` records when it writes the credential. It is compared with the current `smtp_host` and `smtp_username`, so an owner who points the SMTP settings at their own account is not on included email, with nothing to clear.

### Configuring a provider is the first task on a new deployment

Both service settings ship with no default, and that is deliberate. A new site has no credentials of any kind, so any preselected provider would be configured-but-useless: the site would look set up, and a failed send would report that provider's authentication error instead of the truth. Empty is a state the platform can report honestly.

It matters more than a missed newsletter. Password reset is the only route back into an account whose password is lost, and it needs somewhere to send from — a fresh deployment with no provider is one forgotten password away from needing SSH and `sysadmin_tools/reset_admin_password.php`. So the installer names `/admin/admin_settings_email` in its closing summary and in the credentials file it writes, and the forced-password-change screen links to it for permission-10 users.

An installer that holds a sending key does the task itself. `utils/install_mail_provider.php` (CLI-only; inputs in the environment: `JOINERY_MAIL_API_KEY`, optional `JOINERY_MAIL_PROVIDER` — otherwise detected from the key through `EmailSender::providersForApiKey()`, each candidate tried live in turn — `JOINERY_MAIL_FROM`, `JOINERY_ADMIN_EMAIL`) runs the setup wizard's own Email ceremony through the same functions the wizard calls: it writes the provider and From address, validates the key against the provider, provisions the owner's mailbox for the address, registers the From domain at the provider, publishes the domain's mail records through the DNS credential the installer kept (`DnsInstallCredential`, consumed on use), and asks the provider to verify. Only providers a single key configures qualify — those implementing `SingleKeyProvider`, which declares the shape of their keys; SMTP is refused. Registration at the provider happens where it is also a `SendingDomainRegistrar`. A key the provider rejects puts every setting back to its previous value. The wizard then opens on the delivery proof, which stays a human step. The Linode StackScript runs it when the deploy form's SMTP2GO key field is filled in.

A local mail server is generally not the answer: most hosting providers, Linode included, block outbound port 25 at the account level, so a self-hosted MTA cannot deliver at all. Name a provider.

Existing sites are unaffected — they carry a value in `stg_settings`, and a declared default applies only when the row is absent.

### Debug and Testing

What each send did is on the **Outbox** page (`/admin/admin_outbox`, under
Emails): its recipients, the service it left by, its outcome and error. See
[The outbox](#the-outbox).

**Test Mode:**
```php
email_test_mode = "1"              // Redirect every send to the trap address
email_test_recipient = "trap@example.com"
```

Every message — To, Cc and Bcc alike — is delivered only to
`email_test_recipient`, with the original recipients folded into the subject
(`[for a@b, c@d +3 more] …`); the outbox row is the trap's, as sent. The rewrite
happens in `EmailSender::send()` above the Joinery Direct branch, so a
redirect can never leak through the instance-to-instance fast lane, and in
`sendBatch()`, where one trap send stands in for the whole list. With test
mode on and no recipient configured, sends are suppressed, with an error log
line, rather than falling back to the real recipient.

The same trap is applied where a recipient is *decided*, not only where the
message leaves. `EmailSender` writes an outbox row after its own redirect, so
the row is already the trap's. A `QueuedEmail` row written with `save()` (the
provisioning plane posts its welcome email that way over the API) while test
mode is on is written addressed to the trap, with the real recipient in its
subject (`QueuedEmail::save()`). The outbox is drained by the
`SendQueuedEmails` task in its own process under the site's real settings, so
a row that carried its real recipient out of a test-mode process would
otherwise be delivered for real. A row already at the trap is left as it is;
test mode with no trap address writes the row `DELETED`.

The send path runs for real end to end — transport, provider, delivery — so
this is the safety switch for a staging clone of a production site, and it is
what the test harness sets in-memory (`tests/lib/harness.php`, trap
`joineryemailtests@dev.getjoinery.com`) so that operator-addressed alert mail
from a suite lands in an inspectable local mailbox instead of a person's
inbox. Transport rerouting alone is not enough for that: a box running a real
Postfix delivers "local SMTP" to the internet, and alert mail addresses real
operators rather than fixture accounts.

A Managed site built in a test cloud account to rehearse a purchase is born in
test mode: its plane sends the trap with the site's mail credential (the Server
Manager hosted tier doc, *A test site mails only us*).

**Dry Run:**
```php
email_dry_run = "1"           // Build and validate, never transmit
```

`EmailSender::send()` returns success without touching a transport and without
queueing, and `sendBatch()` answers success with no failed recipients. The check sits after validation, so a malformed message still fails
loudly, and above both transport branches, so an injected per-mailbox transport
is suppressed along with the globally selected service. A suppressed send
writes no outbox row and leaves one error log line; `lastSendReport()` names
it (`suppressed`: `dry_run` or `test_trap_empty`).

This is what a test suite sets when the code under test sends mail as a side
effect — registration and password reset both do — so a gate run cannot emit
real mail through whatever provider the environment happens to point at.

## Testing and Debugging

### Email Testing System

Email coverage lives in `tests/email/` as standard harness tests — run from the
unified dashboard at `/tests/` or the CLI (`php tests/run.php <tier>`); see
**📖 [Testing](testing.md)** for tiers and the runner. Each test declares its own
tier so the safe/db parts stay in the pre-deploy gate and only the real-mail and
real-DNS parts are gated to `live`:

- **`email_template_render`** (db) — template → EmailMessage rendering: variable
  substitution in the body, the subject and the outer template, subject override,
  the plain-text alternate, quickSend's HTML wrapping, and fail-loud on a missing
  or soft-deleted template. Uses throwaway templates it creates.
- **`email_templates_seed`** (db) — the default templates: every template the
  code sends by name is in `email_templates/` or a plugin migration, none names
  one organisation, the seed adds without overwriting or reviving, and the
  Integral Zen replacement migration touches only unchanged rows.
- **`email_provider_config`** (safe) — the provider registry and per-provider
  config well-formedness (an unconfigured provider SKIPs, never fails).
- **`email_send_delivery`** (live) — closed-loop delivery: sends through the
  active provider and the SMTP fallback to a throwaway inbound alias, then polls
  `iem_inbound_email_messages` to prove the mail actually arrived.
- **`email_auth_dns`** (live/prod-verify) — SPF, DKIM, and DMARC against the real
  published DNS for the configured `mailgun_domain`.
- **`email_pattern_send`** (live) — Mailgun send patterns through EmailSender.
- **`email_template_iteration`** (safe) — `{loop X as Y}` template iteration.

`DnsAuthChecker`'s parsing logic is unit-tested offline in
`tests/unit/dns_auth_checker_test.php` with a fake resolver.

The email pattern test (`tests/email/email_pattern_test.php`) resolves its
recipient in order: the first non-flag command-line argument, then the
`email_test_recipient` setting, then a `test@example.com` placeholder — so it
never sends to a runner flag such as `--json`.

### Debug Tools

**The Outbox page** (`/admin/admin_outbox`) lists every recorded email,
newest first, filtered by address, status, template, record and date: who it
went to, its subject, the template, the record it was about, its status, the
service it left by and its last error. It never shows a body. The mailbox
reader's **Show logs** timeline is the per-message history of a person's own mail.

**What a send did — `lastSendReport()`:**
```php
$sender = new EmailSender();
$ok = $sender->send($message, false, $transport, EmailSender::EGRESS_USER_COMPOSE);
$report = $sender->lastSendReport();
// [
//   'direct_delivered' => ['bob@other.example'],   // recipients Joinery Direct took first
//   'transport'        => 'mailgun',                // provider key that carried the rest (null if none ran)
//   'receipt'          => ['id' => '…', 'response' => 'Queued. Thank you.'],   // what the carrier said, if it can repeat it
//   'error'            => null,                     // the transport's error text on a refusal
//   'suppressed'       => null,                     // 'dry_run' or 'test_trap_empty' when nothing was sent
// ]
```

Two optional provider interfaces in `EmailServiceProvider.php` feed it:

- `SendReceiptSource::lastSendReceipt()` — the carrier's answer on acceptance.
  `SmtpProvider` returns the server's reply to `DATA` with the queue id
  PHPMailer recognised (Postfix, Exim, Exchange, SES, SendGrid, Mailjet…);
  `MailgunProvider` returns the send response's id.
- `DeliveryEventSource::deliveryEvents($message_id_header, $from_domain)` — what
  became of a message after acceptance: `status` (one of the `DELIVERY_*`
  constants) plus per-recipient events with the receiving server's words.
  `MailgunProvider` implements it over the Events API. A provider that cannot
  answer does not implement it, and callers say so rather than guessing.

**Service Validation:**
```php
// Check service configuration
$validation = EmailSender::validateService('mailgun');
if (!$validation['valid']) {
    foreach ($validation['errors'] as $error) {
        echo "Error: $error\n";
    }
}
```

**Template Testing:**
```php
// Test template without sending
$message = EmailMessage::fromTemplate('test_template', [
    'variable' => 'value',
    'recipient' => $user->export_as_array()
]);

echo "Subject: " . $message->getSubject() . "\n";
echo "HTML Length: " . strlen($message->getHtmlBody()) . "\n";
echo "Ready to send: " . ($message->getSubject() ? 'Yes' : 'No') . "\n";
```

## Advanced Features

### Service Fallback

Automatic failover between email services:

```php
// If Mailgun fails, automatically tries SMTP
$sender = new EmailSender();
$success = $sender->send($message);

// Check what actually happened
if ($success) {
    // Email sent successfully (primary or fallback)
} else {
    // Both services failed - the email waits on the outbox for its retry
}
```

### The outbox

Every email the platform sends on its own behalf has one row in
`equ_queued_emails` (`QueuedEmail`): receipts, notices, reminders, sign-in and
reset emails, alerts to the operator, a plugin's mail. The row says who it went
to (`equ_recipients`: every To, Cc and Bcc; `equ_to`: the first To), its
subject, the template (`equ_template`), the record it was about
(`equ_entity_type`, `equ_entity_id`), its status, when it went
(`equ_sent_time`), the service it left by (`equ_service`: a provider key,
`joinery_direct`, or both as `joinery_direct+<key>`) and its last error.

**Content only while it may be needed.** `send()` writes the row Locked,
without its body, and sends the message from memory; `QueuedEmail::settle()`
writes the outcome. The body and the rest of the message (`equ_message_extras`:
the text part, the caller's own Reply-To, headers, metadata, a pinned
Message-ID, attachments as bytes, and after a partial Joinery Direct delivery
the addresses still owed) are written only when the email must outlive the
process: a failed send waiting for its retry, a queued email, a send-once email
until it is sent. Finishing a row (Sent, Permanent failure, Deleted) clears
them. A sign-in code reaches the database only when its send fails. The stored
message is held to `QueuedEmail::EXTRAS_MAX_BYTES` (1 MiB); one that cannot be
stored (over the cap, an attached file that cannot be read, a NUL) is still sent
and recorded, and its failure is Permanent failure, saying why.

**Statuses:** Ready to send 2, Locked 3, Sent 4, Deleted 5, Error sending 6,
Permanent failure 8. `equ_given_up_time` is set whenever a row goes to Permanent
failure, kept when a send-once key is revived, and cleared only by Sent: the
Server Manager's failed-email alarm reads it, so a notice that keeps failing
stays an open incident across its feature's next passes.

**Retries.** A failed first try goes to Error sending when the caller allows a
retry (`$queue_on_failure`, the default), with or without a fallback provider.
The `SendQueuedEmails` task, each run: `QueuedEmail::expire_stale()` settles
rows Locked over 15 minutes (with content: back to Error sending, counting a
try; without: Permanent failure, since whether it went is unknown);
`give_up($max_retries)` ends rows that have used their tries (3); then it
retries Error rows and sends Ready ones. `QueuedEmail::send()` claims a row
(`claim()`: Ready or Error sending to Locked in one UPDATE), rebuilds the whole
message from it (`to_message()`, marked with the row's id by
`EmailMessage::fromRow()`) and hands it to `EmailSender::send()`, which runs
every guard again and writes the outcome to that row. A retry's failure counts
one try; one Joinery Direct partly delivered writes the still-owed addresses to
the row. Retries are at least once: a send whose process dies after the
provider took it, or a batch whose provider throws part-way (every recipient's
row is retried), can bring some people a second copy. A retry redirected to the test trap (written with test mode off, sent
with it on) rewrites its row's recipients and subject to the trap's
(`QueuedEmail::readdress()`), so the row never says a real person was emailed.

**Queueing.** `$sender->queue($message)` writes a Ready row with its content
and sends nothing; the task sends it. It throws for a message that cannot be
stored, and refuses in a process that has opened sealed content.

**What is not recorded.** A send through an injected transport (a person's own
mailbox) writes no row and is never queued; its failure reaches the caller
through `lastSendReport()`. A message marked `EmailMessage::unrecorded($why)`
writes no row: mail carrying another person's content (the delivery-failure
notice, an AI recipe's result) or with its own per-recipient record (campaigns,
an admin's direct messages), and the deliverability probe. An unrecorded
message that fails is kept for its retry as one row with service
`unrecorded`, deleted once it is finished. `tests/email/outbox_rules_test.php`
lists every file that makes an `EmailSender`, recorded or not.

**Member mail.** `equ_is_member_mail` says whose mail a row is: true for a
send asserting `EmailSender::EGRESS_USER_COMPOSE` or
`EGRESS_ACKNOWLEDGED_FORWARD` (a member writing from a hosted mailbox address,
sent by the site's provider), false for every other row, including a queued
email, a send-once email, a batch, an unrecorded email's retry row and a row
posted over the API. NULL only on rows written before the column. A reader of
the outbox that must never show a member's own mail leaves out the true rows.
`plugins/mailbox/tests/member_mail_send_paths_test.php` fails on a mailbox or
mail_apps send that says neither.

**About a record.** `$message->about($record)` names the record an email
concerns; the Outbox page and the failed-email alarm read it.

**Send once.** `$message->about($record)->once($key)` (one To, no Cc or Bcc)
sends at most once per key on that record, or the short form:

```php
// True when this call took the key: the email went, or waits for its retry.
// False when the key was already taken; the template is not even rendered.
EmailSender::sendTemplateOnce($provision, 'setup:failed', 'hosting_setup_failed', $to, $vars);

EmailSender::onceKeys($provision, 'setup:');       // the record's live keys
EmailSender::onceKeys($provision, 'setup:', true); // ...and the keys that failed for good
EmailSender::forgetOnce($provision, 'setup:failed'); // let that key send again
```

The row is the permission to send: it is claimed by `INSERT ... ON CONFLICT`
on the unique (`equ_entity_type`, `equ_entity_id`, `equ_once_key`), so of two
processes one sends. A key whose row failed for good (Permanent failure) or was
withdrawn by dry run or an empty trap is revived as the same row by the next
claim, so a feature's next pass tries again. `forgetOnce()` withdraws a row
still to send or at Permanent failure (to Deleted, content and given-up time
cleared), so a state that has passed is neither sent nor held as a failure. A
claim that fails on a database error throws, and so does a blank address (false
means "already told"). A send-once message cannot be batch-sent. Send-once refuses inside a transaction (a rollback would lose the
row after the email went) and, in a process that has opened sealed content,
any send not asserted content-free. Dry run and an empty test trap return true
and write nothing. A send-once email is at least once: a process that dies
after the provider took it is retried.

**Transactions and page views.** Inside a caller's transaction each outbox
write runs behind a SAVEPOINT, so a failed write never breaks the caller; the
row is invisible to the task until the caller commits. Every outbox write is
the server's own (`SystemBase::server_initiated_write()`). In a process that
has opened sealed content, a send asserting `EGRESS_CONTENT_FREE` writes its row
and outcome inside the `email_outbox` content-free site, never its content (a
failure is Permanent failure); any other hot send writes no row.

**Retention.** Finished rows older than `email_outbox_retention_days` (180)
are deleted by the retention sweep (`QueuedEmail::purge_finished()`), except a
send-once row whose record still exists, soft-deleted included, or whose
record's model does not resolve here. Ready, Locked and Error rows are never
swept by age.

**Tests.** `EmailSender::$capture`, a callable, stands in for every transport:
it is handed `($template, $to, $vars, $message)` (`$to` as the caller addressed
it, before the test trap) and its return is the result. The row is still
written. The harness removes the outbox rows its process wrote
(`QueuedEmail::note_written()`), each from the database it was written to.

### How each domain's mail left (send outcome counters)

Every message that leaves through `EmailSender` is counted per From-domain in `mso_mail_send_outcomes` (`MailSendOutcome`, `data/mail_send_outcomes_class.php`). It answers "is this domain's mail actually signed", which an error count cannot: a send path that never reaches the signer logs nothing.

One row per distinct path, outcome, DKIM selector, `d=` tag, reason, provider and test-mode flag, with a count and the first and last time (UTC). The counter is a single `INSERT ... ON CONFLICT` upsert, so web workers and cron counting at once lose nothing.

| Path | Where the message left |
|---|---|
| `smtp` | `SmtpProvider` (and providers built on it): SMTP submission to the configured host |
| `relay_compose` | `RawRelayComposeTransport`: the app-built raw message through an API relay |
| `api` | any HTTP-API provider (Mailgun, SES, Postmark, ...) given the message |
| `connected` | `ConnectedMailboxProvider`: sent as an external account through its own server |
| `joinery_direct` | Joinery Direct, instance to instance |

| Outcome | Meaning |
|---|---|
| `signed` | a DKIM signature was added here; `selector` and `d` say which |
| `unsigned` | the site meant to sign here and could not; `reason` is `key_missing`, `key_unreadable` or `key_empty` |
| `handed_on` | no signature was added here; `provider` names what took it (`smtp:localhost` is the box's own Postfix and rspamd), which may sign it. Not a pass |

The two places a signing decision is made, `SmtpProvider::send()` and `RawRelayComposeTransport::send()`, leave a note (`MailSendOutcome::noteSigned()` / `notePath()`); a signer that meant to sign and could not says why first (`noteUnsignedReason()`, called by the mailbox plugin's `MailboxDkimSigner`). `EmailSender` counts the note after a successful send, or, with no note, counts the message handed on to the service it used. A refused send is not counted, a dry run is not counted, and a test-mode send is counted on its own row with `test_mode` set. Names reserved for examples and tests (`example.com`, `.example`, `.test`, `.invalid`, `.localhost`) are never counted. Counting never costs a send: a failure is logged and the send stands.

No row holds an address, a subject or a body. `MailSendOutcome::summaryForDomain($domain)` returns a domain's rows, newest first, at most 20: `path`, `outcome`, `selector`, `d`, `reason`, `provider`, `test_mode`, `count`, `first_time`, `last_time` (ISO 8601 UTC).

### Addresses the email service refuses

When a mailbox no longer exists, or a person reports a message as spam, the email service puts the address on a list of its own and drops everything sent there later, without a word to the sender. Once a day the **Refused Address Check** task (`RefusedAddresses::check()`) asks the site's email service for that list and keeps the addresses some account has, as `RefusedAddress` rows (`rfa_refused_addresses`): the address, the service, the reason (`bounced`, `complained`, `unsubscribed`, `blocked`), since when, and the service's words. `RefusedAddress::of($address)` is the newest refusal of an address, or null; `RefusedAddress::among($user_ids)` picks the accounts whose address is refused.

- **The key is the address, not the account.** Someone who changes theirs can be reached again with nothing to update.
- **It is a copy of the service's list, not a second opinion.** An address no longer on a whole list is cleared. An answer that fails or breaks off changes nothing. Rows of a service the site no longer uses stay, so the first campaign on the next one skips them too.
- **The date is when it began.** A service that drops a later message for an old bounce reports that as well; the row keeps the first date and words. A report of spam outranks a bounce of the same address.
- **Campaigns skip a refused address**, and their page says why. Account mail (a password reset, a receipt) is still handed to the service: its answer is the current one, and the copy can be a day old.
- **The admin's user page** says since when nothing is delivered and why, with a **Try again** button (`RefusedAddresses::try_again()`): it takes the address off the service's list and deletes the row. When the service will not, the page says where the address still stands.
- **The person's dashboard** says so too (`RefusedAddresses::own_notice()`), with a link to change their address. They may press Try again themselves for a bounce that is over seven days old, never for a report of spam, so a dead address is tried at most once a week.
- **The email settings page** says how many addresses are refused and when that was read, or what stands in the way. Sending never depends on it.

| Service | Reads | What the key needs |
|---|---|---|
| SMTP2GO | its suppressions | the Suppressions permission |
| Mailgun | its events since the last read: bounces, and reports of spam | any key; to try an address again, one that may change the domain's suppressions |
| Postmark | the message stream's suppressions | the server token; a report of spam cannot be removed |
| SendGrid | its bounces and spam reports | access to Suppressions |
| Brevo | its blocked contacts | the API key |
| Amazon SES | the account's suppression list in the configured region | `ses:ListSuppressedDestinations`, and `ses:DeleteSuppressedDestination` to try one again |
| Resend | its suppressions | a Full access key |

Mailjet, plain SMTP, a connected account and the included email have no list the site can read.

### Custom Headers and Attachments

```php
$message = EmailMessage::create('user@example.com', 'Subject', 'Body')
    ->header('X-Custom-Header', 'value')
    ->attachment('/path/to/file.pdf', 'document.pdf')
    ->replyTo('support@example.com');
```

### Inline / embedded images

An HTML email shows an image two ways: link to it over the web, or **embed the bytes
inside the message** and reference them from the body with `cid:<id>` (a Content-ID).
Embedding is what makes a logo, chart, or a forwarded inline picture appear in the
recipient's client with no network fetch and no login — the right choice for outgoing
mail, whose recipient is external and unauthenticated (a hosted `/uploads/*` URL would
give them a broken image or an auth wall).

Add one with `attachInlineData()`; the body references it by the same bare id:

```php
$message = (new EmailMessage())
    ->to('user@example.com')
    ->subject('Welcome')
    ->html('<p>Hello!</p><img src="cid:logo">')
    ->attachInlineData($logoBytes, 'logo', 'logo.png', 'image/png');
```

The Content-ID is a **bare token** — pass `logo`, not `<logo>`; the body writes
`cid:logo`. A regular `attach()` / `attachData()` entry (no `cid`) is unchanged and goes
out as a normal downloadable attachment.

**Per-transport support.** Each transport maps inline to its native mechanism. The SMTP
path (PHPMailer's embedded-image support) covers the SMTP, connected-account, and SES
transports from one place.

| Transport | Inline support |
|---|---|
| SMTP / ConnectedMailbox / SES | Yes (PHPMailer embedded image) |
| SendGrid | Yes (`inline` disposition + Content-ID) |
| Postmark | Yes (`cid:`-prefixed ContentID) |
| Mailjet | Yes (`InlinedAttachments` + ContentID) |
| Mailgun | Yes (`inline` part, filename = the cid) |
| SMTP2GO | Yes (`inlines` part, filename = the cid) |
| Resend | **Degrades** — no Content-ID field in the API |
| Brevo | **Degrades** — no Content-ID field in the API |

**Degrade rule.** A transport whose API cannot carry a Content-ID (Resend, Brevo) sends
the inline part as a **regular attachment** and logs a distinct marker
(`[<Provider>Provider] Inline attachment degraded ...`). The message still sends; the
image appears as a downloadable attachment rather than embedded. This is an honest
provider limitation, declared up front — no consumer should assume universal embedding.

### Template Variable Integration

Full access to template variables:

```php
// All template variables work
$message = EmailMessage::fromTemplate('template', [
    'recipient' => $user->export_as_array(),  // User data
    'act_code' => $activation_code,           // Custom variables
    'utm_source' => 'newsletter'              // Tracking
]);

// Template can use:
// *recipient->usr_first_name*
// *act_code*
// *web_dir*
// *email_vars* (includes UTM tracking)
```

### Batch Operations

```php
$message = EmailMessage::fromTemplate('newsletter', [
    'content' => $newsletter_content
]);

$recipients = [];
$users = new MultiUser(['usr_active' => 1]);
$users->load();
foreach ($users as $user) {
    $recipients[] = $user->get('usr_email');
}

$sender = new EmailSender();
$result = $sender->sendBatch($message, $recipients);
// $result['success'] — true if all recipients succeeded
// $result['failed_recipients'] — array of email addresses that failed
// Failed recipients are retried via the fallback provider; each recipient has its
// own outbox row, and one still failed waits on it for its retry.
```

## Error Handling

### Exception Types

- **EmailTemplateError**: Template parsing/processing errors
- **Exception**: General email sending errors (service failures, validation)

### Error Handling Patterns

```php
try {
    $message = EmailMessage::fromTemplate('template_name', $values);
    $sender = new EmailSender();
    $success = $sender->send($message);
    
    if (!$success) {
        // The email waits on the outbox for its retry
        error_log("Email not sent yet; it will be retried");
    }
} catch (EmailTemplateError $e) {
    // Template issue
    error_log("Template error: " . $e->getMessage());
} catch (Exception $e) {
    // Other issues
    error_log("Email error: " . $e->getMessage());
}
```

## Important Notes

### Variable Requirements

**Always include recipient data** when using templates:
```php
// CORRECT - includes recipient data
$success = EmailSender::sendTemplate('welcome', 
    $user->get('usr_email'),
    [
        'activation_code' => $code,
        'recipient' => $user->export_as_array()  // Required for templates
    ]
);

// MISSING - may cause template variable errors
$success = EmailSender::sendTemplate('welcome', 
    $user->get('usr_email'),
    ['activation_code' => $code]  // Missing recipient data
);
```

### Default Variables

The system automatically provides:
- `template_name` - Derived from template filename
- `web_dir` - Site base URL
- `site_name` - The `site_name` setting, or the site's address (such as `example.org`) while that setting is blank
- `email_vars` - UTM tracking parameters
- UTM defaults - `utm_source=email`, `utm_medium=email`, etc.

**Don't pass these manually** - they're provided automatically.

### Receipt Templates

The receipt system (specs/receipts_refactor.md) uses two database-stored templates:

| Template name | Purpose | Recipient |
|---|---|---|
| `purchase_receipt_default` | Default order receipt + per-registrant activation. One template, two render modes via `{is_billing}`. | Billing user always; per-registrant for event/bundle gift recipients. |
| `purchase_receipt_product_default` | Per-product opt-in email. Sent at most once per (product, order). Falls back here when a product has `pro_after_purchase_message` or `pro_emt_email_template_id` set. | Billing user. |

A product can override `purchase_receipt_product_default` with any other template by setting `pro_emt_email_template_id`. If the override points at a missing or soft-deleted template the helper `_resolve_receipt_template()` falls back to the default — never crashes.

**Variables passed to `purchase_receipt_default`:**

| Variable | Notes |
|---|---|
| `recipient` | Recipient's user data (billing user or registrant) |
| `is_billing` | True when sending to billing user; drives the price column and totals block |
| `order` | Order data |
| `order_total` | Used only when `is_billing` |
| `currency_symbol` | |
| `line_items` | Array — one entry per relevant line. Iterated via `{loop line_items as line}` |
| `coupon_codes_used` | Only when `is_billing` and at least one coupon applied |

Each `line_items` entry: `product_name`, `quantity`, `outcome` (`event`/`bundle`/`subscription`/`digital`/`plain`), `is_gift_to` (set on gift lines for billing user), plus outcome-specific fields (`event_name`, `event_list`, `digital_link`, `act_code`, `event_registrant_id`, `subscription_active`). Gift lines for the billing user deliberately omit `act_code` and `event_registrant_id` so the activation token doesn't leak to the buyer.

**Variables passed to `purchase_receipt_product_default`:** `recipient` (billing user), `product_name`, `after_purchase_message` (HTML, may be empty), `order_item`, `order`. There is no `is_gift` variable — per-product custom email always targets the billing user, so admins author one voice.

### Service Selection

- Default from/sender addresses are used automatically
- Only set custom `from()` when different from defaults
- Service fallback happens automatically on failures
- Failed emails are queued for later retry

## Summary

The email system provides:

- **✅ Modern fluent API** - clean, readable code patterns  
- **✅ Separation of concerns** - template processing vs sending logic
- **✅ Service reliability** - automatic fallback and retry
- **✅ Better testing** - comprehensive test suite and debug tools
- **✅ Maintained performance** - same template processing engine
- **✅ Template compatibility** - all existing templates work unchanged

Use EmailMessage + EmailSender for all email development. Direct EmailTemplateRenderer usage is only for specialized template processing needs.

## Two Send Modes & SmtpConfig

Outbound mail flows in exactly **two modes over one set of plumbing**:

- **Structured send** — `EmailSender::send(EmailMessage, $queue, ?$transport)` builds a MIME
  body from `from`/`to`/`subject`/`html|text` and lets the provider stamp our identity. This is
  the path for all transactional and composed mail.
- **Raw relay** — `provider->relayRawMessage($raw_mime, $envelope_sender, $destinations)` ships
  pre-formed bytes with an explicit `MAIL FROM`, preserving SPF/DKIM/SRS alignment. This is the path
  for inbound forwarding and for the hidden-origin compose path on a relay-fronted deployment (the
  latter over an `ApiSubmissionRelay` provider). See [Raw-MIME relay](#raw-mime-relay-optional-capability).

Both modes share one SMTP construction model: `SmtpConfig` + a single `SmtpMailer`.

### SmtpConfig

`SmtpConfig` (`includes/SmtpConfig.php`) is a value object describing how to open an SMTP
transport — `{host, port, encryption, authMode, credential}` — with two auth modes: `password`
(username/password) and `xoauth2` (an OAuth access token via PHPMailer's XOAUTH2 token-provider
interface). `encryption` is `'ssl'` (implicit TLS / SMTPS), `'tls'` (STARTTLS), `'none'`, or
`null` (auto-detect from port). Three factories cover the three credential sources:

| Factory | Source | Used by |
|---|---|---|
| `SmtpConfig::fromSettings()` | Global `smtp_*` settings | The system SMTP provider (`new SmtpProvider()`), default for `new SmtpMailer()` |
| `SmtpConfig::fromConnectedAccount($account)` | A connected `InboundImapAccount` — PRESETS SMTP coordinates + the stored OAuth token (`xoauth2`) or app password (`password`) | The connected-account provider and per-mailbox transport |
| `SmtpConfig::fromForwardingSettings()` | `mailbox_forwarding_smtp_*`, falling back to base `smtp_*` | Inbound forwarding's SMTP fallback |

`SmtpMailer` takes an optional `SmtpConfig` (default `fromSettings()`), so `new SmtpMailer()`
reads global `smtp_*` with password auth unchanged. The single `EmailMessage`→PHPMailer mapping
lives in `SmtpMailer::applyMessage(EmailMessage)`, so every structured SMTP send is "configure a
mailer from an `SmtpConfig`, `applyMessage`, send." `SmtpProvider` takes the same optional
`SmtpConfig`, so the one provider class is the SMTP transport whether configured globally, per
account, or for forwarding.

### XOAUTH2 (OAuth SMTP)

OAuth accounts (Gmail, Microsoft 365) send via **SMTP with XOAUTH2** — no provider REST API and no
second send path. `XOAuth2TokenProvider` (`includes/XOAuth2TokenProvider.php`) implements
PHPMailer's `OAuthTokenProvider`, sourcing a live access token from OAuth2 Core
(`OAuth2Client::ensureFresh()`) and persisting a refreshed token back onto the account — the same
shared grant inbound IMAP polling uses. A refresh failure flags `iia_needs_reauth`, so one
**Reconnect** fixes both inbound and outbound — and the feed's health announcement
(`mailbox.imap_feed_broken`, raised once by the poller) says that sending is affected too, so one
broken token is one notification covering both directions.

- **Google** — the `https://mail.google.com/` IMAP scope already authorizes SMTP send; no re-consent.
- **Microsoft** — needs `https://outlook.office365.com/SMTP.Send` alongside the IMAP scope; the
  connect flow requests both, so connecting (or reconnecting) an account grants both directions.
  M365 tenants may disable SMTP AUTH org-wide — a refused sign-in surfaces an actionable
  warning to use Mailgun/SES or have the tenant admin enable SMTP AUTH.
- **Password providers** (Yahoo/iCloud/Fastmail) — the same app password sends; only host/port differ.

### Connected account as the system provider

Selecting **Connected Email Account** as the active `email_service` sends all site mail through a
connected account (chosen via the `connected_account_id` setting). `ConnectedMailboxProvider` is
pure UX over the SMTP path: it forces `From` to the account address (consumer/provider SMTP
rewrites it anyway — the accepted single-identity trade-off) and delegates to a `SmtpProvider`
configured with `SmtpConfig::fromConnectedAccount()`. It proactively refuses to send for an
account that lacks send authorization (e.g. a Microsoft account connected before SMTP.Send was
granted), reporting "Reconnect to allow sending." A sign-in the server refuses flags the account
for Reconnect; a refusal of one message (spam, policy, "may not send as") does not. A message that
could not be sent keeps the `From` it came with, so a fallback service sends it as the site.

### Injected transport (one pipeline, no bypass)

`EmailSender::send()` accepts an optional third argument, `?EmailServiceProvider $transport`:

- `$transport === null` (default) — select the provider by the `email_service` setting, with the
  `email_fallback_service` fallback (unchanged).
- `$transport` provided — send through it directly. **Fallback is skipped** (you cannot fall back a
  "send as this mailbox" to a different identity), and the send is never recorded on the outbox or
  queued: its failure reaches the caller through `lastSendReport()`. Validation is kept.

This is how "send **as** a specific mailbox" stays on the one pipeline. `resolveOutboundTransport($mailbox)`
(`includes/OutboundTransport.php`) returns a configured transport for a mailbox — an `SmtpProvider`
built from `SmtpConfig::fromConnectedAccount()` for an IMAP-source mailbox, or the platform's active
provider for a hosted alias (`alias@our-domain`, which a connected account cannot send as) — plus the
`From` identity and a `filesSent` flag (whether the provider's SMTP auto-files the Sent copy, a PRESETS
capability; when false, two-way sync APPENDs the copy). The caller sends via
`$sender->send($msg, true, $result->transport)`.

### Limits & migration

Per-provider send limits are the signal to move to an ESP. On a rate-limit/quota response the
connected-account path records a visible status ("<provider> is rate-limiting send — consider a
dedicated provider") and the message waits on the outbox for its retry. Migrating is one setting:
connect Mailgun/SES and change the active provider — no message-path changes. Bulk volume stays an
ESP job; sending a list through a connected account is allowed but warned against.

### Forwarding through a connected account

A connected account is **not** a transparent `RawMessageRelay` — its SMTP rewrites the envelope
sender and `From`. Inbound forwarding through one is allowed (the message goes out as the connected
address, with the original sender preserved in `Reply-To` / `X-Original-From`), but a relay-class
provider (SMTP host / Mailgun / SES) is preferred automatically when configured, since only it
keeps SPF/DKIM/SRS aligned to the original sender. Inbound forwarding's SMTP fallback routes through
`SmtpProvider::relayRawMessage()` configured with `SmtpConfig::fromForwardingSettings()`, so the raw
SMTP transaction lives in one place shared with all other SMTP relaying.

> **One account, both directions.** A single connected `InboundImapAccount` serves inbound (the
> IMAP feed) and outbound (the same `SmtpMailer`), with a shared OAuth grant and a shared
> `iia_needs_reauth` health flag. See [Mailbox Plugin](../plugins/mailbox/docs/overview.md#receiving-by-imap-poll).

## Email Authentication Checks (DnsAuthChecker)

`includes/DnsAuthChecker.php` is the one place to check whether a domain
**publishes** SPF, DKIM, and DMARC records. Use it — do not hand-roll
`dns_get_record()` TXT parsing. `adm/admin_settings_email.php` and the
`utils/email_setup_check.php` deep-dive tool both build on it, and the
`mailbox` plugin's domain status badges do too.

> **Record presence ≠ message verification.** `DnsAuthChecker` is a DNS
> *record* check — it inspects domains **we control** for a sane outbound/setup
> config. It is **not** verification of an inbound message's connecting IP
> against a record, and must never be repurposed for inbound verdicts. The app
> does **not** compute inbound SPF/DKIM/DMARC at all. Per-inbound-message
> verdicts come from the message's `Authentication-Results` header, stamped by
> the verifying MTA (rspamd, as Postfix's milter) and read by the mailbox
> plugin's `AuthenticationResults`/`InboundEmailRouter` — never from
> `DnsAuthChecker`. See `plugins/mailbox/docs/overview.md` →
> *Inbound authentication*.

```php
require_once(PathHelper::getIncludePath('includes/DnsAuthChecker.php'));

$spf = DnsAuthChecker::checkSPF('example.com');   // ['status'=>'pass|warn|fail', 'detail'=>…, 'record'=>…]
$all = DnsAuthChecker::quickCheck('example.com'); // ['spf'=>…, 'dkim'=>…, 'dmarc'=>…]
```

### One site's mail, explained: `assess()`

`DnsAuthChecker::assess($domain, $service_key)` answers the question a site
owner actually has — will other mail servers trust mail from this domain — for
the service that sends it:

- **The service's own DKIM key names first.** Providers name their keys
  themselves (SMTP2GO's `s<id>`, Mailgun's per-domain selector); no wordlist
  finds them. `serviceKeyNames()` reads them from the provider's
  `getDkimStatus()`, and `COMMON_KEY_NAMES` is tried after.
- **The domain the mail is signed as**, from the provider's optional
  `dkimSigningDomain($from_domain)`. The key is looked up under that domain.
- **Whether the signature counts for the From address** (DMARC alignment):
  `signaturesMatch()` compares the signing domain with the From domain under
  the DMARC record's `adkim` mode — strict means the same domain, relaxed the
  same organisational domain (`organisationalDomain()`, an approximation: no
  public suffix list is shipped). A signature as `mail.example.com` on mail
  From `example.com` under `adkim=s` and an enforcing policy is mail other
  servers treat as forged.
- **`explain()`** turns the results into a verdict and four rows in plain
  words — Signature, Matches your address, Approved senders, Forgery policy —
  each keeping its protocol name and raw record as small print.
  `explanationHtml()` draws it. With no service to ask, a key not found under
  the common names reads "Could not tell", never "not signed".

Two layers read the same facts. **Settings › Email** shows the plain
explanation alone, for the owner setting email up. **Technical details**
(`utils/email_setup_check.php`) opens with the same explanation, then the
records, mechanisms, every key found and the alignment terms, for whoever is
troubleshooting; it asks the site's sending service only about the site's own
From domain. The mailbox reader and the admin message view report on mail
*received*, from `InboundEmailMessage::authReadout()`, in the same spirit:
a plain headline, the raw verdicts beside it.

> **The record's feedback loop.** A published DMARC (or TLS-RPT) policy makes
> every large provider mail back reports about this deployment's sending — who
> sent as the domain, what aligned, where TLS failed. Every deployment that
> sends is the subject of that stream somewhere. When the domain's `rua`
> points at a domain the mailbox plugin hosts, those reports are detected at
> ingest and land as the per-domain sender inventory in the mailbox admin's
> reports view (`dvs_deliverability_report_sources`) — see
> [Mailbox Plugin › Deliverability reports](../plugins/mailbox/docs/overview.md#deliverability-reports).

Its lookups go through `DnsResolver` (the platform's single raw-DNS
chokepoint — see [Validation › DNS Lookups](/docs/validation.md#dns-lookups-dnsresolver)),
so a resolver failure is handled cleanly and the checks are unit-testable via
`DnsResolver::setBackend()`. `DnsAuthChecker`'s own public static API is
unchanged by that — callers and the `EmailAuthChecker` subclass are unaffected.

## Email Service Provider Interface

The email system uses a provider abstraction so that new email services can be added without modifying core code.

### Architecture

- **`EmailServiceProvider`** — interface in `includes/EmailServiceProvider.php` that all outbound providers implement
- **`InboundEmailProvider`** — sibling interface in `includes/InboundEmailProvider.php` for inbound transports (Postfix, Mailgun webhook, etc.). A single provider class may implement both interfaces; the Mailbox plugin discovers inbound providers via `InboundProviderRegistry`. See [Mailbox Plugin](../plugins/mailbox/docs/overview.md#inbound-providers) for the inbound side.
- **`RawMessageRelay`** — optional capability interface, declared alongside `EmailServiceProvider` in `includes/EmailServiceProvider.php`. A provider opts in to relay raw MIME with a chosen envelope sender; used by inbound-email forwarding. See [Raw-MIME relay](#raw-mime-relay-optional-capability) below.
- **`dkimSigningDomain(string $from_domain): ?string`** — optional static method, checked with `is_callable`: the domain the provider signs a send from that From domain as, or null when it cannot say. Mailgun answers with the domain the send goes through (the From domain when the account has it active, else `mailgun_domain`); SMTP2GO with the From domain when it is an active sender domain there. `DnsAuthChecker::assess()` reads it for the "Matches your address" check.
- **Provider classes** — live in `includes/email_providers/` (e.g., `MailgunProvider.php`, `SmtpProvider.php`, `SendGridProvider.php`)
- **Auto-discovery** — `EmailSender` scans `includes/email_providers/` for classes implementing `EmailServiceProvider`; `InboundProviderRegistry` walks the same directory for classes implementing `InboundEmailProvider`. No manual registration needed in either case.

### Built-in Providers

| Key | Label | Batch | Live API check | Notes |
|---|---|---|---|---|
| `mailgun` | Mailgun | Native (recipient-variables, 500/chunk) | Yes (domain show) | EU region supported via `mailgun_eu_api_link` |
| `smtp` | SMTP | Per-recipient loop via PHPMailer | Yes (connect + auth) | Generic SMTP, works with any provider that supports it. Counts as set up with a host and, while `smtp_auth` is on, a username and a password |
| `sendgrid` | SendGrid | Native (personalizations, 1000/chunk) | Yes (`/v3/user/account`) | Global or EU region via `sendgrid_region`; supports sandbox mode and per-message click-tracking toggle |
| `ses` | Amazon SES | Per-recipient SESv2 send loop (no native non-templated batch) | Yes (`GET /v2/email/account`) | Access key and secret both required; `ses_region` is an AWS region name (China `cn-*` and isolated `*-iso*` regions are refused, GovCloud works); optional Configuration Set for engagement tracking |
| `postmark` | Postmark | Native (`/email/batch`, 500/chunk, per-recipient failure status) | Yes (`GET /server`) | Server token (not Account token); message stream selection (transactional vs broadcast); per-message open and link tracking |
| `brevo` | Brevo | Native (`messageVersions`, 1000/chunk) | Yes (`/v3/account`) | Single global endpoint; supports sandbox mode via `X-Sib-Sandbox` header |
| `resend` | Resend | Native (`/emails/batch`, 100/chunk); a message with attachments goes one `/emails` call per recipient, since the batch endpoint takes none | Yes (`GET /api-keys`) | Simplest config — single bearer token. Restricted/sending-only keys validate as "API Key Valid (Restricted)", decided by Resend's error name |
| `mailjet` | Mailjet | Native v3.1 Send API (50 messages/chunk, per-message status) | Yes (`/v3/REST/myprofile`) | Two-part credential (key + secret); supports sandbox mode |
| `connected_account` | Connected Email Account | Per-recipient loop | — | Sends all site mail through a connected IMAP account's SMTP (Gmail/M365 XOAUTH2, Yahoo/iCloud/Fastmail app password). Forces `From` to that address. See [Two send modes](#two-send-modes--smtpconfig) |

### How providers reach their services

Every HTTP-API provider sends its requests through `ProviderHttp` (`includes/ProviderHttp.php`), a thin layer over Guzzle. It sets a 30 s timeout (10 s to connect), never follows a redirect, keeps request headers, credentials and query strings out of every log and exception message, and returns an HTTP error status to the provider rather than throwing. It retries only where the service cannot have taken the message (a 429, or a failure to resolve, connect or complete TLS), and a provider opts in to retrying a 5xx. A failure with no response at all throws `ProviderHttpException`. Tests answer requests with `ProviderHttp::useTestHandler()` (CLI only), and `tests/email/provider_wire_*_test.php` check what each provider sends.

SES and Route 53 sign their requests with `AwsSigV4` (`includes/AwsSigV4.php`), the platform's one AWS Signature Version 4 signer, which `S3Signer` also uses.

An attachment that cannot be read at send time (a file that is gone or unreadable) fails the send on every provider, with the reason logged. Its outbox row cannot store the message either (the file is read to store it), so it ends at Permanent failure, saying why.

**A pinned Message-ID** (`messageId()`, which the mailbox sets on every compose and reply so its stored copy matches the sent message) reaches the recipient on Mailgun, SMTP2GO, SES, Postmark (sent with `X-PM-KeepID: true`, without which Postmark replaces it), SendGrid and every SMTP transport. **Brevo, Mailjet and Resend cannot carry one:** Brevo's API refuses standard headers, Mailjet forbids `Message-Id`, and Resend replaces it with Amazon SES's own. Each assigns its own, so a message sent through any of them arrives with a Message-ID the stored copy does not have, and a reply to it is not matched to that copy by Message-ID.

### Adding a New Provider

Create a single file in `includes/email_providers/` implementing `EmailServiceProvider`:

```php
class SendGridProvider implements EmailServiceProvider {
    public static function getKey(): string { return 'sendgrid'; }
    public static function getLabel(): string { return 'SendGrid'; }
    public static function getSpfMechanism(string $domain): string { return 'include:sendgrid.net'; }
    public static function getSettingsFields(): array { /* ... */ }
    public static function validateConfiguration(): array { /* ... */ }
    public function send(EmailMessage $message): bool { /* ... */ }
    public function sendBatch(EmailMessage $message, array $recipients): array { /* ... */ }
}
```

### SPF mechanism (`getSpfMechanism`)

`getSpfMechanism(string $domain)` answers one question: what must a sending
domain's SPF record carry for mail sent through this provider to pass SPF? It
returns a complete, paste-ready mechanism term (possibly several,
space-separated):

- **Fixed shared range** — a static include (`include:mailgun.org`,
  `include:sendgrid.net`, …). Most providers.
- **Settings-derived** — custom SMTP returns `a:<smtp_host>` from the
  configured `smtp_host`, or `ip4:` / `ip6:` where that is an address in numbers
  (nothing for localhost — the server's own IP covers local submission).
- **Per-account records** — providers that publish DNS from their own
  dashboard (Resend-class) fetch the record from their API for the given
  domain, cached per request; `''` when the API is unreachable.
- **`''`** — no mechanism applies (local sendmail, connected accounts whose
  SPF belongs to the account's own provider). Callers treat `''` as "nothing
  to prescribe", never as an error.

The Mailbox plugin's Setup tab builds every prescribed SPF record from this
mechanism. **Under a relay-fronted topology** (a `MailboxRelay` row fronts the
deployment — see the Mailbox plugin docs), the prescription is the provider
mechanism *alone* (`v=spf1 <mechanism> -all`): the server's own IP is exactly
the address the relay hides, so it must never appear in DNS. Colocated
deployments prescribe the server IP plus the mechanism.

The provider automatically appears in the admin email settings dropdown and its configuration fields render dynamically. No other files need modification.

### Interface Methods

| Method | Purpose |
|---|---|
| `getKey()` | Unique key stored in settings (e.g., `'mailgun'`) |
| `getLabel()` | Human-readable name for admin UI |
| `getSettingsFields()` | Array of setting field definitions for admin rendering |
| `validateConfiguration()` | Check required settings are present; returns `['valid' => bool, 'errors' => []]` |
| `send(EmailMessage)` | Send a single message; return success/failure |
| `sendBatch(EmailMessage, array)` | Send to multiple recipients; returns `['success' => bool, 'failed_recipients' => []]`. Providers can optimize (e.g., Mailgun batch API) |
| `validateApiConnection()` | (Optional) Live API check for admin validation panel |

### Raw-MIME relay (optional capability)

`RawMessageRelay` is an opt-in capability interface declared next to
`EmailServiceProvider` in `includes/EmailServiceProvider.php` (no separate
file — it is in scope wherever providers are resolved). A provider implements
it **in addition to** `EmailServiceProvider` when it can relay an
already-formed RFC 5322 message byte-for-byte to chosen envelope recipients
with an explicit envelope sender (Return-Path / `MAIL FROM`):

```php
class MailgunProvider implements EmailServiceProvider, InboundEmailProvider, ApiSubmissionRelay {
    // ...
    public function relayRawMessage(string $raw_mime, string $envelope_sender, array $destinations): array {
        // relay $raw_mime as-is to $destinations; returns ['dest@x' => bool]
    }
}
```

**What it is for.** The normal `send()` path rebuilds a message from
`from`/`to`/`subject`/`html|text` and exposes no envelope-sender field, so it
cannot relay original MIME faithfully or set a custom Return-Path. Two callers
need both:

- **Inbound-email forwarding** uses `RawMessageRelay` when the active outbound
  provider implements it, reusing that provider's existing credential.
- **The hidden-origin compose path** (`RawRelayComposeTransport`, on a
  relay-fronted deployment) builds a fully formed,
  in-app-signed message and hands it to `relayRawMessage()` so the sent message's
  `Received:` chain begins inside the provider and the main box IP is never
  exposed. This path requires **`ApiSubmissionRelay`** — a sub-interface a
  provider adds to self-declare that it submits over an HTTP API, not SMTP. SMTP
  submission stamps the connecting client's IP into the first `Received:` header,
  so `SmtpProvider` implements `RawMessageRelay` but **not** `ApiSubmissionRelay`
  and is excluded from the compose path.

**Which providers implement it.**

| Provider | Raw-MIME path | Envelope sender | API submission (`ApiSubmissionRelay`) |
|---|---|---|---|
| `mailgun` | `messages.mime` | Mailgun sets the return-path and owns bounces; the envelope sender only picks the account domain | ✅ |
| `ses` | SESv2 `sendEmail` with `Content.Raw.Data` | SES owns bounces; verified MAIL FROM domain | ✅ |
| `smtp` | Native raw SMTP | Full `MAIL FROM` control | ❌ (SMTP submission) |

**Mailgun submission-domain alignment.** The domain in Mailgun's API path is
its DKIM signing identity, so `send()`, `sendBatch()` and `relayRawMessage()`
pick it per message (`apiDomainForSender()`): when the sender's domain is an
**active** sending domain in the Mailgun account, the message goes through it and Mailgun's signature aligns with the
From domain for DMARC; otherwise the configured `mailgun_domain` carries the
send. The account lookup is cached per request and any failure falls back —
a send never breaks because the domains API hiccuped. SES needs no equivalent:
SESv2 selects the verified identity (and its DKIM keys) from the message's
From domain automatically.

The structured-only providers (`postmark`, `sendgrid`, `brevo`, `mailjet`,
`resend`) deliberately **do not** implement it — they expose no faithful
raw-MIME relay. A provider without the capability is detected via
`instanceof RawMessageRelay` (forwarding) or `instanceof ApiSubmissionRelay`
(compose); forwarding falls back to an SMTP relay, and the compose path allows
a non-API provider only once the origin-leak probe has round-tripped clean
within its window (`InboundEmailHealth::hiddenOriginSendAllowed`), refusing it
otherwise with a message naming the probe. A site container's relay hides
nothing (the box's address is shared with its neighbours and published in
their DNS), so its compose sends take the ordinary path. See
[Mailbox — Forwarding relay](../plugins/mailbox/docs/overview.md#forwarding-relay)
and [Mailbox — Outbound sending](../plugins/mailbox/docs/overview.md#outbound-sending)
for how the mailbox plugin resolves each path.

### Provider DKIM records (optional capability)

`DkimRecordSource` is a further opt-in capability declared in the same file:
a provider that DKIM-signs outbound mail itself implements it to report, from
its own API, the DNS records a sending domain must publish for that signing to
verify and align:

```php
public static function getDkimStatus(string $domain): array
// ['status' => 'ok'|'not_registered'|'unreachable',
//  'records' => [['type' => ..., 'name' => ..., 'value' => ...], ...]]
```

`ok` lists what must be published (possibly nothing left); `not_registered`
means the API answered and the domain is not a sending domain there — the fix
is at the provider (its dashboard, or `SendingDomainRegistrar` from here), not
in DNS. A provider that refuses a send from a domain it does not hold, rather
than signing it as its own, also declares the empty interface
`RefusesUnregisteredSenderDomains` (SMTP2GO does; Mailgun does not), and a
check then reports an unregistered domain as mail that does not leave; `unreachable` means callers must
render an unknown verdict, never a fabricated one.

Implementers: **Mailgun** (sending DNS records from the domains API — the
`_domainkey` TXT rows; a domain registered from the platform gets a 2048-bit
DKIM key with DKIM authority on the domain itself, and https tracking links)
and **SES** (Easy DKIM CNAME tokens from the SESv2 identity read; a BYODKIM identity has no tokens and reports `ok` with no
records). Local-submission providers (`postfix`, `smtp`) never implement it —
the server's own rspamd signs for them. The mailbox Setup tab consumes this to drive its
per-domain DKIM rows; see
[Mailbox — DKIM signing](../plugins/mailbox/docs/overview.md#dkim-signing).

### Refused addresses (optional capability)

A provider whose service lists the addresses it will not deliver to implements
`RefusedAddressSource` (same file):

```php
public static function refusedAddresses(int $since): iterable  // ['address', 'reason', 'time', 'detail'], page after page
public static function refusedListIsWhole(): bool              // false when it gives only what is newer than $since
public static function allowAddress(string $address): bool     // take one off the list; false when the service would not
```

`refusedAddresses()` throws `RefusedListException` when the list cannot be read,
with the sentence to show the admin: which permission the key lacks, by the name
the service's own pages use. It throws as well when a 200 carries anything but the
list, since an empty whole list clears every row of that service. `RefusedAddress::reason_from()` and
`RefusedAddress::utc()` read the service's word for the reason and its time. See
[Addresses the email service refuses](#addresses-the-email-service-refuses).

Protected-domain `From` addresses remain usable only via the session-gated
mailbox compose path (the injected transport), never by transactional senders —
whether that transport submits directly or through the provider's raw-MIME API.