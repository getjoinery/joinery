# Tracking

Some things on a site need following until they are done: an error a site reported, an incident on a node. Other parts of the site are good at following work: a card on a board. Tracking is the core meeting point between the two, so neither names the other. A plugin that has things to follow registers as a **source**; a plugin that can follow them registers as a **tracker**. A site with a source and no tracker simply offers no button.

Class: `Tracking` (`includes/Tracking.php`). Links: `TrackingLink` / `trl_tracking_links` (`data/tracking_links_class.php`). Tests: `tests/unit/tracking_test.php`.

## The two roles

| | Source | Tracker |
|---|---|---|
| Has | Things that may need following | A place work is followed |
| Offers | Each thing as a title, text, a link and a **ticket** | A page that starts following a ticket, and the word "finished" |
| First ones | `bug_reports.fault`, `bug_reports.report` (Bug Reports), `server_manager.incident` (Server Manager) | `boards.card` (Boards) |

A ticket is a source key and a ref. The ref means something only to the source that issued it (a fault's group key, an incident's id); a tracker stores it and hands it back, and never learns what it is.

Tracking defines no meaning. Only the source decides what "finished" does to its ticket, and only the tracker decides what "finished" is (for a card, its done tick). Tracking never judges access either: every callable that shows something receives the session and answers for that viewer.

## Registering

Both are registered from the plugin's bootstrap file, as a header notice is. Keys are `plugin.thing`, lowercase.

```php
Tracking::source('bug_reports.fault', array(
    'label'          => 'Problem reports from sites',
    'count'          => fn($session) => array(...),          // what waits, for the header line
    'items'          => fn($session, int $limit) => array(...), // the inbox's rows
    'describe'       => fn(string $ref, $session) => array(...) /* or null */,
    'triage_options' => array('resolved' => 'Resolve', ...),
    'triage'         => fn(string $ref, string $do, $session) => ...,
    'linked'         => fn(string $ref, array $link) => ...,
    'finished'       => fn(string $ref, array $link) => ...,
    'reopened'       => fn(string $ref, array $link) => ...,
    'released'       => fn(string $ref, array $link) => ...,
    'dropped'        => fn(string $ref, array $link) => ...,
));

Tracking::tracker('boards.card', array(
    'label'    => 'Make a card',
    'start'    => fn(string $source, string $ref) => '/profile/boards/track?...',
    'describe' => fn(string $ref, $session) => array('label' => 'Card 412, in Building', 'url' => '...') /* or null */,
    'note'     => fn(string $ref, string $text) => ...,
    'released' => fn(string $ref, string $detail) => ...,
));
```

Every source entry but `label` is optional. The full shape of each entry is in the class's header comment. A callable that throws is logged (`[Tracking]`) and skipped, and the caller's own action stands: a card still moves when a source could not react.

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
| `released` | A release named the tracked thing; `$link['detail']` is the version | Records the version the fix shipped in |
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

## Links

One row per ticket: `trl_source`, `trl_source_ref`, `trl_tracker`, `trl_tracker_ref`, `trl_state` (`open` or `done`), `trl_detail` (the release version), who linked it and when. A ticket is followed in one place at a time: linking an open ticket again is refused, and linking one whose link is done replaces the link. `dropped` and `unlink` remove links and tell the source only for open ones.

## The inbox

**Needs You** (`/admin/admin_tracking`) lists every source's `items` in one list, newest first, each with the trackers' buttons and the source's own triage choices. It shows a viewer only what each source returns for them.
