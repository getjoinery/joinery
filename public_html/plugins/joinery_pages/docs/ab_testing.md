# A/B Testing

Multi-armed bandit (epsilon-greedy) A/B testing, part of the Joinery Pages plugin. Tests attach to **entities** — any `SystemBase` data class that opts in; that is `Page`. A block (`PageContent`) cannot be tested on its own; a page's layout can (see Layout tests). No per-test code: admins configure variants and crown winners from a reusable admin panel.

- Server-side assignment, server-side reward tracking.
- Sticky cookie persists a visitor's variant for 30 days.
- Pages rendering a tested entity automatically bypass the static cache.
- Bot traffic is filtered by `SessionControl::crawlerDetect()` — both trials and rewards inherit this filter by construction.

Spec: `/specs/ab_testing_framework.md`.

## Opting an entity in

Add two static properties to the data class. No schema change on the entity's own table — all bandit state lives in `abx_ab_tests` and `abv_variants`.

```php
class Post extends SystemBase {
    public static $ab_testable = true;
    public static $ab_testable_fields = ['pst_title', 'pst_body', 'pst_cta_text'];
    // rest unchanged
}
```

## Wiring the render hook

One call in the public view, **before** any testable field is read:

```php
$post = new Post($id, TRUE);
AbTest::apply_variant($post);   // no-op if no active test
echo $post->get('pst_title');   // returns the variant's override if one is assigned
```

`apply_variant()` is a no-op if:
- the entity's class has no `$ab_testable` property,
- no test row is attached to `(entity_type, entity_id)`,
- or the test status is not `active`.

When active, it keeps the page out of the static cache (`StaticPageCache::skipThisRequest()`), reads / writes the `ab_{test_id}` cookie, stashes the assignment, and overrides the entity's fields in memory.

## Mounting the admin panel

On the entity's existing admin edit page:

```php
if (!empty(Page::$ab_testable)) {
    AbTestVersionsPanel::render('Page', $page_id);
}
```

The panel renders:
- Status header (draft / active / paused / crowned).
- Activate / Pause / Crown buttons.
- Leaderboard: trials, rewards, rate per variant; leader highlighted.
- Variants CRUD — inputs auto-generated from `$ab_testable_fields`.
- Test settings (conversion event type, epsilon, cold-start threshold).
- Reset-counters button (explicit on-demand zeroing — otherwise counters persist across pause/activate cycles).
- Finished tests, newest first: each one's counts, its winner and what each variant changed, to read only.

An entity has one test at a time. Crowning a variant finishes the test: no action changes it after that, and the panel offers to start another.

The global cross-entity list is at `/plugins/joinery_pages/admin/admin_ab_tests`. A test whose entity class has not opted in does not run (`AbTest::can_test()`): no variant is shown, nothing is counted, and the list says `ended` unless it has a winner. An entity class outside this plugin that opts in needs the plugin active: `AbTest` and the panel resolve only then.

## Cache lifecycle

A lifecycle transition drops every kept copy under the addresses the entity may show on (`kept_page_roots()`: its plugin area or its `$url_namespace`) and `/`. An entity that names none falls back to `StaticPageCache::clearAll()`.

| Event | Cache action |
|-------|--------------|
| Created (draft) | — |
| Activated | invalidate the page's address (or clearAll) |
| Paused | invalidate the page's address |
| Crowned | invalidate the page's address |
| Deleted (was active) | invalidate the page's address |
| Variant add/edit (while active) | — (the page is never kept) |

A page with an active test is built for each visitor and leaves no copy, whoever asks and with whatever query. Invalidating drops every copy of the page's address made before the test, those made with a query included (`StaticPageCache::invalidatePath()`).

## Cookie semantics

- Name: `ab_{test_id}`
- Value: `{variant_id}`
- TTL: 30 days, rolling per-visitor
- Flags: `Secure; HttpOnly; SameSite=Lax; Path=/`

SameSite=Lax is deliberate — it lets the assignment persist on top-level navigation from email, search, and social, which is what attribution needs.

## Reward attribution

Rewards are attributed to the variant the visitor's cookie points to on the conversion event, regardless of which page they converted on. This is **exposure-based attribution** — the standard for A/B tests — not causal measurement. A visitor who saw variant B on page X and converts later on page Y attributes that conversion to B.

Trials and rewards both go through `SessionControl::save_visitor_event()`, so they share a single bot filter and a single eligibility criterion. The ratio `rewards / trials` is always computed over the same population.

## Layout tests

Pages are testable on `pag_title` and `pag_component_layout`. Reorder / show-hide / swap / replace all map to different values of the same JSON array — no special framework support needed.

## Side-effects caveat

Entity `save()` implementations used by `$ab_testable` classes must not perform external side effects (email, webhook, outbound API) — the crown action wraps the parent-save in a DB transaction, and side effects fire regardless of rollback. `Page` only writes to the DB.
