<?php
/**
 * A database for each suite that runs beside the others.
 *
 * Most db-tier suites share nothing but the database: they add rows, change
 * settings and count tables, so two at once would trip over each other. A run in a
 * private copy (tests/lib/private_copy.php) gives each of its workers a database of
 * its own, and there they cannot meet, whatever their code does.
 *
 * A worker database is what the test database is: the structure of the site's
 * database with its small reference tables (TestDatabaseHelper::copy()) and no
 * content. The first is made that way and the others are cloned from it, at the
 * start of every run that uses them, so none is ever behind. Each hands out ids of
 * its own range, and has upload folders of its own: a file no row names is one that
 * some code removes, and these databases have no row for any of the site's files. The copy's own
 * settings file reads the name from WORKER_DATABASE_ENV, so settings, models and
 * every process a suite starts use it, and nothing in the site's code knows that
 * such databases exist.
 *
 * What cannot run there stays in the serial batch, on the site's database:
 * a suite that asks for a page (the copy's web server is on that one), one that switches to the test database
 * itself, and one that says `needs: [site-data]` because it is about rows this
 * site has. A suite that should say so and does not mostly fails every time, on an
 * empty table. One that only checks less there passes, so the runner compares each
 * pass with the suite's last one on the site's database (coverage_checked_less()).
 *
 * @version 1.3 - each database's Fortress anchor store goes with its rows: every run hands out the same ids (card 439)
 * @version 1.2 - a suite that asks for a page stays on the site's database, where the copy's server is
 * @version 1.1 - the lock is one for the box, whichever tree the run is from
 * @version 1.0
 */

/** The database a process of a private copy uses in place of the site's. */
const WORKER_DATABASE_ENV = 'JOINERY_TEST_DBNAME';
/** The database TestDatabaseHelper::copy() fills, in place of the site's test database. */
const WORKER_DATABASE_COPY_ENV = 'JOINERY_TEST_DBCOPY';
/** How many suites run at once, each on its own database. */
const WORKER_DATABASES = 3;
/** Worker 2's ids start at twice this. A site's own are far below, and an int holds 21 of them. */
const WORKER_DATABASE_IDS = 100000000;
/** Under the copy: one folder for each worker database, holding its uploads/ and static_files/uploads/. */
const WORKER_DATABASE_FILES = '/cache/worker_files/';
/** What a worker database is called: the test database's name and this. */
const WORKER_DATABASE_NAME = '/_w[0-9]+$/';
/** Fewer suites than this do not pay for making the databases. */
const WORKER_DATABASES_FROM = 12;

/**
 * The lines a private copy's settings file ends with. The runner names a database to
 * every process of a copy, the site's own to those that belong there. One that lost the
 * name on the way (a cleared environment) is refused: falling back to the site's
 * database would let a suite work on the wrong one and mostly still pass.
 */
function worker_database_settings() {
	return "if ((string)getenv('" . WORKER_DATABASE_ENV . "') === '') throw new RuntimeException('" . WORKER_DATABASE_ENV . " is not set. Every process in this private test copy is told which database to use; pass the environment on to it (getenv(), not \$_ENV).');\n"
		. "\$this->settings['dbname'] = getenv('" . WORKER_DATABASE_ENV . "');\n"
		. "if (getenv('" . WORKER_DATABASE_COPY_ENV . "')) \$this->settings['dbname_test'] = getenv('" . WORKER_DATABASE_COPY_ENV . "');\n"
		. "if (preg_match('" . WORKER_DATABASE_NAME . "', getenv('" . WORKER_DATABASE_ENV . "'))) \$this->settings['upload_dir'] = dirname(__DIR__) . '" . WORKER_DATABASE_FILES . "' . getenv('" . WORKER_DATABASE_ENV . "') . '/uploads';\n";
}

/**
 * May this suite run on a worker database? $source is the text of its file, and
 * $d['_in_place'] says it runs from the real tree, $d['_web'] that it asks for pages.
 */
function worker_database_fits(array $d, $source) {
	$meta = $d['meta'];
	return in_array($meta['tier'], array('safe', 'db'), true) && !harness_is_shell_gate($d)
		&& empty($d['_in_place']) && empty($d['_web']) && empty($meta['alone']) && empty($meta['parallel'])
		&& !array_intersect(array('site-data', 'root'), $meta['needs'] ?? array())
		&& !harness_switches_database($source);
}

/**
 * Does a process of this copy that is told $name through $env use it as its $setting?
 * If it did not, the workers would all be on the site's own database, several
 * suites at once, and mostly still pass.
 */
function worker_database_heard($root, $env, $setting, $name) {
	$code = 'require ' . var_export($root . '/includes/PathHelper.php', true) . '; echo "is:" . Globalvars::get_instance()->get_setting(' . var_export($setting, true) . ');';
	$said = (string)shell_exec($env . '=' . escapeshellarg($name) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
	return substr($said, -strlen('is:' . $name)) === 'is:' . $name;
}

/**
 * The lock on the worker databases named after $base. The databases are the server's, so
 * it is not in the tree: a second clone of the site has a gate of its own, and the same
 * names. An account that cannot open another's file goes without worker databases.
 */
function worker_databases_lock($base) {
	return '/tmp/' . preg_replace('/[^A-Za-z0-9_]/', '_', $base) . '_workers.lock';
}

/**
 * Make $n worker databases. Returns [names, error]; on an error there are none and
 * the suites run in the serial batch. The names are one set for the box, so a lock
 * of their own is held until this process ends.
 */
function worker_databases_make($n, $root) {
	$settings = Globalvars::get_instance();
	$base = (string)$settings->get_setting('dbname_test');
	if ($base === '' || strpos($base, 'test') === false) return array(array(), 'this site has no test database to name them after');
	$names = array();
	for ($i = 1; $i <= $n; $i++) $names[] = $base . '_w' . $i;
	// Before anything is rebuilt: a name that is not heard would mean the site's own
	// test database, which another suite may be using.
	if (!worker_database_heard($root, WORKER_DATABASE_COPY_ENV, 'dbname_test', $names[0])) return array(array(), "this copy's settings do not read " . WORKER_DATABASE_COPY_ENV);
	static $lock = null; // 'e': a suite must not inherit it
	$lock = $lock ?? @fopen(worker_databases_lock($base), 'ce');
	if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return array(array(), 'another run is using them');
	$code = 'require ' . var_export($root . '/includes/PathHelper.php', true) . '; $r = TestDatabaseHelper::copy(); if (!$r["success"]) { echo $r["message"]; exit(1); }';
	exec(WORKER_DATABASE_COPY_ENV . '=' . escapeshellarg($names[0]) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out, $rc);
	if ($rc !== 0) return array(array(), implode(' ', $out));
	// In the environment, never on a command line, which every account can read.
	putenv('PGPASSWORD=' . (string)$settings->get_setting('dbpassword'));
	$made = worker_databases_clone($names, $base, $settings, $root);
	putenv('PGPASSWORD');
	return $made === '' ? array($names, '') : array(array(), $made);
}

/** The rest of worker_databases_make(): the first is filled, the others are cloned from it. Returns an error or ''. */
function worker_databases_clone(array $names, $base, $settings, $root) {
	$user = ' -U ' . escapeshellarg((string)$settings->get_setting('dbusername')) . ' ';
	foreach (array_slice($names, 1) as $name) {
		$out = array();
		exec('dropdb' . $user . '--if-exists --force ' . escapeshellarg($name) . ' 2>&1 && createdb' . $user . '-T ' . escapeshellarg($names[0]) . ' ' . escapeshellarg($name) . ' 2>&1', $out, $rc);
		if ($rc !== 0) return implode(' ', $out);
	}
	foreach ($names as $i => $name) {
		$files = dirname($root) . WORKER_DATABASE_FILES . $name;
		exec('rm -rf -- ' . escapeshellarg($files) . ' && mkdir -p -- ' . escapeshellarg($files . '/uploads') . ' ' . escapeshellarg($files . '/static_files/uploads'), $out, $rc);
		if ($rc !== 0) return "$name: its upload folders could not be made";
		// Its ids start where every run's do, so the anchor store an earlier run left
		// names this run's files (card 439).
		try {
			TestDatabaseHelper::forgetAnchorStore($name, dirname($root));
		} catch (RuntimeException $e) {
			return "$name: " . $e->getMessage();
		}
		$out = array();
		exec('psql' . $user . '-qAt -v ON_ERROR_STOP=1 -d ' . escapeshellarg($name) . ' -c ' . escapeshellarg("SELECT count(setval(format('%I.%I', schemaname, sequencename)::regclass, " . ($i + 1) * WORKER_DATABASE_IDS . ')) FROM pg_sequences WHERE max_value > ' . ($i + 2) * WORKER_DATABASE_IDS) . ' 2>&1', $out, $rc);
		if ($rc !== 0 || (int)end($out) < 1) return "$name: its ids could not be set: " . implode(' ', $out);
		if (!worker_database_heard($root, WORKER_DATABASE_ENV, 'dbname', $name)) return "a process told to use $name did not";
	}
	foreach (DbConnector::get_instance()->get_db_link()->query('SELECT datname FROM pg_database')->fetchAll(PDO::FETCH_COLUMN) as $old) {
		// Left by a run with more workers.
		if (strpos($old, $base . '_w') === 0 && preg_match(WORKER_DATABASE_NAME, $old) && !in_array($old, $names, true)) exec('dropdb' . $user . '--if-exists ' . escapeshellarg($old) . ' 2>&1');
	}
	return '';
}
