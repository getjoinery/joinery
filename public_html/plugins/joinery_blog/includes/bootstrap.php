<?php
/**
 * Joinery Blog bootstrap - the plugin's declared load point (the top-level
 * `bootstrap` key in plugin.json), loaded once per request or command by
 * PluginBootstraps whenever the plugin is active. Registrations only.
 *
 * It registers posts as SEO entities (here rather than in serve.php, so the
 * command-line sitemap and SEO sweep know them too).
 *
 * @version 1.0.0
 */

// ---- SEO entity: a post's page ----
SeoPageMetadata::register_entity_class(
	'post', 'Post', 'MultiPost',
	'plugins/joinery_blog/data/posts_class.php', '{area:joinery_blog.blog}/post',
	'/plugins/joinery_blog/admin/admin_post_edit?pst_post_id=', 'article'
);
