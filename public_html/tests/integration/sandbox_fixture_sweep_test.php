<?php
/** @joinery-test
 * name: sandbox_fixture_sweep
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/lib/harness.php, public_html/tests/lib/sandbox.php]
 */
/**
 * What a killed sandbox suite leaves (tables, delete rules, a registry row) is
 * cleared at the next suite's boot, and a live one's is not, whichever copy of
 * the tree it runs from: a delete rule naming a table that is gone refuses
 * every delete of a user (harness_reclaim_sandbox_fixtures()).
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/sandbox.php');

$db = DbConnector::get_instance()->get_db_link();
$name = 'hts_sweep_probe';
$table = 'sbx_' . $name . '__rows';
harness_defer(function () use ($name) { sandbox_clear_fixture_rows($name); });

// A rule about a missing table names a source nobody deletes from, so it never
// refuses another run's user in the moment it stands.
$plant = function (bool $with_table) use ($db, $table) {
	if ($with_table) {
		$db->exec("CREATE TABLE IF NOT EXISTS {$table} (qsw_id int8, qsw_usr_user_id int8)");
	}
	$db->prepare("INSERT INTO del_deletion_rules (del_source_table, del_target_table, del_target_column, del_action, del_plugin)
		VALUES (?, ?, 'qsw_usr_user_id', 'prevent', 'hts_sweep_probe')")->execute(array($with_table ? 'usr_users' : 'hts_sweep_source', $table));
};
$left = function () use ($db, $table) {
	$q = $db->prepare('SELECT (SELECT COUNT(*) FROM del_deletion_rules WHERE del_target_table = ?) + (SELECT COUNT(*) FROM pg_tables WHERE tablename = ?)');
	$q->execute(array($table, $table));
	return (int)$q->fetchColumn();
};
$deletes = function () {
	$user = make_user('SweepProbe');
	try {
		$user->permanent_delete();
		return true;
	} catch (Throwable $e) {
		return $e->getMessage();
	}
};

section('A killed run\'s table and rule');
$plant(true);
check($left() === 2, 'are there to begin with');
harness_reclaim_sandbox_fixtures($db);
check($left() === 0, 'are both gone after the sweep');
$ok = $deletes();
check($ok === true, 'and a user can be deleted', (string)$ok);

section('A rule whose table is already gone');
$plant(false);
harness_reclaim_sandbox_fixtures($db);
check($left() === 0, 'goes too');

section('A run alive in another copy of the tree, with a temporary folder of its own');
// The name is held before the rows are there: a suite starting between the two
// would clear them, as it should.
// It has a temporary folder of its own, as a review's copy may: the database is
// shared all the same, so the lock has to be.
$holder = proc_open(array(PHP_BINARY, '-r', 'require $argv[1]; $f = sandbox_name_lock($argv[2], false); echo $f ? "held\n" : "not held\n"; fgets(STDIN);',
	'--', PathHelper::getIncludePath('tests/lib/sandbox.php'), $name), array(array('pipe', 'r'), array('pipe', 'w')), $pipes, null,
	array('TMPDIR' => harness_scratch_dir('sweep_tmp')) + getenv());
check(trim((string)fgets($pipes[1])) === 'held', 'another process holds its name');
$plant(true);
harness_reclaim_sandbox_fixtures($db);
check($left() === 2, 'its table and rule stay');
fwrite($pipes[0], "\n");
fclose($pipes[0]);
fclose($pipes[1]);
proc_close($holder);
harness_reclaim_sandbox_fixtures($db);
check($left() === 0, 'and go once that process has ended without clearing them');

section('Its folder in plugins/');
$folder = PathHelper::getIncludePath('plugins') . '/' . $name;
harness_defer(function () use ($folder) { harness_remove_tree($folder); });
$write = function (int $age, bool $whole_plugin = false) use ($folder, $name) {
	harness_remove_tree($folder);
	mkdir($folder . '/src/views', 0755, true);
	file_put_contents($folder . '/src/views/board.php', "<?php\n");
	file_put_contents($folder . '/manifest.json', json_encode(array('name' => $name, 'id' => str_repeat('ab', 16), 'title' => 'Probe')));
	if ($whole_plugin) {
		// The suites that read every plugin.json pass over one that says this.
		file_put_contents($folder . '/plugin.json', json_encode(array('name' => $name, 'description' => 'Harness fixture; safe to delete')));
	}
	touch($folder . '/manifest.json', time() - $age);
	touch($folder, time() - $age);
	clearstatcache();
};
$write(0);
// Without a manifest first: a yes is remembered for the folder.
rename($folder . '/manifest.json', $folder . '/manifest.away');
check(harness_is_fixture_plugin_path($folder . '/src/views/board.php'), 'a walk over the tree skips it while it has no manifest: half written, or half removed');
rename($folder . '/manifest.away', $folder . '/manifest.json');
check(harness_is_fixture_plugin_path($folder . '/src/views/board.php'), 'and whatever its manifest says');
unlink($folder . '/manifest.json');
harness_reclaim_sandbox_fixtures($db);
check(is_dir($folder), 'a new one stays: its suite may have left it for the root step');
$write(HARNESS_STALE_FIXTURE_SECONDS + 60, true);
harness_reclaim_sandbox_fixtures($db);
check(is_file($folder . '/plugin.json'), 'one with a plugin.json is a plugin, and stays');
$write(HARNESS_STALE_FIXTURE_SECONDS + 60);
harness_reclaim_sandbox_fixtures($db);
clearstatcache();
check(!file_exists($folder), 'an old one nobody holds goes, with everything in it');

harness_finish();
