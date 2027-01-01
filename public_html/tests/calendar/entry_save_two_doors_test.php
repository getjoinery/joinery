<?php
/** @joinery-test
 * name: entry_save_two_doors
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The calendar form (calendar_logic, a page POST) and the calendar_entry_save
 * action are two doors onto one save, _calendar_save_entry(). The same entry
 * sent through each is stored identically, and each refuses the same things.
 *
 *   php tests/calendar/entry_save_two_doors_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));
require_once(PathHelper::getIncludePath('logic/calendar_logic.php'));
require_once(PathHelper::getIncludePath('logic/calendar_entry_save_logic.php'));

$user = make_user('caldoors');
$user->set('usr_timezone', 'America/New_York');
$user->save();
$session = SessionControl::get_instance();
$session->set_api_user($user->key);
$subject = CalendarSubject::user($user->key);

function form_save(array $fields): LogicResult {
    $_SERVER['REQUEST_URI'] = '/profile/calendar';
    $_POST = array_merge(['save_entry' => '1'], $fields);
    $result = calendar_logic($_POST);
    $_POST = [];
    return $result;
}
function api_save(array $fields): LogicResult {
    return calendar_entry_save_logic($fields);
}
function entry_count($subject): int {
    return count(new MultiCalendarEntry(['subject_type' => $subject->type, 'subject_id' => $subject->id]));
}
function newest($subject): ?CalendarEntry {
    $last = null;
    foreach (new MultiCalendarEntry(['subject_type' => $subject->type, 'subject_id' => $subject->id]) as $e) {
        if (!$last || $e->key > $last->key) { $last = $e; }
    }
    if ($last) { harness_register_row('cal_entries', 'cal_entry_id', (int)$last->key); }
    return $last;
}
// What a save decides, as stored.
function stored(CalendarEntry $e): array {
    $out = [];
    foreach (['cal_title', 'cal_start_utc', 'cal_end_utc', 'cal_start_local', 'cal_end_local', 'cal_timezone',
              'cal_all_day', 'cal_blocks_availability', 'cal_recurrence_type', 'cal_recurrence_interval',
              'cal_recurrence_days_of_week', 'cal_recurrence_week_of_month', 'cal_recurrence_end_date',
              'cal_reminder_minutes', 'cal_location', 'cal_link', 'cal_notes', 'cal_type'] as $c) {
        $v = $e->get($c);
        $out[$c] = is_bool($v) ? (int)$v : ($v === null ? null : (string)$v);
    }
    return $out;
}

// Each case: the form's fields and the action's fields for the same entry.
$cases = [
    'a timed entry in another zone' => [
        ['entry_title' => 'Same', 'entry_date' => '2031-03-04', 'entry_start' => '09:00', 'entry_end' => '10:30',
         'entry_timezone' => 'Europe/Paris', 'entry_blocks' => '1', 'entry_reminder' => '15',
         'entry_location' => 'Room 4', 'entry_link' => 'https://example.com/a', 'entry_notes' => 'Bring notes'],
        ['title' => 'Same', 'date' => '2031-03-04', 'start_time' => '09:00', 'end_time' => '10:30',
         'timezone' => 'Europe/Paris', 'blocks' => true, 'reminder_minutes' => '15',
         'location' => 'Room 4', 'link' => 'https://example.com/a', 'notes' => 'Bring notes'],
    ],
    'an all-day entry that does not block' => [
        ['entry_title' => 'Same', 'entry_date' => '2031-03-05', 'entry_all_day' => '1', 'entry_reminder' => '',
         'entry_location' => '', 'entry_link' => '', 'entry_notes' => ''],
        ['title' => 'Same', 'date' => '2031-03-05', 'all_day' => true, 'blocks' => false, 'reminder_minutes' => '',
         'location' => '', 'link' => '', 'notes' => ''],
    ],
    'weekly on several days, days sent out of order and twice' => [
        ['entry_title' => 'Same', 'entry_date' => '2031-03-06', 'entry_start' => '08:00', 'entry_end' => '09:00', 'entry_blocks' => '1',
         'entry_repeats' => '1', 'rec_frequency' => 'weekly', 'rec_interval' => '2', 'rec_days' => ['4', '1', '4', '9'],
         'rec_ends' => 'date', 'rec_end_date' => '2031-06-01', 'entry_reminder' => '', 'entry_location' => '', 'entry_link' => '', 'entry_notes' => ''],
        ['title' => 'Same', 'date' => '2031-03-06', 'start_time' => '08:00', 'end_time' => '09:00', 'reminder_minutes' => '',
         'location' => '', 'link' => '', 'notes' => '',
         'recurrence' => ['type' => 'weekly', 'interval' => 2, 'days_of_week' => [4, 1, 4, 9], 'ends' => 'date', 'end_date' => '2031-06-01']],
    ],
    'monthly on the second Tuesday, ending after five times' => [
        ['entry_title' => 'Same', 'entry_date' => '2031-03-11', 'entry_start' => '14:00', 'entry_end' => '15:00', 'entry_blocks' => '1',
         'entry_repeats' => '1', 'rec_frequency' => 'monthly', 'rec_interval' => '1', 'rec_monthly_mode' => 'week', 'rec_week' => '2', 'rec_dow' => '2',
         'rec_ends' => 'count', 'rec_count' => '5', 'entry_reminder' => '', 'entry_location' => '', 'entry_link' => '', 'entry_notes' => ''],
        ['title' => 'Same', 'date' => '2031-03-11', 'start_time' => '14:00', 'end_time' => '15:00', 'reminder_minutes' => '',
         'location' => '', 'link' => '', 'notes' => '',
         'recurrence' => ['type' => 'monthly', 'interval' => 1, 'week_of_month' => 2, 'days_of_week' => 2, 'ends' => 'count', 'count' => 5]],
    ],
    'monthly by weekday with a weekday out of range' => [
        ['entry_title' => 'Same', 'entry_date' => '2031-03-12', 'entry_start' => '14:00', 'entry_end' => '15:00', 'entry_blocks' => '1',
         'entry_repeats' => '1', 'rec_frequency' => 'monthly', 'rec_monthly_mode' => 'week', 'rec_week' => '1', 'rec_dow' => '12',
         'entry_reminder' => '', 'entry_location' => '', 'entry_link' => '', 'entry_notes' => ''],
        ['title' => 'Same', 'date' => '2031-03-12', 'start_time' => '14:00', 'end_time' => '15:00', 'reminder_minutes' => '',
         'location' => '', 'link' => '', 'notes' => '',
         'recurrence' => ['type' => 'monthly', 'week_of_month' => 1, 'days_of_week' => [12]]],
    ],
];

section('The same entry through each door is stored the same');
foreach ($cases as $label => [$form, $api]) {
    $n = entry_count($subject);
    $r = form_save($form);
    $from_form = (bool)$r->redirect && entry_count($subject) === $n + 1 ? stored(newest($subject)) : null;
    $r = api_save($api);
    $from_api = !$r->error && entry_count($subject) === $n + 2 ? stored(newest($subject)) : null;
    check($from_form !== null && $from_api !== null, "$label: both doors saved it", (string)$r->error);
    check($from_form === $from_api, "$label: stored identically",
        json_encode(array_diff_assoc((array)$from_form, (array)$from_api)) . ' vs ' . json_encode(array_diff_assoc((array)$from_api, (array)$from_form)));
}
$weekly = null;
foreach (new MultiCalendarEntry(['subject_type' => $subject->type, 'subject_id' => $subject->id]) as $e) {
    if ($e->get('cal_recurrence_type') === 'weekly') { $weekly = $e; }
}
check($weekly && $weekly->get('cal_recurrence_days_of_week') === '1,4', 'weekly days are stored once each, in order, in range',
    $weekly ? (string)$weekly->get('cal_recurrence_days_of_week') : 'no weekly entry');

section('A zone name in another letter case');
$r = api_save(['title' => 'Lower', 'date' => '2031-03-20', 'start_time' => '09:00', 'end_time' => '10:00', 'timezone' => 'america/chicago']);
$lower = newest($subject);
check(!$r->error && $lower->get('cal_timezone') === 'America/Chicago', 'is accepted and stored as the zone data spells it', (string)$r->error);

section('Each door refuses the same things, and writes nothing');
$base_form = ['entry_title' => 'No', 'entry_date' => '2031-04-01', 'entry_start' => '09:00', 'entry_end' => '10:00',
              'entry_reminder' => '', 'entry_location' => '', 'entry_link' => '', 'entry_notes' => ''];
$base_api  = ['title' => 'No', 'date' => '2031-04-01', 'start_time' => '09:00', 'end_time' => '10:00'];
$refusals = [
    'a zone that is an offset, not a name' => [['entry_timezone' => '+05:00'], ['timezone' => '+05:00'], 'Unknown time zone.'],
    'a zone that does not exist'           => [['entry_timezone' => 'Mars/Olympus'], ['timezone' => 'Mars/Olympus'], 'Unknown time zone.'],
    'an end before the start'              => [['entry_end' => '08:00'], ['end_time' => '08:00'], 'Enter a start and end time (end after start), or mark it all-day.'],
    'a time that is not a time'            => [['entry_start' => '9am'], ['start_time' => '9am'], 'Enter a start and end time (end after start), or mark it all-day.'],
    'a date that is not a date'            => [['entry_date' => '04/01/2031'], ['date' => '04/01/2031'], 'Enter a valid date.'],
    'a link that is not a web address'     => [['entry_link' => 'javascript:alert(1)'], ['link' => 'javascript:alert(1)'], null],
];
foreach ($refusals as $label => [$form_change, $api_change, $message]) {
    $n = entry_count($subject);
    $rf = form_save(array_merge($base_form, $form_change));
    $ra = api_save(array_merge($base_api, $api_change));
    $form_errors = (array)($rf->data['errors'] ?? []);
    check(!$rf->redirect && $form_errors && (bool)$ra->error, "$label: both doors refuse");
    check(in_array($ra->error, $form_errors, true) && ($message === null || $ra->error === $message), "$label: with the same sentence",
        json_encode($form_errors) . ' vs ' . json_encode($ra->error));
    check(entry_count($subject) === $n, "$label: nothing written");
}

section('An entry that is gone cannot be edited through either door');
form_save(array_merge($base_form, ['entry_title' => 'Doomed']));
$doomed = newest($subject);
$doomed->soft_delete();
$n = entry_count($subject);
$rf = form_save(array_merge($base_form, ['entry_id' => (string)$doomed->key, 'entry_title' => 'Back from the dead']));
$ra = api_save(array_merge($base_api, ['entry_id' => $doomed->key, 'title' => 'Back from the dead']));
check(!$rf->redirect && in_array('Entry not found.', (array)($rf->data['errors'] ?? []), true), 'the form refuses a deleted entry');
check($ra->error === 'Entry not found.', 'the action refuses a deleted entry', (string)$ra->error);
$again = new CalendarEntry($doomed->key, true);
check($again->get('cal_title') === 'Doomed' && entry_count($subject) === $n, 'the deleted entry is unchanged and nothing was created');
$rf = form_save(array_merge($base_form, ['entry_id' => '2147480000']));
$ra = api_save(array_merge($base_api, ['entry_id' => 2147480000]));
check(!$rf->redirect && $ra->error === 'Entry not found.' && entry_count($subject) === $n, 'an id that was never an entry is refused by both, nothing created');

section("Another member's entry");
$other = make_user('caldoors2');
$theirs = new CalendarEntry(NULL);
$theirs->set('cal_subject_type', 'user');
$theirs->set('cal_subject_id', $other->key);
$theirs->set('cal_type', 'personal');
$theirs->set_core_fields('Theirs', false, true, '2031-05-01 09:00:00', '2031-05-01 10:00:00', '2031-05-01 13:00:00', '2031-05-01 14:00:00', 'America/New_York');
$theirs->save();
harness_register_row('cal_entries', 'cal_entry_id', (int)$theirs->key);
// The form goes on to redraw the editor for that id, which is refused outright.
$form_saved = false;
try {
    $form_saved = (bool)form_save(array_merge($base_form, ['entry_id' => (string)$theirs->key, 'entry_title' => 'Mine now']))->redirect;
} catch (SystemAuthenticationError $e) {
    $_POST = [];
}
$ra = api_save(array_merge($base_api, ['entry_id' => $theirs->key, 'title' => 'Mine now']));
$check = new CalendarEntry($theirs->key, true);
check(!$form_saved, 'the form does not save it');
check($ra->error === 'Entry not found.', 'the action answers as if it did not exist', (string)$ra->error);
check($check->get('cal_title') === 'Theirs', 'it is unchanged');

section('Which calendar, through each door');
$work = CalendarList::save($subject, 0, ['name' => 'Work']);
$home = (int)Calendar::defaultFor($subject)->key;
foreach (['the form' => function ($id, $more = []) use ($base_form) { return form_save($more + $base_form + ($id === null ? [] : ['entry_calendar' => (string)$id])); },
          'the action' => function ($id, $more = []) use ($base_api) { return api_save($more + $base_api + ($id === null ? [] : ['calendar_id' => $id])); }] as $door => $save) {
    $save((int)$work->key);
    $e = newest($subject);
    check((int)$e->get('cal_cln_calendar_id') === (int)$work->key, "$door: a new entry goes on the one picked");
    $save(null, ['entry_id' => (string)$e->key]);
    check((int)(new CalendarEntry($e->key, true))->get('cal_cln_calendar_id') === (int)$work->key, "$door: not sent, an old one stays where it is");
    $save($home, ['entry_id' => (string)$e->key]);
    check((int)(new CalendarEntry($e->key, true))->get('cal_cln_calendar_id') === $home, "$door: and moves when another is picked");
    $save(null);
    check((int)newest($subject)->get('cal_cln_calendar_id') === $home, "$door: not sent for a new one, it goes on the default");
    $n = entry_count($subject);
    $r = $save(999999999);
    check(in_array('Calendar not found.', array_merge([$r->error], (array)($r->data['errors'] ?? [])), true) && entry_count($subject) === $n, "$door: a calendar that is not there is refused, nothing saved", json_encode([$r->error, $r->data['errors'] ?? null]));
}

section('What each door alone decides');
$r = api_save($base_api + ['location' => 'First']);
$quick = newest($subject);
check((bool)$quick->get('cal_blocks_availability'), 'the action: a missing blocks flag means the entry blocks');
$quick->set('cal_reminder_minutes', 30);
$quick->set_detail_fields('First', 'https://example.com/keep', 'Keep me');
$quick->save();
api_save(['entry_id' => $quick->key] + $base_api + ['location' => 'Second']);
$quick = new CalendarEntry($quick->key, true);
check($quick->get('cal_location') === 'Second' && $quick->get('cal_link') === 'https://example.com/keep' && $quick->get('cal_notes') === 'Keep me',
    'the action: only the details sent are written');
check((int)$quick->get('cal_reminder_minutes') === 30, 'the action: a reminder not sent is left alone');
form_save(['entry_id' => (string)$quick->key] + $base_form);
$quick = new CalendarEntry($quick->key, true);
check(!$quick->get('cal_blocks_availability'), 'the form: an unticked blocks box means it does not block');
check($quick->get('cal_reminder_minutes') === null && (string)$quick->get('cal_link') === '', 'the form: it sends every field, so empty ones clear');

harness_finish();
