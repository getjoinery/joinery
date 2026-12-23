# Joinery Pages

Pages an admin writes, at `/page/{slug}`, each built from blocks placed in an order, with A/B tests on a page. Pages show while the plugin is active and `page_contents_active` is on.

## Never press Uninstall

The plugin owns the `pag_pages`, `pac_page_contents`, `abx_ab_tests` and `abv_variants` tables. Uninstall drops a plugin's tables and deletes its settings, so it deletes every page, block and A/B test on the site. To take pages away, deactivate the plugin (or turn off `page_contents_active`): everything is kept, and activating it again brings the pages back as they were.

## What it owns

| Piece | Where |
|---|---|
| Models | `data/`: `Page` (`pag_`), `PageContent` (`pac_`, a block), `AbTest` (`abx_`), `Variant` (`abv_`) |
| Public page | the `page` area (plugin.json `areas`), routed in the plugin's `serve.php` and answering at the area's word: a page at `/page/{slug}`, held to `page_contents_active` |
| View and logic | `views/page.php`; `logic/page_logic.php` |
| Page admin | `/plugins/joinery_pages/admin/admin_pages` and the pages it links to (`admin_page`, `admin_page_edit`, `admin_page_permanent_delete`) |
| Block admin | `/plugins/joinery_pages/admin/admin_components` (`admin_component_edit`) |
| A/B test admin | `/plugins/joinery_pages/admin/admin_ab_tests`, and the versions panel on the page editor |
| Admin scripts | `assets/js/admin-page-edit.js`, `assets/js/admin-component-edit.js` |
| Admin menu | Pages, with Pages list and Page Components under it, shown while `page_contents_active` is on |
| Setting | the plugin's settings tab, group Pages: `page_contents_active` (`legacy_core`, keeping its name and stored value) |

## Pages, blocks and templates

A page's content is its blocks, in the order `pag_component_layout` lists them (block ids). A block is a `PageContent` row of a block type (`com_components`). Block types stay in core: themes and other plugins draw them with no page involved (`ComponentRenderer::render(null, 'image_gallery', ...)`), and themes bring their own types. See [Component System](../../../docs/component_system.md).

A block with a `pac_location_name` can also be drawn on its own by that name: `ComponentRenderer::render('homepage-hero')`. Without this plugin there are no saved blocks, and that call draws nothing.

A page may name a template (`pag_template`): a view the active theme provides in its own `views/` folder (for example `views/page_marketing.php`), which then draws the whole page.

Before a block is saved, its HTML is checked against the site's script policy: `PageContent::script_check_html()` feeds `ContentScriptCheck::problems()`.

## A/B tests

An A/B test belongs to one page (`abx_entity_type` is `Page`, the model that sets `$ab_testable`). Each test has variants; visitors are shown a variant and their conversions are counted, and the best variant can be crowned. The page can then have another test; the finished one's result stays on its panel. See [A/B Testing](ab_testing.md).

## Addresses

Every link to a page is built from the area, never written as `/page/`, since an admin may give the area another word: `$page->get_url()` (`Page::$url_area`).

A site that has pages and `page_contents_active` on, but not the plugin, has it installed (from its upgrade source when the files are missing) and switched on by a one-time step after its next sync (`PluginAddressMoves::ADOPT`). A site that switched pages off is left alone. Page addresses are the same with and without the plugin's move, so nothing is forwarded.

## How it plugs into core

| Core page or moment | Extension point | Registered in |
|---|---|---|
| Homepage choices | `SiteLinkRegistry` (`homepage`): every published page with an address | `JoineryPagesSiteLinks::homepage` (`contracts.site_link`) |
| Menu editor, "Link existing page" | `SiteLinkRegistry` (`menu_link`): every page with an address | `JoineryPagesSiteLinks::menuLink` (`contracts.site_link`) |
| Tier-gated content | `contracts.tier_gated_content` (`Pages`) | `plugin.json` |
| Photos | `contracts.entity_photo` (`page`) | `plugin.json` |
| SEO and the sitemap | The `page` entry under `contracts.seo_entity` | `plugin.json`, so the type is known on the command line too |
| Site directory | lists pages while `MultiPage` exists and `page_contents_active` is on | core `views/site-directory.php` |

Each offer is empty while `page_contents_active` is off. A homepage set to a page renders it at `/`. With the plugin off or `page_contents_active` off, `/` is the welcome page, and so it is on a site that does not have the plugin at all (`PluginAddressMoves::absentPluginWord()`).

Other plugins that read pages ask whether `Page` exists first: the support desk indexes the site's published pages, and the server manager's start page links its advanced-install page only when that page exists.

## Themes

A theme with its own page view keeps it at `theme/{theme}/plugins/joinery_pages/views/page.php` and loads the logic with `PathHelper::getThemeFilePath('page_logic.php', 'logic', 'system', NULL, 'joinery_pages')`. scrolldaddy and xandyliberato-html5 do.

## Tests

- `tests/pages_wiring_test.php`: core has none of the page files, setting or menus; with the plugin on, `/page/{slug}` routes to its view, pages link under the word, the registries and menu rows are there, and pages are homepage and menu choices; with it off, nothing answers, the menu rows go and the homepage is the welcome page; a homepage naming the page word with no plugin folder is the welcome page, and any other address keeps its forward; event location pages answer without the pages setting.
- `tests/pages_adopt_test.php`: the one-time step switches the plugin on where pages are used, and leaves it off otherwise.
- `tests/ab_testing_test.php`: A/B test assignment, accounting and crowning.
- `tests/content_pack_pages_test.php`: content packs that create pages and blocks.
