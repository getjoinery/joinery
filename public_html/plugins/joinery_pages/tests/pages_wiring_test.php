<?php
/** @joinery-test
 * name: pages_wiring
 * tier: db
 * env: any
 * needs: []
 * covers: plugins/joinery_pages/serve.php, plugins/joinery_pages/plugin.json, plugins/joinery_pages/data/pages_class.php, includes/PluginAddressMoves.php, includes/SiteLinkRegistry.php, includes/CoreSettingOptions.php, includes/core_routes.php, includes/ComponentRenderer.php, includes/PublicPageBase.php, data/seo_page_metadata_class.php, views/sitemap.php
 */
/**
 * Pages live in the Joinery Pages plugin (specs/pages_plugin.md §2-§4, §7):
 *
 *  - core no longer has the page files, setting or menus, and SEO Pages is a
 *    core menu row under System;
 *  - with the plugin on, /{page word}/{slug} routes to the plugin's view,
 *    which serves for a theme with no page view of its own, and a page's
 *    address is under the page area's word;
 *  - the SEO, tier-gate and photo registries know pages; published pages
 *    are homepage choices and every page with an address is a menu link;
 *  - with the plugin off the address answers nothing, the menu rows go,
 *    a homepage set to a page is the welcome page, and saved blocks are
 *    not found;
 *  - a homepage naming a moved plugin whose folder is absent is the
 *    welcome page; any other address keeps its forward (B1, B10);
 *  - event location pages answer without the pages setting (B2).
 *
 * Switching the plugin on and off runs on the test database
 * (harness_test_mode), and its state there is put back when it ends. The
 * homepage renders run in a child process on the site's own database, only
 * where the plugin is on.
 *
 * @version 1.2 - a homepage set to a page that is not there is the welcome page
 * @version 1.1 - the page the homepage shows has one address, '/'
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
require_once(__DIR__ . '/../../../tests/lib/test_plugins.php');
require_once(__DIR__ . '/../../../tests/lib/route.php');
harness_boot();

$NAME = 'joinery_pages';
$root = PathHelper::getIncludePath('');
$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');

/** Run the child router; answers [status, stdout]. */
function pw_child(string $child, array $args): array {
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
function pw_match(string $path): ?array {
	return harness_match_route($path);
}

section('Core no longer has pages');
foreach (array('data/pages_class.php', 'data/page_contents_class.php', 'data/ab_tests_class.php', 'data/variants_class.php',
	'logic/page_logic.php', 'views/page.php', 'adm/admin_pages.php', 'adm/admin_page.php', 'adm/admin_page_edit.php',
	'adm/admin_components.php', 'adm/admin_component_edit.php', 'adm/admin_ab_tests.php') as $f) {
	check(!file_exists($root . $f), "core has no $f");
}
$core_settings = array_column(json_decode(file_get_contents($root . 'settings.json'), true)['settings'], 'name');
check(!in_array('page_contents_active', $core_settings, true), 'settings.json does not declare page_contents_active');
$manifest = json_decode(file_get_contents($root . 'plugins/joinery_pages/plugin.json'), true);
$own = array_column($manifest['settings'], null, 'name');
check(!empty($own['page_contents_active']['legacy_core']), 'the plugin declares it, legacy_core, so its stored value carries over');
check(($manifest['included_in_publish'] ?? false) === true && ($manifest['receives_upgrades'] ?? false) === true,
	'the plugin is published with releases and upgraded, so an upgrade can fetch it (B8)');
$core_menus = array_column(json_decode(file_get_contents($root . 'admin_menus.json'), true)['adminMenu'], null, 'slug');
check(!isset($core_menus['pages']) && !isset($core_menus['pages-list']) && !isset($core_menus['page-components']),
	'admin_menus.json has no page menu rows');
check(($core_menus['seo-pages']['parent'] ?? '') === 'system', 'SEO Pages is under System in core');
check((PluginAddressMoves::ADOPT[$NAME] ?? null) === array('pag_pages', 'page_contents_active', 5, 'page'),
	'a site with pages has the plugin switched on at upgrade (ADOPT, stamp 5)');

section('A homepage naming a moved plugin that is not here (B1, B10)');
$empty_plugins = harness_scratch_dir('pages_wiring_plugins');
check(PluginAddressMoves::absentPluginWord('page', $empty_plugins) === $NAME, 'with no plugin folder, /page/... is a moved plugin\'s page');
check(PluginAddressMoves::absentPluginWord('blog', $empty_plugins) === 'joinery_blog', 'the blog\'s word too');
check(PluginAddressMoves::absentPluginWord('about', $empty_plugins) === null, 'a theme page or redirect address is not');
check(PluginAddressMoves::absentPluginWord('page') === null, 'with the folder here, /page/... is left to the plugin');

// Whether the site's own database has pages on, and a published page there.
$site_has_pages = PluginHelper::isPluginActive($NAME);
$site_slug = '';
if ($site_has_pages) {
	foreach (new MultiPage(array('deleted' => false, 'published' => true, 'has_link' => true), array('pag_page_id' => 'ASC'), 1) as $p) {
		$site_slug = (string)$p->get('pag_link');
	}
}
$site_location = '';
if (PluginHelper::isPluginActive('event_manager')) {
	$q = DbConnector::get_instance()->get_db_link()->query("SELECT loc_link FROM loc_locations
		WHERE loc_is_published = TRUE AND loc_delete_time IS NULL AND loc_link IS NOT NULL AND loc_link <> ''
		ORDER BY loc_location_id LIMIT 1");
	$site_location = (string)$q->fetchColumn();
}

harness_hold_test_plugins();
harness_test_mode();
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
$base = PluginAreas::areaPath($NAME, 'page');
check($base === '/page', "the page area answers at /page", $base);

$m = pw_match('/page/pw-slug');
check(!empty($m['matched']) && ($m['pattern'] ?? '') === '/joinery_pages/page/{slug}' && (($m['config']['view'] ?? '') === 'views/page'),
	'/page/{slug} routes to the plugin\'s page view', json_encode($m));
$found = PathHelper::getThemeFilePath('page.php', 'views', 'system', 'joinery-system', $NAME, false, false);
check($found === $root . 'plugins/joinery_pages/views/page.php', 'a theme with no page view gets the plugin\'s', (string)$found);
$found = PathHelper::getThemeFilePath('page.php', 'views', 'system', 'scrolldaddy', $NAME, false, false);
check($found === $root . 'theme/scrolldaddy/plugins/joinery_pages/views/page.php', 'scrolldaddy\'s own page view is found in its plugin folder', (string)$found);

$page = new Page(NULL);
$page->set('pag_link', 'pw-slug');
check($page->get_url() === '/page/pw-slug', 'a page\'s address is under the page area', (string)$page->get_url());

RouteHelper::loadPluginRoutes();   // runs the plugin's serve.php registrations
$seo = SeoPageMetadata::entity_classes();
check(($seo['page']['class'] ?? '') === 'Page'
	&& strpos((string)($seo['page']['admin_edit_url'] ?? ''), '/plugins/joinery_pages/admin/admin_page_edit') === 0,
	'the SEO registry knows pages, from the plugin', json_encode($seo['page'] ?? null));
check(in_array('Pages', array_column(TierGatedContentRegistry::all(), 'label'), true), 'the tier-gate registry knows pages');
check(EntityPhotoRegistry::has('page'), 'the photo registry knows pages');
$amu = $db->query("SELECT amu_slug, amu_defaultpage FROM amu_admin_menus WHERE amu_slug IN ('pages', 'pages-list', 'page-components') ORDER BY amu_slug")->fetchAll(PDO::FETCH_KEY_PAIR);
check($amu === array('page-components' => '/plugins/joinery_pages/admin/admin_components', 'pages' => '/plugins/joinery_pages/admin/admin_pages',
	'pages-list' => '/plugins/joinery_pages/admin/admin_pages'), 'the admin menu rows point at the plugin\'s admin pages', json_encode($amu));

// A published page and an unpublished one, on the test database.
$published = new Page(NULL);
$published->set('pag_title', 'PW published');
$published->set('pag_link', 'pw-published-' . getmypid());
$published->set('pag_published_time', gmdate('Y-m-d H:i:s'));
$published->save();
harness_register_row(Page::$tablename, Page::$pkey_column, $published->key);
$draft = new Page(NULL);
$draft->set('pag_title', 'PW draft');
$draft->set('pag_link', 'pw-draft-' . getmypid());
$draft->save();
harness_register_row(Page::$tablename, Page::$pkey_column, $draft->key);
$homepages = array_column(SiteLinkRegistry::links('homepage'), 'url');
check(in_array($published->get_url(), $homepages, true) && !in_array($draft->get_url(), $homepages, true),
	'a published page is a homepage choice, a draft is not', json_encode($homepages));
$targets = CoreSettingOptions::homepageTargets();
check(isset($targets['/welcome'], $targets[$published->get_url()]), 'the settings page lists it beside the welcome page');
$menu_links = array_column(SiteLinkRegistry::links('menu_link'), 'url');
check(in_array($published->get_url(), $menu_links, true) && in_array($draft->get_url(), $menu_links, true),
	'the menu editor offers both', json_encode($menu_links));
$at = RouteHelper::pluginPageAt('/page/pw-slug');
check(($at['route']['pattern'] ?? '') === '/joinery_pages/page/{slug}' && $at['off'] === false,
	'a homepage set to a page finds its route', json_encode($at));

section('With the plugin off');
$manager->deactivate($NAME);
$m = pw_match('/page/pw-slug');
check(empty($m['matched']) || ($m['type'] ?? '') === '404', '/page/{slug} answers nothing', json_encode($m));
$gone = (int)$db->query("SELECT count(*) FROM amu_admin_menus WHERE amu_slug IN ('pages', 'pages-list', 'page-components')")->fetchColumn();
check($gone === 0, 'the page menu rows are gone', (string)$gone);
$seo_row = (int)$db->query("SELECT count(*) FROM amu_admin_menus WHERE amu_slug = 'seo-pages'")->fetchColumn();
check($seo_row === 1, 'SEO Pages is still in the menu');
$at = RouteHelper::pluginPageAt('/page/pw-slug');
check($at !== null && $at['off'] === true && $at['route'] === null, 'a homepage set to a page finds it switched off', json_encode($at));

section('The homepage and location pages, on the site\'s own database');
if (!$site_has_pages || $site_slug === '') {
	harness_skip('the homepage renders', 'the plugin is off on this site, or it has no published page');
} else {
	list($status, $out) = pw_child($child, array('route', '/', 'alternate_homepage=/page/' . $site_slug, 'page_contents_active=1'));
	check($status === 200 && strpos($out, 'Welcome to') === false && stripos($out, 'Page not found') === false,
		'a homepage set to a page renders it there', 'status ' . $status);
	check(stripos($out, '<title>') !== false && !preg_match('/<meta name="robots"[^>]*noindex/i', $out),
		'and does not tell search engines to leave it out');
	$at = '/page/' . $site_slug;
	$canonical = function (string $path, string $homepage) use ($child): string {
		list(, $out) = pw_child($child, array('route', $path, 'alternate_homepage=' . $homepage, 'page_contents_active=1'));
		return preg_match('/<link rel="canonical" href="([^"]*)"/', $out, $m) ? html_entity_decode($m[1]) : 'none';
	};
	$in_sitemap = function (string $path, string $homepage) use ($child): bool {
		list(, $out) = pw_child($child, array('route', '/sitemap.xml', 'alternate_homepage=' . $homepage, 'page_contents_active=1', 'urls_active=0'));
		return strpos($out, '<loc>' . htmlspecialchars(LibraryFunctions::get_absolute_url($path), ENT_XML1) . '</loc>') !== false;
	};
	$root_url = LibraryFunctions::get_absolute_url('/');
	check($canonical('/', $at) === $root_url && $canonical($at, $at) === $root_url, "that page's address is '/', at its own path too",
		$canonical('/', $at) . ' ' . $canonical($at, $at));
	check($in_sitemap('/', $at) && !$in_sitemap($at, $at), "and the sitemap lists it once, as '/'");
	check($canonical($at, '/welcome') === LibraryFunctions::get_absolute_url($at) && $in_sitemap($at, '/welcome'),
		'a page that is not the homepage keeps its own address, and is listed', $canonical($at, '/welcome'));
	check($canonical('/site-directory', '/site-directory') === LibraryFunctions::get_absolute_url('/site-directory')
		&& $in_sitemap('/site-directory', '/site-directory'), 'so does one the homepage forwards to', $canonical('/site-directory', '/site-directory'));
	list($status, $out) = pw_child($child, array('route', '/', 'alternate_homepage=/page/' . $site_slug, 'page_contents_active=0'));
	check($status === 200 && strpos($out, 'Welcome to') !== false, 'with pages switched off it is the welcome page', 'status ' . $status);
	list($status, $out) = pw_child($child, array('route', '/', 'alternate_homepage=/site-directory'));
	check(strpos($out, 'Welcome to') === false, 'a homepage set to another address is not the welcome page (B10)', 'status ' . $status);
}
if (!$site_has_pages) {
	harness_skip('a homepage set to a page that is not there', 'the plugin is off on this site');
} else {
	$gone = '/page/pw-no-such-page-' . getmypid();
	$on = array('page_contents_active=1', 'urls_active=0');
	list($status, $out) = pw_child($child, array_merge(array('route', '/', 'alternate_homepage=' . $gone, 'theme_template=joinery-system'), $on));
	check($status === 200 && strpos($out, 'Welcome to') !== false && stripos($out, 'Page not found') === false,
		'a homepage set to a page that is not there is the welcome page', 'status ' . $status);
	check(substr_count(strtolower($out), '<title>') === 1 && !preg_match('/<meta name="robots"[^>]*noindex/i', $out)
		&& strpos($out, '<link rel="canonical" href="' . LibraryFunctions::get_absolute_url('/') . '"') !== false,
		"one whole page, open to search engines, whose address is '/'");
	list($status, $out) = pw_child($child, array_merge(array('route', '/sitemap.xml', 'alternate_homepage=' . $gone), $on));
	check($status === 200 && strpos($out, '<loc>' . LibraryFunctions::get_absolute_url('/') . '</loc>') !== false, 'so the sitemap lists it');
	list($status, $out) = pw_child($child, array_merge(array('route', $gone, 'alternate_homepage=' . $gone), $on));
	check($status === 404 && strpos($out, 'Welcome to') === false, "the page's own address is a 404", 'status ' . $status);
}
if ($site_location === '') {
	harness_skip('location pages without the pages setting', 'no published location, or events off, on this site');
} else {
	list($status, $out) = pw_child($child, array('route', '/events/location/' . $site_location, 'events_active=1', 'page_contents_active=0'));
	check($status === 200 && stripos($out, 'This feature is turned off') === false,
		'a location page answers with pages switched off (B2)', 'status ' . $status);
}

harness_finish();
