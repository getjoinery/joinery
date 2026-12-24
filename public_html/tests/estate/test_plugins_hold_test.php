<?php
/** @joinery-test
 * name: test_plugins_hold
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/lib/test_plugins.php]
 */
/**
 * Suites that work with the plugins of the test database take turns (tests/lib/test_plugins.php).
 *
 *   - a second one waits for the first, naming it, and goes on when that ends;
 *   - the wait is not counted as its own time;
 *   - what a holder starts does not wait for it;
 *   - one that would wait too long fails, naming the holder.
 *
 * The lock goes by the test database's name. This suite uses a name of its own, so it
 * never keeps a real suite waiting; no such database is made.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dir = harness_scratch_dir('test_plugins');
$children = array();
harness_defer(function () use (&$children) {
	foreach ($children as $child) {
		if (proc_get_status($child)['running']) proc_terminate($child, 9);
		proc_close($child);
	}
});
$NAME = 'jy_test_plugins_' . getmypid();
$start = function (string $name, string $body) use ($dir, $NAME, &$children) {
	$file = "$dir/$name.php";
	file_put_contents($file, '<?php require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';
		require ' . var_export(PathHelper::getIncludePath('tests/lib/test_plugins.php'), true) . ';
		$ref = new ReflectionProperty("Globalvars", "settings"); $gv = Globalvars::get_instance(); $gv->get_setting("dbname_test");
		$all = $ref->getValue($gv); $all["dbname_test"] = ' . var_export($NAME, true) . '; $ref->setValue($gv, $all);
		$began = microtime(true); $GLOBALS["__harness"] = array("started" => $began);
		function check($ok, $label, $detail = "") { echo "FAILED: $label: $detail\n"; }
		function harness_test_mode() { echo "on the test database\n"; }
		function harness_finish() { exit(1); }
		' . $body);
	$children[$name] = proc_open(array(PHP_BINARY, $file), array(1 => array('file', "$dir/$name.out", 'w'), 2 => array('file', "$dir/$name.err", 'w')), $pipes);
};
$out = function (string $name, string $stream = 'out') use ($dir): string { return (string)@file_get_contents("$dir/$name.$stream"); };
$wait_for = function (string $name, string $words, string $stream = 'out') use ($out): bool {
	for ($until = microtime(true) + 20; microtime(true) < $until; usleep(20000)) {
		if (strpos($out($name, $stream), $words) !== false) return true;
	}
	return false;
};

section('The second suite waits for the first');
$start('first', 'harness_hold_test_plugins(); echo "has them\n";
	passthru(PHP_BINARY . " " . escapeshellarg(' . var_export("$dir/part.php", true) . '));
	while (!file_exists(' . var_export("$dir/end", true) . ')) { usleep(20000); clearstatcache(); }');
file_put_contents("$dir/part.php", '<?php require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';
	require ' . var_export(PathHelper::getIncludePath('tests/lib/test_plugins.php'), true) . '; harness_hold_test_plugins(); echo "its part goes on\n";');
check($wait_for('first', 'has them'), 'the first has them at once', $out('first', 'err'));
check($wait_for('first', 'its part goes on'), 'a process it starts does not wait for it', $out('first', 'err'));
$pid = proc_get_status($children['first'])['pid'];
$start('impatient', 'harness_hold_test_plugins(1); echo "has them\n";');
$start('second', 'harness_hold_test_plugins(); echo "has them, ",
	$GLOBALS["__harness"]["started"] - $began > 0.5 ? "the wait is not counted" : "the wait is counted", "\n";');
check($wait_for('second', "in use by first.php (pid $pid)", 'err'), 'the second says whom it waits for', $out('second', 'err'));
check($wait_for('impatient', "FAILED: the plugins of the test database are free within 1 s: in use by first.php (pid $pid)"),
	'one that would wait too long fails, naming the holder', $out('impatient') . $out('impatient', 'err'));
check($wait_for('impatient', 'on the test database'), 'and is not taken for one that wrote to the live database', $out('impatient'));
check($out('second') === '', 'and the second still waits', $out('second'));
usleep(600000);
touch("$dir/end");
check($wait_for('second', 'has them, the wait is not counted'), 'it goes on when the first has ended, and the wait is not its own time', $out('second') . $out('second', 'err'));

harness_finish();
