<?php
/**
 * The second calendar of the phone gates' calendar leg (ios/phase3_gate.sh,
 * android/member_gate.sh): the app puts an entry on it, hides it and shows it
 * again.
 *
 * Usage:
 *   php phone_calendar_fixtures.php ensure <user_email>   prints calendar=<id>
 *   php phone_calendar_fixtures.php drop <user_email>     prints dropped=<n>
 *
 * The calendar is called "Gate Work". `ensure` drops what an earlier, killed
 * run left; `drop` deletes the calendar with whatever is still on it.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/api/api_test_harness.php');
harness_require_debug_mode();

const GATE_CALENDAR = 'Gate Work';

$cmd = $argv[1] ?? '';
$user = isset($argv[2]) ? User::GetByEmail($argv[2]) : null;
if (!in_array($cmd, array('ensure', 'drop'), true) || !$user || !$user->key) {
	fwrite(STDERR, "usage: php phone_calendar_fixtures.php ensure|drop <user_email of a member>\n");
	exit(1);
}
$subject = CalendarSubject::user((int)$user->key);

$dropped = 0;
foreach (Calendar::liveFor($subject) as $id => $calendar) {
	if ($calendar->get('cln_name') === GATE_CALENDAR && !$calendar->get('cln_is_default')) {
		CalendarList::delete($subject, (int)$id, null);
		$dropped++;
	}
}
echo $cmd === 'drop' ? "dropped=$dropped\n" : 'calendar=' . (int)CalendarList::save($subject, 0, array('name' => GATE_CALENDAR))->key . "\n";
?>
