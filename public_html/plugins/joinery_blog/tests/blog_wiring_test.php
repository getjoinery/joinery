<?php
/** @joinery-test
 * name: blog_wiring
 * tier: db
 * env: any
 * needs: []
 * covers: plugins/joinery_blog/serve.php, plugins/joinery_blog/plugin.json, plugins/joinery_blog/data/posts_class.php, theme/**joinery_blog/views/blog.php, includes/RouteHelper.php, includes/core_routes.php
 */
/**
 * The blog lives in the Joinery Blog plugin (specs/blog_plugin.md §2, §3, §7):
 *
 *  - core no longer has the blog's files, settings, menus or signals;
 *  - with the plugin on, {blog}, {blog}/tag/{tag}, {blog}/post/{slug} and
 *    {blog}/rss20_feed route to the plugin's views, which serve for a theme
 *    with no blog views of its own;
 *  - a post's address and a tag's are under the blog area's word;
 *  - the SEO, tier-gate and photo registries know posts, and the admin menu
 *    rows point at the plugin's admin pages;
 *  - the blog's listing is offered as a homepage, and the homepage renders
 *    it; with the plugin off the four addresses answer nothing, the menu
 *    rows go, and a homepage set to /blog is the welcome page.
 *
 * Switching the plugin on and off runs on the test database
 * (harness_test_mode), and its state there is put back when it ends. The
 * homepage renders run in a child process on the site's own database, only
 * where the plugin is on.
 *
 * @version 1.1 - a homepage set to a tag no post has is the welcome page
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
require_once(__DIR__ . '/../../../tests/lib/test_plugins.php');
require_once(__DIR__ . '/../../../tests/lib/route.php');
harness_boot();

$NAME = 'joinery_blog';
$root = PathHelper::getIncludePath('');
$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');

/** Run the child router; answers [status, stdout]. */
function bw_child(string $child, array $args): array {
	$cmd = harness_child_php() . ' ' . escapeshellarg($child);
	foreach ($args as $a) {
		$cmd .= ' ' . escapeshellarg($a);
	}
	$proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	$status = preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0;
	return array($status, $out);
}

/** What routing would do with a path, without doing it. */
function bw_match(string $path): ?array {
	return harness_match_route($path);
}

section('The start of a post, as text');
$excerpt = function (string $body, int $length) {
	$post = new Post(null);
	$post->set('pst_body', $body);
	return $post->bodyExcerpt($length);
};
check($excerpt('<p>it&nbsp;is &amp; caf&eacute; &rsquo;</p>', 100) === "it is & café \u{2019}", 'entities are the characters they stand for', $excerpt('<p>it&nbsp;is &amp; caf&eacute; &rsquo;</p>', 100));
check($excerpt('<h2>From the past</h2><p>Protocols</p>one<br>two <b>bo</b>ld', 100) === 'From the past Protocols one two bold', 'two blocks are two words, a bold part is not', $excerpt('<h2>From the past</h2><p>Protocols</p>one<br>two <b>bo</b>ld', 100));
check($excerpt('a<script>x()</script><style>p{}</style><!-- note -->b', 100) === 'a b', 'code and comments are not text', $excerpt('a<script>x()</script><style>p{}</style><!-- note -->b', 100));
check($excerpt('caféé au lait', 5) === 'caféé…' && $excerpt('caféé', 5) === 'caféé', 'it is cut by characters, and only a cut one ends in an ellipsis', $excerpt('caféé au lait', 5));
check($excerpt('&lt;b&gt;', 100) === '<b>', 'it is text: a page escapes it');
foreach (array_merge(array('plugins/joinery_blog/views/blog.php'), glob(PathHelper::getIncludePath('theme') . '/*/plugins/joinery_blog/views/blog.php') ?: array()) as $listing) {
	$source = (string)file_get_contents($listing[0] === '/' ? $listing : PathHelper::getIncludePath($listing));
	check(strpos($source, 'strip_tags(') === false && !preg_match('/echo \$\w+->bodyExcerpt/', $source), basename(dirname($listing, 4)) . ' cuts no post of its own and escapes the excerpt');
}

section('Core no longer has the blog');
foreach (array('data/posts_class.php', 'data/comments_class.php', 'logic/blog_logic.php', 'logic/post_logic.php',
	'views/blog.php', 'views/post.php', 'views/rss20_feed.php', 'adm/admin_posts.php', 'adm/admin_comments.php') as $f) {
	check(!file_exists($root . $f), "core has no $f");
}
$core_settings = array_column(json_decode(file_get_contents($root . 'settings.json'), true)['settings'], 'name');
$blog_settings = array('blog_active', 'comments_active', 'comments_unregistered_users', 'show_comments',
	'use_captcha_comments', 'default_comment_status', 'blog_footer_text');
check(array_intersect($blog_settings, $core_settings) === array(), 'settings.json declares none of the blog settings');
$manifest = json_decode(file_get_contents($root . 'plugins/joinery_blog/plugin.json'), true);
$own = array_column($manifest['settings'], 'name');
check(array_diff($blog_settings, $own) === array(), 'the plugin declares every one', json_encode($own));
$legacy = array_filter($manifest['settings'], function ($s) { return empty($s['legacy_core']); });
check($legacy === array(), 'each as legacy_core, so its stored value carries over');
$core_signals = json_decode(file_get_contents($root . 'signals.json'), true);
check(!isset($core_signals['comment.posted']) && !isset($core_signals['post.published'])
	&& isset($manifest['signals']['comment.posted'], $manifest['signals']['post.published']),
	'comment.posted and post.published are the plugin\'s signals');
$menus = file_get_contents($root . 'admin_menus.json');
check(strpos($menus, '"slug": "blog"') === false && strpos($menus, '"slug": "blog-posts"') === false
	&& strpos($menus, '"slug": "comments"') === false, 'admin_menus.json has no blog menu rows');

// Whether the site's own database has the blog on, for the homepage renders.
$site_has_blog = PluginHelper::isPluginActive($NAME);

harness_hold_test_plugins();
harness_test_mode();
// The answer above came from the site's database; ask the test one afresh.
PluginHelper::forgetActiveSet();
$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$row = Plugin::get_by_plugin_name($NAME);
$had_row = (bool)$row;
$was_active = $had_row && $row->is_active();
harness_defer(function () use ($manager, $db, $NAME, $had_row, $was_active) {
	if ($had_row) {
		if ($was_active && !PluginHelper::isPluginActive($NAME)) {
			$manager->activate($NAME);
		} elseif (!$was_active && PluginHelper::isPluginActive($NAME)) {
			$manager->deactivate($NAME);
		}
		return;
	}
	if (PluginHelper::isPluginActive($NAME)) {
		$manager->deactivate($NAME);
	}
	$db->prepare('DELETE FROM pil_plugin_install_ledger WHERE pil_plugin = ?')->execute(array($NAME));
	$db->prepare('DELETE FROM plm_plugin_migrations WHERE plm_plugin_name = ?')->execute(array($NAME));
	$db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($NAME));
});

section('With the plugin on');
$error = '';
try {
	if (!$had_row || Plugin::get_by_plugin_name($NAME)->is_uninstalled()) {
		$manager->install($NAME, false);
	}
	if (!PluginHelper::isPluginActive($NAME)) {
		$manager->activate($NAME);
	}
} catch (Exception $e) {
	$error = $e->getMessage();
}
check($error === '' && PluginHelper::isPluginActive($NAME), 'the plugin installs and activates', $error);
PluginAreas::forget();
$base = PluginAreas::areaPath($NAME, 'blog');
check($base !== '', "the blog area answers at $base");

$expect = array(
	$base                      => array('/joinery_blog/blog', 'views/blog'),
	$base . '/tag/bw-tag'      => array('/joinery_blog/blog/tag/{tag}', 'views/blog'),
	$base . '/post/bw-slug'    => array('/joinery_blog/blog/post/{slug}', 'views/post'),
	$base . '/rss20_feed'      => array('/joinery_blog/blog/rss20_feed', 'views/rss20_feed'),
);
foreach ($expect as $path => list($pattern, $view)) {
	$m = bw_match($path);
	check(!empty($m['matched']) && ($m['pattern'] ?? '') === $pattern && (($m['config']['view'] ?? '') === $view),
		"$path routes to the plugin's $view", json_encode($m));
}
foreach (array('blog.php', 'post.php', 'rss20_feed.php') as $view) {
	$found = PathHelper::getThemeFilePath($view, 'views', 'system', 'joinery-system', $NAME, false, false);
	check($found === $root . 'plugins/joinery_blog/views/' . $view, "a theme with no blog views gets the plugin's $view", (string)$found);
}

$post = new Post(NULL);
$post->set('pst_link', 'bw-slug');
check($post->get_url() === $base . '/post/bw-slug', 'a post\'s address is under the blog area', (string)$post->get_url());
check(Post::tagUrl('a b') === $base . '/tag/a%20b', 'a tag\'s listing is too', Post::tagUrl('a b'));

RouteHelper::loadPluginRoutes();   // runs the plugin's serve.php registrations
$seo = SeoPageMetadata::entity_classes();
check(($seo['post']['class'] ?? '') === 'Post'
	&& strpos((string)($seo['post']['admin_edit_url'] ?? ''), '/plugins/joinery_blog/admin/admin_post_edit') === 0,
	'the SEO registry knows posts, from the plugin', json_encode($seo['post'] ?? null));
check(in_array('Posts', array_column(TierGatedContentRegistry::all(), 'label'), true), 'the tier-gate registry knows posts');
check(EntityPhotoRegistry::has('post'), 'the photo registry knows posts');
$amu = $db->query("SELECT amu_slug, amu_defaultpage FROM amu_admin_menus WHERE amu_slug IN ('blog', 'blog-posts', 'comments') ORDER BY amu_slug")->fetchAll(PDO::FETCH_KEY_PAIR);
check($amu === array('blog' => '/plugins/joinery_blog/admin/admin_posts', 'blog-posts' => '/plugins/joinery_blog/admin/admin_posts',
	'comments' => '/plugins/joinery_blog/admin/admin_comments'), 'the admin menu rows point at the plugin\'s admin pages', json_encode($amu));
$homepages = array_column(SiteLinkRegistry::links('homepage'), 'url');
check(in_array($base, $homepages, true), 'the blog listing is offered as a homepage', json_encode($homepages));
$at = RouteHelper::pluginPageAt($base);
check(($at['route']['pattern'] ?? '') === '/joinery_blog/blog' && $at['off'] === false, 'the homepage finds the blog listing\'s route', json_encode($at));

section('With the plugin off');
$manager->deactivate($NAME);
foreach (array_keys($expect) as $path) {
	$m = bw_match($path);
	check(empty($m['matched']) || ($m['type'] ?? '') === '404', "$path answers nothing", json_encode($m));
}
$gone = (int)$db->query("SELECT count(*) FROM amu_admin_menus WHERE amu_slug IN ('blog', 'blog-posts', 'comments')")->fetchColumn();
check($gone === 0, 'the admin menu rows are gone', (string)$gone);
$at = RouteHelper::pluginPageAt($base);
check($at !== null && $at['off'] === true && $at['route'] === null, 'a homepage set to the blog finds it switched off', json_encode($at));

section('The homepage, on the site\'s own database');
if (!$site_has_blog) {
	harness_skip('the homepage renders', 'the plugin is off on this site');
} else {
	list($status, $out) = bw_child($child, array('route', '/', 'alternate_homepage=/blog', 'blog_active=1'));
	check($status === 200 && strpos($out, 'Welcome to') === false && stripos($out, 'Page not found') === false,
		'a homepage set to /blog renders the blog there', 'status ' . $status);
	list($status, $out) = bw_child($child, array('route', '/', 'alternate_homepage=/blog/tag/bw-no-such-tag', 'blog_active=1', 'theme_template=joinery-system'));
	check($status === 200 && strpos($out, 'Welcome to') !== false, 'a homepage set to a tag no post has is the welcome page', 'status ' . $status);
	list($status, $out) = bw_child($child, array('route', '/', 'alternate_homepage=/blog', 'blog_active=0'));
	check($status === 200 && strpos($out, 'Welcome to') !== false, 'with the blog switched off it is the welcome page', 'status ' . $status);
}

harness_finish();
