<?php
/** @joinery-test
 * name: pages_adopt
 * tier: db
 * env: any
 * needs: []
 * covers: includes/PluginAddressMoves.php
 */
/**
 * Pages moved out of core into Joinery Pages (specs/pages_plugin.md §6). The
 * post-sync step switches the plugin on where the site uses pages
 * (PluginAddressMoves::ADOPT, stamp 5):
 *
 *  - no pages: the plugin stays off;
 *  - page_contents_active off: the plugin stays off;
 *  - a site already holding stamp 5 is left alone;
 *  - pages and the setting on, stamp 4, the row the sync registered but
 *    never installed: the plugin is installed (install id and time) and
 *    switched on, and the site holds the newest stamp;
 *  - the manifest is published with releases, so upgrade.php can fetch it
 *    for a site that lacks it (B8).
 *
 * Runs on the test database (harness_test_mode); the plugin's state, the
 * settings and the rows it made there are put back when it ends.
 *
 * @version 1.3 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.2 - the site ends holding the newest stamp, whatever it is
 * @version 1.1 - the registered row carries the install time the sync stamps
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/test_plugins.php');
harness_boot();

section('The manifest lets an upgrade fetch it');
$manifest = json_decode(file_get_contents(PathHelper::getIncludePath('plugins/joinery_pages/plugin.json')), true);
check(($manifest['included_in_publish'] ?? false) === true, 'included_in_publish is true: upgrade.php fetches only published plugins');

harness_hold_test_plugins();
harness_test_mode();
PluginHelper::forgetActiveSet();

$NAME = 'joinery_pages';
$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$row = Plugin::get_by_plugin_name($NAME);
$had_row = (bool)$row;
$was_active = $had_row && $row->is_active();
$setting_of = function (string $name) use ($db) {
	$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$q->execute(array($name));
	$v = $q->fetchColumn();
	return $v === false ? null : (string)$v;
};
$kept = array();
foreach (array('page_contents_active', 'plugin_address_moves_done') as $name) {
	$kept[$name] = $setting_of($name);
}
$slug = 'pages-adopt-' . bin2hex(random_bytes(3));

/** Set a stored setting and the in-memory copy Globalvars holds. */
$set = function (string $name, ?string $value) use ($db) {
	$db->prepare('DELETE FROM stg_settings WHERE stg_name = ?')->execute(array($name));
	if ($value !== null) {
		$db->prepare('INSERT INTO stg_settings (stg_name, stg_value) VALUES (?, ?)')->execute(array($name, $value));
	}
	$gv = Globalvars::get_instance();
	$ref = new ReflectionProperty('Globalvars', 'settings');
	$arr = (array)$ref->getValue($gv);
	if ($value === null) {
		unset($arr[$name]);
	} else {
		$arr[$name] = $value;
	}
	$ref->setValue($gv, $arr);
};

harness_defer(function () use ($manager, $db, $NAME, $had_row, $was_active, $kept, $set, $slug) {
	$db->prepare('DELETE FROM pag_pages WHERE pag_link = ?')->execute(array($slug));
	foreach ($kept as $name => $value) {
		$set($name, $value);
	}
	PluginHelper::forgetActiveSet();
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

// The plugin installed and off, as on a site that has it but never switched it on.
if (!$had_row || Plugin::get_by_plugin_name($NAME)->is_uninstalled()) {
	$manager->install($NAME, false);
}
if (PluginHelper::isPluginActive($NAME)) {
	$manager->deactivate($NAME);
}
PluginHelper::forgetActiveSet();

section('No pages: the plugin stays off');
$set('page_contents_active', '1');
$set('plugin_address_moves_done', '4');
$has_pages = (bool)$db->query('SELECT 1 FROM pag_pages LIMIT 1')->fetchColumn();
if ($has_pages) {
	harness_skip('no pages', 'the test database holds pages');
} else {
	check(!in_array($NAME, PluginAddressMoves::adoptAll(4), true) && !PluginHelper::isPluginActive($NAME), 'a site with no pages does not get the plugin');
}

$db->prepare("INSERT INTO pag_pages (pag_title, pag_link, pag_published_time) VALUES (?, ?, now())")
	->execute(array(harness_fixture_name('pages adopt'), $slug));

section('page_contents_active off: the plugin stays off');
$set('page_contents_active', '0');
check(!in_array($NAME, PluginAddressMoves::adoptAll(4), true) && !PluginHelper::isPluginActive($NAME), 'a site that switched pages off does not get them back');

section('A site already past the stamp is left alone');
$set('page_contents_active', '1');
check(PluginAddressMoves::adoptAll(5) === array() && !PluginHelper::isPluginActive($NAME), 'stamp 5 already held: nothing happens');

// As on a site that upgraded without the plugin: the post-swap sync
// registers the files it finds as a row that was never installed.
$db->prepare('DELETE FROM pil_plugin_install_ledger WHERE pil_plugin = ?')->execute(array($NAME));
$db->prepare('DELETE FROM plm_plugin_migrations WHERE plm_plugin_name = ?')->execute(array($NAME));
$db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($NAME));
$registered = new Plugin(null);
$registered->set('plg_name', $NAME);
$registered->set('plg_status', 'inactive');
// The sync stamps an install time on every row whose manifest it reads.
$registered->set('plg_installed_time', gmdate('Y-m-d H:i:s'));
$registered->save();
PluginHelper::forgetActiveSet();

section('Pages and the setting on: the plugin is switched on');
$changed = PluginAddressMoves::runOnce();
check(in_array($NAME, explode(',', (string)($changed['plugins.activated'] ?? '')), true), 'the run reports the plugin it switched on', json_encode($changed));
check(PluginHelper::isPluginActive($NAME), 'the plugin is on');
$installed = $db->prepare('SELECT plg_installed_time IS NOT NULL AND plg_install_id IS NOT NULL FROM plg_plugins WHERE plg_name = ?');
$installed->execute(array($NAME));
check((bool)$installed->fetchColumn(), 'a row the sync registered (an install time, no install id) is installed: it has an install id');
check($setting_of('plugin_address_moves_done') === PluginAddressMoves::STAMP, 'the site holds the newest stamp', (string)$setting_of('plugin_address_moves_done'));
$page = Page::get_by_link($slug);
check($page && $page->get_url() === '/page/' . $slug, 'the page keeps its address', $page ? (string)$page->get_url() : 'not found');
check(PluginAddressMoves::runOnce() === null, 'it runs once');

if (PluginHelper::isPluginActive($NAME)) {
	$manager->deactivate($NAME);
}
PluginHelper::forgetActiveSet();
harness_finish();
