<?php
/**
 * ReleaseTrackedRefs - which cards a release finishes, and telling them.
 *
 * A commit names the cards it finishes in a body bullet of its own:
 *
 *   - Card 412
 *
 * Two halves, in two processes (spec issue_tracking, WP5):
 *
 *   forRelease()  the publisher, as root: reads the commits between the last
 *                 release and this one and returns the numbers, which it
 *                 stores on the release row (upg_tracked_refs). It touches no
 *                 plugin class and never fails a publish.
 *   deliver()     the Tell Released Cards task, as the site: for each release
 *                 row not yet told about, Tracking::released() per number, so
 *                 the card moves and whatever it follows hears the version.
 *
 * The tracker told is the setting server_manager_release_tracker ('boards.card'). The last
 * release row told about is kept in server_manager_release_tracked_upto.
 *
 * @version 1.0
 */
class ReleaseTrackedRefs {

	const UPTO_SETTING    = 'server_manager_release_tracked_upto';
	const TRACKER_SETTING = 'server_manager_release_tracker';

	/**
	 * The card numbers named in commit message text, each once, ascending.
	 * A line counts when it is a bullet holding only "Card N" (or "Cards N, N").
	 *
	 * @param string[] $lines
	 * @return int[]
	 */
	public static function parse(array $lines): array {
		$found = array();
		foreach ($lines as $line) {
			if (!preg_match('/^\s*-\s+Cards?\s+(\d{1,12}(?:\s*,\s*\d{1,12})*)\s*$/i', (string)$line, $m)) {
				continue;
			}
			foreach (preg_split('/\s*,\s*/', $m[1]) as $n) {
				if ((int)$n > 0) {
					$found[(int)$n] = true;
				}
			}
		}
		$found = array_keys($found);
		sort($found);
		return $found;
	}

	/**
	 * The cards named by the commits after $from up to $to in a repository.
	 * Nothing, with the reason in 'note', when there is no earlier commit or
	 * it is not an ancestor of this one (a history that was rewritten).
	 *
	 * @return array{refs:int[], note:string}
	 */
	public static function between(string $repo_root, ?string $from, ?string $to): array {
		$hex = '/^[0-9a-f]{7,40}$/';
		if (!preg_match($hex, (string)$to)) {
			return array('refs' => array(), 'note' => 'this release has no commit');
		}
		if (!preg_match($hex, (string)$from)) {
			return array('refs' => array(), 'note' => 'no earlier release records its commit');
		}
		if ($from === $to) {
			return array('refs' => array(), 'note' => '');
		}
		$is = ReleaseCommit::git($repo_root, array('merge-base', '--is-ancestor', $from, $to));
		if ($is['exit'] !== 0) {
			return array('refs' => array(), 'note' => 'the last release (' . substr($from, 0, 12) . ') is not an ancestor of this one');
		}
		$log = ReleaseCommit::git($repo_root, array('log', '--format=%B', $from . '..' . $to));
		if ($log['exit'] !== 0) {
			return array('refs' => array(), 'note' => 'git log failed');
		}
		return array('refs' => self::parse($log['out']), 'note' => '');
	}

	/**
	 * For the publisher: the cards this release finishes, counted from the
	 * newest earlier release row that records a commit.
	 *
	 * @return array{refs:int[], note:string}
	 */
	public static function forRelease(string $repo_root, ?string $commit, int $this_upgrade_id = 0): array {
		$sql = 'SELECT upg_core_commit FROM upg_upgrades WHERE upg_core_commit IS NOT NULL'
			. ($this_upgrade_id > 0 ? ' AND upg_upgrade_id < ' . $this_upgrade_id : '')
			. ' ORDER BY upg_upgrade_id DESC LIMIT 1';
		$from = DbConnector::get_instance()->get_db_link()->query($sql)->fetchColumn();
		return self::between($repo_root, $from === false ? null : (string)$from, $commit);
	}

	/**
	 * For the task: tell the tracker about every release row with card
	 * numbers that it has not been told about yet.
	 *
	 * $tracker stands in for the setting (a test's made-up tracker).
	 *
	 * @return array{releases:int, cards:int, tickets:int}
	 */
	public static function deliver(?string $tracker = null): array {
		$settings = Globalvars::get_instance();
		$tracker = trim($tracker ?? (string)$settings->get_setting(self::TRACKER_SETTING));
		$upto = (int)$settings->get_setting(self::UPTO_SETTING);
		$done = array('releases' => 0, 'cards' => 0, 'tickets' => 0);
		if ($tracker === '') {
			return $done;
		}
		$q = DbConnector::GetPreparedStatement(
			"SELECT upg_upgrade_id, upg_major_version, upg_minor_version, upg_patch_version, upg_tracked_refs
			   FROM upg_upgrades
			  WHERE upg_upgrade_id > ? AND upg_tracked_refs IS NOT NULL AND upg_tracked_refs <> ''
			  ORDER BY upg_upgrade_id");
		$q->execute(array($upto));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$version = (int)$row['upg_major_version'] . '.' . (int)$row['upg_minor_version'] . '.' . (int)$row['upg_patch_version'];
			foreach (array_filter(array_map('intval', explode(',', (string)$row['upg_tracked_refs']))) as $n) {
				$done['tickets'] += Tracking::released($tracker, (string)$n, $version);
				$done['cards']++;
			}
			// Kept row by row, so a pass that stops part way tells no release twice.
			Setting::put(self::UPTO_SETTING, (string)(int)$row['upg_upgrade_id']);
			$done['releases']++;
		}
		return $done;
	}
}
