<?php
/**
 * Routes one request in a process of its own, for
 * tests/integration/plugin_page_addresses_test.php: a page that is not found
 * ends the process (RouteHelper::show404() exits), so a test cannot ask in its
 * own. Settings given are changed in memory only, never stored.
 *
 * Usage:
 *   php route_in_child.php route PATH [SETTING=VALUE ...]
 *   php route_in_child.php handler PATTERN HANDLER [SETTING=VALUE ...]
 *
 * The page cache is pointed at an empty directory of the child's own, removed
 * when it ends: a setting changed in memory flushes nothing, so the site's
 * cached copy of the page would answer for it, and a page built under a changed
 * setting must never be stored for visitors.
 *
 * Writes the page to stdout and "CHILD_STATUS=<code>" to stderr when it ends
 * (200 when no code was set).
 */
require_once(__DIR__ . '/../../../includes/PathHelper.php');

$mode = $argv[1] ?? '';
$rest = array_slice($argv, 2);
$positional = array();
$gv = Globalvars::get_instance();
$ref = new ReflectionProperty('Globalvars', 'settings');
foreach ($rest as $arg) {
	if (preg_match('/^([a-z0-9_]+)=(.*)$/', $arg, $m)) {
		$gv->get_setting($m[1]);
		$arr = (array)$ref->getValue($gv);
		$arr[$m[1]] = $m[2];
		$ref->setValue($gv, $arr);
	} else {
		$positional[] = $arg;
	}
}

$cache_dir = sys_get_temp_dir() . '/route_in_child_' . getmypid() . '_' . bin2hex(random_bytes(4));
StaticPageCache::setCacheDirForTests($cache_dir);

register_shutdown_function(function () use ($cache_dir) {
	foreach ((array)glob($cache_dir . '/{,.}[!.]*', GLOB_BRACE) as $left) {
		@unlink($left);
	}
	@rmdir($cache_dir);
	$code = http_response_code();
	fwrite(STDERR, "\nCHILD_STATUS=" . ($code ?: 200) . "\n");
});

$_SERVER['REQUEST_METHOD'] = 'GET';
if ($mode === 'route') {
	$_SERVER['REQUEST_URI'] = '/' . ltrim($positional[0], '/');
	$_REQUEST['__route'] = ltrim($positional[0], '/');
	include(PathHelper::getIncludePath('serve.php'));
} elseif ($mode === 'handler') {
	$pattern = $positional[0];
	$route = array('pattern' => $pattern, 'path' => $pattern, 'handler' => $positional[1]);
	if (!RouteHelper::handleDynamicRoute($route, array(), null)) {
		http_response_code(404);
	}
} else {
	fwrite(STDERR, "unknown mode\n");
	exit(2);
}
