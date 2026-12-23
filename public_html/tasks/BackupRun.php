<?php
/**
 * BackupRun — this site's scheduled self-backup (shim).
 *
 * The orchestration lives in BackupRunner; this is the scheduler entry point.
 * Inactive on install by design: a site with no backup target configured runs
 * nothing and warns about nothing, which is what zero-config means. Configuring
 * a target on the Backups page is what turns it on.
 *
 * This is the SITE's scheduler. The profile is pinned here rather than taken
 * from task config: a management node's backups of this site are triggered by that
 * management node, on its own schedule, and must not be startable by editing a row
 * in this site's task table.
 *
 * @version 1.3 - a run that finds the machine busy is tried again at the next tick
 * @version 1.2 - the dry run says how many days of backups are kept
 * @version 1.1 - pinned to the site profile
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));

class BackupRun implements ScheduledTaskInterface, ScheduledTaskDryRunnable {

	public function run(array $config) {
		return self::task_result(BackupRunner::run(self::site_config($config)));
	}

	/**
	 * A run that found the machine busy with another backup or a verification
	 * is not a run: 'retry' keeps it due, so it starts at the first tick after
	 * that work ends. Counted as a run, it would lose the day, or the week.
	 */
	public static function task_result(array $result): array {
		if (!empty($result['busy'])) {
			$result['status'] = 'retry';
		}
		return $result;
	}

	private static function site_config(array $config) {
		$config['profile'] = BackupProfile::SITE;
		return $config;
	}

	/**
	 * Report what a real run would do without producing or deleting anything.
	 * Worth having for a task whose failure mode is silent and whose successful
	 * operation is invisible until the day it matters.
	 */
	public function dryRun(array $config) {
		try {
			$plan = BackupRunner::plan(self::site_config($config));
		} catch (Exception $e) {
			return array('status' => 'skipped', 'message' => $e->getMessage());
		}

		$dir = $plan['output_dir'];

		if ($plan['mode'] === 'chain') {
			$shape = 'Would extend the current backup chain of ' . $plan['project']
				. ' (a fresh full every ' . $plan['full_days'] . ' days, or sooner if the snapshot is lost)';
			$kept = 'keeping ' . $plan['keep_days'] . ' days of backups offsite, chains deleted whole';
		} else {
			$shape = 'Would take a full ' . $plan['type'] . ' backup of ' . $plan['project'];
			$kept = 'keeping ' . $plan['keep_days'] . ' days of backups offsite';
		}

		$notes = array(
			$shape,
			'encrypted, sealed to the recovery key and this site',
			'uploaded to ' . $plan['target']->get('bkt_name')
				. ' under ' . rtrim((string)$plan['target']->get('bkt_path_prefix'), '/') . '/' . $plan['slug']
				. '/' . BackupProfile::path_segment($plan['profile']) . '/',
			$kept,
			($plan['keep_local'] > 0
				? 'sweeping local files older than ' . $plan['keep_local'] . ' days'
				: 'never sweeping local files'),
		);

		$problems = array();
		if (!is_dir($dir)) {
			$problems[] = $dir . ' does not exist yet (it would be created)';
		} elseif (!is_writable($dir)) {
			$problems[] = $dir . ' is not writable, so a real run would fail';
		}

		return array(
			'status'  => $problems ? 'skipped' : 'success',
			'message' => implode('; ', $notes) . ($problems ? '. Problems: ' . implode('; ', $problems) : '.'),
		);
	}
}
