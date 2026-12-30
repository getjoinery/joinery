<?php
/** @joinery-test
 * name: worker_databases
 * tier: safe
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/run.php, public_html/tests/lib/launch.php, public_html/includes/TestDatabaseHelper.php]
 */
/**
 * A database for each suite that runs beside the others
 * (tests/lib/worker_databases.php): which suites may have one, that a process
 * started for one really uses it, that no anchor store outlives the database it
 * was for, and the order run_batches() keeps.
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
require_once(__DIR__ . '/../lib/gate.php');
require_once(__DIR__ . '/../lib/batches.php');
require_once(__DIR__ . '/../lib/launch.php');
harness_boot();

$tmp = sys_get_temp_dir() . '/joinery-worker-databases-' . getmypid();
mkdir($tmp . '/tests', 0755, true);
harness_defer(function () use ($tmp) { exec('rm -rf -- ' . escapeshellarg($tmp)); });

section('Which suites fit');
$d = function ($meta = array(), $path = 'x_test.php', $more = array()) {
	return array('path' => '/r/tests/' . $path, 'meta' => $meta + array('name' => 'x', 'tier' => 'db', 'env' => 'any', 'needs' => array(), 'parallel' => false, 'alone' => false)) + $more;
};
check(worker_database_fits($d(), '<?php'), 'a db-tier suite does');
check(worker_database_fits($d(array('tier' => 'safe')), '<?php'), 'so does a safe one of the serial batch');
foreach (array(
	'a shell gate' => array($d(array(), 'x_gate.sh'), ''),
	'one that runs from the real tree' => array($d(array(), 'x_test.php', array('_in_place' => '/real')), ''),
	'one that asks for pages' => array($d(array(), 'x_test.php', array('_web' => true)), ''),
	'one that runs alone' => array($d(array('alone' => true)), ''),
	'one already in the read-only pool' => array($d(array('tier' => 'safe', 'parallel' => true)), ''),
	'one about the rows this site has' => array($d(array('needs' => array('site-data'))), ''),
	'root\'s own work' => array($d(array('needs' => array('root'))), ''),
	'the test-db lane' => array($d(array('tier' => 'test-db')), ''),
	'one that switches to the test database' => array($d(), 'harness_test_mode();'),
	'one that switches by the connector' => array($d(), 'DbConnector::get_instance()->set_test_mode();'),
) as $what => $case) {
	check(!worker_database_fits($case[0], $case[1]), "$what does not");
}

section('A process started for one uses it');
$settings_for = function ($env) {
	$file = tempnam(sys_get_temp_dir(), 'joinery-worker-settings-');
	file_put_contents($file, "<?php\n\$this->settings = array('dbname' => 'site', 'dbname_test' => 'site_test');\n" . worker_database_settings());
	$code = '$o = new class { public $settings; function r($f) { require $f; return $this->settings; } }; echo implode(" ", $o->r($argv[1]));';
	$out = trim((string)shell_exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg($file) . ' 2>/dev/null'));
	unlink($file);
	return $out;
};
$told = 'env -u ' . WORKER_DATABASE_COPY_ENV . ' ' . WORKER_DATABASE_ENV . '=';
check($settings_for($told . 'site') === 'site site_test', 'told the site\'s database, the settings are the site\'s own', $settings_for($told . 'site'));
$said = $settings_for($told . 'test_w1');
check(strpos($said, 'test_w1 site_test ') === 0, 'a worker\'s name takes the place of the site\'s database', $said);
check(substr($said, -strlen(WORKER_DATABASE_FILES . 'test_w1/uploads')) === WORKER_DATABASE_FILES . 'test_w1/uploads', 'and its uploads are its own: these rows name none of the site\'s files, so a sweep would take them all', $said);
check(strpos($settings_for('env -u ' . WORKER_DATABASE_ENV), 'site') === false, 'a process told nothing gets no settings: it never falls back to the site\'s database');

mkdir($tmp . '/deaf/includes', 0755, true);
file_put_contents($tmp . '/deaf/includes/PathHelper.php', '<?php class Globalvars { static function get_instance() { return new self; } function get_setting($n) { return "site_test"; } }');
check(!worker_database_heard($tmp . '/deaf', WORKER_DATABASE_COPY_ENV, 'dbname_test', 'w1') && worker_database_heard($tmp . '/deaf', WORKER_DATABASE_COPY_ENV, 'dbname_test', 'site_test'),
	'a copy whose settings do not read the name is found out');
list($names, $why) = worker_databases_make(2, $tmp . '/deaf');
check($names === array() && strpos($why, 'do not read') !== false, 'and nothing is rebuilt for it', $why);

$shared = $tmp . '/shared/public_html';
$named = 'zz_test_' . getmypid(); // databases of its own name, so its lock is not a real run's
harness_set_setting_mem('dbname_test', $named);
mkdir($shared . '/includes', 0755, true);
file_put_contents($shared . '/includes/PathHelper.php', '<?php class Globalvars { static function get_instance() { return new self; } function get_setting($n) { return getenv("' . WORKER_DATABASE_COPY_ENV . '") ?: "site_test"; } } class TestDatabaseHelper { static function copy() { return array("success" => false, "message" => "asked to rebuild"); } }');
harness_defer(function () use ($named) { @unlink(worker_databases_lock($named)); });
$taken = fopen(worker_databases_lock($named), 'c');
flock($taken, LOCK_EX);
list($names, $why) = worker_databases_make(2, $shared);
check($names === array() && strpos($why, 'another run') !== false, 'the names are one set for the box: a second run goes without, from whichever tree', $why);
flock($taken, LOCK_UN);
list($names, $why) = worker_databases_make(2, $shared);
check($names === array() && $why === 'asked to rebuild', 'and once they are free it makes its own', $why);

section('A test database made again takes no anchor store with it');
// Its ids start again, and the store lists the files of the one before (card 439).
$stores = $tmp . '/' . FortressAnchorStore::DIR;
mkdir($stores, 0755, true);
$live = (string)Globalvars::get_instance()->get_setting('dbname');
foreach (array($named . '_w1', $named . '_w2', $live) as $name) foreach (array('', '-wal', '-shm') as $tail) touch($stores . '/' . $name . '.sqlite' . $tail);
TestDatabaseHelper::forgetAnchorStore($named . '_w1', $tmp);
check(glob($stores . '/' . $named . '_w1*') === array(), 'its store goes, with what SQLite keeps beside it', implode(' ', glob($stores . '/*')));
foreach (array($live, '', 'getjoinery') as $name) {
	$said = '';
	try { TestDatabaseHelper::forgetAnchorStore($name, $tmp); } catch (RuntimeException $e) { $said = $e->getMessage(); }
	check($said !== '', "'$name' is refused: it is no test database");
}
check(count(glob($stores . '/*')) === 6, 'and no other database\'s store is touched', implode(' ', glob($stores . '/*')));
// The database is one for the machine, the store one per tree: which database it was for lies beside it (card 441).
$ours = $stores . '/' . $named . '_w2.sqlite';
file_put_contents($ours . '.oid', '100');
TestDatabaseHelper::matchAnchorStore($named . '_w2', '100', $tmp);
check(is_file($ours) && is_file($ours . '-wal'), 'the store of the database that is there stays');
TestDatabaseHelper::matchAnchorStore($named . '_w2', '', $tmp);
check(is_file($ours), 'and stays when there is no such database to ask about');
TestDatabaseHelper::matchAnchorStore($named . '_w2', '101', $tmp);
check(glob($ours . '*') === array($ours . '.oid') && file_get_contents($ours . '.oid') === '101', 'the store of one made again goes, and its number is kept', implode(' ', glob($stores . '/*')));
touch($ours);
unlink($ours . '.oid');
TestDatabaseHelper::matchAnchorStore($named . '_w2', '101', $tmp);
check(!is_file($ours) && file_get_contents($ours . '.oid') === '101', 'so does one with no number beside it');
foreach (array($live, 'getjoinery') as $name) {
	$said = '';
	try { TestDatabaseHelper::matchAnchorStore($name, '101', $tmp); } catch (RuntimeException $e) { $said = $e->getMessage(); }
	check($said !== '' && !is_file($stores . '/' . $name . '.sqlite.oid'), "'$name' is refused, and nothing is written for it");
}
check(count(glob($stores . '/' . $live . '.sqlite*')) === 3, 'the live site\'s store is as it was');

section('The order of a run');
// Each suite writes when it began and ended, and on which database.
$site = (string)getenv(WORKER_DATABASE_ENV); // none in the real tree; in a copy every process has a name
file_put_contents($tmp . '/tests/log', '');
$suite = function ($name, $ms, $meta = array(), $ext = 'sh') use ($tmp) {
	file_put_contents("$tmp/tests/$name.$ext", "echo \"+$name \$" . WORKER_DATABASE_ENV . "\" >> $tmp/tests/log\nsleep " . ($ms / 1000) . "\necho \"-$name\" >> $tmp/tests/log\n");
	return array('path' => "$tmp/tests/$name.$ext", 'meta' => $meta + array('name' => $name, 'tier' => 'safe', 'env' => 'any', 'needs' => array(), 'covers' => array(), 'timeout' => 20));
};
$go = function (array $workers, array $databases, array $serial) use ($tmp) {
	file_put_contents($tmp . '/tests/log', '');
	$done = array();
	run_batches(array(), array(), $serial, $tmp, null, function ($r) use (&$done) { $done[] = $r['name']; }, function () {}, $workers, $databases);
	return array($done, file($tmp . '/tests/log', FILE_IGNORE_NEW_LINES));
};
list($done, $log) = $go(array($suite('w1', 400), $suite('w2', 400), $suite('w3', 100), $suite('w4', 100)), array('one', 'two'), array($suite('s1', 100), $suite('s2', 100)));
sort($done);
check($done === array('s1', 's2', 'w1', 'w2', 'w3', 'w4'), 'every suite runs once', json_encode($done));
$on = array(); $holding = array(); $clash = '';
foreach ($log as $line) {
	if ($line[0] === '+') {
		list($name, $db) = explode(' ', substr($line, 1)) + array('', '');
		if ($db !== '') { if (isset($holding[$db])) $clash = "$name joined {$holding[$db]} on $db"; $holding[$db] = $name; }
		$on[$name] = $db;
	} else {
		$holding = array_diff($holding, array(substr($line, 1)));
	}
}
check($clash === '', 'no database ever has two suites on it', $clash);
check($on['s1'] === $site && $on['s2'] === $site && count(array_unique(array_intersect_key($on, array('w1' => 1, 'w2' => 1)))) === 2, 'the serial suites keep the site\'s database, the workers have theirs', json_encode($on));
check(in_array('+s1 ' . $site, $log, true) && array_search('+s1 ' . $site, $log, true) < array_search('-w1', $log, true), 'the serial batch does not wait for the workers', implode(' | ', $log));
list($done, $log) = $go(array($suite('w1', 10), $suite('w2', 10)), array(), array($suite('s1', 10)));
check($done === array('w1', 'w2', 's1') && in_array('+w1 ' . $site, $log, true), 'with no databases they run in the serial batch, on the site\'s', json_encode($log));

harness_finish();
