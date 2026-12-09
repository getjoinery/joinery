<?php
/** @joinery-test
 * name: conversations_route
 * tier: db
 * env: any
 * needs: []
 */
/**
 * The Messages icon points at /profile/conversations. Where the messenger is
 * installed and on, that address hands off to it; everywhere else it must
 * serve the older conversations pages. A custom route that declines is a 404,
 * so each of the two routes is run here, in a child process, with the
 * messenger switched off, and must reach its page instead of declining.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$child = <<<'PHP'
chdir(%ROOT%);
require_once('includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
$GLOBALS['jy_returned'] = 'none';
register_shutdown_function(function () {
	$reached = false;
	foreach (get_included_files() as $f) {
		if (substr($f, -strlen(%VIEW%)) === %VIEW%) { $reached = true; }
	}
	echo "\nJYRESULT returned=" . $GLOBALS['jy_returned'] . ' reached=' . ($reached ? 'yes' : 'no') . "\n";
});
$settings = new class {
	public function get_setting($name, $a = true, $b = true) {
		return $name === 'messenger_active' ? false : Globalvars::get_instance()->get_setting($name, $a, $b);
	}
};
$routes = require('includes/core_routes.php');
$handler = $routes['custom'][%ROUTE%];
$session = SessionControl::get_instance();
$params = explode('/', %ROUTE%);
ob_start();
$r = $handler($params, $settings, $session, '');
ob_end_clean();
$GLOBALS['jy_returned'] = var_export($r, true);
PHP;

$root = dirname(__DIR__, 2);
// Read here too, so the runner knows this test depends on the route table.
$table = require($root . '/includes/core_routes.php');
check(isset($table['custom']['/profile/conversations'], $table['custom']['/profile/conversation']), 'core routes both addresses');
foreach (array('/profile/conversations' => 'views/profile/conversations.php', '/profile/conversation' => 'views/profile/conversation.php') as $route => $view) {
	section($route . ' with the messenger off');
	$code = str_replace(array('%ROOT%', '%VIEW%', '%ROUTE%'),
		array(var_export($root, true), var_export($view, true), var_export($route, true)), $child);
	$out = (string)shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
	$line = preg_match('/JYRESULT (.*)/', $out, $m) ? $m[1] : 'no result: ' . substr($out, -300);
	check(strpos($line, 'returned=false') === false, 'the route does not decline, which the router would answer with a 404', $line);
	check(strpos($line, 'reached=yes') !== false, 'it runs the older page', $line);
}

harness_finish();
