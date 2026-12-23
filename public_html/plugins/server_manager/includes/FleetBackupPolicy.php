<?php
/**
 * FleetBackupPolicy — when this management node backs up each node, and how.
 *
 * A node's policy is its own settings layered over the fleet defaults, and the
 * fleet default is ENABLED. That default is doing real work: it is what stops a
 * newly managed node falling through unnoticed, without anyone having to build a
 * detector for "nobody has decided about this node yet". A node nobody decided
 * about gets backed up; a node somebody switched off was switched off on
 * purpose, and is not reported as a problem.
 *
 * Nothing here says anything about the backups a SITE takes of itself. Those run
 * on that site's schedule, under its own key, and are not this management node's
 * to schedule, count or alarm about.
 *
 * @version 1.18 - a slot counts by its own date (newest_slot()): one just before midnight UTC is still filled, retried
 *                 and explained after it, and a node with no run since its newest slot, a new one included, is due at
 *                 once; the verify alarm waits as long as the node's backups may be apart
 * @version 1.17 - only digits are a number of days: "-1" or ".5" is the shipped default, not 0
 * @version 1.16 - a number of days or minutes that is blank or a word is the shipped default (whole()), in the fleet
 *                 settings, a node's saved schedule and the form that saves it; it read as 0 days: a floor of one day,
 *                 no fresh full by age, no verification
 * @version 1.15 - busy_text() names the next try only when is_due() will make it: not on a weekly node's other days, nor
 *                 past midnight
 * @version 1.14 - a run that found its machine busy with another backup or a verification is tried again in the same
 *                slot, every half hour for half a day (busy_retry()); it lost the night
 * @version 1.13 - is_eligible_by_row(): the part of is_eligible() a node's own row answers; next_run_text() names the day
 *                of a weekly run
 * @version 1.12 - task_state(): whether the Fleet Backups task that sends the runs is on, paused or off here
 * @version 1.11 - a server its owner added is backed up only while the bundle pays for its site (not_included())
 * @version 1.10 - a failed run in the slot is tried once more an hour after it finished (is_due's earlier_job)
 * @version 1.9 - a node whose agent moved away is not eligible: nothing here reaches it
 * @version 1.8 - a node verifies weekly by default, and an unverified or stale verify is a problem a day past the
 *                interval (verify_alarm_days(), specs/storage_targets.md F1); the fixed 45 and 60 days are gone
 * @version 1.7 - machine_key() and agent_unheard() replace max_concurrent(): backups are limited to one at a
 *                time per machine, and a node whose agent is not checking in is not sent one
 * @version 1.6 - a verify is due at once after the first backup under a changed recovery key (note_verify_sent)
 * @version 1.5 - is_eligible(): the rule eligible_nodes() applies, for one node, so the backup incidents ask the same
 *                question (incident_triage.md WP3)
 * @version 1.4 - eligible_nodes() skips every node in an install state, not only one installing
 *                (ManagedNode::is_operational(); site_copy.md WP5)
 * @version 1.3 - keep_days is the fewest days of backups kept for a node (7 by default); the site's
 *                own window, reported by its runs, decides above it (retention_days())
 * @version 1.2 - is_verify_due() keys the last verify on the ATTEMPT — the later of the node's stamp
 *                and its newest verify_backup job's creation, whatever that job's status — so a
 *                verify that failed on the node is not re-dispatched every tick; and no settling
 *                wait after the first backup (last_verify_attempt is the shared reader)
 * @version 1.1 - verify_every_days: how often a node's newest backup is verified restorable by
 *                opening and reading it (30 by default, 0 never); is_verify_due() is the rule
 * @version 1.0
 */

class FleetBackupPolicy {

	/** Every field of a policy, with the shipped default for each. */
	const DEFAULTS = array(
		'enabled'            => true,
		'frequency'          => 'daily',       // daily | weekly
		'day_of_week'        => 0,             // weekly only, 0 = Sunday
		'window_start'       => '03:00',       // UTC
		'window_minutes'     => 120,
		'mode'               => 'chain',
		'type'               => 'project',
		// The fewest days of backups kept for a node, whatever the site asks
		// for: a site sets its own window (retention_days()), and this floor is
		// what stops an intruder on the site shortening it to erase history.
		'keep_days'          => 7,
		'full_interval_days' => 7,
		// Days between verifications of the newest backup, by opening and
		// reading it on the node. 0 means never — stored as a decision, like
		// backups-off. The scheduled verify is always level 2; a rehearsal
		// (level 3) is only ever asked for by a person and no schedule can
		// select it.
		'verify_every_days'  => BackupSafety::DEFAULT_VERIFY_EVERY_DAYS,
	);

	/**
	 * Days without a passed verify before a node's backups are a problem: a
	 * day past its interval, or as far apart as its backups may be when that
	 * is longer, both for a node never verified (counted from its first backup
	 * from here) and for one whose last pass has gone stale. 0 when its
	 * verification is switched off.
	 */
	public static function verify_alarm_days(array $policy): int {
		return BackupSafety::verify_alarm_days((int)($policy['verify_every_days'] ?? 0), $policy['frequency'] ?? null);
	}

	/**
	 * The effective policy for one node: fleet defaults, then the site's own
	 * overrides, then only the keys that are actually recognised.
	 */
	public static function for_node($node): array {
		$policy = self::fleet_defaults();

		$stored = $node->get('mgn_backup_policy');
		if (is_string($stored)) { $stored = json_decode($stored, true); }
		if (is_array($stored)) {
			foreach ($stored as $k => $v) {
				if (array_key_exists($k, self::DEFAULTS)) {
					$policy[$k] = $v;
				}
			}
		}

		return self::normalize($policy);
	}

	/**
	 * Nodes this management node could back up: live, enabled, hosting a Joinery
	 * site, and past install. Bare infrastructure nodes (a DNS box, a mail
	 * relay) have no site to archive and are not a gap.
	 *
	 * One list, shared by the scheduler and the health monitor on purpose: if
	 * the two kept their own filters and they drifted, a node the monitor
	 * watches but the scheduler skips would alarm as never-backed-up forever,
	 * with nothing anyone could fix from the dashboard.
	 */
	public static function eligible_nodes(): array {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
		$nodes = new MultiManagedNode(array('deleted' => false, 'enabled' => true),
			array('mgn_name' => 'ASC'), 1000, 0);
		$nodes->load();

		$out = array();
		foreach ($nodes as $node) {
			if (self::is_eligible($node)) {
				$out[] = $node;
			}
		}
		return $out;
	}

	/** The scheduled task that sends every backup this policy schedules. */
	const TASK_CLASS = 'FleetBackupRun';

	/** @var ?string what task_state() found, held for the request */
	private static $task_state = null;

	/**
	 * Whether the Fleet Backups task runs on this management node: 'on',
	 * 'paused' (its row is there and not active) or 'off' (never activated,
	 * or deactivated). A schedule is only a wish while it is not 'on': no
	 * run is sent, whatever the node's policy says.
	 */
	public static function task_state(): string {
		if (self::$task_state === null) {
			$row = (new MultiScheduledTask(array('task_class' => self::TASK_CLASS, 'deleted' => false)))->first();
			self::$task_state = $row === null ? 'off' : ($row->get('sct_is_active') ? 'on' : 'paused');
		}
		return self::$task_state;
	}

	/** Say what task_state() answers, or null to have it look again (tests). */
	public static function assume_task_state(?string $state): void {
		self::$task_state = $state;
	}

	/** The rule eligible_nodes() applies to one node: the one place it is written. */
	public static function is_eligible($node): bool {
		return self::is_eligible_by_row($node) && !self::not_included($node);
	}

	/** is_eligible() without the backups service its site may need: what the node's own row answers. */
	public static function is_eligible_by_row($node): bool {
		return (bool)$node->get('mgn_enabled')
			&& trim((string)$node->get('mgn_delete_time')) === ''
			&& (bool)$node->get('mgn_web_root')
			&& !$node->get('mgn_skip_joinery_checks')
			&& $node->is_operational()
			&& $node->agent_moved_away() === null;
	}

	/**
	 * A server its owner added whose site has no email and backups bundle:
	 * managed for free, backed up only with the bundle
	 * (JoinedServers::backups_included, specs/wizard_help_from_getjoinery.md Q6).
	 * The dashboard says so instead of scheduling or alarming.
	 */
	public static function not_included($node): bool {
		return JoinedServers::is_owner_added($node) && !JoinedServers::backups_included($node);
	}

	/**
	 * How this node's stored policy relates to the fleet default — which of the
	 * three positions the editor offers it currently holds:
	 *
	 *   default  nothing stored; the node follows the fleet settings, including
	 *            future changes to them
	 *   off      somebody switched this node's fleet backups off, on purpose
	 *   custom   a schedule of this node's own, frozen against the fleet default
	 */
	public static function stored_mode($node): string {
		$stored = $node->get('mgn_backup_policy');
		if (is_string($stored)) { $stored = json_decode($stored, true); }
		if (!is_array($stored) || !$stored) { return 'default'; }
		return empty($stored['enabled']) ? 'off' : 'custom';
	}

	/**
	 * A full custom policy from the Backups tab's posted fields, normalized the
	 * same way a stored one is read back. Full rather than a diff against the
	 * fleet defaults: a value the operator saw and saved is a value they chose,
	 * and it must not drift when the fleet default later moves.
	 *
	 * The schedule arrives as one field — 'daily' or a weekday number — because
	 * that is one decision, not two.
	 */
	public static function from_form(array $input): array {
		$schedule = trim((string)($input['policy_schedule'] ?? 'daily'));
		return self::normalize(array(
			'enabled'            => true,
			'frequency'          => ($schedule === 'daily') ? 'daily' : 'weekly',
			'day_of_week'        => ($schedule === 'daily') ? 0 : (int)$schedule,
			'window_start'       => (string)($input['policy_window_start'] ?? self::DEFAULTS['window_start']),
			'window_minutes'     => $input['policy_window_minutes'] ?? null,
			'mode'               => (string)($input['policy_mode'] ?? self::DEFAULTS['mode']),
			'type'               => self::DEFAULTS['type'],
			'keep_days'          => $input['policy_keep_days'] ?? null,
			'full_interval_days' => $input['policy_full_interval_days'] ?? null,
			'verify_every_days'  => $input['policy_verify_every_days'] ?? null,
		));
	}

	/** The fleet-wide defaults, from declared plugin settings. */
	public static function fleet_defaults(): array {
		$settings = Globalvars::get_instance();
		$policy = self::DEFAULTS;

		$map = array(
			'enabled'            => 'server_manager_fleet_backup_enabled',
			'window_start'       => 'server_manager_fleet_backup_window_start',
			'window_minutes'     => 'server_manager_fleet_backup_window_minutes',
			'mode'               => 'server_manager_fleet_backup_mode',
			'keep_days'          => 'server_manager_fleet_backup_keep_days',
			'full_interval_days' => 'server_manager_fleet_backup_full_interval_days',
			'verify_every_days'  => 'server_manager_fleet_backup_verify_every_days',
		);
		foreach ($map as $field => $setting) {
			$value = $settings->get_setting($setting, true, true);
			if ($value !== null && $value !== '') {
				$policy[$field] = $value;
			}
		}

		return self::normalize($policy);
	}

	/**
	 * How many days of this node's backups the fleet pass keeps: the site's own
	 * window, as its last backup run reported it, never below the policy's
	 * keep_days minimum. A node that has not reported one is read at the site
	 * default, never at the minimum — the minimum is a floor, and reading it as
	 * the answer would prune a node that simply runs older code.
	 */
	public static function retention_days(array $policy, $node): int {
		$reported = (int)$node->get('mgn_backup_keep_days');
		if ($reported <= 0) {
			$reported = BackupRunner::DEFAULT_KEEP_DAYS;
		}
		return max((int)$policy['keep_days'], $reported);
	}

	/**
	 * The machine a node's backup runs on. A backup dumps the database, reads
	 * every file and uploads the lot, so the cost lands on that machine's disk,
	 * CPU and uplink; two at once on one machine slow each other and the sites
	 * it serves, and two on different machines share nothing. Container sites
	 * share their placement record (mgn_mgh_managed_host_id, the only sibling
	 * identity); any other node is a machine of its own.
	 */
	public static function machine_key($node): string {
		return self::machine_key_for((int)$node->key, (int)$node->get('mgn_mgh_managed_host_id'));
	}

	/** machine_key() from the two ids alone, for a query that reads them off the job table. */
	public static function machine_key_for(int $node_id, int $host_id): string {
		return $host_id > 0 ? 'host:' . $host_id : 'node:' . $node_id;
	}

	/**
	 * Why this node's agent cannot take a backup now, or '' when it can: it
	 * has never checked in, or not within the window after which the plane
	 * calls it silent (IncidentSourceAgentSilent, which is where that is
	 * reported). A job sent to a silent agent waits unclaimed, and would run
	 * whenever the agent came back rather than in the node's slot. A node with
	 * no agent paired is not answered here: the builder refuses it with the
	 * reason an operator can act on.
	 */
	public static function agent_unheard($node, string $now): string {
		if (trim((string)$node->get('mgn_agent_public_key')) === '') {
			return '';
		}
		$last = trim((string)$node->get('mgn_agent_last_poll'));
		if ($last === '') {
			return 'its agent has never checked in';
		}
		$last_ts = strtotime($last . ' UTC');
		$now_ts = strtotime($now . ' UTC');
		if ($last_ts === false || $now_ts === false || ($now_ts - $last_ts) >= IncidentSourceAgentSilent::SILENT_AFTER) {
			return 'its agent has not checked in since ' . $last . ' UTC';
		}
		return '';
	}

	/**
	 * A policy field that is a whole number. 0 is a choice someone typed; a
	 * blank, or one that is not a number, is the shipped default. Read as 0,
	 * the floor under a site's window would be a day, and full backups by age
	 * and verification would stop, with nobody having asked for either.
	 */
	private static function whole(array $p, string $field): int {
		return LibraryFunctions::whole_number($p[$field] ?? '', (int)self::DEFAULTS[$field]);
	}

	private static function normalize(array $p): array {
		$p['enabled']  = !in_array((string)$p['enabled'], array('', '0', 'false', 'off'), true);
		$p['frequency'] = ((string)$p['frequency'] === 'weekly') ? 'weekly' : 'daily';
		$p['mode']      = ((string)$p['mode'] === 'full') ? 'full' : 'chain';
		$p['type']      = ((string)$p['type'] === 'database') ? 'database' : 'project';
		$p['keep_days'] = max(1, self::whole($p, 'keep_days'));
		$p['full_interval_days'] = max(0, self::whole($p, 'full_interval_days'));
		$p['verify_every_days']  = max(0, self::whole($p, 'verify_every_days'));
		$p['day_of_week'] = max(0, min(6, (int)$p['day_of_week']));
		$p['window_minutes'] = max(1, self::whole($p, 'window_minutes'));
		if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)$p['window_start'])) {
			$p['window_start'] = self::DEFAULTS['window_start'];
		}
		return $p;
	}

	/**
	 * The minute of the day this node starts, derived from its slug.
	 *
	 * Stable per node and spread across the window, so a fleet does not converge
	 * on one minute and hand the bucket forty simultaneous multi-hundred-megabyte
	 * uploads. Derived rather than random because it has to be the same answer on
	 * every tick — a value that moved would make "is it due yet" meaningless.
	 *
	 * A window crossing midnight wraps: a slot past 24:00 lands in the early
	 * hours of the SAME calendar day, so a weekly policy's slot is in the small
	 * hours of its configured weekday rather than the day after. The shipped
	 * window (03:00 + 120) never wraps.
	 */
	public static function slot_minute(array $policy, string $slug): int {
		list($h, $m) = explode(':', $policy['window_start']);
		$start = ((int)$h * 60) + (int)$m;
		$offset = crc32($slug) % $policy['window_minutes'];
		return ($start + $offset) % 1440;
	}

	/**
	 * When the newest slot at or before $now_ts was, as a timestamp: today's
	 * (or the scheduled weekday's), or the one before it while that is still to
	 * come. A slot keeps its own date, so one just before midnight is still the
	 * newest just after it.
	 */
	public static function newest_slot(array $policy, string $slug, int $now_ts): int {
		$weekly = $policy['frequency'] === 'weekly';
		$days_back = $weekly ? ((int)gmdate('w', $now_ts) - (int)$policy['day_of_week'] + 7) % 7 : 0;
		$slot_ts = strtotime(gmdate('Y-m-d', $now_ts) . ' UTC') - ($days_back * 86400) + (self::slot_minute($policy, $slug) * 60);
		return $slot_ts <= $now_ts ? $slot_ts : $slot_ts - (($weekly ? 7 : 1) * 86400);
	}

	/** The slot as HH:MM UTC, for showing a person. */
	public static function slot_time(array $policy, string $slug): string {
		$minute = self::slot_minute($policy, $slug);
		return sprintf('%02d:%02d UTC', intdiv($minute, 60), $minute % 60);
	}

	/** When the next run is, in a sentence: '03:12 UTC', or 'Sunday at 03:12 UTC' on a weekly schedule. */
	public static function next_run_text(array $policy, string $slug): string {
		$time = self::slot_time($policy, $slug);
		return $policy['frequency'] === 'weekly'
			? array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday')[(int)$policy['day_of_week'] % 7] . ' at ' . $time
			: $time;
	}

	/**
	 * Whether this node is due, given its last run.
	 *
	 * "Due" means: no run has been started since the newest slot
	 * (newest_slot()), however long ago that was; a node never backed up from
	 * here is due at once. Keyed on the last job's creation rather than on its
	 * outcome — a run that failed has still been attempted, and retrying it
	 * every fifteen minutes until the next slot would hammer a node that is
	 * already unwell.
	 *
	 * One exception: the first run after the slot that FAILED is tried once more,
	 * RETRY_AFTER_SECONDS after it finished. A storage provider's "busy, try
	 * again later" outlasts the upload's own retries now and then, and without
	 * this one blip costs the node a whole day of backups. The second attempt is
	 * the last until the next slot ($earlier_job is the run before $last_job,
	 * runs that never started left out: attempt_before(); it says whether
	 * $last_job was already the retry).
	 *
	 * And a run that never started, its machine busy with another backup or a
	 * verification, is no attempt: it is tried again every BUSY_RETRY_SECONDS,
	 * until BUSY_RETRY_FOR_SECONDS after the slot (busy_retry()).
	 *
	 * @param string $now UTC 'Y-m-d H:i:s'
	 */
	public static function is_due(array $policy, string $slug, $last_job, string $now, $earlier_job = null): bool {
		$now_ts = strtotime($now . ' UTC');
		if ($now_ts === false) { return false; }

		$slot_ts = self::newest_slot($policy, $slug, $now_ts);
		if ($last_job) {
			$started = strtotime(((string)$last_job->get('mjb_create_time')) . ' UTC');
			if ($started !== false && $started >= $slot_ts) {
				return self::is_retry_due($last_job, $earlier_job, $slot_ts, $now_ts);
			}
		}

		return true;
	}

	/** Seconds after a failed run in the slot before its one retry. */
	const RETRY_AFTER_SECONDS = 3600;

	/**
	 * Whether the run since the slot failed, was the first attempt since the
	 * slot, and finished long enough ago to try once more (is_due).
	 */
	private static function is_retry_due($last_job, $earlier_job, int $slot_ts, int $now_ts): bool {
		if (self::was_busy($last_job)) {
			$again = self::busy_retry($last_job, $earlier_job, $slot_ts);
			return $again !== null && $now_ts >= $again;
		}
		if ((string)$last_job->get('mjb_status') !== 'failed') {
			return false;
		}
		if ($earlier_job) {
			$earlier = strtotime(((string)$earlier_job->get('mjb_create_time')) . ' UTC');
			if ($earlier === false || $earlier >= $slot_ts) {
				return false;   // the failed run was already the retry
			}
		}
		$done_ts = self::ended_at($last_job);
		return $done_ts !== false && $now_ts - $done_ts >= self::RETRY_AFTER_SECONDS;
	}

	/** When a run ended, or was sent when it never said, as a timestamp; false when neither is known. */
	private static function ended_at($job) {
		$done = (string)$job->get('mjb_completed_time');
		$done_ts = $done !== '' ? strtotime($done . ' UTC') : false;
		return $done_ts !== false ? $done_ts : strtotime(((string)$job->get('mjb_create_time')) . ' UTC');
	}

	/** Seconds between tries of a run whose machine was busy: a verification can hold it for hours. */
	const BUSY_RETRY_SECONDS = 1800;

	/** How long after the slot a busy machine is still tried; after that the next slot is waited for. */
	const BUSY_RETRY_FOR_SECONDS = 43200;

	/** Whether a run never started because its machine was busy with another backup or a verification. */
	public static function was_busy($job): bool {
		if (!$job || (string)$job->get('mjb_status') !== 'completed') {
			return false;
		}
		$result = $job->get('mjb_result');
		if (is_string($result)) { $result = json_decode($result, true); }
		return is_array($result) && !empty($result['busy']);
	}

	/**
	 * When a run whose machine was busy is tried again, as a timestamp, or
	 * null when the next slot is waited for: a run since the slot
	 * ($earlier_job, attempt_before()) that did not fail has satisfied it.
	 */
	private static function busy_retry($last_job, $earlier_job, int $slot_ts): ?int {
		$done_ts = self::ended_at($last_job);
		if ($done_ts === false) {
			return null;
		}
		if ($earlier_job && (string)$earlier_job->get('mjb_status') !== 'failed') {
			$earlier = strtotime(((string)$earlier_job->get('mjb_create_time')) . ' UTC');
			if ($earlier !== false && $earlier >= $slot_ts) {
				return null;
			}
		}
		$again = $done_ts + self::BUSY_RETRY_SECONDS;
		return $again - $slot_ts <= self::BUSY_RETRY_FOR_SECONDS ? $again : null;
	}

	/**
	 * Why a node's backup has not started and when it is tried again, or ''
	 * when none waits: its newest run found the machine busy, after the newest
	 * slot, and is_due() sends it again at that time. $earlier_job as in is_due().
	 */
	public static function busy_text(array $policy, string $slug, $last_job, string $now, $earlier_job = null): string {
		$now_ts = strtotime($now . ' UTC');
		if (empty($policy['enabled']) || $now_ts === false || !self::was_busy($last_job)) {
			return '';
		}
		$slot_ts = self::newest_slot($policy, $slug, $now_ts);
		$started = strtotime(((string)$last_job->get('mjb_create_time')) . ' UTC');
		$again = self::busy_retry($last_job, $earlier_job, $slot_ts);
		if ($started === false || $started < $slot_ts || $again === null
				|| !self::is_due($policy, $slug, $last_job, gmdate('Y-m-d H:i:s', $again), $earlier_job)) {
			return '';
		}
		return 'another backup or a verification was running on its machine; tried again at ' . gmdate('H:i', $again) . ' UTC';
	}

	/** busy_text() for a node, from its own runs, for its pages. */
	public static function busy_text_for($node, array $policy): string {
		$latest = ManagementJob::latestForNode((int)$node->key, 'backup_run');
		return self::was_busy($latest)
			? self::busy_text($policy, (string)$node->get('mgn_slug'), $latest, gmdate('Y-m-d H:i:s'), self::attempt_before($latest))
			: '';
	}

	/** The newest run of a node before this one that did start, or null: one that found its machine busy was no attempt. */
	public static function attempt_before($job) {
		do {
			$job = ManagementJob::latestForNode((int)$job->get('mjb_mgn_managed_node_id'), 'backup_run', (int)$job->key);
		} while ($job && self::was_busy($job));
		return $job;
	}

	/**
	 * Whether this node's newest backup is due to be verified restorable.
	 *
	 * Due when the policy asks for verification at all (verify_every_days > 0),
	 * the node has a successful backup from here, and either
	 *
	 *   - no verify has ever been attempted, or
	 *   - the last attempt is older than verify_every_days and a successful
	 *     backup has been taken since it.
	 *
	 * "Attempted" is the word: the last verify is the LATER of the node's
	 * verify stamp and the creation of its newest verify_backup job, whatever
	 * became of that job. A verify that failed on the node comes back as a
	 * failed job, and a failed job is never folded into the node's columns, so
	 * the stamp alone would say "never verified" and re-dispatch the whole
	 * download every tick until one passed. Keyed on the attempt, as is_due()
	 * is for backups, a failing verify runs once per interval and is surfaced
	 * as a problem by the health check in between. A pending or running job
	 * counts the same way, so the rule never asks for a second verify beside
	 * the first.
	 *
	 * No settling wait after the first backup: the stamp a backup leaves is
	 * written from the node's own completed result, so the upload it names has
	 * landed. The busy check in the pass keeps a verify off a chain a backup is
	 * still extending.
	 *
	 * Reads the node's plane-side stamps and the one job row the pass already
	 * holds, so it costs nothing per tick.
	 *
	 * @param string $now UTC 'Y-m-d H:i:s'
	 * @param object|null $last_verify_job the node's newest verify_backup job, any status
	 */
	public static function is_verify_due(array $policy, $node, string $now, $last_verify_job = null): bool {
		$every = (int)($policy['verify_every_days'] ?? 0);
		if ($every <= 0) {
			return false;
		}
		$now_ts = strtotime($now . ' UTC');
		if ($now_ts === false) { return false; }

		if ((string)$node->get('mgn_last_backup_outcome') !== 'success') {
			return false;
		}
		$last_backup = trim((string)$node->get('mgn_last_backup_time'));
		$backup_ts = ($last_backup !== '') ? strtotime($last_backup . ' UTC') : false;
		if ($backup_ts === false) {
			return false;
		}

		$verify_ts = self::last_verify_attempt($node, $last_verify_job);
		if ($verify_ts === false) {
			return true;    // never attempted, and there is a backup to prove
		}
		if ($backup_ts <= $verify_ts) {
			return false;   // nothing newer than what was last verified
		}
		// The recovery key changed since the last verify was sent: the backups
		// after it seal to a new key, so the first of them is proved at once.
		$at_verify = trim((string)$node->get('mgn_backup_verify_recovery_fpr'));
		$now_fpr = trim((string)$node->get('mgn_backup_recovery_fpr'));
		if ($at_verify !== '' && $now_fpr !== '' && !hash_equals($at_verify, $now_fpr)) {
			return true;
		}
		return ($now_ts - $verify_ts) >= ($every * 86400);
	}

	/**
	 * Record, as a verify of this node is sent, the recovery key it is sent
	 * under: is_verify_due() verifies the first backup after that key changes.
	 */
	public static function note_verify_sent($node): void {
		$node->set('mgn_backup_verify_recovery_fpr', trim((string)$node->get('mgn_backup_recovery_fpr')) ?: null);
		$node->save();
	}

	/**
	 * When a verify of this node was last attempted: the later of the node's
	 * verify stamp and the newest verify_backup job's creation. False when
	 * neither exists.
	 *
	 * @return int|false
	 */
	public static function last_verify_attempt($node, $last_verify_job = null) {
		$last_verify = trim((string)$node->get('mgn_backup_verify_time'));
		$stamp_ts = ($last_verify !== '') ? strtotime($last_verify . ' UTC') : false;
		$job_ts = false;
		if ($last_verify_job) {
			$created = trim((string)$last_verify_job->get('mjb_create_time'));
			$job_ts = ($created !== '') ? strtotime($created . ' UTC') : false;
		}
		if ($stamp_ts === false) { return $job_ts; }
		if ($job_ts === false) { return $stamp_ts; }
		return max($stamp_ts, $job_ts);
	}
}
