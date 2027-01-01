<?php
/** @joinery-test
 * name: entry_edit_keeps
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What an edit of a calendar entry keeps. An edit of every occurrence keeps
 * the day the series started, and a moved date moves the series, its days, its
 * end and its skipped dates by the same number of days. An entry over several
 * days, or past midnight, keeps its length whichever occurrences are edited
 * when the save names no end date, and has the one it names when it does. The
 * form and the calendar_entry action give the day it ends on. The form's time lists hold the times the entry has; the page of a new
 * entry says which date and person it is for. Deleting a series, or
 * the rest of one, takes the occurrences edited on their own with it. A series
 * that moves to another calendar takes them along, but not one that had been put
 * on a calendar of its own.
 *
 *   php tests/calendar/entry_edit_keeps_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/entries_class.php'));
require_once(PathHelper::getIncludePath('data/entry_exceptions_class.php'));
require_once(PathHelper::getIncludePath('logic/calendar_logic.php'));
require_once(PathHelper::getIncludePath('logic/calendar_entry_save_logic.php'));
require_once(PathHelper::getIncludePath('logic/calendar_entry_logic.php'));

$user = make_user('calkeeps');
$user->set('usr_timezone', 'America/New_York');
$user->save();
SessionControl::get_instance()->set_api_user($user->key);

function mine(): array {
	global $user;
	static $registered = array();
	$rows = array();
	foreach (new MultiCalendarEntry(array('subject_type' => 'user', 'subject_id' => $user->key), array('cal_entry_id' => 'ASC')) as $e) {
		if (!isset($registered[(int)$e->key])) { harness_register_row('cal_entries', 'cal_entry_id', (int)$e->key); }
		$registered[(int)$e->key] = true;
		$rows[(int)$e->key] = $e;
	}
	return $rows;
}
/** Make an entry through the save action, then widen it to end on a later day as an import does. */
function entry(array $fields, string $end_local = ''): CalendarEntry {
	$r = calendar_entry_save_logic($fields + array('title' => 'Keeps', 'start_time' => '09:00', 'end_time' => '10:00'));
	check(!$r->error, 'fixture saved', (string)$r->error);
	$rows = mine();
	$e = end($rows);
	if ($end_local !== '') {
		$e->set('cal_end_local', $end_local);
		$e->set('cal_end_utc', LibraryFunctions::convert_time($end_local, 'America/New_York', 'UTC', 'Y-m-d H:i:s'));
		$e->save();
	}
	return $e;
}
function edit(CalendarEntry $e, array $fields): LogicResult {
	return calendar_entry_save_logic(array('entry_id' => $e->key) + $fields + array('title' => 'Edited', 'start_time' => '09:00', 'end_time' => '10:00'));
}
function span(CalendarEntry $e): string {
	$e = new CalendarEntry($e->key, true);
	return substr($e->get('cal_start_local'), 0, 16) . ' to ' . substr($e->get('cal_end_local'), 0, 16);
}
function skipped(CalendarEntry $e): array {
	$dates = array();
	foreach (new MultiCalEntryException(array('cal_entry_id' => $e->key), array('cex_exception_date' => 'ASC')) as $x) {
		$dates[] = substr($x->get('cex_exception_date'), 0, 10);
	}
	return $dates;
}
function newest(): CalendarEntry {
	$rows = mine();
	return end($rows);
}

$mondays = array('type' => 'weekly', 'interval' => 1, 'days_of_week' => array(1), 'ends' => 'count', 'count' => 6);
$until = array('type' => 'weekly', 'interval' => 1, 'days_of_week' => array(1), 'ends' => 'date', 'end_date' => '2031-02-10');

section('All occurrences, the date left alone');
$weekly = entry(array('date' => '2031-01-06', 'recurrence' => $mondays));   // six Mondays, to February 10
check(substr($weekly->get('cal_recurrence_end_date'), 0, 10) === '2031-02-10', 'fixture: six Mondays end on February 10');
$r = edit($weekly, array('date' => '2031-01-27', 'occurrence_date' => '2031-01-27', 'scope' => 'all', 'start_time' => '11:00', 'end_time' => '12:00', 'recurrence' => $until));
check(!$r->error && span($weekly) === '2031-01-06 11:00 to 2031-01-06 12:00', 'a new time leaves the series starting where it did', $r->error . ' ' . span($weekly));
$again = new CalendarEntry($weekly->key, true);
check($again->compute_dates_in_range('2031-01-01', '2031-03-01') === array('2031-01-06', '2031-01-13', '2031-01-20', '2031-01-27', '2031-02-03', '2031-02-10'),
	'every earlier occurrence is still there', json_encode($again->compute_dates_in_range('2031-01-01', '2031-03-01')));
$r = edit($weekly, array('date' => '2031-01-27', 'occurrence_date' => '2031-01-27', 'scope' => 'all', 'recurrence' => array('ends' => 'count', 'count' => 3) + $until));
$again = new CalendarEntry($weekly->key, true);
check(substr($again->get('cal_recurrence_end_date'), 0, 10) === '2031-01-20', '"after 3 times" counts from the first occurrence', (string)$again->get('cal_recurrence_end_date'));

section('All occurrences, the date moved');
$weekly = entry(array('date' => '2031-01-06', 'recurrence' => $mondays));
calendar_entry_save_logic(array('entry_id' => $weekly->key, 'title' => 'Alone', 'date' => '2031-01-15', 'start_time' => '09:00', 'end_time' => '10:00',
	'occurrence_date' => '2031-01-13', 'scope' => 'this'));
$alone = newest();
_calendar_delete_recurring(new CalendarEntry($weekly->key, true), 'this', '2031-01-20');
check(skipped($weekly) === array('2031-01-13', '2031-01-20'), 'fixture: one occurrence on its own, one deleted', json_encode(skipped($weekly)));
$r = edit($weekly, array('date' => '2031-01-28', 'occurrence_date' => '2031-01-27', 'scope' => 'all', 'recurrence' => $until));
$again = new CalendarEntry($weekly->key, true);
check(!$r->error && span($weekly) === '2031-01-07 09:00 to 2031-01-07 10:00', 'moved a day later, the series starts a day later', $r->error . ' ' . span($weekly));
check($again->compute_dates_in_range('2031-01-01', '2031-03-01') === array('2031-01-07', '2031-01-14', '2031-01-21', '2031-01-28', '2031-02-04', '2031-02-11'),
	'it repeats on the new day, as many times as before', json_encode($again->compute_dates_in_range('2031-01-01', '2031-03-01')));
check(skipped($weekly) === array('2031-01-14', '2031-01-21'), 'the skipped dates moved with it', json_encode(skipped($weekly)));
$alone = new CalendarEntry($alone->key, true);
check(substr($alone->get('cal_parent_entry_date'), 0, 10) === '2031-01-14' && substr($alone->get('cal_start_local'), 0, 10) === '2031-01-15',
	'the occurrence edited on its own stays where it was put, in place of the moved date', (string)$alone->get('cal_parent_entry_date'));
$r = edit($weekly, array('date' => '2031-01-29', 'occurrence_date' => '2031-01-28', 'scope' => 'all', 'recurrence' => array('days_of_week' => array(3, 5), 'end_date' => '2031-02-28') + $until));
$again = new CalendarEntry($weekly->key, true);
check($again->get('cal_recurrence_days_of_week') === '3,5' && substr($again->get('cal_recurrence_end_date'), 0, 10) === '2031-02-28',
	'days and an end picked in the same save stand as picked', $again->get('cal_recurrence_days_of_week') . ' ' . $again->get('cal_recurrence_end_date'));

$monthly = entry(array('date' => '2031-01-10', 'recurrence' => array('type' => 'monthly', 'interval' => 1, 'ends' => 'never')));
$r = edit($monthly, array('date' => '2031-03-07', 'occurrence_date' => '2031-03-10', 'scope' => 'all', 'recurrence' => array('type' => 'monthly', 'interval' => 1, 'ends' => 'never')));
check(!$r->error && span($monthly) === '2031-01-07 09:00 to 2031-01-07 10:00', 'moved earlier, a monthly entry starts earlier', $r->error . ' ' . span($monthly));

$second_tuesday = array('type' => 'monthly', 'interval' => 1, 'week_of_month' => 2, 'days_of_week' => 2, 'ends' => 'never');
$tuesdays = entry(array('date' => '2031-01-14', 'recurrence' => $second_tuesday));
$r = edit($tuesdays, array('date' => '2031-03-12', 'occurrence_date' => '2031-03-11', 'scope' => 'all', 'recurrence' => $second_tuesday));
check($r->error === 'This repeat does not fall on March 12, 2031. Change the repeat to match.' && span($tuesdays) === '2031-01-14 09:00 to 2031-01-14 10:00',
	'"the second Tuesday" moved to a Wednesday is refused, and nothing changes', (string)$r->error);
$r = edit($tuesdays, array('date' => '2031-03-12', 'occurrence_date' => '2031-03-11', 'scope' => 'all', 'recurrence' => array('days_of_week' => 3) + $second_tuesday));
check(!$r->error, 'with the repeat changed to Wednesday it is saved', (string)$r->error);

section('This and future occurrences, the date moved');
$weekly = entry(array('date' => '2031-01-06', 'recurrence' => $mondays));
$r = edit($weekly, array('date' => '2031-01-28', 'occurrence_date' => '2031-01-27', 'scope' => 'future', 'recurrence' => $until));
$split = newest();
check(!$r->error && $split->compute_dates_in_range('2031-01-01', '2031-03-01') === array('2031-01-28', '2031-02-04', '2031-02-11'),
	'the days from there on move', $r->error . ' ' . json_encode($split->compute_dates_in_range('2031-01-01', '2031-03-01')));
$again = new CalendarEntry($weekly->key, true);
check($again->compute_dates_in_range('2031-01-01', '2031-03-01') === array('2031-01-06', '2031-01-13', '2031-01-20'), 'the ones before stay');

section('A series that stops repeating');
$weekly = entry(array('date' => '2031-01-06', 'recurrence' => $mondays));
edit($weekly, array('date' => '2031-01-27', 'occurrence_date' => '2031-01-27', 'scope' => 'all'));
check(span($weekly) === '2031-01-27 09:00 to 2031-01-27 10:00' && !(new CalendarEntry($weekly->key, true))->is_recurring_parent(),
	'is one entry on the date in the form', span($weekly));

section('An entry over several days keeps its length');
$trip = entry(array('date' => '2031-05-05', 'all_day' => true), '2031-05-08 00:00:00');   // May 5, 6 and 7
edit($trip, array('date' => '2031-05-05', 'all_day' => true));
check(span($trip) === '2031-05-05 00:00 to 2031-05-08 00:00', 'an all-day entry of three days, renamed', span($trip));
edit($trip, array('date' => '2031-05-12', 'all_day' => true));
check(span($trip) === '2031-05-12 00:00 to 2031-05-15 00:00', 'moved a week', span($trip));
edit($trip, array('date' => '2031-05-12', 'start_time' => '08:00', 'end_time' => '17:00'));
check(span($trip) === '2031-05-12 08:00 to 2031-05-14 17:00', 'given times, it still ends on its third day', span($trip));
edit($trip, array('date' => '2031-05-12', 'all_day' => true));
check(span($trip) === '2031-05-12 00:00 to 2031-05-15 00:00', 'and all day again, three days', span($trip));

$shift = entry(array('date' => '2031-06-02', 'start_time' => '22:00', 'end_time' => '23:00'), '2031-06-03 06:00:00');
$r = edit($shift, array('date' => '2031-06-02', 'start_time' => '22:00', 'end_time' => '06:00'));
check(!$r->error && span($shift) === '2031-06-02 22:00 to 2031-06-03 06:00', 'a night shift is saved, and ends the next morning', $r->error . ' ' . span($shift));
$stored = new CalendarEntry($shift->key, true);
check($stored->get('cal_end_utc') === '2031-06-03 10:00:00', 'at the right instant', (string)$stored->get('cal_end_utc'));
edit($shift, array('date' => '2031-06-02', 'start_time' => '09:00', 'end_time' => '10:00'));
check(span($shift) === '2031-06-02 09:00 to 2031-06-02 10:00', 'moved into the day, it is an hour long', span($shift));
$r = edit($shift, array('date' => '2031-06-02', 'start_time' => '22:00', 'end_time' => '06:00'));
check((bool)$r->error, 'an entry within one day still needs its end after its start');

section('For each choice of occurrences');
foreach (array('this', 'future', 'all') as $scope) {
	$shifts = entry(array('date' => '2031-07-07', 'start_time' => '22:00', 'end_time' => '23:00', 'recurrence' => $mondays), '2031-07-08 06:00:00');
	$r = edit($shifts, array('date' => '2031-07-14', 'occurrence_date' => '2031-07-14', 'scope' => $scope, 'start_time' => '21:30', 'end_time' => '05:30', 'recurrence' => $until));
	$saved = $scope === 'all' ? $shifts : newest();
	$want = $scope === 'all' ? '2031-07-07 21:30 to 2031-07-08 05:30' : '2031-07-14 21:30 to 2031-07-15 05:30';
	check(!$r->error && span($saved) === $want, "$scope: the night shift ends the next morning", $r->error . ' ' . span($saved));
}

section('A save that names an end date');
$trip = entry(array('date' => '2031-05-05', 'end_date' => '2031-05-07', 'all_day' => true));
check(span($trip) === '2031-05-05 00:00 to 2031-05-08 00:00', 'three days, all day', span($trip));
edit($trip, array('date' => '2031-05-05', 'end_date' => '2031-05-09', 'all_day' => true));
check(span($trip) === '2031-05-05 00:00 to 2031-05-10 00:00', 'made longer', span($trip));
edit($trip, array('date' => '2031-05-06', 'end_date' => '2031-05-06', 'all_day' => true));
check(span($trip) === '2031-05-06 00:00 to 2031-05-07 00:00', 'made one day', span($trip));
edit($trip, array('date' => '2031-05-06', 'end_date' => '2031-05-07', 'start_time' => '20:00', 'end_time' => '23:00'));
check(span($trip) === '2031-05-06 20:00 to 2031-05-07 23:00', 'given times and a second day, it lasts over a day', span($trip));
edit($trip, array('date' => '2031-05-06', 'end_date' => null, 'start_time' => '20:00', 'end_time' => '21:00'));
check(span($trip) === '2031-05-06 20:00 to 2031-05-07 21:00', 'an end date of null is none named', span($trip));
$days_shown = function (CalendarEntry $e): string {
	$shown = calendar_entry_logic(array('entry_id' => $e->key))->data['entry'];
	return $shown['date'] . ' ' . $shown['start_time'] . ' to ' . $shown['end_date'] . ' ' . $shown['end_time'];
};
check($days_shown($trip) === '2031-05-06 20:00:00 to 2031-05-07 21:00:00', 'calendar_entry gives the day it ends on', $days_shown($trip));
edit($trip, array('date' => '2031-05-06', 'end_date' => '2031-05-08', 'all_day' => true));
check($days_shown($trip) === '2031-05-06 00:00:00 to 2031-05-08 00:00:00', 'and the last day of an all-day one', $days_shown($trip));
$weekly_on = array('ends' => 'never') + $until;
foreach (array('this' => '2031-07-15 00:00 to 2031-07-18 00:00', 'future' => '2031-07-15 00:00 to 2031-07-18 00:00', 'all' => '2031-07-08 00:00 to 2031-07-11 00:00') as $scope => $want) {
	$weekend = entry(array('date' => '2031-07-07', 'end_date' => '2031-07-08', 'all_day' => true, 'recurrence' => $mondays));
	$r = edit($weekend, array('date' => '2031-07-15', 'end_date' => '2031-07-17', 'occurrence_date' => '2031-07-14', 'scope' => $scope, 'all_day' => true, 'recurrence' => $weekly_on));
	$saved = $scope === 'all' ? $weekend : newest();
	check(!$r->error && span($saved) === $want, "$scope: a day later and a day longer", $r->error . ' ' . span($saved));
}
$r = edit($weekend, array('date' => '2031-07-15', 'end_date' => '2033-07-15', 'occurrence_date' => '2031-07-15', 'scope' => 'this', 'all_day' => true, 'recurrence' => $weekly_on));
check(!$r->error && span(newest()) === '2031-07-15 00:00 to 2033-07-16 00:00', 'one occurrence on its own may be longer than a year', $r->error . ' ' . span(newest()));
$n = count(mine());
$r = edit($weekend, array('date' => '2031-07-22', 'end_date' => '2033-07-22', 'occurrence_date' => '2031-07-22', 'scope' => 'future', 'all_day' => true, 'recurrence' => $weekly_on));
check($r->error === 'A repeating entry can last a year at most.' && count(mine()) === $n && span($weekend) === '2031-07-08 00:00 to 2031-07-11 00:00', 'the rest of a series may not, and nothing changes', $r->error . ' ' . span($weekend));

section('Deleting takes the occurrences edited on their own with it');
/** A series of six Mondays from January 6, with the 13th and the 27th edited on their own. */
function edited_series(array $repeat): array {
	$series = entry(array('date' => '2031-01-06', 'recurrence' => $repeat));
	$alone = array();
	// The 13th moved past the 20th, the 27th moved before it: the date replaced decides, not the date moved to.
	foreach (array('2031-01-13' => '2031-01-22', '2031-01-27' => '2031-01-16') as $date => $moved_to) {
		edit($series, array('title' => 'Alone', 'date' => $moved_to, 'occurrence_date' => $date, 'scope' => 'this'));
		$alone[$date] = newest();
	}
	return array(new CalendarEntry($series->key, true), $alone);
}
function kept(array $alone): string {
	$dates = array();
	foreach ($alone as $date => $e) {
		if (!(new CalendarEntry($e->key, true))->get('cal_delete_time')) { $dates[] = $date; }
	}
	return implode(' ', $dates);
}
require_once(PathHelper::getIncludePath('logic/calendar_entry_delete_logic.php'));
list($series, $alone) = edited_series($mondays);
check(kept($alone) === '2031-01-13 2031-01-27', 'fixture: two occurrences on their own', kept($alone));
$r = calendar_entry_delete_logic(array('entry_id' => $series->key, 'scope' => 'this', 'occurrence_date' => '2031-02-03'));
check(!$r->error && kept($alone) === '2031-01-13 2031-01-27', 'one occurrence deleted leaves both', $r->error . ' ' . kept($alone));
$r = calendar_entry_delete_logic(array('entry_id' => $series->key, 'scope' => 'future', 'occurrence_date' => '2031-01-20'));
$again = new CalendarEntry($series->key, true);
check(!$r->error && kept($alone) === '2031-01-13' && !$again->get('cal_delete_time') && substr($again->get('cal_recurrence_end_date'), 0, 10) === '2031-01-19',
	'January 20 and after: the one for the 27th goes, wherever it was moved to, and the one for the 13th stays', $r->error . ' ' . kept($alone));
$r = calendar_entry_delete_logic(array('entry_id' => $series->key, 'scope' => 'all'));
check(!$r->error && kept($alone) === '' && (new CalendarEntry($series->key, true))->get('cal_delete_time'), 'all occurrences: none is left', $r->error . ' ' . kept($alone));

list($series, $alone) = edited_series($mondays);
$r = edit($series, array('date' => '2031-01-21', 'occurrence_date' => '2031-01-20', 'scope' => 'future', 'recurrence' => $until));
$split = newest();
$moved = new CalendarEntry($alone['2031-01-27']->key, true);
check(!$r->error && (int)$moved->get('cal_parent_entry_id') === (int)$split->key && substr($moved->get('cal_parent_entry_date'), 0, 10) === '2031-01-28'
	&& substr($moved->get('cal_start_local'), 0, 10) === '2031-01-16',
	'a series split in two: the later one belongs to the new half, for its own moved date, and stays where it was put',
	$r->error . ' ' . $moved->get('cal_parent_entry_id') . ' ' . $moved->get('cal_parent_entry_date'));
calendar_entry_delete_logic(array('entry_id' => $split->key, 'scope' => 'all'));
check(kept($alone) === '2031-01-13', 'and goes with that half', kept($alone));

section('The form');
function form_page(array $get): string {
	$_SERVER['REQUEST_URI'] = '/profile/calendar';
	$_GET = $get;
	$params = array();
	ob_start();
	include(PathHelper::getIncludePath('views/profile/calendar.php'));
	$_GET = array();
	return (string)ob_get_clean();
}
section('Another calendar, for some occurrences or all of them');
$subject = CalendarSubject::user((int)$user->key);
$ids = array('main' => (int)Calendar::defaultFor($subject)->key);
foreach (array('Work', 'Home', 'Trips') as $name) { $ids[$name] = (int)CalendarList::save($subject, 0, array('name' => $name))->key; }
$on = function ($id) use ($ids) { return array_search((int)(new CalendarEntry((int)$id, true))->get('cal_cln_calendar_id'), $ids, true); };
/** A Monday series on Work, its occurrence of January 13 edited and left there, that of the 20th edited and put on Home. */
$series = function () use ($mondays, $ids): array {
	$s = entry(array('date' => '2031-01-06', 'calendar_id' => $ids['Work'], 'recurrence' => $mondays));
	$made = array($s);
	foreach (array('2031-01-13' => null, '2031-01-20' => $ids['Home']) as $date => $calendar) {
		edit($s, array('date' => $date, 'occurrence_date' => $date, 'scope' => 'this') + ($calendar ? array('calendar_id' => $calendar) : array()));
		$made[] = newest();
	}
	return $made;
};
list($s, $with, $apart) = $series();
check($on($s->key) === 'Work' && $on($with->key) === 'Work' && $on($apart->key) === 'Home', 'one occurrence: on the series\' calendar, or the one picked', json_encode(array($on($s->key), $on($with->key), $on($apart->key))));
edit($s, array('date' => '2031-01-13', 'occurrence_date' => '2031-01-13', 'scope' => 'future', 'calendar_id' => $ids['Trips'], 'recurrence' => $until));
$later = newest();
check($on($s->key) === 'Work' && $on($later->key) === 'Trips' && $on($with->key) === 'Trips' && $on($apart->key) === 'Home',
	'this and future: the later ones move, with an edited one that was beside them; the earlier and the one put elsewhere stay', json_encode(array($on($s->key), $on($later->key), $on($with->key), $on($apart->key))));
list($s, $with, $apart) = $series();
edit($s, array('date' => '2031-01-27', 'occurrence_date' => '2031-01-27', 'scope' => 'all', 'calendar_id' => $ids['Trips'], 'recurrence' => $until));
check($on($s->key) === 'Trips' && $on($with->key) === 'Trips' && $on($apart->key) === 'Home', 'all: the same for the whole series', json_encode(array($on($s->key), $on($with->key), $on($apart->key))));
edit($s, array('date' => '2031-01-06', 'calendar_id' => $ids['main'], 'recurrence' => $until));
check($on($s->key) === 'main' && $on($with->key) === 'main' && $on($apart->key) === 'Home', 'and for an edit of the series itself', json_encode(array($on($s->key), $on($with->key), $on($apart->key))));
edit($s, array('date' => '2031-01-27', 'occurrence_date' => '2031-01-27', 'scope' => 'future', 'recurrence' => $until));
check($on(newest()->key) === 'main', 'no calendar sent: the later ones stay on the series\' own', (string)$on(newest()->key));

$quarter = entry(array('date' => '2031-08-04', 'start_time' => '09:15', 'end_time' => '10:45'), '2031-08-05 10:50:00');
$html = form_page(array('edit_entry' => $quarter->key));
check(preg_match('~<option value="09:15:00"[^>]*selected~', $html) === 1, 'a start off the half hour is in the list, and chosen');
check(preg_match('~<option value="10:50:00"[^>]*selected~', $html) === 1, 'so is the end');
// Only an empty form for a new entry takes what "More options" carried over (assets/js/calendar-page.js).
$page_data = function (string $html): array {
	return preg_match('~id="calendar-page-config"[^>]*>(.*?)</script>~s', $html, $m) ? (array)json_decode($m[1], true) : array();
};
$edit_data = $page_data($html);
check(array_key_exists('new_entry_date', $edit_data) && $edit_data['new_entry_date'] === null, 'the page of an entry being edited asks for nothing carried over', json_encode($edit_data));
$new = form_page(array('d' => '2031-08-04'));
check(($page_data($new)['new_entry_date'] ?? null) === '2031-08-04' && ($page_data($new)['viewer'] ?? null) === (int)$user->key,
	'that of a new entry names its date and who is asking', json_encode($page_data($new)));
check(strpos($new, 'id="cal-popup-status"') !== false, 'the view popover has a line for a cancelled or tentative entry');
/** The start and end date a page's full form shows. */
$dates_in = function (string $html): string {
	$out = array();
	foreach (array('entry_date', 'entry_end_date') as $name) {
		$out[] = preg_match('~<input[^>]*name="' . $name . '"[^>]*>~', $html, $tag) && preg_match('~ value="([^"]*)"~', $tag[0], $m) ? $m[1] : 'none';
	}
	return implode(' to ', $out);
};
check($dates_in($new) === '2031-08-04 to 2031-08-04', 'a new entry ends on the day it starts', $dates_in($new));
check($dates_in(form_page(array('edit_entry' => $trip->key))) === '2031-05-06 to 2031-05-08', 'an all-day entry shows its last day', $dates_in(form_page(array('edit_entry' => $trip->key))));
$third = form_page(array('parent_id' => $weekend->key, 'occurrence_date' => '2031-07-29'));
check($dates_in($third) === '2031-07-29 to 2031-07-31', 'one occurrence its own two dates, not those of the first', $dates_in($third));

harness_finish();
