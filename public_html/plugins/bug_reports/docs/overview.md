# Bug Reports plugin

Receives problem reports from the sites this one supports. Install it only on a site
others report to: getjoinery.com for customer sites, and dev for our own fleet.

A member on any Joinery site can press **Report this problem** on an error page or an
error message. Their site builds a report, shows them all of it, and sends it to its
support desk (`support_url`), or to its `upgrade_source` when that is blank (core: the `ProblemReport` model, see
[docs/error_handling.md](../../../docs/error_handling.md)). This plugin is the other
end: it files each report, checks that the sender is a Joinery site, groups the same
error across sites, and shows the reports to administrators.

A site whose operator turns on `problem_reports_auto_send` also reports unexpected errors
on its own. Those arrive with `scope: automatic`, no description, and an `occurrences`
count; the same fault from the same site and version is filed once and its count grows.

## Intake

`POST /api/v1/action/bug_reports/report_submit`, multipart form data:

| Field | Contents |
|---|---|
| `bundle` | The report as JSON, at most 256 KiB. Must be an object whose `site` section names a `host` and a `version`. Its `kind` is `problem` (also what a missing or unknown kind means) or `suggestion`. |
| `comment` | The reporter's words, at most 5,000 characters. Required unless the bundle's `scope` is `automatic`. |
| `image` | Optional. PNG, JPEG, WebP or GIF, at most 5 MB, judged by its bytes. |

The action is sessionless (`requires_session => false`): the sending site has no
account here. It answers `{"report_id": N}`, which the sender keeps, and for a person's
report a random `status_token` (`rbr_status_token`).

**How a report stands.** `POST /api/v1/action/bug_reports/report_status`, also sessionless
and counted in the same rate bucket, takes `reports`: a JSON list of up to 50
`{"id": N, "token": "..."}` pairs. For each pair whose token is the stored one it answers
`{id, state, fixed_in}` (`ReceivedBugReport::statuses()`): `open` (new or snoozed),
`tracked`, `fixed` (resolved; `fixed_in` is the version when a release carried the fix)
or `closed` (ignored). A wrong token, an unknown id and a report with no token are left
out of the answer alike, so it never says which ids exist. The sending site asks hourly
and tells its member once it runs the fixed version
([Error Handling](../../../docs/error_handling.md)). Between a fix being finished and the
release that carries it the answer is `fixed` with no `fixed_in`; the sending site asks
again daily for seven days to hear the version.

In order, `BugReportIntake::receive()`:

1. **Rate limit.** Its own bucket, `bug_reports_rate_limit_requests` reports per hour
   per network (default 60; an IPv4 address, an IPv6 /64), on top of the general API bucket. Over it: 429, nothing
   stored.
2. **Shape.** The bundle must parse as a JSON object naming a host and a version, or
   the request is refused with 422.
3. **Callback.** Each report carries a one-time code (`nonce`) its site issued for it.
   `https://{claimed host}/api/v1/action/support_origin_confirm` is asked about the code
   through `SafeHttpClient` (5 s, no redirects, private addresses refused). The site
   confirms a code it issued in the last five minutes, once, naming the host it issued it
   for and the release it runs, and says nothing about itself to any other question. A
   report with no code is unverified, and no site is asked. The verdict is stored on the
   row:

   | Verdict | Meaning |
   |---|---|
   | `verified` | The site confirmed that it sent the report, and runs the release it claims. |
   | `version_mismatch` | The site confirmed that it sent the report, but runs another release than it claims. |
   | `unverified` | Not confirmed: no code, refused, timed out, a private address, a code the site does not know or issued for another host. A site behind an IP allowlist lands here too. |

   A report is stored whatever the verdict, except that an `unverified` report from a
   network (an IPv4 address, an IPv6 /64: `rbr_sender_network`) that already sent three
   unverified reports in the hour is refused with 429. Reports this site's own support
   desk files are not counted: it has confirmed the site itself.
4. **Same fault, already filed.** Every report with an error gets a fingerprint, computed
   here from its error section (`ProblemReportBundle::fingerprint()`: kind, the file it
   was thrown in, and the files and functions of its stack frames, line numbers dropped).
   An automatic report whose fingerprint, host and version match a stored automatic
   report of the same standing (both confirmed by the site, `verified` or
   `version_mismatch`, or both `unverified`) is not stored again: its `occurrences` (1 to 1,000,000; 1 when missing) are
   added to that report in one UPDATE, last-seen moves, a resolved report becomes `new`
   (snoozed and ignored ones stay as they are), and the answer is that report's id. No
   email. A member's report is always stored, and always `new`. A new automatic report
   of a snoozed fault is stored `snoozed` until the same time, and of an ignored fault
   `ignored`, unless it comes from a version newer than the ignore covers: then every
   report of the fault becomes `new`, this one too.
5. **Image.** Kept privately (`BugReportIntake::FILE_SOURCE`, listed under `contracts.file_source` in `plugin.json`) when it passes the size
   and type checks and the disk has room for it beside its reserve
   (`FileUpload::space_refusal()`). A refused image never refuses the report; the row says why it was
   not kept.
6. **Save and notify.** The row is saved with the status above. When
   `bug_reports_notify_email` is set, one email goes out for a report saved `new` whose
   fault was not reported in the last day, carrying only the host, version, error kind
   and place.

Everything in a report came from another machine. It is stored as text, escaped on
display, and never executed, resolved or used as a path. The claimed host is used for
the callback only.

## Admin pages

- **Bug Reports** (`/plugins/bug_reports/admin/admin_bug_reports`, permission 9). Grouped
  by fingerprint by default (reports filed before fingerprints group by their error
  hash): how many sites and reports, **times seen** (the sum of the counts), how many
  need you, the newest version seen, when first and last seen, and how the fault stands.
  Its tabs are an incident list's: **Needs you**, **Tracked**, **Snoozed**, **Resolved**,
  **Ignored** and **All**. Tick faults and apply one choice to every report of each:
  - **Resolve**: dealt with. A recurrence needs you again.
  - **Ignore**: a fault to live with. Its reports keep counting but stay quiet while it
    recurs on the versions already reported (the newest of them is kept as
    `rbr_ignored_through`); the first report from a newer version makes it `new`.
  - **Snooze** for 4 hours, 1 day, 3 days or 1 week: back in Needs you when it ends.
  - **Reopen**: back in Needs you now.

  A fault can instead be **followed to done** wherever the site follows work (a card,
  where Boards is on): each fault has the trackers' buttons. A fault being followed is
  **Tracked**: it shows where, takes no triage choice, and offers **Unlink**.

  Reports with no recorded error are each their own and are triaged on their pages.
  A **suggestion** (a person's report whose bundle says `kind: suggestion`) is one of these whatever error section came with it: it is filed with no error, belongs to no fault, and its title, its page and the list of every report say it is a suggestion. An automatic report is never one.
  **Every report** lists them singly with their counts and filters by host, version,
  verdict, status and group.
- **One report** (`/plugins/bug_reports/admin/admin_bug_report`). Who sent it (a member, or the site
  automatically), times seen and when last, the member's words, the image, the verdict
  and its reason, and every bundle section. **Resolve**, **Ignore**, **Reopen** and
  **Snooze** apply to every report of its fault (to this report alone when it recorded
  no error).

## Following a fault to done

`BugReportTracking` registers received reports with core's Tracking
([Tracking](../../../docs/tracking.md)) as two sources: `bug_reports.fault` (every report
of one error, by its group key) and `bug_reports.report` (one report that recorded no
error, by its id). Through it the admin header's one line says how many reports need you
(`new`, or out of a snooze) to admins who may read them, and the Needs You inbox lists
them.

| Where it is followed | What happens to the fault |
|---|---|
| Linked | `tracked`: out of Needs you. New reports of it are filed `tracked` and keep counting; a member's own words are added where it is followed |
| Finished | `resolved` |
| A release names it | `resolved`, with the release's version in `rbr_fixed_in` |
| Reopened | `tracked` again |
| Let go unfinished, or unlinked | `new` |

**Fixed in a version.** A fault resolved by a release stays quiet for sites that do not
have the fix yet: a report from a version older than `rbr_fixed_in` adds to the count and
is filed `resolved`. A report from that version or newer makes the fault `new`, and where
it was followed is told the fix did not hold.

## Data

`rbr_received_bug_reports` (`ReceivedBugReport`): received time, sender address (the one
personal datum kept, for abuse handling), claimed host and version, verdict and reason,
error hash, fingerprint, kind, place and message, comment, bundle, image, whether it
came automatically, whether it is a problem or a suggestion (`rbr_kind`), the token its sender asks about it with (`rbr_status_token`), times seen and when last, and status (`new | snoozed | resolved |
ignored | tracked`) with who resolved it and when, the end of a snooze, the version an
ignore covers, and the version its fix shipped in (`rbr_fixed_in`).

Resolved reports older than `bug_reports_retention_days` (default 365) are deleted with
their images by the daily retention sweep. Others are kept.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| `bug_reports_rate_limit_requests` | 60 | Reports accepted per hour from one address. |
| `bug_reports_notify_email` | empty | Address for the new-error email; empty sends none. |
| `bug_reports_retention_days` | 365 | Days to keep resolved reports; 0 keeps them. |
