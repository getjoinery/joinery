<?php
/** @joinery-test
 * name: event_form_times
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The start and end times on the event and event session forms. An event may
 * have no date: emptying one clears it, with the UTC copy kept beside it. A
 * repeating event needs a start, so there an empty one is refused. A date with
 * no hour is refused, and so is one that is no date or time. A refused save
 * writes nothing and draws what was typed. The boxes hold the event's own time,
 * whatever timezone the admin is in: a form opened and saved unchanged does not
 * move the event. A series' form also names its dates with settings of their own.
 *
 * Run: php tests/run.php db --filter=event_form_times
 *
 * @version 1.2 - a series' form names its coming dates that have settings of their own
 * @version 1.1 - a value that is no date; an older row that holds only its UTC times
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/event_manager/admin/logic/admin_event_edit_logic.php'));

$admin = make_user('eventtimes', 10);
SessionControl::get_instance()->set_api_user($admin->key);

/** A form page, asked for or posted, as it draws. */
function event_page(string $page, array $get, array $post = array()): string {
	$_SERVER['REQUEST_URI'] = '/plugins/event_manager/admin/' . $page;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	$_GET = $get;
	$_POST = $post;
	$_REQUEST = $get + $post;
	// A save answers with a redirect header, too late in a run that has printed.
	set_error_handler(function ($no, $said) { return strpos($said, 'Cannot modify header information') === 0; }, E_WARNING);
	ob_start();
	include(PathHelper::getIncludePath('plugins/event_manager/admin/' . $page . '.php'));
	restore_error_handler();
	$_GET = $_POST = $_REQUEST = array();
	return (string)ob_get_clean();
}
function event_logic(array $input): LogicResult {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = $input;
	$result = admin_event_edit_logic($input);
	$_POST = array();
	return $result;
}
function time_fields(string $field, string $date, string $hour, string $minute = '00', $ampm = 'PM'): array {
	return array($field . '_dateinput' => $date, $field . '_timeinput_hour' => $hour, $field . '_timeinput_minute' => $minute, $field . '_timeinput_ampm' => $ampm);
}
function event_times(Event $event): array {
	$e = new Event($event->key, TRUE);
	return array(substr((string)$e->get('evt_start_time_local'), 0, 16), substr((string)$e->get('evt_start_time'), 0, 16),
		substr((string)$e->get('evt_end_time_local'), 0, 16), substr((string)$e->get('evt_end_time'), 0, 16));
}

$event = new Event(NULL);
foreach (array('evt_name' => harness_fixture_name('times'), 'evt_timezone' => 'America/New_York', 'evt_status' => Event::STATUS_ACTIVE,
	'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_start_time_local' => '2030-03-04 18:00:00', 'evt_end_time_local' => '2030-03-04 20:00:00') as $column => $value) {
	$event->set($column, $value);
}
$event->set('evt_link', $event->create_url($event->get('evt_name')));
$event->save();
$event->load();
harness_register_row('evt_events', 'evt_event_id', $event->key);
$fields = array('edit_primary_key_value' => $event->key, 'evt_name' => $event->get('evt_name'), 'evt_short_description' => '', 'evt_description' => '', 'evt_fil_file_id' => '',
	'evt_usr_user_id_leader' => '', 'evt_max_signups' => '', 'evt_is_accepting_signups' => '0', 'evt_external_register_link' => '', 'evt_loc_location_id' => '',
	'evt_status' => '1', 'evt_visibility' => '1', 'evt_timezone' => 'America/New_York', 'evt_recurrence_type' => '');
$was = array('2030-03-04 18:00', '2030-03-04 23:00', '2030-03-04 20:00', '2030-03-05 01:00');
check(event_times($event) === $was, 'fixture', json_encode(event_times($event)));

/** The date, hour, minute and AM/PM a form draws for one time field. */
function drawn_time(string $html, string $field): string {
	preg_match('~name="' . $field . '_dateinput"[^>]*value="([^"]*)"~', $html, $date);
	preg_match('~name="' . $field . '_timeinput_hour"[^>]*value="([^"]*)"~', $html, $hour);
	preg_match('~name="' . $field . '_timeinput_minute"[^>]*value="([^"]*)"~', $html, $minute);
	preg_match('~<select[^>]*name="' . $field . '_timeinput_ampm".*?<option value="(AM|PM)" selected~s', $html, $ampm);
	return ($date[1] ?? '') . ' ' . (int)($hour[1] ?? 0) . ':' . ($minute[1] ?? '') . ' ' . ($ampm[1] ?? '');
}

section('An admin in another timezone');
$_SESSION['timezone'] = 'America/Los_Angeles';
$html = event_page('admin_event_edit', array('evt_event_id' => $event->key));
check(drawn_time($html, 'evt_start_time') === '2030-03-04 6:00 PM' && drawn_time($html, 'evt_end_time') === '2030-03-04 8:00 PM',
	'sees the event at its own time', drawn_time($html, 'evt_start_time') . ' - ' . drawn_time($html, 'evt_end_time'));

section('A refused event save');
$r = event_logic(array('evt_name' => 'Typed name') + time_fields('evt_start_time', '2030-04-05', '') + time_fields('evt_end_time', '2030-04-05', '9') + $fields);
check($r->error === 'Event start time: the date has no hour. Type the hour, or clear the date. Nothing was saved.', 'a date with no hour is refused', (string)$r->error);
check(event_times($event) === $was && (new Event($event->key, TRUE))->get('evt_name') !== 'Typed name', 'nothing is saved');
foreach (array('abc', '2030-02-31', '2030-4-5x') as $not_a_date) {
	$r = event_logic(time_fields('evt_start_time', $not_a_date, '6') + time_fields('evt_end_time', '2030-04-05', '9') + $fields);
	check(strpos((string)$r->error, 'Event start time: that is not a date.') === 0 && event_times($event) === $was, "'{$not_a_date}' is refused as no date", (string)$r->error);
}
foreach (array(array('99', '00', 'PM'), array('6', '75', 'PM'), array('six', '00', 'PM'), array('6', '00', ''), array('6', '00', array('PM'))) as $not_a_time) {
	$r = event_logic(time_fields('evt_start_time', '2030-04-05', ...$not_a_time) + time_fields('evt_end_time', '2030-04-05', '9') + $fields);
	check(strpos((string)$r->error, 'Event start time: that is not a time.') === 0 && event_times($event) === $was, json_encode($not_a_time) . ' is refused as no time', (string)$r->error);
}
$html = event_page('admin_event_edit', array(), array('evt_name' => 'Typed name', 'evt_max_signups' => '17', 'evt_recurrence_type' => 'weekly', 'recurrence_dow_3' => '3',
	'evt_recurrence_interval' => '2', 'recurrence_end_type' => 'never', 'evt_description' => 'Typed words')
	+ time_fields('evt_start_time', '2030-04-05', '', '45') + time_fields('evt_end_time', '2030-04-05', '9') + $fields);
$holds = function (string $name, string $value) use ($html): bool {
	return preg_match('~<input[^>]*name="' . $name . '"[^>]*value="' . preg_quote($value, '~') . '"~', $html) === 1;
};
check($holds('evt_name', 'Typed name') && $holds('evt_max_signups', '17') && strpos($html, 'Typed words') !== false, 'the form holds the text typed');
check($holds('evt_start_time_dateinput', '2030-04-05') && $holds('evt_start_time_timeinput_hour', '') && $holds('evt_start_time_timeinput_minute', '45')
	&& $holds('evt_end_time_timeinput_hour', '9'), 'the dates and times typed');
check(preg_match('~name="recurrence_dow_3"[^>]*checked~', $html) === 1, 'and the days picked');
$r = event_logic(time_fields('evt_start_time', '2030-04-05', '8') + time_fields('evt_end_time', '2030-04-05', '7') + $fields);
check(strpos((string)$r->error, 'The event ends before it starts.') === 0 && !empty($r->data['posted']), 'an end before the start comes back on the form too', (string)$r->error);

section('Emptying the dates of an event');
$r = event_logic(time_fields('evt_start_time', '', '6') + time_fields('evt_end_time', '2030-03-04', '8') + $fields);
check(strpos((string)$r->error, 'an end time but no start time') !== false && event_times($event) === $was, 'an end with no start is refused', (string)$r->error);
$r = event_logic(time_fields('evt_start_time', '', '6') + time_fields('evt_end_time', '', '8') + array('evt_recurrence_type' => 'weekly') + $fields);
check(strpos((string)$r->error, 'A repeating event needs a start date.') === 0 && event_times($event) === $was, 'so is a repeating event with none', (string)$r->error);
$r = event_logic($fields);
check(!$r->error && event_times($event) === $was, 'a save without the date fields leaves them', (string)$r->error);
$r = event_logic(time_fields('evt_start_time', '2030-03-04', '6') + time_fields('evt_end_time', '', '8') + $fields);
check(!$r->error && event_times($event) === array($was[0], $was[1], '', ''), 'an emptied end is cleared', $r->error . json_encode(event_times($event)));
$r = event_logic(time_fields('evt_start_time', '', '6') + time_fields('evt_end_time', '', '8') + $fields);
check(!$r->error && event_times($event) === array('', '', '', ''), 'both emptied, the event has no date', $r->error . json_encode(event_times($event)));

section('An occurrence of a repeating event');
$weekly = new Event(NULL);
foreach (array('evt_name' => harness_fixture_name('weekly'), 'evt_timezone' => 'America/New_York', 'evt_status' => Event::STATUS_ACTIVE,
	'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_start_time_local' => '2030-03-04 18:00:00', 'evt_end_time_local' => '2030-03-04 20:00:00',
	'evt_recurrence_type' => 'weekly', 'evt_recurrence_interval' => 1) as $column => $value) {
	$weekly->set($column, $value);
}
$weekly->set('evt_link', $weekly->create_url($weekly->get('evt_name')));
$weekly->save();
harness_register_row('evt_events', 'evt_event_id', $weekly->key);
$r = event_logic(array('edit_primary_key_value' => '', 'parent_event_id' => $weekly->key, 'instance_date' => '2030-03-11')
	+ time_fields('evt_start_time', '', '6') + time_fields('evt_end_time', '', '8') + $fields);
check(strpos((string)$r->error, 'An occurrence of a repeating event needs a start date.') === 0, 'needs its start date', (string)$r->error);
check(count(new MultiEvent(array('evt_parent_event_id' => $weekly->key))) === 0, 'and the refusal leaves no occurrence behind');

section('A series\' own dates are named on its form');
$html = event_page('admin_event_edit', array('evt_event_id' => $weekly->key));
check(strpos($html, 'their own settings') === false && strpos($html, 'its own settings') === false, 'with none, it says nothing');
$own = array();
foreach (array('2030-03-11', '2030-03-18', '2030-03-25', '2030-04-01') as $date) {
	$own[$date] = $weekly->materialize_instance($date);
	harness_register_row('evt_events', 'evt_event_id', $own[$date]->key);
}
$own['2030-03-25']->soft_delete();
$own['2030-04-01']->set('evt_materialized_instance_date', '2020-03-09'); // one that is over
$own['2030-04-01']->save();
$html = event_page('admin_event_edit', array('evt_event_id' => $weekly->key));
$line = preg_match('~<div class="alert alert-info">(.*?)</div>~s', $html, $m) ? strip_tags($m[1]) : '';
check($line === '2 coming dates of this event were customized or cancelled: Mar 11, 2030, Mar 18, 2030. They keep their own settings, the tier included. Saving this form does not change them.',
	'with some, it says how many are to come and which', $line);
check(strpos($m[1] ?? '', 'admin_event?evt_event_id=' . $own['2030-03-18']->key . '"') !== false, 'each a link to its own page', $m[1] ?? '');
$own['2030-03-18']->soft_delete();
$html = event_page('admin_event_edit', array('evt_event_id' => $weekly->key));
check(strpos($html, '1 coming date of this event was customized or cancelled') !== false && strpos($html, 'It keeps its own settings') !== false, 'one is told as one');
$html = event_page('admin_event_edit', array('evt_event_id' => $own['2030-03-11']->key));
check(strpos($html, 'own settings, the tier included') === false, 'and the date\'s own form does not say it');

section('An event session');
$dated = new EventSession(NULL);
foreach (array('evs_evt_event_id' => $weekly->key, 'evs_session_number' => 1, 'evs_title' => 'First', 'evs_start_time_local' => '2030-03-04 18:00:00', 'evs_end_time_local' => '2030-03-04 19:00:00') as $column => $value) {
	$dated->set($column, $value);
}
$dated->save();
harness_register_row('evs_event_sessions', 'evs_event_session_id', $dated->key);
$session_times = function () use ($dated) {
	$s = new EventSession($dated->key, TRUE);
	return array(substr((string)$s->get('evs_start_time_local'), 0, 16), substr((string)$s->get('evs_start_time'), 0, 16),
		substr((string)$s->get('evs_end_time_local'), 0, 16), substr((string)$s->get('evs_end_time'), 0, 16));
};
$was = $session_times();
$post = array('edit_primary_key_value' => $dated->key, 'evs_title' => 'Typed title', 'evs_session_number' => '1', 'evs_content' => '', 'evs_vid_video_id' => '',
	'evs_links' => '', 'evs_picture_link' => '', 'evs_is_public' => '0');
$html = event_page('admin_event_session_edit', array('evs_event_session_id' => $dated->key));
check(drawn_time($html, 'evs_start_time') === '2030-03-04 6:00 PM' && drawn_time($html, 'evs_end_time') === '2030-03-04 7:00 PM',
	'is drawn at its own time for an admin in another timezone', drawn_time($html, 'evs_start_time') . ' - ' . drawn_time($html, 'evs_end_time'));
check(strpos($html, 'name="evs_title"') !== false && strpos($html, 'evs_tier_min_level') === false, 'the form offers no plan limit, which nothing would keep');
$html = event_page('admin_event_session_edit', array(), time_fields('evs_start_time', '2030-04-05', '') + time_fields('evs_end_time', '', '') + $post);
check(strpos($html, 'Session start time: the date has no hour.') !== false && $session_times() === $was, 'a date with no hour is refused, and nothing is saved');
check(strpos($html, 'value="Typed title"') !== false && strpos($html, 'value="2030-04-05"') !== false, 'the form holds what was typed');
$html = event_page('admin_event_session_edit', array(), time_fields('evs_start_time', '', '6') + time_fields('evs_end_time', '2030-03-04', '8') + $post);
check(strpos($html, 'an end time but no start time') !== false && $session_times() === $was, 'an end with no start is refused');
event_page('admin_event_session_edit', array(), time_fields('evs_start_time', '', '6') + time_fields('evs_end_time', '', '7') + $post);
check($session_times() === array('', '', '', ''), 'emptied, the session has no times', json_encode($session_times()));

section('The UTC copy follows the local time a save clears, and only that');
$older = new Event(NULL);
foreach (array('evt_name' => harness_fixture_name('older'), 'evt_timezone' => 'America/New_York', 'evt_status' => Event::STATUS_ACTIVE,
	'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_start_time' => '2019-08-28 16:45:00', 'evt_end_time' => '2019-08-28 18:45:00') as $column => $value) {
	$older->set($column, $value);
}
$older->set('evt_link', $older->create_url($older->get('evt_name')));
$older->save();
harness_register_row('evt_events', 'evt_event_id', $older->key);
$only_utc = array('', '2019-08-28 16:45', '', '2019-08-28 18:45');
check(event_times($older) === $only_utc, 'fixture: an older event holds only its UTC times', json_encode(event_times($older)));
$older = new Event($older->key, TRUE);
$older->set('evt_start_time_local', NULL);
$older->set('evt_end_time_local', NULL);
$older->save();
check(event_times($older) === $only_utc, 'a local time already empty, set empty again, leaves them', json_encode(event_times($older)));
$weekly = new Event($weekly->key, TRUE);
$weekly->set('evt_end_time_local', NULL);
$weekly->save();
check(event_times($weekly) === array('2030-03-04 18:00', '2030-03-04 23:00', '', ''), 'a local time cleared takes its UTC copy with it', json_encode(event_times($weekly)));

$dated = new EventSession($dated->key, TRUE);
$dated->set('evs_start_time', '2019-08-28 16:45:00');
$dated->set('evs_end_time', '2019-08-28 18:45:00');
$dated->save();
check($session_times() === $only_utc, 'fixture: an older session, the same', json_encode($session_times()));
$dated = new EventSession($dated->key, TRUE);
$dated->set('evs_start_time_local', NULL);
$dated->set('evs_end_time_local', NULL);
$dated->save();
check($session_times() === $only_utc, 'set empty again, it keeps its times', json_encode($session_times()));
$dated = new EventSession($dated->key, TRUE);
$dated->set('evs_start_time_local', '2030-03-04 18:00:00');
$dated->set('evs_end_time_local', '2030-03-04 19:00:00');
$dated->save();
$dated = new EventSession($dated->key, TRUE);
$dated->set('evs_end_time_local', NULL);
$dated->save();
check($session_times() === array('2030-03-04 18:00', '2030-03-04 23:00', '', ''), 'cleared, its UTC copy goes too', json_encode($session_times()));

harness_finish();
