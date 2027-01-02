<?php
/**
 * The second calendar of the phone gates' calendar legs (ios/phase3_gate.sh,
 * android/member_gate.sh): the app puts an entry on it, hides it and shows it
 * again; and it holds an entry over three days, which the app moves.
 *
 * Usage:
 *   php phone_calendar_fixtures.php ensure <user_email>   prints calendar=<id>
 *   php phone_calendar_fixtures.php trip <user_email> <title>   prints trip=<id>
 *   php phone_calendar_fixtures.php moved <user_email> <title>  prints moved=<start> to <end>
 *   php phone_calendar_fixtures.php drop <user_email>     prints dropped=<n>
 *
 * The calendar is called "Gate Work". `ensure` drops what an earlier, killed
 * run left; `drop` deletes the calendar with whatever is still on it. `trip` puts
 * an entry on it from the 10th of this month at 9:00 AM until the 12th at 5:00 PM,
 * and `moved` says where the entry is, each as day of the month and time.
 *
 * @version 1.1 - an entry over three days
 * @version 1.0
 */

require_once(__DIR__ . '/api/api_test_harness.php');
harness_require_debug_mode();

const GATE_CALENDAR = 'Gate Work';

$cmd = $argv[1] ?? '';
$user = isset($argv[2]) ? User::GetByEmail($argv[2]) : null;
$title = $argv[3] ?? '';
$entry_cmd = in_array($cmd, array('trip', 'moved'), true);
if ((!$entry_cmd && !in_array($cmd, array('ensure', 'drop'), true)) || ($entry_cmd && $title === '') || !$user || !$user->key) {
	fwrite(STDERR, "usage: php phone_calendar_fixtures.php ensure|drop <user_email of a member>, or trip|moved <user_email> <title>\n");
	exit(1);
}
$subject = CalendarSubject::user((int)$user->key);

if ($entry_cmd) {
	$calendar_id = 0;
	foreach (Calendar::liveFor($subject) as $id => $calendar) {
		if ($calendar->get('cln_name') === GATE_CALENDAR) $calendar_id = (int)$id;
	}
	if (!$calendar_id) { fwrite(STDERR, "no calendar called " . GATE_CALENDAR . ": run ensure first\n"); exit(1); }
	if ($cmd === 'trip') {
		require_once(PathHelper::getIncludePath('logic/calendar_entry_save_logic.php'));
		SessionControl::get_instance()->set_api_user($user->key);
		$zone = $user->get('usr_timezone') ?: 'America/New_York';
		$month = LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', $zone, 'Y-m-');
		$made = calendar_entry_save_logic(array('title' => $title, 'date' => $month . '10', 'end_date' => $month . '12',
			'start_time' => '09:00', 'end_time' => '17:00', 'all_day' => false, 'blocks' => false, 'timezone' => $zone,
			'calendar_id' => $calendar_id));
		if ($made->error) { fwrite(STDERR, $made->error . "\n"); exit(1); }
		echo 'trip=' . (int)$made->data['entry_id'] . "\n";
	} else {
		$at = array();
		foreach (new MultiCalendarEntry(array('cln_calendar_id' => $calendar_id, 'title' => $title, 'deleted' => false)) as $entry) {
			$at[] = substr((string)$entry->get('cal_start_local'), 8, 8) . ' to ' . substr((string)$entry->get('cal_end_local'), 8, 8);
		}
		echo 'moved=' . implode(', ', $at) . "\n";
	}
	exit(0);
}

$dropped = 0;
foreach (Calendar::liveFor($subject) as $id => $calendar) {
	if ($calendar->get('cln_name') === GATE_CALENDAR && !$calendar->get('cln_is_default')) {
		CalendarList::delete($subject, (int)$id, null);
		$dropped++;
	}
}
echo $cmd === 'drop' ? "dropped=$dropped\n" : 'calendar=' . (int)CalendarList::save($subject, 0, array('name' => GATE_CALENDAR))->key . "\n";
?>
