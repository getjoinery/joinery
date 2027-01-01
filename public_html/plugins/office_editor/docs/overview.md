# Office Editor

Members open Word, Excel and PowerPoint files (and their OpenDocument and older
Microsoft forms) from Drive in the browser, edit them alone or
together, and save them back. The editor (Collabora Online's open-source
edition, CODE, which runs the LibreOffice engine) runs on the same server as the
site, so a file never leaves it.

- **Opens:** the document, spreadsheet and presentation formats the editor edits:
  `.docx`, `.doc`, `.odt`, `.rtf`, `.xlsx`, `.xls`, `.xlsb`, `.ods`, `.pptx`,
  `.ppt`, `.odp`, their templates and macro-enabled forms
  (`OfficeEditor::EXTENSIONS`). A file saves back in its own format. The
  editor's own list of what it edits (its discovery) has the last word: a type
  it does not list is refused when opened. Plain text and CSV are left out:
  Drive previews and edits those itself. New blank documents (`.docx`),
  spreadsheets (`.xlsx`) and presentations (`.pptx`) from Drive's New menu.
- **Only Standard files.** A Private or Fortress file would put its plaintext in
  the editor's memory and temp files, outside what those levels promise. Their
  menu shows the opener greyed: "Private and Fortress files can't be opened on
  the server. Download to edit."
- **Servers of their own only.** A site in a container (a shared Docker host)
  is not offered the editor: its memory budget is far below what the editor
  needs, and a container has no way for the site to start a root service. The
  installer says so and installs nothing there.
- **Who may use it:** every member, once the plugin is active and its installer
  has finished. A site that sells editing as a perk switches the tier feature
  `office_editing` (boolean, in `tier_features.json`) off on the tiers that
  should not have it; a member with no tier, or on a tier that never set it,
  may edit. The Plugins page's second check, **Members can use the editor**,
  is unmet when the tiers leave no member able to (every live member is on a
  tier with it off).
- **When it can't make a file,** Drive's New menu still lists Document,
  Spreadsheet and Presentation, greyed with the reason: "The document editor isn't set up on
  this site yet." until the installer finishes, "Making documents in Drive
  isn't part of your plan." for a member whose tier has it off, and the folder
  reasons (not Standard, view-only). They are left out only where the editor
  can never run: a container site, or a server the installer refused, which
  the Plugins page explains.

- **From a mail attachment,** the mail reader offers Open in editor on an
  attachment the editor opens: it saves a copy in the member's Drive, in a
  top-level "Mail attachments" folder, and opens the copy. Edits go to the
  copy; the email keeps its attachment. The offer is
  `OfficeEditor::openerAvailable()`: not made where the editor is not
  installed, greyed with "Editing documents isn't part of your plan." for a
  member whose tier has it off.

## What a member sees

Clicking a supported file in Drive opens `/profile/office_editor/edit?file={id}`
in the same tab: a thin bar (where the file is, its name, Saved / Saving…, and
Close) over the editor. Download stays in the ⋯ menu. A member with view-only
access gets the editor read-only.

The editor starts on demand. The first open after a quiet spell shows
"Starting the editor…" for a few seconds. Saving is automatic — every few
minutes, on Ctrl+S, and as the last person leaves. Close returns to the folder
once the site has kept what is in the editor: it asks the editor to save and
waits for the site's answer, not the editor's (the editor says "saved" as soon
as its own copy is written). A save the site refuses keeps the page open, with
the reason in the bar and the editor's own dialog (keep this copy, or discard)
in front of it; after no answer at all for 30 seconds it leaves, and the
editor's save as the last person leaves is the backstop.

People with Editor access to the file edit together and see each other's
cursors. When someone else's copy (a sync client, another device) lands while
the editor has the file open, the editor's next save is refused as "changed
underneath", and the editor asks whether to keep this copy or reload the other.
Keeping it saves it as a new version, so the other copy stays in Version
history.

**One editing session is one version.** The session's first save keeps what was
there before as a Drive version; its later autosaves replace the head it wrote.
An afternoon of typing is one entry in Version history.

The free edition runs in home mode, which shows no vendor pop-ups while at
most 10 documents and fewer than 20 connections are open on the server. It does
not refuse past those numbers: it puts an "unsupported version" banner in
front of everyone instead. So the site holds the line itself: opening an 11th
document, or a connection that would make the 20th, gets "The editor is busy:
too many documents are open on this site right now…" with a Download button.
Joining a document someone already has open counts only as a connection.

If the editor is stopped for being idle while a tab is still open (a laptop
that slept through it), that tab's connection is gone and nothing on the page
restarts the editor: reloading the page does.

**Presentations** have the slide show (full screen or in a window), presenter
view with the notes and the next slide, pictures, video and sound in a slide
(from editor version 26.04.6.3 on), and a PDF from the editor's Download menu. Presenter view opens a second window,
so the browser has to allow pop-ups for the site.

The blank presentation (`templates/blank.pptx`) is widescreen and opens on a
title slide. That slide stands on the Title and Content layout, with its two
boxes placed on the slide itself: the editor gives each new slide the boxes of
the layout the current one is on, so on Title Slide every slide after the first
would be a title slide. The layout's type is `tx` and the second box is a
`subTitle`, which the editor reads as text to type in, not as an object to
insert.

## How it fits together

```
browser ──https──> Apache ──/browser, /cool (websocket)──> editor (127.0.0.1:9980)
                                                               │
site  <──http 127.0.0.1:9981 (WOPI, signed)────────────────────┘
```

- **The page** (`views/profile/edit.php`, `assets/office_editor.js`) calls the
  API action `office_editor/office_editor_open`. It asks the editor itself on
  every call (never a cached answer, which would outlive an idle stop), answers
  `starting` while it asks root to start the editor (the page asks again),
  refuses with reason `busy` when the editor's own counts say this open would
  pass its limits (`OfficeEditor::load()` / `wouldOverload()`), and otherwise
  answers `ready` with the editor's address and an access token. The page POSTs the token into the
  editor frame, so it never appears in an address the browser shows, and turns
  the editor's postMessage notices into the bar's status line:
  `Doc_ModifiedStatus` is "Saving…" while modified and "Saved" once not
  (the editor's own saves send no other answer). The editor reports a save the site refused
  (a conflict, quota, the file size limit, write access gone) to its page just
  as it reports one that landed, so on each "saved" the page asks
  `office_editor/office_editor_save_state`, which reads the refusal the WOPI
  host recorded on the file's span, and the bar says "Not saved: …" with the
  reason. The editor itself shows its own save-failed message, with a download,
  inside the frame. The page's own messages in place of the frame (starting,
  busy, could not open) each offer Download and Back to Drive.
- **The editor reaches the site** over WOPI, on a listener the installer adds:
  `127.0.0.1:9981`, which serves the WOPI paths and nothing else and marks each
  request with `JOINERY_OFFICE_WOPI`. `OfficeEditorWopi` answers only requests
  that carry that mark and arrived on a loopback local address (127.0.0.1 or
  ::1), are signed by the editor's proof key (`WopiProof`, checked against the
  key the editor publishes in its discovery document), and carry a valid token.
  Nothing off the machine can connect to the listener.
- **The token** (`OfficeEditorToken`) says "user U may read (or write) file F
  until T", for the origin the page was on. It is HMAC-signed with
  `office_editor_token_key` (minted on first use, SecretBox-sealed) and lives
  8 hours. What it allows is asked of Drive again on every request
  (`DriveHelper::can_read` / `can_write`, the file's level, the member's tier),
  so a revoked share or a file moved into a Private folder stops at the next
  request, not at expiry. It also carries the account's session generation: a
  password change ends the member's open documents with their other sessions, in
  the browser that made the change too, and the page says "Not saved: a password
  was changed since the document was opened" (a save is refused, never dropped:
  the editor offers the copy for download).

### The three requests

| Request | | |
|---|---|---|
| `GET /office_editor/wopi/files/{id}` | CheckFileInfo | name, size, owner and user ids, `UserCanWrite`, `LastModifiedTime`, `PostMessageOrigin`; no Save As, renames or locks |
| `GET …/contents` | GetFile | the head bytes; starts the file's editing span |
| `POST …/contents`, `X-WOPI-Override: PUT` | PutFile | saves; 409 `{"COOLStatusCode":1010}` when changed underneath, 413 past quota or the tier's file size limit, 403 `not openable` when the file was made Private meanwhile |

These are a protocol surface whose paths and headers the editor dictates, not
`/api/v1` actions.

### Saving

`OfficeEditorWopi::save()` lands bytes the way a Drive upload lands a new
version: the quota is checked under the owner's quota lock, the write is held
against a trash of the owner's tree, and usage, the change feed (`content`) and
the sync memo follow, so sync clients pick the edit up.

An **editing span** (`OfficeEditorSession`, one row per file) starts when the
editor loads the file (GetFile) and ends with the save made as the last person
leaves (`X-COOL-WOPI-IsExitSave`), or with the next load — a document closed
after its last save makes no exit save, and its span simply lasts until the
file is next loaded. It is per file, not per
person: the editor saves with whichever participant's token it picks, so
everyone editing together shares one span.

- `LastModifiedTime` is when the head blob was stored. The editor echoes it
  back on its next save; a different value now is a conflict, answered at once.
- A save that is not a replace (a span's first, or one with no span) goes
  through `FileVersion::save_new_content` guarded by the head that compare just
  agreed: moved since (a sync upload between the check and the write), it is a
  conflict too.
- Its later saves go through `FileVersion::replace_head_content`, which replaces
  only the head the span wrote: anything else there, it is a conflict.
- A save with no timestamp is the member choosing to keep their copy: it goes in
  as a new version, unguarded.
- The editor's bytes are plaintext, so a save is refused, 403 `not openable`,
  when the file is no longer Standard: asked on the copy the save is checked
  against, and by the save itself, under the row hold, for a level change that
  lands in between. The page says why (`not_openable`).

## Install and run

`provisioning/install_office_editor.sh` (the plugin's `host_installer`, run as
root by the host converger once the plugin is active):

1. Refuses a container site, a server without systemd or apt, an architecture
   other than amd64/arm64, and a server under 2 GB of memory with no swap
   (1 GB with swap is enough). A refusal is written to
   `/etc/joinery/office_editor/refused`, which the Plugins page shows. A
   container site's check refuses too (`ProvisioningCheckRefused`), so the
   page offers no installer command there.
2. Adds the vendor's apt repository and installs `coolwsd` with
   `--no-install-recommends`. The server downloads it from the vendor; Joinery
   hosts nothing. The vendor's branding package (`code-brand`, under an
   all-rights-reserved licence) is never installed. The editor bundles metric
   twins of Times New Roman, Arial, Calibri and Cambria, so no font packages.
3. Writes `/etc/joinery/office_editor/coolwsd.xml`: the packaged configuration
   (edited as XML) with `lok_allow` and `post_allow` emptied, so a document
   cannot make the editor fetch from loopback or a private network, and this
   server's settings: listening on loopback only, TLS left to Apache, the WOPI
   host allowlist holding the loopback listener alone, one pre-spawned child,
   home mode, warnings only in the log, the metrics answered without a login
   (on loopback; the admin console that serves them admits nobody, since no
   admin user is configured; any process on the server can read them, open
   file names included, which is no more than the same processes can already
   read of the editor's working copies and the site). Every setting is in the
   file, none on the command line, which the editor does not reliably honour
   (26.04.5.2 ignores the WOPI host and the spare count there). A packaged file missing one of these settings
   is refused with the reason. A systemd drop-in runs the editor with the file
   and `MemoryMax` at half the server's memory
   (at least 400 MB). Past the cap the editor's overflow goes to swap and opens
   slow down; the database and web server are untouched. The editor is not
   started at boot, and is stopped again when the package first installs
   (the package starts it).
4. Adds `conf-available/joinery-office-editor.conf`: `/browser`,
   `/hosting/capabilities` and `/cool` (websocket included) proxied to the
   editor with the visitor's Host kept, its conversion endpoints, metrics and
   admin console refused, and the loopback listener. `/cool` is proxied with
   `nocanon`: the document's own address rides encoded in its paths
   (`/cool/<address>/insertfile` for an inserted picture,
   `/cool/<address>/download/<id>`) and reaches the editor as sent. `/cool`
   admits only the forms the editor's page sends (those two, `/cool/ws?...`,
   `/cool/clipboard?...`, and `/cool/media?...` for a video or sound in a
   slide), checked on the request line as
   sent (`THE_REQUEST`), since that is what the editor reads. The editor splits
   a query on `/` as well, so a query carries no `/` except the websocket's
   trailing `/ws` and the clipboard read's closing
   `&MimeType=text/html,text/plain;charset=utf-8` (a paste fetching what was
   copied); everything else
   under it, the conversion endpoints and metrics included, is refused.
   `/cool/media` is admitted only where the installed editor is 26.04.6.3 or
   newer: from that version on it hands a clip out only for the key it gave the
   session, only from that document's own files, and marked so that the browser
   runs nothing in it. On an earlier one a slide says its media is not
   supported, until the editor has updated itself. The refusal is an
   `<If>` with `Redirect 403`. `Require all denied` would write "client denied"
   to the error log, where fail2ban counts five in ten minutes and locks the
   member out of the site, and a rewrite rule is dropped when a section read
   later covers `/cool` with rewrite rules of its own. The site's vhost keeps `%2F` in a path (`AllowEncodedSlashes
   NoDecode`, `default_virtualhost.conf`); without it Apache answers 404 to
   those paths. The listener checks the
   request line as sent (`THE_REQUEST`): the site's rewrite hands a request on
   to serve.php internally, and the check runs again for that. Every proxy line has `retry=0` (a refused
   connection while the editor was stopped must not hold Apache off for a
   minute) and `disablereuse=On` (no idle connection outlives its browser).
5. Installs `/usr/local/sbin/office-editor-ctl`, root's own command for the
   editor, and the path unit `joinery-office-editor-start.path`, a watch on
   the file `{site}/cache/office_editor_start`. Opening a document writes that
   file (`OfficeEditor::requestStart()`) and systemd starts `coolwsd.service`,
   so the editor starts at once whatever root is busy with; writing it while
   the editor runs does nothing. The web user holds no sudo rule and no right
   over any service: a right to start one unit would also let it choose how
   the job is queued, which can cancel other jobs on the machine. The site
   asks for `office-editor-ctl off` through its root request queue
   (`RootRequest::helper()`); `off` stops the watch too. The service's drop-in makes
   `/run/joinery-office-editor/last-busy` as the editor starts, the mark the
   idle stop reads.
6. Adds `/etc/cron.d/joinery-office-editor`: every minute, `idle-check` stops
   the editor once it has had no document open for 30 minutes (its own count,
   `kit_assigned_count`, from the metrics).
7. Writes `/etc/joinery/office_editor/installed`. The site reads it to know the
   editor exists here (`OfficeEditor::installed()`).

The provisioning check `OfficeEditorHealth::checkInstalled` passes when the mark
is there and the site can reach root's request queue (`RootRequest::actorState()`).

### Newer versions

The installer keeps the editor up to date. On its daily run it reads the
vendor's package list. When there is a newer version and the editor is stopped,
it downloads the package and checks that its configuration holds every setting
the installer writes and that its service unit has a command line it can use.
Only then is that version installed, together with the office engine's packages
(`collaboraoffice*`), and the configuration is written again from the new one.
The watch that starts the editor is off for the minute the unpacking takes; a
document opened in that minute has to be opened again.

A newer version is left alone, and the one in place stays in use, when it does
not pass, when somebody has a document open, or when the vendor's list cannot be
read or is signed by another key. The reason stands in
`/etc/joinery/office_editor/update-held`, and after a week the provisioning check
`OfficeEditorHealth::checkCurrent` shows it on the Plugins page. For a version
that does not pass, the remedy is a change to `write_editor_config()` in the
installer; for another key, to `KEY_FPR` there. The
server's own automatic updates leave the vendor's repository out: they would
restart the editor under an open document.

### Switching off and uninstalling

- **Switching the plugin off** (`deactivate.php`) runs `office-editor-ctl off`:
  the editor stops, the installed mark goes, and the Apache drop-in is disabled,
  so neither the editor's pages nor its loopback listener stay up. The package
  stays. Activating the plugin again, the host converger runs the installer,
  which puts it all back.
- **Uninstalling** has root run the plugin's declared `host_remover`,
  `provisioning/remove_office_editor.sh`, which runs `office-editor-ctl remove`: off, then
  the editor's packages (`coolwsd` and the `collaboraoffice*` engine), the apt
  source and key, what the purge leaves (`/etc/coolwsd` with the editor's
  signing key, `/opt/cool`, the `cool` user), the drop-ins, the cron job, `/etc/joinery/office_editor`, the
  start watch and the control command itself. If it leaves something the
  plugin's folder stays, and **Run removal again** on the Plugins page finishes it.
- **A site removal** (`remove_account.sh`) runs the same remover when
  the control command is on the server, and does nothing when it is not, so the
  editor leaves the server with the site.
- A container site has none of it, so all three are no-ops there.

Moving to a paid licence later swaps the package in step 2 and drops home mode
in step 3; nothing else changes. Never put the vendor's name in a product or
feature name.

## Tests

- `plugins/office_editor/tests/office_editor_wopi_test.php` (`db`): token,
  listener, proof, permissions and level asked per request, quota, conflicts,
  one version per span (two people, exit save, a sync upload inside a span),
  and a blank document, spreadsheet and presentation made through
  `office_editor_create`.
- `plugins/office_editor/tests/office_editor_live_test.php` (`live`, on a
  server where the installer ran; skips elsewhere): a three-page document
  loaded through the real signed WOPI path, edited and saved over the editor's
  websocket protocol — new version, the word in the file, page count unchanged
  — a blank presentation given a second slide and saved, and the capacity limit (an 11th document refused as busy, joining one
  already open allowed).
- `tests/functional/drive/openers_test.php` (`db`): the Drive hook itself.
- `tests/unit/drive_opener_offers_test.php` (`safe`): the opener offers a
  feature outside Drive reads (`DriveHelper::opener_offers()`).
