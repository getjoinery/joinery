<?php
/**
 * BackupSafety — the rules that stop a retention pass from deleting the
 * backups a restore would need (specs/storage_targets.md §9, F1 F2 F3).
 *
 * Retention picks what is surplus by age (BackupRunner::surplus) or by count
 * (a customer's chains). This class decides which of those may actually go,
 * and every pruner asks it: a site's own retention, the management node's
 * prune of a Managed node's backups, and its prune of a customer's.
 *
 *   - The newest verified restore point is kept, and so is everything newer
 *     than it, however old (F1). Backups that upload fine but do not open can
 *     then never age the last good one out.
 *   - A backup is let go only by a verified one that could replace it: a
 *     whole-site backup by a whole site, a database-only one by either. And
 *     only by one whose files this pass can see; any other verified one may
 *     hold, never release. The few points a decision leans on are looked into
 *     first ($whole of confirm()): a name in a listing does not say that all
 *     of a backup is there.
 *   - The newest restore point is never deleted, whatever else is decided
 *     (F3), nor is the newest of each type: the last copy of a site's files
 *     stays when only its database is backed up any more.
 *   - Storage that does not answer lets nothing go.
 *   - Nothing is deleted the first time it is found surplus. A point goes only
 *     when an earlier pass, at least CONFIRM_HOURS before, found it surplus too
 *     and every pass since has agreed (F3). A wrong rule shows as a day of
 *     waiting deletions before anything goes.
 *
 * A point is ['item' => string, 'time' => unix start, 'type' => 'project' (a
 * whole site) | 'database' | '' (not known), 'verified' => bool, 'complete' =>
 * bool]: complete is whether every file a restore needs is there to be seen.
 *
 * Pure: the callers keep the "first found surplus" times wherever their
 * points live, and do the deleting.
 *
 * @version 1.4 - the points of the owner's other kind of backup are looked into like its own
 * @version 1.3 - confirm() has the points it leans on looked into: a backup whose files are partly gone releases
 *                nothing and is not the newest one kept
 * @version 1.2 - a backup is released only by a verified one of a type that could replace it and whose files this pass
 *                sees; any other verified one may only hold; the newest of each type stays; releases(): the same rule
 *                for a storage space its owner was moved away from
 * @version 1.1 - the limits follow the site's own schedule: backup_gap_days() allows a weekly one nine days, and no
 *                verification is missed before the backup it needs is
 * @version 1.0
 */
class BackupSafety {

	/** How long a point waits between first being found surplus and being deleted. */
	const CONFIRM_HOURS = 20;

	/** backup_verify_every_days and the fleet verify interval, as shipped. */
	const DEFAULT_VERIFY_EVERY_DAYS = 7;

	/**
	 * Days without a finished backup before it is a problem, by how often one
	 * is taken: two nights for 'daily' and for a schedule that is not known
	 * (null), nine days for 'weekly'. The one place this is decided: a site's
	 * Backups page, the customer incident and a node's health all ask here.
	 */
	public static function backup_gap_days(?string $frequency): int {
		return $frequency === 'weekly' ? 9 : 2;
	}

	/**
	 * Days without a passed verification before it is a problem: one day past
	 * the interval, so a verify that runs on time never trips it, and never
	 * less than backups may be apart, since a verify needs a newer backup. 0
	 * when verification is switched off.
	 */
	public static function verify_alarm_days(int $every_days, ?string $frequency = null): int {
		return $every_days > 0 ? max($every_days + 1, self::backup_gap_days($frequency)) : 0;
	}

	/**
	 * What a site's own backups are missing, for its Backups page: no run
	 * finished off-site for backup_gap_days() (F2), no backup passed
	 * verification for verify_alarm_days() (F1). Nothing is said before the
	 * site's first run is that old: a new site has not had the chance.
	 *
	 * Times are unix seconds, null for never; $frequency is the site's backup
	 * schedule, 'daily' or 'weekly', null when it is not known. Returns a list
	 * of ['kind' => 'offsite'|'verify', 'since' => ?int].
	 */
	public static function site_warnings(?int $first_run, ?int $last_offsite, ?int $last_verified, int $verify_every_days, int $now,
			?string $frequency = null): array {
		$out = array();
		if ($first_run === null) {
			return $out;
		}
		$gap = self::backup_gap_days($frequency) * 86400;
		if ($now - $first_run > $gap && ($last_offsite === null || $now - $last_offsite > $gap)) {
			$out[] = array('kind' => 'offsite', 'since' => $last_offsite);
		}
		$alarm = self::verify_alarm_days($verify_every_days, $frequency) * 86400;
		if ($alarm > 0 && $now - $first_run > $alarm
				&& ($last_verified === null || $now - $last_verified > $alarm)) {
			$out[] = array('kind' => 'verify', 'since' => $last_verified);
		}
		return $out;
	}

	/**
	 * Could a good backup of type $with stand in for one of type $what? A whole
	 * site holds the database too; a database holds no files. A type not known
	 * is taken for a whole site when it is the one to replace, and stands in
	 * for nothing.
	 */
	private static function replaces(string $with, string $what): bool {
		return $with === 'project' || ($with === 'database' && $what === 'database');
	}

	/**
	 * The time from which every backup of $type is kept, or null when nothing
	 * verified protects one: the start of the newest verified point that could
	 * replace it.
	 *
	 * A complete point answers first: it keeps what is newer and, by being the
	 * newest, lets go of what is older. A verified point that is not complete
	 * (its files are gone, a later verify failed, its storage did not answer)
	 * may only hold, so its time counts only when no complete one is there.
	 */
	public static function protect_since(array $points, string $type): ?int {
		$since = array('seen' => null, 'unseen' => null);
		foreach ($points as $p) {
			if (!$p['verified'] || !self::replaces((string)$p['type'], $type)) {
				continue;
			}
			$which = $p['complete'] ? 'seen' : 'unseen';
			$since[$which] = max($since[$which] ?? (int)$p['time'], (int)$p['time']);
		}
		return $since['seen'] ?? $since['unseen'];
	}

	/**
	 * May a storage space its owner was moved away from be emptied, by what
	 * passed a verify in the space that took its place? $passed is the type
	 * that did ('' for none), $held the type of every restore point filed in
	 * the old space: each must be one the pass could replace.
	 */
	public static function releases(string $passed, array $held): bool {
		foreach ($held as $type) {
			if (!self::replaces($passed, (string)$type)) {
				return false;
			}
		}
		return $passed === 'project' || $passed === 'database';
	}

	/**
	 * $points with the ones a decision leans on looked into: of each type the
	 * newest, which is always kept, and the newest verified ones down to a whole
	 * site, which release what is older. One that $whole says is not all there
	 * is not complete, and the next is asked; the rest stand as listed, so a
	 * pass asks about one or two. Null when $whole cannot tell about one.
	 */
	private static function looked_into(array $points, callable $whole): ?array {
		$newest = array();
		$released = false;
		foreach ($points as $i => $p) {
			$type = (string)$p['type'];
			if (!$p['complete'] || (isset($newest[$type]) && ($released || !$p['verified']))) {
				continue;
			}
			$is = $whole((string)$p['item']);
			if ($is === null) {
				return null;
			}
			$points[$i]['complete'] = $is;
			if ($is) {
				$newest[$type] = true;
				$released = $released || ($p['verified'] && $type === 'project');
			}
		}
		return $points;
	}

	/**
	 * Which surplus points may be deleted on this pass.
	 *
	 * $points: every restore point of one owner, newest first.
	 * $surplus: the items the owner's retention rule chose.
	 * $listed_before: item => unix time it was first found surplus, as the
	 *          caller stored it on the last pass.
	 * $others: points that protect and are not judged here: another family of
	 *          the same owner's backups, newest first, and verified ones this
	 *          pass cannot see ('complete' => false).
	 * $whole: fn(string $item): ?bool, whether every file of a complete point,
	 *          of $points or $others, is in storage; asked of the few the
	 *          decision leans on. Null when storage did not answer, and then
	 *          nothing goes on this pass.
	 *
	 * Returns:
	 *   delete  the items to delete now, in $surplus order;
	 *   listed  item => first-found time for every item still surplus on this
	 *           pass, the deleted ones included: the caller stores these and
	 *           forgets the rest, so a point that stops being surplus starts
	 *           over if it becomes surplus again;
	 *   held    item => why it is kept: 'newest', 'verified', 'confirming', or
	 *           'unseen' when storage did not answer.
	 */
	public static function confirm(array $points, array $surplus, array $listed_before, int $now, array $others = array(),
			?callable $whole = null): array {
		$out = array('delete' => array(), 'listed' => array(), 'held' => array());
		if (!$surplus) {
			return $out;
		}
		if ($whole !== null) {
			$points = self::looked_into($points, $whole);
			$others = $points === null ? null : self::looked_into($others, $whole);
			if ($others === null) {
				foreach ($surplus as $item) {
					$out['held'][(string)$item] = 'unseen';
					// What an earlier pass found keeps its time: this one says nothing about it.
					if (isset($listed_before[(string)$item])) { $out['listed'][(string)$item] = (int)$listed_before[(string)$item]; }
				}
				return $out;
			}
		}
		$known = array();
		$newest = array();   // type => its newest complete point; the newest of all is one of them
		foreach ($points as $p) {
			$known[(string)$p['item']] = $p;
			if ($p['complete']) {
				$newest[(string)$p['type']] = $newest[(string)$p['type']] ?? (string)$p['item'];
			}
		}
		$others = array_merge($points, $others);
		$since = array();

		foreach ($surplus as $item) {
			$item = (string)$item;
			if (in_array($item, $newest, true)) {
				$out['held'][$item] = 'newest';
				continue;
			}
			$type = (string)($known[$item]['type'] ?? '');
			if (!array_key_exists($type, $since)) {
				$since[$type] = self::protect_since($others, $type);
			}
			if ($since[$type] !== null && (int)($known[$item]['time'] ?? PHP_INT_MAX) >= $since[$type]) {
				$out['held'][$item] = 'verified';
				continue;
			}
			$first = isset($listed_before[$item]) ? (int)$listed_before[$item] : $now;
			$out['listed'][$item] = $first;
			if ($now - $first >= self::CONFIRM_HOURS * 3600) {
				$out['delete'][] = $item;
			} else {
				$out['held'][$item] = 'confirming';
			}
		}
		return $out;
	}
}
