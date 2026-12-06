<?php
/**
 * Joinery Blog request bootstrap and routes.
 *
 * Core loads this on every request while the plugin is active (inside a
 * discarded output buffer: only the static registrations and $routes persist).
 * The pages route at the blog area's internal address (plugin.json "areas");
 * visitors reach them at the area's word (/blog):
 *
 *   {blog}                the listing
 *   {blog}/post/{slug}    one post
 *   {blog}/rss20_feed     the RSS feed
 *   {blog}/tag/{tag}      one tag's listing
 *
 * @version 1.0.0
 */

// ---- Tier gated-content summary: tier-gated posts ----
TierGatedContentRegistry::register('Posts', 'pst_posts', 'pst_tier_min_level', 'pst_delete_time');

// ---- Entity photo: a post's images ----
EntityPhotoRegistry::register('post', 'Post', 'plugins/joinery_blog/data/posts_class.php');

// ---- The blog's listing as a homepage choice ----
SiteLinkRegistry::offer('homepage', 'joinery_blog', function () {
	if (!Globalvars::get_instance()->get_setting('blog_active')) {
		return null;
	}
	return array('label' => 'Blog homepage', 'url' => PluginHelper::url('joinery_blog', 'blog', 'blog'));
});

// ---- The 404 page's suggestions: the blog ----
SiteLinkRegistry::offer('suggested_page', 'blog', function () {
	if (!Globalvars::get_instance()->get_setting('blog_active')) {
		return null;
	}
	return array('label' => 'Blog', 'url' => PluginHelper::url('joinery_blog', 'blog', 'blog'));
});

$routes = array(
	'dynamic' => array(
		'/joinery_blog/blog/post/{slug}' => array('view' => 'views/post', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog/rss20_feed'  => array('view' => 'views/rss20_feed', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog/tag/{tag}'   => array('view' => 'views/blog', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog'             => array('view' => 'views/blog', 'check_setting' => 'blog_active'),
	),
);
