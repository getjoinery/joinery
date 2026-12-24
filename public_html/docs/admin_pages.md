# Admin Pages

Reference for building admin interface pages on the Joinery platform. Admin pages follow the logic/view split: business logic lives in `/adm/logic/admin_*_logic.php` and returns a `LogicResult`; presentation lives in `/adm/admin_*.php` and renders through `AdminPage`.

The canonical reference implementation is `/adm/admin_user.php` and `/adm/logic/admin_user_logic.php`.

## Table of Contents

1. [Core Principles](#core-principles)
2. [File Structure & Naming](#file-structure--naming)
3. [Logic File Pattern](#logic-file-pattern)
4. [View File Pattern](#view-file-pattern)
5. [Common Patterns by Page Type](#common-patterns-by-page-type)
6. [Advanced Patterns](#advanced-patterns)
7. [Layout & CSS Rules](#layout--css-rules)
8. [Best Practices](#best-practices)
9. [Troubleshooting](#troubleshooting)
10. [Testing Checklist](#testing-checklist)

## Core Principles

1. **Separation of concerns** — business logic in `/adm/logic/`, presentation in `/adm/`.
2. **LogicResult pattern** — logic functions return a `LogicResult` (`render`, `redirect`, or `error`).
3. **`process_logic()` in views** — views wrap the logic call so redirects and errors are handled centrally.
4. **POST → redirect** — admin actions always redirect after POST; messages flow via session, never via query strings.
5. **No `.php` in URLs** — all admin URLs are served through the front controller; the `.php` extension breaks routing.
6. **The page declares who may open it** — its first line after `<?php` is a header, `/** @joinery-admin class=personal */` (its class's read level) or `/** @joinery-admin level=8 */`. The router checks it before any page code runs; a page without one needs 10. See [Permissions](permissions.md#pages).

See [Logic Architecture](logic_architecture.md) for the broader pattern.

## File Structure & Naming

```
/adm/
  ├── admin_user.php                  # View — display only
  └── logic/
      └── admin_user_logic.php        # Business logic
```

Logic files always live in `/adm/logic/` (no subdirectories). Plugin admin pages mirror this in `/plugins/{plugin}/admin/logic/`.

### Naming Conventions

| Page Type      | View                      | Logic                              |
|----------------|---------------------------|-------------------------------------|
| List page      | `admin_users.php`         | `admin_users_logic.php`             |
| Detail page    | `admin_user.php`          | `admin_user_logic.php`              |
| Edit form      | `admin_user_edit.php`     | `admin_user_edit_logic.php`         |
| Delete action  | `admin_user_delete.php`   | `admin_user_delete_logic.php`       |
| Other actions  | `admin_user_{action}.php` | `admin_user_{action}_logic.php`     |

## Logic File Pattern

### Complete Template

```php
<?php
// Logic files require PathHelper directly. Views get it from serve.php's front
// controller, but logic files are included by views — by the time PHP parses
// the require below, PathHelper is already loaded — but keep this for
// defensive consistency with the rest of the codebase.
require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_page_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('includes/Pager.php'));
    require_once(PathHelper::getIncludePath('data/users_class.php'));

    // Globalvars, SessionControl, DbConnector, ThemeHelper, PluginHelper are
    // always pre-loaded — never require them.
    $settings = Globalvars::get_instance();
    $session = SessionControl::get_instance();

    // Who may open the page is its header (Core Principles 6); the router
    // has checked it before this runs.
    $session->set_return();

    $page_vars = array();
    $page_vars['settings'] = $settings;
    $page_vars['session'] = $session;

    // Process actions BEFORE loading display data.
    if (isset($input['action'])) {
        $action = $input['action'] ?? null;
        switch ($action) {
            case 'delete':
                $item = new Item($input['item_id'], TRUE);
                $item->soft_delete();
                return LogicResult::redirect('/admin/admin_items');

            case 'save':
                $item = new Item($input['item_id'] ?? NULL);
                $item->set('field_name', $input['field_name']);
                $item->prepare();
                $item->save();
                return LogicResult::redirect('/admin/admin_item?item_id=' . $item->key);
        }
    }

    // Load data for display.
    $items = new MultiItem(
        array('deleted' => false),
        array('item_id' => 'DESC'),
        30, 0
    );
    $numrecords = $items->count_all();
    $items->load();

    $page_vars['items'] = $items;
    $page_vars['numrecords'] = $numrecords;

    return LogicResult::render($page_vars);
}
?>
```

### Section Notes

- **Who may open the page** is the view's header, not the logic (Core Principles 6). The levels and their names are in `permissions.md`.
- **Always include `$settings` and `$session`** in `$page_vars`.
- **Process actions before loading data** — avoids wasted queries when the path ends in a redirect.
- **Always redirect after POST** — return `LogicResult::redirect(...)` so refresh doesn't re-submit.

### Return Types

```php
return LogicResult::render($page_vars);  // Normal display
return LogicResult::redirect('/path');   // After action
return LogicResult::error('Error msg');  // Failure (404, etc.)
```

## View File Pattern

### Complete Template

```php
<?php
/** @joinery-admin class=content */
// PathHelper, Globalvars, SessionControl, DbConnector, ThemeHelper,
// PluginHelper are always pre-loaded — never require them.

require_once(PathHelper::getIncludePath('adm/logic/admin_page_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));

$page_vars = process_logic(admin_page_logic(array_merge($_GET, $_POST)));

$session = $page_vars['session'];
$settings = $page_vars['settings'];
$items = $page_vars['items'];
$numrecords = $page_vars['numrecords'];

$page = new AdminPage();
$page->admin_header(array(
    'menu-id' => 'items-list',
    'page_title' => 'Items',
    'readable_title' => 'Item List',
    'breadcrumbs' => array('All Items' => ''),
    'session' => $session,
));

$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => 30));
$headers = array('Name', 'Date', 'Actions');
$table_options = array('title' => 'Items', 'search_on' => TRUE);

$page->tableheader($headers, $table_options, $pager);
foreach ($items as $item) {
    $row = array();
    array_push($row, $item->get('name'));
    array_push($row, LibraryFunctions::convert_time($item->get('created'), 'UTC', $session->get_timezone()));
    array_push($row, Markup::of('<a href="/admin/admin_item_edit?id=' . (int)$item->key . '">Edit</a>'));
    $page->disprow($row);
}
$page->endtable($pager);

$page->admin_footer();
?>
```

### Table cells are text unless marked as HTML

`disprow()` escapes every cell it is handed, so a stored value goes in as it is:
`$item->get('name')`, never `htmlspecialchars($item->get('name'))` (that would be
escaped twice). A cell that is HTML on purpose (a link, a button, a badge) is wrapped
in `Markup::of(...)` and printed as built; the code that builds it escapes each value
it puts inside:

```php
array_push($row, Markup::of('<a href="/admin/admin_user?usr_user_id=' . (int)$user->key . '">'
    . htmlspecialchars($user->display_name()) . '</a>'));
array_push($row, Markup::of(AdminPage::action_button('Delete', '/admin/admin_item', array(...))));
```

Headers given to `tableheader()` are HTML written by the page. `tests/unit/admin_table_cells_test.php`
fails on a cell written with a tag that is not `Markup`, and on a cell that is only an escaping call.

### Mobile rendering of list tables

Tables rendered through `tableheader()` / `disprow()` adapt to phone-width screens
automatically. Below 767px each row collapses into a stacked card: the first column
becomes the card heading and every other column prints its header beside its value.
This works because `tableheader()` records the header labels and `disprow()` stamps
each cell with a `data-label` attribute and marks the first cell `cell-primary`. The
attributes are inert at desktop width, so the normal columnar table is unchanged.

Pass header strings that read well as standalone labels (e.g. `Email`, `Signup
Date`) — they double as the per-cell labels on mobile. Keep the most identifying
column first so it heads the card.

The card layout is opt-in via the `jy-card-table` wrapper class that the admin theme
adds around core-rendered tables. Hand-rolled `<table class="table">` markup in a
plugin admin page is **not** carded; instead it scrolls horizontally within itself on
mobile, so it never widens the page. Prefer `tableheader()`/`disprow()` for list data
to get the card layout.

### `process_logic()` Behaviour

1. Calls the logic function.
2. If it returns `LogicResult::redirect(...)`, performs the redirect and exits.
3. If it returns `LogicResult::error(...)`, displays the error or throws.
4. Otherwise returns the `$page_vars` array from `LogicResult::render()`.

### `admin_header()` Options

| Option           | Notes                                              |
|------------------|----------------------------------------------------|
| `menu-id`        | For sidebar highlighting                           |
| `page_title`     | Browser `<title>`                                  |
| `readable_title` | Page H1                                            |
| `breadcrumbs`    | `['Label' => '/url', ...]`; empty string = current |
| `session`        | Required                                           |
| `no_page_card`   | Skip the surrounding card wrapper                  |
| `header_action`  | Action button or dropdown HTML                     |

### Admin header notices

Every admin page renders the site-wide notices between the flash messages and
the page content, through one registry: `AdminNotices::render()`. A notice is
one thing an operator must know wherever they are in the admin — the hosting
arrangement (`HostedPlanNotice`), a domain about to lapse
(`ManagedDomainNotice`), mail that has stopped arriving (the mailbox plugin's
`MailboxAttentionNotice`). Core notices are fixed and render first; a plugin
declares its own in its `plugin.json`, naming a public static method that takes
no arguments and returns HTML, or `''` when it has nothing to say:

```json
"contracts": {
  "admin_notice": [
    { "name": "mailbox_attention", "class": "MailboxAttentionNotice", "method": "render" }
  ]
}
```

A count of things that wait for a person to settle them (reports, incidents) is
not its own notice: the plugin registers as a source with `Tracking`, and core
joins every source's sentence into one line. See [Tracking](tracking.md).

A renderer returns HTML, or `''` when it has nothing to say. Two rules keep
the header honest:

- **Read stored facts only.** Renderers run on every admin page load, so a
  notice reads a settings row or a column a task stamped — never a DNS lookup,
  a ping or a probe. The subsystem that learns the fact records it; the notice
  reports it.
- **Silence is the normal state.** A notice that renders on a healthy site
  teaches operators to ignore the header. Render nothing unless there is
  something to do.

A renderer that throws is logged and skipped, so a page never fails to load
because a notice could not decide. Tests: `tests/unit/admin_notices_test.php`.

### The Help menu

Every admin page header carries a **Help** menu for permission 5 and up
(`PublicPageBase::render_help_menu()`, placed by the admin theme's
`top_right_menu()`). It holds **Ask for help**, when a support desk is
reachable, and **Report a problem**, which opens `/admin/admin_report_problem`
from the current page. Each setup wizard step carries an Ask for help button
(`PublicPageBase::render_support_help_slot()`), with the step as its route
(`setup:{key}`). Ask for help opens the Help panel (`assets/js/support_panel.js`),
which asks the support desk of the node named by `support_url`, or of the
upgrade source when `support_url` is blank. Problem reports go to the same node.
The browser only calls this site's own actions —
`support_state`, `support_consent`, `support_send`, `support_poll`,
`support_cancel`, `support_threads`, `support_feedback`, `support_escalate`,
`support_close` —
and `SupportChatClient` sends them on from the server.

- The first question of a thread carries this site's facts
  (`ProblemReportBundle`, built for the asking person's own permission, plus
  the page or step) only when `support_chat_consent` is `yes`; the panel asks
  once, showing every section as it would be sent. `support_chat_live_reads`
  lets a node this site is joined to read it during a thread. Both are
  changeable on the Management Node page.
- A new thread is confirmed by the desk calling back
  `support_origin_confirm` with a one-time code this site issued and stored
  (`SiteSupportThread`); later calls carry the token the desk gave. The same
  action answers for the code a problem report carries (`ProblemReport`). The
  site's threads live in `spt_support_threads`.
- The button's mark counts threads with a reply from a person nobody here has
  opened: learned when the panel lists threads, by `SupportReplyCheck`
  (daily), and from the header once in a while when the panel was used in
  the last week.
- Pin, in the panel's header, keeps the panel open from page to page: at
  1000px and wider it sits beside the page instead of over it, and each admin
  page the browser tab loads opens it on the same thread, with the transcript,
  an answer still being written and a half-typed question. The panel keeps
  what it needs for that in the tab's `sessionStorage` (`jySupportPinned`);
  closing the panel unpins it.
- Pop out, beside Pin, opens the panel in a browser window of its own
  (`/admin/admin_help_window`, `adm/admin_help_window.php`), on the thread the
  panel was showing. The window stays while the main window moves between
  pages, and a question asked there is asked from the page the main window is
  on. The button is hidden at 600px and narrower.

A conversation with a model is drawn by one renderer wherever it appears:
`ChatTranscript` (PHP, finished turns), `assets/js/chat_transcript.js` (the
turn being written, its status line, the poll loop and Retry) and
`assets/css/chat_transcript.css`. Joinery AI's chat and the Help panel both
use it. Test: `tests/integration/support_panel_test.php`. The serving side is
the support_desk plugin (`plugins/support_desk/docs/overview.md`).

## Common Patterns by Page Type

### List Page

```php
// Logic
$numperpage = 30;
$offset = LibraryFunctions::fetch_variable_local($get_vars, 'offset', 0);
$sort = LibraryFunctions::fetch_variable_local($get_vars, 'sort', 'user_id');
$sdirection = LibraryFunctions::fetch_variable_local($get_vars, 'sdirection', 'DESC');
$searchterm = LibraryFunctions::fetch_variable_local($get_vars, 'searchterm', '');

$criteria = array('deleted' => false);
if ($searchterm) $criteria['search'] = $searchterm;

$users = new MultiUser($criteria, array($sort => $sdirection), $numperpage, $offset);
$numrecords = $users->count_all();
$users->load();

$page_vars['users'] = $users;
$page_vars['numrecords'] = $numrecords;
$page_vars['numperpage'] = $numperpage;
$page_vars['sortoptions'] = array('Name' => 'last_name', 'Email' => 'email');
```

```php
// View
$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => $numperpage));
$page->tableheader(
    array('Name', 'Email', 'Signup Date'),
    array('sortoptions' => $page_vars['sortoptions'], 'title' => 'Users', 'search_on' => TRUE),
    $pager
);

foreach ($users as $user) {
    $row = array();
    array_push($row, Markup::of('<a href="/admin/admin_user?usr_user_id=' . (int)$user->key . '">' . htmlspecialchars($user->display_name()) . '</a>'));
    array_push($row, $user->get('usr_email'));
    array_push($row, LibraryFunctions::convert_time($user->get('usr_signup_date'), 'UTC', $session->get_timezone(), 'M j, Y'));
    $page->disprow($row);
}
$page->endtable($pager);
```

### Detail Page

Loads one main record and any related collections. Handles multiple POST actions via an `action` field. See `/adm/logic/admin_user_logic.php` for a worked example covering add/remove group, add/remove event, multiple related tables, and a custom altlinks dropdown.

```php
// Logic — sketch
$user_id = $get_vars['usr_user_id'] ?? null;
if (!$user_id) return LogicResult::error('User ID is required');

$user = new User($user_id, TRUE);
if (!$user->get('usr_id')) {
    header('HTTP/1.0 404 Not Found');
    return LogicResult::error('User not found');
}

if ($post_vars) {
    switch ($post_vars['action']) {
        case 'add_to_group':
            $group = new Group($post_vars['grp_group_id'], TRUE);
            $group->add_member($user->key);
            return LogicResult::redirect('/admin/admin_user?usr_user_id=' . $user->key);
    }
}

// Load related data...
$page_vars['user'] = $user;
return LogicResult::render($page_vars);
```

### Edit Form

```php
// Logic
$user_id = $get_vars['usr_user_id'] ?? null;
$user = new User($user_id ?? NULL, $user_id ? TRUE : FALSE);

if ($post_vars) {
    try {
        $user->set('usr_first_name', $post_vars['usr_first_name']);
        $user->set('usr_last_name',  $post_vars['usr_last_name']);
        $user->set('usr_email',      $post_vars['usr_email']);
        $user->prepare();
        $user->save();
        return LogicResult::redirect('/admin/admin_user?usr_user_id=' . $user->key);
    } catch (Exception $e) {
        $page_vars['error_message'] = $e->getMessage();
    }
}
```

When using FormWriterV2's `edit_primary_key_value` hidden field, **check the POST field first**, then fall back to GET:

```php
if (isset($post_vars['edit_primary_key_value'])) {
    $item = new Item($post_vars['edit_primary_key_value'], TRUE);
} elseif (isset($get_vars['itm_item_id'])) {
    $item = new Item($get_vars['itm_item_id'], TRUE);
} else {
    $item = new Item(NULL);
}
```

See [FormWriter — Edit Forms](formwriter.md#edit-forms-with-edit_primary_key_value).

> **Guard the save on the HTTP method, not on `if($input)`.** Logic functions that
> take a single `$input` (`array_merge($_GET, $_POST)`) must gate the save handler
> with `LibraryFunctions::isFormSubmission()` — `$input` is never empty on a GET
> (the edit link carries the record id), so `if($input)` runs the save on
> page-open and can null out the record. An action branch (`$input['action']`)
> takes the same test: a delete, a send or a switch is a POST button, and a link
> with `?action=delete` changes nothing. `tests/unit/link_never_acts_test.php`
> fails on a page that acts without asking. See
> [Logic Architecture — Detecting form submission](logic_architecture.md#detecting-form-submission--use-isformsubmission-never-ifinput).

```php
// View — wrap in begin_box / end_box so the form gets the standard card chrome
$page->begin_box(array('title' => 'Edit User'));

$formwriter = $page->getFormWriter('form1', array('model' => $user));
$formwriter->begin_form();

// Fields prefixed with the model's column prefix (e.g. usr_) pick up
// validation from the model automatically.
$formwriter->textinput('usr_first_name', 'First Name');
$formwriter->textinput('usr_last_name',  'Last Name');
$formwriter->textinput('usr_email',      'Email');

$formwriter->submitbutton('submit', 'Save User');
$formwriter->end_form();

$page->end_box();
```

### Box variants — saying what a panel is

Boxes on a page are siblings by default: same header bar, same width, same flat
surface, read top to bottom. That is right for a page whose sections are peers.
It is wrong for two cases, and `begin_box()` takes a `variant` for each.

| `variant` | Use it for | How it looks |
|---|---|---|
| `nested` | A panel that belongs to the one containing it — a step of it, not the next thing after it. | Indented, tinted, a spine down the left edge, and a small quiet title. |
| `focus` | The task at hand: a separate undertaking with its own consequences, sitting in the middle of a page about something else. | Lifted onto its own surface inside a recessed stage — a modal that stayed in the flow of the page, so what surrounds it is still readable. |

```php
$page->begin_box(array('title' => 'Sending identity', 'variant' => 'focus'));

// A step of the panel above, not another offer beside it.
$page->begin_box(array('title' => 'Publish these records', 'variant' => 'nested'));
$page->end_box();

$page->end_box();
```

Reach for `focus` sparingly — a page with two of them has none. If every panel
is the task at hand, none of them is.

The wrapper is added around whatever the theme already renders, so a variant box
still carries its normal header and body and any existing styling continues to
apply. An unrecognised value renders a plain box, so a typo cannot half-apply.
Presentation lives in the shared kit stylesheet (`assets/css/joinery-styles.css`)
and works in every theme that links it.

`end_box()` needs no arguments — what a box was opened as is remembered for it,
including nesting.

### Delete Confirmation

```php
// Logic
$user = new User($get_vars['usr_user_id'], TRUE);
if ($post_vars && ($post_vars['confirm'] ?? '') === 'yes') {
    $user->soft_delete();
    return LogicResult::redirect('/admin/admin_users');
}
$page_vars['user'] = $user;
```

```php
// View
?>
<div class="alert alert-warning">
    <p>Delete <strong><?= htmlspecialchars($user->display_name()) ?></strong>?</p>
    <form method="POST" action="/admin/admin_user_delete?usr_user_id=<?= $user->key ?>">
        <input type="hidden" name="confirm" value="yes" />
        <button type="submit" class="btn btn-danger">Yes, delete</button>
        <a href="/admin/admin_user?usr_user_id=<?= $user->key ?>" class="btn btn-secondary">Cancel</a>
    </form>
</div>
```

### Dashboard / Analytics / Settings / Logs

These don't need their own pattern — they're composed from the basics above:

- **Dashboard**: Stat cards (`.card` / `.card-header` / `.card-body`), Chart.js or similar, date-range selectors.
- **Settings**: Tabs or `<details>` groups; group related fields into card-style sections; show success/error after save. To add a tab to the settings group specifically, see [Settings Tabs](#settings-tabs).
- **Log/Monitoring**: Filter inputs feed `MultiX` criteria; `<details>` / `<summary>` for expandable rows; CSV export via a `?action=export` branch in the logic.

## Advanced Patterns

### Grouped Filter Dropdowns

`filteroptions` is `label => value`. When a **value is itself an array**, the key
labels an `<optgroup>` and the array is its options:

```php
'filteroptions' => array(
    'Origin' => array('Uploaded files' => 'default', 'All files' => 'all'),
    'Kind'   => array('Images only' => 'images', 'Files only' => 'files'),
),
```

Use it when a listing filters on more than one *kind* of question, so the picks
don't read as one flat list of alternatives. One `filter` parameter still holds
one pick, so options in different groups replace each other rather than combining
— grouping shows that they ask different questions, not that they stack.

### Page-level Header Actions

`header_action` puts raw HTML at the right edge of the page header, above the
card — the place for a control that acts on the whole page rather than on one
table (a view toggle, an export button):

```php
$page->admin_header(array(
    /* … */
    'header_action' => $view_toggle_html,
));
```

### Listing Files

A page that lists files filters on origin through `File`'s catalog rather than
naming sources itself — see [Drive § Origin tags](drive.md#origin-tags--where-a-file-came-from).
Pass `File::internal_sources()` to `MultiFile`'s `sources_not` so files the system
made for its own use never appear, and build filter options by iterating
`File::source_catalog()` so a newly declared source needs no edit here. Render
thumbnails with `File::thumbnail_html()`, which falls back to a file-type icon
when there is no thumbnail to show.

### Settings Tabs

The settings pages are siblings sharing one tab strip. Every one of them renders
it the same way, passing only its own label:

```php
echo AdminPage::settings_tab_menu('Email Settings');
```

`AdminPage::settings_tab_menu()` holds the whole tab list, so **adding a settings
tab means editing that one method** — a page that builds its own array is how the
strip starts differing depending on which tab you are standing on.

A tab may be conditional: Payment Settings appears only when the store plugin is
active, and Plugin Settings only when some active plugin declares a setting.
Follow that pattern — a tab leading to an empty page is worse than no tab.

Each settings tab is an ordinary admin page with its own logic file. Do not reuse
another tab's logic: `admin_settings_logic()` does General-tab-specific work
(the theme-activation check, the `preview_image` increment) that reads input
fields a different tab never posts.

**Settings fields come from the renderer, never from a FormWriter call in the
page.** A page that needs to show a setting declares it in `settings.json` or the
owning `plugin.json` and asks `SettingsFieldRenderer::renderGroup()` for its
group; it saves through `SettingsWriter::write()`. A hand-drawn settings field is
a field with no declared rules and no write scope, so FormWriter refuses it: on a
box with `debug` on the page throws, naming the setting and the manifest to edit.
The page still owns everything *around* the group: whether to
render it at all, what state to print beside it, which fields to disable. See
**[settings.md](settings.md)**.

### Options Dropdown (Action Menu)

Both content pages and table pages support an `altlinks` dropdown — a small menu of secondary actions.

```php
// Content pages — pass to begin_box()
$altlinks = array(
    'Edit'    => '/admin/admin_page_name_edit',
    'Disable' => array('post' => '/admin/admin_page_name', 'hidden' => array('action' => 'disable'), 'confirm' => 'Disable this?'),
);
$page->begin_box(array('altlinks' => $altlinks));
// content
$page->end_box();
```

```php
// Table pages — pass via tableheader() options
$altlinks = array(
    'Add New' => '/admin/admin_item_edit',
    'Export'  => '/admin/admin_items?action=export',
);
$page->tableheader($headers, array(
    'altlinks' => $altlinks,
    'title' => 'Items',
    'search_on' => TRUE,
), $pager);
```

A plain address is a link, for opening a page or a download. An entry that changes something describes a `post`: the menu draws it as a button that sends the `hidden` fields, and asks `confirm` first where one is given.

Action handling and the resulting flash message belong in the logic file (see the [DisplayMessage pattern](#displaymessage-flash-messages) below). Never handle actions inline in the view and never pass messages through query strings.

### DisplayMessage Flash Messages

`AdminPage` renders every pending session flash message automatically as a
theme alert at the top of the content area (`admin_header()`), and
`admin_footer()` clears what was shown — each message displays exactly once.
Admin logic files and views must not call `get_messages()`,
`clear_clearable_messages()`, or render message alerts themselves.

The `page_regex` decides which page shows the message, matched against the
request URI. A **valid, delimited PCRE** is used as given — use `~`
delimiters for paths with slashes, as plugin pages do with
`'~/plugins/{plugin}/admin/~'`. Anything that does not compile as a pattern
is read as the URL it looks like and becomes a pattern anchored on that
URL's path, so passing `'/admin/admin_items?id=4'` shows the message on
`/admin/admin_items` whatever its query string. Pass a real pattern when the
match has to be broader than one path.

A logic file surfaces a message in one of two ways:

```php
// After a successful save/delete — save the flash, then redirect
$page_regex = '/\/admin\/admin_items/';

if ($message) {
    $session->save_message(new DisplayMessage(
        $message, 'Success', $page_regex,
        DisplayMessage::MESSAGE_ANNOUNCEMENT,
        DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
    ));
}
return LogicResult::redirect('/admin/admin_items');

// On a refused action — return an error with the page's data payload;
// process_logic() saves it as an error flash and the page re-renders with
// the alert shown
return LogicResult::error('Why the save was refused.', $page_vars);
```

Message type maps to alert style: `MESSAGE_ANNOUNCEMENT` → success,
`MESSAGE_WARNING` → warning, `MESSAGE_ERROR` → danger.

### Modal Dialogs (JoineryModal)

`JoineryModal` is a global kit component — a vanilla-JS utility built on the native `<dialog>` element, shipped in the kit's `base.js` and loaded on every theme (not just admin). Use it for confirmations and notifications — never `window.confirm()` or Bootstrap modals.

```js
// Confirmation (two buttons, danger-styled by default)
JoineryModal.confirm('Delete this record?', function() { submitAction(); });

// Alert (one OK button, primary-styled)
JoineryModal.alert('Settings saved successfully.');

// Prompt (text input)
JoineryModal.prompt('Enter the item name to confirm:', function(value) {
    if (value === expected) submitDelete();
});
```

For arbitrary content and a custom button set, use `open()`:

```js
JoineryModal.open(node, { buttons: [{ label: 'Done', style: 'primary' }] });
```

`content` may be a DOM node, a document fragment, or an HTML string; `buttons` is
`[{label, style, onClick(dialog), close}]`, where an `onClick` returning `false`
keeps the dialog open (as does `close: false`). It returns `{dialog, content}`.
The `alertAsync` / `confirmAsync` / `promptAsync` variants return promises that
settle on close, so Esc and Cancel resolve too instead of hanging.

**No inline script.** A page never writes an `on*=` handler, a `javascript:` link or a `<script>` without `src`: the strict script policy (`csp_strict_scripts`, see [Settings § The strict script policy](settings.md#the-strict-script-policy)) refuses them. Page code goes in a file loaded with `src`; it reads its values from `data-` attributes or a `<script type="application/json">` block, which the browser never runs. Most pages need no code of their own, because `base.js` handles these attributes on any markup rendered at any time, including inside an open modal:

| Markup | What it does |
|---|---|
| `<button type="button" data-jy-confirm="Delete it?" data-jy-submit="form_id">` | Asks in the modal, then submits that form (`submit()`). An empty `data-jy-submit` means the button's own form. |
| `<button type="button" data-jy-confirm="Delete it?" data-jy-submit="" data-jy-submit-self>` | Checks the form's fields, asks, then submits its own form as that button, so its name and value are sent. Being `type="button"`, it posts nothing before the question. It may not carry `formaction`, `formmethod`, `formenctype` or `formtarget`: put those on the form. FormWriter's `submitbutton` with `'confirm'` writes this. |
| `<a href="/x" data-jy-confirm="Leave?">` | Asks, then follows the link. |
| `data-jy-confirm-typed="DELETE"` | Also makes the person type that word first. |
| `data-jy-confirm-label="Remove"`, `data-jy-cancel-label="Keep it"`, `data-jy-confirm-style="primary"` | The two buttons' words and the confirm button's style, on a button, a link or a form that asks. |
| `<button type="button" data-jy-alert="Not now.">` | Shows the message. |
| `<form data-jy-confirm="Sure?">` | Asks before the form submits. |
| `<button data-jy-copy="text">` | Copies the text and confirms on the button. |
| `<button data-jy-help="{template id}">` | Opens that `<template>` in the modal. FormWriter's [`help_modal` option](formwriter.md#telling-the-user-where-a-credential-comes-from-help_modal) writes both halves. |
| `<select data-jy-navigate>` | Choosing an option opens its value, a path on this site. FormWriter's `navigate_on_change`. |
| `<input data-jy-select-all>` | Selects the whole value when clicked. |
| `<button data-jy-dismiss>` | Hides the notice it sits in: its nearest `[data-jy-dismissible]` ancestor, or its parent. |
| `<a href="#x" data-jy-reveal="x" data-jy-reveal-hide="y">` | Shows the element with id `x`, and hides `y` (or itself). |
| `<select data-jy-autosubmit>` | Submits its form when changed. |
| `<button type="button" data-jy-prompt="Why?" data-jy-prompt-form="form_id" data-jy-prompt-field="reason">` | Asks in the modal (an answer is required), puts the answer in that field of that form, and submits it. |
| `<button type="submit" data-jy-busy="Running…">` | Once its form posts, says that and cannot be pressed again. |
| `<input data-jy-current-path>` | Filled with this page's path and query, for a form that comes back here. |
| `<input data-jy-browser-timezone>` | Filled with the browser's time zone (`UTC` when it says none). |
| `data-jy-reload-after="30"`, plus `data-jy-reload-to="/path"` | Reloads the page after that many seconds, or goes to that path on this site. |
| `<template data-jy-body-insert="afterbegin">` | Puts its content at the top (or with `beforeend`, the end) of `<body>`. |
| `<meta name="joinery-body-class" content="x">` | Adds that class to `<body>`. |

`AdminPage::action_button()` and an `altlinks` entry's `confirm` write the confirm attributes for you, and so does FormWriter's `submitbutton` with `'confirm' => '...'`.

A setting of one row that is either on or off is drawn as a switch: `AdminPage::action_button('Updates from Joinery', $url, array('hidden' => ..., 'switch' => $is_on))`. The button shows the current state and pressing it posts the action that flips it, asking first where `confirm` is given.

A page that does need its own code writes the two halves with `PageScript`:

```php
echo PageScript::json('my-page-config', array('user_id' => $user_id, 'next' => $next));
echo PageScript::src('assets/js/my-page.js');            // or plugins/{plugin}/assets/...
```

```js
var cfg = joineryPageData('my-page-config') || {};
```

`PageScript::src()` loads the file deferred, with its file time as the cache key; pass `false` as the second argument for a file that later markup or a later script needs to have run already. `PageScript::json()` escapes its text so nothing in the data can close the element. `joineryPageData(id)` (in `base.js`) reads the block, and gives `null` when it is missing or not JSON. A component that can appear more than once on a page sets up every instance its file finds, rather than being handed one instance's id in script.

All three text modes accept an options object:

| Option         | Type                       | Default                   | Notes                                |
|----------------|----------------------------|---------------------------|--------------------------------------|
| `confirmLabel` | string                     | `'Confirm'` / `'OK'`      | Label on the action button           |
| `cancelLabel`  | string                     | `'Cancel'`                | `confirm` and `prompt` only          |
| `confirmStyle` | `'danger'` \| `'primary'`  | `'danger'` / `'primary'`  | Button color                         |
| `placeholder`  | string                     | `''`                      | `prompt` only                        |
| `defaultValue` | string                     | `''`                      | `prompt` only                        |

```js
// Constructive action
JoineryModal.confirm('Apply this update?', function() {
    submitForm();
}, { confirmLabel: 'Apply', confirmStyle: 'primary' });
```

**From a PHP-rendered action:** a POST button carrying the confirm, never a link with a handler:

```php
$action_cell .= AdminPage::action_button('Delete', '/admin/admin_plugins', array(
    'hidden'        => array('action' => 'delete', 'plugin' => $plugin['name']),
    'confirm'       => 'This will permanently delete all data. This cannot be undone.',
    'confirm_label' => 'Delete',
));
```

**Form-hosting modals** — when a modal needs real form fields, use a raw `<dialog>` element; the theme styles it automatically:

```html
<dialog id="myModal">
    <form method="post">
        <!-- fields -->
        <div class="dialog-actions">
            <button type="button" class="js-close">Cancel</button>
            <button type="submit" class="dialog-btn-confirm dialog-btn-primary">Save</button>
        </div>
    </form>
</dialog>
```

```js
// In the page's own script file
var modal = document.getElementById('myModal');
document.getElementById('openMyModal').addEventListener('click', function () { modal.showModal(); });
modal.querySelector('.js-close').addEventListener('click', function () { modal.close(); });
```

Full API: `specs/joinery_modal_api.md`.

### Bulk Actions

```php
// Add a checkbox column to each row
$checkbox = '<input type="checkbox" name="selected_ids[]" value="' . $item->get('primary_key') . '">';
array_push($row, $checkbox);

// Wrap the table in a form with an action selector
?>
<form method="post" action="/admin/admin_bulk_action">
    <div class="form-row align-items-center mb-3">
        <div class="col-auto">
            <select name="bulk_action" class="form-control">
                <option value="">Select Action...</option>
                <option value="delete">Delete Selected</option>
                <option value="activate">Activate Selected</option>
            </select>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-secondary">Apply</button>
        </div>
    </div>
    <!-- table here -->
</form>
```

## Layout & CSS Rules

The admin theme (joinery-system) is vanilla HTML5 with a small set of utility classes that mirror common Bootstrap names (`form-control`, `btn`, `alert-*`, grid columns) — these are theme-provided, not Bootstrap. Don't pull in Bootstrap.

- Wrap content in `<div class="row">` / `<div class="col-12">` (or appropriate column sizes).
- Don't nest cards inside cards unless there's a real reason.
- Responsive columns: `col-md-4`, `col-md-6`, `col-md-8`, `col-12`.
- Use `form-control` on inputs, `btn btn-primary` / `btn btn-secondary` / `btn btn-danger` on buttons.

## Best Practices

### Code Organization

✅ Logic file owns all business logic, data loading, action handling. View renders only.
❌ Don't load data in the view (except trivial display-specific lookups).
❌ Don't use generic variable names like `$data` or `$result` in `$page_vars`.

### Action Handling Order

Process actions before loading display data:

```php
if ($post_vars) {
    // handle and redirect
    return LogicResult::redirect('/path');
}

// only reached on GET
$data = load_data();
```

### URL Formation

```php
// ✅ No .php extension
return LogicResult::redirect('/admin/admin_users');
$link = '<a href="/admin/admin_user?usr_user_id=' . $id . '">View</a>';

// ❌ Breaks routing — query parameters can be lost
return LogicResult::redirect('/admin/admin_users.php');
```

### Error Handling

```php
if (!$user_id) {
    return LogicResult::error('User ID is required');
}

$user = new User($user_id, TRUE);
if (!$user->get('usr_id')) {
    header('HTTP/1.0 404 Not Found');
    return LogicResult::error('User not found');
}

try {
    $user->prepare();
    $user->save();
} catch (Exception $e) {
    $page_vars['error_message'] = $e->getMessage();
}
```

### Security

- Who may open the page: the view's `@joinery-admin` header.
- Who may change a row: the model's class, checked on every write ([Permissions](permissions.md#models)); ask early with `$user->assert_can_write($session)`.
- Always `htmlspecialchars()` user-supplied output.
- Use model methods or PDO prepared statements — never concatenate into SQL.
- FormWriter handles CSRF tokens automatically.

### Data Loading Efficiency

```php
// ✅ count_all() runs a count query without loading rows
$users = new MultiUser($criteria, $sort, $limit, $offset);
$numrecords = $users->count_all();
$users->load();

// ❌ Loads everything just to count
$users = new MultiUser($criteria);
$users->load();
$numrecords = $users->count();
```

### FormWriter

```php
$formwriter = $page->getFormWriter('form1', array('model' => $object));
$formwriter->begin_form();
$formwriter->textinput('field_name', 'Label', array(
    'placeholder' => 'Enter value',
    'helptext'    => 'Help text here',
));
$formwriter->submitbutton('submit', 'Save');
$formwriter->end_form();
```

`$page->getFormWriter()` returns a `FormWriterV2HTML5` instance. Never hand-roll admin forms — see [FormWriter](formwriter.md).

## Troubleshooting

### "Cannot use object of type LogicResult as array"

The view isn't wrapping the logic call with `process_logic()`.

```php
// ❌
$page_vars = admin_page_logic($_GET, $_POST);

// ✅
$page_vars = process_logic(admin_page_logic(array_merge($_GET, $_POST)));
```

### "Undefined variable" in view

The variable wasn't added to `$page_vars` in the logic file. Every value the view reads must be returned through `LogicResult::render($page_vars)`.

### Redirect not working

Either output was sent before the redirect, or the logic used `header()` directly.

```php
// ❌
echo 'Debug';
header('Location: /admin/admin_users');

// ✅
return LogicResult::redirect('/admin/admin_users');
```

### Form not processing

The logic file isn't handling the action:

```php
if ($post_vars && ($post_vars['action'] ?? '') === 'your_action') {
    // ...
    return LogicResult::redirect('/path');
}
```

### Validation Commands

```bash
# Syntax check
php -l /var/www/html/joinerytest/public_html/adm/logic/admin_user_logic.php
php -l /var/www/html/joinerytest/public_html/adm/admin_user.php

# Method existence check
php /var/www/html/joinerytest/maintenance_scripts/dev_tools/validate_php_file.php \
    /var/www/html/joinerytest/public_html/adm/logic/admin_user_logic.php
```

## Testing Checklist

- [ ] `php -l` clean on both files
- [ ] `validate_php_file.php` clean (or false positives understood)
- [ ] The view carries its `@joinery-admin` header; a user below it is refused
- [ ] Data loads in every section of the page
- [ ] Sort, search, pagination work (where applicable)
- [ ] POST forms redirect cleanly (no resubmit on refresh)
- [ ] Error paths surface useful messages (invalid IDs, missing required fields)
- [ ] DisplayMessage success/error renders and clears
- [ ] All admin URLs are extension-less
- [ ] Mobile / narrow viewports render correctly

## Setup steps (the /setup wizard registry)

`SetupSteps` (`includes/SetupSteps.php`) is the registry behind the first-login
setup wizard at `/setup`. Core registers its steps when the file loads; a plugin
lists its own in `plugin.json` under `contracts.setup_step` (see the Plugin
Developer Guide). A step declares `key`, `title`, `scope` (`site` renders only
for permission 10, `user` for everyone), `order` (a whole number), `copy` (the
two-sentence intro), `status` (returning `green`/`amber`/`none`, always derived
live — completion is never stored), `render_file` (an include-path partial in a
non-routable directory; a plugin's is under its own `includes/`), and
optionally `chapter` (the part of setup it belongs to: `Updates`, `Security`,
`Connect` or `Backups`; a step that names none sits in `Connect`. The wizard
shows its progress as one bar per chapter, in the order the viewer meets them,
from `SetupSteps::chapters()`), `active` (hide the step), `home_url` (the control's permanent home,
linked from the final checklist), `dismiss_line` (the "Finish later" dialog's
line), `render_when_done`, `settings_source` with `settings_names` (the
settings the wizard may save for the step), and `decision` (`user`/`site` — the
step accepts a "not now" answer, recorded in `sud_setup_decisions`; real state
always outranks the decision row). In a plugin's entry `status`, `active` and
`dismiss_line_from` (a line worked out when asked, in place of `dismiss_line`)
name public static methods of the entry's `class`, each taking the viewer:

```json
"contracts": { "setup_step": [
    { "key": "ai_provider", "title": "AI assistant", "scope": "site", "order": 70,
      "copy": "...", "render_file": "plugins/joinery_ai/includes/setup_steps/ai_provider.php",
      "home_url": "/admin/admin_settings_plugins?plugin=joinery_ai", "decision": "site",
      "class": "AiProviderSetupStep", "status": "status", "dismiss_line_from": "dismissLine" } ] }
```

The login redirect lives in `SessionControl::check_permission()` alongside the
other interstitials and fires for accounts that have never left the wizard
(`SetupSteps::leftWizard()`): neither "Finish later"
(`usr_setup_dismissed_time`, which also hides the header pill) nor "Go to your
site" from the final checklist (`usr_setup_reviewed_time`, after which the pill
keeps counting the skipped steps). Either way of leaving records the steps then
in the person's scope (`usr_setup_seen_steps`, `SetupSteps::recordSeen()`). A
person who has left is brought back once for a step never shown to them, in
their scope now and not done (`SetupSteps::unseenSteps()`): a step a release
adds, a step whose `active()` turns on, or a site step for someone promoted to
owner. The wizard then walks just those steps, unless a step is asked for by
name (`?step=`), and leaving records them. An account with no record has seen
nothing. The record holds step keys, so renaming a step's key makes it unseen
again. A test fixture or probe viewer is marked past onboarding with every step
seen (`SetupSteps::markPastOnboarding()`). `SetupSteps::interruptExempt()` names the
paths it leaves alone: the wizard, logout, the API, the security page (where
the encryption step sends a user to add a passkey that can derive a key),
the step-up ceremony, the pages an emailed link opens (`/verify-email`, `/login`,
`/recovery-verify`, so a signed-in person can confirm an address), the return from the wizard's own Connect
button (`/services_connected`), the Management Node page a management node sends an admin to
(`/admin/admin_management_node`), and every page a plugin lists under `setup_quiet_page`
in its `plugin.json`: a purchase under way (the store's cart and checkout pages,
the hosting configure page, a buyer's Your Sites pages), so someone who signs up
to buy pays, and reads what they bought, before the wizard starts. A quiet path
is exact; one ending in `/*` names every page under it. The interrupt takes
only a page view (GET or HEAD): a form being sent always goes through, so what
someone just did is never thrown away by the redirect. When the redirect fires on a page view it remembers the page
asked for (`SetupSteps::rememberDestination()`), and both ways out of the
wizard go back there (`SetupSteps::takeDestination()`). The wizard applies the forced-password-change and terms
gates itself, in `check_permission()`'s order, since it never calls that
method. The "Finish setup — n of m" header pill
renders from `PublicPageBase::render_setup_pill()`; counts are session-cached
by `SetupSteps::pillCounts()`.

## Related Documentation

- [Logic Architecture](logic_architecture.md) — LogicResult pattern in depth
- [FormWriter](formwriter.md) — Form generation, validation, model binding
- [Validation](validation.md) — Client/server/model validation layers
- [Routing](routing.md) — How admin URLs reach these files
- [Plugin Developer Guide](plugin_developer_guide.md) — Same pattern in plugin admin pages
