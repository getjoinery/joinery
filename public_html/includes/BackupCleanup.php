<?php
/**
 * BackupCleanup — since when the clean-up after a profile's backups has not
 * finished.
 *
 * Every good run ends by clearing away what is past its time
 * (BackupRunner::clean_up(): old backups, offloaded files no kept backup
 * names, files on this server, hidden versions). A part that fails leaves the
 * run a good one and is tried again by the next, so one night is said only in
 * that run's message. A part that never finishes fills the storage, so this
 * keeps, in one small file beside the profile's backups, since when each part
 * has failed with no success between, and why the last time.
 *
 * standing() is what has gone on for about three days. The site's Backups page
 * and its admin notice say it (SiteBackupNotice), and a management node's run
 * prints it (BACKUP_CLEANUP_PROBLEM, utils/run_backup.php) for the node's
 * Backups line there.
 *
 * @version 1.0
 */
class BackupCleanup {

	/** In the profile's own backup directory: part => {since, last, why}, times in unix seconds. */
	const FILE = '.jy_cleanup.json';

	/** Failing this long is said: the fourth night of a daily backup, whatever minute each one ran at. */
	const SAID_AFTER = 216000;

	/** Not tried for this long says nothing: a weekly backup would have tried again, so nobody takes these any more. */
	const TRIED_WITHIN = 691200;

	/** What it means, for every page that says it. */
	const MEANWHILE = 'Every backup tries again. Until one finishes, storage keeps filling.';

	/** Tests only: the backup base directory for_profile() reads under. */
	public static $base_for_tests = null;

	/**
	 * What a finished run's clean-up left undone: part => why, empty when all
	 * of it finished. A part not named has finished, and is forgotten. Never
	 * throws; a file that cannot be written leaves the record as it was.
	 */
	public static function note(string $dir, array $undone, ?int $now = null): void {
		$now = $now ?? time();
		$was = self::read($dir);
		$is = array();
		foreach ($undone as $part => $why) {
			$is[$part] = array('since' => (int)($was[$part]['since'] ?? $now), 'last' => $now, 'why' => mb_substr((string)$why, 0, 300));
		}
		if ($is === $was) {
			return;
		}
		$path = rtrim($dir, '/') . '/' . self::FILE;
		if (!$is) {
			@unlink($path);
			return;
		}
		$part = $path . '.' . getmypid();
		if (@file_put_contents($part, json_encode($is, JSON_INVALID_UTF8_SUBSTITUTE)) === false || !@rename($part, $path)) {
			@unlink($part);
			error_log('BackupCleanup: could not record what a clean-up left undone, in ' . $path);
		}
	}

	/** The parts that have not finished for about three days: part => ['since' => unix seconds, 'why' => its last reason]. */
	public static function standing(string $dir, ?int $now = null): array {
		$now = $now ?? time();
		$out = array();
		foreach (self::read($dir) as $part => $r) {
			if ($r['last'] - $r['since'] >= self::SAID_AFTER && $now - $r['last'] < self::TRIED_WITHIN) {
				$out[$part] = array('since' => $r['since'], 'why' => $r['why']);
			}
		}
		return $out;
	}

	/** standing() for one profile's backups on this machine. */
	public static function for_profile(string $profile): array {
		return self::standing(BackupProfile::output_dir($profile, self::$base_for_tests ?? BackupRunner::output_dir()));
	}

	/**
	 * What standing() found, on one line: "old backups, since 2026-12-19 03:00
	 * UTC (HTTP 403 deleting …)". '' for nothing. $when words a time given as
	 * a stored UTC string, for a page that shows its reader's own zone.
	 */
	public static function words(array $standing, ?callable $when = null): string {
		$said = array();
		foreach ($standing as $part => $r) {
			$since = $when ? $when(gmdate('Y-m-d H:i:s', $r['since'])) : gmdate('Y-m-d H:i', $r['since']) . ' UTC';
			$said[] = $part . ', since ' . $since . ' (' . $r['why'] . ')';
		}
		return implode('; ', $said);
	}

	private static function read(string $dir): array {
		$path = rtrim($dir, '/') . '/' . self::FILE;
		$read = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
		$out = array();
		foreach (is_array($read) ? $read : array() as $part => $r) {
			if (is_array($r) && isset($r['since'], $r['last'])) {
				$out[(string)$part] = array('since' => (int)$r['since'], 'last' => (int)$r['last'], 'why' => (string)($r['why'] ?? ''));
			}
		}
		return $out;
	}
}
