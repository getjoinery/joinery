<?php
/** @joinery-test
 * name: scheduled_task_crash_containment
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Crash containment — one task must never take down the cron pass
 * (specs/scheduled_task_consolidation.md § Part 4).
 *
 * This is the test that must not be skipped. Both failures it covers are silent
 * by nature: the evidence of them is tasks that quietly did not run, and a row
 * in admin still showing its last successful run. Nobody notices until whatever
 * that task was responsible for has been unattended for a week.
 *
 * The three ways a task can die, and what must happen to each:
 *
 *   A. A task throws an Error, not an Exception — a TypeError, a call to a
 *      method an upgrade removed. Caught as Throwable; the tasks ordered after
 *      it still run.
 *   B. A task file has a parse error. The require sits inside the guard, so
 *      ParseError is contained to that task.
 *   C. A task calls exit(), or the process is killed mid-task. The shutdown
 *      handler writes 'error' to the in-progress row, so it can never keep a
 *      stale last-run-success.
 *   G. A task dies of a fatal error (out of memory). The site's fatal handler
 *      records it and must not exit before the runner's handler marks the row.
 *   J. An upgrade replaces the site's code while the pass runs. The task it hit
 *      has not failed and has not run; the tasks after it wait for the next pass.
 *   K. A task's run hangs. A later pass ends it when the task says after how many
 *      quiet minutes, and leaves it when the task says nothing.
 *
 * The test drives the real runner as a subprocess, because the containment
 * lives in process-level control flow that an in-process call cannot exercise.
 * Other tasks are paused for the duration and restored afterwards.
 *
 * Run: php tests/integration/scheduled_task_crash_containment_test.php
 *
 * @version 1.9 - K: a run that hangs is ended by a later pass
 * @version 1.8 - J: a pass stops when an upgrade replaces the site's code under it, and the task it hit is due again
 * @version 1.7 - I: a task whose dates cannot be read does not end the pass
 * @version 1.6 - H: a failure whose counts moved is recorded once; one naming another site is recorded
 * @version 1.5 - a failing task is recorded as an error once, not every run; G: a fatal (out of memory) still marks the row
 * @version 1.4 - real passes are held off while the fixtures exist: the box's cron pass ran them and broke E
 * @version 1.3 - F: a task whose requires_plugins names an inactive plugin is skipped, not run or retired
 * @version 1.2 - E: a daily task another pass ran after this pass began is not run again
 * @version 1.1 - D: a 'retry' result is recorded but not counted as a run
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));

$db = DbConnector::get_instance()->get_db_link();
$tasks_dir = PathHelper::getIncludePath('tasks');
$runner = PathHelper::getIncludePath('utils/process_scheduled_tasks.php');

$fixtures = array('CrashTestFatal', 'CrashTestCanary', 'CrashTestParseError', 'CrashTestExit', 'CrashTestRetry', 'CrashTestOtherPass', 'CrashTestNeedsPlugin', 'CrashTestOutOfMemory', 'CrashTestCounts');

// ---- fixture lifecycle ----------------------------------------------------
$write_task = function ($class, $body, array $extra_json = array()) use ($tasks_dir) {
	file_put_contents("$tasks_dir/$class.php", $body);
	file_put_contents("$tasks_dir/$class.json", json_encode(array(
		'name' => $class,
		'description' => 'crash containment fixture',
		'default_frequency' => 'every_run',
	) + $extra_json) . "\n");
	@chmod("$tasks_dir/$class.php", 0666);
	@chmod("$tasks_dir/$class.json", 0666);
};
$remove_fixtures = function () use ($tasks_dir, $fixtures, $db) {
	foreach ($fixtures as $class) {
		@unlink("$tasks_dir/$class.php");
		@unlink("$tasks_dir/$class.json");
	}
	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	$q = $db->prepare("DELETE FROM err_general_errors WHERE err_file LIKE ?");
	$q->execute(array($tasks_dir . '/CrashTest%'));
};
/** The error rows recorded at a fixture task's file. */
$errors_at = function ($class) use ($db, $tasks_dir) {
	$q = $db->prepare("SELECT err_message FROM err_general_errors WHERE err_file = ? ORDER BY err_general_error_id");
	$q->execute(array("$tasks_dir/$class.php"));
	return $q->fetchAll(PDO::FETCH_COLUMN);
};
$activate = function ($class) use ($db) {
	$task = new ScheduledTask(null);
	$task->set('sct_name', $class);
	$task->set('sct_task_class', $class);
	$task->set('sct_is_active', true);
	$task->set('sct_frequency', 'every_run');
	$task->set('sct_last_run_status', 'success');
	$task->set('sct_last_run_message', 'STALE - should be overwritten');
	$task->set('sct_last_run_time', 'now()');
	$task->save();
	return (int)$task->key;
};
$status_of = function ($class) use ($db) {
	$q = $db->prepare("SELECT sct_last_run_status, sct_last_run_message
		FROM sct_scheduled_tasks WHERE sct_task_class = ?");
	$q->execute(array($class));
	return $q->fetch(PDO::FETCH_ASSOC) ?: array();
};

$remove_fixtures();
$entry = PathHelper::getIncludePath('serve.php');
$entry_time = (int)filemtime($entry);

// The box's own cron runs the same runner against this database every minute,
// and would run the fixtures too. Real passes are held off while they exist;
// the test's own passes are marked as the holder's.
check(harness_hold_task_passes(), 'real passes are held off while the fixtures exist');

// Pause every other active task so the subprocess runs only the fixtures.
// Record exactly which ids were paused, so the restore puts back those and only
// those — a blanket "reactivate everything inactive" would switch on tasks the
// operator had deliberately turned off.
$paused_ids = array_map('intval', $db->query(
	"SELECT sct_scheduled_task_id FROM sct_scheduled_tasks
	  WHERE sct_is_active = true AND sct_delete_time IS NULL")->fetchAll(PDO::FETCH_COLUMN));
if ($paused_ids) {
	$db->exec("UPDATE sct_scheduled_tasks SET sct_is_active = false
		WHERE sct_scheduled_task_id IN (" . implode(',', $paused_ids) . ")");
}

try {
	// -----------------------------------------------------------------------
	section('A. An Error (not an Exception) is contained, and the next task runs');

	// A TypeError is the realistic shape: an upgrade changes a signature a task
	// depends on. Before the fix this was an uncaught fatal — the process died
	// mid-loop, every later task silently never ran, and this row kept saying
	// "success" from its previous run.
	$write_task('CrashTestFatal', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestFatal implements ScheduledTaskInterface {
	public function run(array $config) {
		$notAnObject = null;
		return $notAnObject->methodThatCannotExist();
	}
}
PHP
	);
	$write_task('CrashTestCanary', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestCanary implements ScheduledTaskInterface {
	public function run(array $config) {
		return array('status' => 'success', 'message' => 'canary ran');
	}
}
PHP
	);

	// Creation order sets sct_scheduled_task_id, which is the runner's order —
	// the canary must be AFTER the crasher for this to prove anything.
	$activate('CrashTestFatal');
	$activate('CrashTestCanary');

	$output = array();
	$exit_code = 0;
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$log = implode("\n", $output);

	$fatal = $status_of('CrashTestFatal');
	$canary = $status_of('CrashTestCanary');

	check($fatal['sct_last_run_status'] === 'error',
		'the crashing task is recorded as error', json_encode($fatal));
	check(strpos((string)$fatal['sct_last_run_message'], 'STALE') === false,
		'its stale last-run-success was overwritten', (string)$fatal['sct_last_run_message']);
	check($canary['sct_last_run_status'] === 'success' && $canary['sct_last_run_message'] === 'canary ran',
		'THE NEXT TASK STILL RAN', json_encode($canary));
	check(strpos($log, 'Completed:') !== false,
		'the pass printed its summary line rather than dying mid-loop', $log);
	$recorded = $errors_at('CrashTestFatal');
	check(count($recorded) === 1 && strpos($recorded[0], 'methodThatCannotExist') !== false,
		'the failure is recorded as an error, not only on the task row', json_encode($recorded));

	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	check(count($errors_at('CrashTestFatal')) === 1,
		'failing the same way on the next run is not recorded again', json_encode($errors_at('CrashTestFatal')));

	// -----------------------------------------------------------------------
	section('B. A parse error in a task file is contained the same way');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	@unlink("$tasks_dir/CrashTestFatal.php");
	@unlink("$tasks_dir/CrashTestFatal.json");

	// Deliberately unparseable. This is what a half-written or truncated file
	// looks like after a bad deploy.
	$write_task('CrashTestParseError', "<?php\nclass CrashTestParseError { public function run(array \$c) { \n");
	$activate('CrashTestParseError');
	$activate('CrashTestCanary');

	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$log = implode("\n", $output);

	$parse = $status_of('CrashTestParseError');
	$canary = $status_of('CrashTestCanary');

	check($parse['sct_last_run_status'] === 'error',
		'the unparseable task is recorded as error', json_encode($parse));
	check($canary['sct_last_run_status'] === 'success',
		'the next task still ran', json_encode($canary));
	check(strpos($log, 'Completed:') !== false, 'the pass completed', $log);

	// -----------------------------------------------------------------------
	section('C. A task that ends the process leaves an honest row, not a stale one');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	@unlink("$tasks_dir/CrashTestParseError.php");
	@unlink("$tasks_dir/CrashTestParseError.json");

	// exit() is uncatchable. Only the shutdown handler can record it, and
	// without that the row would still read "success" from last time — the
	// worst outcome, because admin would show the task as healthy.
	$write_task('CrashTestExit', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestExit implements ScheduledTaskInterface {
	public function run(array $config) {
		exit(0);
	}
}
PHP
	);
	$activate('CrashTestExit');

	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);

	$exited = $status_of('CrashTestExit');
	check($exited['sct_last_run_status'] === 'error',
		'the row is marked error by the shutdown handler', json_encode($exited));
	check(strpos((string)$exited['sct_last_run_message'], 'STALE') === false,
		'it does NOT still read as the previous successful run',
		(string)$exited['sct_last_run_message']);
	$recorded = $errors_at('CrashTestExit');
	check(count($recorded) === 1 && strpos($recorded[0], 'CrashTestExit failed: Task ended the process') !== false,
		'and it is recorded as an error at the task\'s own file', json_encode($recorded));

	// -----------------------------------------------------------------------
	section('G. A task that dies of a fatal error leaves an honest row too');

	// Running out of memory cannot be caught. The site's own fatal handler
	// records the error; it must not end the process before the runner's
	// shutdown handler marks the row.
	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	$write_task('CrashTestOutOfMemory', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestOutOfMemory implements ScheduledTaskInterface {
	public function run(array $config) {
		// The class map goes, as when a plugin is switched meanwhile, so
		// recording the failure has to build it again.
		ClassAutoloader::flush();
		ini_set('memory_limit', (memory_get_usage() + 4 * 1024 * 1024) . '');
		$hog = array();
		while (true) { $hog[] = str_repeat('x', 1024 * 1024); }
	}
}
PHP
	);
	$activate('CrashTestOutOfMemory');
	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$oom = $status_of('CrashTestOutOfMemory');
	check($oom['sct_last_run_status'] === 'error' && strpos((string)$oom['sct_last_run_message'], 'memory') !== false,
		'the row is marked error with the fatal\'s message', json_encode($oom));
	$recorded = $errors_at('CrashTestOutOfMemory');
	check(count($recorded) === 1 && strpos($recorded[0], 'memory') !== false,
		'and the fatal is recorded as an error once', json_encode($recorded));
	check($exit_code !== 0, 'the pass still exits non-zero', (string)$exit_code);

	// Where php.ini lets no script past its own limit (max_memory_limit, PHP
	// 8.5), there is no more room to give. Asking for it would raise a warning,
	// recorded ahead of the fatal. The task leaves 32 MB and asks for 48.
	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	$write_task('CrashTestOutOfMemory', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestOutOfMemory implements ScheduledTaskInterface {
	public function run(array $config) {
		$hog = str_repeat('x', ini_parse_quantity(ini_get('memory_limit')) - memory_get_usage(true) - 32 * 1024 * 1024);
		return array('status' => 'success', 'message' => strlen($hog . str_repeat('y', 48 * 1024 * 1024)));
	}
}
PHP
	);
	$activate('CrashTestOutOfMemory');
	$warned = "SELECT count(*) FROM err_general_errors WHERE err_message LIKE 'Failed to set memory_limit%'";
	$warned_before = (int)$db->query($warned)->fetchColumn();
	$output = array();
	exec('php -d memory_limit=128M -d max_memory_limit=128M ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$oom = $status_of('CrashTestOutOfMemory');
	check($oom['sct_last_run_status'] === 'error' && strpos((string)$oom['sct_last_run_message'], 'memory') !== false
		&& count($errors_at('CrashTestOutOfMemory')) === 2,
		'with a ceiling on the limit, the row and the error are recorded all the same', json_encode(array($oom, $errors_at('CrashTestOutOfMemory'))));
	check((int)$db->query($warned)->fetchColumn() === $warned_before && strpos(implode("\n", $output), 'Failed to set memory_limit') === false,
		'and no warning about the limit is raised or recorded', implode("\n", $output));

	// -----------------------------------------------------------------------
	section('H. The same failure with other counts is the same failure');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	@unlink("$tasks_dir/CrashTestOutOfMemory.php");
	@unlink("$tasks_dir/CrashTestOutOfMemory.json");
	$write_task('CrashTestCounts', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestCounts implements ScheduledTaskInterface {
	public function run(array $config) {
		return array('status' => 'error', 'message' => (string)getenv('CRASH_TEST_MESSAGE'));
	}
}
PHP
	);
	$activate('CrashTestCounts');
	$fail_with = function ($message) use ($runner) {
		exec('CRASH_TEST_MESSAGE=' . escapeshellarg($message) . ' php ' . escapeshellarg($runner) . ' 2>&1');
	};
	$fail_with('9 step(s). 1 problem(s): w12.example.com timed out after 998 ms');
	$fail_with('10 step(s). 1 problem(s): w12.example.com timed out after 1001.5 ms');
	check(count($errors_at('CrashTestCounts')) === 1, 'counts that moved do not record it again', json_encode($errors_at('CrashTestCounts')));
	check(strpos((string)$status_of('CrashTestCounts')['sct_last_run_message'], '10 step(s)') === 0, 'the task row still carries the newest message');
	$fail_with('10 step(s). 1 problem(s): w13.example.com timed out after 1001 ms');
	check(count($errors_at('CrashTestCounts')) === 2, 'another site failing is recorded', json_encode($errors_at('CrashTestCounts')));
	$fail_with('10 step(s). 1 problem(s): w13.example.com refused');
	check(count($errors_at('CrashTestCounts')) === 3, 'and so is another reason', json_encode($errors_at('CrashTestCounts')));

	// -----------------------------------------------------------------------
	section('D. A task that cannot run yet says retry, and is due again next tick');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	$write_task('CrashTestRetry', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestRetry implements ScheduledTaskInterface {
	public function run(array $config) {
		return array('status' => 'retry', 'message' => 'not ready yet');
	}
}
PHP
	);
	$retry_id = $activate('CrashTestRetry');
	$db->prepare("UPDATE sct_scheduled_tasks SET sct_frequency = 'daily', sct_schedule_time = '00:00:00',
		sct_last_run_time = '2026-01-01 00:00:00' WHERE sct_scheduled_task_id = ?")->execute(array($retry_id));

	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);

	$retried = $status_of('CrashTestRetry');
	$q = $db->prepare("SELECT sct_last_run_time FROM sct_scheduled_tasks WHERE sct_scheduled_task_id = ?");
	$q->execute(array($retry_id));
	$last_run = (string)$q->fetchColumn();
	check($retried['sct_last_run_status'] === 'retry' && $retried['sct_last_run_message'] === 'not ready yet',
		'the row says retry, with the task\'s message', json_encode($retried));
	check(strpos($last_run, '2026-01-01') === 0, 'its last run time is not moved: it did not run', $last_run);
	check((new ScheduledTask($retry_id, TRUE))->is_due(), 'so a daily task is still due, and the next tick runs it');

	// -----------------------------------------------------------------------
	section('E. A daily task another pass ran after this pass began is not run again');

	// The first fixture records the daily one as run, as a second, overlapping
	// pass would while this one is held up; the daily one is due when the pass
	// loads its rows and must not run once its turn comes.
	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	@unlink("$tasks_dir/CrashTestRetry.php");
	@unlink("$tasks_dir/CrashTestRetry.json");
	$write_task('CrashTestOtherPass', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestOtherPass implements ScheduledTaskInterface {
	public function run(array $config) {
		DbConnector::get_instance()->get_db_link()->exec("UPDATE sct_scheduled_tasks
			SET sct_last_run_time = now(), sct_last_run_message = 'run by the other pass'
			WHERE sct_task_class = 'CrashTestCanary'");
		return array('status' => 'success', 'message' => 'other pass done');
	}
}
PHP
	);
	$activate('CrashTestOtherPass');
	$daily_id = $activate('CrashTestCanary');
	$db->prepare("UPDATE sct_scheduled_tasks SET sct_frequency = 'daily', sct_schedule_time = '00:00:00',
		sct_last_run_time = '2026-01-01 00:00:00' WHERE sct_scheduled_task_id = ?")->execute(array($daily_id));

	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$log = implode("\n", $output);

	$daily = $status_of('CrashTestCanary');
	check($daily['sct_last_run_message'] === 'run by the other pass',
		'the daily task did not run a second time', json_encode($daily));
	check(strpos($log, 'skipped: another pass ran it since this one began') !== false,
		'the log says why it was skipped', $log);

	// -----------------------------------------------------------------------
	section('F. A task that needs an inactive plugin is skipped with the reason, not retired');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	@unlink("$tasks_dir/CrashTestOtherPass.php");
	@unlink("$tasks_dir/CrashTestOtherPass.json");
	@unlink("$tasks_dir/CrashTestCanary.php");
	@unlink("$tasks_dir/CrashTestCanary.json");
	$write_task('CrashTestNeedsPlugin', <<<'PHP'
<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
class CrashTestNeedsPlugin implements ScheduledTaskInterface {
	public function run(array $config) {
		return array('status' => 'success', 'message' => 'ran without its plugin');
	}
}
PHP
	, array('requires_plugins' => array('hts_no_such_plugin')));
	$needs_id = $activate('CrashTestNeedsPlugin');

	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$needs = $status_of('CrashTestNeedsPlugin');
	check($needs['sct_last_run_status'] === 'skipped' && $needs['sct_last_run_message'] === 'skipped: needs hts_no_such_plugin',
		'the row says skipped and names the plugin', json_encode($needs));
	check((bool)(new ScheduledTask($needs_id, TRUE))->get('sct_is_active'), 'and stays active, so it runs once the plugin is back');
	require_once(PathHelper::getIncludePath('adm/logic/admin_scheduled_tasks_logic.php'));
	$run_now = _handle_run_now($needs_id);
	check(strpos((string)($run_now['error'] ?? ''), 'hts_no_such_plugin') !== false, 'Run Now refuses it too, naming the plugin', json_encode($run_now));

	// -----------------------------------------------------------------------
	section('I. A task whose dates cannot be read stops no other');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	foreach (array('CrashTestFatal' => 'ran', 'CrashTestCanary' => 'canary ran') as $class => $says) {
		$write_task($class, "<?php\nrequire_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));\n"
			. "class $class implements ScheduledTaskInterface { public function run(array \$config) { return array('status' => 'success', 'message' => '$says'); } }\n");
	}
	$unread_id = $activate('CrashTestFatal');
	$activate('CrashTestCanary');
	$db->prepare("UPDATE sct_scheduled_tasks SET sct_frequency = 'daily', sct_last_run_time = 'infinity' WHERE sct_scheduled_task_id = ?")
		->execute(array($unread_id));
	$errors_before = count($errors_at('CrashTestFatal'));
	$output = array();
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	exec('php ' . escapeshellarg($runner) . ' 2>&1', $output, $exit_code);
	$unread = $status_of('CrashTestFatal');
	$canary = $status_of('CrashTestCanary');
	check($canary['sct_last_run_message'] === 'canary ran', 'THE NEXT TASK STILL RAN', json_encode($canary) . ' ' . implode(' / ', array_slice($output, 0, 6)));
	check($unread['sct_last_run_status'] === 'error' && strpos((string)$unread['sct_last_run_message'], 'Whether it is due could not be read') === 0,
		'and its own row says why it does not run', json_encode($unread));
	check(count($errors_at('CrashTestFatal')) === $errors_before + 1, 'recorded as an error once, not every minute', json_encode($errors_at('CrashTestFatal')));

	// -----------------------------------------------------------------------
	section('J. An upgrade that replaces the code under a pass fails no task');

	// An upgrade's swap puts another serve.php in place before the first file
	// leaves. The fixture gives the entry script another time, which is all the
	// runner looks at, then dies as a task does whose file is gone.
	$die_mid_swap = function ($end) use ($write_task, $activate, $db, $runner, $entry, $entry_time) {
		$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
		$write_task('CrashTestFatal', "<?php\nrequire_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));\n"
			. "class CrashTestFatal implements ScheduledTaskInterface { public function run(array \$config) {\n"
			. "touch(PathHelper::getIncludePath('serve.php'), " . ($entry_time - 60) . ");\n$end\n} }\n");
		$hit_id = $activate('CrashTestFatal');
		$activate('CrashTestCanary');
		$db->prepare("UPDATE sct_scheduled_tasks SET sct_frequency = 'daily', sct_schedule_time = '00:00:00',
			sct_last_run_time = '2026-01-01 00:00:00' WHERE sct_scheduled_task_id = ?")->execute(array($hit_id));
		$output = array();
		exec('php ' . escapeshellarg($runner) . ' 2>&1', $output);
		touch($entry, $entry_time);
		return array($hit_id, implode("\n", $output));
	};
	foreach (array(
		'throws' => 'return new HtsClassThatIsGone();',
		'returns an error' => "return array('status' => 'error', 'message' => 'HtsClassThatIsGone not found');",
		'ends the process' => 'exit(0);',
	) as $how => $end) {
		$errors_before = count($errors_at('CrashTestFatal'));
		list($hit_id, $log) = $die_mid_swap($end);
		$hit = $status_of('CrashTestFatal');
		check($hit['sct_last_run_status'] === 'retry' && strpos((string)$hit['sct_last_run_message'], 'An upgrade replaced') === 0,
			"a task that $how then: its row says why and that it runs again", json_encode($hit) . ' ' . $log);
		check((new ScheduledTask($hit_id, TRUE))->is_due(), 'a daily one is still due');
		check(count($errors_at('CrashTestFatal')) === $errors_before, 'no error is recorded', json_encode($errors_at('CrashTestFatal')));
		check((string)$status_of('CrashTestCanary')['sct_last_run_message'] !== 'canary ran', 'the task after it waits for the next pass');
	}
	// The upgrade is over: the task's file is whole again.
	$write_task('CrashTestFatal', "<?php\nrequire_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));\n"
		. "class CrashTestFatal implements ScheduledTaskInterface { public function run(array \$config) { return array('status' => 'success', 'message' => 'ran after the upgrade'); } }\n");
	exec('php ' . escapeshellarg($runner) . ' 2>&1');
	check($status_of('CrashTestFatal')['sct_last_run_message'] === 'ran after the upgrade'
		&& $status_of('CrashTestCanary')['sct_last_run_message'] === 'canary ran', 'the next pass runs both',
		json_encode(array($status_of('CrashTestFatal'), $status_of('CrashTestCanary'))));

	// -----------------------------------------------------------------------
	section('K. A run that hangs is ended by a later pass');

	$db->exec("DELETE FROM sct_scheduled_tasks WHERE sct_task_class LIKE 'CrashTest%'");
	$body = function ($run) { return "<?php\nrequire_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));\n"
		. "class CrashTestFatal implements ScheduledTaskInterface { public function run(array \$config) { $run return array('status' => 'success', 'message' => 'ran to its end'); } }\n"; };
	$hanging = $body('echo "hanging\n"; for ($end = microtime(true) + 20; microtime(true) < $end;) { }');
	$write_task('CrashTestFatal', $hanging);
	$activate('CrashTestFatal');
	$activate('CrashTestCanary');
	$hung = proc_open(array(PHP_BINARY, $runner), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	harness_defer(function () use ($hung) { if (is_resource($hung)) { @proc_terminate($hung, 9); @proc_close($hung); } });
	while (($line = fgets($pipes[1])) !== false && strpos($line, 'hanging') === false) { }
	check($line !== false, 'a pass stands in a task that works without an end');
	usleep(1300000);
	$pass = function () use ($runner): string { $output = array(); exec('php ' . escapeshellarg($runner) . ' 2>&1', $output); return implode("\n", $output); };

	$log = $pass();
	check(proc_get_status($hung)['running'] && strpos($log, 'skipped: already running') !== false && strpos($log, 'canary ran') !== false,
		'the task says nothing of hanging: the next pass skips it and goes on', $log);

	$write_task('CrashTestFatal', $hanging, array('hangs_after_quiet_minutes' => 0.02));
	$errors_before = count($errors_at('CrashTestFatal'));
	$log = $pass();
	$row = $status_of('CrashTestFatal');
	check(!proc_get_status($hung)['running'] && $row['sct_last_run_status'] === 'error' && strpos((string)$row['sct_last_run_message'], 'Its last run hung') === 0,
		'it says after how long: the next pass ends the run, and the row says so', json_encode($row) . ' ' . $log);
	check(count($errors_at('CrashTestFatal')) === $errors_before + 1, 'recorded as an error');

	$write_task('CrashTestFatal', $body(''), array('hangs_after_quiet_minutes' => 0.02));
	$pass();
	check($status_of('CrashTestFatal')['sct_last_run_message'] === 'ran to its end', 'and the pass after that runs it', json_encode($status_of('CrashTestFatal')));

} finally {
	touch($entry, $entry_time);
	$remove_fixtures();
	// Restore exactly the tasks this test paused, by id.
	if ($paused_ids) {
		$db->exec("UPDATE sct_scheduled_tasks SET sct_is_active = true
			WHERE sct_scheduled_task_id IN (" . implode(',', $paused_ids) . ")");
	}
}

harness_finish();
