<?php
/**
 * Scheduled Tasks Cron Runner
 *
 * A single cron entry hits this file. It is the sole timing source
 * for all scheduled tasks. The file itself decides what's due and runs it.
 *
 * Crontab (one line per site):
 * STAR/15 * * * * php /var/www/html/{sitename}/public_html/utils/process_scheduled_tasks.php >> /var/www/html/{sitename}/logs/cron_scheduled_tasks.log 2>&1
 *
 * FAILURE CONTAINMENT: one task must never take down the pass. Every task is
 * guarded against Throwable (not just Exception — a TypeError or a parse error
 * in a task file is an Error), the file load happens inside that guard, and a
 * shutdown handler catches the fatals PHP cannot. A task can fail; it cannot
 * stop the tasks ordered after it, and it cannot leave its row showing a stale
 * last-run-success.
 *
 * @version 2.15 - a run that hangs is ended by a later pass, after the quiet minutes its task's JSON names, and told as a failure
 * @version 2.14 - a pass stops when an upgrade replaces the site's code under it; a task that fails then is due again, not failed
 * @version 2.13 - a task whose dates cannot be read (a time zone PHP does not know) is an error on its own row; it ended the pass
 * @version 2.12 - a failure whose words are the same and only its counts moved is the same failure, recorded once
 * @version 2.11 - the held line also names dev's follow_main.sh, which takes the same hold across a pull
 * @version 2.10 - a task that starts failing, or fails differently, is recorded as an error (and reported where automatic reports are on)
 * @version 2.9 - a pass holds the pass lock for its length and does nothing while a test holds the hold
 *   lock: the box's own cron pass ran one test's fixture tasks and advanced another's fixture site copy
 * @version 2.8 - a retired task whose code file is back is restored and said so
 * @version 2.7 - a task whose requires_plugins names an inactive plugin is skipped with the reason, not run
 * @version 2.6 - each pass sweeps the RAM store: expired entries nobody read and the generations of
 *   processes that have ended (includes/RamStore.php); a store not made yet is left alone
 * @version 2.5 - a task's row is read again once its lock is held, and a task another pass ran
 *   since this pass began is skipped: a pass held up by a slow task ran the daily tasks twice
 * @version 2.4 - the shutdown recorder rolls back a transaction the dying task left open before it
 *   writes the row, so the error status is not lost with that transaction
 * @version 2.3 - a 'retry' result records its status and message but not a run, so the task is
 *   due again on the next tick (it could not run yet: a prerequisite is starting)
 * @version 2.2 - every line is stamped when it is written and the Result line
 *   carries the task's elapsed seconds, so the log shows how long each task took
 * @version 2.1
 * @changelog 2.1 - the runner measures its own tick spacing into
 *   scheduled_tasks_cron_observed_interval, so pages can predict the next pass.
 */

// Reject non-CLI access
if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo 'CLI access only.';
	exit(1);
}

// Bootstrap the application
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
require_once(PathHelper::getIncludePath('includes/ScheduledTaskRegistry.php'));

/**
 * Whether the site's code was replaced since this pass began. An upgrade puts
 * another serve.php in place before the first file leaves
 * (DeploymentHelper::swapLiveTree()), so the entry script tells it in time:
 * from there on a file this pass loads is missing, or another release's.
 */
function scheduled_tasks_code_replaced(): bool {
	static $began_with = null;
	$entry = PathHelper::getIncludePath('serve.php');
	clearstatcache(true, $entry);
	$stat = @stat($entry);
	$stamp = $stat ? $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'] : 'gone';
	$began_with ??= $stamp;
	return $stamp !== $began_with;
}

/** What a task's row says when the code was replaced under it. */
function scheduled_task_replaced_words(string $message): string {
	return mb_substr('An upgrade replaced the site\'s code while this ran, so it runs again on the next pass: ' . $message, 0, 500);
}

scheduled_tasks_code_replaced();   // remembers the code this pass begins with

$timestamp = date('Y-m-d H:i:s');   // the pass's start, for the heartbeat
echo "[$timestamp] Scheduled tasks cron runner started\n";

/** The clock now — each line is stamped when it is written, so a slow task shows its length. */
function cron_stamp(): string {
	return date('Y-m-d H:i:s');
}

// The id of the task currently executing, read by the shutdown handler below.
// Null whenever the runner is between tasks.
$current_task_id = null;
// The running task's name, file and status before this run, for the same handler.
$current_task = null;

/**
 * A failure message without its free-standing numbers. A number that is part
 * of a name ('w12.example.com', '#123') stays, so another site or order failing
 * is another failure. Cut short, because the stored message is cut at 500
 * characters and a longer number moves what falls past the cut.
 */
function scheduled_task_failure_words(string $message): string {
	return mb_substr((string)preg_replace('/(?<![\w#.\-])\d+(?:\.\d+)?(?![\w\-]|\.\w)/u', 'N', $message), 0, 400);
}

/**
 * Record a task that has started failing, or fails differently, as an error
 * (err_general_errors, and an automatic problem report where they are on),
 * so a failing task is seen without opening the Scheduled Tasks page. A task
 * failing the same way it did last run is already on record: recording every
 * run would write a row a minute for a broken task. The same way means the
 * same words: a count or a duration that moved is not a new failure.
 *
 * A thrown error is recorded as itself. A task that returned 'error', or
 * ended the process, is recorded at its own file, so each task's failure is
 * its own report.
 */
function scheduled_task_record_failure(array $task, string $message, ?Throwable $thrown = null): void {
	if ($task['previous_status'] === 'error'
			&& scheduled_task_failure_words((string)$task['previous_message']) === scheduled_task_failure_words(mb_substr($message, 0, 500))) {
		return;
	}
	try {
		ErrorReference::log($thrown ?? new ErrorException(
			'Scheduled task ' . $task['name'] . ' failed: ' . $message, 0, E_ERROR, $task['file'], 0));
	} catch (Throwable $e) {
		// Recording must never stop the pass.
	}
}

/**
 * A task that is still running when it is due again may hang. End that run
 * when its JSON says after how many quiet minutes (HangingTaskRun), and say so
 * on the row. It was not a run, so the last run time stays and the task is due
 * on the next pass.
 */
function scheduled_task_end_hanging_run(ScheduledTask $task): bool {
	try {
		$metadata = ScheduledTaskRegistry::metadataFor((string)$task->get('sct_task_class'));
		$seconds = (int)round(60 * (float)($metadata['hangs_after_quiet_minutes'] ?? 0));
		$quiet = $seconds > 0 ? HangingTaskRun::end((string)$task->get('sct_name'), $seconds) : null;
		if ($quiet === null) {
			return false;
		}
		$message = 'Its last run hung: it did nothing for ' . intdiv($quiet, 60) . ' minutes and was ended. It runs again on the next pass.';
		echo "[" . cron_stamp() . "]   $message\n";
		$before = array('name' => (string)$task->get('sct_name'), 'file' => (string)$task->resolve_task_file(),
			'previous_status' => (string)$task->get('sct_last_run_status'),
			'previous_message' => (string)$task->get('sct_last_run_message'));
		$task->set('sct_last_run_status', 'error');
		$task->set('sct_last_run_message', $message);
		$task->save();
		scheduled_task_record_failure($before, $message);
		return true;
	} catch (Throwable $e) {
		echo "[" . cron_stamp() . "]   WARNING: whether its run hangs could not be told: " . $e->getMessage() . "\n";
		return false;
	}
}

/**
 * Last-resort status recorder.
 *
 * Registered so that a failure PHP cannot catch — an out-of-memory kill, a
 * fatal in a task's file scope, a task calling exit() — still lands on the
 * responsible row. Without it, the one class of failure that can still end the
 * run is also the one that leaves no trace: the row would keep its previous
 * successful status and admin would show the task as healthy.
 */
register_shutdown_function(function () use (&$current_task_id, &$current_task) {
	if ($current_task_id === null) {
		return;
	}
	$error = error_get_last();
	$replaced = scheduled_tasks_code_replaced();
	if (!$error || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
		// A task that called exit() leaves no error; it still died mid-run.
		$message = 'Task ended the process without returning a result';
		if ($current_task !== null && !$replaced) {
			scheduled_task_record_failure($current_task, $message);
		}
	} else {
		// The fatal itself was recorded by ErrorManager's own handler.
		$message = $error['message'] . ' in ' . $error['file'] . ':' . $error['line'];
	}
	try {
		DbConnector::end_abandoned_transaction('a scheduled task that ended the process');
		$dying = new ScheduledTask($current_task_id, true);
		if ($dying->key) {
			if (!$replaced) {
				$dying->set('sct_last_run_time', 'now()');
			}
			$dying->set('sct_last_run_status', $replaced ? 'retry' : 'error');
			$dying->set('sct_last_run_message', $replaced ? scheduled_task_replaced_words($message) : mb_substr($message, 0, 500));
			$dying->save();
		}
	} catch (Throwable $e) {
		// Nothing further can be done from a shutdown handler.
	}
	echo "[" . date('Y-m-d H:i:s') . "]   FATAL: $message\n";
});

// Update the heartbeat setting, and measure the tick spacing while the previous
// heartbeat is still in hand. The observed interval is what lets a page say
// "the next pass lands in about 90 seconds" without the crontab being
// configured in two places; bounded so a one-off gap (a reboot, a paused VM)
// never becomes the prediction.
$dbconnector = DbConnector::get_instance();
$dblink = $dbconnector->get_db_link();
HangingTaskRun::sign();

try {
	require_once(PathHelper::getIncludePath('data/settings_class.php'));
	$previous_run = (string)Globalvars::get_instance()->get_setting('scheduled_tasks_last_cron_run');
	if ($previous_run !== '') {
		$gap = strtotime($timestamp) - strtotime($previous_run);
		if ($gap >= 30 && $gap <= 3600) {
			Setting::put('scheduled_tasks_cron_observed_interval', (string)$gap);
		}
	}
	Setting::put('scheduled_tasks_last_cron_run', $timestamp);
} catch (Throwable $e) {
	echo "[$timestamp] Warning: Could not update heartbeat setting: " . $e->getMessage() . "\n";
}

// A test whose fixtures a scheduled task would act on holds the box's own
// passes off while it runs (tests/lib/harness.php, harness_hold_task_passes()),
// and dev's follow_main.sh holds them across a pull until its schema change ran.
// Two locks make that exact. Every pass holds the pass lock, shared, for its
// whole length, so a test can wait out a pass already under way; a test holds
// the hold lock, shared, so several tests can hold at once. The pass lock is
// taken BEFORE the hold is read: a pass either started first, and the test
// waits for it, or sees the hold and does nothing. Both locks end with their
// connection, so a hold never outlives the test that took it. The holder's own
// passes say so in their environment and are not held. A pass that cannot ask
// runs as before. The heartbeat above is written either way: a held pass is
// still the cron working.
if (getenv('JOINERY_TASK_PASS_HOLDER') !== '1') {
	$pass_held = false;
	try {
		$hold_q = $dblink->query("SELECT pg_try_advisory_lock_shared(hashtext('scheduled_tasks'), hashtext('pass')) AS got,
			EXISTS (SELECT 1 FROM pg_locks l JOIN pg_database d ON d.oid = l.database AND d.datname = current_database()
				WHERE l.locktype = 'advisory' AND l.granted AND l.objsubid = 2
				  AND l.classid = hashtext('scheduled_tasks')::oid AND l.objid = hashtext('test_hold')::oid) AS held");
		$hold_row = $hold_q->fetch(PDO::FETCH_ASSOC);
		$pass_held = empty($hold_row['got']) || !empty($hold_row['held']);
	} catch (PDOException $e) {
		echo "[$timestamp] Warning: could not ask for the pass lock: " . $e->getMessage() . "\n";
	}
	if ($pass_held) {
		echo "[$timestamp] Held: a test, or a dev pull waiting on its schema change, holds scheduled tasks, so this pass does nothing\n";
		exit(0);
	}
}

// An upgrade is replacing the code right now: a task whose file has not arrived
// yet would be retired below, and one that has would load half a release.
if (scheduled_tasks_code_replaced() || DeploymentHelper::isHoldingScript(PathHelper::getIncludePath('serve.php'))) {
	echo "[$timestamp] Held: an upgrade is replacing the site's code, so this pass does nothing\n";
	exit(0);
}

// The RAM store's entries expire by time and its lifetime-bound ones end with
// their process; a pass removes what nobody read since. It never creates the
// store (a site with no window yet has none).
try {
	RamStore::sweep();
} catch (Throwable $e) {
	echo "[$timestamp] Warning: RAM store sweep failed: " . $e->getMessage() . "\n";
}

// Reconcile rows against the filesystem before anything tries to run them.
// A task whose code file was removed by an upgrade retires quietly here rather
// than erroring on every tick — see ScheduledTaskRegistry::reconcileMissing().
try {
	$reconciled = ScheduledTaskRegistry::reconcileMissing();
	foreach ($reconciled['retired'] as $retired_name) {
		echo "[$timestamp] Retired: $retired_name\n";
	}
	foreach ($reconciled['restored'] as $restored_name) {
		echo "[$timestamp] Restored: $restored_name\n";
	}
} catch (Throwable $e) {
	echo "[$timestamp] Warning: reconcile failed: " . $e->getMessage() . "\n";
}

// Load all active, non-deleted tasks
$tasks = new MultiScheduledTask(
	array('active' => true, 'deleted' => false),
	array('sct_scheduled_task_id' => 'ASC')
);
$tasks->load();

$tasks_run = 0;
$tasks_skipped = 0;
$tasks_errored = 0;

foreach ($tasks as $task) {
	$task_name = $task->get('sct_name');
	$task_class = $task->get('sct_task_class');

	// Check if task is due. Dates that cannot be read are that task's failure:
	// every task after it still runs. It has not run, so its last run stays.
	try {
		if (!$task->is_due()) {
			continue;
		}
	} catch (Throwable $e) {
		$failure = 'Whether it is due could not be read: ' . $e->getMessage();
		echo "[" . cron_stamp() . "] $task_name ($task_class): $failure\n";
		$unread_task = array(
			'name' => (string)$task_name,
			'file' => (string)$task->resolve_task_file(),
			'previous_status' => (string)$task->get('sct_last_run_status'),
			'previous_message' => (string)$task->get('sct_last_run_message'),
		);
		$task->set('sct_last_run_status', 'error');
		$task->set('sct_last_run_message', mb_substr($failure, 0, 500));
		$task->save();
		$tasks_errored++;
		scheduled_task_record_failure($unread_task, $failure);   // at the task's own file: where it threw names no task
		continue;
	}

	if (scheduled_tasks_code_replaced()) {
		echo "[" . cron_stamp() . "] Stopped: an upgrade replaced the site's code, so what is still due runs on the next pass\n";
		break;
	}

	echo "[" . cron_stamp() . "] Running task: $task_name ($task_class)\n";
	$task_started = microtime(true);

	// Acquire a per-task advisory lock so a long-running task can't be
	// re-entered by the next cron tick. hashtext() is deterministic, so
	// the same task name always maps to the same lock. The lock auto-
	// releases when the connection closes, so a crashed PHP process
	// self-recovers on the next tick.
	$lock_acquired = false;
	try {
		$lock_q = $dblink->prepare("SELECT pg_try_advisory_lock(hashtext(:n)) AS got");
		$lock_q->execute([':n' => $task_name]);
		$lock_row = $lock_q->fetch(PDO::FETCH_ASSOC);
		$lock_acquired = !empty($lock_row['got']);
	} catch (PDOException $e) {
		echo "[" . cron_stamp() . "]   WARNING: Could not acquire advisory lock: " . $e->getMessage() . "\n";
	}
	if (!$lock_acquired) {
		if (scheduled_task_end_hanging_run($task)) {
			$tasks_errored++;
			continue;
		}
		echo "[" . cron_stamp() . "]   skipped: already running\n";
		$tasks_skipped++;
		continue;
	}

	try {
		// The row was read when this pass began. A pass held up by a slow task
		// can reach this one after a later pass has already run it, so read the
		// row again now the lock is held: a task run since is not due twice.
		$task = new ScheduledTask($task->key, true);
		if (!$task->is_due()) {
			echo "[" . cron_stamp() . "]   skipped: another pass ran it since this one began\n";
			$tasks_skipped++;
			continue;
		}

		// Resolve the task class file
		$task_file = $task->resolve_task_file();
		if (!$task_file) {
			// The reconcile at the top of this pass has already stamped or
			// retired this row. Absent code is a normal upgrade event, not a
			// task that ran and failed, so it is counted as neither.
			continue;
		}

		// A task that needs another plugin waits, unretired, while it is off.
		$missing_plugins = ScheduledTaskRegistry::missingRequiredPlugins(ScheduledTaskRegistry::metadataFor($task_class));
		if ($missing_plugins) {
			$skip_message = 'skipped: needs ' . implode(', ', $missing_plugins);
			if ($task->get('sct_last_run_status') !== 'skipped' || $task->get('sct_last_run_message') !== $skip_message) {
				$task->set('sct_last_run_status', 'skipped');
				$task->set('sct_last_run_message', $skip_message);
				$task->save();
			}
			echo "[" . cron_stamp() . "]   $skip_message\n";
			$tasks_skipped++;
			continue;
		}

		// Load and instantiate the task. The require sits inside the guard so
		// that a parse error in a task file is contained to that task.
		$current_task_id = $task->key;
		$current_task = array(
			'name' => (string)$task_name,
			'file' => (string)$task_file,
			'previous_status' => (string)$task->get('sct_last_run_status'),
			'previous_message' => (string)$task->get('sct_last_run_message'),
		);
		try {
			require_once($task_file);

			if (!class_exists($task_class)) {
				throw new Exception("Class $task_class not found in $task_file");
			}

			$task_instance = new $task_class();

			if (!($task_instance instanceof ScheduledTaskInterface)) {
				throw new Exception("Class $task_class does not implement ScheduledTaskInterface");
			}

			// Run the task with its config
			$config = $task->get_task_config();
			$result = $task_instance->run($config);

			// Parse result (supports string or array with status+message,
			// plus an optional 'deactivate' flag for self-deactivating tasks)
			$deactivate = false;
			if (is_array($result)) {
				$status = $result['status'] ?? 'error';
				$message = $result['message'] ?? null;
				$deactivate = !empty($result['deactivate']);
			} else {
				$status = $result;
				$message = null;
			}

			if (!in_array($status, array('success', 'skipped', 'retry'), true) && scheduled_tasks_code_replaced()) {
				$message = scheduled_task_replaced_words((string)($message ?? 'status ' . $status));
				$status = 'retry';
			}

			// Update task record. The message column is 500 chars — a long task
			// message must truncate, never abort the record update (an aborted
			// update reads as a task failure and eats the real message). A
			// 'retry' is not a run: the last run time stays, so the task is due
			// again on the next tick.
			if ($status !== 'retry') {
				$task->set('sct_last_run_time', 'now()');
			}
			$task->set('sct_last_run_status', mb_substr((string)$status, 0, 50));
			$task->set('sct_last_run_message', $message !== null ? mb_substr((string)$message, 0, 500) : null);
			if ($deactivate) {
				$task->set('sct_is_active', false);
			}
			$task->save();

			echo "[" . cron_stamp() . "]   Result: $status (" . number_format(microtime(true) - $task_started, 1) . "s)"
				. ($message ? " — $message" : "") . "\n";

			if ($status === 'success') {
				$tasks_run++;

				// Success chain: queue any recipes the task declared under
				// run_on_success (docs/scheduled_tasks.md), unless this run
				// opted out with run_chain=false (e.g. it found nothing new).
				// A chain failure is logged but never fails the task.
				$chain_opted_out = is_array($result)
					&& array_key_exists('run_chain', $result)
					&& $result['run_chain'] === false;
				if (!$chain_opted_out) {
					try {
						$ui_recipe_ids = $task->get_task_config()['run_on_success_recipes'] ?? [];
						$fired = ScheduledTaskRegistry::fireSuccessChain(
							ScheduledTaskRegistry::metadataFor($task_class),
							is_array($ui_recipe_ids) ? $ui_recipe_ids : []);
						foreach ($fired as $chained_name) {
							echo "[" . cron_stamp() . "]   Chained recipe: $chained_name\n";
						}
					} catch (Throwable $chain_e) {
						echo "[" . cron_stamp() . "]   Chain error: " . $chain_e->getMessage() . "\n";
					}
				}
			} elseif ($status === 'skipped' || $status === 'retry') {
				$tasks_skipped++;
			} else {
				$tasks_errored++;
				scheduled_task_record_failure($current_task, (string)($message ?? 'status ' . $status));
			}
		} catch (Throwable $e) {
			// Throwable, not Exception: a TypeError, a call to a method that
			// an upgrade removed, or a ParseError in the task file is an Error
			// and would otherwise be an uncaught fatal — killing the process
			// mid-loop and silently skipping every task ordered after this one.
			echo "[" . cron_stamp() . "]   " . get_class($e) . " (" . number_format(microtime(true) - $task_started, 1) . "s): "
				. $e->getMessage() . "\n";
			if (scheduled_tasks_code_replaced()) {
				// Not this task's failure, and not a run: a daily task marked as
				// run here would wait for the next day.
				$task->set('sct_last_run_status', 'retry');
				$task->set('sct_last_run_message', scheduled_task_replaced_words($e->getMessage()));
				$task->save();
				$tasks_skipped++;
				continue;
			}
			$task->set('sct_last_run_time', 'now()');
			$task->set('sct_last_run_status', 'error');
			$task->set('sct_last_run_message', mb_substr($e->getMessage(), 0, 500));
			$task->save();
			$tasks_errored++;
			scheduled_task_record_failure($current_task, $e->getMessage(), $e);
		} finally {
			$current_task_id = null;
			$current_task = null;
		}
	} finally {
		try {
			$unlock_q = $dblink->prepare("SELECT pg_advisory_unlock(hashtext(:n))");
			$unlock_q->execute([':n' => $task_name]);
		} catch (PDOException $e) {
			// Lock auto-releases on connection close; non-fatal.
		}
	}
}

echo "[" . cron_stamp() . "] Completed: $tasks_run run, $tasks_skipped skipped, $tasks_errored errors\n";
