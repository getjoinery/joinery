<?php
/** @joinery-test
 * name: seo_public_paths
 * tier: db
 * env: any
 * needs: [site-data]
 */
/**
 * The sitemap and the SEO inventory list only declared public pages
 * (SeoPageMetadata::enumerate_public_paths()): core's own list, the active
 * theme's theme.json publicPaths and each active plugin's plugin.json
 * publicPaths. A view file is not a public page: a site's sitemap once listed
 * /copy-key, /sm_ssl_probe, /oauth_callback and the sign-in steps because
 * every file in views/ was taken for one.
 *
 * Run: php tests/run.php db --filter=seo_public_paths
 *
 * @version 1.7 - a video for anyone signed in is not in the sitemap
 * @version 1.6 - a homepage that forwards is not in the sitemap; what / does for each homepage setting
 * @version 1.5 - the blog is listed while it has a post
 * @version 1.4 - a list page is listed while it has something to list; what robots.txt says of the sitemap
 * @version 1.3 - an address the site forwards elsewhere is not in the sitemap
 * @version 1.2 - every entity type lists only what its page shows, and every type is known on the command line
 * @version 1.1 - a publicPaths entry may name a setting; pages list only published, products only active
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$static = array();
foreach (SeoPageMetadata::enumerate_public_paths() as $rec) {
	if ($rec['entity_type'] === null) $static[] = $rec['path'];
}

section('core lists its declared pages and no utility views');
foreach (SeoPageMetadata::CORE_PUBLIC_PATHS as $path) {
	check(in_array($path, $static, true), "$path is listed");
}
foreach (array('/copy-key', '/sm_ssl_probe', '/oauth_callback', '/verify-totp', '/setup', '/app_bridge', '/drive', '/password-set', '/manifest') as $path) {
	check(!in_array($path, $static, true), "$path is not listed", implode(' ', $static));
}

section('a theme declares its own public pages in theme.json');
check(ThemeHelper::config('publicPaths', array(), 'scrolldaddy') === array('/pricing'), 'scrolldaddy declares /pricing');
$active = (string)Globalvars::get_instance()->get_setting('theme_template', false, true);
foreach (SeoPageMetadata::theme_public_paths() as $path) {
	check(in_array($path, $static, true), "the active theme's $path is listed ($active)");
}

section('a path that depends on a setting, and entities listed only when their page shows them');
$entry = new ReflectionMethod('SeoPageMetadata', 'public_path_entry');
check($entry->invoke(null, '/forum') === '/forum', 'a plain entry is its path');
check($entry->invoke(null, array('path' => '/x', 'setting' => 'no_such_setting_' . getmypid())) === false,
	'an entry whose setting is off (or absent) is left out');
check($entry->invoke(null, array('path' => '/x')) === '/x', 'an entry naming no setting is listed');
check($entry->invoke(null, array('path' => '/x', 'lists' => 'no_such_type')) === false,
	'a list page of a type the site does not have is left out');
$widget_on = (string)Globalvars::get_instance()->get_setting('support_desk_widget_enabled', true, true) === '1';
if (PluginHelper::isPluginActive('support_desk')) {
	check(in_array('/support_desk/ask', $static, true) === $widget_on, '/support_desk/ask is listed exactly while the widget is on');
}
$db = DbConnector::get_instance()->get_db_link();
$by_type = array();
foreach (SeoPageMetadata::enumerate_public_paths() as $rec) {
	if ($rec['entity_type'] !== null) $by_type[$rec['entity_type']][] = (int)$rec['entity_id'];
}
if (!empty($by_type['page'])) {
	$ids = implode(',', array_map('intval', $by_type['page']));
	check((int)$db->query("SELECT count(*) FROM pag_pages WHERE pag_page_id IN ($ids) AND pag_published_time IS NULL")->fetchColumn() === 0,
		'no unpublished page is listed (page_logic shows them a 404)');
}
if (!empty($by_type['product'])) {
	$ids = implode(',', array_map('intval', $by_type['product']));
	check((int)$db->query("SELECT count(*) FROM pro_products WHERE pro_product_id IN ($ids) AND pro_is_active IS NOT TRUE")->fetchColumn() === 0,
		'no inactive product is listed (product_logic shows them a 404)');
}

$list_pages = array(
	'event_manager' => array('events', 'event', true),
	'joinery_blog'  => array('joinery_blog.blog', 'post', true),
	'store'         => array('products', 'product', (string)Globalvars::get_instance()->get_setting('products_list_items_active', true, true) === '1'),
);
foreach ($list_pages as $plugin => list($area, $type, $open)) {
	if (!PluginHelper::isPluginActive($plugin)) continue;
	$address = PluginAreas::resolveLink(PluginAreas::expandToken($plugin, '{area:' . $area . '}'));
	check(in_array($address, $static, true) === ($open && !empty($by_type[$type])),
		"$address is listed exactly while the page is on and there is a $type to list");
}

if (PluginHelper::isPluginActive('joinery_blog')) {
	harness_set_setting_mem('blog_active', '0');
	$blog = PluginAreas::resolveLink(PluginAreas::expandToken('joinery_blog', '{area:joinery_blog.blog}'));
	check(!in_array($blog, array_column(SeoPageMetadata::enumerate_public_paths(), 'path'), true), "$blog is left out with no post to list");
}

$listed_none = function ($type, $table, $pkey, $hidden_where, $label) use ($by_type, $db) {
	if (empty($by_type[$type])) return;
	$ids = implode(',', array_map('intval', $by_type[$type]));
	check((int)$db->query("SELECT count(*) FROM $table WHERE $pkey IN ($ids) AND ($hidden_where)")->fetchColumn() === 0, $label);
};
$listed_none('post', 'pst_posts', 'pst_post_id', 'pst_is_published IS NOT TRUE', 'no unpublished post is listed (post_logic shows them a 404)');
$listed_none('video', 'vid_videos', 'vid_video_id',
	"vid_min_permission IS NOT NULL OR vid_grp_group_id IS NOT NULL OR COALESCE(vid_access_provider, '') <> '' OR COALESCE(vid_tier_min_level, 0) <> 0",
	'no gated video is listed (a visitor who is not signed in is shown a 404)');
$listed_none('event', 'evt_events', 'evt_event_id', 'evt_visibility IS DISTINCT FROM 1', 'no private or unlisted event is listed');
$listed_none('location', 'loc_locations', 'loc_location_id', 'loc_is_published IS NOT TRUE', 'no unpublished location is listed (location_logic shows them a 404)');
$listed_none('mailing_list', 'mlt_mailing_lists', 'mlt_mailing_list_id', 'mlt_is_active IS NOT TRUE OR mlt_visibility IS DISTINCT FROM 1',
	'no inactive, private or unlisted mailing list is listed');

section('every entity type states its public rule and is known on the command line');
$types = SeoPageMetadata::entity_classes();
foreach ($types as $type => $info) {
	check(method_exists($info['class'], 'seo_public_records'), "$type states which rows a visitor may see (seo_public_records)");
}
foreach (array('event_manager' => array('event', 'location'), 'store' => array('product'), 'email_lists' => array('mailing_list'), 'joinery_blog' => array('post')) as $plugin => $plugin_types) {
	if (!PluginHelper::isPluginActive($plugin)) continue;
	foreach ($plugin_types as $type) {
		check(isset($types[$type]), "$type is declared in $plugin's plugin.json, so a command-line sweep lists it");
	}
}
check(SeoPageMetadata::public_link_records('Page', '', array('no_such_setting_' . getmypid())) === array(),
	'a type whose feature switch is off lists nothing');

section('an address the site forwards elsewhere is not in the sitemap');
harness_test_mode();
$gone = 'spp-gone-' . getmypid();
$kept = 'spp-kept-' . getmypid();
foreach (array($gone => null, $kept => 'now()') as $incoming => $deleted) {
	$url = new Url(NULL);
	$url->set('url_incoming', $incoming);
	$url->set('url_redirect_url', 'https://example.com/elsewhere');
	$url->set('url_type', 301);
	if ($deleted !== null) $url->set('url_delete_time', $deleted);
	$url->save();
	harness_register_row(Url::$tablename, Url::$pkey_column, $url->key);
}
$records = array(array('path' => '/'), array('path' => '/' . $gone), array('path' => '/' . $kept));
$memory = new ReflectionProperty('Globalvars', 'settings');
$globalvars = Globalvars::get_instance();
$globalvars->get_setting('urls_active');
$globalvars->get_setting('alternate_homepage');
$stored = (array)$memory->getValue($globalvars);
$listed = function (string $urls_active, string $homepage) use ($memory, $globalvars, $stored, $records): array {
	$memory->setValue($globalvars, array_merge($stored, array('urls_active' => $urls_active, 'alternate_homepage' => $homepage)));
	try {
		return array_column(SeoPageMetadata::without_redirected($records), 'path');
	} finally {
		$memory->setValue($globalvars, $stored);
	}
};
check($listed('1', '/welcome') === array('/', '/' . $kept),
	'a redirected address is left out; one whose redirect was deleted stays');
check(count($listed('0', '/welcome')) === 3, 'with redirects switched off every address stays');
check($listed('1', '/login') === array('/' . $kept), 'nor is a homepage that sends visitors to /login');
check($listed('0', '/login') === array('/' . $gone, '/' . $kept), 'with redirects switched off too');

section('a video for anyone signed in is not listed');
harness_set_setting_mem('videos_active', '1');
$videos = array();
foreach (array('open' => null, 'signed in' => 0) as $who => $level) {
	$video = new Video(NULL);
	$video->set('vid_title', 'spp video ' . $who . ' ' . getmypid());
	$video->set('vid_link', 'spp-video-' . str_replace(' ', '-', $who) . '-' . getmypid());
	$video->set('vid_min_permission', $level);
	$video->save();
	harness_register_row(Video::$tablename, Video::$pkey_column, $video->key);
	$videos[$who] = $video->get('vid_link');
}
$addresses = implode(' ', array_column(Video::seo_public_records(), 'link'));
check(strpos($addresses, $videos['open']) !== false, 'one with no level is listed', $addresses);
check(strpos($addresses, $videos['signed in']) === false, 'one at level 0 is not', $addresses);

section('what / does for a homepage setting');
$welcome = array('route' => null, 'forward' => null);
foreach (array('' => 'blank', '/welcome' => '/welcome', '/' => '/ itself', 'login' => 'no leading slash', 'https://example.com/' => 'another site') as $address => $label) {
	check(RouteHelper::homepageAnswer($address) === $welcome, "$label: the welcome page");
}
foreach (array('/login', '/site-directory', '/pricing?plan=1') as $address) {
	check(RouteHelper::homepageAnswer($address) === array('route' => null, 'forward' => $address), "$address: forwards there");
}
foreach (array('joinery_blog' => '/blog', 'joinery_pages' => '/page/spp-any') as $plugin => $address) {
	check(RouteHelper::homepageAnswer('https://example.com' . $address) === RouteHelper::homepageAnswer($address), "$address: the same by its full address");
	$answer = RouteHelper::homepageAnswer($address);
	$found = RouteHelper::pluginPageAt($address);
	check($answer['forward'] === null && $answer['route'] === ($found['route'] ?? null),
		"$address: drawn at / while $plugin serves it, the welcome page while it does not, never a forward");
}

section('robots.txt names the sitemap');
$map = 'https://example.com/sitemap.xml';
$named = "Sitemap: $map\n";
$robots = function (string $text) use ($map): string { return SeoPageMetadata::robots_txt($text, $map); };
check($robots('') === $named, 'on a site with no text of its own');
check($robots("User-agent: *\r\nDisallow: /admin\r\n") === "User-agent: *\r\nDisallow: /admin\n\n" . $named, 'after the text the site has');
check(substr($robots("User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\nDisallow: /admin"), -strlen($named)) === $named,
	'where only one crawler is kept out');
foreach (array(
	"User-agent: *\r\nDisallow: /" => 'not where every crawler is kept out',
	"user-agent: *\nUser-agent: GPTBot\nAllow: /x\ndisallow: /  # all of it" => 'nor where the rule is shared with another crawler',
	"User-agent: *\nDisallow:\nsitemap: https://example.com/mine.xml" => 'nor where the text names a sitemap itself',
) as $text => $label) {
	check($robots($text) === $text, $label);
}

harness_finish();
