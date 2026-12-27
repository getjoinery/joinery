<?php
/** @joinery-test
 * name: fixture_reclaim
 * tier: db
 * env: dev-only
 * alone: true   # its last check needs no other run alive
 * needs: []
 */
/**
 * The stale-fixture reclaim sweep — the thing that ended the recurring chore
 * of hand-deleting rows a killed run stranded.
 *
 * A SIGKILL skips teardown, so a killed suite's fixture rows outlive it and
 * red the referential_integrity gate until someone deletes them by hand.
 * harness_cleanup_stale_fixtures() (run at every db-tier suite's boot)
 * reclaims them. Several agents run suites on this box at once, so a fixture
 * is judged by whether the run that made it is alive: every run holds a lock
 * on cache/tests/live/<run_token>, and the token is in a user's address and
 * in a named row's name (harness_fixture_name()). What this suite pins:
 *
 *  - a dead run's user or named row (lock file there, nobody holding it) goes
 *    at once, whatever its age;
 *  - a live run's (lock held) is NEVER touched, however old;
 *  - one whose token has no lock file, or a named row that carries no token,
 *    goes only past the two-hour floor;
 *  - in a table with no birth column such a row goes only while no other run
 *    is alive, and a dead run's row goes even while one is;
 *  - a run alive in another copy of the tree, whose lock file is not here, is
 *    live by its lock in the database;
 *  - a row a finished run left under its own token fails that run;
 *  - a tier that promises no side effects (safe) never sweeps;
 *  - a delete that met a table another suite had just removed is made once more.
 *
 * The other runs are faked: a lock file this suite holds stands in for a live
 * run, one it leaves unheld for a dead run, and no file for an unknown one; a
 * second connection holding a token's lock is a run in another copy.
 * Stale is made by backdating the very columns the sweep ages by.
 *
 * Run: php tests/integration/fixture_reclaim_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
// Past the floor by a margin: a row born exactly at the floor is not older
// than it, and the sweep often runs within the same second.
$past_floor = gmdate('Y-m-d H:i:s', time() - HARNESS_STALE_FIXTURE_SECONDS - 600);
$live_dir = harness_shared_dir('live');   // the folder every run's lock is in, not this run's scratch

/** A token no real run holds. */
$other_token = function () { return bin2hex(random_bytes(4)); };

/** The database lock of a run with $token, on a connection of its own: that run is alive to every copy of the
 *  tree, so none sweeps its rows. $let_go ends it and waits until the database says so. */
$hold_in_database = function (string $token): PDO {
	$db = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
	$db->prepare("SELECT pg_advisory_lock_shared(hashtext('harness_run'), ?::bit(32)::int4)")->execute(array('x' . $token));
	return $db;
};
$let_go = function (?PDO &$held_in_database, string $token): void {
	$held_in_database = null;   // the lock ends with the connection
	for ($i = 0; $i < 50 && in_array($token, harness_live_runs(), true); $i++) { usleep(20000); }
};

/** A fixture user shaped like make_user_row()'s but minted under another
 *  run's token, deliberately UNREGISTERED — the sweep under test is its
 *  teardown. The finally below is the backstop. */
$stranded_users = array();
$make_stranded_user = function ($token, $birth) use (&$stranded_users) {
	$u = new User(NULL);
	$u->set('usr_first_name', 'HarnessTest');
	$u->set('usr_last_name', 'UserReclaim');
	$u->set('usr_email', 'harnesstest_reclaim_' . strtolower(LibraryFunctions::random_string(6))
		. '_' . $token . '@' . HARNESS_FIXTURE_DOMAIN);
	$u->set('usr_password', User::GeneratePassword('TestPassword_reclaim'));
	$u->set('usr_permission', 0);
	$u->set('usr_terms_accepted_time', $birth);
	$u->save();
	$u->load();
	$stranded_users[] = $u;
	return $u;
};
$user_exists = function ($id) use ($db) {
	$q = $db->prepare('SELECT count(*) FROM usr_users WHERE usr_user_id = ?');
	$q->execute(array($id));
	return (int)$q->fetchColumn() === 1;
};

/** A row's name as another run would make it. */
$name_of_run = function ($label, $token) { return 'HarnessTest ' . $label . ' [' . $token . ']'; };

/** An event or a campaign email of that name, unregistered like the users
 *  above. The event is backdated to $birth when one is given. */
$stranded_rows = array();
$make_stranded_event = function ($name, $birth = null) use ($db, &$stranded_rows) {
	$e = new Event(NULL);
	$e->set('evt_name', $name);
	$e->save();
	$e->load();
	$stranded_rows[] = $e;
	if ($birth !== null) {
		$q = $db->prepare('UPDATE evt_events SET evt_create_time = ? WHERE evt_event_id = ?');
		$q->execute(array($birth, $e->key));
	}
	return $e;
};
$make_stranded_email = function ($name) use (&$stranded_rows) {
	$m = new Email(NULL);
	$m->set('eml_subject', $name);
	$m->set('eml_message_plain', 'body');
	$m->set('eml_status', Email::EMAIL_CREATED);
	$m->save();
	$m->load();
	$stranded_rows[] = $m;
	return $m;
};
$row_exists = function ($row) use ($db) {
	$q = $db->prepare('SELECT count(*) FROM ' . $row::$tablename . ' WHERE ' . $row::$pkey_column . ' = ?');
	$q->execute(array($row->key));
	return (int)$q->fetchColumn() === 1;
};
$has_events = class_exists('Event');
$has_emails = class_exists('Email');

$lock_files = array();
$held = array();
try {
	// ------------------------------------------------------------------
	section('A fixture\'s name carries its run\'s token');

	$own = $GLOBALS['__harness']['run_token'];
	check(harness_fixture_name('x y') === $name_of_run('x y', $own) && harness_fixture_name('x y') === harness_fixture_name('x y'),
		'the name is the prefix, the label and the token, the same each time', harness_fixture_name('x y'));
	check(harness_fixture_name_token(harness_fixture_name('x')) === $own, 'and the token reads back from it');
	check(harness_fixture_name_token($name_of_run('[0badf00d]', 'deadbeef') . ' (copy)') === 'deadbeef',
		'the last one counts, with words after it or a like one before');
	check(harness_fixture_name_token('HarnessTest x') === '' && harness_fixture_name_token('HarnessTest x deadbeef') === ''
		&& harness_fixture_name_token('A site [deadbeef]') === '' && harness_fixture_name_token(null) === '',
		'a name written by hand carries none, nor does one that is no fixture\'s');

	// ------------------------------------------------------------------
	section('A dead run\'s fixtures go at once');

	$dead = $other_token();
	$lock_files[] = $live_dir . '/' . $dead;
	touch($live_dir . '/' . $dead);   // the file a run leaves, with nobody holding it
	check(harness_run_token_state($dead) === 'dead', 'an unheld lock file reads as a dead run');
	$u = $make_stranded_user($dead, gmdate('Y-m-d H:i:s'));
	harness_cleanup_stale_fixtures();
	check(!$user_exists($u->key),
		'a dead run\'s user is reclaimed, young as it is', 'user ' . $u->key . ' survived');
	if ($has_events) {
		$e = $make_stranded_event($name_of_run('ReclaimDead', $dead));
		harness_cleanup_stale_fixtures();
		check(!$row_exists($e), 'so is its named row', 'event ' . $e->key . ' survived');
	} else {
		harness_skip('a dead run\'s named row is reclaimed', 'event_manager not active here');
	}

	// ------------------------------------------------------------------
	section('A live run\'s fixtures are never touched');

	$live = $other_token();
	$lock_files[] = $live_dir . '/' . $live;
	$fh = fopen($live_dir . '/' . $live, 'c');
	check($fh && flock($fh, LOCK_EX | LOCK_NB), 'this suite holds a lock standing in for another live run');
	$held[] = $fh;
	check(harness_run_token_state($live) === 'live', 'a held lock reads as a live run');
	// The lock file says so in this copy of the tree only; a suite starting in another would take the rows (X12).
	$alive = $hold_in_database($live);
	$u = $make_stranded_user($live, $past_floor);
	$e = $has_events ? $make_stranded_event($name_of_run('ReclaimLive', $live), $past_floor) : null;
	$m = $has_emails ? $make_stranded_email($name_of_run('ReclaimLive', $live)) : null;
	harness_cleanup_stale_fixtures();
	check($user_exists($u->key), 'a live run\'s user is left alone, old as it is');
	check(!$e || $row_exists($e), 'so is its named row');
	check(!$m || $row_exists($m), 'and its row in a table with no birth column');
	flock($fh, LOCK_UN);
	$let_go($alive, $live);
	check(harness_run_token_state($live) === 'dead', 'and reads as dead once the lock is let go');
	harness_cleanup_stale_fixtures();
	check(!$user_exists($u->key), 'then the next sweep takes it', 'user ' . $u->key . ' survived');
	check((!$e || !$row_exists($e)) && (!$m || !$row_exists($m)), 'and its named rows with it');

	// ------------------------------------------------------------------
	section('A killed suite\'s scratch database goes, a running one\'s stays');

	$gone_pid = (int)trim((string)shell_exec('sh -c \'echo $$\''));
	$databases = array('jy_sst_' . $gone_pid => false, 'jy_sst_' . getmypid() => true, 'jy_sst_' . $gone_pid . 'x' => true);
	foreach ($databases as $name => $stays) {
		$db->exec('CREATE DATABASE "' . $name . '" TEMPLATE template0');
		harness_defer(function () use ($db, $name) { $db->exec('DROP DATABASE IF EXISTS "' . $name . '"'); });
	}
	harness_cleanup_stale_fixtures();
	foreach ($databases as $name => $stays) {
		$q = $db->prepare('SELECT count(*) FROM pg_database WHERE datname = ?');
		$q->execute(array($name));
		check(((int)$q->fetchColumn() === 1) === $stays, $name . ($stays ? ' is left alone' : ' is dropped: its process is gone'));
	}
	check(!harness_process_is_gone(1) && !harness_process_is_gone(getmypid()) && harness_process_is_gone($gone_pid),
		'another account\'s process counts as running, and only one that does not exist is gone');
	check(harness_scratch_database_pid('jt_2026') === 0 && harness_scratch_database_pid('jy_shop_2026') === 0,
		'a site\'s database that only looks alike is never one of them');

	// ------------------------------------------------------------------
	section('With no lock file, the two-hour floor decides');

	$unknown = $other_token();
	check(harness_run_token_state($unknown) === 'unknown', 'a token with no lock file reads as unknown');
	$old = $make_stranded_user($unknown, $past_floor);
	$young = $make_stranded_user($unknown, gmdate('Y-m-d H:i:s'));
	harness_cleanup_stale_fixtures();
	check(!$user_exists($old->key),
		'an unknown run\'s user older than the floor is reclaimed', 'user ' . $old->key . ' survived');
	check($user_exists($young->key),
		'an unknown run\'s user younger than the floor is left alone — it may belong to a live run');

	if ($has_events) {
		// One names a run with no lock file; the other names no run at all.
		foreach (array($name_of_run('ReclaimProbe', $unknown), 'HarnessTest ReclaimProbe') as $name) {
			$old = $make_stranded_event($name, $past_floor);
			$young = $make_stranded_event($name);
			harness_cleanup_stale_fixtures();
			check(!$row_exists($old), $name . ': a row older than the floor is reclaimed', 'event ' . $old->key . ' survived');
			check($row_exists($young), 'and a younger one is left alone');
			$young->permanent_delete();
		}
	} else {
		harness_skip('a stale HarnessTest-named family row is reclaimed too', 'event_manager not active here');
	}

	// ------------------------------------------------------------------
	section('A table with no birth column goes only while no other run is alive');

	// The example is the email_lists plugin's campaign table.
	if ($has_emails) {
		// An email has no creation time to age by, so a row that names no run
		// cannot be judged stale by the floor; a live run might still be using it.
		$timeless = $make_stranded_email('HarnessTest ReclaimTimeless');
		$dead_email = $make_stranded_email($name_of_run('ReclaimTimeless', $dead));
		$other = $other_token();
		$lock_files[] = $live_dir . '/' . $other;
		$fh = fopen($live_dir . '/' . $other, 'c');
		check($fh && flock($fh, LOCK_EX | LOCK_NB), 'this suite holds a lock standing in for another live run');
		$held[] = $fh;
		harness_cleanup_stale_fixtures();
		check($row_exists($timeless), 'while another run is alive, the email that names no run is left alone');
		check(!$row_exists($dead_email), 'a dead run\'s email is reclaimed all the same', 'email ' . $dead_email->key . ' survived');
		flock($fh, LOCK_UN);
		// Whether another run is alive is read here and again inside the
		// sweep, and a suite somebody runs by hand can start between the two:
		// the sweep then leaves the email, rightly. So the sweep is made
		// again while no run is alive and the email is still there. The
		// reading that stopped it is the one the skip goes by: read once
		// more afterwards, a run that had ended by then would fail the check.
		$other_alive = false;
		for ($try = 0; $try < 3 && $row_exists($timeless); $try++) {
			$other_alive = harness_other_run_live();
			if ($other_alive) {
				break;
			}
			harness_cleanup_stale_fixtures();
		}
		if ($row_exists($timeless) && $other_alive) {
			harness_skip('with no other run alive, the email is reclaimed', 'a real run is alive on this box right now');
		} else {
			check(!$row_exists($timeless), 'with no other run alive, the email is reclaimed', 'email ' . $timeless->key . ' survived');
		}
	} else {
		harness_skip('a table with no birth column goes only while no other run is alive', 'the email_lists plugin is not active here');
	}

	// ------------------------------------------------------------------
	section('A run alive in another copy of the tree');

	check(in_array($own, harness_live_runs(), true), 'this run holds its lock in the database');
	check((int)$db->query("SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'
		AND classid::bigint = (hashtext('harness_run')::bigint & 4294967295)")->fetchColumn() === 0,
		'on a connection of its own, so a suite that ends the site\'s keeps it');
	// Another connection holding a token with no lock file here is what such a run looks like.
	$away = $other_token();
	$elsewhere = $hold_in_database($away);
	check(harness_run_token_state($away) === 'live' && harness_other_run_live(), 'its token reads as a live run');
	$u = $make_stranded_user($away, $past_floor);
	$named = $has_emails ? $make_stranded_email($name_of_run('ReclaimAway', $away)) : null;
	$timeless = $has_emails ? $make_stranded_email('HarnessTest ReclaimTimeless') : null;
	harness_cleanup_stale_fixtures();
	check($user_exists($u->key), 'its user is left alone, past the floor as it is');
	if ($has_emails) {
		check($row_exists($named) && $row_exists($timeless), 'so are its email and one that names no run');
	}
	// A tree copied while that run was on brings its lock file along, which nobody holds here.
	$lock_files[] = $live_dir . '/' . $away;
	touch($live_dir . '/' . $away);
	check(harness_run_token_state($away) === 'live', 'a copied lock file nobody holds does not make it dead');
	harness_cleanup_stale_fixtures();
	check($user_exists($u->key), 'nor does it cost the run its user');
	unlink($live_dir . '/' . $away);
	$let_go($elsewhere, $away);
	check(harness_run_token_state($away) === 'unknown', 'once it has ended it is unknown here');
	harness_cleanup_stale_fixtures();
	check(!$user_exists($u->key), 'and its old user is reclaimed');

	// ------------------------------------------------------------------
	section('A row this run forgot is named when it finishes');

	if ($has_events) {
		$e = $make_stranded_event(harness_fixture_name('ReclaimForgotten'));
		$h = &$GLOBALS['__harness'];
		$before = $h['teardown_problems'] ?? array();
		ob_start();
		harness_name_own_leaks();
		ob_end_clean();
		$said = array_slice($h['teardown_problems'] ?? array(), count($before));
		$h['teardown_problems'] = $before;
		check($said === array("evt_events still holds '" . harness_fixture_name('ReclaimForgotten') . "'"),
			'as a teardown problem, with its table and name', implode('; ', $said));
		$e->permanent_delete();
	} else {
		harness_skip('a forgotten row is named', 'event_manager not active here');
	}

	// ------------------------------------------------------------------
	section('A table another suite took away while a row was deleted');

	// A model whose first deletes fail as the server answers $asks.
	$row_failing = function (string $asks, int $times) use ($db) {
		return new class($db, $asks, $times) {
			public int $tries = 0;
			public function __construct(private PDO $db, private string $asks, private int $times) {}
			public function permanent_delete() { if (++$this->tries <= $this->times) { $this->db->beginTransaction(); $this->db->query($this->asks); } }
		};
	};
	$left = function ($row) use ($db): string {
		try { harness_delete_through_model($row); return ''; }
		catch (\Throwable $e) { if ($db->inTransaction()) { $db->rollBack(); } return (string)$e->getCode(); }
	};
	$gone = $row_failing('SELECT 1 FROM no_such_table_here', 1);
	check($left($gone) === '' && $gone->tries === 2 && !$db->inTransaction(), 'the delete is made once more, and goes through');
	$still = $row_failing('SELECT 1 FROM no_such_table_here', 2);
	check($left($still) === '42P01' && $still->tries === 2, 'a second failure is said, not tried for ever');
	$other = $row_failing('SELECT 1/0', 1);
	check($left($other) === '22012' && $other->tries === 1, 'any other failure is said at once');

	// ------------------------------------------------------------------
	section('A no-side-effects tier never sweeps');

	$u = $make_stranded_user($other_token(), $past_floor);
	$h = &$GLOBALS['__harness'];
	$real_tier = $h['meta']['tier'];
	$h['meta']['tier'] = 'safe';
	harness_cleanup_stale_fixtures();
	$h['meta']['tier'] = $real_tier;
	check($user_exists($u->key),
		'under tier safe the sweep declines — that tier promises a pure read');
	harness_cleanup_stale_fixtures();
	check(!$user_exists($u->key), 'and reclaims the same row once the tier can write');
} finally {
	// Backstop only: if a check above failed, don't strand the props.
	foreach ($held as $fh) { if ($fh) { fclose($fh); } }
	foreach ($lock_files as $file) { @unlink($file); }
	foreach (array_merge($stranded_users, $stranded_rows) as $leftover) {
		if ($leftover && $leftover->key) {
			try { $leftover->permanent_delete(); } catch (\Throwable $e) { /* already gone */ }
		}
	}
}

harness_finish();
