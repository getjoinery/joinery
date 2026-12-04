<?php
/** @joinery-test
 * name: blog_skeleton
 * tier: db
 * env: any
 * needs: []
 */
/**
 * The empty Joinery Blog plugin (specs/blog_plugin.md §6, phase 1) installs
 * and activates while the blog is still core, and with it on the blog's
 * addresses route exactly as before: /blog, /blog/{tag}, /post/{slug} and
 * /rss20_feed still come from core, and the plugin adds no route.
 *
 * Runs on the test database (harness_test_mode); a plugin row it made there
 * is removed when it ends. The phase 2 wiring test takes this one's place.
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$NAME = 'joinery_blog';
$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$plugin_dir = PathHelper::getIncludePath('plugins/' . $NAME);

/** What routing would do with a path, without doing it. */
function bsk_match(string $path): ?array {
	RouteHelper::$match_only_mode = true;
	RouteHelper::$match_only_result = null;
	$_REQUEST['__route'] = ltrim($path, '/');
	$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	// serve.php sends a version header, after this test has already printed.
	set_error_handler(function ($no, $msg) {
		return strpos($msg, 'Cannot modify header information') === 0;
	}, E_WARNING);
	try {
		include(PathHelper::getIncludePath('serve.php'));
	} finally {
		restore_error_handler();
	}
	RouteHelper::$match_only_mode = false;
	unset($_REQUEST['__route']);
	$m = RouteHelper::$match_only_result;
	// A closure cannot be compared or printed: name its kind instead.
	if (is_array($m) && isset($m['config']) && $m['config'] instanceof Closure) {
		$m['config'] = 'closure';
	}
	return $m;
}

$paths = array('/blog', '/blog/bsk-tag', '/post/bsk-slug', '/rss20_feed');

section('The plugin holds only its manifest and licence');
$found = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS)) as $f) {
	$found[] = substr($f->getPathname(), strlen($plugin_dir) + 1);
}
sort($found);
check($found === array('LICENSE.md', 'plugin.json', 'tests/blog_skeleton_test.php'),
	'plugins/joinery_blog has plugin.json, LICENSE.md and this test, nothing else', json_encode($found));
check(class_exists('Post') && class_exists('Comment'), 'the blog models are still core');

section('Before: the blog addresses with the plugin off');
$row = Plugin::get_by_plugin_name($NAME);
$had_row = (bool)$row;
$was_active = $had_row && $row->is_active();
if ($was_active) {
	$manager->deactivate($NAME);
}
$before = array();
foreach ($paths as $p) {
	$before[$p] = bsk_match($p);
	check(!empty($before[$p]['matched']), "$p answers with the plugin off", json_encode($before[$p]));
}

harness_defer(function () use ($manager, $db, $NAME, $had_row, $was_active) {
	if ($had_row) {
		// Leave the test database's row as it was found.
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

section('Install and activate beside the core blog');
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
check($error === '', 'install and activate succeed', $error);
check(PluginHelper::isPluginActive($NAME), 'the plugin is on');

section('After: the same addresses route exactly as before');
$plugin_routes = RouteHelper::loadPluginRoutes();
$own = array();
foreach ($plugin_routes as $type => $routes) {
	foreach (array_keys($routes) as $pattern) {
		if ($pattern === "/$NAME" || strpos($pattern, "/$NAME/") === 0) {
			$own[] = "$type $pattern";
		}
	}
}
check($own === array(), 'the plugin adds no route', implode("\n", $own));
foreach ($paths as $p) {
	$after = bsk_match($p);
	check($after == $before[$p], "$p routes as it did with the plugin off",
		"before: " . json_encode($before[$p]) . "\nafter:  " . json_encode($after));
}

harness_finish();
