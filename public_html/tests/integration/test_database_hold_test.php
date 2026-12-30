<?php
/** @joinery-test
 * name: test_database_hold
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/lib/gate.php, public_html/includes/TestDatabaseHelper.php]
 * timeout: 300
 */
/**
 * A rebuild of the test database never cuts off a process that is on it (B592).
 *
 * The rebuild ends every connection to the old copy. Every way onto the test
 * database goes through DbConnector::set_test_mode(), which holds it
 * (TestDatabaseHelper::hold()), whoever started the process: a suite run by
 * hand as much as one of the runner's.
 *
 *   - a rebuild that may not wait is refused, naming the process, whose
 *     connection lives on; one that may wait starts once that process ends
 *   - a process that arrives during a rebuild waits for it
 *   - a process that holds the test database can rebuild it: it never waits
 *     for itself
 *   - the rebuilt copy has the site's plugins and the words their pages answer
 *     at, one with the other (B13)
 *   - the anchor store of the database it replaced goes with it (card 439), and
 *     the one in another tree does when a process there next holds the test
 *     database (card 441)
 *
 * On a scratch database of this suite's own, named as dbname_test in this
 * process and in the ones it starts. The shared test database is not touched.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$NAME = 'jy_test_hold_' . getmypid();
$settings = Globalvars::get_instance();
harness_set_setting_mem('dbname_test', $NAME);
$admin = new PDO('pgsql:host=localhost;port=5432;dbname=postgres', $settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
$admin->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$dir = harness_scratch_dir('test_db_hold');
$store = FortressAnchorStore::pathFor($NAME);
harness_defer(function () use ($store) { foreach (glob($store . '*') as $left) unlink($left); });
$children = array();
harness_defer(function () use ($admin, $NAME, &$children) {
	foreach ($children as $child) {
		if (proc_get_status($child)['running']) proc_terminate($child, 9);
		proc_close($child);
	}
	foreach (array($NAME, $NAME . '_staging') as $name) $admin->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)');
});
// What the old copy holds does not matter here, only that a process is on it.
$admin->exec('CREATE DATABASE "' . $NAME . '"');

// Each child is a script of its own, as a suite started by hand is: it names
// the scratch database as its test database, then runs $body.
$start = function (string $name, string $body) use ($dir, $NAME, &$children) {
	$file = $dir . '/' . $name . '.php';
	file_put_contents($file, '<?php require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';
		$ref = new ReflectionProperty("Globalvars", "settings"); $gv = Globalvars::get_instance();
		$all = $ref->getValue($gv); $all["dbname_test"] = ' . var_export($NAME, true) . '; $ref->setValue($gv, $all);
		$say = function ($line) { file_put_contents(' . var_export($dir . '/' . $name . '.log', true) . ', sprintf("%.3f %s\n", microtime(true), $line), FILE_APPEND); };
		$told = function ($word) { clearstatcache(); return file_exists(' . var_export($dir . '/' . $name . '.', true) . ' . $word); };
		' . $body);
	$children[$name] = proc_open(array(PHP_BINARY, $file), array(1 => array('file', $dir . '/' . $name . '.err', 'a'), 2 => array('file', $dir . '/' . $name . '.err', 'a')), $pipes);
	return $children[$name];
};
$log = function (string $name) use ($dir): array {
	$out = array();
	foreach (array_filter(explode("\n", (string)@file_get_contents($dir . '/' . $name . '.log'))) as $line) {
		list($at, $what) = explode(' ', $line, 2);
		$out[$what] = (float)$at;
	}
	return $out;
};
$wait_for = function (string $name, string $line, float $seconds = 15) use ($log): bool {
	for ($until = microtime(true) + $seconds; microtime(true) < $until; usleep(20000)) {
		if (isset($log($name)[$line])) return true;
	}
	return false;
};
$tell = function (string $name, string $word) use ($dir) { touch($dir . '/' . $name . '.' . $word); };
$told_err = function (string $name) use ($dir): string { return (string)@file_get_contents($dir . '/' . $name . '.err'); };

// On the test database, asking it something all the time, until told to end.
$SUITE = '$say("starts"); $db = DbConnector::get_instance(); $db->set_test_mode(); $say("on the test database");
	try {
		while (!$told("end")) { $db->get_db_link()->query("SELECT 1"); if ($told("ask")) $say("still on it"); usleep(20000); }
		$say("ends");
	} catch (Throwable $e) { $say("cut off"); }';

section('A process on the test database is not cut off');
$suite = $start('by_hand_suite', $SUITE);
check($wait_for('by_hand_suite', 'on the test database'), 'a suite started by hand is on the test database', $told_err('by_hand_suite'));
$pid = proc_get_status($suite)['pid'];
$r = TestDatabaseHelper::copy(TestDatabaseHelper::MODE_STRUCTURE, 0);
check($r['success'] === false && ($r['busy'] ?? '') === "by_hand_suite.php (pid $pid)", 'a rebuild that may not wait is refused, naming it', json_encode($r));
$tell('by_hand_suite', 'ask');
check($wait_for('by_hand_suite', 'still on it') && !isset($log('by_hand_suite')['cut off']), 'and its connection lives on', json_encode($log('by_hand_suite')));

$start('rebuild', '$r = TestDatabaseHelper::copy(TestDatabaseHelper::MODE_STRUCTURE, 90, function ($line) use ($say) { $say("waits"); echo $line; });
	$say($r["success"] ? "rebuilt" : "failed"); echo $r["message"];');
check($wait_for('rebuild', 'waits') && strpos($told_err('rebuild'), "by_hand_suite.php (pid $pid)") !== false, 'a rebuild that may wait says for whom', $told_err('rebuild'));
// A suite waits for the processes it starts. If one of them had to wait behind the
// rebuild, which waits for the suite, none of the three would ever go on.
$start('its_child', $SUITE);
check($wait_for('its_child', 'on the test database'), 'a process that arrives while the rebuild still waits gets on at once', $told_err('its_child'));
$tell('its_child', 'end');
$tell('by_hand_suite', 'end');
check($wait_for('rebuild', 'rebuilt', 120), 'and rebuilds it', $told_err('rebuild'));
$ends = $log('by_hand_suite')['ends'] ?? null;
check($ends !== null && $ends < ($log('rebuild')['rebuilt'] ?? 0), 'once the suite has ended by itself', json_encode(array($log('by_hand_suite'), $log('rebuild'))));
$words = function (PDO $on): array {
	return $on->query('SELECT paw_scope, paw_word, paw_plugin, paw_area FROM paw_plugin_area_words ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);
};
$copy = new PDO('pgsql:host=localhost;port=5432;dbname=' . $NAME, $settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
$copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$here = $words(DbConnector::get_instance()->get_db_link());
check($here !== array(), 'this site has plugins whose pages answer at a word (precondition)');
check($words($copy) === $here, 'the copy has the same words, beside the same plugins', json_encode($words($copy)));
$copy = null;

section('A process that arrives during a rebuild waits for it');
// This connection stands for a rebuild: it holds what one holds.
$key = $admin->prepare("SELECT pg_advisory_lock(hashtext('test_database'), hashtext(?))");
$key->execute(array($NAME));
$start('late_suite', $SUITE);
check($wait_for('late_suite', 'starts'), 'a suite starts');
for ($i = 0; $i < 250 && strpos($told_err('late_suite'), 'is being rebuilt by') === false; $i++) usleep(20000);
check(strpos($told_err('late_suite'), 'is being rebuilt by') !== false && !isset($log('late_suite')['on the test database']),
	'and says it waits, not on the test database yet', $told_err('late_suite'));
$admin->prepare("SELECT pg_advisory_unlock(hashtext('test_database'), hashtext(?))")->execute(array($NAME));
check($wait_for('late_suite', 'on the test database'), 'and goes on when the rebuild is done', $told_err('late_suite'));
$tell('late_suite', 'end');
check($wait_for('late_suite', 'ends'), 'to its own end', json_encode($log('late_suite')));

section('A process that holds it can rebuild it');
$outside = getenv('JOINERY_TEST_DB_HELD');
putenv('JOINERY_TEST_DB_HELD');
TestDatabaseHelper::hold();
check(getenv('JOINERY_TEST_DB_HELD') === '1', 'a runner it starts is told the test database is held');
if ($outside === false) putenv('JOINERY_TEST_DB_HELD');
// Time for the late suite's process to be gone; a wait for itself would use it all up.
(new FortressAnchorStore($store))->addFile(1);
$r = TestDatabaseHelper::copy(TestDatabaseHelper::MODE_STRUCTURE, 15);
check($r['success'], 'it does not wait for itself', $r['message']);
check(!file_exists($store), 'and the new copy starts with no anchor store: its files take the old one\'s ids (card 439)');
$oid = (string)$admin->query("SELECT oid FROM pg_database WHERE datname = '" . $NAME . "'")->fetchColumn();
check($oid !== '' && @file_get_contents($store . '.oid') === $oid, 'the number of the new copy lies beside where its store will be');
$free = $admin->prepare("SELECT pg_try_advisory_lock_shared(hashtext('test_database'), hashtext(?)), pg_try_advisory_lock(hashtext('test_database'), hashtext(?))");
$free->execute(array($NAME, $NAME));
check($free->fetch(PDO::FETCH_NUM) === array(true, false), 'and holds it as before: others may join, no rebuild may start');

section('A copy made from another tree');
// This tree's store then still lists the files of the database before it.
$files = function () use ($store): int { return is_file($store) ? (int)(new SQLite3($store, SQLITE3_OPEN_READONLY))->querySingle('SELECT COUNT(*) FROM files') : -1; };
(new FortressAnchorStore($store))->addFile(7);
$start('same_copy', '$say("starts"); TestDatabaseHelper::hold(); $say("holds");');
check($wait_for('same_copy', 'holds') && $files() === 1, 'the store of the copy that is there is kept', $told_err('same_copy'));
file_put_contents($store . '.oid', '1');
$start('other_copy', '$say("starts"); TestDatabaseHelper::hold(); $say("holds");');
check($wait_for('other_copy', 'holds') && $files() === -1, 'the store of another is gone once a process holds the test database', $told_err('other_copy'));
check(@file_get_contents($store . '.oid') === $oid, 'and the number is this one\'s');

harness_finish();
