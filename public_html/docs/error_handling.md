# Error Handling and Problem Reports

How an error becomes something a person can report, and how the report leaves the
site without carrying anything private.

## The error handler

`ErrorManager` (`includes/ErrorHandler.php`) is the uncaught-exception handler for every
request. For each error it:

1. **records it** through two loggers: `DatabaseErrorLogger` saves an
   `err_general_errors` row (`GeneralError::logError()`), and `FileErrorLogger` writes
   one JSON line to `logs/error.log`. An exception marked `NoLog` is an expected
   refusal: it is not recorded, and its page offers nothing to report;
2. **renders the response** for the kind of request, with one handler each
   (`includes/ErrorClasses.php`):

| Request | Handler | Response |
|---|---|---|
| Web page | `WebErrorHandler` | An HTML error page |
| `/admin` page | `AdminErrorHandler` | The admin variant of the page |
| `/api/` | `ApiErrorHandler` | The `/api/v1` error envelope (`docs/api.md`) |
| AJAX (`/ajax/`, JSON requests) | `AjaxErrorHandler` | `{success: false, error: {message, type}}` |
| Command line | `CliErrorHandler` | Message, file, line and trace on stderr |

Recording comes first, so the response can refer to the row it was saved as.

**What a record holds.** The kind of error, its file and line, the stack without
arguments, and names: the session's keys, the request's field names and the names a
query's values were bound under (`BaseException::namesOf()`), never a value, since a
mailed code or a person's name is on no list of secrets. The address keeps its path and
the names in its query, with every value but a plain number as `…`
(`GuardedPdo::addressShown()`, which every log line that names an address uses). The
message passes through `LogRedactor::text()`, in the row, in the log line and in the
grouping hash. `SystemBase::set()` with a field the model lacks logs the name, the
value's type and the line that set it; the record API passes such a name over.

**The status** comes from one rule for every handler (`ErrorStatus::of()`). A request
the server refused answers 4xx; only a fault answers 500:

| Exception | Status |
|---|---|
| `LogicRefusal`: a `LogicResult::error` with nothing else to show, thrown by `process_logic()` | 422, the status `/api/v1` gives the same result |
| `ValidationException` | 400 |
| `AuthenticationException` | 401 |
| `AuthorizationException`, `SystemAuthenticationError` | 403 |
| Any other `DisplayableErrorMessage` or `DisplayableErrorMessageNoLog` (an error the user can fix) | 400 |
| Everything else, `DisplayablePermanent*` included | 500 |

`LogicRefusal` is `NoLog`: a stale link or a refused request shows its message and
records nothing.

What a person is told: a `Displayable*` exception's own message, a displayable
`BaseException`'s user message, the raw message (through `LogRedactor::text()`) when the
`show_errors` setting is on, and a generic sentence otherwise. The page never claims that anyone was notified.

An exception that escapes an API action's logic file is caught by `ApiLogicEndpoint`,
recorded the same way (`ErrorReference::log()`), and answered with the same user-safe
message rules. An exception marked `NoLog` is an expected refusal and is not recorded.

The API's record endpoints, the management API and app passkey sign-in ask
`ErrorStatus::callerMessage()`: a model's refusal or a displayable error keeps its words, a
value the database refused (SQLSTATE class 22 or 23) gets one fixed sentence, and `null`
means a fault, which is thrown on. PostgreSQL's own text quotes the stored row
("Failing row contains ..."), so it is never the answer.

A fatal error (out of memory, a parse error) reaches the handler from PHP's shutdown,
and is recorded and rendered the same way. The handler does not exit there, so shutdown
functions registered after it still run; PHP ends the process with status 255.

### Warnings, notices and deprecations

A PHP warning or notice does not stop the code, so `ErrorManager::handleWarning()` only
records it and lets PHP write it to `logs/error.log` as usual. `ErrorReference::logWarning()`
saves it as an `err_general_errors` row with `err_level` `Warning` and passes it to
automatic problem reports like any other fault. It is never the request's error
reference: the page went on. To keep a warning on every request from filling the table,
a place (file and line) is saved once per process and at most once an hour. A warning
silenced with `@`, or raised inside an open database transaction, is not saved.

A deprecation (code a later PHP version will refuse) is saved the same way, with
`err_level` `Deprecated`, and never goes to a problem report: it is the code's to fix
before that PHP arrives, not a fault on the site. One that PHP raises inside an
installed library (a file under a `vendor` folder) is not saved, since only a newer
library changes it; one a library raises itself is about our call, and is.

### Scheduled tasks

`utils/process_scheduled_tasks.php` records a task that throws, returns `error`, or
ends the process, on the task's row and as an error (`ErrorReference::log()`), so it
reaches automatic reports. It records only when the task starts failing or fails
differently from its last run; a task failing the same way every minute is already on
record. A task's own failure is recorded at its file, so each task is its own report.

## Error references

A recorded error has a reference: its `err_general_errors` row id and a grouping hash.
`ErrorReference` (in `includes/ErrorHandler.php`, beside the classes that record errors) holds the reference for the request and
builds everything that points at it.

**The grouping hash** is the same for the same fault on any site: the error code, the
message with its digits folded to `N`, and the file and line relative to `public_html`.
Every part is stored on the row, so a hash computed later from the row
(`ErrorReference::hashForRow()`) matches the one computed when the error was thrown.

**Where the reference appears:**

| Surface | What carries it |
|---|---|
| Web and admin error pages | A **Report this problem** button and an "Error reference: N" line |
| `/api/v1` error envelopes | `error_ref: {id, hash, report_url}` (`api_error()`, a logic action's error, `ApiErrorHandler`) |
| AJAX error envelopes | The same `error_ref` |
| Page JavaScript | `err.errorRef` on a rejected `joineryApi` call; `joineryApi.reportLink(err)` makes the link |
| Error flash messages | A **Report a problem** link after every `MESSAGE_ERROR` alert; `DisplayMessage::$error_ref` names the row when there is one |
| The 404 page | A **Report a problem** button beside Contact Support |

Report links are shown to signed-in members only. A guest cannot send a report, so a
link would lead only to a sign-in page. An error with no recorded row (a flash message,
a 404) links with the page and the message the member saw instead of a row id.

**A page script's notice helper** takes the rejected error as a second argument and
appends `joineryApi.reportLink(err)` when it returns an element, keeping the notice up
long enough to reach the link. `drive.js`, `vault-manager.js`, `messenger.js`,
`mailbox_reader.js` and the calendar page do this.

## Problem reports

`/report_problem` (`views/report_problem.php`, `logic/report_problem_logic.php`) is where
the links lead. A guest is sent to sign in and brought back. An administrator (permission
5 and up) is sent to `/admin/admin_report_problem`, the same page in the admin chrome,
carrying `ref`, `from` and `msg`; both pages draw their body from
`includes/report_problem_form.php`.

The page shows, top to bottom:

1. **Where the report goes**: the host of the `upgrade_source` setting, the site this
   software is upgraded from. When the operator has switched sending off, it says the
   report stays on this site.
2. **The form**: a description (required, up to 5,000 characters) and an optional
   screenshot (PNG, JPEG, WebP or GIF, up to 5 MB). A line above the description asks for
   the steps, what was expected and what happened, the page, and how often it happens.
   When the page was opened with no error (`ref` and `msg` both empty), the form first
   asks whether this is **a problem** or **a suggestion**, an idea for the software's
   maker (`kind`; `/report_problem?kind=suggestion` opens with it chosen). A suggestion's
   bundle says `kind: suggestion` and carries no `error` and no `recent_errors` section.
3. **What will be sent**: the bundle, built live for this member and this error, shown in
   full. The reporter reads what leaves before deciding to send it.

The form posts to the `report_problem_submit` API action (browser session only), which
rebuilds the bundle from the same inputs, saves it with the description and image in
`prr_problem_reports` (`ProblemReport`), and tries one send at once. A member may send at
most ten reports an hour.

### What a report contains

`ProblemReportBundle` (`includes/ProblemReportBundle.php`) is an explicit list of named sections
with fixed shapes. There is no free-form dump.

| Section | Contents | In whose report |
|---|---|---|
| Site | Host, platform version, schema version, theme, days since install | Everyone's |
| Request | The path where it happened, with query values masked except plain numbers; web, admin or API; whether in the app; browser, OS and time zone | Everyone's |
| Who is reporting | User id, permission level, whether an administrator is acting as this user | Everyone's |
| Error | The recorded row's kind, code, file and line, message, the first five stack frames with their arguments dropped, the hash, the time, and how many errors at the same place in seven days. With no row, the message the member saw | Everyone's |
| Recent errors | Up to 40 PHP error lines from `logs/error.log`, newest first | Operators' only |
| Runtime | PHP, PostgreSQL, OS and web server versions; whether the agent is installed and connected | Operators' only |
| Plugins | Every installed plugin, its version, and whether it is active | Operators' only |
| Settings | Names of the settings changed from their defaults (never a value); how many credentials are set; how many sealed secrets exist and how many no longer open | Operators' only |
| Health | Disk free, memory used, load, minutes since scheduled tasks last ran | Operators' only |

The site-wide sections go only into a report from an operator (permission 9, the level
that reads the error log). Any member may report, and the reporter reads every line of
the bundle, so a member's report must not show them other members' errors or the site's
configuration. For the same reason a member can attach only an error recorded on their
own account; a reference to anyone else's error is dropped and the report falls back to
the message they saw.

**Never included:** member names or addresses, email bodies or subjects, file names from
Drive or mail, form submissions, request bodies, session contents, IP addresses, any
setting value, anything under `config/`, anything sealed. Building a bundle opens no
sealed content: settings are compared as stored, never decrypted.

**Masking.** Every text value passes through `LogRedactor::text()` and has the site's own
directory stripped from paths. `LogRedactor` (`includes/LogRedactor.php`) is the PHP copy
of the agent's `redact` package, rule for rule: credential values by name and shape
(headers and quoted JSON included), URL passwords, bearer tokens, keys with a provider's
prefix, every query value in a page address but a plain number, the values a database
error quotes, the personal half of email addresses (`<email>@domain`), IP literals
(`<ip>`) and opaque tokens (`<token>`). It masks shapes, so a name inside an exception
message passes; that is why the reporter sees everything first.
`tests/unit/fixtures/redaction_cases.json` holds the cases both languages are tested on;
the agent keeps a copy, and `tests/unit/agent_redactor_parity_test.php` holds the copy and
the key list equal.
`SmSecretRedactor` (server manager) masks with `LogRedactor::secrets()`.

### Sending

`ProblemReport::send()` posts the bundle, description and image as multipart form data to
`/api/v1/action/bug_reports/report_submit` on the site that supports this one
(`ProblemReport::destinationUrl()`: `support_url`, or `upgrade_source` when that is blank)
through `SafeHttpClient` (no redirects, 20 s, 64 KiB answer). The receiving end is the `bug_reports` plugin
([its overview](../plugins/bug_reports/docs/overview.md)).

| Status | Meaning |
|---|---|
| `queued` | Saved, not sent yet |
| `sent` | The receiving site accepted it; its report id is kept |
| `failed` | A try did not succeed; the reason is kept |
| `kept` | Sending is switched off; the report stays on this site |

The hourly `ProblemReportSend` task retries `queued` and `failed` reports, up to five
tries in all, and sends automatic reports and their counts. **System › Problem Reports** (`/admin/admin_problem_reports`, permission 9)
lists every report with its status and reason (automatic ones with how often the error
happened), opens one to its full bundle, and has a
**Send now** button for one that has not gone through.

### Hearing back

With a person's report the receiving site answers a `status_token`, kept as
`prr_remote_token`. Each hour the same task asks it how those reports stand
(`ProblemReport::askStatus()`: a POST of up to 50 `{id, token}` pairs to
`bug_reports/report_status`, ten questions a pass at most), for reports that are sent, hold
a token, went to the current receiving site, are under a year old and are not yet fixed
or closed. The answer is kept on the row: `prr_remote_state` (`open`, `tracked`, `fixed`
or `closed`) and, when a release carried the fix, `prr_fixed_in`. System › Problem Reports
shows it as **Their answer**. An upgrade source that does not answer the question
changes nothing.

**Fixed, with no version yet.** A fix is finished before the release that carries it, so
the first `fixed` usually names no version, and the release writes it afterwards. Such a
report keeps being asked about: once a day (`VERSION_ASK_HOURS`), for seven days
(`VERSION_WAIT_DAYS`) from the first `fixed` answer (`prr_fixed_heard_time`;
`prr_fixed_asked_time` is the last asking). When the version arrives it is kept and the
asking ends. A report that gets none in that time, one settled by hand at the receiving
site, stays `fixed` with no version, reads **Settled**, and is not asked about again. Any
other answer in between empties both times, so a report taken up again and fixed later
starts seven days of its own.

**Telling the member.** When a report is `fixed` in a named version and this site runs
that version or a later one, its reporter gets one notification, "The problem you
reported on DATE is fixed" (`ProblemReport::tellFixed()`, signal `problem_report.fixed`,
`prr_reporter_told_time`). Until the site is upgraded nothing is said, since the member
would still meet the problem. A report settled with no version named tells nobody.
Automatic reports have no reporter and are never asked about.

### Automatic reports

With `problem_reports_auto_send` on (and sending on), the site reports unexpected errors
itself. `ErrorReference::recorded()` runs after every recorded error on both paths and
calls `ProblemReport::noteError()`, which:

- skips errors that are people meeting a wall rather than bugs: a message marked safe to
  show (the `Displayable*` family, a displayable `BaseException`), a permission refusal,
  a sign-in requirement, a validation failure (`ProblemReport::isUnexpected()`);
- skips errors a test caused (`ProblemReport::fromTest()`): any error in a process that
  loaded the test harness (a suite, or the deploy tier during an upgrade), and any error
  in a request carrying `X-Joinery-Test` that came from this machine (the loopback or the
  server's own address). `harness_request()` sends that header on every request. The
  error is still recorded; it is the test's to report;
- works out the fault's key, `ProblemReportBundle::fingerprint()`: the error's kind, the
  file it was thrown in, and the files and function names of its first five stack frames,
  with line numbers dropped. With no frames, the message with numbers, quoted text and
  long hex runs blanked stands in;
- keeps **one automatic report per fault and version**, adding 1 to its count
  (`prr_occurrences`) on every recurrence, and starts at most 50 new ones a day;
- never sends from the failing request and never throws. While the process holds sealed
  content it only counts, since a new report's text is a long write the sealed-content
  guard refuses.

The hourly `ProblemReportSend` task sends a new automatic report, then sends it again
whenever it has counted recurrences the receiver has not heard; each send carries
`occurrences`, the recurrences since the last one (`prr_occurrences_sent` records what
was heard).

Nobody reads an automatic report before it goes, so it carries less than an operator's
(`ProblemReportBundle::automatic()`): site, runtime, plugins, settings and health as
usual; the request with its path masked to its shape (a segment that is not a number or a
lowercase word becomes `…`) and no time zone; the error from its recorded row plus the
exception class, with quoted text in the message masked. No reporter section and no log
lines. It is built from the saved row, so an error recorded while sealed content was open
carries only the row's withheld reference.

### Settings

| Setting | Default | Meaning |
|---|---|---|
| `problem_reports_send` | on | Send reports to the support desk (`support_url`), or to the upgrade source when that is blank. Off keeps them on this site. |
| `problem_reports_auto_send` | off | Report unexpected errors automatically, with no one reviewing the report first. Needs sending on. |
| `problem_reports_retention_days` | 90 | Days to keep reports and their images; the daily retention sweep deletes older ones. 0 keeps them. |

Both are under **Settings › Problem reports**. **Report a problem** is in the admin header's
**Help** menu, for administrators; the member menu has none. Members reach `/report_problem` from the
report links on error pages, error messages and the 404 page.
