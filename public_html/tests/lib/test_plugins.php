<?php
/**
 * One suite at a time works with the plugins of the test database (B15).
 *
 * The plugin rows of a site belong with its plugins/ and theme/ folders. The test
 * database is one for every copy of the tree, and the folders are not: a suite's
 * fixture plugin is only in the copy it runs from. A sync from another copy, or its
 * Plugins page, finds the row and no folder, and switches the plugin off or notes it
 * as removed, under the suite that is using it.
 *
 * So a suite that is on the test database and uses PluginManager, ThemeManager or
 * the feature moves (PluginAddressMoves::adoptAll(), runOnce()), or writes a plugin's
 * or theme's row itself, says, before harness_test_mode():
 *
 *     require_once(__DIR__ . '/../lib/test_plugins.php');
 *     harness_hold_test_plugins();
 *
 * tests/estate/harness_contract_test.php fails one that does not. The lock is
 * PostgreSQL's, so it holds between copies of the tree, and for a suite started by hand
 * as for one of the runner's. The `alone: true` header is about the folders and one run.
 *
 * @version 1.0
 */

/** Set for what a holder starts: that never waits for the suite it is part of. */
const TEST_PLUGINS_HELD_ENV = 'JOINERY_TEST_PLUGINS_HELD';

/**
 * How long a suite waits for the others. They take turns in the order they came, so
 * this is one suite of each other session, and the longest takes about 150 seconds.
 */
const TEST_PLUGINS_WAIT_S = 600;

/**
 * Keep the plugin rows of the test database to this process until it ends, waiting for
 * the suite that has them. The wait is not counted as the suite's own time.
 */
function harness_hold_test_plugins(int $wait_s = TEST_PLUGINS_WAIT_S): void {
	static $link = null;   // the lock ends with this connection, so with the process
	if ($link !== null || (string)getenv(TEST_PLUGINS_HELD_ENV) !== '') return;
	$settings = Globalvars::get_instance();
	$test_db = (string)$settings->get_setting('dbname_test');
	// A lock is seen within one database: `postgres` is the one every copy shares.
	$link = new PDO('pgsql:host=localhost;port=5432;dbname=postgres', $settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
	$link->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	// PostgreSQL keeps 63 bytes of the name; the process id must be among them.
	$link->prepare("SELECT set_config('application_name', ?, false), set_config('lock_timeout', ?, false)")
		->execute(array(substr(basename((string)($_SERVER['argv'][0] ?? 'php')), 0, 45) . ' (pid ' . getmypid() . ')', $wait_s . 's'));
	$key = "hashtext('test_database_plugins'), hashtext(?)";
	$try = $link->prepare("SELECT pg_try_advisory_lock($key)");
	$try->execute(array($test_db));
	if (!$try->fetchColumn()) {
		$who = test_plugins_holder($link, $test_db);
		// On stderr: output here would keep a suite from opening its session.
		fwrite(STDERR, "  Waiting: the plugins of the test database are in use by $who.\n");
		$from = microtime(true);
		try {
			$link->prepare("SELECT pg_advisory_lock($key)")->execute(array($test_db));
		} catch (PDOException $e) {
			if ($e->getCode() !== '55P03') throw $e;
			check(false, 'the plugins of the test database are free within ' . $wait_s . ' s', 'in use by ' . test_plugins_holder($link, $test_db));
			// It has written nothing anywhere: on the test database it is not taken for one that wrote to the live one.
			harness_test_mode();
			harness_finish();
			exit(1);
		}
		$GLOBALS['__harness']['started'] += microtime(true) - $from;
	}
	putenv(TEST_PLUGINS_HELD_ENV . '=1');
}

/** Who has the plugins of the test database, for a message: "plugin_uninstall_test.php (pid 4711)". */
function test_plugins_holder(PDO $link, string $test_db): string {
	$q = $link->prepare("SELECT a.application_name FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
		WHERE l.locktype = 'advisory' AND l.objsubid = 2 AND l.granted
		AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database())
		AND l.classid::bigint = (hashtext('test_database_plugins')::bigint & 4294967295)
		AND l.objid::bigint = (hashtext(?)::bigint & 4294967295)");
	$q->execute(array($test_db));
	return (string)($q->fetchColumn() ?: 'a suite that has just ended');
}

/** Does a suite with this source take the lock? */
function harness_holds_test_plugins(string $source): bool {
	return strpos($source, 'harness_hold_test_plugins(') !== false;
}
