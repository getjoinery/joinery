<?php
/** @joinery-test
 * name: calendar_import_into
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/calendar/IcsImporter.php, public_html/includes/calendar/CalendarList.php]
 */
/**
 * Importing an .ics into one of the member's calendars, from what either form
 * sends (IcsImporter::importText(); docs/calendar.md § Importing):
 *
 *   - which calendar is asked and never guessed; a new one takes the name typed,
 *     else the file's own, and is made only when something goes onto it;
 *   - the same file again adds nothing, on whichever calendar its entries are;
 *   - with "Move entries I already have" an event goes to the chosen calendar with
 *     its occurrences, except one the member had put somewhere else, and nothing
 *     that is not the event's moves;
 *   - every event in the file is accounted for, also when events move;
 *   - the setup wizard's step stays open after an import, to show its result.
 *
 * Every member here is made by this test.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();

function member(string $label): CalendarSubject {
	$user = make_user('imp' . $label);
	SessionControl::get_instance()->set_api_user((int)$user->key);
	return CalendarSubject::user((int)$user->key);
}
function event(string $uid, string $title, string $start, string $more = ''): string {
	$end = substr($start, 0, 9) . sprintf('%02d', (int)substr($start, 9, 2) + 1) . substr($start, 11);
	return "BEGIN:VEVENT\r\nUID:$uid\r\nSUMMARY:$title\r\nDTSTART:$start\r\nDTEND:$end\r\n" . $more . "END:VEVENT\r\n";
}
function ics(string $events, ?string $name = null): string {
	return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . ($name === null ? '' : "X-WR-CALNAME:$name\r\n") . $events . "END:VCALENDAR\r\n";
}
function import(CalendarSubject $subject, string $ics, $into, array $more = array()): array {
	return IcsImporter::importText($ics, $more + array('import_into' => (string)$into), $subject, 'UTC');
}
/** created, moved, already there */
function counts(array $s): array { return array($s['created'] ?? null, $s['moved'] ?? null, $s['skipped_duplicate'] ?? null); }
/** title => the calendar it is on, by name */
function where(CalendarSubject $subject): array {
	$live = Calendar::liveFor($subject);
	$out = array();
	foreach (new MultiCalendarEntry(array('subject_type' => $subject->type, 'subject_id' => $subject->id, 'deleted' => false), array('cal_entry_id' => 'ASC')) as $e) {
		$on = Calendar::onWhich($e->get('cal_cln_calendar_id'), $live);
		$out[(string)$e->get('cal_title')] = $on ? (string)$on->get('cln_name') : null;
	}
	return $out;
}
function names(CalendarSubject $subject): array { return array_values(CalendarList::options($subject)); }
function id_of(CalendarSubject $subject, string $title): int {
	return (int)(new MultiCalendarEntry(array('subject_type' => $subject->type, 'subject_id' => $subject->id, 'deleted' => false, 'cal_title' => $title)))->first()->key;
}
function put(int $entry_id, Calendar $on): void {
	$e = new CalendarEntry($entry_id, true);
	$e->set('cal_cln_calendar_id', (int)$on->key);
	$e->save();
}

// ---------------------------------------------------------------------------
section('Which calendar is asked');

$a = member('ask');
$main = Calendar::defaultFor($a);
$one = ics(event('one@example.test', 'One', '20310804T090000Z'), 'Ann\\, Bob\\; and co');
check(import($a, $one, '')['error'] === 'Choose which calendar to import into.', 'nothing chosen is an error, also with one calendar');
check(import($a, $one, 999999999)['error'] === 'Calendar not found.', 'so is a calendar that is not there');
$theirs = member('theirs');
$not_mine = (int)Calendar::defaultFor($theirs)->key;
SessionControl::get_instance()->set_api_user($a->id);
check(import($a, $one, $not_mine)['error'] === 'Calendar not found.', 'or somebody else\'s');
check(import($a, 'hello', (int)$main->key)['error'] === 'That does not look like a calendar (.ics) file.', 'a file that is no calendar is refused');
check(import($a, ics(event('x@example.test', 'X', '20310804T090000Z')), 'new')['error'] === 'Give the new calendar a name.', 'a new calendar needs a name from one of the two');
check(import($a, $one, 'new', array('new_calendar_name' => 'my calendar'))['error'] === 'You already have a calendar called My Calendar.', 'and one that is free');
check(where($a) === array() && names($a) === array('My Calendar'), 'none of that left an entry or a calendar', json_encode(array(where($a), names($a))));

$s = import($a, ics('', 'Empty'), 'new');
check(!isset($s['error']) && $s['calendar_id'] === null && names($a) === array('My Calendar') && IcsImporter::resultLine($s) === 'Imported 0 entries.', 'a file with no events makes no calendar', IcsImporter::resultLine($s));
$s = import($a, $one, 'new');
check(where($a) === array('One' => 'Ann, Bob; and co'), 'the name left blank: the file\'s own', json_encode(where($a)));
check(IcsImporter::resultLine($s) === 'Imported 1 entry into Ann, Bob; and co.', 'the result names the calendar', IcsImporter::resultLine($s));
$s = import($a, $one, 'new', array('new_calendar_name' => 'Again'));
check(counts($s) === array(0, 0, 1) && count(names($a)) === 2 && IcsImporter::resultLine($s) === 'Imported 0 entries. 1 already on your calendars.', 'the same file again, into a new one: nothing new, no calendar', IcsImporter::resultLine($s));
import($a, ics(event('long@example.test', 'Long name', '20310805T090000Z'), str_repeat('ü', 130)), 'new');
check(in_array(str_repeat('ü', 100), names($a), true), 'a file\'s name is cut to 100 characters', json_encode(names($a)));

CalendarList::save($a, (int)$main->key, array('hidden' => true));
$s = import($a, ics(event('two@example.test', 'Two', '20310806T090000Z')), (int)$main->key);
check(!Calendar::liveFor($a)[(int)$main->key]->get('cln_is_hidden'), 'importing into a hidden calendar shows it again');
$note = $db->query("SELECT evl_note FROM evl_event_logs WHERE evl_event = 'calendar_ics_import' AND evl_usr_user_id = " . $a->id . ' ORDER BY evl_event_log_id DESC LIMIT 1')->fetchColumn();
check(strpos((string)$note, 'into calendar ' . $main->key) !== false && strpos((string)$note, 'My Calendar') === false, 'the record of the import holds the calendar\'s id and not its name', (string)$note);

$id300 = str_repeat('a', 290);
$long = ics(event($id300 . '1@example.test', 'Long id 1', '20310807T090000Z') . event($id300 . '2@example.test', 'Long id 2', '20310807T110000Z'));
check(counts(import($a, $long, (int)$main->key)) === array(2, 0, 0), 'two events whose ids differ after 255 characters both come in');
check(counts(import($a, $long, (int)$main->key)) === array(0, 0, 2), 'and are recognised the next time');

// ---------------------------------------------------------------------------
section('Moving what is already here');

$b = member('move');
$main = Calendar::defaultFor($b);
$work = CalendarList::save($b, 0, array('name' => 'Work'));
$home = CalendarList::save($b, 0, array('name' => 'Home'));
$file = ics(event('ser@example.test', 'Class', '20310804T090000Z', "RRULE:FREQ=WEEKLY;BYDAY=MO\r\n")
	. event('ser@example.test', 'Class late', '20310811T110000Z', "RECURRENCE-ID:20310811T090000Z\r\n")
	. event('ser@example.test', 'Class at Home', '20310818T110000Z', "RECURRENCE-ID:20310818T090000Z\r\n")
	. event('odd@example.test', 'Odd', '20310804T130000Z', "RRULE:FREQ=MONTHLY;BYDAY=1MO,3MO\r\n")
	. event('odd@example.test', 'Odd moved', '20310819T130000Z', "RECURRENCE-ID:20310818T130000Z\r\n")
	. event('plain@example.test', 'Plain', '20310805T090000Z'));
check(counts(import($b, $file, (int)$main->key)) === array(6, 0, 0), 'six events come in');
require_once(PathHelper::getIncludePath('logic/calendar_entry_save_logic.php'));
$monday = array('recurrence' => array('type' => 'weekly', 'interval' => 1, 'days_of_week' => array(1), 'ends' => 'never'));
$by_hand = function (array $in): void {
	$r = calendar_entry_save_logic($in + array('start_time' => '15:00', 'end_time' => '16:00', 'timezone' => 'UTC'));
	if ($r->error !== null) { throw new RuntimeException($r->error); }
};
$by_hand(array('entry_id' => id_of($b, 'Class'), 'occurrence_date' => '2031-08-25', 'scope' => 'this', 'date' => '2031-08-25', 'title' => 'Class edited here'));
$by_hand(array('title' => 'Mine', 'date' => '2031-08-06'));
$by_hand(array('title' => 'Mine too', 'date' => '2031-08-06'));
put(id_of($b, 'Class at Home'), $home);
$before = where($b);

$s = import($b, $file, (int)$work->key);
check(counts($s) === array(0, 0, 6) && where($b) === $before, 'without the box they stay where they are');
$s = import($b, $file, (int)$work->key, array('move_existing' => '1'));
check(where($b) == array('Class' => 'Work', 'Class late' => 'Work', 'Class at Home' => 'Home', 'Odd' => 'Work', 'Odd moved' => 'Work', 'Plain' => 'Work',
	'Class edited here' => 'Work', 'Mine' => 'My Calendar', 'Mine too' => 'My Calendar'),
	'with it each event moves with its occurrences, one put elsewhere stays, and so does everything else', json_encode(where($b)));
check(counts($s) === array(0, 6, 0) && IcsImporter::resultLine($s) === 'Imported 0 entries into Work. 6 moved there.', 'all six events of the file count as moved', IcsImporter::resultLine($s));
$s = import($b, $file, (int)$work->key, array('move_existing' => '1'));
check(counts($s) === array(0, 0, 6) && IcsImporter::resultLine($s) === 'Imported 0 entries. 6 already there.', 'a second time they are already there', IcsImporter::resultLine($s));
$note = (string)$db->query("SELECT evl_note FROM evl_event_logs WHERE evl_event = 'calendar_ics_import' AND evl_usr_user_id = " . $b->id . " AND evl_note LIKE '%moved 6%' ORDER BY evl_event_log_id DESC LIMIT 1")->fetchColumn();
check($note !== '' && stripos($note, 'unaccounted') === false, 'the record accounts for every event', $note);

$s = import($b, ics(event('plain@example.test', 'Plain', '20310805T090000Z') . event('fresh@example.test', 'Fresh', '20310805T110000Z')), 'new', array('new_calendar_name' => 'Trips', 'move_existing' => '1'));
check(counts($s) === array(1, 1, 0) && array_intersect_key(where($b), array('Plain' => 1, 'Fresh' => 1)) === array('Plain' => 'Trips', 'Fresh' => 'Trips'), 'a known event moves and a new one comes in, onto a calendar made for them', json_encode(where($b)));
check(IcsImporter::resultLine($s) === 'Imported 1 entry into Trips. 1 moved there.', 'and the result says both', IcsImporter::resultLine($s));

$mine = id_of($b, 'Mine');
$s = import($b, ics(event(IcsHelper::uid('cal', $mine), 'Mine', '20310806T150000Z')), (int)$home->key, array('move_existing' => '1'));
check(counts($s) === array(0, 1, 0) && where($b)['Mine'] === 'Home' && where($b)['Mine too'] === 'My Calendar', 'an entry made here is known by the id it is downloaded with; moving it moves no other', json_encode(where($b)));

$by_hand(array('entry_id' => id_of($b, 'Class'), 'occurrence_date' => '2031-09-01', 'scope' => 'future', 'date' => '2031-09-01', 'title' => 'Class from September') + $monday);
$s = import($b, $file, (int)$main->key, array('move_existing' => '1'));
check(where($b)['Class'] === 'My Calendar' && where($b)['Class from September'] === 'Work', 'the later half of a series split here is not the file\'s any more, and stays', json_encode(where($b)));

$db->exec("UPDATE cal_entries SET cal_delete_time = now() WHERE cal_entry_id = " . id_of($b, 'Class'));
$put = where($b);
$s = import($b, ics(event('ser@example.test', 'Class', '20310804T090000Z', "RRULE:FREQ=WEEKLY;BYDAY=MO\r\n")), (int)$home->key, array('move_existing' => '1'));
check(counts($s) === array(0, 0, 1) && where($b) === $put, 'where only edited occurrences of a deleted series are left, nothing moves', json_encode(array(counts($s), where($b))));

// An edited occurrence downloaded without its series is an event of its own: moving it moves nothing else.
$c = member('part');
$main = Calendar::defaultFor($c);
foreach (array('Work', 'Trips', 'Archive') as $name) { $on[$name] = CalendarList::save($c, 0, array('name' => $name)); }
$repeat = function (string $uid, string $title, string $rule) {
	return event($uid, $title, '20310804T090000Z', $rule . "\r\n")
		. event($uid, $title . ' 1', '20310811T140000Z', "RECURRENCE-ID:20310811T090000Z\r\n")
		. event($uid, $title . ' 2', '20310818T140000Z', "RECURRENCE-ID:20310818T090000Z\r\n");
};
foreach (array('Series' => 'RRULE:FREQ=WEEKLY;BYDAY=MO', 'Strange' => 'RRULE:FREQ=MONTHLY;BYDAY=1MO,2MO,3MO') as $title => $rule) {
	import($c, ics($repeat($title . '@example.test', $title, $rule)), (int)$on['Work']->key);
	put(id_of($c, $title . ' 1'), $on['Trips']);
	$alone = IcsExporter::build($c, Calendar::liveFor($c)[(int)$on['Trips']->key])['ics'];
	put(id_of($c, $title . ' 1'), $on['Work']);
	$s = import($c, $alone, (int)$on['Archive']->key, array('move_existing' => '1'));
	$is = array_intersect_key(where($c), array($title => 1, $title . ' 1' => 1, $title . ' 2' => 1));
	check(counts($s) === array(0, 1, 0) && $is == array($title => 'Work', $title . ' 1' => 'Archive', $title . ' 2' => 'Work'),
		'an edited occurrence of ' . $title . ' moves by itself', json_encode(array(counts($s), $is)));
}

// The setup wizard's import: the first entry makes its step done, and the result is shown on that same step.
$step = SetupSteps::get('calendar');
$owner = new User($b->id, true);
check(SetupSteps::statusFor($step, $owner) === SetupSteps::STATUS_GREEN && !empty($step['render_when_done']), 'the setup step is done after an import and still shows its result');

harness_finish();
