# Tracking

Some things on a site need following until they are done: an error a site reported, an incident on a node. Other parts of the site are good at following work: a card on a board. Tracking is the core meeting point between the two, so neither names the other. A plugin that has things to follow registers as a **source**; a plugin that can follow them registers as a **tracker**. A site with a source and no tracker simply offers no button.

Class: `Tracking` (`includes/Tracking.php`). Links: `TrackingLink` / `trl_tracking_links` (`data/tracking_links_class.php`). Tests: `tests/unit/tracking_test.php`.

## The two roles

| | Source | Tracker |
|---|---|---|
| Has | Things that may need following | A place work is followed |
| Offers | Each thing as a title, text, a link and a **ticket** | A page that starts following a ticket, and the word "finished" |
| First ones | `core.fork_security`, `core.restored_packages` (core), `bug_reports.fault`, `bug_reports.report` (Bug Reports), `server_manager.incident` (Server Manager) | `boards.card` (Boards) |

A ticket is a source key and a ref. The ref means something only to the source that issued it (a fault's group key, an incident's id); a tracker stores it and hands it back, and never learns what it is.

Tracking defines no meaning. Only the source decides what "finished" does to its ticket, and only the tracker decides what "finished" is (for a card, its done tick). Tracking never judges access either: every callable that shows something receives the session and answers for that viewer.

## Registering

Each is a class the plugin declares in its `plugin.json`. Keys are `plugin.thing`, lowercase.

```json
"contracts": {
    "tracking_source":  [ { "key": "bug_reports.fault", "class": "BugReportFaultSource" } ],
    "tracking_tracker": [ { "key": "boards.card", "class": "BoardsCardTracker" } ]
}
```

A source class implements `TrackingSource` (`includes/TrackingSource.php`) and a tracker class `TrackingTracker` (`includes/TrackingTracker.php`). Each takes no constructor arguments, and `key()` answers the declared key.

Core's own sources are not declared: they are listed in `Tracking::CORE_SOURCES` (key => class) and read before the declared ones. `contracts.json` reserves their keys under `tracking_source`, so a plugin that declares one is refused when it is switched on. `core.fork_security` (`ForkSecurityTrackingSource`) is the security fixes this site's local forks lack: one ticket a fix of a fork in use (ref `plugin/store/1.4.2`), shown to whoever may open the Plugins page (`config:read`). It offers no triage choice. A ticket ends when the copy's manifest lists the fix, when the plugin is switched off, or when Updates from Joinery is turned on; following one on a card takes it out of the inbox while the card is open. It reads what the site recorded within the last hour (`ForkSecurity::recorded()`) and shows what of that still stands (`ForkSecurity::standing()`), so the header line asks nothing of the upgrade source. `core.restored_packages` (`RestoredPackagesTrackingSource`) is the plugins and themes a restore kept out of its backup: one ticket a package (ref `plugin/store`), shown to the same people, with no triage choice; it ends when the owner has answered on the Plugins or Themes page ([Backups](backups.md#plugins-and-themes-of-your-own)).

```php
class BugReportFaultSource implements TrackingSource {
    public function key(): string { return 'bug_reports.fault'; }
    public function label(): string { return 'Problem reports from sites'; }
    public function count($session): ?array { ... }               // what waits, for the header line; null to add nothing
    public function items($session, int $limit): array { ... }    // the inbox's rows
    public function describe(string $ref, $session): ?array { ... }
    public function triageOptions(): array { return array('resolved' => 'Resolve'); }   // empty: the inbox offers none
    public function triage(string $ref, string $do, $session): void { ... }
    public function on(string $event, string $ref, array $link): void { ... }   // linked, finished, reopened, released, dropped
}

class BoardsCardTracker implements TrackingTracker {
    public function key(): string { return 'boards.card'; }
    public function label(): string { return 'Make a card'; }
    public function start(string $source, string $ref): string { return '/profile/boards/track?...'; }
    public function describe(string $ref, $session): ?array { ... }   // label, url; or null
    public function note(string $ref, string $text): void { ... }
    public function released(string $ref, string $detail): void { ... }
    public function finished_before(string $time): array { ... }   // refs a release made then ships
}
```

`on()`, `note()`, `released()` and `finished_before()` may be called with no one signed in (a scheduled task, a report arriving). A method that throws is logged (`[Tracking]`) and skipped, and the caller's own action stands: a card still moves when a source could not react.

A test stands a made-up source or tracker up in code: `Tracking::add($object)`, or `Tracking::source($key, $spec)` and `Tracking::tracker($key, $spec)` with an array of functions (the shape is in the class's header comment). `Tracking::resetForTests()` forgets everything, core's and the declared ones included; `Tracking::resetForTests(true)` has them read again.

## What a source does

- **`count`** returns `needs_you`, `urgent`, `sentence`, `url`, `link` and `level` (`info`, `warning`, `danger`) for what this viewer may read. Core joins every source's sentence into the one line at the top of each admin page (`Tracking::notice()`, a core `AdminNotices` renderer) and sums `needs_you` beside the **Needs You** menu entry.
- **`items`** returns the rows of the inbox: `ref`, `title`, `detail`, `when`, `url`, `urgent`.
- **`describe`** returns `title`, `text`, `url` and `state` for one ticket, or null when it is gone or the viewer may not read it. A tracker shows this beside the thing it follows, so a card shows the fault itself only to someone allowed to open the fault.
- **`triage`** settles a ticket from the inbox with one of `triage_options`. It refuses a ticket that is being followed, and a viewer who may not write, by throwing `TrackingException`.
- **The events** say what happened where the ticket is followed:

| Event | When | What a source usually does |
|---|---|---|
| `linked` | A ticket starts being followed | Sets it tracked: out of what needs a person |
| `finished` | The tracked thing is finished | Resolves it |
| `reopened` | A finished thing is unfinished again | Sets it tracked again |
| `released` | A release shipped the tracked thing; `$link['detail']` is the version | Records the version the fix shipped in |
| `dropped` | The tracked thing went away unfinished, or the ticket was unlinked | Sets it new again |

A source shows where a ticket is followed with `Tracking::where_html($source, $ref, $session)` ("Followed on Card 412, in Building", linked for a viewer who may open it), offers the trackers' buttons with `Tracking::start_links($source, $ref)`, stops following with `Tracking::unlink($source, $ref)` (a POST), and adds a line where the ticket is followed with `Tracking::note($source, $ref, $text)`.

## What a tracker does

Its `start` page reads the ticket with `Tracking::describe()`, makes or picks the thing, and calls `Tracking::link($source, $ref, $tracker, $tracker_ref, $user_id)`. From then on it reports:

```php
Tracking::finished('boards.card', (string)$card_id);
Tracking::reopened('boards.card', (string)$card_id);
Tracking::dropped('boards.card', (string)$card_id);        // archived or deleted unfinished
Tracking::released('boards.card', (string)$card_id, '0.8.750');
```

`Tracking::links_of($tracker, $ref)` lists what a thing follows, for showing on it.

## A release tells what it finished

A release ships what a tracker held finished when the release was published. `Tracking::release_finished($tracker, $version, $time)` asks the tracker's `finished_before($time)` for those things and calls `Tracking::released()` for each. For a card that is the cards waiting in a Done list, on a board the site's admin named in the setting `boards_release_boards`; nothing names a card anywhere else, so a card dropped on Done by hand ships with the next release whether or not anything was committed for it. Server Manager's hourly **Tell Released Cards** task calls it when the site starts running a newer release, with the publish time the release's own statement carries. The tracker told is the setting `server_manager_release_tracker` (`boards.card`; empty tells nobody). See [Server Manager](../plugins/server_manager/docs/overview.md).

## Links

One row per ticket: `trl_source`, `trl_source_ref`, `trl_tracker`, `trl_tracker_ref`, `trl_state` (`open` or `done`), `trl_detail` (the release version), who linked it and when. A ticket is followed in one place at a time: linking an open ticket again is refused, and linking one whose link is done replaces the link. `dropped` and `unlink` remove links and tell the source only for open ones.

## The inbox

**Needs You** (`/admin/admin_tracking`) lists every source's `items` in one list, newest first, each with the trackers' buttons and the source's own triage choices. It shows a viewer only what each source returns for them.
