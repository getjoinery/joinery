<?php
/** @joinery-test
 * name: blog_adopt
 * tier: db
 * env: any
 * needs: []
 * covers: includes/PluginAddressMoves.php
 */
/**
 * A site that upgraded to the release that moved the blog into Joinery Blog
 * without the plugin on (0.8.723 reached blog sites that never installed it)
 * lost its blog pages. The post-sync step switches the plugin on where the
 * site uses the blog (PluginAddressMoves::ADOPT):
 *
 *  - posts and blog_active on, plugin off, an older stamp: the plugin is
 *    switched on, the stamp moves to the newest, and the post's old address is
 *    forwarded under the blog word;
 *  - blog_active off: the plugin stays off;
 *  - no posts: the plugin stays off.
 *
 *  - a row the sync registered but never installed is installed (install
 *    id and time) before it is switched on.
 *
 * Runs on the test database (harness_test_mode); the plugin's state, the
 * settings and the rows it made there are put back when it ends.
 *
 * @version 1.4 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.3 - the registered row carries the install time the sync stamps
 * @version 1.2 - the run ends at the newest stamp, not 4 (pages moved at 5)
 * @version 1.1 - the never-installed row production has after an upgrade
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/test_plugins.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();
PluginHelper::forgetActiveSet();

$NAME = 'joinery_blog';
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
foreach (array('blog_active', 'plugin_address_moves_done', 'urls_active') as $name) {
	$kept[$name] = $setting_of($name);
}
$feed_row_before = (bool)$db->query("SELECT 1 FROM url_urls WHERE url_incoming = 'rss20_feed'")->fetchColumn();
$suffix = bin2hex(random_bytes(3));
$slug = 'adopt-' . $suffix;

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

harness_defer(function () use ($manager, $db, $NAME, $had_row, $was_active, $kept, $set, $slug, $feed_row_before) {
	$db->prepare('DELETE FROM url_urls WHERE url_incoming = ?')->execute(array('post/' . $slug));
	if (!$feed_row_before) {
		$db->exec("DELETE FROM url_urls WHERE url_incoming = 'rss20_feed'");
	}
	$db->prepare('DELETE FROM pst_posts WHERE pst_link = ?')->execute(array($slug));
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

// The plugin installed and off, as on a site that has it but never switched
// it on. (A site without the row installs it from its upgrade source, which
// this site, the origin, does not have.)
if (!$had_row || Plugin::get_by_plugin_name($NAME)->is_uninstalled()) {
	$manager->install($NAME, false);
}
if (PluginHelper::isPluginActive($NAME)) {
	$manager->deactivate($NAME);
}
PluginHelper::forgetActiveSet();
$off = function () use ($manager, $NAME) {
	if (PluginHelper::isPluginActive($NAME)) {
		$manager->deactivate($NAME);
	}
	PluginHelper::forgetActiveSet();
};

section('No posts: the plugin stays off');
$set('blog_active', '1');
$set('plugin_address_moves_done', '3');
$has_posts = (bool)$db->query('SELECT 1 FROM pst_posts LIMIT 1')->fetchColumn();
if ($has_posts) {
	harness_skip('no posts', 'the test database holds posts');
} else {
	check(PluginAddressMoves::adoptAll(3) === array() && !PluginHelper::isPluginActive($NAME), 'a site with no posts does not get the blog');
}

$db->prepare("INSERT INTO pst_posts (pst_title, pst_link, pst_body, pst_is_published, pst_published_time) VALUES (?, ?, 'Body', TRUE, now())")
	->execute(array(harness_fixture_name('adopt'), $slug));

section('blog_active off: the plugin stays off');
$set('blog_active', '0');
check(PluginAddressMoves::adoptAll(3) === array() && !PluginHelper::isPluginActive($NAME), 'a site that switched the blog off does not get it back');

section('A site already past the stamp is left alone');
$set('blog_active', '1');
check(PluginAddressMoves::adoptAll(4) === array() && !PluginHelper::isPluginActive($NAME), 'stamp 4 already held: nothing happens');

// As on a site that upgraded without the plugin: the post-swap sync
// registers the files it finds as a row that was never installed.
// It has no install id, no install time and no ledger.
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

section('Posts and blog_active on: the plugin is switched on, and the old addresses follow');
$changed = PluginAddressMoves::runOnce();
check(($changed['plugins.activated'] ?? '') === $NAME, 'the run reports the plugin it switched on', json_encode($changed));
check(PluginHelper::isPluginActive($NAME), 'the plugin is on');
$installed = $db->prepare('SELECT plg_installed_time IS NOT NULL AND plg_install_id IS NOT NULL FROM plg_plugins WHERE plg_name = ?');
$installed->execute(array($NAME));
check((bool)$installed->fetchColumn(), 'a row the sync registered (an install time, no install id) is installed: it has an install id');
check($setting_of('plugin_address_moves_done') === PluginAddressMoves::STAMP, 'the site holds the newest stamp', (string)$setting_of('plugin_address_moves_done'));
$base = PluginAreas::areaPath($NAME, 'blog', 'post');
$q = $db->prepare('SELECT url_redirect_url FROM url_urls WHERE url_incoming = ?');
$q->execute(array('post/' . $slug));
check($q->fetchColumn() === $base . '/' . $slug, 'the post\'s old address forwards to its address under the blog word');
check(PluginAddressMoves::runOnce() === null, 'it runs once');

$off();
harness_finish();
