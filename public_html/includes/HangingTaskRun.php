<?php
/**
 * HangingTaskRun - end a scheduled task's run that hangs.
 *
 * A run holds its task's lock until it ends, so while it hangs every later
 * pass skips the task, and nothing says so. The program cannot end itself:
 * the command line has no time limit. A later pass can. It knows which
 * connection holds the lock, when that last asked the database anything, and,
 * because the runner writes it there (sign()), which program it belongs to.
 *
 * A task says in its JSON after how many quiet minutes its run counts as
 * hanging (`hangs_after_quiet_minutes`, docs/scheduled_tasks.md). One that
 * says nothing is never ended: a backup may rightly be quiet for hours.
 *
 * @version 1.0
 */
class HangingTaskRun {

	/** Seconds a run gets to end when it is asked to, before it is made to. */
	const GRACE_SECONDS = 3;

	/** What the runner's connection is called, before its process number. */
	const SIGNATURE = 'joinery task run ';

	/** Is this program a run that signed? */
	private static $signed = false;

	/** Write this program's process number on its database connection. The runner does, once it is connected. */
	public static function sign(): void {
		DbConnector::get_instance()->get_db_link()->prepare("SELECT set_config('application_name', ?, false)")
			->execute(array(self::SIGNATURE . getmypid()));
		self::$signed = true;
	}

	/**
	 * Say that this run is at work. For a loop that asks the database nothing
	 * while it waits for others, one mail server after the other. Outside a
	 * scheduled run it does nothing.
	 */
	public static function atWork(): void {
		if (self::$signed) {
			try {
				DbConnector::get_instance()->get_db_link()->query('SELECT 1');
			} catch (\Throwable $e) {
				// inside a transaction that failed already: its owner will find out
			}
		}
	}

	/**
	 * End the run that holds this task's lock, when it has asked the database
	 * nothing for $quiet_seconds. A run whose query is still working is not quiet.
	 *
	 * @return int|null how many seconds it had been quiet, or null when none was ended
	 */
	public static function end(string $task_name, int $quiet_seconds): ?int {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			"SELECT a.pid, a.application_name AS name,
			        floor(extract(epoch FROM now() - a.state_change))::int AS quiet
			   FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
			  WHERE l.locktype = 'advisory' AND l.objsubid = 1 AND l.granted
			    AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database())
			    AND ((l.classid::bigint << 32) | l.objid::bigint) = hashtext(?)::bigint
			    AND a.pid <> pg_backend_pid() AND a.state LIKE 'idle%'
			    AND a.state_change < now() - make_interval(secs => ?)");
		$stmt->execute(array($task_name, $quiet_seconds));
		$holder = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$holder) {
			return null;
		}
		$pid = self::programOf((string)$holder['name']);
		foreach ($pid === null ? array() : array(15 => self::GRACE_SECONDS, 9 => 1) as $signal => $seconds) {
			posix_kill($pid, $signal);
			for ($until = microtime(true) + $seconds; microtime(true) < $until && self::runs($pid); ) {
				usleep(20000);
			}
			if (!self::runs($pid)) {
				break;
			}
		}
		// Its connection ends with it. Where the program was not found, this frees the lock at least.
		$db->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid = ?')->execute(array($holder['pid']));
		return (int)$holder['quiet'];
	}

	/** The process that signed a connection with this name; null when none did, it is gone, or it is no PHP program. */
	private static function programOf(string $name): ?int {
		if (!function_exists('posix_kill') || !preg_match('/^' . self::SIGNATURE . '([1-9]\d*)$/D', $name, $m)) {
			return null;
		}
		$pid = (int)$m[1];
		$program = basename((string)strtok((string)@file_get_contents('/proc/' . $pid . '/cmdline'), "\0"));
		return $pid !== getmypid() && strpos($program, 'php') === 0 ? $pid : null;
	}

	/** Does this process still run? One that has ended and only waits to be cleared away does not. */
	private static function runs(int $pid): bool {
		$stat = (string)@file_get_contents('/proc/' . $pid . '/stat');
		return $stat !== '' && substr($stat, (int)strrpos($stat, ')') + 2, 1) !== 'Z';
	}
}
?>
