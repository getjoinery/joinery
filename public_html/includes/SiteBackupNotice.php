<?php
/**
 * SiteBackupNotice — the admin-header notice when this site's own scheduled
 * backup last failed (specs/post_release_fleet_defects.md B3).
 *
 * The site profile (tasks/BackupRun.php, "Backup" in the scheduled tasks) is
 * the backup a self-hosted owner relies on, and its failure used to land only
 * in the task's last-run status and the cron log, where nobody looks. A
 * backup is the one thing that must not be quietly wrong, so the FIRST failed
 * run is named here, on every admin page, with the engine's own last line as
 * the text, until a run succeeds. A site that has never configured a backup
 * has no history row and hears nothing: zero-config means no nagging.
 *
 * Reads one stored fact: the newest site-profile run in bkh_backup_history. A
 * run still recorded as running is not a failure — unless it started longer
 * ago than any run takes. A process the kernel kills, or one that lost its
 * database and could not get it back, writes nothing at all; its row stays
 * `running`, and past STALE_RUN_HOURS it is named as the run that never
 * finished.
 *
 * After a good run, what clean-ups have not finished for about three days
 * (BackupCleanup) is named instead: the backups are fine, the storage fills.
 *
 * @version 1.4 - after a good run: what clean-ups after this site's backups have not finished for days (forCleanup())
 * @version 1.3 - the notice is the theme's standard danger alert (no notice-specific CSS), so it matches the other alerts
 * @version 1.2 - the notice names the site by its address (webDir), not "this site"
 * @version 1.1 - a `running` row older than STALE_RUN_HOURS reads as a run that never finished
 * @version 1.0
 */
class SiteBackupNotice {

	/**
	 * How long a run may stay `running` before it is taken to have died.
	 * Generous on purpose: a slow full on a large site must not be named as
	 * dead while it is still working.
	 */
	const STALE_RUN_HOURS = 6;

	public static function render(): string {
		if (!Access::permits(10)) {
			return '';
		}
		$last = self::lastFinishedRun();
		if ($last === null) {
			return '';
		}
		if ((string)$last->get('bkh_outcome') === 'running') {
			return self::forStaleRun((string)$last->get('bkh_start_time'), (string)$last->get('bkh_target_name'), self::siteName());
		}
		$failed = self::forRun((string)$last->get('bkh_outcome'), (string)$last->get('bkh_message'),
			(string)$last->get('bkh_finish_time'), (string)$last->get('bkh_target_name'), self::siteName());
		return $failed !== '' ? $failed : self::forCleanup(BackupCleanup::for_profile(BackupProfile::SITE), self::siteName());
	}

	/**
	 * The site's address, so a notice read beside another site's admin, or
	 * forwarded, says which site it is about. '' when none is configured.
	 */
	public static function siteName(): string {
		return trim((string)Globalvars::get_instance()->get_setting('webDir'), " /");
	}

	/** Who the backup belongs to, as the start of a sentence. */
	private static function whose(string $site): string {
		return $site !== '' ? 'The site backup of ' . $site : 'This site\'s own backup';
	}

	/**
	 * The newest site-profile run, or null when there is none or the newest is
	 * still running (a run in progress is not a failure; the next page load
	 * after it finishes decides). A `running` row that started more than
	 * STALE_RUN_HOURS ago is returned as it is — still `running` — because
	 * nothing is going to finish it. Public so tests read the same fact the
	 * notice does.
	 */
	public static function lastFinishedRun(): ?BackupHistory {
		if (!class_exists('BackupProfile')) {
			return null;
		}
		$rows = new MultiBackupHistory(
			array('profile' => BackupProfile::SITE, 'deleted' => false),
			array('bkh_start_time' => 'DESC'), 1, 0);
		foreach ($rows as $row) {
			if ((string)$row->get('bkh_outcome') !== 'running') {
				return $row;
			}
			return self::isStale((string)$row->get('bkh_start_time')) ? $row : null;
		}
		return null;
	}

	/** Whether a run that started at $start_time (UTC) is past the run window. */
	public static function isStale(string $start_time, ?int $now = null): bool {
		$started = strtotime($start_time . ' UTC');
		if ($started === false) {
			return false;
		}
		return (($now ?? time()) - $started) > self::STALE_RUN_HOURS * 3600;
	}

	/** The notice for a run that started and never recorded an end. Public and pure. */
	public static function forStaleRun(string $start_time, string $target_name, string $site = ''): string {
		$started = strtotime($start_time . ' UTC');
		$when = $started !== false ? gmdate('Y-m-d H:i', $started) . ' UTC' : 'an unknown time';
		$lead = self::whose($site) . ' started at ' . $when . ' and never finished.';
		$body = ($target_name !== '' ? 'Target: ' . $target_name . '. ' : '')
			. 'The process stopped without recording why — a full disk or a lost database connection are the usual causes. '
			. 'Nothing new is offsite until a run succeeds; the next scheduled run clears this if it does.';
		return '<div class="alert alert-danger" role="alert">'
			. '<div class="alert-body"><strong>' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</strong> '
			. htmlspecialchars($body, ENT_QUOTES, 'UTF-8')
			. ' <a href="/admin/admin_backups" class="alert-link">Backups</a></div>'
			. '</div>';
	}

	/** The notice for what BackupCleanup::standing() found; '' for nothing. Public and pure. */
	public static function forCleanup(array $standing, string $site = ''): string {
		if (!$standing) {
			return '';
		}
		$lead = self::whose($site) . ' works, but clearing away what is past its time does not finish.';
		return '<div class="alert alert-warning" role="alert">'
			. '<div class="alert-body"><strong>' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</strong> '
			. 'Not finished: ' . htmlspecialchars(BackupCleanup::words($standing), ENT_QUOTES, 'UTF-8') . '. ' . BackupCleanup::MEANWHILE
			. ' <a href="/admin/admin_backups" class="alert-link">Backups</a></div>'
			. '</div>';
	}

	/** The notice for one run. Public and pure so the wording can be tested. */
	public static function forRun(string $outcome, string $message, string $finish_time, string $target_name, string $site = ''): string {
		if ($outcome !== 'failed') {
			return '';
		}
		$when = $finish_time !== '' ? gmdate('Y-m-d H:i', strtotime($finish_time . ' UTC')) . ' UTC' : 'its last run';
		$lead = self::whose($site) . ' failed at ' . $when . '.';
		$last_line = trim($message) !== '' ? trim($message) : 'The run recorded no message.';
		// The engine's message can be long (a tar listing joined with " | ", with
		// the shell's colour codes in it); the header shows its last line, the
		// Backups page has the rest.
		$last_line = (string)preg_replace('/\x1b\[[0-9;]*m/', '', $last_line);
		$lines = preg_split('/\r?\n|\s\|\s/', $last_line) ?: array($last_line);
		$last_line = trim((string)end($lines));
		if (strlen($last_line) > 300) {
			$last_line = substr($last_line, 0, 297) . '...';
		}
		$body = ($target_name !== '' ? 'Target: ' . $target_name . '. ' : '')
			. 'Nothing new is offsite until a run succeeds; the next scheduled run clears this if it does.';
		return '<div class="alert alert-danger" role="alert">'
			. '<div class="alert-body"><strong>' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</strong> '
			. htmlspecialchars($body, ENT_QUOTES, 'UTF-8')
			. ' <code>' . htmlspecialchars($last_line, ENT_QUOTES, 'UTF-8') . '</code>'
			. ' <a href="/admin/admin_backups" class="alert-link">Backups</a></div>'
			. '</div>';
	}
}
