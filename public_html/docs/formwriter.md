# FormWriter Documentation

The FormWriter system provides a structured, consistent way to build forms in the Joinery platform. It handles HTML generation, validation integration, CSRF protection, and field visibility logic.

---

## Table of Contents

1. [Overview](#1-overview)
2. [Getting Started](#2-getting-started)
3. [Field Types](#3-field-types)
4. [Model Form Helpers](#4-model-form-helpers)
5. [Deferred Output Mode](#5-deferred-output-mode)
6. [Field Visibility](#6-field-visibility)
7. [Validation Integration](#7-validation-integration)
8. [Best Practices](#8-best-practices)
9. [Advanced Features](#9-advanced-features)
10. [Architecture: Base Class vs. Renderers](#10-architecture-base-class-vs-renderers)
11. [JSON Output Mode (Server-Driven Forms)](#11-json-output-mode-server-driven-forms)

---

## 1. Overview

### What is FormWriter?

FormWriter is a PHP class system that generates HTML forms with:
- **CSRF token emission** - Every POST form gets a security token; verification is opt-in (call `validateCSRF()`), not framework-enforced
- **Consistent styling** - Semantic HTML5 markup that themes style with their own CSS
- **Validation integration** - Works seamlessly with JoineryValidator
- **Auto-detection of validation** - Automatically applies model validation rules
- **Auto-filling values** - Pass data once, all fields populate automatically
- **Field visibility logic** - Show/hide fields dynamically with smooth transitions
- **Accessibility features** - Proper labels, ARIA attributes, error messaging

**Styling through the `.jy-ui` kit.** FormWriter emits bare kit classes — `.btn` / `.btn-primary` on buttons, `.form-control` / `.form-group` / `.form-label` on fields — exactly what the platform CSS kit styles under a `.jy-ui` ancestor. So there is nothing to configure: render a form **inside a `.jy-ui` scope** and the kit styles it on every theme; outside that scope a branded theme's own form CSS applies, so nothing breaks before a page adopts the kit. See [Default Theme CSS Kit & `.jy-ui` Namespace](theme_integration_instructions.md#default-theme-css-kit--jy-ui-namespace) for the scoping rules and the no-inline-`style=` policy.

### Available Classes

- **`FormWriterV2HTML5`** - The HTML renderer. Emits semantic HTML5 markup and is used by every theme. `$page->getFormWriter()` returns one; instantiate it directly where there is no page object. There is no per-theme FormWriter subclass to pick between.
- **`FormWriterV2JSON`** - JSON form definitions for native-app renderers (a different output format, not a CSS concern — see [JSON Output Mode](#11-json-output-mode-server-driven-forms))
- **Base class: `FormWriterV2Base`** - Abstract base with all core functionality

All features including visibility rules, custom scripts, CSRF protection, and validation work in both the HTML and JSON renderers.

---

## 2. Getting Started

### Basic Form Creation

**In a view file with PublicPage or AdminPage:**

```php
// Get the page's FormWriter
$formwriter = $page->getFormWriter('contact_form');

// Start the form
$formwriter->begin_form();

// Add fields with clean options array
$formwriter->textinput('name', 'Your Name', ['required' => true]);
$formwriter->textinput('email', 'Email Address', [
    'validation' => 'email',
    'required' => true,
    'placeholder' => 'user@example.com'
]);
$formwriter->textarea('message', 'Message', [
    'rows' => 5,
    'required' => true
]);

// Submit button
$formwriter->submitbutton('submit', 'Send Message');

// End the form
$formwriter->end_form();
```

**In logic files or other contexts:**

```php
require_once(PathHelper::getIncludePath('includes/FormWriterV2HTML5.php'));
$formwriter = new FormWriterV2HTML5('my_form');

$formwriter->begin_form();
// ... add fields ...
$formwriter->end_form();
```

### Form Options

```php
// Pass options to constructor
$formwriter = new FormWriterV2HTML5('my_form', [
    'action' => '/process',
    'method' => 'POST',
    'enctype' => 'multipart/form-data',  // For file uploads
    'class' => 'custom-form'
]);
```

`'label_position' => 'left'` puts each text field's and dropdown's label beside
it instead of above (`'above'` is the default; any other value throws).
Checkboxes keep their own layout, and on narrow screens labels sit above their
fields.

### Auto-Filling Values

FormWriter supports automatic value population:

```php
// Load model data
$user = new User($user_id, TRUE);

// Pass model directly - all fields auto-fill!
$formwriter = $page->getFormWriter('form1', [
    'model' => $user
]);

$formwriter->begin_form();

// No need to specify 'value' - auto-filled from model!
$formwriter->textinput('usr_email', 'Email');
$formwriter->textinput('usr_first_name', 'First Name');
$formwriter->textinput('usr_last_name', 'Last Name');

$formwriter->end_form();
```

**With value overrides:**

```php
// Pass both model AND specific value overrides
$formwriter = $page->getFormWriter('form1', [
    'model' => $user,
    'values' => [
        'usr_email' => 'override@example.com'  // This overrides model value
    ]
]);
```

### Edit Forms with edit_primary_key_value

When editing existing records, use `edit_primary_key_value` to pass the record's primary key:

```php
// View file - editing an existing event
$formwriter = $page->getFormWriter('form1', [
    'model' => $event,
    'edit_primary_key_value' => $event->key
]);

$formwriter->begin_form();
$formwriter->textinput('evt_name', 'Event Name');
// ... other fields ...
$formwriter->submitbutton('btn_submit', 'Save');
$formwriter->end_form();
```

**What FormWriter outputs:**

When `edit_primary_key_value` is provided, `begin_form()` automatically outputs a hidden field:

```html
<input type="hidden" name="edit_primary_key_value" value="123">
```

**CRITICAL: Logic file must check for this field**

The hidden field is named `edit_primary_key_value` (not the model's column name like `evt_event_id`). Your logic file must check for this field when loading records:

```php
// Logic file - CORRECT pattern
function admin_event_edit_logic(array $input): LogicResult {
    // CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
    if (isset($input['edit_primary_key_value'])) {
        $event = new Event($input['edit_primary_key_value'], TRUE);
    } elseif (isset($input['evt_event_id'])) {
        $event = new Event($input['evt_event_id'], TRUE);
    } else {
        $event = new Event(NULL);
    }

    // Process form submission
    if (LibraryFunctions::isFormSubmission()) {
        $event->set('evt_name', $input['evt_name']);
        // ... set other fields ...
        $event->prepare();
        $event->save();
        return LogicResult::redirect('/plugins/event_manager/admin/admin_event?evt_event_id=' . $event->key);
    }

    return LogicResult::render(['event' => $event]);
}
```

**Why this pattern matters:**

1. Initial page load: Record ID comes from GET vars (`?evt_event_id=123`)
2. Form submission: Record ID comes from POST as `edit_primary_key_value`
3. If you only check GET vars, form submissions will create NEW records instead of updating existing ones

**Common bug - checking wrong field:**

```php
// ❌ WRONG - Will create new records on form submission!
if (isset($get_vars['evt_event_id'])) {
    $event = new Event($get_vars['evt_event_id'], TRUE);
} else {
    $event = new Event(NULL);  // Form submission hits this branch!
}

// ✅ CORRECT - Check edit_primary_key_value first
if (isset($post_vars['edit_primary_key_value'])) {
    $event = new Event($post_vars['edit_primary_key_value'], TRUE);
} elseif (isset($get_vars['evt_event_id'])) {
    $event = new Event($get_vars['evt_event_id'], TRUE);
} else {
    $event = new Event(NULL);
}
```

### Auto-Detection of Validation

FormWriter automatically detects and applies validation rules from model `field_specifications`:

```php
// In /data/user_class.php
public static $field_specifications = array(
    'usr_email' => array(
        'type' => 'varchar(255)',
        'required' => true,
        'unique' => true,
        'validation' => array('email' => true)
    )
);

// In your form - validation is automatic!
$formwriter->textinput('usr_email', 'Email');
// ↑ Automatically validates as required email from User::$field_specifications
```

**How it works:**
1. FormWriter extracts field prefix (`usr_` from `usr_email`)
2. Maps prefix to model class (`usr` → `User`)
3. Loads `User::$field_specifications`
4. Applies validation rules automatically

---

## 3. Field Types

### Options are a closed set

**An option FormWriter does not read is refused, not ignored.** Pass a key no
writer in the class chain reads and the page stops on a development box, naming
the field, the bad key and the nearest real option; in production it is logged
and the field renders.

```php
$formwriter->textinput('agf_name', 'Name', ['help_text' => 'Human-readable label']);
// FormWriter: 'help_text' is not an option of text field 'agf_name' —
// FormWriterV2HTML5 never reads it, so it was going to be ignored.
// Did you mean 'helptext'?
```

The known set is **derived from the source** of the writer and its parents, so
implementing an option is the same act as declaring one and no list can fall
behind the code. `FormWriterV2HTML5::knownOptionKeys()` returns it, which is the
answer to "what can this field take?" without reading the class. A theme writer
that adds options of its own gets them counted with no registration step.

Two things it deliberately does not do. Options are pooled across field types, so
a key that is real for one input is accepted on another — it catches misspellings
and inventions, not `cols` on a date field. And it never guesses at a suggestion
past a third of the word, because naming the wrong option is worse than naming
none.

### Text Inputs

```php
// Basic text input
$formwriter->textinput('username', 'Username');

// With validation and placeholder
$formwriter->textinput('email', 'Email', [
    'validation' => 'email',
    'required' => true,
    'placeholder' => 'user@example.com',
    'helptext' => 'We will never share your email'
]);

// Read-only or disabled
$formwriter->textinput('user_id', 'User ID', [
    'value' => '12345',
    'readonly' => true
]);

// Digits only, with the numeric keypad on a phone. Use inputmode rather than
// type=number for codes and account numbers: number strips leading zeros,
// accepts exponent notation, and draws a spinner.
$formwriter->textinput('totp_code', 'Code from your app', [
    'inputmode' => 'numeric',
    'pattern' => '[0-9]{6}',
    'maxlength' => 6,
    'autocomplete' => 'one-time-code'
]);

// autofocus and autocomplete work on every field type. A group of controls
// (radio choices, a checkbox list, the time selects, a date-time pair) gives
// them to its first control. A browser reads autocomplete on text, select and
// textarea controls only, so pass it where it means something.
$formwriter->dropinput('country', 'Country', [
    'options' => $countries,
    'autofocus' => true,
    'autocomplete' => 'country'
]);

// With text before the box; it is not part of the value
$formwriter->textinput('pag_link', 'Link', [
    'prepend' => $settings->get_setting('webDir').'/page/'
]);
// Shows as: [example.com/page/][user types here]
```

### Password Inputs

```php
// With strength meter
$formwriter->passwordinput('password', 'Password', [
    'show_strength' => true,
    'required' => true,
    'validation' => ['minlength' => 8]
]);

// Confirm password
$formwriter->passwordinput('password_confirm', 'Confirm Password', [
    'validation' => ['equalTo' => 'password']
]);
```

A password field never carries a value into the page — not the stored secret,
not what was just submitted. Whatever `value`, `set_values()` or `set_model()`
passes is discarded.

### Stored credentials

A field for a credential the site already holds (an API key, a client secret, a
mailbox password) says so with `stored`. That is the only way FormWriter learns
a value exists; the bound value is never consulted.

```php
// Drawing the field
$formwriter->passwordinput('ncp_api_key', 'Namecheap API key', [
    'stored' => $key_present,   // bool
]);

// A multi-line credential: a PEM key, a service-account JSON
$formwriter->passwordinput('service_account', 'Service account JSON', [
    'stored' => $json_present,
    'rows'   => 6,
]);
```

The person at the keyboard sees one of three states:

| State | The field | Saving the form |
|---|---|---|
| nothing stored (`stored => false`) | empty and open | stores what was typed; nothing when left blank |
| stored (`stored => true`) | locked, showing dots, with a **Reset** button | keeps the stored value |
| stored, after Reset | empty and open, with **Undo** | stores what was typed; removes the value when left blank |

A locked field is `disabled`, and a browser does not submit a disabled field, so
a save that never touches it leaves the field out of the request. The save
handler reads the submission with one static method:

```php
list($action, $value) = FormWriterV2Base::process_secretinput($_POST, 'ncp_api_key', $key_present);

if ($action === FormWriterV2Base::SECRET_SET) {
    // store $value (trimmed)
} elseif ($action === FormWriterV2Base::SECRET_CLEAR) {
    // remove the stored value
}
// SECRET_KEEP: leave it alone
```

| The request carries | Answer |
|---|---|
| no such field | `SECRET_KEEP` |
| the field, empty after trimming | `SECRET_CLEAR` when something is stored, `SECRET_KEEP` when not |
| the field, with text | `SECRET_SET`, with the trimmed text |

It takes the request and the field name, not the value: absent and empty are
different answers, and `$_POST[$name] ?? ''` erases the difference. A handler
that forwards a credential to another writer (such as `SettingsWriter`) forwards
it only when `array_key_exists()` says it arrived.

What FormWriter does around it:

- The dots are the field's `placeholder`, twelve whatever the length stored. A
  caller's own `placeholder` is ignored on a stored field.
- A `required` stored field drops `required` while locked (what is stored
  satisfies it), and `validate()` passes it when it did not arrive. Reset puts
  `required` back.
- A field that passes `stored` at all gets `autocomplete="new-password"` unless
  it sets its own, so a password manager does not fill a credential field.
- A stored field the page itself draws `disabled` or `readonly` shows the dots
  and offers no Reset.
- The Reset and Undo behaviour lives in `assets/js/stored-secret.js`, emitted
  once per request by the first stored field and bound by data attribute — no
  inline script. Pages add nothing.
- A save refused for another field's error comes back with the credential
  locked again; what was typed into it is not kept.

`FormWriterV2JSON` emits `"stored": true` and no value. A native client draws
its own locked state and follows the same wire contract: omit the field to
keep, send it empty to remove, send text to replace.

Declared settings do all of this through `SettingsFieldRenderer`; see
[Settings § Credentials](settings.md#credentials).

### Telling the user where a credential comes from (`help_modal`)

A field that asks for an API key, token or secret can say where to get one. Pass
`help_modal` and the field renders a **How do I get this?** link that opens the
steps in the kit modal:

```php
$formwriter->passwordinput('api_token', 'Cloudflare API token', [
    'help_modal' => [
        'title'     => 'Create a Cloudflare API token',
        'url'       => 'https://dash.cloudflare.com/profile/api-tokens',
        'url_label' => 'Open Cloudflare API tokens',
        'steps'     => [
            'Sign in to Cloudflare and open My Profile, then API Tokens.',
            'Choose Create Token and use the "Edit zone DNS" template.',
            'Create the token and copy it — it is shown once.',
        ],
        'copy'      => [
            ['label' => 'Callback URL', 'value' => 'https://example.test/oauth_callback'],
        ],
    ],
]);
```

| Key | Purpose |
|-----|---------|
| `title` | What the user is about to create. Required — no title, no trigger |
| `steps` | Ordered strings, one thing to click each. Required |
| `caution` | A wrong-credential warning, rendered apart from the steps. Numbering "don't pick the Global API Key" among the clicks reads as an instruction to go and do it |
| `url` | Deep link to where it starts. **Only `https://` is rendered**; anything else is dropped rather than becoming an href |
| `url_label` | Link text (default "Open the provider") |
| `copy` | `[['label' => …, 'value' => …]]` — values the *provider's* form needs from you, rendered as click-to-copy buttons |
| `trigger` | Override the link text (default "How do I get this?") |

Available on `textinput`, `passwordinput` and `numberinput`. Everything is
HTML-escaped, and the content ships as an inert `<template>` opened by delegated
JS in the kit's `base.js` — so nothing is wired per form, markup rendered later
still works, and a page with JS off shows no trigger instead of broken output.

Use `copy` for values you are giving the vendor, never for a credential you hold.

### Dropdown/Select

```php
// Standard dropdown
$formwriter->dropinput('country', 'Country', [
    'options' => [
        'us' => 'United States',
        'ca' => 'Canada',
        'uk' => 'United Kingdom'
    ],
    'value' => 'us',  // Default selected
    'empty_option' => '-- Select Country --',
    'required' => true
]);
```

**Note:** The dropdown options format is: `'actual_value' => 'Display Text'` (value => label)

### AJAX-backed fields — the API-action contract

Three FormWriter surfaces call a server endpoint from the browser. Each speaks
the `/api/v1` action contract: the field's JS POSTs JSON, sends the
browser-session CSRF token from the `joinery_api_csrf` mirror cookie, and reads
the response envelope's `data`. Each asks only an action on a fixed list in its
script; a plugin with an action of its own adds it, with the fields it sends, in
a script of its own on that page (the line under each).

- **Remote validation** (`'validation' => ['remote' => ['url' => '/api/v1/action/{name}', ...]]`,
  and the `'custom' => ['url' => ...]` shape): POSTs `{field: value}` (`dataFieldName`
  and a `data` map override/extend the body) and reads `data.valid` (bool). The
  action returns `LogicResult` success with `['valid' => bool]`. On the list:
  `validate_server_file` and `email_available`.
  `JoineryValidator.remoteActions['my_plugin/name_free'] = ['name'];`
- **AJAX autocomplete select** (`dropinput` with `'ajaxendpoint' => '/api/v1/action/{name}'`):
  POSTs `{q, ...}` (a query string on the configured URL folds into the body)
  and reads `data.items` (`[{id, text}]`). On the list: `user_search`.
  `joinerySearchActions['my_plugin/find_thing'] = ['kind'];` (the fields besides `q`)
- **Image selector** (`imageselector`, default endpoint `/api/v1/action/image_list`):
  POSTs `{q, offset, limit}` and reads `data.{images, total, hasMore}`. The
  default endpoint offers the images the Files page opens on, and no private file.
  `ImageSelectorManager.actions['my_plugin/images'] = true;`

### Textarea

```php
$formwriter->textarea('description', 'Description', [
    'rows' => 5,
    'cols' => 80,
    'placeholder' => 'Enter detailed description',
    'validation' => ['minlength' => 10, 'maxlength' => 500]
]);
```

### Editor (`htmlmode`, `markdownmode`)

A textbox with `htmlmode` or `markdownmode` renders the platform editor
(`assets/js/joinery-editor.js`) around the textarea: one toolbar, one view
switcher, fullscreen, keyboard shortcuts (Ctrl/Cmd+B, +I, +K) and link and
image popovers. The option picks the **dialect**:

| | `htmlmode` | `markdownmode` |
|---|---|---|
| Field value | HTML | markdown source |
| Editing surface | a contenteditable area over the textarea | the textarea itself |
| Views (`editor_view`) | `visual` (default), `source` | `write` (default), `split`, `preview` |
| Preview | the surface | rendered by the server through the `markdown_preview` action and `MarkdownRenderer`, so nothing drifts from the finished page |
| Cleanup (`editor_cleanup`) | `button` (default), `always`, `none` | not applicable |

```php
$formwriter->textbox('body', 'Body', [
    'htmlmode'       => 'yes',
    'editor_view'    => 'visual',   // or 'source'
    'editor_cleanup' => 'button',   // 'button', 'always' or 'none'
]);

$formwriter->textbox('doc_content', 'Markdown', [
    'rows'         => 34,
    'markdownmode' => 'yes',
    'editor_view'  => 'split',      // 'write', 'split' or 'preview'
]);
```

**The textarea is the field, always.** It keeps its name, stays in the form,
is what the form posts, and is what validation reads (`required`, `minlength`
and the rest keep working on an editor field). In the HTML dialect the
surface writes its full content to the textarea on every edit and **never
before the first edit**: open, look, Save stores byte for byte what was
loaded. Anything the DOM can hold survives a visual edit — `section`, `div`,
classes, inline styles, `data-*`, SVG, comments. The markdown dialect edits
the textarea directly, so a save rewrites only the text the author changed,
which keeps a diff readable when the field is backed by a file under version
control.

**Cleanup** (`assets/js/html-cleanup.js`) tidies a field to plain prose
markup: keeps `p br h1`–`h6 blockquote pre code strong em del sub sup ul ol
li hr table thead tbody tr th td` bare (`style` reduced to `text-align`), `a`
with `href title target rel`, `img` with `src alt width height`, `iframe` and
`video` with their playback attributes; renames `b i s strike div` to `strong
em del del p`; drops `script style form input button` and comments; unwraps
every other tag; wraps loose text in `p`, removes empty paragraphs and
collapses `&nbsp;` runs. `pre` contents are kept verbatim. `javascript:` and
`data:` URLs are removed. The rule table is data at the top of the file.

| `editor_cleanup` | Button | Paste | Load | Before submit |
|---|---|---|---|---|
| `button` | shown; cleans the whole field, then reads **Undo clean up** until the next edit | browser default | nothing | nothing |
| `always` | shown | clipboard HTML is cleaned before insertion | surface cleaned; textarea untouched until the first edit | if edited, cleaned before validation reads it |
| `none` | hidden | browser default | nothing | nothing |

`always` is the developer saying "this field holds prose"; `none` is for a
field whose whole point is markup, opened with `editor_view => 'source'`.
Cleanup runs in the browser only. It is an editing convenience for admin
authors, not a security control; a member-facing rich-text field needs a
server-side sanitizer.

**Text members write for each other** uses two more markdown options:

| Option | Does |
|---|---|
| `markdown_restricted` | The toolbar leaves out headings, image and table, and the preview renders through `MarkdownRenderer`'s restricted profile — exactly what readers will see. |
| `mention_space` | Typing `@` and two letters opens a list of people who may read that space (`'forum_category:12'`, a [space](social_features.md#spaces-who-may-read-and-who-may-post) reference), from the `mention_search` action. Arrow keys and Enter or Tab choose; choosing writes the mention token `@[Name](user:42)`. |

```php
$formwriter->textbox('body', 'Your reply', [
    'markdownmode'        => 'yes',
    'markdown_restricted' => true,
    'mention_space'       => 'forum_category:' . $category->key,
]);
```

`preview_doc` names the help doc a field edits (its key, `'plugin/store/overview'`),
so links to other docs open them from the preview. The `markdown_preview` action
honours it for superadmins only.

`data-jy-ed-own-images="1"` on the editor's `.jy-ed` element makes its preview draw
this site's own images only, any other as a link: for text somebody else may have
written, as in Drive's text editor.

The server still decides: a post's save normalizes its mentions and renders
through the restricted profile whatever the browser sent.

Definition-time checks: `htmlmode` and `markdownmode` together, a view from
the other dialect, `editor_cleanup` with `markdownmode`, either option on
a plain textarea, or `markdown_restricted` / `mention_space` /
`preview_doc` without `markdownmode` all throw.

Assets (`assets/css/joinery-editor.css`, `assets/js/html-cleanup.js`,
`assets/js/joinery-editor.js`) are emitted once per request however many
editor fields a page carries; the script self-initialises from data
attributes and on rows a repeater adds, so a page carrying an editor needs no
inline `<script>`. Browser-side fixtures: `tests/unit/joinery_editor_test.php`.

### Checkbox

```php
$formwriter->checkboxinput('accept_terms', 'I accept the terms and conditions', [
    'required' => true,
    'helptext' => 'You must accept to continue'
]);
```

### Radio Buttons

```php
$formwriter->radioinput('subscription', 'Subscription Plan', [
    'options' => [
        'free' => 'Free',
        'basic' => 'Basic ($9.99/mo)',
        'premium' => 'Premium ($19.99/mo)'
    ],
    'value' => 'free',  // Default selected
    'disabled_values' => ['premium'],  // Shown, but cannot be picked
]);
```

### Checkbox List

Multiple checkboxes that submit as an array:

```php
$formwriter->checkboxList('newsletter_subscriptions', 'Select Newsletters:', [
    'options' => [
        1 => 'Weekly Updates',
        2 => 'Monthly Digest',
        3 => 'Special Announcements'
    ],
    'checked' => [1, 3],  // Pre-select these options
    'disabled' => [],     // Disable specific options
    'readonly' => [2]     // Read-only (disabled visually, submitted via hidden input)
]);
```

**Option Keys:**
- `options` (required) - Associative array of value => label pairs
- `checked` - Array of values that should be checked initially
- `disabled` - Array of values to disable (user cannot interact), or `true` for every one
- `readonly` - Array of values that are read-only (disabled visually, but submitted via hidden input), or `true` for every one

**Form Submission:**
When the form submits, checked values are sent as an array:
```
POST data: newsletter_subscriptions[] = [1, 3]
```

In PHP, access via:
```php
$_POST['newsletter_subscriptions']  // Array of checked values
```

### Date and Time Fields

```php
// Date input
$formwriter->dateinput('start_date', 'Start Date', [
    'min' => '2025-01-01',
    'max' => '2025-12-31',
    'required' => true
]);

// Time input (uses hour/minute/AM-PM dropdowns)
$formwriter->timeinput('meeting_time', 'Meeting Time', [
    'required' => true,
    'helptext' => 'Select preferred meeting time'
]);

// DateTime input (combines date picker with time dropdowns)
$formwriter->datetimeinput('deadline', 'Deadline', [
    'required' => true
]);
```

#### DateTime Input Format

The `datetimeinput()` method accepts DateTime values in multiple formats:

**Accepted input formats:**
- **DateTime object** - Direct from database (preferred)
- **String** - Any format parseable by PHP's DateTime constructor
  - `'2024-09-09 18:02:00'` - MySQL DATETIME
  - `'2024-09-09T18:02:00+00:00'` - ISO 8601
  - `'September 9, 2024 6:02pm'` - Human readable

**Example with automatic form filling:**

```php
// Load model with datetime fields
$coupon = new CouponCode($coupon_id, TRUE);

// Pass to FormWriter - handles DateTime objects automatically
$formwriter = $page->getFormWriter('form1', [
    'model' => $coupon  // DateTime objects in export_as_array() are auto-converted
]);

$formwriter->begin_form();

// Automatically converts DateTime to user's timezone and populates fields
$formwriter->datetimeinput('ccd_start_time', 'Start time');
$formwriter->datetimeinput('ccd_end_time', 'End time');

$formwriter->end_form();
```

**How it works:**
1. Receives value from model (DateTime object or string)
2. Uses PHP's DateTime class to parse the value
3. Formats date as `Y-m-d` for the date picker
4. Formats time as `H:i` (24-hour) for conversion to 12-hour dropdowns
5. User sees properly formatted date and time in their timezone

**Processing submitted datetime values:**

`FormWriterV2Base::read_datetimeinput()` says what the posted field asks for. A field the post does not carry leaves the column alone, an empty date clears it, and a date with no hour is refused with a message:

```php
// To UTC from the session timezone (server-side validity windows where there
// is no separate "event timezone" — e.g. API keys)
$expires = FormWriterV2Base::read_datetimeinput($input, 'apk_expires_time', 'Key expires time');
if ($expires['error'] !== '') {
    return LogicResult::error($expires['error'], $page_vars);
}
if ($expires['sent']) {
    $api_key->set('apk_expires_time', $expires['value']);   // NULL when the date was emptied
}
```

Where a date is required, an empty one is refused by the caller: `$expires['sent'] && $expires['value'] === NULL`. The form a refused save draws passes the post back, and the field shows what was typed:

```php
$formwriter->datetimeinput('apk_expires_time', 'Key expires time (optional)', ['posted' => $input]);
```

**Parameters:** `$post_vars`, `$field_name`, `$label` (the field's name as the form shows it, for the refusal) and `$to_utc` (default `true`). The value is converted by `process_datetimeinput()`, which can also be called alone and returns `NULL` when the date or the hour is missing.

**FormWriterV2Base::process_datetimeinput() Parameters:**
- `$post_vars` - The `$_POST` array
- `$field_name` - Base field name (e.g., `'evs_start_time'`)
- `$to_utc` - When `true`, converts to UTC using the **session timezone** (suitable only when session TZ == intended TZ, e.g. server-side validity windows). Pass `false` to get the raw local string; the model's `save()` then derives UTC using the correct field-specific timezone.

**Returns:**
- Local datetime string `'Y-m-d H:i:s'` if `$to_utc` is false (e.g., `'2024-09-09 18:02:00'`)
- ISO 8601 UTC string if `$to_utc` is true (e.g., `'2024-09-09T18:02:00+00:00'`)
- `NULL` if required fields not present in POST data

**Complete example — event with its own timezone:**

```php
// admin_event_edit_logic.php
if($_POST){
    // Store local time; Event::save() derives UTC from local + evt_timezone.
    // Do NOT use to_utc=true here — the event's timezone, not the session
    // timezone, is the correct basis for conversion.
    $start = FormWriterV2Base::read_datetimeinput($input, 'evt_start_time', 'Event start time', false);
    if ($start['sent']) {
        $event->set('evt_start_time_local', $start['value']);
    }
    $event->prepare();
    $event->save();   // save() converts local+evt_timezone → UTC, and clears both together
}
```

### File Upload

```php
$formwriter->fileinput('document', 'Upload Document', [
    'accept' => '.pdf,.doc,.docx',
    'helptext' => 'PDF or Word documents only'
]);

// Important: Form must have enctype
$formwriter = new FormWriterV2HTML5('upload_form', [
    'enctype' => 'multipart/form-data'
]);
```

### Hidden Fields

```php
$formwriter->hiddeninput('user_id', '', ['value' => $user_id]);

// Filled in the browser with the visitor's time zone, e.g. America/Chicago
$formwriter->hiddeninput('invitee_timezone', '', ['value' => '', 'browser_timezone' => true]);
```

**Important:** Always use the three-argument form with an empty string as the second parameter (label),
even though labels are ignored for hidden fields. This maintains consistency with other FormWriter methods:

```php
// CORRECT - use three arguments
$formwriter->hiddeninput('field_name', '', ['value' => $value]);

// AVOID - two arguments (works due to backwards compatibility, but not recommended)
$formwriter->hiddeninput('field_name', ['value' => $value]);
```

**Warning — duplicate IDs when multiple forms share a field name:** FormWriter generates an `id` attribute for every field using the field name as the default. When two or more FormWriter forms are rendered on the same page and both declare a field with the same name (most commonly `hiddeninput('action', ...)`), the page ends up with duplicate `id` attributes, which is invalid HTML.

Fix: pass an explicit `'id'` option to any shared-name hidden inputs so each gets a unique ID:

```php
// ✅ CORRECT — unique IDs across forms on the same page
$form_a->hiddeninput('action', '', ['value' => 'save',   'id' => 'save_action']);
$form_b->hiddeninput('action', '', ['value' => 'delete', 'id' => 'delete_action']);

// ❌ PROBLEM — both produce id="action" in the DOM
$form_a->hiddeninput('action', '', ['value' => 'save']);
$form_b->hiddeninput('action', '', ['value' => 'delete']);
```

### Repeater Fields

Repeater fields allow users to add multiple sets of related fields dynamically. Used primarily by the Page Component System for configurable content blocks.

```php
// Basic repeater with subfields
$formwriter->repeater('features', 'Features List', [
    'value' => [
        ['title' => 'Feature 1', 'description' => 'First feature'],
        ['title' => 'Feature 2', 'description' => 'Second feature']
    ],
    'fields' => [
        ['name' => 'title', 'label' => 'Title', 'type' => 'textinput'],
        ['name' => 'description', 'label' => 'Description', 'type' => 'textarea']
    ],
    'add_label' => '+ Add Feature',
    'helptext' => 'Add as many features as needed'
]);
```

**Options:**
- `value` - Array of existing data rows (each row is an associative array)
- `fields` - Array of subfield definitions with `name`, `label`, and `type`
- `add_label` - Button text for adding rows (default: '+ Add Item')
- `helptext` - Help text displayed below the label (plain text; HTML is escaped — see [Labels, Help Text, and Option Values Are Always HTML-Escaped](#labels-help-text-and-option-values-are-always-html-escaped))

**Subfield Types:**
Any FormWriter field type can be used: `textinput`, `textarea`, `dropinput`, `checkboxinput`, etc.

```php
// Repeater with dropdown subfield
$formwriter->repeater('links', 'Navigation Links', [
    'fields' => [
        ['name' => 'label', 'label' => 'Link Text', 'type' => 'textinput'],
        ['name' => 'url', 'label' => 'URL', 'type' => 'textinput'],
        [
            'name' => 'target',
            'label' => 'Open In',
            'type' => 'dropinput',
            'options' => ['_self' => 'Same Window', '_blank' => 'New Window']
        ]
    ]
]);
```

**Processing Repeater Data:**

Use the static helper method to process repeater submissions:

```php
// In logic file or form processing
require_once(PathHelper::getIncludePath('includes/FormWriterV2Base.php'));

if ($_POST) {
    // Process repeater data - cleans up array structure
    $features = FormWriterV2Base::process_repeater_data($_POST['features']);

    // $features is now a clean indexed array:
    // [
    //     ['title' => 'Feature 1', 'description' => 'First feature'],
    //     ['title' => 'Feature 2', 'description' => 'Second feature']
    // ]

    $model->set('config', json_encode(['features' => $features]));
}
```

**JavaScript:**
The repeater's script (`assets/js/joinery-forms.js`) is included when you use a repeater field, ahead of its rows, so a field script a row needs is loaded too. It handles:
- Adding new rows (clones template, replaces index placeholders)
- Removing rows (via delegated click handler)
- Works with dynamically added repeaters

**See Also:** [Component System Documentation](component_system.md) for using repeaters in component configuration.

---

## 4. Model Form Helpers

### Overview

Model Form Helpers are static methods in data model classes that render complete form field sets using FormWriter. They encapsulate field definitions, validation rules, and configuration within the model itself, following the DRY principle while maintaining MVC separation.

### Using Existing Model Form Helpers

Models with form helpers provide static methods like `renderFormFields()`:

**Address Form Example:**

```php
// In admin page, profile page, or any form
$formwriter = $page->getFormWriter('form1', [
    'model' => $address,
    'edit_primary_key_value' => $address->key
]);

$formwriter->begin_form();

// Single method call renders: country, address1, address2, city, state, zip
Address::renderFormFields($formwriter, [
    'required' => true,
    'include_country' => true,
    'include_user_id' => false,
    'model' => $address
]);

$formwriter->submitbutton('btn_submit', 'Submit');
$formwriter->end_form();
```

**PhoneNumber Form Example:**

```php
$formwriter = $page->getFormWriter('form1', [
    'model' => $phone_number,
    'edit_primary_key_value' => $phone_number->key
]);

$formwriter->begin_form();

// Single method call renders: country code, phone number
PhoneNumber::renderFormFields($formwriter, [
    'required' => true,
    'include_user_id' => false,
    'model' => $phone_number
]);

$formwriter->submitbutton('btn_submit', 'Submit');
$formwriter->end_form();
```

### Available Model Form Helpers

**Address::renderFormFields()**

```php
Address::renderFormFields($formwriter, [
    'required' => true,          // Make all fields required (default: true)
    'include_country' => true,   // Show country dropdown (default: true)
    'include_user_id' => false,  // Add hidden user_id field (default: false)
    'user_id' => $user->key,     // User ID value if include_user_id is true
    'model' => $address          // Address object for prepopulation (default: null)
]);
```

**Renders fields:**
- Country code dropdown
- Street address (required)
- Apt/Suite (optional)
- City (required)
- State/Province (required)
- Zip/Postcode (required)

**PhoneNumber::renderFormFields()**

```php
PhoneNumber::renderFormFields($formwriter, [
    'required' => true,          // Make all fields required (default: true)
    'include_user_id' => false,  // Add hidden user_id field (default: false)
    'user_id' => $user->key,     // User ID value if include_user_id is true
    'model' => $phone_number     // PhoneNumber object for prepopulation (default: null)
]);
```

**Renders fields:**
- Country code dropdown
- Phone number (required)

### Usage Patterns

**Admin Page (Edit Mode):**
```php
$address = new Address($address_id, TRUE);
$formwriter = $page->getFormWriter('form1', [
    'model' => $address,
    'edit_primary_key_value' => $address->key
]);

$formwriter->begin_form();
Address::renderFormFields($formwriter, [
    'required' => true,
    'include_country' => true,
    'include_user_id' => true,
    'user_id' => $user_id,
    'model' => $address
]);
$formwriter->submitbutton('btn_submit', 'Submit');
$formwriter->end_form();
```

**Profile Page (Optional Fields):**
```php
if(!Address::GetDefaultAddressForUser($user_id)) {
    $user_address = $user->address();
    Address::renderFormFields($formwriter, [
        'required' => true,
        'include_country' => true,
        'include_user_id' => false,
        'model' => $user_address
    ]);
}
```

**Product Registration (Create New):**
```php
PhoneNumber::renderFormFields($formwriter, [
    'required' => true,
    'include_user_id' => false,
    'model' => NULL  // No prepopulation for new records
]);
```

### Code Efficiency

Using Model Form Helpers significantly reduces code and improves maintainability:

**Manual field definitions:**
```php
// Manually defining multiple address fields requires ~33 lines
$country_codes = Address::get_country_drop_array2();
$formwriter->dropinput('usa_cco_country_code_id', 'Country', [
    'options' => $country_codes
]);
$formwriter->textinput('usa_address1', 'Street Address', [
    'maxlength' => 255,
    'validation' => ['required' => true]
]);
$formwriter->textinput('usa_address2', 'Apt, Suite, etc. (optional)', [
    'maxlength' => 255
]);
// ... 8 more fields ...
```

**Using Model Form Helper:**
```php
// Single method call - 6 lines total
Address::renderFormFields($formwriter, [
    'required' => true,
    'include_country' => true,
    'include_user_id' => false,
    'model' => $address
]);
```

### Architecture Principles

Model Form Helpers follow these principles:

1. **Encapsulation** - Model knows its own field structure
2. **No Direct Output** - Methods don't echo, they use FormWriter's methods
3. **Options Array** - Flexible configuration via `$options` parameter
4. **FormWriter Agnostic** - Works with any FormWriter implementation
5. **Consistent Naming** - Standard `renderFormFields()` method name

### Descriptor-Driven Forms (`fromDescriptor()`)

`fromDescriptor()` renders an entire form body from a single field declaration — the `input` map of a logic descriptor (`*_logic_descriptor()`). One declaration drives the rendered form, its client-side validation attributes, and the REST/AI surfaces, so the field list lives in exactly one place. This is what the [scaffolding generator](scaffolding.md) emits, and any logic file can adopt it.

```php
$formwriter = $page->getFormWriter('product_edit', [
    'model' => $product,
    'edit_primary_key_value' => $product->key,
]);

$formwriter->begin_form();
$formwriter->fromDescriptor(product_edit_logic_descriptor());  // every field, from one declaration
// Hand-added fields interleave freely — call order controls field order:
$formwriter->fileinput('prd_image', 'Image');
$formwriter->submitbutton('btn_submit', 'Save');
$formwriter->end_form();
```

It lives on `FormWriterV2Base`, so the `FormWriterV2HTML5` renderer inherits it — it is pure loop-and-dispatch over field methods the base already owns, with nothing renderer-specific to override.

**Descriptor entry shape** (keyed by field name, under the descriptor's `input`):

```php
'prd_name' => ['type' => 'string', 'required' => true, 'label' => 'Name'],
'prd_status' => ['type' => 'select', 'label' => 'Status', 'options' => [0 => 'Draft', 1 => 'Published']],
'prd_body' => ['type' => 'text', 'label' => 'Body', 'help' => 'Shown on the product page.'],
```

**Type → field dispatch:**

| Descriptor `type` | FormWriter field |
|---|---|
| `string` | text input |
| `email` | text input + email validation |
| `password` | password input |
| `int` | number input |
| `bool` | checkbox |
| `select` | select (`options` from the entry) |
| `text` | textbox (plain multiline; pass `htmlmode` for rich text, or `markdownmode` for markdown) |
| `date` | date input |

Per-entry extras pass straight through: `required` (toggles the required attribute), `label`, `placeholder`, and `help` (rendered as helptext). API/AI consumers ignore the FormWriter-only hints.

Two structural rules keep `fromDescriptor()` composable:

- **`edit_primary_key_value` is skipped** — `begin_form()` already emits it as a hidden field when you pass the `edit_primary_key_value` option, so it never renders as a visible input.
- **Unknown types are skipped silently** — a field with no descriptor type (file upload, rich-text widget, custom control) is simply not rendered, leaving you to hand-add it before or after the `fromDescriptor()` call.

---

## 5. Deferred Output Mode

Store form field HTML instead of echoing immediately. Essential for multiple forms in loops.

### When to Use

**Use deferred output:** Multiple forms in loops (inline action forms in listing pages)
**Use immediate output (default):** Single forms in views

### Basic Usage

```php
// Enable deferred mode
$form = $page->getFormWriter('form_' . $item->id, [
    'deferred_output' => true,
    'action' => '/admin/process?id=' . $item->id
]);

// Add fields (stored, not echoed)
$form->hiddeninput('action', '', ['value' => 'delete']);
$form->submitbutton('btn_delete', 'Delete');

// Get HTML as string
$html = $form->getFieldsHTML();
```

### Listing Page Example

```php
foreach ($items as $item) {
    $row = [];
    // ... add columns ...

    $form = $page->getFormWriter('delete_' . $item->id, [
        'deferred_output' => true,
        'action' => '/admin/process'
    ]);

    $form->hiddeninput('item_id', '', ['value' => $item->id]);
    $form->submitbutton('btn_delete', 'Delete');

    $row['action'] = $form->getFieldsHTML();
    array_push($rowvalues, $row);
}
```

### Compatibility

Works with all field types, validation, visibility rules, and custom scripts in both the HTML (`FormWriterV2HTML5`) and JSON (`FormWriterV2JSON`) renderers.

---

## 6. Field Visibility

**Feature:** FormWriter shows and hides fields from another field's value, with smooth fade transitions.

### Level 1: Convenience Rules (Auto-Generated)

**For show/hide based on another field's value**, define rules. FormWriter writes them as a JSON block beside the field, and `assets/js/joinery-forms.js` applies them:

```php
// Example: Show different fields based on question type
$formwriter->dropinput('question_type', 'Question Type', [
    'options' => [
        'text' => 'Text Answer',
        'multiple_choice' => 'Multiple Choice',
        'rating' => 'Rating Scale'
    ],
    'visibility_rules' => [
        'text' => [
            'show' => ['text_options', 'char_limit'],
            'hide' => ['choices_list', 'rating_scale']
        ],
        'multiple_choice' => [
            'show' => ['choices_list'],
            'hide' => ['text_options', 'char_limit', 'rating_scale']
        ],
        'rating' => [
            'show' => ['rating_scale'],
            'hide' => ['text_options', 'char_limit', 'choices_list']
        ]
    ]
]);

// Create the target fields (using their field IDs only)
$formwriter->textinput('text_options', 'Text Options');
$formwriter->textinput('char_limit', 'Character Limit');
$formwriter->textarea('choices_list', 'Multiple Choice Options');
$formwriter->dropinput('rating_scale', 'Rating Scale', [
    'options' => ['1-5' => '1-5 Stars', '1-10' => '1-10 Scale']
]);
```

**Notes:**
- Fields and their labels fade in/out smoothly (300ms CSS transition)
- **Automatic container detection** - Just use field IDs in rules, the system automatically targets `field_id_container` if it exists
- Works on page load and when select value changes
- No additional JavaScript needed

**How Container Detection Works:**
The visibility system automatically checks for `field_id_container` elements first. This is the standard FormWriter pattern where fields are wrapped in container divs.

#### Trigger types: select, checkbox, and radio

Any of three field types can be the **trigger** that drives show/hide. The only difference is how the current rule key is read; the `show`/`hide` target lists, container detection, and on-load evaluation are identical for all three.

| Trigger | Rule keys | Reads |
|---|---|---|
| `dropinput` (select) | the option values | the selected value |
| `checkboxinput` | `checked` / `unchecked` (plus optional `default`) | whether it's ticked |
| `radioinput` (or a `checkboxList` with `type='radio'`) | the option values | the chosen option's value |

A **checkbox** keys on its state, not its value:

```php
$formwriter->checkboxinput('entry_repeats', 'Repeats', [
    'visibility_rules' => [
        'checked'   => ['show' => ['rec_frequency', 'rec_interval', 'rec_ends']],
        'unchecked' => ['hide' => ['rec_frequency', 'rec_interval', 'rec_ends']],
    ],
]);
```

A **radio group** keys on the selected option value, exactly like a select:

```php
$formwriter->radioinput('rec_ends', 'Ends', [
    'options' => ['never' => 'Never', 'date' => 'On date', 'count' => 'After N occurrences'],
    'visibility_rules' => [
        'never' => ['hide' => ['rec_end_date', 'rec_count']],
        'date'  => ['show' => ['rec_end_date'], 'hide' => ['rec_count']],
        'count' => ['show' => ['rec_count'], 'hide' => ['rec_end_date']],
    ],
]);
```

**A multi-select checkbox list (`checkboxList` with `type='checkbox'`) cannot be a trigger** — it has no single current value. Attaching `visibility_rules` to one throws at generation time. It works fine as a show/hide *target*, and a single-select `type='radio'` list is a valid trigger.

**A malformed rules array throws `InvalidArgumentException` while the field renders**, rather than emitting a script that misbehaves in the browser. Three things are rejected: keying a checkbox on anything other than `checked`/`unchecked`/`default`; listing the same field under both `show` and `hide` for one value; and a field reference that is not a string. The message names the field and what was wrong with it. These are mistakes in the calling code, so the exception is meant to surface during development — catch it only if you are deliberately probing a form definition.

### Anything else: the page's own script file

FormWriter writes no inline script: the strict script policy (`csp_strict_scripts`, see [Settings § The strict script policy](settings.md#the-strict-script-policy)) refuses it, so behaviour that `visibility_rules` can't express goes in a script file the page loads, which finds its fields by id. A field id is the field name unless `id` is given, and every field's wrapper is `{name}_container`, so hiding the wrapper hides the label too.

```php
// adm/admin_settings_email.php: two pickers decide one section
echo '<script defer src="/assets/js/admin-settings-email.js?v='
    . (@filemtime(PathHelper::getIncludePath('assets/js/admin-settings-email.js')) ?: '1') . '"></script>';
```

Two common needs have options of their own:
- **A confirm on a submit button:** `'confirm' => 'Delete this row?'`, with `confirm_label` and `confirm_style` for the modal's confirm button. The button draws as `type="button"`, so it posts nothing until `assets/js/base.js` has checked the form's fields and the person has said yes; then it submits as itself, so its name and its `value` (an option too) are sent. A handler that must know the person confirmed can read that name and value: nothing else posts them.
- **A button that cannot be pressed twice:** `'busy' => 'Publishing…'`. Once its form is on its way, the button shows those words and is disabled (`data-jy-busy`).
- **A select that opens the chosen page:** `'navigate_on_change' => true` on a `dropinput` whose option values are paths on this site (`data-jy-navigate`). A value that isn't a path on this site is ignored.

`onclick`, `onchange` and `custom_script` are not options: passing one throws, naming what to use instead.

### Fade Effects

All visibility changes include smooth fade transitions:

**CSS Classes (automatically injected):**
```css
.fw-field-hidden {
  opacity: 0 !important;
  transition: opacity 0.3s ease-out;
  pointer-events: none;
}

.fw-field-visible {
  opacity: 1;
  transition: opacity 0.3s ease-in;
}
```

---

## 7. Validation Integration

FormWriter integrates with the **JoineryValidator** system for client-side validation and works seamlessly with model-based server-side validation.

### Validation Flow

```
User Input → JavaScript Validation → Form Submission
                 (client-side)         (errors blocked)
                      ↓
           Server Receives Data
                      ↓
          FormWriter Processes
                      ↓
     Model->prepare() → Server Validation
                      ↓
         Model->save() → Database
```

### The Error Summary Container

Every form emits one summary container immediately before its **first** submit
button (at the end of the form when there is no submit button):

```html
<div class="jy-error-summary" id="{form_id}_error_summary" role="alert" tabindex="-1" hidden>
  <p class="jy-error-summary-title"></p>
  <ul class="jy-error-summary-list"></ul>
</div>
```

Two producers fill it with identical markup. **Client side**, JoineryValidator
populates and reveals it when a submit attempt fails validation (see
[Validation § The Error Summary](validation.md#the-error-summary)). **Server
side**, a form rendered while carrying errors (`setErrors()`, or a `validate()`
that failed) renders the container unhidden with one item per failing field —
`<li><a href="#{target_id}">{label}</a> — {message}</li>` — so a server-rejected
save names its fields next to the submit button even when they are off screen.

Form options:

```php
$formwriter = new FormWriterV2HTML5('form1', [
    'error_summary' => false,                    // suppress entirely (compact inline forms)
    'error_summary_title' => 'Fix {n} things:',  // override the title; {n} = failing-field count
]);
```

`FormWriterV2JSON` emits no container — a JSON definition has no markup, and
the API error envelope already carries per-field messages for native
renderers.

### Multi-Action Forms (multiple submit buttons)

A form may carry more than one submit button (e.g. **Save**, **Save & Write to disk**, **Delete**). Two behaviors make these work the same whether or not the form has validation rules:

**The clicked button's name/value reaches the server.** The validator submits programmatically after validating, and the name of whichever button was clicked is preserved and posted exactly as native HTML submission would. Branch on it server-side as usual:

```php
$formwriter->submitbutton('btn_save', 'Save');
$formwriter->submitbutton('btn_save_and_write', 'Save & Write to disk');

// Server side:
if (isset($input['btn_save_and_write'])) { /* write to disk */ }
elseif (isset($input['btn_save']))       { /* plain save */ }
```

**A button can bypass client-side validation** with the `formnovalidate` option (alias `skip_validation`). Use it for Delete/Cancel actions that must fire even when required fields are empty — matching native HTML's per-button `formnovalidate`:

```php
$formwriter->submitbutton('btn_delete', 'Delete', ['formnovalidate' => true]);
```

Without this, every submit button triggers full form validation, so a Delete on a form with empty required fields would be blocked client-side. Server-side validation still applies — `formnovalidate` only skips the client check, so the server logic for that action must not assume the model is valid.

### Automatic Validation

FormWriter automatically generates validation rules from model `field_specifications`:

```php
// In /data/user_class.php
public static $field_specifications = array(
    'usr_email' => array(
        'type' => 'varchar(255)',
        'required' => true,
        'unique' => true,
        'validation' => array(
            'email' => true,
            'minlength' => 5,
            'maxlength' => 255
        )
    )
);

// In your form - NO validation setup needed!
$formwriter = $page->getFormWriter('user_form');
$formwriter->begin_form();

// Validation is AUTOMATIC from model specs!
$formwriter->textinput('usr_email', 'Email');
// ↑ Automatically validates as required, unique, email

$formwriter->end_form();
```

### Manual Validation Rules

For fields without model specs, add validation manually:

```php
$formwriter->textinput('custom_field', 'Custom Field', [
    'validation' => [
        'required' => true,
        'minlength' => 5,
        'maxlength' => 100
    ]
]);

// Or use shorthand for common types
$formwriter->textinput('email', 'Email', [
    'validation' => 'email',  // Shorthand
    'required' => true
]);
```

### Available Validation Rules

| PHP Rule Key | JS Rule | Usage | Example |
|------|------|-------|---------|
| `required` | `required` | Field must have value | `'required' => true` |
| `email` | `email` | Valid email format | `'validation' => 'email'` |
| `url` | `url` | Valid URL format | `'validation' => 'url'` |
| `phone` | `phone` | Valid phone number | `'validation' => 'phone'` |
| `number` | `number` | Numeric value only | `'validation' => 'number'` |
| `minlength` | `minlength` | Min character length | `'minlength' => 8` |
| `maxlength` | `maxlength` | Max character length | `'maxlength' => 255` |
| `min` | `min` | Min numeric value | `'min' => 0` |
| `max` | `max` | Max numeric value | `'max' => 100` |
| `matches` | `equalTo` | Must match another field | `'matches' => 'password'` |
| `pattern` | `pattern` | Regex match | `'pattern' => '/^[A-Z0-9]+$/'` |

**Note:** A `pattern` rule is one PHP regex used on both sides. Write it with any PHP delimiter and flags (`'#^sk_test_[a-z0-9]+$#i'`); the browser receives the bare source and the flags JavaScript shares (`i`, `m`, `s`, `u`) through `FormWriterV2Base::phpRegexToJs()`. Flags JavaScript lacks (`x`, `D`, `U`) apply on the server only.

**Note:** The `matches` rule value is a **field name** (e.g., `'password'`), not a CSS selector. FormWriter outputs it as `equalTo` in JavaScript, where `form.elements[name]` looks up the target field.

### Custom Error Messages

Add a `messages` sub-array alongside your validation rules:

```php
$formwriter->textinput('antispam_question', 'Verification', [
    'required' => true,
    'validation' => [
        'required' => true,
        'matches' => 'antispam_question_answer',
        'messages' => [
            'required' => 'This field is required.',
            'matches' => 'You must type the correct word here',
        ],
    ],
]);
```

Message keys correspond to the PHP rule keys (e.g., `'matches'` not `'equalTo'`). FormWriter maps them to the correct JS rule names automatically.

### Common Validation Patterns

**Email Signup Form:**

```php
$formwriter->textinput('email', 'Email', [
    'validation' => 'email',
    'required' => true
]);
$formwriter->passwordinput('password', 'Password', [
    'required' => true,
    'validation' => ['minlength' => 8]
]);
$formwriter->passwordinput('password_confirm', 'Confirm Password', [
    'required' => true,
    'validation' => ['matches' => 'password']
]);
```

**Product Form with Price:**

```php
$formwriter->textinput('product_name', 'Product Name', [
    'required' => true,
    'validation' => ['minlength' => 3]
]);
$formwriter->textinput('price', 'Price', [
    'required' => true,
    'validation' => [
        'number' => true,
        'min' => 0.01
    ]
]);
$formwriter->textinput('sku', 'SKU', [
    'required' => true,
    'validation' => ['pattern' => '/^[A-Z0-9\-]+$/']
]);
```

### Anti-Spam & Bot Protection

FormWriter provides three built-in methods for protecting public forms from bots. These are typically used together on forms accessible to non-logged-in users.

```php
if (!$is_logged_in) {
    $formwriter->antispam_question_input();  // Human verification question
    $formwriter->honeypot_hidden_input();    // Hidden field trap for bots
    $formwriter->captcha_hidden_input();     // CAPTCHA integration
}
```

**`antispam_question_input($type)`** — Renders a text field asking the user to type a specific word (configured in Settings as `anti_spam_answer`). Automatically registers `required` and `matches` validation rules so `end_form()` outputs the JS validation. Pass `'blog'` for comment forms (uses `anti_spam_answer_comments` setting).

**`honeypot_hidden_input()`** — Renders a hidden field that bots tend to fill in. Server-side logic rejects submissions where this field has a value.

**`captcha_hidden_input()`** — Renders CAPTCHA integration if configured in settings.

**Skip for logged-in users:** These protections are unnecessary for authenticated users — wrap them in a `!$is_logged_in` check.

### Checking a Field Only Once It Changes

`$formwriter->validateWhenChanged('name')` makes the browser check that field's rules
only once its value differs from the one the page was drawn with. It is for a field
that shows a stored value whose rule may be newer than the value (the settings
renderer marks every setting with a rule). Never use it on a field a new record must
fill in: a blank required field is unchanged, and would pass.

### Server-Side Validation

**Always validate on the server - never trust client-side validation alone!**

```php
// In logic file
$user = new User(NULL);
$user->set('usr_email', $_POST['email']);
$user->set('usr_username', $_POST['username']);
$user->set('usr_password', $_POST['password']);

try {
    // Server-side validation from field_specifications
    $user->prepare();

    // Save to database
    $user->save();

    return LogicResult::render(['message' => 'User created successfully']);
} catch (DisplayableUserException $e) {
    // User-friendly error message
    return LogicResult::error($e->getMessage());
} catch (SystemBaseException $e) {
    // System error - log it
    error_log($e->getMessage());
    return LogicResult::error('An error occurred while processing your request');
}
```

**For complete validation system documentation**, see **[validation.md](validation.md)**

---

## 8. Best Practices

### Security

1. **Always use FormWriter** - Never build forms manually
   - CSRF token emission (opt-in verification)
   - Proper input sanitization
   - XSS prevention with `htmlspecialchars()`

2. **Always validate server-side** - Never trust client validation alone
   ```php
   // In logic file
   $result = profile_logic($_GET, $_POST);
   // Logic handles validation via model->prepare()
   ```

### Performance

1. **Use visibility_rules** for every show/hide
   - Less code to maintain
   - Automatic validation of rules
   - Consistent behavior

2. **Put anything else in the page's own script file** (§ 6), never in the form

### Labels, Help Text, and Option Values Are Always HTML-Escaped

FormWriter passes every label, every `helptext`, and every select/radio option value through `htmlspecialchars()`. HTML tags inside any of these — `<strong>`, `<em>`, `<code>`, `<span>`, `<a>`, etc. — render as literal escaped text, not as markup. This is intentional and safe-by-default: any caller may interpolate dynamic or user-supplied data into these strings, and escaping prevents that from becoming an injection vector. Use **plain text only** in labels, help text, and option arrays.

```php
// ✅ CORRECT — plain text
$formwriter->radioinput('install_mode', 'Install Type', [
    'options' => [
        'fresh' => 'Fresh install — empty site with default schema',
        'bare'  => 'Bare instance — no site install',
    ]
]);

// ❌ WRONG — renders as "&lt;strong&gt;Fresh install&lt;/strong&gt; — ..."
$formwriter->radioinput('install_mode', 'Install Type', [
    'options' => [
        'fresh' => '<strong>Fresh install</strong> — empty site',
    ]
]);

// ❌ WRONG — helptext shows the literal "<span ...>set</span>" tags as text
$formwriter->passwordinput('client_secret', 'Client Secret', [
    'helptext' => '<span style="color:green;">set</span>',
]);

// ✅ CORRECT — plain text help
$formwriter->passwordinput('client_secret', 'Client Secret', [
    'helptext' => 'From the app registration page.',
]);
```

There is no HTML opt-in for these fields. If a field genuinely needs rich help (a link, emphasis), render that markup yourself in the view outside the FormWriter call — do not try to smuggle it through `helptext`.

### Section Dividers Within a Form

To visually group related fields inside a long form, output a `<label>` element as a section heading. Do not use `<p>` tags (wrong spacing in Bootstrap form context) or `<h*>` tags (wrong semantic weight).

```php
echo '<label class="form-label fw-semibold d-block mt-4">Server Settings</label>';
$formwriter->textinput('mgn_hostname', 'Hostname');
$formwriter->numberinput('mgn_port', 'Port');

echo '<label class="form-label fw-semibold d-block mt-4">Credentials</label>';
$formwriter->textinput('mgn_user', 'Username');
$formwriter->passwordinput('mgn_pass', 'Password');
```

The first section heading omits `mt-4` if it appears at the very top of the form (no preceding fields to separate from).

### Maintainability

1. **Document complex visibility rules**
   ```php
   // Show shipping fields for physical products only
   'visibility_rules' => [
       'physical' => ['show' => ['weight', 'dimensions']],
       'digital' => ['hide' => ['weight', 'dimensions']]
   ]
   ```

2. **Test with hidden fields**
   - Ensure form submission works with hidden fields
   - Validate that required fields aren't hidden by default

3. **Use consistent field naming**
   - Prefix with model: `usr_email`, `pro_name`
   - Use underscores not hyphens: `first_name` not `first-name`

4. **Container handling**
   - **In visibility_rules:** Just use field IDs (e.g., `'user_email'`) - container detection is automatic
   - **In form-level scripts:** Target `field_id_container` elements to hide both label and field together
   - FormWriter automatically wraps fields in containers, so `_container` elements always exist
   - Example: `document.getElementById("user_email_container")` hides the field + label

---

## 9. Advanced Features

### CSRF Protection (opt-in)

A CSRF token is **emitted** automatically into every POST form, but the platform does
**not** verify it for you. Verification is opt-in: a token is only checked when a handler
calls `validateCSRF()`. There is no framework-wide enforcement in the dispatch path, and CSRF
is generally **unnecessary for authenticated/admin forms** (anything behind a login) — reach
for it only on the rarer cases where you specifically want it (e.g. a sensitive unauthenticated
POST).

Two things do run platform-wide, neither of which changes a submission's outcome:

- **The session cookie is `SameSite=Lax`**, so a browser does not attach it to a
  cross-site POST at all. That is what makes opt-in verification tolerable today.
- **Every form POST is shadow-checked.** A submission whose token would not have
  passed is written to the error log as `[CSRF_SHADOW]` with the reason (absent,
  mismatched, expired) and the path. Nothing is refused; the log is how the real
  shape of the problem gets measured before enforcement is turned on.

An action a user triggers is never a link — see
[Actions are buttons, not links](#actions-are-buttons-not-links) below.

```php
// The token is rendered into the form automatically — nothing to enable.
$formwriter = new FormWriterV2HTML5('form', ['method' => 'POST']);

// To actually enforce it, opt in by calling validateCSRF() in your handler:
require_once(PathHelper::getIncludePath('includes/FormWriterV2HTML5.php'));

if (LibraryFunctions::isFormSubmission()) {
    $formwriter = new FormWriterV2HTML5('form');

    if (!$formwriter->validateCSRF($input)) {
        return LogicResult::error('Security token expired. Please refresh and try again.');
    }

    // Continue processing...
}
```

**Token behaviour (when you opt in):**
- Session-based storage
- Per-form ID tokens
- 2-hour default lifetime
- One-time use tokens
- Automatic cleanup of expired tokens

> CSRF is forced **off** in JSON mode regardless — API requests authenticate via key headers,
> which browsers never attach cross-origin.

### Actions are buttons, not links

Deleting, undeleting or reassigning something is a POST. Never a link.

A link is a GET, and a browser performs a GET whenever it is told to — by
another site, by a prefetcher, by anything that follows an href — carrying the
session cookie along. A POST form is not something another site can make the
browser submit, because the session cookie is `SameSite=Lax` and simply is not
sent cross-site. That is the whole reason for the rule.

In an `altlinks` list, describe the action instead of linking to it:

```php
// Somewhere to go — a plain string, rendered as a link
$options['altlinks']['Edit'] = '/plugins/joinery_blog/admin/admin_post_edit?pst_post_id=' . $post->key;

// Something to do — an array, rendered as a submit button in its own form
$options['altlinks']['Soft Delete'] = array(
    'post'    => '/plugins/joinery_blog/admin/admin_post',
    'hidden'  => array('action' => 'delete', 'pst_post_id' => $post->key),
    'confirm' => 'Delete this post?',      // optional
);
```

Outside an `altlinks` list — inline in a table cell, say — `AdminPage::action_button()`
renders the same thing:

```php
echo AdminPage::action_button('Delete', '/admin/admin_conversation', array(
    'hidden'  => array('action' => 'delete_message', 'msg_message_id' => $msg->key),
    'class'   => 'btn btn-link btn-sm',
    'confirm' => 'Delete this message?',
));
```

The handler needs nothing special — it is an ordinary POST:

```php
if ($input['action'] == 'delete') {
    $post->assert_can_write($session);
    $post->soft_delete();
    return LogicResult::redirect('/plugins/joinery_blog/admin/admin_posts');
}
```

Handle the action **before** any generic form-save path in the same file, and
return or exit from it. A delete POST would otherwise fall through into a
`isFormSubmission()` branch and save the record it was meant to remove.

### Writes the server makes on its own

A page view sometimes writes without anyone asking: an error or a request is
recorded, a row is reconciled against a remote fact, a payment gateway's
redirect back becomes an order. Those cannot be POSTs — nobody submitted
anything — so they say so explicitly:

```php
SystemBase::server_initiated_write(function () use ($log) {
    $log->save();
});
```

**This is not the fix for a refused save.** If a save is being refused during a
page view, the answer is almost always that the thing doing the saving should be
a POST. Reaching for this to silence the refusal converts a caught bug into a
shipped one.

The test is not "is this write deliberate?" — every write is. It is "would this
still happen if nobody had asked for anything?" Four shapes qualify:
observation (a log row the page would render fine without), reconciliation (a
local row brought into line with a remote fact), a third-party redirect landing
back here (payment gateway, OAuth provider), and lazy processing (work a
scheduled task would otherwise have done). A user clicking something is none of
them.

Every caller is enumerated in `tests/unit/core_api_mechanical_test.php`, which
fails on a new one — adding to that list is meant to be a deliberate act.

### Automatic Local Time Conversion

FormWriter automatically converts UTC DateTime objects to the user's local timezone for display:

```php
// In view - DateTime objects auto-converted to user's timezone!
$formwriter = $page->getFormWriter('form1', [
    'model' => $event  // DateTime fields in model are auto-converted
]);

$formwriter->begin_form();
$formwriter->datetimeinput('evt_start_time', 'Event Start Time');
$formwriter->end_form();
```

**How it works:**
1. `export_as_array()` creates DateTime objects with UTC timezone
2. FormWriter detects DateTime objects in values
3. Converts from UTC to user's timezone automatically
4. Formats as `Y-m-d H:i:s` for display

### Debug Mode

Enable console logging during development:

```php
$formwriter = $page->getFormWriter('form1', [
    'debug' => true  // Logs validation detection to console
]);
```

**Console output:**
```javascript
=== FormWriterV2 DEBUG ===
Form ID: form1
🔍 Automatic Model Validation Detected:
  ✓ usr_email → Model: User {required: true, email: true}
  ✓ usr_username → Model: User {required: true, minlength: 3}
✓ Validation rules applied
```

### Error Handling

FormWriter stores validation errors internally:

```php
// In logic file
if (!$formwriter->validate($_POST)) {
    $errors = $formwriter->getErrors();
    // Returns:
    // [
    //     'field_name' => ['Error message 1', 'Error message 2']
    // ]

    return LogicResult::error('Validation failed', ['errors' => $errors]);
}
```

**Methods available:**
- `hasErrors()` - Check if any errors exist
- `getErrors()` - Get all errors
- `getFieldErrors($field)` - Get errors for specific field
- `setErrors($errors)` - Set errors manually
- `addError($field, $message)` - Add single error
- `clearErrors()` - Clear all errors

---

## Summary

FormWriter provides:
- Consistent, secure form generation
- CSRF token emission (opt-in verification)
- Automatic validation from models
- Automatic value filling
- Automatic timezone conversion
- Dynamic field visibility with smooth transitions
- No inline script: field scripts are files, their settings are data on the page
- Markup that every theme styles with its own CSS
- Accessibility features
- Model Form Helpers - Reusable form field sets from data models

**Key Features:**
- **Clean API** - Options arrays for readable, maintainable code
- **Auto-detection** - Minimal boilerplate code required
- **Model Integration** - Works directly with model field specifications
- **CSRF Protection** - Token emitted automatically on POST forms; verification is opt-in via `validateCSRF()`
- **Validation** - Single source of truth in model definitions

**For more information:**
- [Model Form Helpers](#4-model-form-helpers) - Encapsulated field definitions in models
- [Validation System](validation.md) - Complete validation documentation
- [Admin Pages](admin_pages.md) - Using FormWriter in admin interfaces

---

## 10. Architecture: Base Class vs. Renderers

The FormWriter v2 system uses a **prepare/render split** so a form behaves the same as HTML and as JSON.

### How It Works

All behavioral logic (value resolution, state determination, option normalization) lives in `FormWriterV2Base`. Subclasses are responsible **only** for the output.

```
FormWriterV2Base (concrete output methods)
  └── outputCheckboxInput($name, $label, $options)
        ├── prepareCheckboxData(...)  →  $data array  [ALL logic here]
        ├── renderCheckboxInput($data)  ←  abstract, subclass implements
        └── handleOutput(...)

FormWriterV2HTML5::renderCheckboxInput($data)     ── HTML only
```

### Writing a Renderer

Implement only `render*()` methods. Never implement `output*()` methods. The base class handles all data preparation.

```php
class FormWriterV2MyFormat extends FormWriterV2Base {
    protected function renderTextInput($data) {
        $class = $data['class'] ?: 'my-input-class';
        $html = '<div class="my-wrapper">';
        $html .= '<label>' . htmlspecialchars($data['label']) . '</label>';
        $html .= '<input type="' . htmlspecialchars($data['type']) . '"';
        $html .= ' name="' . htmlspecialchars($data['name']) . '"';
        $html .= ' value="' . htmlspecialchars($data['value']) . '"';
        if ($data['required']) $html .= ' required';
        if ($data['disabled']) $html .= ' disabled';
        $html .= '>';
        $html .= '</div>';
        return $html;
    }
    // ... implement all other render*() methods
}
```

### $data Array Keys per Field Type

| Method | Key fields in `$data` |
|--------|----------------------|
| `renderTextInput` | `name, label, id, value, type, placeholder, class, readonly, disabled, autofocus, required, autocomplete, pattern, min, max, step, minlength, maxlength, prepend, has_errors, errors, helptext` |
| `renderPasswordInput` | Same as textInput + `strength_meter`, `rows` (textarea), `stored` / `resettable` / `stored_required` (the locked stored-credential field) |
| `renderNumberInput` | Same as textInput (type='number') |
| `renderDropInput` | `name, label, id, value, options_list ([value=>label]), empty_option, class, multiple, disabled, required, navigate_on_change, ajaxendpoint, has_errors, errors, helptext, visibility_rules` |
| `renderCheckboxInput` | `name, label, id, checked_value, is_checked, class, disabled, required, has_errors, errors, helptext, visibility_rules` |
| `renderRadioInput` | `name, label, value, options_list, class, disabled, required, has_errors, errors, helptext` |
| `renderDateInput` | `name, label, id, value (YYYY-MM-DD), class, min, max, readonly, disabled, required, has_errors, errors, helptext` |
| `renderTimeInput` | `name, label, id, value, hour, minute, ampm, class, readonly, disabled, has_errors, errors, helptext` |
| `renderDateTimeInput` | `name, label, date_name, time_name, date_value, time_value, hour, minute, ampm, class, readonly, disabled, date_errors, time_errors, helptext` |
| `renderFileInput` | `name, label, id, class, accept, multiple, disabled, required, has_errors, errors, helptext` |
| `renderHiddenInput` | `name, id, value` |
| `renderSubmitButton` | `name, label, id, class, disabled, confirm, formnovalidate` |
| `renderTextarea` | `name, label, id, value, placeholder, class, rows, cols, readonly, disabled, required, minlength, maxlength, has_errors, errors, helptext` |
| `renderCheckboxList` | `name, label, id, options_list, checked (array), disabled (array), readonly (array), type, has_errors, errors, helptext` |
| `renderTextbox` | `name, label, id, value, class, rows, htmlmode, editor_view, editor_cleanup, readonly, disabled, has_errors, errors, helptext` |
| `renderImageInput` | `name, label, id, value, images, preview_size, class, disabled, has_errors, errors, helptext` |

### Adding a New Option

To add a new option (e.g., `'autocapitalize'`), change only one place — the `prepare*Data()` method in `FormWriterV2Base`. The renderer automatically receives it in `$data` and can use it.

```php
// In FormWriterV2Base::prepareTextData():
'autocapitalize' => $options['autocapitalize'] ?? '',

// In any renderer:
if ($data['autocapitalize']) {
    $html .= ' autocapitalize="' . htmlspecialchars($data['autocapitalize']) . '"';
}
```

---

## 11. JSON Output Mode (Server-Driven Forms)

**The rule: a form is defined in one function in its logic file; the view and the API both call it — views contribute only layout and web-only widgets.**

Everything else in this section is mechanics that follow from that sentence. The builder function can only use what's passed in, so the acting user and request input are parameters; computed option lists must be reachable from it, so they live in helpers in the logic file; things that can't serialize (JavaScript hooks, bot defences, file inputs) can't go inside it — and `FormWriterV2JSON` throws if they do, so violations fail loudly rather than quietly. New forms follow the rule from the start; a view that still declares fields inline is brought under the rule the next time it's modified. Following it is what makes serving any form to a native app a five-minute change instead of a refactor.

`FormWriterV2JSON` is the renderer that makes the rule pay: it serializes a form as a JSON-encodable **definition** — fields, labels, prefilled values, validation rules, visibility rules — instead of HTML. Native apps fetch definitions from `GET /api/v1/form/{action_name}` and render every form with one generic renderer, so a form changes once, server-side, and the web page and the apps all pick it up. (Endpoint details: [docs/api.md](api.md#form-definition-endpoint).)

Because of the prepare/render split, JSON mode inherits all behavioral logic — model autofill, validation auto-detection from `$field_specifications`, value resolution, visibility rules — for free. Each `render*($data)` appends the prepared data to the definition; `getDefinition()` returns the result.

### Form Builder Companions

The form's one function is its **builder**, named `{action}_logic_form()` in the action's logic file (mirroring the `_api()` companion convention):

```php
// In logic/account_edit_logic.php
function account_edit_logic_form($formwriter, $user = null, $input = []) {
    if ($user) {
        $formwriter->set_model($user);   // builder owns prefill
    }
    $formwriter->textinput('usr_first_name', 'First Name', ['maxlength' => 255]);
    // ... fields ...
    $formwriter->submitbutton('btn_submit', 'Submit');
}
```

- `$formwriter` — any FormWriter implementation. The web view calls the builder with the page's FormWriter (between `begin_form()`/`end_form()`); the API calls it with `FormWriterV2JSON`.
- `$user` — the acting user for prefill and conditional fields (null for sessionless forms like `register`).
- `$input` — request parameters (the web view passes `array_merge($_GET, $_POST)`, the API endpoint passes `$_GET`), for forms that carry request context such as `password_reset_2`'s `act_code`.

Keep web-only concerns **out of the builder** and in the web view: bot defences (`antispam_question_input()`, `honeypot_hidden_input()`, `captcha_hidden_input()`), layout markup, and links. `FormWriterV2JSON` throws if a builder uses them.

The exposure rule: `GET /api/v1/form/{action}` serves the form iff both `{action}_logic_descriptor()` and `{action}_logic_form()` exist.

### Post-Construction Value Binding

Builders own prefill, so `FormWriterV2Base` supports binding values after construction (all renderers, web included):

```php
$formwriter->set_values(['usr_city' => 'Austin']);  // merges over existing values
$formwriter->set_model($user);                       // binds export_as_array()
```

Call before adding fields — fields capture their value when created. Both apply the same UTC→local timestamp conversion construction-time values receive.

### Definition Schema (v1)

```json
{
  "schema_version": 1,
  "form": {
    "name": "account_edit",
    "submit_to": "/api/v1/action/account_edit",
    "submit_label": "Submit"
  },
  "fields": [
    {"type": "hidden", "name": "edit_primary_key_value", "value": "123"},
    {"type": "text", "name": "usr_first_name", "label": "First Name",
     "value": "Jeremy", "required": true,
     "validation": {"required": true, "maxlength": 64}},
    {"type": "drop", "name": "usr_timezone", "label": "Your Time Zone",
     "value": "America/Chicago", "options": {"America/Chicago": "..."}}
  ]
}
```

- `schema_version` is an integer; changes within a version are additive-only. Renderers seeing a higher version than they support fall back per form ("update the app or use the website").
- Keys whose value is empty/false are omitted — absence of a flag means false.
- Common keys: `type`, `name`, `label`, `value`, `required`, `readonly`, `disabled`, `helptext`, `placeholder`, `validation` (rule-name object, same rules the web JS receives; the server-only `unique` rule is never serialized), `visibility_rules` (verbatim — see [Field Visibility](#6-field-visibility)).
- Purely cosmetic HTML keys (`class`, `id`, `autofocus`) are not serialized.
- Submissions go to the normal action endpoint (`POST /api/v1/action/{action}`) as a JSON body whose keys and value shapes are identical to the web form's POST. Validation failures come back as the action API's 422 `validation_errors` map, keyed by field name.

### Field Types in JSON Mode

| FormWriter method | JSON `type` | Notes |
|---|---|---|
| `textinput` | `text` | HTML subtypes (`email`, `url`, ...) serialize as `input_type`; `prepend`, `pattern`, `min`/`max`/`step`, `minlength`/`maxlength` included |
| `passwordinput` | `password` | `strength_meter` flag, `stored` (a credential is held: draw it locked), `rows`; the value is **never** serialized |
| `numberinput` | `number` | `min`/`max`/`step` |
| `textarea` | `textarea` | |
| `dropinput` | `drop` | `options`, `empty_option`, `multiple`; `ajaxendpoint` serializes as `search_endpoint` |
| `checkboxinput` | `checkbox` | `checked` (bool), `value` (ticked when it equals `checked_value`), `checked_value` (default `'1'`), `switch`, `visibility_rules` |
| `radioinput` | `radio` | `options`, `disabled_values`, `visibility_rules` |
| `checkboxList` | `checkbox_list` | `options`, `checked`, `disabled_values`, `readonly_values`, `list_type`, `visibility_rules` (`list_type='radio'` only); submits an array under the field name |
| `dateinput` | `date` | submits `name` => `YYYY-MM-DD` |
| `timeinput` | `time` | submits `name` => `HH:MM` (24-hour), same as the web widget's hidden input |
| `datetimeinput` | `datetime` | compound submit contract via `submit_parts` (below) |
| `hiddeninput` | `hidden` | round-trips values, including the automatic `edit_primary_key_value` |
| `submitbutton` | — | becomes form-level `submit_label`; one submit per form (a second throws) |

**Datetime submit contract.** A `datetime` field lists its `submit_parts` — the same multi-part POST keys the web form produces, so `FormWriterV2Base::process_datetimeinput()` and logic files work unchanged:

```json
"submit_parts": {
  "date":   "evt_start_dateinput",        // YYYY-MM-DD
  "hour":   "evt_start_timeinput_hour",   // 1-12
  "minute": "evt_start_timeinput_minute", // 0-59
  "ampm":   "evt_start_timeinput_ampm"    // AM | PM
}
```

Values are in the user's timezone, exactly as on the web.

**Visibility-trigger read semantics (native parity).** `visibility_rules` serialize verbatim on `drop`, `checkbox`, `radio`, and radio `checkbox_list` fields. The generic native renderer must read the current rule key the same way the web does, by the trigger's type: a `drop`/`radio` keys on the selected option value, and a `checkbox` keys on `checked` / `unchecked`. Targets resolve by field name, exactly as in [Field Visibility](#6-field-visibility). This keeps web and native forms in lockstep with no schema change.

**Unsupported — throws at definition time.** `fileinput`, `imageinput`, `textbox` (rich text), `repeater`, `imageselector`, `colorpicker`, and a field handed a script option (`onclick`, `onchange`, `custom_script`, which no writer accepts) throw in JSON mode, so a non-serializable builder is caught in development rather than silently degraded in production. `visibility_rules` are fine — they are declarative data and serialize verbatim.

**CSRF is forced off** in JSON mode: API requests authenticate via key headers, which browsers never attach cross-origin, and the CSRF token is bound to a web session API clients do not have.

### Forms Currently Exposed

`register`, `account_edit`, `password_edit`, `contact_preferences`, `password_reset_1`, `password_reset_2`. Login is intentionally **not** server-driven — it is the fixed two-field bootstrap contract of the auth endpoint, rendered natively.

Any other action opts in by adding its `_logic_form()` builder and updating its web view to call the same builder — no core changes needed.
