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

$routes = array(
	'dynamic' => array(
		'/joinery_blog/blog/post/{slug}' => array('view' => 'views/post', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog/rss20_feed'  => array('view' => 'views/rss20_feed', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog/tag/{tag}'   => array('view' => 'views/blog', 'check_setting' => 'blog_active'),
		'/joinery_blog/blog'             => array('view' => 'views/blog', 'check_setting' => 'blog_active'),
	),
);
