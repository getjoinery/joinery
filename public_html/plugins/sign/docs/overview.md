# Joinery Sign

An admin uploads a PDF, places boxes on it ("sign here", "initial here", "date", "type your title"), names the people who must sign, and sends it. Each signer gets an email with a private link, needs no account, reads the document on a phone or a desktop, agrees to sign electronically, draws or types a signature, and finishes. When the last person has signed, everyone receives the finished PDF: the original pages with the signatures on them, a certificate page that says who did what and when, and a seal that makes any later change detectable.

Gated by the `sign_active` setting. The plugin touches no PDF library: every PDF and every signature image goes through `PdfWriter` ([PDF Writer](../../../docs/pdf_writer.md)), which parses them in the parser jail. The browser draws pages with the vendored pdf.js, through `assets/js/joinery-pdf-pages.js`.

A site where `PdfWriter::available()` does not answer `ok`, `sources` and `seal` all true cannot send. The list page says which piece is missing (`Sign::availability()`).

## Who does what

- **Senders are the site's admins**, level 8 and up (`Sign::SENDER_LEVEL`). A request belongs to the site, not to the admin who sent it: every admin sees and can act on every request. `snr_usr_user_id` records who sent it.
- **Signers** are outside people with no account and no session. Their page is anonymous, and their API calls carry the link's token as the credential.
- **Copy recipients** sign nothing; they receive the finished PDF.

## Words

| Word | Meaning |
|---|---|
| Request | One document sent out to be signed, with its signers and boxes |
| Signer | A person who must sign. A copy recipient only receives the finished PDF |
| Box | A rectangle on a page that one signer fills: signature, initials, date, name, text, checkbox |
| Link | The private address emailed to one signer |
| Certificate | The page added to the finished PDF that tells the story |

## Models

Five models in `data/`. Each is access class `personal` with `$read_permission = 8` and `$owner_column = false`: reading, writing and soft-deleting need level 8, a permanent delete needs 9, and nobody owns a row. None is a REST resource or readable by the AI surface.

| Model | Table | What it is |
|---|---|---|
| `SignRequest` | `snr_sign_requests` | The request: title, note, status, options, the two documents, the fingerprints, the finishing bookkeeping. Soft delete |
| `SignSigner` | `sns_sign_signers` | A signer or copy recipient: name, email, order, status, the adopted signature and initials images |
| `SignField` | `snf_sign_fields` | A box: kind, page, position and size in points from the page's top-left corner as displayed, and the value entered |
| `SignEvent` | `sne_sign_events` | One log entry, hash-chained. Written once |
| `SignLink` | `snl_sign_links` | A signer's link: the token's SHA-256, when it was opened, when it consented, when it was revoked |

A request's status is one of `draft`, `sent`, `finishing`, `completed`, `declined`, `voided`, `expired`. A signer's is `waiting`, `invited`, `viewed`, `signed`, `declined`.

Two levels differ from the class:

- `SignField` and `SignSigner` have no soft delete, so taking a box or a signer off a draft is a permanent delete. Both declare `$permanent_delete_permission = 8`, and their `permanent_delete()` refuses once the request has left `draft`.
- `sns_signature_png`, `sns_initials_png` and `snl_token_sha256` are `restricted` columns: changing one on an existing row needs 9. No admin action does; a signature is written only by the signer's own call.

`SignEvent::save()` refuses a row that already has a key, and the class deletes nothing. The refusal is in `save()` because the write-path check is off on the command line and inside `rule_checked_write()`.

### Deleting

`SignRequest::permanent_delete()` does the whole job in one transaction: the request's events, links, boxes and signers, then the row, then its two files. Every foreign key still declares an action:

| Column | Action |
|---|---|
| `snr_usr_user_id` | `set_value` `User::USER_DELETED`: deleting the admin who sent a request leaves the request |
| `snr_fil_file_id_source`, `snr_fil_file_id_final` | `prevent`: a file delete from elsewhere must not empty a request |
| `sns_snr_sign_request_id` | `permanent_delete` |
| `snf_`, `snl_`, `sne_snr_sign_request_id` | `cascade` |
| `snf_sns_sign_signer_id`, `snl_sns_sign_signer_id` | `cascade` |
| `sne_sns_sign_signer_id` | `null` |

### Files

The document as sent and the finished PDF are `File` rows with `fil_source` `sign_document` (`Sign::FILE_SOURCE`, declared `internal` in `plugin.json`), stored with `fil_private` off and `fil_min_permission` 8. The only test at `/uploads` is then "level 8 in this session": no owner pass, and never public. They are named `sign-source.pdf` and `sign-final.pdf`, never the document's title, because a file's row is readable from level 6. A signer reaches the bytes only through a 15-minute signed address the plugin mints after checking the link (`File::mintSignedUrl()`); a download carries the title as its name (`SignSigning::downloadName()`).

## The request's life

### Upload

The browser sends the PDF over the chunked upload (`upload_init`, `upload_complete`) with purpose `sign_document`, registered in `includes/bootstrap.php` with a 15 MB cap. Its `authorize` hook asks the session, `Access::permits(8, …)`, so a lowered or log-in-as session answers for what it is.

`sign/request_create` then takes the upload's file id (`SignRequests::createFromUpload()`). It accepts only the caller's own `sign_document` file, not in the trash, that no request points at. It records the upload's SHA-256, calls `PdfWriter::normalize()` and `describe()`, stores the normalized copy as the document, and puts the raw upload in the trash whatever the answer was. Only the normalized copy is ever shown or stamped, so what signers see is what gets stamped.

| `PdfWriter` answers | The admin reads |
|---|---|
| `secured` | "This PDF needs a password to open. Save a copy without the password and upload that." |
| `too_large`, or over 480 pages | The limit |
| `failed` | "This PDF could not be read" and the detail |
| `unavailable` | "This site cannot prepare PDFs yet" and the detail |

The warnings `restrictions_removed` and `signature_removed` are kept on the request and shown in the editor.

### The editor

`/plugins/sign/admin/admin_sign_edit` (`assets/js/sign-editor.js`). Boxes are plain elements laid over each page and positioned by percentages of it. A box's place is kept in points, the same numbers the finished PDF is stamped with. Signature boxes are 3:1 and initials boxes 3:2, the shapes the signing page draws, so nothing on the server reads an image's size to place it.

Every change is saved a moment later by `sign/request_save`, which takes the whole layout and reconciles the draft to it (`SignRequests::save()`). A person or box made in the browser carries a key of the browser's own until the answer gives its row id (`keys`, `field_keys`). Each list item's shape is declared in the action's `input` schema, since an item's undeclared keys do not reach the logic.

### Send

`sign/request_send` without `confirm` answers what would stop the send (`problems`) and what the sender should know first (`notes`); with `confirm` it sends (`SignRequests::send()`). The checks (`sendCheck()`): the site can prepare PDFs and send mail; the consent text is not empty; at least one signer; every person has a name and a valid email, each listed once; every signer has a signature box; every box is inside a real page; the limits. A name with characters the PDF fonts lack is allowed, with a note.

Sending freezes the request: the status becomes `sent`, the consent text and the sender's zone are copied onto it, the document's SHA-256 is fixed and logged, and whoever's turn is first is invited. There is no editing after that. **Copy as new draft** (`sign/request_copy`) starts a fresh request from any request's layout.

### Turns

`SignTurns`. With "sign in order" off, every signer's turn is now. With it on, the turn belongs to those who have not signed and carry the lowest order number among those who have not. `inviteDue()` makes a link for each signer whose turn has come, inside the caller's transaction, and returns what to mail after the commit.

### After sending

On `/plugins/sign/admin/admin_sign_view`, each a button that calls an API action (`assets/js/sign-view.js`):

| Action | What it does |
|---|---|
| `sign/request_remind` | A fresh link to everyone whose turn it is. At most one an hour per request; a signer is reminded five times at most |
| `sign/request_email` | Corrects the email of a signer who has not signed: their links are revoked (and with them any consent given), "opened" is cleared, the new address is invited, old and new are logged |
| `sign/request_void` | Cancels, with a reason. Everyone who was invited is told |
| `sign/request_sign_myself` | When a signer's email is the signed-in admin's own and it is their turn, makes them a link and opens the signer's page |
| `sign/request_verify` | Recomputes the log's chain and says "intact" or which entry does not fit |
| `sign/request_retry` | Starts the finishing tries over, once the automatic ones ran out |
| `sign/request_delete` | To the trash; `undo` brings it back; `purge` (level 9, from the trash) removes the request, its log and its documents for good |

## The log

`SignLog`. Each entry's hash is the SHA-256 of the previous entry's hash and this entry's request id, signer id, kind, time, address, browser and detail, joined by line breaks, each exactly as its column reads back. The time (`Y-m-d H:i:s`, UTC) and the detail (JSON with sorted keys and string values) are text columns for that reason. The first entry's previous hash is 64 zeros. Appends for one request are serialized by locking the request's row.

Kinds: `created`, `sent`, `invited`, `link_opened`, `consented`, `signed`, `declined`, `reminded`, `email_changed`, `voided`, `expired`, `all_signed`, `completed`, `finish_failed`, `copy_downloaded`.

- The `consented` entry carries the SHA-256 of the disclosure text. The `signed` entry carries the SHA-256 of the signature image, of the initials image, and of the signer's values.
- A signer cannot fill the log: `link_opened` and `consented` are logged once per link, `copy_downloaded` stops after 20 per signer, and `reminded` is one entry per run.

What the chain is worth:

- `SignLog::verify()` catches an entry edited, removed from the middle, or moved, and names it.
- It cannot see entries cut off the end on its own. The last hash at the moment everyone had signed is kept on the request (`snr_all_signed_hash`) and printed on the certificate; `verify()` compares the two.
- It does not stop whoever runs the site, who holds both the table and the sealing key. The evidence there is the finished copy each party received by email.

`SignWords` holds the words a status and a log entry are given on the admin page and on the certificate.

## The signer's side

One page, `/sign/d?t={token}` (`views/d.php`, `assets/js/sign-signer.js`), declared in `serve.php` with `static_cache` off and `valid_page` false: the page is made for one person, records no page view and is `noindex`. It sends `Referrer-Policy: no-referrer` and leaves the site's analytics snippet out (`'tracking_code' => false`): a script on the page can read the address, token included.

Opening the page logs nothing and changes nothing, because mail scanners open every link in a message. Everything after it is a sessionless API action (`requires_session` false, `requires_setting` `sign_active`) carrying the token, wrapped by `SignAction::signer()`: the link is looked up and checked (`SignSigning::resolve()`), the work runs inside `SystemBase::rule_checked_write()`, and the answer is the link's new state (`SignSigning::state()`).

| Step | Action | What happens |
|---|---|---|
| Cover | `sign/signer_open` | The button "Review document". Logs `link_opened` once per link: opened means a person pressed it |
| Consent | `sign/signer_consent` | The disclosure as it stood at send, a tick box, Continue. Logged once per link. Nothing of the document is served before it |
| Document | | The pages, this signer's boxes, and what earlier signers filled. A date box holds today's date in the sender's zone; a name box starts with the signer's name |
| Adopt a signature | | Draw, type (a handwriting-style font the device has) or upload a picture. The browser always produces one PNG, 600 x 200 (initials 300 x 200) |
| Finish | `sign/signer_finish` | Every value and the images in one call |
| Decline | `sign/signer_decline` | With a reason. Signing stops for everyone; the sender and those who had signed are told |
| Status | `sign/signer_state`, `sign/signer_download` | Once a link is no longer for signing it opens a plain status. A completed request's link downloads the finished PDF for `sign_copy_days` |

**Consent belongs to one link, not to the signer.** A signer can hold several live links (a reminder, a forwarded invitation), and each must pass the disclosure for itself. The consent time is copied onto the signer from the link that signed.

### What `signer_finish` checks

- The request is `sent` and not past `snr_expires_time` (the task moves it to `expired`; `SignSigning::pastLastDay()` holds the line until it runs), it is this signer's turn, they have not signed, and this link has consented.
- Every required box has a value; no value is for another signer's box; each text is inside its length (`SignField::maxLength()`: `floor(w / (0.5 x size))`, because a text mark is one line).
- Each image is at most 100 KB, a PNG by its first eight bytes, and its header says exactly 600 x 200 or 300 x 200. Those two numbers sit at fixed places in the first 24 bytes; reading them is not parsing the picture.
- **A proof run**: `PdfWriter::compose()` of one blank page with this signer's images and texts must answer `ok` with nothing replaced. A picture the writer cannot read, or a character it cannot print, is refused now, to the person who can fix it.
- Then one transaction that locks the request's row and reads the state again (`SignRequests::lock()`): the values and images are saved, the signer marked `signed`, the entry appended, and, when nobody is left, `all_signed` appended and the request moved to `finishing`.
- After the commit: the next group's invitations and the `sign.signed` signal.

Void, decline, expiry, reminding and correcting an email take the same lock and re-read the same way.

### Limits on a caller with no account

- A token that names nothing: 20 an hour per network (`RequestLogger::attempt_limit_state()`). Only misses are counted, so a person holding a real link is never locked out by someone else's guessing.
- `signer_finish`: 10 an hour per link that reach the proof run, which starts a subprocess. A finish refused before it is not counted.

## Finishing

`SignFinisher::finish()` is called only by the task. The recipe it hands `PdfWriter::compose()`: every source page, one blank Letter page, an image mark for each signature and initials box, a text mark for each date, name and text box (left edge, baseline at three quarters of the box's height), a "✓" for a ticked checkbox, the certificate as one HTML mark with 54 points clear all round, and `seal`.

The certificate (`SignFinisher::certificate()`) says, in order: the title, the request's number and the site's host; the document's SHA-256 as sent, its page count, when and by whom it was sent; each signer's name, email, how the signature was made, and when they opened, agreed and signed with the address each came from; the log, oldest first; the log's last hash when everyone had signed; the seal's certificate fingerprint and what the seal is worth. Times are UTC. It lists at most 300 log entries and then says how many more there are, so no request can make it too big to finish.

On `ok` the finished file is stored, then one transaction saves its id, its SHA-256 and the seal fingerprint, logs `completed` and moves the status. `announce()` then mails everyone and dispatches `sign.completed`; `snr_completed_mail_time` records that it went, and the task announces any completed request still owed.

- `unavailable` (a piece missing on the box): nothing is counted, and it is tried again in 15 minutes.
- Anything else: `finish_failed` is logged, the try is counted, and the next waits 1, 5, 30, then 120 minutes. After five the task stops and the status page offers **Try again**. Nothing a signer did is lost.

## The task

`tasks/SignSweep`, every cron run, in this order:

1. Finish each `finishing` request that is due and has tries left, a few per run.
2. Announce any completed request still owed its mail.
3. Expire each `sent` request past `snr_expires_time`; the sender is told.
4. Remind: each `sent` request with reminders on whose last invitation or reminder (`snr_last_remind_time`) is `snr_remind_days` old.
5. Remove for good every `sign_document` file that is in the trash, or is a day old with no request pointing at it.

## Mail

`SignMail`. Sent to addresses with no account on the site's `blank_template`, each tied to its request with `about()`. Every value put into a body is escaped. Mail goes out after the transaction that caused it has committed.

| Mail | To |
|---|---|
| Invitation, with the note and a button | A signer whose turn has come |
| Reminder, saying how to make them stop | The same people |
| Completed, with a download button | Every signer, every copy recipient, the sender |
| Declined, with the reason | The sender, and signers who had signed |
| Cancelled, with the reason | Everyone who had been invited |
| Expired | The sender |

**The sender, at mail time.** A request outlives its sender's standing. Mail "to the sender" and the Reply-To go out only while that account is live and still at level 8 (`SignPeople::liveSender()`). The name in "{name} sent you" comes from the log's `sent` entry, so it does not change or vanish.

The finished PDF is attached only when it is 700 KB or smaller (`SignMail::MAX_ATTACHMENT_BYTES`), because a message the queue stores for a retry is capped at 1 MiB; the link is carried either way. Each completion mail has a send-once key.

## Signals

Declared in `plugin.json`, dispatched after the commit: `sign.sent`, `sign.signed`, `sign.completed`, `sign.declined`, `sign.voided`, `sign.expired`. The payload is the request's id, title and status; no signer's name or email, since signals also go to webhooks. `sign.sent` and `sign.voided` carry `source_user_id`. `sign.completed` and `sign.declined` carry `recipients` with the sender (when live) and a `notify` block with email off: an on-site notification, since the plugin's own mail already goes to the sender.

## Settings

Group "Joinery Sign": `sign_active`, `sign_disclosure` (the consent text; a request keeps it as it stood at send), `sign_default_expire_days` (30, at most 365), `sign_default_remind_days` (3; 0 is never), `sign_copy_days` (30).

## Limits

| Limit | Value |
|---|---|
| Upload | 15 MB (`PdfWriter::MAX_SOURCE_BYTES`) |
| Pages | 480 (`Sign::MAX_PAGES`): the writer's 500, less room for the certificate |
| Signers and copy recipients | 20 together (`Sign::MAX_PEOPLE`) |
| Boxes | 1,000 (`Sign::MAX_BOXES`) |
| Signature or initials image | A PNG of at most 100 KB, exactly 600 x 200 or 300 x 200 |
| Text in a box | `floor(w / (0.5 x size))` characters |
| Documents per request | 1 |
| Typed text and the certificate | Latin, Greek and Cyrillic (the writer's fonts). Drawn and typed signatures are pictures and are not limited |

## Tests

In `tests/`, test-db tier, sharing `sign_test_support.php` (which runs every action's input through its declared schema, the way the API does):

| Suite | Covers |
|---|---|
| `sign_log_test` | The chain round trip; an edited, removed, swapped and cut-off entry each caught; the model refusing change and deletion |
| `sign_request_test` | Create from an upload, refused uploads, locked and password-protected PDFs, the editor's save, the send checks, sending, copy |
| `sign_signer_test` | Every refusal a signer's call can meet, consent per link, turns, signing, declining, a stopped request, a revoked link, the two limits |
| `sign_finish_test` | The finished PDF and its seal (verified with `openssl`), the completion mail, downloads, the bounded certificate, back-off, `unavailable` |
| `sign_sweep_test` | Expiry, reminders due and not due, the five-reminder cap, an admin's reminder, file clean-up |
| `sign_mail_test` | Who gets which mail, the attachment limit, the sender rule, one notification |
| `sign_access_test` | Level 7 refused at every door, a second admin, the models, the documents' `/uploads` gate |
| `sign_delete_test` | The trash, `prevent` on the documents, nothing left after a purge, the deleted-sender rule |
