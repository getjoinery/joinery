# SEO & Social Metadata

SEO and Open Graph / Twitter Card tags are emitted from a single point — `PublicPageBase::global_includes_top()`. Every public view on every theme funnels through this method. Themes and plugin views **must not** emit `<title>`, `<meta name="description">`, `og:*`, `twitter:*`, or `<link rel="canonical">` themselves; doing so produces duplicate tags.

## Storage and precedence

SEO values are resolved per-request through a four-level fallback chain:

1. **`seo_page_metadata` row** (admin override, keyed by canonical request path)
2. **`$options` passed to `public_header()`** (entity content for entity pages; nothing for static pages)
3. **Inferred value** (computed by `SeoPageMetadata::infer_for_request()`)
4. **Site setting** (`site_name`, `site_description`, `preview_image`)

A row in `spm_seo_page_metadata` with sparse, all-NULL fields contributes nothing — each field falls through individually. Only when a column is non-NULL does the override win for that field.

### Single emitter

`PublicPageBase::global_includes_top()` is the sole emission point for:

- `<title>`
- `<meta name="description">`
- `<meta name="robots">` (auto-emits `noindex` when `is_valid_page === false`, the `noindex` option is set, or `spm_noindex` is true). Saving or deleting a row drops the page cache's copies of its page, so the change shows at once
- `<link rel="canonical">`: the site's address and the request path, with no query string (`og:url` carries the same). A page is identified by its path; what follows the `?` is one visit's state and is never published as the page's address. A page whose address is not its path here gives it whole in `canonical_url`. The documentation does: every site serves a copy of it, and each document names the one at developers.getjoinery.com (`DocsScanner::published_address()`), so the copies do not compete with it. The page `/` shows (`alternate_homepage` set to a plugin's page, such as `/page/home`) names `/`, and the sitemap lists it only as `/` (`SeoPageMetadata::is_homepage_copy()`). The documentation of a plugin Joinery does not publish, or of a local fork, names the site's own address.
- `<meta property="og:title">`, `og:description`, `og:url`, `og:type`, `og:site_name`, `og:locale`, `og:image`
- `<meta name="twitter:card">` (auto-selects `summary_large_image` when a preview image is present, otherwise `summary`), `twitter:title`, `twitter:description`, `twitter:image`

The legacy `description` option key is accepted as an alias for `meta_description`. Both old and new views work; new code should use `meta_description`.

## Zero-config inference

All inference logic lives as static methods on `SeoPageMetadata` (`data/seo_page_metadata_class.php`). A fresh deployment with zero override rows still emits distinct, useful SEO tags:

| Field | Inference rule |
|---|---|
| `title` | Static path: humanize the last path segment (`/about-us` → `About Us`). Known acronyms preserved (`API`, `FAQ`, `SEO`, `URL`, `RSS`, `JSON`, etc.). Namespaced plugin views prepend the plugin display name when distinct. Path `/` returns NULL (falls through to `site_name`). |
| `meta_description` | If `$options['entity_body_html']` is present, parse it as a browser does and take only what a reader sees (`SeoPageMetadata::visible_dom()` drops style, script, noscript, template and form elements and comments), keep a space at each block or line break, collapse whitespace, multi-byte-safe truncate at a word boundary to ~160 chars. Static paths fall through to `site_description`. |
| `preview_image` | If `$options['entity_body_html']` is present, extract the first `<img src="...">` a reader sees, outside any form or script (data URIs and tracking-pixel patterns skipped). Falls through to `site_preview_image`. |
| `og_type` | Maps `$options['entity_type']`: `post` / `event` / `video` → `article`; `product` → `product`; everything else → `website`. |

All resolved image URLs and the canonical URL are absolutized via `SeoPageMetadata::absolutize_url()` before emission — Facebook and Twitter reject relative `og:image` URLs.

### Title format

Site-wide title format is hardcoded as `{title} | {site_name}` inside `SeoPageMetadata::apply_title_format()`. When the resolved title equals `site_name` (e.g. the homepage with no inference hit), the format is skipped to avoid `Joinery | Joinery`. A deployment that wants a different separator should patch the `TITLE_FORMAT` constant on `SeoPageMetadata` or override `apply_title_format()` — this is not a setting.

## `$options` keys recognised by `public_header()`

| Key | Purpose |
|---|---|
| `title` | Page title override (still subject to DB row override) |
| `meta_description` | Page description override |
| `og_title` / `og_description` | Separate social-card copy (rarely needed) |
| `og_type` | OG type override (else inferred from `entity_type`) |
| `preview_image_url` | OG/Twitter image override |
| `entity_type` | A registered entity type: core's `post`, `page`, `video`, `mailing_list`, or one a plugin registers (`event`, `location`, `product`, `forum_topic`) — drives `og_type` inference and surfaces in admin UI |
| `entity_body_html` | Body content (HTML) for description/image inference when `meta_description` and `preview_image_url` aren't already set |
| `entity_body_untrusted_html` | The same, for a body someone other than the site's staff wrote (a member's forum post). It is summarized by stripping tags as text (`SeoPageMetadata::summarize_untrusted_html()`), never parsed, and no image is inferred from it. `entity_body_html` is for staff-written content only: a test lists every view that passes it |
| `is_valid_page` | When `false`, auto-emits `<meta name="robots" content="noindex">` |
| `noindex` | Explicit noindex flag |
| `canonical_url` | The page's address, whole, where that is not its path on this site: a view that serves many pages by a parameter, or a copy of a page published elsewhere |

Entity views should pass `entity_type` and `entity_body_html` so the inference layer can produce sensible descriptions / preview images when `short_description` / `og_image` aren't set. A view of something that can be kept for a [subscription tier](subscription_tiers.md#tier-gating-content-access-control) passes the body only when `authenticate_tier()` allows it: a description is as public as the page.

### Entity view pattern

```php
$page = new PublicPage();
$header_options = [
    'is_valid_page'    => $is_valid_page,
    'title'            => $entity->get('..._title'),
    'og_type'          => 'article',
    'entity_type'      => 'post',  // matches SeoPageMetadata::ENTITY_CLASSES key
    'entity_body_html' => $entity->get('..._body'),
];
if ($entity->get('..._short_description')) {
    $header_options['meta_description'] = $entity->get('..._short_description');
}
if (method_exists($entity, 'get_picture_link') && $entity->get_picture_link('og_image')) {
    $header_options['preview_image_url'] = $entity->get_picture_link('og_image');
}
$page->public_header($header_options);
```

The `og_image` size variant (1200×630, cropped) is defined in `theme/joinery-system/theme.json`. Gated/transactional views (cart, login, profile, etc.) should not populate SEO fields — they fall through to site defaults and shouldn't be indexed.

## Inventory population

The list holds the site's public pages, and any other path an admin gave SEO text. Rows in `spm_seo_page_metadata` are maintained by the scan; viewing a page adds none:

1. **`update_database` and `upgrade.php`** run `SeoPageMetadata::sync_inventory()` after core seeding. Idempotent — upserts entity rows by `(spm_entity_type, spm_entity_id)` so custom SEO copy follows the entity across slug changes; upserts static rows by `spm_path`. Runs the auto-cleanup pass.
2. **Admin "Scan now"** button at `/admin/admin_seo_pages` runs the same logic on demand.
3. **"+ Add path"** on the same page adds a row by hand, for a page that is not on the public list, such as `/login`.

### Auto-cleanup

Inside each enumeration run, after upsert, any entity-linked row whose `spm_entity_id` is *not* in the public set for `spm_entity_type` (and that type was queried this run) is soft-deleted. An entity that comes back (a page published again, a feature switched back on) gets its own row back, SEO copy included, rather than a new empty one; an untyped row at its path in between gives way, as it does when an entity moves. A row with no entity (`spm_entity_type IS NULL`) and nothing written in it, whose path is not one of the public pages, is soft-deleted too. **Auto-cleanup does not touch:**

- A row with no entity that has SEO text of its own or is marked noindex, whatever its path.
- Rows tagged with entity types outside the enumeration loop (a plugin that is off, custom types).

Both categories show up in the **Find orphans** view on the admin SEO list page so a human can review and bulk-soft-delete.

## What is enumerated

`SeoPageMetadata::enumerate_public_paths()` lists four kinds of path:

- **Core public pages** — `SeoPageMetadata::CORE_PUBLIC_PATHS`: `/`, `/site-directory`, `/documentation`, `/license`. A view file is not a public page (most of core's are sign-in steps, callbacks, endpoints or member pages), so no other core view is listed.
- **Theme public pages** — the paths the active theme declares in `theme.json` (`"publicPaths": ["/pricing"]`). A theme's view of a core page is that core page.
- **Plugin public pages** — the paths each active plugin declares in `plugin.json`. A plugin's view files are not a list of public pages (most are member, admin, endpoint or placeholder views), so nothing is listed that is not declared:

  ```json
  "publicPaths": ["/forum"]
  ```

  A page that exists only while a setting is on names it, and is listed only while that setting is `1`. The same form works in `theme.json`:

  ```json
  "publicPaths": [{"path": "/support_desk/ask", "setting": "support_desk_widget_enabled"}]
  ```

  A list page names the entity type it lists, and is left out while no entity of that type is listed, since the page would be empty:

  ```json
  "publicPaths": [{"path": "{area:events}", "lists": "event"}]
  ```

  A page in one of the plugin's areas is written with its area, not its word, since the area may answer at its fallback or internal address: `"publicPaths": ["{area:cart}"]` is listed at the area's current address, and not at all while the plugin is off ([Plugin Developer Guide](plugin_developer_guide.md#areas-and-words)).

- **Entities** — every type `SeoPageMetadata::entity_classes()` lists. Core registers its own in code. A plugin declares each of its types in `plugin.json` under `contracts.seo_entity`, which is read from the manifest, so a type is known on the command line and in a scheduled task as well as in a web request:

  ```json
  "contracts": {
      "seo_entity": [
          { "type": "post", "class": "Post", "multi": "MultiPost",
            "namespace": "{area:joinery_blog.blog}/post",
            "admin_edit_url": "/plugins/joinery_blog/admin/admin_post_edit?pst_post_id=",
            "og_type": "article" }
      ]
  }
  ```

  `type` is the name stored on each SEO row, and one plugin holds it. `class` and `multi` are the model and its collection, declared in the plugin's own `data/` or `includes/`. `namespace` is the first segment the pages sit under, or a plugin area token (`{area:PLUGIN.LABEL}`, optionally `/sub` after it) that follows the word the site gave the area. `admin_edit_url` is a same-site address the row's id is appended to. `og_type` is optional and defaults to `website`. A block that breaks any of this is refused when the plugin is installed or switched on ([Plugin Developer Guide](plugin_developer_guide.md#declaring-what-a-plugin-implements)).

  An entity's records are the rows a visitor may see, by the same rule its page applies before showing one, at `/{namespace}/{slug}`. The model states that rule in a static `seo_public_records()` returning `[['id' => …, 'link' => …, 'modify_time' => …], …]`, each `link` the path under the namespace. Most are one call to `SeoPageMetadata::public_link_records($class, $public_where, $settings)`: the live rows with a `{prefix}_link`, narrowed by a condition on the row's own columns, and none at all while any of the named feature switches is off:

  ```php
  public static function seo_public_records(): array {
  	return SeoPageMetadata::public_link_records('Post', 'pst_is_published = TRUE', array('blog_active'));
  }
  ```

  | Type | Listed when | Switches |
  |---|---|---|
  | post | published | `blog_active` |
  | page | published | `page_contents_active` |
  | video | open to any visitor: no permission level, group, access gate or tier | `videos_active` |
  | event | public (an unlisted event is not advertised) | `events_active` |
  | location | published | `events_active` |
  | product | active | `products_active` |
  | mailing_list | active and public (an unlisted list is not advertised) | `mailing_lists_active` |
  | forum_topic, forum_category | live, approved topics in public categories (`/forum/t/{id}/{slug}`) | |

  A model without `seo_public_records()` lists every live row with a link.

## Sitemap

`views/sitemap.php` is a thin XML wrapper around `SeoPageMetadata::enumerate_public_paths()`. Both the sitemap and the SEO row-population step share their discovery code — when a new entity type is added to enumeration, both systems pick it up. Paths with `spm_noindex = true` are excluded, and so is an address that sends its visitors elsewhere (`SeoPageMetadata::without_redirected()`): a path on the URL redirects list, and `/` while `alternate_homepage` names an address it forwards to, such as `/login`. `/documentation` and `/license` are listed only by the site they are published at (`SupportChatClient::PUBLIC_DOCS_URL`, `PUBLIC_LICENSE_URL`), the documentation with every document under it; the copy any other site serves names that one as its canonical address. A document's address is its key with hyphens for underscores, `/documentation/plugin/mailbox/using-your-own-model` (`DocsScanner::address()`), and any other spelling, `?doc=KEY` included, forwards to it. Its title and description come from its file; a row added by hand for its path still applies. Each path segment is percent-encoded in `<loc>`, so a slug holding `?`, `#` or a non-ASCII character is the page's address and not a query string. `<lastmod>` uses the entity's `modify_time` for entity URLs, `spm_update_time` for static rows, and current date as the final fallback.

`/robots.txt` answers the `robots_text` setting followed by the sitemap's address, which is how a search engine finds a sitemap nobody submitted (`SeoPageMetadata::robots_txt()`). Nothing is added to a text that names a sitemap itself, or that keeps every crawler out of the whole site.

## Limitations of the enumeration approach

- **New entities lag the SEO list** until the next enumeration run (`update_database`, `upgrade.php`, or "Scan now").
- **Slug changes propagate at enumeration time.** Between an entity's slug change and the next enumeration run, visitors to the new path see entity-content fallback (no row override) instead of the previously-set custom SEO. The row itself isn't lost — it follows the entity to its new path on the next sync.
- **A row an operator wrote in persists** until an admin removes it via "Find orphans", though its page is gone.
- **A path that already has an untyped row** (added by hand before its entity type was registered) is adopted by the sweep: the row takes the entity's type and id, and keeps its SEO copy.

## Admin UI

- `/admin/admin_seo_pages` — list view with filter (all / has overrides / noindex only / static only), search, "Scan now" action, "Find orphans" view, "+ Add path" button.
- `/admin/admin_seo_page_edit` — edit form for a single row. Placeholders render *inferred* defaults (e.g. `Defaults to: Pricing | Joinery`) so admins see what the public emitter will produce when fields are left blank.

## What views currently populate

- Entity views (the blog plugin's `post.php`, `event.php`, `product.php`, `page.php`, `location.php`, `video.php`, `list.php`) — pass entity content fields as `$options`. Theme variants of these views likewise.
- Marketing / static views — pass only structural options (`is_valid_page`, `showheader`). All SEO copy lives in `spm_seo_page_metadata` rows or is inferred from the path.
