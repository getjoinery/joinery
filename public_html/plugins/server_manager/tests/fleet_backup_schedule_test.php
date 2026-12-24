<?php
/** @joinery-test
 * name: fleet_backup_schedule
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * When this management node backs each node up, and what it prunes.
 *
 * Both halves are decisions that cannot be un-made. A due-calculation that
 * drifts either backs a node up every fifteen minutes or never; a retention pass
 * that groups objects wrongly deletes a chain's full out from under its
 * incrementals, which is not a smaller backup but no backup — and it looks like
 * a restore point right up until someone needs it.
 *
 * Both are pure, so both are asserted directly rather than inferred from a run.
 * So are two more decisions about the same listing: which backup the scheduled
 * verify opens, and what the storage check says of each backup.
 *
 * @version 1.1 - a standalone backup is held against its key file, and may be the one the scheduled verify opens
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupPolicy.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupRetention.php'));

// The health cases below are about the node: the task that sends the runs is on.
FleetBackupPolicy::assume_task_state('on');

/** A stand-in for a job row: is_due asks it when it was created and, for a retry, how it ended. */
class FbsJob {
	private $fields;
	public function __construct($created, $status = 'completed', $completed = null, $result = null) {
		$this->fields = array('mjb_create_time' => $created, 'mjb_status' => $status, 'mjb_completed_time' => $completed, 'mjb_result' => $result);
	}
	public function get($field) { return $this->fields[$field] ?? null; }
}

/** A stand-in for a node row: the policy readers only ever ask it for the policy. */
class FbsNode {
	private $policy;
	public function __construct($policy) { $this->policy = $policy; }
	public function get($field) { return ($field === 'mgn_backup_policy') ? $this->policy : null; }
}

/** A stand-in with arbitrary fields, for the health check. */
class FbsHealthNode {
	private $fields;
	public function __construct(array $fields) { $this->fields = $fields; }
	public function get($field) { return $this->fields[$field] ?? null; }
}

$policy = array_merge(FleetBackupPolicy::DEFAULTS, array(
	'window_start' => '03:00', 'window_minutes' => 120, 'frequency' => 'daily'));

// ── Spread ──────────────────────────────────────────────────────────────────
section('Nodes are spread across the window, not stacked on its first minute');

$slots = array();
foreach (array('alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel') as $slug) {
	$slots[$slug] = FleetBackupPolicy::slot_minute($policy, $slug);
}

$start = 3 * 60;
$all_in_window = true;
foreach ($slots as $slug => $minute) {
	if ($minute < $start || $minute >= $start + 120) { $all_in_window = false; }
}
check($all_in_window, 'every node lands inside the configured window', implode(',', $slots));
check(count(array_unique($slots)) > 1,
	'and they do not all get the same minute', implode(',', $slots));

// Stable, because "is it due yet" is meaningless against a value that moves.
check(FleetBackupPolicy::slot_minute($policy, 'alpha') === $slots['alpha'],
	'a node\'s slot is the same answer every time it is asked');

check(strpos(FleetBackupPolicy::slot_time($policy, 'alpha'), 'UTC') !== false,
	'the slot reads as a UTC time for a person', FleetBackupPolicy::slot_time($policy, 'alpha'));

// A window crossing midnight must still produce a real minute of the day.
$wrap = array_merge($policy, array('window_start' => '23:30', 'window_minutes' => 120));
$m = FleetBackupPolicy::slot_minute($wrap, 'alpha');
check($m >= 0 && $m < 1440, 'a window crossing midnight still yields a valid minute', (string)$m);

// ── Due ─────────────────────────────────────────────────────────────────────
section('Due means the slot has passed and nothing has run since');

$slot   = FleetBackupPolicy::slot_minute($policy, 'alpha');
$day    = '2026-08-06';
$before = gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') + (($slot - 5) * 60));
$after  = gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') + (($slot + 5) * 60));

$ran_last_night = new FbsJob(gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') - 86400 + ($slot * 60) + 60));
check(!FleetBackupPolicy::is_due($policy, 'alpha', $ran_last_night, $before),
	'before the slot, with a run in yesterday\'s, not due');
check(FleetBackupPolicy::is_due($policy, 'alpha', null, $before),
	'a node never backed up is due at once');
check(FleetBackupPolicy::is_due($policy, 'alpha', null, $after),
	'after the slot with no run today, due');

$ran_today = new FbsJob(gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') + ($slot * 60) + 60));
check(!FleetBackupPolicy::is_due($policy, 'alpha', $ran_today, $after),
	'a run started after the slot means not due again today');

$ran_yesterday = new FbsJob(gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') - 3600));
check(FleetBackupPolicy::is_due($policy, 'alpha', $ran_yesterday, $after),
	'yesterday\'s run does not satisfy today\'s slot');

// A failed run in the slot is tried once more, an hour after it finished, and
// never again until the next slot: a provider's "try again later" should not
// cost a day, and a node that is unwell should not be hammered.
$slot_ts   = strtotime($day . ' UTC') + ($slot * 60);
$at        = function ($minutes) use ($slot_ts) { return gmdate('Y-m-d H:i:s', $slot_ts + ($minutes * 60)); };
$failed    = new FbsJob($at(1), 'failed', $at(2));
check(!FleetBackupPolicy::is_due($policy, 'alpha', $failed, $at(30), $ran_yesterday),
	'a failed run in the slot is not retried within the hour');
check(FleetBackupPolicy::is_due($policy, 'alpha', $failed, $at(63), $ran_yesterday),
	'an hour after it finished, a failed run in the slot is tried once more');
check(FleetBackupPolicy::is_due($policy, 'alpha', $failed, $at(63), null),
	'the same with no run before it at all');
$retry_failed = new FbsJob($at(64), 'failed', $at(65));
check(!FleetBackupPolicy::is_due($policy, 'alpha', $retry_failed, $at(300), $failed),
	'a failed retry is the last attempt until the next slot');
check(!FleetBackupPolicy::is_due($policy, 'alpha', $ran_today, $at(300), $ran_yesterday),
	'a run in the slot that worked is not run again');
$failed_no_end = new FbsJob($at(1), 'failed', null);
check(FleetBackupPolicy::is_due($policy, 'alpha', $failed_no_end, $at(62), $ran_yesterday),
	'a failed run with no finish time counts from when it was made');

// A run that found the machine busy with the site's own backup or a
// verification never started, so it did not fill the slot. It is sent again,
// spaced so that a long verification does not fill the job table.
$was_busy = function ($from) use ($at) {
	return new FbsJob($at($from), 'completed', $at($from + 1), json_encode(array('backup_status' => 'skipped', 'busy' => true)));
};
$not_set_up = new FbsJob($at(1), 'completed', $at(2), json_encode(array('backup_status' => 'skipped')));
check(!FleetBackupPolicy::is_due($policy, 'alpha', $was_busy(1), $at(10), $ran_yesterday),
	'a run whose machine was busy is not sent again at once');
check(FleetBackupPolicy::is_due($policy, 'alpha', $was_busy(1), $at(32), $ran_yesterday)
	&& FleetBackupPolicy::is_due($policy, 'alpha', $was_busy(1), $at(32), null),
	'half an hour later it is, in the same slot');
check(!FleetBackupPolicy::is_due($policy, 'alpha', $not_set_up, $at(300), $ran_yesterday),
	'a run skipped for any other reason waits for the next slot');
$sent = 0;
$last = $was_busy(1);
for ($m = 2; $m <= 1200; $m++) {
	if (FleetBackupPolicy::is_due($policy, 'alpha', $last, $at($m), $ran_yesterday)) { $sent++; $last = $was_busy($m); $latest_try = $m; }
}
check($sent >= 20 && $sent <= 24 && $latest_try <= 720, 'behind a verification that never ends it is sent every half hour for half a day, then no more',
	$sent . ' tries, the last ' . $latest_try . ' minutes after the slot');
check(!FleetBackupPolicy::is_due($policy, 'alpha', $was_busy(200), $at(300), $ran_today),
	'a run by hand that found the machine busy does not send a second backup on a night that has one');
check(FleetBackupPolicy::is_due($policy, 'alpha', $was_busy(64), $at(100), $failed),
	'the retry of a failed run is tried again when its machine was busy');
check(FleetBackupPolicy::busy_text($policy, 'alpha', $was_busy(1), $at(10), $ran_yesterday)
		=== 'another backup or a verification was running on its machine; tried again at ' . substr($at(32), 11, 5) . ' UTC',
	'meanwhile a person is told it waits and when it is tried again', FleetBackupPolicy::busy_text($policy, 'alpha', $was_busy(1), $at(10), $ran_yesterday));
check(FleetBackupPolicy::busy_text($policy, 'alpha', $was_busy(200), $at(210), $ran_today) === ''
	&& FleetBackupPolicy::busy_text($policy, 'alpha', $not_set_up, $at(10)) === ''
	&& FleetBackupPolicy::busy_text($policy, 'alpha', $was_busy(715), $at(730)) === ''
	&& FleetBackupPolicy::busy_text(array_merge($policy, array('enabled' => false)), 'alpha', $was_busy(1), $at(10)) === '',
	'and nothing when no backup waits');
// A weekly node's machine found busy by a run made by hand, on another day
// than its own.
$slot_day = (int)gmdate('w', strtotime($at(1) . ' UTC'));
$on_day  = array_merge($policy, array('frequency' => 'weekly', 'day_of_week' => $slot_day));
$off_day = array_merge($policy, array('frequency' => 'weekly', 'day_of_week' => ($slot_day + 1) % 7));
check(FleetBackupPolicy::busy_text($on_day, 'alpha', $was_busy(1), $at(10)) === FleetBackupPolicy::busy_text($policy, 'alpha', $was_busy(1), $at(10))
	&& FleetBackupPolicy::busy_text($on_day, 'alpha', $was_busy(1), $at(10)) !== '',
	'a weekly node is told the same on its own day');
$on_its_day = new FbsJob($at(-6 * 1440 + 1));   // the run of the off day's own slot, six days before
check(!FleetBackupPolicy::is_due($off_day, 'alpha', $was_busy(1), $at(32), $on_its_day)
	&& FleetBackupPolicy::busy_text($off_day, 'alpha', $was_busy(1), $at(10), $on_its_day) === '',
	'and is promised no try when this week has its backup', FleetBackupPolicy::busy_text($off_day, 'alpha', $was_busy(1), $at(10), $on_its_day));
check(!FleetBackupPolicy::is_due($off_day, 'alpha', $on_its_day, $at(32)),
	'a weekly node backed up on its day waits for that day again');
check(FleetBackupPolicy::is_due($off_day, 'alpha', new FbsJob($at(-7 * 1440)), $at(32)),
	'one whose day went by with no run is due on the days after it');

// ── Around midnight ─────────────────────────────────────────────────────────
section('A slot belongs to its own date, whatever the clock says when it is looked at');

// The window's only minute is 23:58 UTC; the nodes are looked at every quarter
// of an hour, so the first look after it is on the next day.
$late  = array_merge($policy, array('window_start' => '23:58', 'window_minutes' => 1));
$monday_run = new FbsJob('2026-09-14 00:00:10');   // Sunday's slot, filled at Monday's first look
check(!FleetBackupPolicy::is_due($late, 'alpha', $monday_run, '2026-09-14 23:45:00'), 'before the slot, last night\'s run counts');
check(FleetBackupPolicy::is_due($late, 'alpha', $monday_run, '2026-09-15 00:00:10'),
	'two minutes after the slot, past midnight, the night\'s backup is due');
$tuesday_run = new FbsJob('2026-09-15 00:00:10', 'failed', '2026-09-15 00:01:00');
check(!FleetBackupPolicy::is_due($late, 'alpha', $tuesday_run, '2026-09-15 00:30:00', $monday_run)
	&& FleetBackupPolicy::is_due($late, 'alpha', $tuesday_run, '2026-09-15 01:15:00', $monday_run),
	'a failed one is tried once more an hour later, on the same slot');
$before_midnight = new FbsJob('2026-09-14 23:58:30', 'failed', '2026-09-14 23:59:00');
check(FleetBackupPolicy::is_due($late, 'alpha', $before_midnight, '2026-09-15 01:15:00', $monday_run),
	'and so is one that failed before midnight');
$late_busy = new FbsJob('2026-09-14 23:58:30', 'completed', '2026-09-14 23:59:00', json_encode(array('backup_status' => 'skipped', 'busy' => true)));
check(FleetBackupPolicy::busy_text($late, 'alpha', $late_busy, '2026-09-14 23:59:30', $monday_run)
		=== 'another backup or a verification was running on its machine; tried again at 00:29 UTC'
	&& FleetBackupPolicy::is_due($late, 'alpha', $late_busy, '2026-09-15 00:30:00', $monday_run),
	'a busy machine is tried again past midnight, and a person is told so', FleetBackupPolicy::busy_text($late, 'alpha', $late_busy, '2026-09-14 23:59:30', $monday_run));
$late_weekly = array_merge($late, array('frequency' => 'weekly', 'day_of_week' => 1));   // Mondays
check(FleetBackupPolicy::is_due($late_weekly, 'alpha', new FbsJob('2026-09-08 00:00:10'), '2026-09-15 00:00:10')
	&& !FleetBackupPolicy::is_due($late_weekly, 'alpha', new FbsJob('2026-09-15 00:00:10'), '2026-09-15 00:15:00'),
	'a weekly one due on Monday just before midnight runs on Tuesday, once');
$before_slot = gmdate('Y-m-d H:i:s', strtotime('2026-09-14 00:00:00 UTC') + (FleetBackupPolicy::slot_minute($late_weekly, 'alpha') - 5) * 60);
check(!FleetBackupPolicy::is_due($late_weekly, 'alpha', new FbsJob('2026-09-08 00:00:10'), $before_slot),
	'and five minutes before its hour on its own day it is not due yet: last week\'s run stands', $before_slot);

// ── Policy resolution ───────────────────────────────────────────────────────
section('A node with no policy of its own is backed up anyway');

$defaults = FleetBackupPolicy::fleet_defaults();
check($defaults['enabled'] === true,
	'the fleet default is ENABLED — a node nobody decided about must not fall through');
check($defaults['mode'] === 'chain' || $defaults['mode'] === 'full',
	'and mode always resolves to something real', $defaults['mode']);
check($defaults['keep_days'] >= 1, 'retention never resolves to zero days', (string)$defaults['keep_days']);

// ── Who waits for whom ──────────────────────────────────────────────────────
section('One machine takes one backup at a time; separate machines wait for nobody');

/** A stand-in node with a key, for the machine and agent rules. */
class FbsKeyedNode extends FbsHealthNode {
	public $key;
	public function __construct($key, array $fields) { parent::__construct($fields); $this->key = $key; }
}

$sibling_a = new FbsKeyedNode(11, array('mgn_mgh_managed_host_id' => 4));
$sibling_b = new FbsKeyedNode(12, array('mgn_mgh_managed_host_id' => 4));
$alone_a   = new FbsKeyedNode(13, array());
$alone_b   = new FbsKeyedNode(14, array('mgn_mgh_managed_host_id' => 0));
check(FleetBackupPolicy::machine_key($sibling_a) === FleetBackupPolicy::machine_key($sibling_b),
	'two container sites on one host are one machine', FleetBackupPolicy::machine_key($sibling_a));
check(FleetBackupPolicy::machine_key($alone_a) !== FleetBackupPolicy::machine_key($alone_b),
	'two nodes without a host record are two machines');
check(FleetBackupPolicy::machine_key($alone_a) !== FleetBackupPolicy::machine_key($sibling_a),
	'a machine of its own never waits on a host\'s containers');
check(FleetBackupPolicy::machine_key_for(12, 4) === FleetBackupPolicy::machine_key($sibling_b)
	&& FleetBackupPolicy::machine_key_for(13, 0) === FleetBackupPolicy::machine_key($alone_a),
	'the key read off the job table is the key read off the node');
check(!array_key_exists('server_manager_fleet_backup_max_concurrent', array_column(
		(array)(json_decode(file_get_contents(PathHelper::getIncludePath('plugins/server_manager/plugin.json')), true)['settings'] ?? array()),
		'default', 'name')),
	'no fleet-wide cap is declared: a job no agent claims can never hold the fleet back');

$run_src = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/tasks/FleetBackupRun.php'));
check(preg_match('/function busy_machines\(\).*?mjb_status = \'running\'/s', $run_src) === 1,
	'only claimed work occupies a machine: a pending job uses nothing on it');

section('A node whose agent is not checking in is not sent a backup');

$anow = '2026-09-13 12:00:00';
$agent = function (array $extra) { return new FbsKeyedNode(20, array_merge(array('mgn_agent_public_key' => 'AAAA'), $extra)); };
check(FleetBackupPolicy::agent_unheard($agent(array('mgn_agent_last_poll' => '2026-09-13 11:59:50')), $anow) === '',
	'checked in seconds ago: sent');
check(FleetBackupPolicy::agent_unheard($agent(array('mgn_agent_last_poll' => '2026-09-13 10:01:00')), $anow) === '',
	'checked in just under two hours ago: sent');
check(FleetBackupPolicy::agent_unheard($agent(array('mgn_agent_last_poll' => '2026-09-13 10:00:00')), $anow)
		=== 'its agent has not checked in since 2026-09-13 10:00:00 UTC',
	'two hours silent, the line the silent-agent incident opens at: skipped and named');
check(FleetBackupPolicy::agent_unheard($agent(array()), $anow) === 'its agent has never checked in',
	'paired but never checked in (a test fixture, a box still joining): skipped');
check(FleetBackupPolicy::agent_unheard(new FbsKeyedNode(21, array()), $anow) === '',
	'no agent paired: left to the builder, which names the fix');

// ── Whose window decides ───────────────────────────────────────────────────
section('The site\'s window decides, never below the minimum');

$floor = array_merge(FleetBackupPolicy::DEFAULTS, array('keep_days' => 7));
check(FleetBackupPolicy::DEFAULTS['keep_days'] === 7, 'the shipped minimum is 7 days');
check(FleetBackupPolicy::retention_days($floor, new FbsHealthNode(array('mgn_backup_keep_days' => 45))) === 45,
	'a site asking for 45 days gets 45');
check(FleetBackupPolicy::retention_days($floor, new FbsHealthNode(array('mgn_backup_keep_days' => 2))) === 7,
	'a site asking for 2 days is raised to the minimum — an intruder cannot shorten it to erase history');
check(FleetBackupPolicy::retention_days($floor, new FbsHealthNode(array())) === BackupRunner::DEFAULT_KEEP_DAYS,
	'a site that has not reported a window is read at the site default, not the minimum');
check(FleetBackupPolicy::retention_days(array_merge($floor, array('keep_days' => 60)),
		new FbsHealthNode(array('mgn_backup_keep_days' => 45))) === 60,
	'a minimum above the site\'s window wins');

// ── The three stored positions ──────────────────────────────────────────────
section('A node\'s stored policy is one of three positions');

check(FleetBackupPolicy::stored_mode(new FbsNode(null)) === 'default',
	'nothing stored means the node follows the fleet default');
check(FleetBackupPolicy::stored_mode(new FbsNode('')) === 'default',
	'and so does an empty string from an older row');
check(FleetBackupPolicy::stored_mode(new FbsNode(array('enabled' => false))) === 'off',
	'a stored enabled=false is OFF — somebody\'s decision, kept as one');
check(FleetBackupPolicy::stored_mode(new FbsNode(json_encode(array_merge(
		FleetBackupPolicy::DEFAULTS, array('keep_days' => 9))))) === 'custom',
	'a stored schedule of its own is custom, whether it arrives decoded or as json');

$off = FleetBackupPolicy::for_node(new FbsNode(json_encode(array('enabled' => false))));
check($off['enabled'] === false,
	'and for_node honours the stored OFF over the enabled fleet default');

section('A posted custom schedule normalizes to a full, valid policy');

$p = FleetBackupPolicy::from_form(array('policy_schedule' => '3',
	'policy_window_start' => '04:30', 'policy_window_minutes' => '60',
	'policy_mode' => 'full', 'policy_keep_days' => '6', 'policy_full_interval_days' => '14'));
check($p['enabled'] === true && $p['frequency'] === 'weekly' && $p['day_of_week'] === 3,
	'one schedule field carries both frequency and weekday — they are one decision');
check($p['window_start'] === '04:30' && $p['window_minutes'] === 60
	&& $p['mode'] === 'full' && $p['keep_days'] === 6 && $p['full_interval_days'] === 14,
	'every field the operator saw and saved is stored as chosen');

$p = FleetBackupPolicy::from_form(array('policy_schedule' => 'daily',
	'policy_window_start' => 'garbage', 'policy_keep_days' => '0'));
check($p['frequency'] === 'daily', 'daily is daily');
check($p['window_start'] === FleetBackupPolicy::DEFAULTS['window_start'],
	'an unparseable window start falls back to the shipped default', $p['window_start']);
check($p['keep_days'] === 1, 'retention never normalizes to zero days', (string)$p['keep_days']);

$shipped = array('window_minutes' => 120, 'keep_days' => 7, 'full_interval_days' => 7, 'verify_every_days' => 7);
foreach (array('a cleared box' => '', 'a word' => 'weekly', 'a number with words' => '7 days', 'a number below zero' => '-1', 'a fraction' => '.5') as $what => $typed) {
	$p = FleetBackupPolicy::from_form(array('policy_schedule' => 'daily', 'policy_window_minutes' => $typed, 'policy_keep_days' => $typed,
		'policy_full_interval_days' => $typed, 'policy_verify_every_days' => $typed));
	check(array_intersect_key($p, $shipped) == $shipped, $what . ' is the shipped number, never one day or never', json_encode($p));
}
$p = FleetBackupPolicy::for_node(new FbsNode(json_encode(array('keep_days' => '', 'verify_every_days' => 'weekly', 'full_interval_days' => 0))));
check($p['keep_days'] === 7 && $p['verify_every_days'] === 7 && $p['full_interval_days'] === 0,
	'a schedule already stored is read by the same rule, and a 0 someone chose stays 0', json_encode($p));
$p = FleetBackupPolicy::for_node(new FbsNode(json_encode(array('keep_days' => '-1', 'verify_every_days' => -1, 'full_interval_days' => 0.5))));
check($p['keep_days'] === 7 && $p['verify_every_days'] === 7 && $p['full_interval_days'] === 7,
	'a stored number below zero or with a fraction is no number of days either, not never', json_encode($p));

// ── Retention grouping ──────────────────────────────────────────────────────
section('A chain is one restore point, kept or deleted whole');

$base = 'joinery-backups/demo/manager/';
$objects = array();
foreach (array('chain-20260801_000000', 'chain-20260802_000000', 'chain-20260803_000000') as $chain) {
	$objects[] = array('key' => $base . $chain . '/manifest.json');
	$objects[] = array('key' => $base . $chain . '/files-0000.tar.gz.enc');
	$objects[] = array('key' => $base . $chain . '/db-0000.sql.gz.enc');
	$objects[] = array('key' => $base . $chain . '/files-0001.tar.gz.enc');
}

$groups = FleetBackupRetention::group($objects, $base);
check(count($groups) === 3, 'three chains are three restore points', (string)count($groups));

$names = array_keys($groups);
check($names[0] === 'chain-20260803_000000',
	'newest first, so keeping the first N keeps the newest', $names[0]);
check(count($groups['chain-20260801_000000']['keys']) === 4,
	'a chain carries every object it owns into one group',
	(string)count($groups['chain-20260801_000000']['keys']));

section('A standalone archive travels with its envelope');

$objects = array(
	array('key' => $base . 'demo-20260801_000000.tar.gz.enc'),
	array('key' => $base . 'demo-20260801_000000.tar.gz.enc.keys.json'),
	array('key' => $base . 'demo-20260802_000000.tar.gz.enc'),
	array('key' => $base . 'demo-20260802_000000.tar.gz.enc.keys.json'),
);
$groups = FleetBackupRetention::group($objects, $base);
check(count($groups) === 2, 'two archives are two restore points', (string)count($groups));
foreach ($groups as $name => $group) {
	check(count($group['keys']) === 2,
		$name . ' keeps its envelope with it — an archive without one is noise',
		(string)count($group['keys']));
}

section('Restore points order by age, never by family');

// Chains are chain-<stamp>; standalone archives are <slug>-<stamp>. A shelf
// holds both after a mode switch, and a name sort would order it by prefix —
// old fulls hogging the keep slots forever while newer chains get pruned.
$objects = array(
	array('key' => $base . 'zzz-20260801_000000.tar.gz.enc'),
	array('key' => $base . 'zzz-20260801_000000.tar.gz.enc.keys.json'),
	array('key' => $base . 'chain-20260803_000000/manifest.json'),
	array('key' => $base . 'aaa-20260804_000000.tar.gz.enc'),
	array('key' => $base . 'chain-20260802_000000/manifest.json'),
);
$names = array_keys(FleetBackupRetention::group($objects, $base));
check($names === array(
		'aaa-20260804_000000.tar.gz.enc',
		'chain-20260803_000000',
		'chain-20260802_000000',
		'zzz-20260801_000000.tar.gz.enc',
	),
	'a mixed shelf sorts newest first by timestamp, whatever each name starts with',
	implode(' > ', $names));

section('Nothing outside this node\'s own backup storage is ever grouped');

$groups = FleetBackupRetention::group(array(
	array('key' => $base . 'chain-20260801_000000/manifest.json'),
	array('key' => 'joinery-backups/demo/site/chain-20260801_000000/manifest.json'),
	array('key' => 'joinery-backups/othernode/manager/chain-20260801_000000/manifest.json'),
), $base);
check(count($groups) === 1,
	'the site profile\'s backup storage and another node\'s backup storage are both out of scope',
	(string)count($groups));

// ── The bucket's testimony ──────────────────────────────────────────────────
section('The listing says when something last actually landed');

check(FleetBackupRetention::newest_object_time(array()) === '',
	'an empty backup storage has no newest write');

// Write time, not name stamp: a chain directory keeps its start stamp for its
// whole life, but every run that extends it writes new objects.
$when = FleetBackupRetention::newest_object_time(array(
	array('key' => 'a', 'last_modified' => '2026-08-01T03:10:00.000Z'),
	array('key' => 'b', 'last_modified' => '2026-08-05T03:12:30.000Z'),
	array('key' => 'c', 'last_modified' => '2026-08-03T03:11:00.000Z'),
));
check($when === '2026-08-05 03:12:30',
	'the newest write wins, as a UTC timestamp', $when);

section('A node claiming success while nothing lands is caught');

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeMonitorHealth.php'));

$now = time();
$run = gmdate('Y-m-d H:i:s', $now - 7200);   // claimed successful run, 2h ago

$health_node = function (array $extra) use ($run) {
	return new FbsHealthNode(array_merge(array(
		'mgn_last_backup_time'    => $run,
		'mgn_last_backup_outcome' => 'success',
		'mgn_slug'                => 'demo',
	), $extra));
};

// Honest node: backup storage was listed after the run and holds a write from it.
$h = NodeMonitorHealth::fleet_backup_health($health_node(array(
	'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600),
	'mgn_backup_shelf_newest_time'  => gmdate('Y-m-d H:i:s', $now - 7000),
)), $policy);
check(!$h['is_problem'], 'a run that landed is healthy', $h['label']);

// The lie: success reported, shelf listed since, nothing arrived.
$h = NodeMonitorHealth::fleet_backup_health($health_node(array(
	'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600),
	'mgn_backup_shelf_newest_time'  => gmdate('Y-m-d H:i:s', $now - 200000),
)), $policy);
check($h['is_problem'] && $h['label'] === 'Backups are not landing',
	'a claimed success with no new object in backup storage is a problem', $h['label']);

$h = NodeMonitorHealth::fleet_backup_health($health_node(array(
	'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600),
	'mgn_backup_shelf_newest_time'  => null,
)), $policy);
check($h['is_problem'] && $h['label'] === 'Backups are not landing',
	'an empty backup storage listed after a claimed success is the same lie', $h['label']);

// No listing since the run: no verdict either way. The check only ever speaks
// from evidence gathered AFTER the claim it is judging.
$h = NodeMonitorHealth::fleet_backup_health($health_node(array(
	'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 90000),
	'mgn_backup_shelf_newest_time'  => null,
)), $policy);
check(!$h['is_problem'],
	'a shelf not listed since the claimed run casts no verdict', $h['label']);

section('A schedule is not carried out while the Fleet Backups task is paused or off');

$fresh = $health_node(array(
	'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600),
	'mgn_backup_shelf_newest_time'  => gmdate('Y-m-d H:i:s', $now - 7000),
));
FleetBackupPolicy::assume_task_state('off');
$h = NodeMonitorHealth::fleet_backup_health($fresh, $policy);
check($h['is_problem'] && $h['kind'] === 'stopped' && $h['reason'] === NodeMonitorHealth::TASK_OFF,
	'task never activated: a node backed up an hour ago reads as stopped at once', json_encode($h));
check(strpos($h['label'], 'Fleet Backups task is switched off here') !== false && strpos($h['detail'], 'Activate it under Admin > System > Scheduled Tasks') !== false,
	'and the words name the task and where it is activated', $h['label'] . ' | ' . $h['detail']);
FleetBackupPolicy::assume_task_state('paused');
$h = NodeMonitorHealth::fleet_backup_health($fresh, $policy);
check($h['is_problem'] && $h['kind'] === 'stopped' && strpos($h['label'], 'is paused here') !== false && strpos($h['detail'], 'Resume it') !== false,
	'task paused: stopped, and the words say resume', $h['label'] . ' | ' . $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_last_backup_outcome' => 'failed')), $policy);
check(strpos($h['detail'], 'No recent backup of this node from here has worked') !== false && strpos($h['detail'], ' ago') === false,
	'a failed last run is not given as a backup', $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600))), $policy);
check(strpos($h['detail'], 'No recent backup of this node from here has worked') !== false && strpos($h['detail'], ' ago') === false,
	'nor is a reported success that never reached storage', $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($fresh, $policy);
check(strpos($h['detail'], 'that worked was 2 hr ago') !== false, 'a success that landed is', $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_last_backup_time' => null, 'mgn_last_backup_outcome' => null)), $policy);
check(strpos($h['detail'], 'never been backed up from here') !== false, 'a node never backed up says so in the same verdict', $h['detail']);
FleetBackupPolicy::assume_task_state('on');
$h = NodeMonitorHealth::fleet_backup_health($fresh, $policy);
check(!$h['is_problem'], 'task on: the same node is healthy', $h['label']);
$task_json = json_decode(file_get_contents(PathHelper::getIncludePath('plugins/server_manager/tasks/FleetBackupRun.json')), true);
check(!empty($task_json['activate_on_install']), 'the task is switched on when Server Manager is installed, as the enabled fleet default expects');

section('One missed night is not a stopped node while the next run is under way (dev.getjoinery.com, 2026-12-03)');

$daily = array_merge($policy, array('frequency' => 'daily'));
$overdue = function (int $age) use ($now) {
	return new FbsHealthNode(array(
		'mgn_last_backup_time'    => gmdate('Y-m-d H:i:s', $now - $age),
		'mgn_last_backup_outcome' => 'success',
		'mgn_slug'                => 'demo',
	));
};
$h = NodeMonitorHealth::fleet_backup_health($overdue(2 * 86400 + 240), $daily);
check($h['label'] !== 'Backups have stopped' && $h['kind'] !== 'stopped',
	'two days and four minutes after the last success, the next run may still be going', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($overdue(2 * 86400 + NodeMonitorHealth::RUN_GRACE_SECONDS + 60), $daily);
check($h['is_problem'] && $h['label'] === 'Backups have stopped' && $h['kind'] === 'stopped',
	'past the time that run has to finish, backups have stopped', $h['label']);

section('Backups that became possible again are waited for, not alarmed');

$resumed = function (int $ago, array $extra) use ($now, $health_node) {
	return $health_node(array_merge(array('mgn_backups_resumed_time' => gmdate('Y-m-d H:i:s', $now - $ago),
		'mgn_last_backup_time' => gmdate('Y-m-d H:i:s', $now - 90 * 86400)), $extra));
};
$pruned = array('mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 3600), 'mgn_backup_shelf_newest_time' => null);
$h = NodeMonitorHealth::fleet_backup_health($resumed(600, $pruned), $daily);
check(!$h['is_problem'] && $h['kind'] === 'ok' && strpos($h['detail'], 'The next run starts as soon as the node is free') !== false,
	'a site back after its backups were pruned is told its next run comes at once', $h['label'] . ' | ' . $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(3 * 86400, array()), $daily);
check($h['is_problem'] && $h['label'] === 'Backups have stopped', 'three days on with no run, it has stopped', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(600, array('mgn_last_backup_outcome' => 'failed')), $daily);
check($h['is_problem'] && $h['kind'] === 'failed', 'a last run that failed is still said', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(86400, array_merge($pruned, array('mgn_last_backup_time' => gmdate('Y-m-d H:i:s', $now - 7200)))), $daily);
check($h['is_problem'] && ($h['reason'] ?? '') === NodeMonitorHealth::NOT_LANDING, 'a run since then that never landed is still caught', $h['label']);
$first = array('mgn_last_backup_time' => null, 'mgn_last_backup_outcome' => null, 'mgn_create_time' => gmdate('Y-m-d H:i:s', $now - 9 * 86400));
$h = NodeMonitorHealth::fleet_backup_health($resumed(600, $first), $daily);
check(!$h['is_problem'] && $h['label'] === 'No backup yet', 'a buyer who sets the recovery key on day nine waits for the first run', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(3 * 86400, $first), $daily);
check($h['is_problem'] && $h['label'] === 'Never backed up', 'and three days later it was never backed up', $h['label']);
$weekly = array_merge($policy, array('frequency' => 'weekly', 'day_of_week' => 2));
$h = NodeMonitorHealth::fleet_backup_health($resumed(3 * 86400, $first), $weekly);
check(!$h['is_problem'] && strpos($h['detail'], 'scheduled for Tuesday at ') !== false, 'a weekly node\'s later runs name their day', $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_create_time' => gmdate('Y-m-d H:i:s', $now - 3 * 86400)) + $first), $weekly);
check(!$h['is_problem'], 'so does a new weekly node', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(10 * 86400, array('mgn_create_time' => gmdate('Y-m-d H:i:s', $now - 30 * 86400)) + $first), $weekly);
check($h['is_problem'] && $h['label'] === 'Never backed up', 'ten days on, it was never backed up', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($resumed(600, array()), $weekly);
check(strpos($h['detail'], 'later ones are scheduled for Tuesday at ') !== false, 'and so after a pause', $h['detail']);

section('A failing node is reported from its run history, not just its stamp');

// Newest first, as backup_runs_from_here() returns them. Two refusals, a skip
// in between (stepped over), then the run that worked.
$rows = array(
	array('id' => 40, 'outcome' => 'error',   'time' => '2026-09-02 04:45:12', 'message' => 'Refused by the node: tree manifest signature does not verify'),
	array('id' => 39, 'outcome' => 'skipped', 'time' => '2026-09-01 12:00:00', 'message' => ''),
	array('id' => 38, 'outcome' => 'error',   'time' => '2026-08-31 04:45:20', 'message' => 'Refused by the node: tree manifest signature does not verify'),
	array('id' => 37, 'outcome' => 'success', 'time' => '2026-08-30 23:20:23', 'message' => 'Backed up'),
	array('id' => 36, 'outcome' => 'error',   'time' => '2026-08-29 04:45:00', 'message' => 'older failure, before the success'),
);
$sum = NodeMonitorHealth::backup_run_summary($rows);
check($sum['failures'] === 2, 'failures are counted back to the last success only', $sum['failures']);
check($sum['since'] === '2026-08-31 04:45:20', 'since is the oldest failure in the streak', $sum['since']);
check($sum['last_success'] === '2026-08-30 23:20:23', 'the last success is named', $sum['last_success']);
check($sum['job_id'] === 40 && strpos($sum['reason'], 'Refused by the node') === 0,
	'the reason and the job come from the newest failure', var_export($sum, true));

// What the node page calls the last success is never the failed run itself.
$stamped = function (string $outcome) { return new FbsHealthNode(array('mgn_last_backup_time' => '2026-09-02 04:45:12', 'mgn_last_backup_outcome' => $outcome)); };
check(NodeMonitorHealth::last_good_backup($stamped('failed'), $rows) === '2026-08-30 23:20:23', 'after a failed run, the last success is the good one before it');
check(NodeMonitorHealth::last_good_backup($stamped('failed'), array_slice($rows, 0, 3)) === null, 'with only failures there is none to name');
$warned = array_merge(array(array('id' => 42, 'outcome' => 'warning', 'time' => '2026-09-02 04:45:12', 'message' => 'small')), array_slice($rows, 3));
check(NodeMonitorHealth::last_good_backup($stamped('warning'), $warned) === '2026-08-30 23:20:23', 'a suspiciously small run is not a success either');
check(NodeMonitorHealth::last_good_backup($stamped('success')) === '2026-09-02 04:45:12', 'a successful last run is the last success');
check(NodeMonitorHealth::last_good_backup($health_node(array('mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600)))) === null, 'nothing is called a success when the storage shows nothing arrived');
$sixty = array_fill(0, NodeMonitorHealth::RUNS_READ, array('id' => 7, 'outcome' => 'error', 'time' => '2026-09-01 04:45:00', 'message' => ''));
$said = new ReflectionMethod('NodeMonitorHealth', 'failed_backup_detail');
check(strpos($said->invoke(null, NodeMonitorHealth::backup_run_summary($sixty), 60), 'None of the last 60 runs worked.') !== false
	&& strpos($said->invoke(null, NodeMonitorHealth::backup_run_summary(array_slice($sixty, 0, 5)), 60), 'has ever worked') !== false,
	'a full page of failures speaks of those runs, not of ever');

// A job the sweep has not read yet has no outcome and casts no vote.
$sum = NodeMonitorHealth::backup_run_summary(array(
	array('id' => 41, 'outcome' => '', 'time' => '2026-09-03 04:45:00', 'message' => ''),
	array('id' => 40, 'outcome' => 'error', 'time' => '2026-09-02 04:45:12', 'message' => 'x'),
));
check($sum['failures'] === 1 && $sum['job_id'] === 40, 'an unread job is stepped over', var_export($sum, true));

$sum = NodeMonitorHealth::backup_run_summary(array());
check($sum['failures'] === 0 && $sum['last_success'] === null && $sum['reason'] === '',
	'no history summarises to nothing, not to an error');

// Without a job history to hand (the stand-in has no key), the failed stamp
// is still an alarm and still says when.
$h = NodeMonitorHealth::fleet_backup_health($health_node(array(
	'mgn_last_backup_outcome' => 'failed',
)), $policy);
check($h['is_problem'] && $h['label'] === 'Last backup failed', 'a failed stamp is a problem', $h['label']);
check(strpos($h['detail'], 'failed (') !== false && strpos($h['detail'], 'ago)') !== false,
	'and the detail says how long ago', $h['detail']);

section('A management node\'s copy is recoverable here only when this site\'s key opens it');

$fpr_a = str_repeat('a', 64);
$fpr_b = str_repeat('b', 64);
check(NodeMonitorHealth::copy_opens_here(BackupProfile::SITE, '', ''),
	'the site\'s own run always counts');
check(NodeMonitorHealth::copy_opens_here(BackupProfile::MANAGER, $fpr_a, $fpr_a),
	'a management node\'s copy sealed to the key proven here counts');
check(!NodeMonitorHealth::copy_opens_here(BackupProfile::MANAGER, $fpr_b, $fpr_a),
	'one sealed to another party\'s key does not');
check(!NodeMonitorHealth::copy_opens_here(BackupProfile::MANAGER, $fpr_a, ''),
	'nothing counts while no key is proven here');
check(!NodeMonitorHealth::copy_opens_here(BackupProfile::MANAGER, '', $fpr_a),
	'a copy that recorded no recipient does not');

// ── Verification ────────────────────────────────────────────────────────────
section('A verify is due every verify_every_days, of a backup newer than the last verify');

require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));
$vnow = '2026-09-13 12:00:00';
$vnode = function (array $extra) {
	return new FbsHealthNode(array_merge(array(
		'mgn_slug'                => 'demo',
		'mgn_last_backup_time'    => '2026-09-13 04:45:00',
		'mgn_last_backup_outcome' => 'success',
	), $extra));
};
$vpolicy = array_merge($policy, array('verify_every_days' => 30));
check(FleetBackupPolicy::DEFAULTS['verify_every_days'] === 7, 'the shipped default is every 7 days');
check(FleetBackupPolicy::fleet_defaults()['verify_every_days'] === 7, 'and the fleet default reads it from the declared setting');
check(FleetBackupPolicy::verify_alarm_days(FleetBackupPolicy::DEFAULTS) === 8, 'a verify is a problem a day past the interval: 8 days at the default');
check(FleetBackupPolicy::verify_alarm_days(array('verify_every_days' => 0)) === 0, 'and never when verification is off');
$alarm = function (int $every, string $frequency) {
	return FleetBackupPolicy::verify_alarm_days(array('verify_every_days' => $every, 'frequency' => $frequency));
};
check($alarm(1, 'weekly') === 9 && $alarm(5, 'weekly') === 9 && $alarm(30, 'weekly') === 31 && $alarm(1, 'daily') === 2,
	'a weekly node has no newer backup to verify for a week: never under the 9 days its backups may be apart',
	implode(',', array($alarm(1, 'weekly'), $alarm(5, 'weekly'), $alarm(30, 'weekly'), $alarm(1, 'daily'))));
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_last_backup_time' => gmdate('Y-m-d H:i:s', $now - 8 * 86400))), $weekly);
check(!$h['is_problem'], 'a weekly node backed up eight days ago has not stopped', $h['label']);
$h = NodeMonitorHealth::fleet_backup_health($health_node(array('mgn_last_backup_time' => gmdate('Y-m-d H:i:s', $now - 9 * 86400 - 60))), $weekly);
check($h['is_problem'] && $h['label'] === 'Backups have stopped', 'past nine days it has', $h['label']);

check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array()), $vnow),
	'never verified and the first backup is hours old: due — the backup stamp comes from a completed upload, and on a daily node the next backup would always beat a settling wait');
check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_last_backup_time' => '2026-09-11 04:45:00')), $vnow),
	'never verified and the backup is older than a day: due');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array(
		'mgn_last_backup_time' => '2026-09-11 04:45:00', 'mgn_last_backup_outcome' => 'failed')), $vnow),
	'no successful backup: never due — there is nothing to prove');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_last_backup_time' => null)), $vnow),
	'no backup at all: never due');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_backup_verify_time' => '2026-08-15 12:00:00')), $vnow),
	'verified 29 days ago: not due');
check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_backup_verify_time' => '2026-08-13 11:00:00')), $vnow),
	'verified 31 days ago and backed up since: due');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array(
		'mgn_backup_verify_time' => '2026-08-13 11:00:00', 'mgn_last_backup_time' => '2026-08-10 04:45:00')), $vnow),
	'verified 31 days ago but no backup since: not due — the last verify still speaks for the newest backup');
check(!FleetBackupPolicy::is_verify_due(array_merge($vpolicy, array('verify_every_days' => 0)),
		$vnode(array('mgn_last_backup_time' => '2026-08-01 04:45:00')), $vnow),
	'0 means never, however old the backup');
check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array(
		'mgn_backup_verify_time' => '2026-08-13 11:00:00', 'mgn_backup_verify_outcome' => 'fail')), $vnow),
	'a failed verify counts as a verify: due again only after the interval, never retried on the next tick');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array(
		'mgn_backup_verify_time' => '2026-09-12 11:00:00', 'mgn_backup_verify_outcome' => 'fail')), $vnow),
	'and a verify that failed yesterday is not re-run today');

// A verify that fails ON THE NODE exits 1, comes back as a failed job, and a
// failed job is never folded into the node's columns: the stamp stays empty.
// The attempt is the job, so the rule reads the job.
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_last_backup_time' => '2026-09-11 04:45:00')), $vnow,
		new FbsJob('2026-09-12 05:00:00')),
	'never stamped, but a verify job was created yesterday (it failed): not due — the attempt counts, whatever the job\'s status');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_last_backup_time' => '2026-09-13 04:45:00')), $vnow,
		new FbsJob('2026-09-12 05:00:00')),
	'and a backup taken since that failed attempt does not bring it forward: due again only after the interval');
check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_last_backup_time' => '2026-09-13 04:45:00')), $vnow,
		new FbsJob('2026-08-13 05:00:00')),
	'a failed attempt 31 days ago with a backup since: due');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array(
		'mgn_backup_verify_time' => '2026-08-01 12:00:00', 'mgn_last_backup_time' => '2026-09-13 04:45:00')), $vnow,
		new FbsJob('2026-09-12 05:00:00')),
	'an old stamp and a newer failed job: the newer of the two is the last attempt');
check(FleetBackupPolicy::last_verify_attempt($vnode(array('mgn_backup_verify_time' => '2026-09-12 12:00:00')), new FbsJob('2026-09-12 05:00:00'))
		=== strtotime('2026-09-12 12:00:00 UTC'),
	'a stamp newer than the job (the job completed and was folded) is the last attempt');
check(FleetBackupPolicy::last_verify_attempt($vnode(array()), null) === false, 'neither: never attempted');

// A rotated recovery key: the first backup under it is verified at once.
$rotated = array('mgn_backup_verify_time' => '2026-09-12 12:00:00', 'mgn_backup_verify_recovery_fpr' => str_repeat('a', 64));
check(FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array_merge($rotated, array('mgn_backup_recovery_fpr' => str_repeat('b', 64)))), $vnow),
	'verified yesterday, then the key changed and a backup ran: due now, not in 30 days');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array_merge($rotated, array('mgn_backup_recovery_fpr' => str_repeat('a', 64)))), $vnow),
	'the same key: the interval rules');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array_merge($rotated, array('mgn_backup_recovery_fpr' => str_repeat('b', 64),
		'mgn_last_backup_time' => '2026-09-12 04:45:00'))), $vnow),
	'the key changed but no backup since the last verify: nothing new to prove');
check(!FleetBackupPolicy::is_verify_due($vpolicy, $vnode(array('mgn_backup_verify_time' => '2026-09-12 12:00:00',
		'mgn_backup_recovery_fpr' => str_repeat('b', 64))), $vnow),
	'no key recorded at the last verify (sent before this was recorded): the interval rules');

$vform = FleetBackupPolicy::from_form(array('policy_schedule' => 'daily', 'policy_verify_every_days' => '14'));
check($vform['verify_every_days'] === 14, 'the policy editor\'s field is read', (string)$vform['verify_every_days']);
$vform = FleetBackupPolicy::from_form(array('policy_schedule' => 'daily', 'policy_verify_every_days' => '-3'));
check($vform['verify_every_days'] === 7, 'a number below zero is nobody\'s choice of a number: the shipped 7 days, not never', (string)$vform['verify_every_days']);

section('The card says whether a backup is verified restorable, in the page\'s words');

$hn = function (array $extra) use ($now) {
	return new FbsHealthNode(array_merge(array(
		'mgn_slug'                      => 'demo',
		'mgn_last_backup_time'          => gmdate('Y-m-d H:i:s', $now - 7200),
		'mgn_last_backup_outcome'       => 'success',
		'mgn_backup_shelf_checked_time' => gmdate('Y-m-d H:i:s', $now - 600),
		'mgn_backup_shelf_newest_time'  => gmdate('Y-m-d H:i:s', $now - 7000),
		'mgn_create_time'               => gmdate('Y-m-d H:i:s', $now - 10 * 86400),
	), $extra));
};
$h = NodeMonitorHealth::fleet_backup_health($hn(array()), $vpolicy);
check(!$h['is_problem'] && $h['label'] === 'Backed up' && strpos($h['detail'], 'Not yet verified restorable') !== false,
	'never verified, ten days in: information on a healthy card, not a problem', $h['detail']);

// The first backup is read from the job history; here it is handed in.
$h = NodeMonitorHealth::verify_state($hn(array()), $vpolicy, $now - 32 * 86400);
check($h['is_problem'] && $h['label'] === 'Backups never verified restorable',
	'never verified, 32 days after the first backup on a 30-day interval: a problem', $h['label']);
check(strpos($h['detail'], 'opened and read') !== false && strpos($h['detail'], '31 days') !== false,
	'in the page\'s words, a day past the interval', $h['detail']);
$h = NodeMonitorHealth::verify_state($hn(array()), $vpolicy, $now - 30 * 86400);
check(!$h['is_problem'], 'and 30 days after: still information');
$h = NodeMonitorHealth::verify_state($hn(array()), FleetBackupPolicy::DEFAULTS, $now - 9 * 86400);
check($h['is_problem'] && $h['label'] === 'Backups never verified restorable',
	'at the weekly default, never verified 9 days after the first backup: a problem', $h['label']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 5 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'pass',
	'mgn_backup_verify_message' => 'Opened and read the backup of 2026-09-08 04:45 UTC: 3 archives, 717 MB, 1,842 files.')), $vpolicy);
check(!$h['is_problem'] && strpos($h['detail'], 'Verified restorable 5 days ago (opened and read)') !== false,
	'a pass five days ago: healthy, dated, named by level', $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 5 * 86400), 'mgn_backup_verify_level' => 3,
	'mgn_backup_verify_outcome' => 'pass', 'mgn_backup_verify_message' => 'Rehearsed a restore of the backup of 2026-09-08 04:45 UTC: 3 archives, 717 MB, 1,842 files, 214 tables, 12 users.')), $vpolicy);
check(!$h['is_problem'] && strpos($h['detail'], '(rehearsed)') !== false, 'a rehearsal is named as one', $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 5 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'fail',
	'mgn_backup_verify_message' => 'Verification of the backup of 2026-09-08 04:45 UTC failed: files-0001.tar.gz.enc does not match its recorded hash.')), $vpolicy);
check($h['is_problem'] && $h['label'] === 'Backup verification failed', 'a failed verify is a problem', $h['label']);
check(strpos($h['detail'], 'The node said: Verification of the backup of 2026-09-08 04:45 UTC failed: files-0001') !== false
	&& strpos($h['detail'], 'Nothing is retried automatically') !== false,
	'with the node\'s own reason, and no automatic retry', $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 32 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'pass')), $vpolicy);
check($h['is_problem'] && $h['label'] === 'Backup verification is stale' && strpos($h['detail'], '31 days') !== false,
	'a pass older than a day past the interval is stale', $h['label'] . ' — ' . $h['detail']);
$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 30 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'pass')), $vpolicy);
check(!$h['is_problem'], 'and 30 days is not');
$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 9 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'pass')), FleetBackupPolicy::DEFAULTS + array('enabled' => true));
check($h['is_problem'] && $h['label'] === 'Backup verification is stale', 'at the weekly default, a pass 9 days old is stale',
	$h['label'] . ' — ' . $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 5 * 86400), 'mgn_backup_verify_level' => 2,
	'mgn_backup_verify_outcome' => 'pass',
	'mgn_backup_verify_message' => 'Could not verify the backup of 2026-09-12 04:45 UTC: needs 2.4 GB free, has 858.3 MB.')), $vpolicy);
check(!$h['is_problem'] && strpos($h['detail'], 'Since then: Could not verify') !== false && strpos($h['detail'], 'needs 2.4 GB free, has 858.3 MB') !== false,
	'a skip after a pass rides beside it with both numbers', $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array(
	'mgn_backup_shelf_problem' => 'the backup set begun 2026-09-12 04:45 UTC names files-0001.tar.gz.enc in its manifest but it is not in backup storage')), $vpolicy);
check($h['is_problem'] && $h['label'] === 'A stored backup is incomplete', 'a shelf problem is a problem', $h['label']);
check(strpos($h['detail'], 'names files-0001.tar.gz.enc in its manifest but it is not in backup storage') !== false,
	'with the pass\'s words', $h['detail']);

$h = NodeMonitorHealth::fleet_backup_health($hn(array()), array_merge($vpolicy, array('verify_every_days' => 0)));
check(!$h['is_problem'] && strpos($h['detail'], 'switched off') !== false,
	'verification switched off is a decision, said as one', $h['detail']);

foreach (array(
	NodeMonitorHealth::fleet_backup_health($hn(array()), $vpolicy),
	NodeMonitorHealth::fleet_backup_health($hn(array('mgn_backup_shelf_problem' => 'x')), $vpolicy),
	NodeMonitorHealth::fleet_backup_health($hn(array('mgn_backup_verify_time' => gmdate('Y-m-d H:i:s', $now - 5 * 86400),
		'mgn_backup_verify_level' => 2, 'mgn_backup_verify_outcome' => 'fail')), $vpolicy),
) as $h) {
	check(stripos($h['label'] . ' ' . $h['detail'], 'chain') === false && stripos($h['label'] . ' ' . $h['detail'], 'seq') === false
		&& stripos($h['label'] . ' ' . $h['detail'], 'restore point') === false,
		'nobody reads "chain", "seq" or "restore point" on the card', $h['label'] . ' — ' . $h['detail']);
}

section('The backup storage check: every artifact a manifest names, at its size, and an envelope');

$sm = array(
	'version' => 1, 'chain_id' => 'chain-20260912_044520', 'created' => '2026-09-12T04:45:20Z',
	'envelope' => array('version' => 1, 'recipients' => array()),
	'runs' => array(
		array('seq' => 0, 'level' => 0, 'artifacts' => array(
			'files' => array('name' => 'files-0000.tar.gz.enc', 'bytes' => 1000),
			'db'    => array('name' => 'db-0000.sql.gz.enc', 'bytes' => 100))),
		array('seq' => 1, 'level' => 1, 'artifacts' => array(
			'files' => array('name' => 'files-0001.tar.gz.enc', 'bytes' => 200),
			'db'    => array('name' => 'db-0001.sql.gz.enc', 'bytes' => 110))),
	),
);
$whole = array('manifest.json' => 900, 'files-0000.tar.gz.enc' => 1000, 'db-0000.sql.gz.enc' => 100,
	'files-0001.tar.gz.enc' => 200, 'db-0001.sql.gz.enc' => 110);
check(FleetBackupRetention::compare_manifest($sm, $whole) === '', 'a whole set has nothing to say');

$short = $whole; $short['files-0001.tar.gz.enc'] = 150;
$p = FleetBackupRetention::compare_manifest($sm, $short);
check($p === 'the backup set begun 2026-09-12 04:45 UTC holds files-0001.tar.gz.enc at 150 bytes in backup storage where its manifest records 200',
	'an artifact short by bytes is named with both numbers', $p);

$missing = $whole; unset($missing['db-0001.sql.gz.enc']);
$p = FleetBackupRetention::compare_manifest($sm, $missing);
check($p === 'the backup set begun 2026-09-12 04:45 UTC names db-0001.sql.gz.enc in its manifest but it is not in backup storage',
	'a missing artifact is named', $p);

$no_env = $sm; unset($no_env['envelope']);
$p = FleetBackupRetention::compare_manifest($no_env, $whole);
check(strpos($p, 'has no envelope in its manifest, so no key can be recovered') !== false,
	'a manifest with no envelope is a backup nobody can open', $p);

$unsized = $whole; $unsized['files-0000.tar.gz.enc'] = null;
check(FleetBackupRetention::compare_manifest($sm, $unsized) === '',
	'an object the provider reported no size for is not called short');

foreach (array($p, FleetBackupRetention::compare_manifest($sm, $short)) as $w) {
	check(stripos($w, 'chain') === false, 'nobody reads "chain" in a shelf problem', $w);
}

// ── The whole shelf: a manifest that cannot be read is not an incomplete backup ──
section('A manifest the backup storage check could not read is this pass\'s problem, not the backup\'s');

$base = 'joinery-backups/demo/manager';
$listing = array();
foreach ($whole as $name => $bytes) {
	$listing[] = array('key' => $base . '/chain-20260912_044500/' . $name, 'size' => $bytes);
}
$older = array('chain_id' => 'chain-20260905_044500', 'envelope' => array('version' => 1),
	'runs' => array(array('seq' => 0, 'level' => 0, 'artifacts' => array(
		'files' => array('name' => 'files-0000.tar.gz.enc', 'bytes' => 700)))));
$listing[] = array('key' => $base . '/chain-20260905_044500/manifest.json', 'size' => 500);
$listing[] = array('key' => $base . '/chain-20260905_044500/files-0000.tar.gz.enc', 'size' => 700);
$creds = array('access_key' => 'k', 'secret_key' => 's', 'region' => 'us-east-1', 'endpoint' => 'https://shelf.invalid');

$reader = function (array $answers) {
	return function ($key) use ($answers) {
		foreach ($answers as $dir => $answer) {
			if (strpos($key, '/' . $dir . '/') !== false) {
				if ($answer instanceof Exception) { throw $answer; }
				return $answer;
			}
		}
		throw new Exception('unexpected key ' . $key);
	};
};

$r = FleetBackupRetention::check_shelf($listing, $base, $creds, 'bucket',
	$reader(array('chain-20260912_044500' => $sm, 'chain-20260905_044500' => $older)));
check(is_array($r) && $r['problem'] === '' && $r['unread'] === '', 'both manifests read, both whole: nothing to say', json_encode($r));

$r = FleetBackupRetention::check_shelf($listing, $base, $creds, 'bucket',
	$reader(array('chain-20260912_044500' => $sm, 'chain-20260905_044500' => new Exception('curl failed: Could not resolve host: shelf.invalid'))));
check(is_array($r) && $r['problem'] === '', 'one manifest unreachable: no backup is called incomplete', json_encode($r));
check(is_array($r) && $r['unread'] === 'the manifest of the backup set begun 2026-09-05 04:45 UTC could not be read (curl failed: Could not resolve host: shelf.invalid)',
	'the pass is told which manifest it could not read, and why', is_array($r) ? $r['unread'] : '');

$short_listing = $listing;
foreach ($short_listing as &$o) { if (basename($o['key']) === 'files-0001.tar.gz.enc') { $o['size'] = 150; } }
unset($o);
$r = FleetBackupRetention::check_shelf($short_listing, $base, $creds, 'bucket',
	$reader(array('chain-20260912_044500' => $sm, 'chain-20260905_044500' => new Exception('HTTP 503'))));
check(is_array($r) && strpos($r['problem'], 'holds files-0001.tar.gz.enc at 150 bytes') !== false
	&& strpos($r['unread'], 'begun 2026-09-05 04:45 UTC could not be read (HTTP 503)') !== false,
	'a real shortfall and an unread manifest in one pass are two answers, not one line', json_encode($r));
check(is_array($r) && stripos($r['problem'], 'could not be read') === false,
	'and "could not be read" never appears in what is stamped on the card');

// ── The object family ───────────────────────────────────────────────────────
section('objects/ is not a restore point');

$base = 'joinery-backups/demo/manager/';
$shelf = array(
	array('key' => $base . 'chain-20260901_030000/manifest.json', 'size' => 900),
	array('key' => $base . 'chain-20260901_030000/files-0000.tar.gz.enc', 'size' => 5000),
	array('key' => $base . 'chain-20260901_030000/objects-0000.json.gz', 'size' => 300),
	array('key' => $base . 'chain-20260901_030000/objects-0001.json.gz', 'size' => 310),
	array('key' => $base . 'chain-20260820_030000/manifest.json', 'size' => 900),
	array('key' => $base . 'chain-20260820_030000/objects-0002.json.gz', 'size' => 200),
	array('key' => $base . 'demo-20260825_120000.tar.gz.enc', 'size' => 7000),
	array('key' => $base . 'demo-20260825_120000.tar.gz.enc.keys.json', 'size' => 800),
	array('key' => $base . 'demo-20260825_120000.objects.json.gz', 'size' => 250),
	array('key' => $base . 'objects/epoch-20260801_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-08-01T00:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260801_000000/beach.jpg.enc', 'size' => 4000, 'last_modified' => '2026-08-02T10:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260801_000000/old.jpg.enc', 'size' => 4100, 'last_modified' => '2026-08-03T10:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260901_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-09-01T00:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260901_000000/dune.png.enc', 'size' => 1200, 'last_modified' => '2026-09-01T12:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260901_000000/fresh.png.enc', 'size' => 1300, 'last_modified' => '2026-09-02T04:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260810_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-08-10T00:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260810_000000/lonely.gif.enc', 'size' => 50, 'last_modified' => '2026-08-11T00:00:00.000Z'),
	array('key' => $base . 'objects/tmp/stray', 'size' => 1),
);
$groups = FleetBackupRetention::group($shelf, $base);
check(!isset($groups['objects']) && array_keys($groups) === array('chain-20260901_030000', 'demo-20260825_120000.tar.gz.enc', 'chain-20260820_030000'),
	'group() files nothing under objects/ as a restore point, so a prune never deletes the store', implode(' > ', array_keys($groups)));
check(count($groups['demo-20260825_120000.tar.gz.enc']['keys']) === 3, 'a standalone index is filed with its archive and envelope', json_encode($groups['demo-20260825_120000.tar.gz.enc']['keys']));
check(FleetBackupRetention::total_bytes($shelf) === 28711, 'backup storage size still counts the objects — they are what the customer keeps', (string)FleetBackupRetention::total_bytes($shelf));
$store = FleetBackupRetention::object_store($shelf, $base);
check(array_keys($store['objects']) === array('epoch-20260801_000000/beach.jpg', 'epoch-20260801_000000/old.jpg', 'epoch-20260901_000000/dune.png',
	'epoch-20260901_000000/fresh.png', 'epoch-20260810_000000/lonely.gif'), 'object_store() keys objects by shelf location', json_encode(array_keys($store['objects'])));
check(array_keys($store['envelopes']) === array('epoch-20260801_000000', 'epoch-20260901_000000', 'epoch-20260810_000000') && !isset($store['objects']['tmp/stray']),
	'and envelopes by epoch; a stray under objects/ is neither');

section('The request carries the newest index and every envelope');
$links = FleetBackupRetention::index_links($shelf, $base);
check($links['index'] === $base . 'chain-20260901_030000/objects-0001.json.gz', 'the newest restore point\'s newest index', $links['index']);
check(array_keys($links['envelopes']) === array('epoch-20260801_000000', 'epoch-20260901_000000', 'epoch-20260810_000000'), 'every epoch envelope, by epoch');
$standalone_first = array_filter($shelf, function ($o) { return strpos($o['key'], '/chain-20260901_030000/') === false; });
check(FleetBackupRetention::index_links(array_values($standalone_first), $base)['index'] === $base . 'demo-20260825_120000.objects.json.gz',
	'a standalone full\'s index is picked when it is the newest restore point');
check(FleetBackupRetention::index_links(array(array('key' => $base . 'chain-20260901_030000/manifest.json')), $base)['index'] === '',
	'no index in backup storage means no link — the node then holds nothing');

section('The backup storage check reads the newest run\'s index and wants every stored object there');
$idx = array('version' => 1, 'created' => '2026-09-02T03:00:00Z', 'epochs' => array('epoch-20260801_000000', 'epoch-20260901_000000'), 'objects' => array(
	array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => 'a', 'stored' => true),
	array('name' => 'dune.png', 'epoch' => 'epoch-20260901_000000', 'object_bytes' => 1200, 'object_sha256' => 'b', 'stored' => true),
	array('name' => 'waiting.jpg', 'epoch' => '', 'object_bytes' => 0, 'object_sha256' => '', 'stored' => false),
));
$set = 'begun 2026-09-01 03:00 UTC';
check(FleetBackupRetention::compare_index($idx, $store['objects'], $store['envelopes'], $set) === '', 'a whole store has nothing to say');
$gone = $store['objects']; unset($gone['epoch-20260801_000000/beach.jpg']);
$p = FleetBackupRetention::compare_index($idx, $gone, $store['envelopes'], $set);
check($p === 'the backup set begun 2026-09-01 03:00 UTC names 1 offloaded file its backup storage does not hold (beach.jpg)', 'a missing object is named', $p);
$short = $store['objects']; $short['epoch-20260901_000000/dune.png']['size'] = 7;
$p = FleetBackupRetention::compare_index($idx, $short, $store['envelopes'], $set);
check(strpos($p, 'holds the offloaded file dune.png at 7 bytes in backup storage where its index records 1200') !== false, 'a wrong size is named', $p);
$no_env = $store['envelopes']; unset($no_env['epoch-20260901_000000']);
$p = FleetBackupRetention::compare_index($idx, $store['objects'], $no_env, $set);
check(strpos($p, 'epoch-20260901_000000 but that epoch\'s envelope is not in backup storage') !== false, 'a missing epoch envelope is named', $p);
check(FleetBackupRetention::compare_index($idx, array(), array(), $set) !== '' && FleetBackupRetention::compare_index(array('objects' => array()), array(), array(), $set) === '',
	'an index naming nothing stored is whole on an empty store');

$manifest_o = array('version' => 1, 'chain_id' => 'chain-20260901_030000', 'created' => '2026-09-01T03:00:00Z',
	'envelope' => array('version' => 1, 'recipients' => array()),
	'runs' => array(
		array('seq' => 0, 'level' => 0, 'artifacts' => array('files' => array('name' => 'files-0000.tar.gz.enc', 'bytes' => 5000),
			'objects' => array('name' => 'objects-0000.json.gz', 'bytes' => 300))),
		array('seq' => 1, 'level' => 1, 'artifacts' => array('files' => array('name' => 'files-0001.tar.gz.enc', 'bytes' => 20),
			'objects' => array('name' => 'objects-0001.json.gz', 'bytes' => 310))),
	));
$shelf_o = array_merge(array(array('key' => $base . 'chain-20260901_030000/files-0001.tar.gz.enc', 'size' => 20)),
	array_values(array_filter($shelf, function ($o) { return strpos($o['key'], '/chain-20260820_030000/') === false && strpos($o['key'], 'demo-2026') === false; })));
$by_key = function (array $answers) {
	return function ($key) use ($answers) {
		foreach ($answers as $suffix => $answer) {
			if (substr($key, -strlen($suffix)) === $suffix) {
				if ($answer instanceof Exception) { throw $answer; }
				return $answer;
			}
		}
		throw new Exception('unexpected key ' . $key);
	};
};
$r = FleetBackupRetention::check_shelf($shelf_o, $base, $creds, 'bucket', $by_key(array('manifest.json' => $manifest_o, 'objects-0001.json.gz' => $idx, 'objects-0000.json.gz' => $idx)));
check($r['problem'] === '' && $r['unread'] === '' && $r['missing'] === array(), 'manifest whole, newest index whole: nothing to say, nothing missing', json_encode($r));
$r = FleetBackupRetention::check_shelf(array_values(array_filter($shelf_o, function ($o) { return basename($o['key']) !== 'dune.png.enc'; })), $base, $creds, 'bucket',
	$by_key(array('manifest.json' => $manifest_o, 'objects-0001.json.gz' => $idx, 'objects-0000.json.gz' => $idx)));
check(strpos($r['problem'], 'names 1 offloaded file its backup storage does not hold (dune.png)') !== false, 'an object missing from backup storage is the backup set\'s problem', json_encode($r));
check($r['missing'] === array('epoch-20260901_000000/dune.png'), 'and its location is handed on, for the next run to store again', json_encode($r['missing']));
$lost = null;
FleetBackupRetention::compare_index($idx, $gone, $store['envelopes'], $set, $lost);
check($lost === array('epoch-20260801_000000/beach.jpg' => true), 'compare_index() collects each location an index marks stored that the store lacks, never one not stored', json_encode($lost));
$r = FleetBackupRetention::check_shelf($shelf_o, $base, $creds, 'bucket', $by_key(array('manifest.json' => $manifest_o, 'objects-0001.json.gz' => new Exception('HTTP 503'), 'objects-0000.json.gz' => $idx)));
check($r['problem'] === '' && strpos($r['unread'], 'offloaded-files index of the backup set begun 2026-09-01 03:00 UTC could not be read (HTTP 503)') !== false,
	'an index that could not be read is this pass\'s problem, never stamped', json_encode($r));
check($r['missing'] === array(), 'and proves nothing missing');

section('Every restore point a chain holds is checked, not only the newest');
// Run 0 named old.gif; run 1 no longer does. old.gif is gone from backup
// storage, so restoring run 0 cannot bring it back, whatever run 1 says.
$manifest_t = $manifest_o;
$manifest_t['runs'][0]['time'] = '2026-09-01T03:05:00Z';
$manifest_t['runs'][1]['time'] = '2026-09-02T03:05:00Z';
$idx_run0 = $idx;
$idx_run0['objects'][] = array('name' => 'old.gif', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 77, 'object_sha256' => 'd', 'stored' => true);
$r = FleetBackupRetention::check_shelf($shelf_o, $base, $creds, 'bucket',
	$by_key(array('manifest.json' => $manifest_t, 'objects-0001.json.gz' => $idx, 'objects-0000.json.gz' => $idx_run0)));
check($r['problem'] === 'the backup set begun 2026-09-01 03:00 UTC names 1 offloaded file its backup storage does not hold (old.gif) in its restore point of 2026-09-01 03:05 UTC',
	'an object only an older restore point names, and backup storage lacks, is reported with that restore point', $r['problem']);
check($r['missing'] === array('epoch-20260801_000000/old.gif'), 'and its location is handed on', json_encode($r['missing']));
$r = FleetBackupRetention::check_shelf($shelf_o, $base, $creds, 'bucket',
	$by_key(array('manifest.json' => $manifest_t, 'objects-0001.json.gz' => $idx_run0, 'objects-0000.json.gz' => $idx_run0)));
check(strpos($r['problem'], 'does not hold (old.gif) in all 2 of its restore points, 2026-09-01 03:05 to 2026-09-02 03:05 UTC') !== false,
	'every restore point that lacks it is named, as a range', $r['problem']);
$r = FleetBackupRetention::check_shelf($shelf_o, $base, $creds, 'bucket',
	$by_key(array('manifest.json' => $manifest_t, 'objects-0001.json.gz' => $idx, 'objects-0000.json.gz' => new Exception('HTTP 503'))));
check($r['problem'] === '' && $r['unread'] === 'the offloaded-files index of the backup set begun 2026-09-01 03:00 UTC could not be read (HTTP 503), for its restore point of 2026-09-01 03:05 UTC',
	'an older restore point\'s index that could not be read is named by its time, and is this pass\'s problem', json_encode($r));

// Retention keeps or deletes a chain whole: once it removes the chain, its
// restore points go with it, and nothing names old.gif any more.
$pruned_shelf = array_values(array_filter($shelf_o, function ($o) { return strpos($o['key'], '/chain-20260901_030000/') === false; }));
$r = FleetBackupRetention::check_shelf($pruned_shelf, $base, $creds, 'bucket',
	$by_key(array('manifest.json' => $manifest_t, 'objects-0001.json.gz' => $idx, 'objects-0000.json.gz' => $idx_run0)));
check($r['problem'] === '' && $r['missing'] === array(), 'once retention removes that restore point, the check clears', json_encode($r));

// A standalone full's index joins the check by the same rule.
$idx_full = array('version' => 1, 'created' => '2026-08-25T12:00:00Z', 'epochs' => array('epoch-20260810_000000'), 'objects' => array(
	array('name' => 'lonely.gif', 'epoch' => 'epoch-20260810_000000', 'object_bytes' => 50, 'object_sha256' => 'c', 'stored' => true),
));
$shelf_f = array_values(array_filter($shelf, function ($o) { return strpos($o['key'], '/chain-2026') === false; }));   // the standalone and the store
// Its key file, as a run writes it: what the archive and the index are.
$demo = 'demo-20260825_120000.tar.gz.enc';
$key_file = array('version' => 2, 'artifact' => $demo, 'recipients' => array(array('kind' => 'recovery')),
	'archive' => array('name' => $demo, 'bytes' => 7000, 'sha256' => str_repeat('a', 64)),
	'index' => array('name' => 'demo-20260825_120000.objects.json.gz', 'bytes' => 250, 'sha256' => str_repeat('b', 64)), 'tag' => str_repeat('c', 64));
$r = FleetBackupRetention::check_shelf($shelf_f, $base, $creds, 'bucket', $by_key(array($demo . '.keys.json' => $key_file, 'demo-20260825_120000.objects.json.gz' => $idx_full)));
check($r['problem'] === '' && $r['unread'] === '', 'a standalone full whose index is whole has nothing to say', json_encode($r));
$r = FleetBackupRetention::check_shelf(array_values(array_filter($shelf_f, function ($o) { return basename($o['key']) !== 'lonely.gif.enc'; })),
	$base, $creds, 'bucket', $by_key(array($demo . '.keys.json' => $key_file, 'demo-20260825_120000.objects.json.gz' => $idx_full)));
check(strpos($r['problem'], 'the backup set begun 2026-08-25 12:00 UTC names 1 offloaded file its backup storage does not hold (lonely.gif)') !== false,
	'an object a standalone full\'s index names and backup storage lacks is that backup\'s problem', json_encode($r));
$r = FleetBackupRetention::check_shelf(array_values(array_filter($shelf_f, function ($o) { return strpos($o['key'], 'epoch-20260810_000000/envelope.json') === false; })),
	$base, $creds, 'bucket', $by_key(array($demo . '.keys.json' => $key_file, 'demo-20260825_120000.objects.json.gz' => $idx_full)));
check(strpos($r['problem'], 'epoch-20260810_000000 but that epoch\'s envelope is not in backup storage') !== false, 'and so is its epoch\'s missing envelope', json_encode($r));
$r = FleetBackupRetention::check_shelf($shelf_f, $base, $creds, 'bucket', $by_key(array($demo . '.keys.json' => $key_file, 'demo-20260825_120000.objects.json.gz' => new Exception('HTTP 503'))));
check($r['problem'] === '' && strpos($r['unread'], 'offloaded-files index of the backup set begun 2026-08-25 12:00 UTC could not be read (HTTP 503)') !== false,
	'a standalone index that could not be read is this pass\'s problem, never stamped', json_encode($r));

section('A standalone backup is held against its key file');
$words = 'the backup begun 2026-08-25 12:00 UTC';
/** The check over the standalone's folder, its files changed as $change says (name => size, null takes it out). */
$check_full = function (array $change, $key_answer) use ($shelf_f, $base, $creds, $by_key, $idx_full, $demo) {
	$listing = array();
	foreach ($shelf_f as $o) {
		$name = basename($o['key']);
		if (array_key_exists($name, $change)) {
			if ($change[$name] === null) { continue; }
			$o['size'] = $change[$name];
		}
		$listing[] = $o;
	}
	$asked = array();
	$read = $by_key(array($demo . '.keys.json' => $key_answer, 'demo-20260825_120000.objects.json.gz' => $idx_full));
	$r = FleetBackupRetention::check_shelf($listing, $base, $creds, 'bucket', function ($key) use ($read, &$asked) { $asked[] = basename($key); return $read($key); });
	return $r + array('asked' => $asked);
};
$r = $check_full(array(), $key_file);
check($r['problem'] === '' && $r['unread'] === '' && $r['asked'] === array($demo . '.keys.json', 'demo-20260825_120000.objects.json.gz'),
	'whole: nothing to say, after one small read of each', json_encode($r));
$r = $check_full(array($demo . '.keys.json' => null), $key_file);
check($r['problem'] === $words . ' has no key file in backup storage, so nobody can open it' && $r['unread'] === '',
	'an archive with no key file is named', json_encode($r));
$r = $check_full(array($demo => 6999), $key_file);
check($r['problem'] === $words . ' is 6999 bytes in backup storage where its key file records 7000', 'a short archive is named, with both sizes', json_encode($r));
$r = $check_full(array('demo-20260825_120000.objects.json.gz' => null), $key_file);
check($r['problem'] === $words . ' has an offloaded-files index by its key file but it is not in backup storage', 'a missing index is named', json_encode($r));
$r = $check_full(array('demo-20260825_120000.objects.json.gz' => 249), $key_file);
check($r['problem'] === $words . ' holds its offloaded-files index at 249 bytes in backup storage where its key file records 250'
	&& !in_array('demo-20260825_120000.objects.json.gz', $r['asked'], true), 'a short index is named once, and not read as if it were whole', json_encode($r));
$untagged = array_diff_key($key_file, array('archive' => 1, 'index' => 1, 'tag' => 1));
$r = $check_full(array($demo => 6999), $untagged);
check($r['problem'] === '' && $r['unread'] === '', 'a key file from before tamper tags records no sizes, so only that it is there is checked', json_encode($r));
$r = $check_full(array($demo => null), $key_file);
check($r['problem'] === '' && !in_array($demo . '.keys.json', $r['asked'], true), 'a key file whose archive is gone is no backup, and is not read', json_encode($r));
$r = $check_full(array(), new Exception('HTTP 503'));
check($r['problem'] === '' && $r['unread'] === 'the key file of ' . $words . ' could not be read (HTTP 503)',
	'a key file storage did not hand over is this pass\'s problem, never stamped', json_encode($r));
$r = $check_full(array(), new BackupEnvelopeException('not readable JSON'));
check($r['problem'] === $words . ' has a key file that does not read, so nobody can open it' && $r['unread'] === '',
	'one that came and is no key file is the backup\'s', json_encode($r));
$plain = array(array('key' => $base . 'demo-20260825_120000.sql.gz', 'size' => 5));
$r = FleetBackupRetention::check_shelf($plain, $base, $creds, 'bucket', $by_key(array()));
check($r['problem'] === '' && $r['unread'] === '', 'an archive that is not encrypted owes no key file', json_encode($r));

section('The scheduled verify opens the newest complete backup of either kind');
require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/FleetBackupRun.php'));
/** A node's folder as BackupChainListHelper lists it: $files is path => size under it. */
$listed = function (array $files, array $chains = array()) {
	$listing = array();
	foreach ($files as $path => $size) { $listing[] = array('key' => 'jb/demo/' . $path, 'size' => $size, 'last_modified' => '2026-10-09T03:00:00Z'); }
	return array('chains' => $chains, 'archives' => BackupChainListHelper::archives_in($listing, 'jb/demo/', array('space_id' => 7, 'space_state' => 'active', 'target_name' => 'T')));
};
$chain = function (string $id, string $newest_run, string $profile = 'manager', int $space = 7) {
	return array('chain_id' => $id, 'profile' => $profile, 'space_id' => $space, 'runs' => array(array('seq' => 0, 'time' => ''), array('seq' => 1, 'time' => $newest_run)));
};
/** An archive with its key file. */
$whole = function (string ...$paths) {
	$out = array();
	foreach ($paths as $p) { $out[$p] = 100; $out[$p . '.keys.json'] = 10; }
	return $out;
};
$old_chain = $chain('chain-20260301_030000', '2026-03-05T03:00:00Z');
$moved = $whole('manager/demo-20261007_030000.tar.gz.enc', 'manager/demo-20261008_030000.tar.gz.enc');
check(FleetBackupRun::newest_to_verify($listed($moved, array($old_chain))) === array('filename' => 'demo-20261008_030000.tar.gz.enc', 'space_id' => 7),
	'a node that moved from chains to full backups: the newest archive, not its last chain',
	json_encode(FleetBackupRun::newest_to_verify($listed($moved, array($old_chain)))));
check(FleetBackupRun::newest_to_verify($listed($moved, array($chain('chain-20261001_030000', '2026-10-09T03:00:00Z'))))
	=== array('chain_id' => 'chain-20261001_030000', 'space_id' => 7), 'a chain is as new as its newest run, not its first');
check(FleetBackupRun::newest_to_verify($listed(array(), array($chain('chain-20261001_030000', '2026-10-02T03:00:00Z'), $old_chain)))
	=== array('chain_id' => 'chain-20261001_030000', 'space_id' => 7), 'chains alone: the newest one, as ever');
$site_newer = $whole('site/demo-20261009_030000.tar.gz.enc');
check(FleetBackupRun::newest_to_verify($listed($moved + $site_newer, array($chain('chain-20261009_020000', '2026-10-09T02:00:00Z', 'site'))))['filename'] === 'demo-20261008_030000.tar.gz.enc',
	'never one of the site\'s own, of either kind, however new');
check(FleetBackupRun::newest_to_verify($listed($site_newer)) === null, 'and nothing at all when only the site\'s own are there');
check(FleetBackupRun::newest_to_verify($listed($moved + array('manager/demo-20261009_030000.tar.gz.enc' => 100)))['filename'] === 'demo-20261008_030000.tar.gz.enc',
	'an archive without its key file is passed over');
check(FleetBackupRun::newest_to_verify($listed($moved + array('manager/demo-20261009_030000.tar.gz.enc.keys.json' => 10)))['filename'] === 'demo-20261008_030000.tar.gz.enc',
	'and so is a key file without its archive');
check(FleetBackupRun::newest_to_verify($listed($moved + array('manager/demo-20261009_030000.tar.gz' => 100)))['filename'] === 'demo-20261008_030000.tar.gz.enc',
	'and one that is not encrypted, which a verify does not take');
check(FleetBackupRun::newest_to_verify($listed($moved + $whole('manager/old/demo-20261009_030000.tar.gz.enc')))['filename'] === 'demo-20261008_030000.tar.gz.enc',
	'and one that is not directly in the folder');
check(FleetBackupRun::newest_to_verify($listed($whole('manager/demo-20261009_030000.sql.gz.enc') + $moved))['filename'] === 'demo-20261009_030000.sql.gz.enc',
	'a database-only backup counts: a verify opens what the site takes now');

section('An object is deleted only when no retained index names it and it landed before the newest run');
$idx_old = array('version' => 1, 'created' => '2026-08-20T03:30:00Z', 'epochs' => array('epoch-20260801_000000', 'epoch-20260810_000000'), 'objects' => array(
	array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => 'a', 'stored' => true),
	array('name' => 'old.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4100, 'object_sha256' => 'c', 'stored' => true),
	array('name' => 'lonely.gif', 'epoch' => 'epoch-20260810_000000', 'object_bytes' => 50, 'object_sha256' => 'd', 'stored' => true),
));
$idx_standalone = array('version' => 1, 'created' => '2026-08-25T12:10:00Z', 'epochs' => array('epoch-20260801_000000'), 'objects' => array(
	array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => 'a', 'stored' => true),
	array('name' => 'old.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4100, 'object_sha256' => 'c', 'stored' => true),
));
$idx0 = array('version' => 1, 'created' => '2026-09-01T03:10:00Z', 'epochs' => array('epoch-20260801_000000'), 'objects' => array(
	array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => 'a', 'stored' => true),
	array('name' => 'old.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4100, 'object_sha256' => 'c', 'stored' => true),
));
$reads = array(); $deleted = array();
$read = function ($key) use (&$reads, $idx, $idx0, $idx_old, $idx_standalone) {
	$reads[] = basename($key);
	$file = basename($key);
	if ($file === 'objects-0001.json.gz' && strpos($key, 'chain-20260901') !== false) { return $idx; }
	if ($file === 'objects-0000.json.gz' && strpos($key, 'chain-20260901') !== false) { return $idx0; }
	if (strpos($key, 'chain-20260820') !== false) { return $idx_old; }
	if (strpos($key, 'demo-20260825') !== false) { return $idx_standalone; }
	throw new Exception('unexpected ' . $key);
};
$delete = function ($key) use (&$deleted) { $deleted[] = $key; };

// Everything kept: chain 0901 (indexes 0000, 0001), the standalone, chain 0820.
$groups = FleetBackupRetention::group($shelf, $base);
$gone = FleetBackupRetention::prune_objects($shelf, $base, array_values($groups), $read, $delete);
check($gone === array(), 'with every run retained nothing is deleted (fresh.png is unnamed but landed after the newest run)', json_encode($gone));
check(in_array('objects-0001.json.gz', $reads, true) && in_array('demo-20260825_120000.objects.json.gz', $reads, true) && in_array('objects-0002.json.gz', $reads, true),
	'each retained chain\'s newest index and the standalone\'s were read', json_encode($reads));

// Chain 0820 pruned (keep 2): lonely.gif was named only there → deleted, and
// its epoch's envelope with it (an emptied epoch, not the newest). old.jpg is
// still named by the standalone's index; beach.jpg by everything.
$reads = array(); $deleted = array();
$gone = FleetBackupRetention::prune_objects($shelf, $base, array_slice(array_values($groups), 0, 2), $read, $delete);
check($gone === array($base . 'objects/epoch-20260810_000000/lonely.gif.enc', $base . 'objects/epoch-20260810_000000/envelope.json'),
	'an object no retained index names goes, and its emptied epoch\'s envelope with it', json_encode($gone));
check(!in_array('objects-0002.json.gz', $reads, true), 'the pruned chain\'s index is not consulted');
check(in_array('objects-0000.json.gz', $reads, true), 'the older index of a retained chain is read because an object the newest ones did not clear remained (lonely.gif)');
$reads = array();
FleetBackupRetention::prune_objects(array_values(array_filter($shelf, function ($o) { return strpos($o['key'], 'lonely') === false && strpos($o['key'], 'fresh') === false && strpos($o['key'], 'epoch-20260810') === false; })),
	$base, array_slice(array_values($groups), 0, 2), $read, $delete);
check(!in_array('objects-0000.json.gz', $reads, true), 'and not read when the newest indexes clear every object');

// Only chain 0901 kept: old.jpg loses its last namer (the standalone) — but
// chain 0901's OLDER index still names it, and is read for exactly that.
$reads = array(); $deleted = array();
$gone = FleetBackupRetention::prune_objects($shelf, $base, array_slice(array_values($groups), 0, 1), $read, $delete);
check($gone === array($base . 'objects/epoch-20260810_000000/lonely.gif.enc', $base . 'objects/epoch-20260810_000000/envelope.json'),
	'old.jpg stays: the retained chain\'s older run still names it', json_encode($gone));
check(in_array('objects-0000.json.gz', $reads, true), 'and that older index was read to find out');

// The newest epoch's envelope is never deleted, even emptied.
$only_new = array(
	array('key' => $base . 'chain-20260901_030000/objects-0001.json.gz', 'size' => 310),
	array('key' => $base . 'objects/epoch-20260901_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-09-01T00:00:00.000Z'),
	array('key' => $base . 'objects/epoch-20260901_000000/gone.png.enc', 'size' => 1200, 'last_modified' => '2026-08-30T12:00:00.000Z'),
);
$deleted = array();
$gone = FleetBackupRetention::prune_objects($only_new, $base, array_values(FleetBackupRetention::group($only_new, $base)),
	function ($key) { return array('version' => 1, 'created' => '2026-09-01T03:10:00Z', 'epochs' => array(), 'objects' => array()); }, $delete);
check($gone === array($base . 'objects/epoch-20260901_000000/gone.png.enc'), 'the object goes; the newest epoch keeps its envelope for the node\'s next store', json_encode($gone));

// No retained index at all: nothing is judged.
$gone = FleetBackupRetention::prune_objects($shelf, $base, array(), $read, $delete);
check($gone === array(), 'with no retained index nothing is deleted');
$gone = FleetBackupRetention::prune_objects($shelf, $base, array_values($groups), function ($key) { throw new Exception('HTTP 503'); }, $delete);
check($gone === array(), 'a newest index that cannot be read leaves the store alone this pass');
// An OLDER retained index that cannot be read: it may be the only one naming
// what remains (lonely.gif here), so nothing goes either.
$reads = array(); $deleted = array();
$gone = FleetBackupRetention::prune_objects($shelf, $base, array_slice(array_values($groups), 0, 1),
	function ($key) use ($read) { $r = $read($key); if (strpos($key, 'objects-0000') !== false) { throw new Exception('HTTP 503'); } return $r; }, $delete);
check($gone === array() && in_array('objects-0000.json.gz', $reads, true), 'an older retained index that cannot be read leaves the store alone too', json_encode($gone));

harness_finish();
