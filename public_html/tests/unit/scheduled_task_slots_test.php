<?php
/** @joinery-test
 * name: scheduled_task_slots
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [data/scheduled_tasks_class.php]
 */
/**
 * The site's own backup is run for every slot (ScheduledTask::FILLS_EVERY_SLOT).
 *
 * A daily or weekly task is due by today's time, so one whose time is just
 * before midnight, or that found the machine busy until after it, is skipped
 * that night. A backup is not: it stays due until it has run after its newest
 * slot, whatever day that is by then.
 *
 * is_due() reads the clock, so the slots here are set by it: five minutes from
 * now, which makes the newest one yesterday's. Tasks are never saved.
 *
 * Run: php tests/run.php --filter=scheduled_task_slots
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// A zone in which it is between midnight and one in the afternoon: five
// minutes from now is then still today. Neither zone changes its clocks.
$zone = (int)gmdate('G') < 12 ? 'UTC' : 'Pacific/Pago_Pago';
harness_set_setting_mem('default_timezone', $zone);

$now  = time();
$slot = $now + 300 - 86400;   // yesterday's; today's is five minutes away
$task = function (string $class, ?int $last_run, string $frequency = 'daily', ?int $day = null) use ($now, $zone) {
	$t = new ScheduledTask();
	$t->set('sct_task_class', $class);
	$t->set('sct_is_active', true);
	$t->set('sct_frequency', $frequency);
	$t->set('sct_schedule_time', LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $now + 300), 'UTC', $zone, 'H:i:s'));
	$t->set('sct_schedule_day_of_week', $day);
	$t->set('sct_last_run_time', $last_run === null ? null : gmdate('Y-m-d H:i:s', $last_run));
	return $t;
};
$weekday = function (int $ts) use ($zone) { return (int)LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $ts), 'UTC', $zone, 'w'); };

section('A daily backup');
check($task('BackupRun', $slot - 60)->is_due(), 'last night\'s slot went by with no run: due today, before today\'s');
check(!$task('BackupRun', $slot + 60)->is_due(), 'last night\'s slot has its run: today\'s is waited for');
check($task('BackupRun', null)->is_due(), 'never run: due at once');
check($task('BackupRun', $slot - 60)->get_next_run_time()->getTimestamp() === $slot, 'the page says the slot that is owed');
check($task('BackupRun', $slot + 60)->get_next_run_time()->getTimestamp() === $slot + 86400, 'or, when none is, the next one');

section('A weekly backup');
check($task('BackupRun', $slot - 6 * 86400, 'weekly', $weekday($slot))->is_due(), 'its day was yesterday, with no run: due today');
check(!$task('BackupRun', $slot + 60, 'weekly', $weekday($slot))->is_due(), 'and not once it has run');
check(!$task('BackupRun', $slot - 3 * 86400, 'weekly', $weekday($slot + 86400))->is_due(), 'its day is today, its time still to come: not due');
check($task('BackupRun', $slot + 60, 'weekly', $weekday($slot))->get_next_run_time()->getTimestamp() === $slot + 7 * 86400, 'its next run is a week after its slot');
check($task('BackupRun', $slot - 60, 'weekly')->is_due() && !$task('BackupRun', $slot - 60, 'weekly')->is_weekly(), 'with no day chosen it runs daily');

section('Any other task goes by today\'s time only');
check(!$task('SomeDigest', $slot - 60)->is_due(), 'a daily one whose slot went by last night waits for today\'s');
check(!$task('SomeDigest', $slot - 6 * 86400, 'weekly', $weekday($slot))->is_due(), 'a weekly one whose day was yesterday waits for that day');

harness_finish();
