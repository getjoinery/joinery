<?php
/** @joinery-test
 * name: calendars
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/calendars_class.php, public_html/includes/calendar/CalendarList.php, public_html/logic/calendar_list_logic.php, public_html/logic/calendar_save_logic.php, public_html/logic/calendar_delete_logic.php, public_html/logic/calendar_source_save_logic.php]
 */
/**
 * A member's several calendars (docs/calendar.md § Several calendars):
 *
 *   - the first calendar is made once and takes over the entries that name none;
 *   - what the system and the AI add goes to the default, and stays where the
 *     member moved it;
 *   - an entry that names no live calendar counts as on the default everywhere;
 *   - a hidden calendar or source leaves the page, and still takes up time,
 *     sends reminders and is in the summary;
 *   - a stranger learns nothing about a member's calendars;
 *   - changes to the list made at the same moment leave one default and no two
 *     calendars with one name;
 *   - deleting a calendar moves or deletes what is on it and nothing else.
 *
 * Every member here is made by this test.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
$has_session = vault_ensure_session();
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));

$db = DbConnector::get_instance()->get_db_link();
$saved_session = array('usr_user_id' => $_SESSION['usr_user_id'] ?? null, 'loggedin' => $_SESSION['loggedin'] ?? null,
	'permission' => $_SESSION['permission'] ?? null);
harness_defer(function () use ($saved_session) {
	foreach ($saved_session as $k => $v) { if ($v === null) { unset($_SESSION[$k]); } else { $_SESSION[$k] = $v; } }
});

/** A new member, signed in. Deleting the account at the end takes the calendars with it. */
function member(string $label) {
	$user = make_user('cals' . $label);
	sign_in($user);
	return $user;
}
function sign_in($user): void {
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = (int)$user->get('usr_permission');
	CalendarLevel::forget();
}
function call(string $action, array $in = array()): LogicResult {
	return harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $in);
}
/** An entry through the API's own door; its id. */
function entry(string $title, array $in = array()): int {
	$r = call('calendar_entry_save', $in + array('date' => '2031-08-04', 'title' => $title, 'all_day' => '0',
		'start_time' => '09:00', 'end_time' => '10:00', 'timezone' => 'UTC', 'blocks' => '1'));
	if ($r->error !== null) { throw new RuntimeException('calendar_entry_save: ' . $r->error); }
	return (int)$r->data['entry_id'];
}
function make_calendar(string $name, array $in = array()): int {
	$r = call('calendar_save', $in + array('name' => $name));
	if ($r->error !== null) { throw new RuntimeException('calendar_save: ' . $r->error); }
	return (int)$r->data['calendar_id'];
}
/** What is stored on an entry, not what it counts as. */
function row(int $entry_id): array {
	return DbConnector::get_instance()->get_db_link()
		->query('SELECT * FROM cal_entries WHERE cal_entry_id = ' . $entry_id)->fetch(PDO::FETCH_ASSOC);
}
function on(int $entry_id): ?int {
	$id = row($entry_id)['cal_cln_calendar_id'];
	return $id === null ? null : (int)$id;
}
function calendar_rows($user): array {
	return DbConnector::get_instance()->get_db_link()->query("SELECT * FROM cln_calendars WHERE cln_subject_type = 'user' AND cln_subject_id = "
		. (int)$user->key . ' ORDER BY cln_calendar_id')->fetchAll(PDO::FETCH_ASSOC);
}
/** The list as name => [default, hidden, entries]. */
function listed(?LogicResult $r = null): array {
	$out = array();
	foreach (($r ?? call('calendar_list'))->data['calendars'] as $c) { $out[$c['name']] = array($c['is_default'], $c['hidden'], $c['entries']); }
	return $out;
}
function feed(): array {
	$r = call('calendar_feed', array('start' => '2031-08-01 00:00:00', 'end' => '2031-09-01 00:00:00'));
	$out = array();
	foreach ($r->data['items'] as $item) { $out[$item['title']] = $item; }
	ksort($out);
	return $out;
}
/** A member as they were before they had a calendar: entries that name none. */
function without_calendars($user): void {
	$db = DbConnector::get_instance()->get_db_link();
	$db->exec("UPDATE cal_entries SET cal_cln_calendar_id = NULL WHERE cal_subject_type = 'user' AND cal_subject_id = " . (int)$user->key);
	foreach (calendar_rows($user) as $c) { (new Calendar((int)$c['cln_calendar_id'], true))->permanent_delete(); }
}
const WEEKLY = array('recurrence' => array('type' => 'weekly', 'interval' => 1, 'days_of_week' => array(1), 'ends' => 'never'));

// ---------------------------------------------------------------------------
section('The first calendar');

$a = member('first');
$subject = CalendarSubject::user((int)$a->key);
$live = entry('Live');
$gone = entry('Gone');
call('calendar_entry_delete', array('entry_id' => $gone));
without_calendars($a);
$seen = feed();
check(calendar_rows($a) === array() && count($seen) === 1 && $seen['Live']['calendar_id'] === null,
	'reading the feed makes no calendar, and the entry has the default look', json_encode($seen));
$first = Calendar::defaultFor($subject);
check(count(calendar_rows($a)) === 1 && $first->get('cln_name') === 'My Calendar' && $first->get('cln_color') === 'blue' && !$first->get('cln_is_hidden'),
	'asked for, it is made: My Calendar, blue, shown', json_encode(calendar_rows($a)));
check(on($live) === (int)$first->key && on($gone) === (int)$first->key, 'and takes over every entry without one, a deleted one included');
check((int)Calendar::defaultFor($subject)->key === (int)$first->key && count(calendar_rows($a)) === 1, 'asking again makes no second');

without_calendars($a);
harness_page_view(function () use ($subject) { return Calendar::defaultFor($subject); });
check(count(calendar_rows($a)) === 1, 'a page view may be what makes it');
without_calendars($a);
DbConnector::transaction(function () use ($subject) { Calendar::defaultFor($subject); });
check(count(calendar_rows($a)) === 1, 'and so may a request in the middle of a transaction');

$second = make_calendar('Second');
$db->exec("UPDATE cln_calendars SET cln_is_default = FALSE WHERE cln_subject_id = " . (int)$a->key . " AND cln_subject_type = 'user'");
$oldest = (int)calendar_rows($a)[0]['cln_calendar_id'];
check((int)Calendar::defaultFor($subject)->key === $oldest, 'calendars and no default: the oldest becomes it');

// ---------------------------------------------------------------------------
section('What names no calendar goes to the default');

$b = member('default');
$plain = entry('By hand');
$list = call('calendar_list')->data['calendars'];
$mine = (int)$list[0]['id'];
check(count($list) === 1 && on($plain) === $mine, 'an entry saved with no calendar is on the default');
$ai = function (string $title, string $ref) use ($b): int {
	return (int)CalendarEntryImporter::upsert((int)$b->key, array('title' => $title, 'start_local' => '2031-08-05 09:00:00', 'end_local' => '2031-08-05 10:00:00',
		'timezone' => 'UTC', 'all_day' => false, 'source' => 'assistant', 'source_ref' => $ref))->key;
};
$ai1 = $ai('From the AI', 'ref-1');
$work = make_calendar('Work', array('is_default' => '1'));
$ai2 = $ai('From the AI later', 'ref-2');
check(on($ai1) === $mine && on($ai2) === $work && on($plain) === $mine, 'after the default changes, new ones go to the new one and old ones stay');
check(listed() === array('My Calendar' => array(false, false, 2), 'Work' => array(true, false, 1)), 'there is one default', json_encode(listed()));
$trips = make_calendar('Trips');
call('calendar_entry_save', array('entry_id' => $ai1, 'calendar_id' => $trips, 'date' => '2031-08-05', 'title' => 'From the AI', 'all_day' => '0', 'start_time' => '09:00', 'end_time' => '10:00', 'timezone' => 'UTC'));
check(on($ai1) === $trips && $ai('The AI again', 'ref-1') === $ai1 && on($ai1) === $trips, 'one the member moved stays where they put it when the AI updates it');
$db->exec('UPDATE cln_calendars SET cln_delete_time = now() WHERE cln_calendar_id = ' . $trips);
check($ai('The AI once more', 'ref-1') === $ai1 && on($ai1) === $work, 'and one whose calendar was deleted is updated, and lands on the default');

$stranger = make_user('calsstranger');
$theirs = (int)Calendar::defaultFor(CalendarSubject::user((int)$stranger->key))->key;
$e = new CalendarEntry($plain, true);
$e->set('cal_cln_calendar_id', $theirs);
$said = null;
try { $e->save(); } catch (CalendarEntryException $x) { $said = $x->getMessage(); }
check($said === 'Calendar not found.' && on($plain) === $mine, 'an entry cannot be saved onto somebody else\'s calendar', (string)$said);

// ---------------------------------------------------------------------------
section('An entry on no live calendar counts as on the default');

$c = member('reading');
$none = entry('Names none');
$lost = entry('On a deleted one');
$home = entry('On Home', array('calendar_id' => make_calendar('Home', array('color' => 'green'))));
$default = Calendar::defaultFor(CalendarSubject::user((int)$c->key));
$old = make_calendar('Old');
$db->exec('UPDATE cal_entries SET cal_cln_calendar_id = NULL WHERE cal_entry_id = ' . $none);
$db->exec('UPDATE cal_entries SET cal_cln_calendar_id = ' . $old . ' WHERE cal_entry_id = ' . $lost);
$db->exec('UPDATE cln_calendars SET cln_delete_time = now() WHERE cln_calendar_id = ' . $old);
$counts_as = function () use ($default): array {
	$seen = feed();
	return array(
		'feed'     => array_column(array_intersect_key($seen, array('Names none' => 1, 'On a deleted one' => 1)), 'calendar_id'),
		'list'     => listed()['My Calendar'][2],
		'query'    => count(new MultiCalendarEntry(array('on_calendar' => new Calendar((int)$default->key, true), 'deleted' => false))),
		'download' => call('calendar_export', array('calendar_id' => (int)$default->key))->data['count'],
	);
};
$got = $counts_as();
check($got === array('feed' => array((int)$default->key, (int)$default->key), 'list' => 2, 'query' => 2, 'download' => 2),
	'its color, the number, a query and the download all say so', json_encode($got));
$seen = feed();
check($seen['Names none']['color'] === '#2563eb' && $seen['On Home']['color'] === '#15803d', 'each in the color of its calendar', json_encode(array_column($seen, 'color')));
call('calendar_save', array('calendar_id' => (int)$default->key, 'hidden' => '1'));
check(array_keys(feed()) === array('On Home'), 'and clearing the default\'s checkbox hides them', json_encode(array_keys(feed())));
call('calendar_save', array('calendar_id' => (int)$default->key, 'hidden' => '0'));
CalendarList::delete(CalendarSubject::user((int)$c->key), on($home), null);
$got = $counts_as();
check($got['list'] === 2 && $got['query'] === 2 && $got['download'] === 2, 'the same for a member whose only calendar is the default', json_encode($got));

without_calendars($c);
call('calendar_entry_delete', array('entry_id' => $none));
check(row($none)['cal_delete_time'] !== null && calendar_rows($c) === array(), 'putting an entry in the trash makes no calendar');

// ---------------------------------------------------------------------------
section('The list');

$d = member('list');
call('calendar_list');
$refused = function (string $action, array $in): string { return (string)call($action, $in)->error; };
$work = make_calendar('  Work   trips ');
check(array_keys(listed()) === array('My Calendar', 'Work trips'), 'a name is stored without stray spaces', json_encode(listed()));
check($refused('calendar_save', array('name' => 'WORK TRIPS')) === 'You already have a calendar called Work trips.', 'a name taken, in other letter case, is refused');
check($refused('calendar_save', array('name' => '  ')) === 'Give the calendar a name.' && $refused('calendar_save', array('color' => 'red')) === 'Give the calendar a name.', 'an empty one and none at all too');
check(strpos($refused('calendar_save', array('name' => str_repeat('é', 101))), 'at most 100') !== false && $refused('calendar_save', array('name' => str_repeat('é', 100))) === '', '100 characters fit and 101 do not');
check($refused('calendar_save', array('calendar_id' => $work, 'name' => 'work trips')) === '', 'a calendar may keep its own name');
check($refused('calendar_save', array('name' => 'X', 'color' => 'mauve')) !== '', 'a color that is not one of the ten is refused');
$colors = array_column(call('calendar_list')->data['calendars'], 'color');
check($colors === array('blue', 'sky', 'teal'), 'a new one gets the first color not in use', json_encode($colors));
$main = (int)calendar_rows($d)[0]['cln_calendar_id'];
check($refused('calendar_delete', array('calendar_id' => $main, 'entries' => 'delete')) === 'This is your default calendar. Make another one the default first.', 'the default cannot be deleted');
check($refused('calendar_save', array('calendar_id' => $main, 'is_default' => '0')) !== '' && listed()['My Calendar'][0], 'nor just stop being it');
check($refused('calendar_delete', array('calendar_id' => $work)) !== '' && isset(listed()['work trips']), 'a delete has to say what happens to the entries');
check($refused('calendar_delete', array('calendar_id' => $work, 'entries' => 'move', 'move_to' => $work)) !== '', 'which cannot move to the calendar that goes');
foreach (array('calendar_save' => array('name' => 'Mine now'), 'calendar_delete' => array('entries' => 'delete'), 'calendar_export' => array(),
	'calendar_entry_save' => array('date' => '2031-08-04', 'title' => 'x', 'all_day' => '1')) as $action => $in) {
	check($refused($action, $in + array('calendar_id' => $theirs)) === 'Calendar not found.', $action . ': somebody else\'s calendar is not found');
}
check($refused('calendar_delete', array('calendar_id' => $work, 'entries' => 'move', 'move_to' => $theirs)) === 'Calendar not found.', 'nor can entries move to one');
$series = entry('Weekly', WEEKLY);
$before = array(row($series), $db->query('SELECT COUNT(*) FROM cex_entry_exceptions WHERE cex_cal_entry_id = ' . $series)->fetchColumn());
foreach (array('this', 'future', 'all') as $scope) {
	$r = call('calendar_entry_save', array('entry_id' => $series, 'occurrence_date' => '2031-08-18', 'scope' => $scope, 'date' => '2031-08-18', 'title' => 'Changed',
		'all_day' => '0', 'start_time' => '11:00', 'end_time' => '12:00', 'timezone' => 'UTC', 'calendar_id' => $theirs) + WEEKLY);
	check($r->error === 'Calendar not found.' && $before === array(row($series), $db->query('SELECT COUNT(*) FROM cex_entry_exceptions WHERE cex_cal_entry_id = ' . $series)->fetchColumn()),
		'refused on a series (' . $scope . '), nothing of the series has changed', (string)$r->error);
}

// ---------------------------------------------------------------------------
section('Hidden means hidden on the page, nothing else');

$e = member('hidden');
$pref = CalendarPreference::get_for((int)$e->key);
$pref->set('cpr_reminder_default_minutes', 30);
$pref->set('cpr_summary_frequency', 'daily');
$pref->set('cpr_summary_hour', 7);
$pref->save();
$e->set('usr_timezone', 'UTC');
$e->save();
$secret = make_calendar('Secret');
$id = entry('On the hidden one', array('calendar_id' => $secret));
entry('Shown');
$r = call('calendar_save', array('calendar_id' => $secret, 'hidden' => '1'));
check(listed($r)['Secret'][1] === true && array_keys(feed()) === array('Shown'), 'the feed leaves it out', json_encode(array_keys(feed())));
$subject = CalendarSubject::user((int)$e->key);
$day = array('2031-08-04 00:00:00', '2031-08-05 00:00:00');
$db->exec("UPDATE cal_entries SET cal_start_utc = '2031-08-04 15:00:00', cal_end_utc = '2031-08-04 16:00:00' WHERE cal_entry_id = " . $id);
check(CalendarItemSourceRegistry::getBusyBlocks($subject, $day[0], $day[1]) === array(array('start' => '2031-08-04 09:00:00', 'end' => '2031-08-04 10:00:00'), array('start' => '2031-08-04 15:00:00', 'end' => '2031-08-04 16:00:00')),
	'it still takes up time', json_encode(CalendarItemSourceRegistry::getBusyBlocks($subject, $day[0], $day[1])));
$preview = array_column(call('availability_preview', array('start' => $day[0], 'end' => $day[1]))->data['items'], 'title');
check(in_array('On the hidden one', $preview, true), 'and is in the availability preview', json_encode($preview));
$due = array();
foreach ((new CalendarEmailEngine('2031-08-04 14:45:00'))->dueReminders() as $x) { if ((int)$x['user']->key === (int)$e->key) { $due[] = $x['entry']->get('cal_title'); } }
check($due === array('On the hidden one'), 'its reminder is sent', json_encode($due));
$mail = '';
$engine = new CalendarEmailEngine('2031-08-04 07:30:00');
foreach ($engine->dueSummaries() as $x) { if ((int)$x['user']->key === (int)$e->key) { $mail .= json_encode($x); $found = $x; } }
check(isset($found) && in_array('On the hidden one', array_map(function ($i) { return $i->title; }, CalendarItemSourceRegistry::getItems($subject, $day[0], $day[1])), true),
	'and it is among what the summary is made from');
entry('Put there by hand', array('calendar_id' => $secret));
check(listed()['Secret'][1] === false, 'saving an entry onto it by hand shows it again');
call('calendar_save', array('calendar_id' => $secret, 'hidden' => '1', 'is_default' => '1'));
CalendarEntryImporter::upsert((int)$e->key, array('title' => 'AI', 'start_local' => '2031-08-06 09:00:00', 'end_local' => '2031-08-06 10:00:00', 'timezone' => 'UTC', 'all_day' => false, 'source' => 'assistant', 'source_ref' => null));
check(listed()['Secret'] === array(true, true, 3), 'what the AI adds does not touch the checkbox', json_encode(listed()));

// A source of its own, as a plugin adds one.
class ShiftsSource implements CalendarItemSource {
	public static function getKey(): string { return 'shifts'; }
	public function label(CalendarSubject $subject): ?string { return 'Shifts'; }
	public static function color(): string { return '#0f766e'; }
	public function getItems(CalendarSubject $subject, string $start_utc, string $end_utc, string $visibility): array {
		return array(new CalendarItem(array('start_utc' => '2031-08-07 09:00:00', 'end_utc' => '2031-08-07 10:00:00', 'title' => 'Night shift')));
	}
}
class NothingSource extends ShiftsSource {
	public static function getKey(): string { return 'nothing'; }
	public function label(CalendarSubject $subject): ?string { return null; }
	public function getItems(CalendarSubject $subject, string $start_utc, string $end_utc, string $visibility): array { return array(); }
}
class UnnamedSource implements CalendarItemSource {
	public static function getKey(): string { return 'unnamed'; }
	public function getItems(CalendarSubject $subject, string $start_utc, string $end_utc, string $visibility): array { return array(); }
}
$native = CalendarItemSourceRegistry::getSources()['native'];
CalendarItemSourceRegistry::useSources(array('native' => $native, 'shifts' => new ShiftsSource(), 'nothing' => new NothingSource(), 'unnamed' => new UnnamedSource()));
$sources = call('calendar_list')->data['sources'];
check(array_column($sources, 'name', 'key') === array('shifts' => 'Shifts', 'unnamed' => 'unnamed') && $sources[0]['hex'] === '#0f766e',
	'a source is listed by its name, one without a name by its key, one with nothing for the member not at all', json_encode($sources));
check(isset(feed()['Night shift']), 'its items are on the page');
$r = call('calendar_source_save', array('source' => 'shifts', 'hidden' => 'true'));
$seen = feed();
check($r->error === null && $r->data['sources'][0]['hidden'] === true && !isset($seen['Night shift']), 'until its checkbox is cleared', json_encode(array($r->error, $r->data['sources'] ?? null, array_keys($seen))));
check(count(CalendarItemSourceRegistry::getBusyBlocks($subject, '2031-08-07 00:00:00', '2031-08-08 00:00:00')) === 1, 'when it still takes up time');
call('calendar_source_save', array('source' => 'shifts', 'hidden' => 'false'));
check(isset(feed()['Night shift']), 'and ticking it brings them back');
check((string)call('calendar_source_save', array('source' => 'nothing', 'hidden' => '1'))->error !== '', 'a source that is not listed is refused');
CalendarItemSourceRegistry::resetCache();

// ---------------------------------------------------------------------------
section('What others see');

foreach (CalendarItemSourceRegistry::getItems($subject, '2031-08-01 00:00:00', '2031-09-01 00:00:00', CalendarItem::VIS_BUSY) as $item) {
	$told[] = array($item->calendar_id, $item->title, $item->toArray()["calendar_id"]);
}
check(count($told) === 4 && array_unique($told, SORT_REGULAR) === array(array(null, null, null)), 'a busy item names no calendar and has no color', json_encode($told));
$weekly = new CalendarEntry(entry('Series', WEEKLY), true);
$asked = $weekly->get_instances_for_range('2031-08-01 00:00:00', '2031-08-09 00:00:00', CalendarItem::VIS_DETAILS);
check(count($asked) === 1 && $asked[0]->calendar_id === null && $asked[0]->toArray()['color'] === CalendarItem::TYPE_COLORS['personal'], 'a series expanded without calendars, as the reminder pass does, has neither', json_encode($asked));
$light = array();
foreach (Calendar::COLORS as $name => $hex) {
	$l = 0;
	foreach (array(0.2126, 0.7152, 0.0722) as $i => $weight) { $v = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255; $l += $weight * ($v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4)); }
	if (1.05 / ($l + 0.05) < 4.5) { $light[] = $name; }
}
check(count(Calendar::COLORS) === 10 && $light === array(), 'white can be read on all ten colors', json_encode($light));

if (PluginHelper::isPluginActive('bookings')) {
	$names = function () { return array_column(call('calendar_list')->data['sources'], 'name', 'key'); };
	check(!isset($names()['bookings']), 'a member with no bookings has no checkbox for them');
	$bkn = new Booking(NULL);
	$bkn->set('bkn_usr_user_id_booked', (int)$e->key);
	$bkn->set('bkn_start_time', '2031-08-20 09:00:00');
	$bkn->set('bkn_end_time', '2031-08-20 09:30:00');
	$bkn->save();
	harness_register_model('Booking', (int)$bkn->key);
	check(($names()['bookings'] ?? null) === 'Bookings', 'a host with a booking and no booking type has one', json_encode($names()));
} else {
	harness_skip('the Bookings checkbox', 'bookings is not active here');
}

// ---------------------------------------------------------------------------
section('Deleting a calendar');

$f = member('delete');
$work = make_calendar('Work');
$home = make_calendar('Home');
$plain = entry('Plain', array('calendar_id' => $work));
$other = entry('Other', array('calendar_id' => $home));
$trashed = entry('Trashed', array('calendar_id' => $work));
call('calendar_entry_delete', array('entry_id' => $trashed));
$r = call('calendar_delete', array('calendar_id' => $work, 'entries' => 'move', 'move_to' => $home));
check($r->error === null && listed($r) === array('My Calendar' => array(true, false, 0), 'Home' => array(false, false, 2)) && on($plain) === $home && on($trashed) === $home && row($trashed)['cal_delete_time'] !== null,
	'move: its entries are on the other one, what was in the trash still there', json_encode(listed($r)));
check(make_calendar('Work') > 0, 'and its name is free again');

// A series from a file, one occurrence changed in the file and one here; the one
// changed here is put on Home. Beside it a repeat this calendar cannot express.
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
	. "BEGIN:VEVENT\r\nUID:ser@example.test\r\nSUMMARY:Class\r\nDTSTART:20310804T090000Z\r\nDTEND:20310804T100000Z\r\nRRULE:FREQ=WEEKLY;BYDAY=MO\r\nEND:VEVENT\r\n"
	. "BEGIN:VEVENT\r\nUID:ser@example.test\r\nRECURRENCE-ID:20310811T090000Z\r\nSUMMARY:Class late\r\nDTSTART:20310811T110000Z\r\nDTEND:20310811T120000Z\r\nEND:VEVENT\r\n"
	. "BEGIN:VEVENT\r\nUID:odd@example.test\r\nSUMMARY:Odd\r\nDTSTART:20310804T130000Z\r\nDTEND:20310804T140000Z\r\nRRULE:FREQ=MONTHLY;BYDAY=1MO,3MO\r\nEND:VEVENT\r\n"
	. "BEGIN:VEVENT\r\nUID:odd@example.test\r\nRECURRENCE-ID:20310818T130000Z\r\nSUMMARY:Odd moved\r\nDTSTART:20310819T130000Z\r\nDTEND:20310819T140000Z\r\nEND:VEVENT\r\n"
	. "END:VCALENDAR\r\n";
$subject = CalendarSubject::user((int)$f->key);
$from_file = function (int $calendar) use ($ics, $subject): array { return IcsImporter::importText($ics, array('import_into' => (string)$calendar), $subject, 'UTC'); };
$by_title = function () use ($db, $f): array {
	return $db->query("SELECT cal_title, cal_entry_id, cal_cln_calendar_id, cal_parent_entry_id, cal_parent_entry_date, cal_uid, cal_source_event_id FROM cal_entries WHERE cal_subject_type = 'user'
		AND cal_delete_time IS NULL AND cal_subject_id = " . (int)$f->key . ' ORDER BY cal_entry_id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
};
$school = make_calendar('School');
$s = $from_file($school);
check($s['created'] === 4, 'four events from the file', json_encode($s));
$put = function (string $title, int $calendar) use ($by_title, $db) { $db->exec('UPDATE cal_entries SET cal_cln_calendar_id = ' . $calendar . ' WHERE cal_entry_id = ' . $by_title()[$title]['cal_entry_id']); };
$put('Class late', $home);
$put('Odd moved', $home);
$untouched = row($plain);
$r = call('calendar_delete', array('calendar_id' => $school, 'entries' => 'delete'));
$now = $by_title();
check($r->error === null && array_keys($now) === array('Plain', 'Other', 'Class late', 'Odd moved'), 'delete: what is on it goes, an occurrence put on another calendar stays', json_encode(array_keys($now)));
$loose = true;
foreach (array('Class late', 'Odd moved') as $t) { foreach (array('cal_parent_entry_id', 'cal_parent_entry_date', 'cal_uid', 'cal_source_event_id') as $k) { $loose = $loose && $now[$t][$k] === null; } }
check($loose, 'as an entry of its own', json_encode($now));
check(row($plain) === $untouched, 'an entry with no id of its own is as it was');
$s = $from_file($home);
check($s['created'] === 4 && isset($by_title()['Class'], $by_title()['Odd']), 'and importing the file again brings the series back', json_encode($s));

$g = member('private');
vault_fixture_server_vault((int)$g->key);
$work = make_calendar('Work');
$r = call('calendar_level_change', array('level' => ProtectionLevel::PRIVATE_));
$id = entry('Sealed', array('calendar_id' => $work));
$also = entry('Sealed too', array('calendar_id' => $work));
VaultUnlock::close((int)$g->key);
$main = (int)calendar_rows($g)[0]['cln_calendar_id'];
$sealed = row($id)['cal_content_sealed'];
$r = call('calendar_delete', array('calendar_id' => $work, 'entries' => 'move', 'move_to' => $main));
check($sealed && $r->error === null && on($id) === $main, 'a Private calendar is moved off while it is locked', (string)$r->error);
call('calendar_save', array('calendar_id' => make_calendar('Next'), 'is_default' => '1'));
$r = call('calendar_delete', array('calendar_id' => $main, 'entries' => 'delete'));
check($r->error === null && row($id)['cal_delete_time'] !== null && row($also)['cal_delete_time'] !== null, 'and deleted with its entries', (string)$r->error);
unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
CalendarSubject::user((int)$g->key)->purge();
check(calendar_rows($g) === array(), 'when the account goes, so do the calendars');

// ---------------------------------------------------------------------------
section('Two at the same moment');

if (!function_exists('proc_open')) {
	harness_skip('changes at the same moment', 'proc_open is off');
	harness_finish();
}
$worker = harness_scratch_dir('calendars') . '/worker.php';
file_put_contents($worker, str_replace('__ROOT__', PathHelper::getRootDir(), <<<'WORKER'
<?php
require_once('__ROOT__/includes/PathHelper.php');
list(, $user_id, $op, $in) = $argv;
$in = json_decode($in, true);
SessionControl::get_instance()->set_api_user((int)$user_id);
$_SERVER['REQUEST_METHOD'] = 'POST';
$subject = CalendarSubject::user((int)$user_id);
echo DbConnector::get_instance()->get_db_link()->query('SELECT pg_backend_pid()')->fetchColumn() . "\n";
try {
	if ($op === 'first') {
		echo 'ok ' . Calendar::defaultFor($subject)->key;
	} else {
		require_once(PathHelper::getIncludePath('logic/' . $op . '_logic.php'));
		$r = ($op . '_logic')($in);
		echo $r->error === null ? 'ok' : $r->error;
	}
} catch (Throwable $e) {
	echo get_class($e) . ': ' . $e->getMessage();
}
WORKER));

/**
 * Two requests at once. $hold takes what both need, and lets go only when each
 * has been seen waiting. Returns what each said.
 */
function at_once($user, callable $hold, array $first, array $second, bool $commit = true): array {
	global $worker;
	$db = DbConnector::get_instance()->get_db_link();
	$db->beginTransaction();
	$hold($db);
	$pids = $runs = array();
	foreach (array($first, $second) as $job) {
		$p = proc_open(array(PHP_BINARY, $worker, (string)$user->key, $job[0], json_encode($job[1] ?? array())), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		$pids[] = (int)fgets($pipes[1]);
		$runs[] = array($p, $pipes);
	}
	$waiting = $db->prepare('SELECT COUNT(DISTINCT pid) FROM pg_locks WHERE NOT granted AND pid IN (?, ?)');
	for ($i = 0, $n = 0; $i < 500 && $n < 2; $i++) { usleep(10000); $waiting->execute($pids); $n = (int)$waiting->fetchColumn(); }
	$commit ? $db->commit() : $db->rollBack();
	$said = array('waited' => $n);
	foreach ($runs as list($p, $pipes)) {
		$said[] = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
		proc_close($p);
	}
	return $said;
}

$h = member('race');
$subject = CalendarSubject::user((int)$h->key);
$hold_list = function () use ($subject) { Calendar::lockFor($subject); };
$old = entry('Old one');
without_calendars($h);
$said = at_once($h, function ($db) use ($h) {
	$db->exec("INSERT INTO cln_calendars (cln_subject_type, cln_subject_id, cln_name, cln_color, cln_is_hidden, cln_is_default) VALUES ('user', " . (int)$h->key . ", 'Held', 'blue', FALSE, TRUE)");
}, array('first'), array('first'), false);
$rows = calendar_rows($h);
check($said['waited'] === 2 && count($rows) === 1 && $said[0] === 'ok ' . $rows[0]['cln_calendar_id'] && $said[1] === $said[0] && on($old) === (int)$rows[0]['cln_calendar_id'],
	'two that ask for the first calendar get the same one', json_encode($said));
$main = (int)$rows[0]['cln_calendar_id'];
$one = make_calendar('One');
$two = make_calendar('Two');
$said = at_once($h, $hold_list, array('calendar_save', array('calendar_id' => $one, 'is_default' => '1')), array('calendar_save', array('calendar_id' => $two, 'is_default' => '1')));
$defaults = array_keys(array_filter(listed(), function ($c) { return $c[0]; }));
check($said === array('waited' => 2, 'ok', 'ok') && count($defaults) === 1 && $defaults[0] !== 'My Calendar', 'two that make a default both succeed, and one default is left', json_encode(array($said, $defaults)));

call('calendar_save', array('calendar_id' => $main, 'is_default' => '1'));
$said = at_once($h, $hold_list, array('calendar_delete', array('calendar_id' => $one, 'entries' => 'delete')), array('calendar_save', array('calendar_id' => $one, 'is_default' => '1')));
$defaults = array_keys(array_filter(listed(), function ($c) { return $c[0]; }));
$won = array($said[0], $said[1]);
check($said['waited'] === 2 && count($defaults) === 1 && ($won === array('ok', 'Calendar not found.') || $won === array('This is your default calendar. Make another one the default first.', 'ok')),
	'one deleted while it is made the default: one of the two is refused, and there is a default', json_encode(array($said, $defaults)));

$said = at_once($h, $hold_list, array('calendar_save', array('name' => 'Same')), array('calendar_save', array('name' => 'same')));
$same = array_filter(array_keys(listed()), function ($n) { return strtolower($n) === 'same'; });
check($said['waited'] === 2 && count($same) === 1 && count(array_keys(array($said[0], $said[1]), 'ok', true)) === 1, 'two with one name: one is made', json_encode($said));

call('calendar_save', array('calendar_id' => $main, 'is_default' => '1'));
call('calendar_save', array('calendar_id' => $two, 'hidden' => '1'));
$said = at_once($h, $hold_list, array('calendar_entry_save', array('date' => '2031-08-04', 'title' => 'Raced', 'all_day' => '1', 'calendar_id' => $two)), array('calendar_delete', array('calendar_id' => $two, 'entries' => 'delete')));
$left = $db->query("SELECT COUNT(*) FROM cal_entries WHERE cal_title = 'Raced' AND cal_subject_id = " . (int)$h->key)->fetchColumn();
check($said['waited'] === 2 && $said[0] === 'ok' && $said[1] === 'ok' && (int)$left === 1, 'an entry saved on a hidden calendar beside a delete of it: both finish', json_encode($said));

harness_finish();
