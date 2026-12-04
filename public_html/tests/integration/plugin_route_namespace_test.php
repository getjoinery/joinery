<?php
/** @joinery-test
 * name: plugin_route_namespace
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Which addresses a plugin may take (specs/blog_plugin.md §5):
 *   - B3: a plugin named like a core page is refused only when it would
 *     answer that page's address (a serve.php, or the matching index.php);
 *     sharing the name and answering nothing is allowed;
 *   - B4: a plugin's dynamic and custom routes are held to its own name,
 *     and its static routes are never served.
 *
 * Read-only: fixture plugin folders live in the run's scratch directory,
 * never under plugins/.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/');
$scratch = harness_scratch_dir('plugin_route_namespace');

/** A fixture plugin folder holding the given files (path => contents). */
function prn_plugin(string $scratch, string $label, array $files): string {
	$dir = "$scratch/$label";
	foreach ($files as $rel => $body) {
		$path = "$dir/$rel";
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0770, true);
		}
		file_put_contents($path, $body);
	}
	if (!is_dir($dir)) {
		mkdir($dir, 0770, true);
	}
	return $dir;
}

// ── B3 ──────────────────────────────────────────────────────────────────────
section('B3: a plugin named like a core page is refused only if it answers that address');
$base_name = 'license';
$profile_name = 'password_edit';
check(is_file("$root/views/$base_name.php"), "core has views/$base_name.php (fixture precondition)");
check(is_file("$root/views/profile/$profile_name.php"), "core has views/profile/$profile_name.php (fixture precondition)");

$empty = prn_plugin($scratch, 'empty', array('plugin.json' => '{}'));
check(PluginManager::coreViewClash($base_name, $empty) === null,
	"a plugin named '$base_name' with no serve.php or index.php does not clash");
check(PluginManager::coreViewClash($profile_name, $empty) === null,
	"a plugin named '$profile_name' with no serve.php or index.php does not clash");

$other_views = prn_plugin($scratch, 'other_views', array('views/list.php' => '<?php', 'views/profile/settings.php' => '<?php'));
check(PluginManager::coreViewClash($base_name, $other_views) === null,
	'views other than index.php do not clash');

$index = prn_plugin($scratch, 'index', array('views/index.php' => '<?php'));
$why = PluginManager::coreViewClash($base_name, $index);
check($why !== null && strpos($why, "views/$base_name.php") !== false,
	"a plugin named '$base_name' with views/index.php clashes", (string)$why);
check(PluginManager::coreViewClash($profile_name, $index) === null,
	"views/index.php does not clash with a profile page");

$profile_index = prn_plugin($scratch, 'profile_index', array('views/profile/index.php' => '<?php'));
$why = PluginManager::coreViewClash($profile_name, $profile_index);
check($why !== null && strpos($why, "views/profile/$profile_name.php") !== false,
	"a plugin named '$profile_name' with views/profile/index.php clashes", (string)$why);

$serve = prn_plugin($scratch, 'serve', array('serve.php' => '<?php $routes = [];'));
check(PluginManager::coreViewClash($base_name, $serve) !== null, "a plugin named '$base_name' with a serve.php clashes");
check(PluginManager::coreViewClash($profile_name, $serve) !== null, "a plugin named '$profile_name' with a serve.php clashes");
check(PluginManager::coreViewClash('prn_no_core_page_' . getmypid(), $serve) === null,
	'a serve.php is fine for a name no core page has');

// ── B4 ──────────────────────────────────────────────────────────────────────
section("B4: a plugin's routes are held to its name, and its static routes are dropped");
$handler = function () { return true; };
$kept = RouteHelper::filterPluginRoutes('prnfix', array(
	'static' => array('/prnfix/assets/*' => array('cache' => 60), '/favicon.ico' => array()),
	'dynamic' => array(
		'/prnfix' => array('view' => 'views/index'),
		'/prnfix/list' => array('view' => 'views/list'),
		'/profile/prnfix/settings' => array('view' => 'views/profile/settings'),
		'/admin/prnfix/x' => array('view' => 'views/x'),
		'/prnfixother' => array('view' => 'views/index'),
		'/login' => array('view' => 'views/login'),
	),
	'custom' => array(
		'/prnfix/hook' => $handler,
		'/post/{slug}' => $handler,
		'/prnfix-evil/x' => $handler,
	),
	'bogus' => array('/prnfix/y' => array()),
));
check($kept['static'] === array(), 'static routes are dropped, even inside the plugin\'s name', json_encode(array_keys($kept['static'])));
check(array_keys($kept['dynamic']) === array('/prnfix', '/prnfix/list', '/profile/prnfix/settings', '/admin/prnfix/x'),
	'dynamic routes inside the name are kept, others dropped', json_encode(array_keys($kept['dynamic'])));
check(array_keys($kept['custom']) === array('/prnfix/hook'),
	'custom routes are held to the name like dynamic ones', json_encode(array_keys($kept['custom'])));
check(!isset($kept['bogus']), 'an unknown route type is dropped');

$src = file_get_contents("$root/includes/RouteHelper.php");
check(strpos($src, 'handlePluginRoutes') === false, 'the dead handlePluginRoutes hook is gone');

harness_finish();
