<?php
/**
 * Joinery Pages bootstrap - the plugin's declared load point (the top-level
 * `bootstrap` key in plugin.json), loaded once per request or command by
 * PluginBootstraps whenever the plugin is active. Registrations only.
 *
 * It registers pages as SEO entities (here rather than in serve.php, so the
 * command-line sitemap and SEO sweep know them too).
 *
 * @version 1.0.0
 */

// ---- SEO entity: a page ----
SeoPageMetadata::register_entity_class(
	'page', 'Page', 'MultiPage',
	'plugins/joinery_pages/data/pages_class.php', '{area:joinery_pages.page}',
	'/plugins/joinery_pages/admin/admin_page_edit?pag_page_id=', 'website'
);
