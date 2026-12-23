<?php
/** @joinery-test
 * name: event_upcoming
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/plugins/event_manager/data/events_class.php, public_html/plugins/event_manager/data/event_sessions_class.php, public_html/plugins/event_manager/logic/events_logic.php, public_html/plugins/event_manager/logic/event_logic.php, public_html/plugins/event_manager/views/events.php, public_html/plugins/event_manager/includes/calendar_item_sources/EventItemSource.php, public_html/plugins/event_manager/tasks/SendPostEventSurveys.php]
 */
/**
 * What is coming up: the dates of a recurring event as people meet them.
 *
 *  - a series' dates are dates where the event takes place, so tonight's class
 *    is there until it is over, whatever the date is in UTC, and it is shown
 *    under its own date;
 *  - an event type's tab lists recurring events, and an occurrence by its own
 *    type;
 *  - a type that is none, a word or an unknown id, finds no events;
 *  - a cancelled event or occurrence is in no digest, asks nobody how it was,
 *    and does not hold the host's time;
 *  - the survey email goes once per registration, also when its first try fails;
 *  - timed access to an event ends at the hour it should;
 *  - a session with a start and no end is listed by its start, and a deleted
 *    one is not listed.
 *
 * Runs on the test database: the survey task asks every event there is.
 *
 * Run: php plugins/event_manager/tests/event_upcoming_test.php
 *
 * @version 1.2 - an address that names no event type
 * @version 1.1 - an occurrence of several days holds the host's time until it is over
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();
harness_set_setting_mem('events_active', '1');

$run = harness_fixture_name_token(harness_fixture_name('x'));   // in every event's name, and so in what is mailed about it

/** An event from $start for $minutes (null: no end), both seen in $tz. */
function eu_event(string $name, DateTime $start, ?int $minutes, array $fields = array()): Event {
	$utc = new DateTimeZone('UTC');
	$event = new Event(NULL);
	$event->set('evt_name', harness_fixture_name($name));
	$event->set('evt_timezone', $start->getTimezone()->getName());
	$event->set('evt_start_time_local', $start->format('Y-m-d H:i:s'));
	$event->set('evt_start_time', (clone $start)->setTimezone($utc)->format('Y-m-d H:i:s'));
	if ($minutes !== null) {
		$end = (clone $start)->modify("+$minutes minutes");
		$event->set('evt_end_time_local', $end->format('Y-m-d H:i:s'));
		$event->set('evt_end_time', $end->setTimezone($utc)->format('Y-m-d H:i:s'));
	}
	$event->set('evt_status', Event::STATUS_ACTIVE);
	$event->set('evt_visibility', Event::VISIBILITY_PUBLIC);
	foreach ($fields as $field => $value) {
		$event->set($field, $value);
	}
	$event->set('evt_link', $event->create_url($event->get('evt_name')));
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	return $event;
}

/** An occurrence of $series given its own record, with $fields changed. */
function eu_occurrence(Event $series, string $date, array $fields): Event {
	$instance = $series->materialize_instance($date);
	harness_register_row('evt_events', 'evt_event_id', $instance->key);
	foreach ($fields as $field => $value) {
		$instance->set($field, $value);
	}
	$instance->save();
	$instance->load();
	return $instance;
}

/** The dates of $series among $events, an occurrence with its own record marked '*'. */
function eu_dates(Event $series, array $events): array {
	$dates = array();
	foreach ($events as $e) {
		if ($e instanceof Event) {
			if ((int)$e->get('evt_parent_event_id') === (int)$series->key) { $dates[] = $e->get('evt_materialized_instance_date') . '*'; }
		} elseif ((int)$e->parent_event_id === (int)$series->key) {
			$dates[] = $e->instance_date;
		}
	}
	return $dates;
}

function eu_seat(Event $event, User $user): EventRegistrant {
	$reg = new EventRegistrant(NULL);
	$reg->set('evr_evt_event_id', $event->key);
	$reg->set('evr_usr_user_id', $user->key);
	$reg->save();
	$reg->load();
	harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $reg->key);
	return $reg;
}

/** Now, in the whole-hour zone where it is about $hour o'clock on the UTC date. */
function eu_now_near(int $hour): DateTime {
	$offset = $hour - (int)gmdate('G');
	$zone = $offset === 0 ? 'UTC' : 'Etc/GMT' . ($offset > 0 ? '-' : '+') . abs($offset);
	return new DateTime('now', new DateTimeZone($zone));
}

$weekly = array('evt_recurrence_type' => 'weekly', 'evt_recurrence_interval' => 1);
$daily  = array('evt_recurrence_type' => 'daily', 'evt_recurrence_interval' => 1);
$listed = array('deleted' => false, 'visibility' => Event::VISIBILITY_PUBLIC, 'past' => false, 'status' => Event::STATUS_ACTIVE);

// ---------------------------------------------------------------------------
section('A series\' dates are dates where it takes place');

// Between them these two zones are on another date than UTC at every hour.
$zone = (int)gmdate('G') < 12 ? 'Etc/GMT+12' : 'Etc/GMT-14';
$there = new DateTime('now', new DateTimeZone($zone));
$far = eu_event('far away', (clone $there)->modify('-10 days'), 60, $daily);
check($far->local_today() === $there->format('Y-m-d') && $far->local_today() !== gmdate('Y-m-d'),
	'today is the date there, not the UTC one', $far->local_today() . ' there, ' . gmdate('Y-m-d') . ' in UTC');
$r = harness_call_logic('plugins/event_manager/logic/event_logic.php', 'event_logic', array('slug' => $far->get('evt_link')), 'GET');
check(substr((string)$r->redirect, -10) === $there->format('Y-m-d'), 'the plain link opens today\'s occurrence', (string)$r->redirect);

$yesterday = new DateTime('-1 day', new DateTimeZone('UTC'));
$running = eu_event('still running', $yesterday, 25 * 60, $weekly);
$dates = eu_dates($running, MultiEvent::getWithRepeatingEvents($listed));
check(($dates[0] ?? '') === $yesterday->format('Y-m-d'), 'an occurrence that began yesterday and still runs is listed', implode(', ', array_slice($dates, 0, 3)));

$noon = eu_now_near(12);
$over = eu_event('over', (clone $noon)->modify('-3 hours'), 60, $weekly);
$dates = eu_dates($over, MultiEvent::getWithRepeatingEvents($listed));
check(($dates[0] ?? '') === (clone $noon)->modify('+7 days')->format('Y-m-d'), 'one that is over is not listed: the next one is first', implode(', ', array_slice($dates, 0, 3)));
$no_end = eu_event('no end', (clone $noon)->modify('-3 hours'), null, $weekly);
$dates = eu_dates($no_end, MultiEvent::getWithRepeatingEvents($listed));
check(($dates[0] ?? '') === (clone $noon)->modify('+7 days')->format('Y-m-d'), 'nor one with no end once it has started', implode(', ', array_slice($dates, 0, 3)));

$far->end_series();
check($far->get('evt_recurrence_end_date') === $there->format('Y-m-d'), 'a series ended today ends on today\'s date there', (string)$far->get('evt_recurrence_end_date'));

// ---------------------------------------------------------------------------
section('An occurrence is shown under its own date, on its type\'s tab');

$type = new EventType(NULL);
$type->set('ety_name', "HarnessTest type $run");
$type->save();
$type->load();
harness_register_row('ety_event_types', 'ety_event_type_id', $type->key);
$other_type = new EventType(NULL);
$other_type->set('ety_name', "HarnessTest other type $run");
$other_type->save();
$other_type->load();
harness_register_row('ety_event_types', 'ety_event_type_id', $other_type->key);

// 8 pm in New York is the next day in UTC.
$ny = new DateTimeZone('America/New_York');
$evening = (new DateTime('now', $ny))->modify('+3 days')->setTime(20, 0);
$class = eu_event('evening class', $evening, 60, $weekly + array('evt_ety_event_type_id' => $type->key));
$week = function (int $n) use ($evening) { return (clone $evening)->modify("+$n weeks")->format('Y-m-d'); };
$cancelled = eu_occurrence($class, $week(1), array('evt_status' => Event::STATUS_CANCELED));
$moved = eu_occurrence($class, $week(2), array('evt_ety_event_type_id' => $other_type->key));

$tab = function ($id) {
	$r = harness_call_logic('plugins/event_manager/logic/events_logic.php', 'events_logic', array('type' => (string)$id), 'GET');
	return $r->data['events'] ?? array();
};
$dates = eu_dates($class, $tab($type->key));
check(($dates[0] ?? '') === $week(0) && in_array($week(3), $dates, true), 'an event type\'s tab lists its recurring event', implode(', ', array_slice($dates, 0, 4)));
check(!in_array($week(2) . '*', $dates, true), 'without the occurrence that was given another type', implode(', ', array_slice($dates, 0, 4)));
check(eu_dates($class, $tab($other_type->key)) === array($week(2) . '*'), 'which is on that type\'s tab', implode(', ', eu_dates($class, $tab($other_type->key))));

$untyped = eu_event('no type', $evening, 60, $weekly);
check(eu_dates($untyped, $tab('future')) !== array(), 'a series with no type is on the tab of everything coming');
foreach (array('2147483000' => 'an id that is no type\'s', 'abc' => 'a word', $type->key . 'abc' => 'an id with letters after it', '0.5' => 'a fraction',
	'99999999999999' => 'a number no id can be') as $value => $what) {
	$found = $tab($value);
	check($found === array(), "$what finds no events", count($found) . ' found');
}
check(eu_dates($untyped, $tab('')) !== array(), 'an empty one is no filter');
$found = eu_dates($untyped, MultiEvent::getWithRepeatingEvents(array('type' => 0) + $listed));
check($found === array(), 'a series with no type is of no type asked for', implode(', ', array_slice($found, 0, 3)));

$_GET = array('type' => (string)$type->key);
$_REQUEST = $_GET;
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/events';
$html = (function () {
	$is_valid_page = true;
	$params = array();
	ob_start();
	try {
		include(PathHelper::getIncludePath('plugins/event_manager/views/events.php'));
	} finally {
		$out = ob_get_clean();
	}
	return $out;
})();
$_GET = $_REQUEST = array();
$own_day = $evening->format('M j, Y');
$utc_day = (clone $evening)->setTimezone(new DateTimeZone('UTC'))->format('M j, Y');
check(strpos($html, '>' . $own_day . '<') !== false && strpos($html, '>' . $utc_day . '<') === false,
	'the page shows the date the class is held on', "wanted $own_day, not $utc_day; page of " . strlen($html));

check(Event::page_url($cancelled, $week(1)) === Event::page_url($cancelled) && Event::page_url($class, $week(0)) === Event::page_url($class) . '/' . $week(0),
	'an occurrence with its own record has an address of its own, with no date in it', (string)Event::page_url($cancelled, $week(1)));

// ---------------------------------------------------------------------------
section('Cancelled is cancelled');

$digest = array('upcoming' => true, 'deleted' => false, 'status_not_cancelled' => true, 'visibility' => Event::VISIBILITY_PUBLIC);
$dates = eu_dates($class, MultiEvent::getWithRepeatingEvents($digest));
check(($dates[0] ?? '') === $week(0) && !in_array($week(1) . '*', $dates, true), 'the digest\'s list leaves a cancelled occurrence out', implode(', ', array_slice($dates, 0, 4)));
$dates = eu_dates($class, MultiEvent::getWithRepeatingEvents($listed));
check(in_array($week(1) . '*', $dates, true), 'the events page still has it, to say so', implode(', ', array_slice($dates, 0, 4)));

$host = make_user('EuHost' . $run);
$class->set('evt_usr_user_id_leader', $host->key);
$class->save();
$single = eu_event('single', (clone $evening)->modify('+1 day'), 60, array('evt_usr_user_id_leader' => $host->key));
$off = eu_event('called off', (clone $evening)->modify('+2 days'), 60, array('evt_usr_user_id_leader' => $host->key, 'evt_status' => Event::STATUS_CANCELED));
$busy = function (DateTime $from, DateTime $to) use ($host) {
	$utc = new DateTimeZone('UTC');
	$items = (new EventItemSource())->getItems(CalendarSubject::user($host->key),
		(clone $from)->setTimezone($utc)->format('Y-m-d H:i:s'), (clone $to)->setTimezone($utc)->format('Y-m-d H:i:s'), CalendarItem::VIS_DETAILS);
	return array_map(function ($i) { return $i->title . ' ' . $i->start_utc; }, $items);
};
// Asked from 8:30 pm on class night: the day has already changed in UTC.
$got = $busy((clone $evening)->modify('+30 minutes'), (clone $evening)->modify('+90 minutes'));
check(count($got) === 1 && strpos($got[0], 'evening class') !== false, 'tonight\'s class holds the host\'s time after midnight UTC', implode('; ', $got));
$got = $busy((clone $evening)->modify('+1 week -3 hours'), (clone $evening)->modify('+1 week +2 hours'));
check($got === array(), 'a cancelled occurrence holds no time', implode('; ', $got));
$got = $busy((clone $evening)->modify('+20 hours'), (clone $evening)->modify('+3 days'));
check(count($got) === 1 && strpos($got[0], 'single') !== false, 'nor does a cancelled event; one that is on does', implode('; ', $got));
// A retreat every week from 9 in the morning until 5 in the afternoon three days on.
$morning = (new DateTime('now', $ny))->modify('+30 days')->setTime(9, 0);
$retreat = eu_event('retreat', $morning, 3 * 1440 + 480, array('evt_usr_user_id_leader' => $host->key,
	'evt_recurrence_type' => 'weekly', 'evt_recurrence_interval' => 1, 'evt_recurrence_days_of_week' => $morning->format('w')));
$only = function (array $got) { return array_values(array_filter($got, function ($t) { return strpos($t, 'retreat') !== false; })); };
$got = $only($busy((clone $morning)->modify('+1 week +3 days +2 hours'), (clone $morning)->modify('+1 week +3 days +3 hours')));
check(count($got) === 1, 'an occurrence of several days holds the host\'s time on its last day', implode('; ', $got));
$got = $only($busy((clone $morning)->modify('+1 week +3 days +8 hours'), (clone $morning)->modify('+1 week +5 days')));
check($got === array(), 'and not once it is over', implode('; ', $got));

// ---------------------------------------------------------------------------
section('The survey after an event');

$templates = new MultiEmailTemplate(array('email_template_name' => 'post_event_survey'));
if ($templates->count_all() === 0) {
	$template = new EmailTemplate(NULL);
	$template->set('emt_name', 'post_event_survey');
	$template->set('emt_type', 2);
	$template->set('emt_subject', 'How was *event_name*?');
	$template->set('emt_body', '<p>*survey_url*</p>');
	$template->save();
	$template->load();
	harness_register_row('emt_email_templates', 'emt_email_template_id', $template->key);
}
$survey = new Survey(NULL);
$survey->set('svy_name', harness_fixture_name('survey'));
$survey->save();
$survey->load();
harness_register_row('svy_surveys', 'svy_survey_id', $survey->key);
$asks = array('evt_svy_survey_id' => $survey->key, 'evt_survey_display' => 'after_event');
$held = eu_event('held', new DateTime('-5 hours', $ny), 60, $asks);
$never = eu_event('never held', new DateTime('-5 hours', $ny), 60, $asks + array('evt_status' => Event::STATUS_CANCELED));
$guest = make_user('EuGuest' . $run);
$left = make_user('EuLeft' . $run);
$seat = eu_seat($held, $guest);
eu_seat($held, $left);
eu_seat($never, $guest);
$left->soft_delete();

$sent = array();
$answer = false;
EmailSender::$capture = function ($template, $to, $vars) use (&$sent, &$answer) {
	if ($template === 'post_event_survey') { $sent[] = $vars['event_name'] . ' > ' . $vars['recipient']['usr_user_id']; }
	return $answer;
};
harness_defer(function () { EmailSender::$capture = null; });
harness_set_setting_mem('email_dry_run', '0');
harness_defer(function () use ($run) {
	$db = DbConnector::get_instance()->get_db_link();
	$db->prepare('DELETE FROM equ_queued_emails WHERE equ_subject LIKE ?')->execute(array("%$run%"));
});
$wanted = $held->get('evt_name') . ' > ' . $guest->key;
require_once(PathHelper::getIncludePath('plugins/event_manager/tasks/SendPostEventSurveys.php'));
$task = new SendPostEventSurveys();
$task->run(array());
check($sent === array($wanted), 'the person who was there is asked; a cancelled event and a closed account are not', implode('; ', $sent));
$task->run(array());
$task->run(array());
check(count($sent) === 1, 'a first try that failed waits for its retry: later runs send no second one', count($sent) . ' tries');
$seat->load();
check((bool)$seat->get('evr_survey_sent_time'), 'and the registration says it was asked');
// The mark was lost (the run ended between the email and the save).
$seat->set('evr_survey_sent_time', null);
$seat->save();
$answer = true;
$task->run(array());
$seat->load();
check(count($sent) === 1 && $seat->get('evr_survey_sent_time'), 'a lost mark is put back without a second email', count($sent) . ' tries');

// ---------------------------------------------------------------------------
section('Timed access ends at the hour it should');

$reg = $single->add_registrant($guest->key, null, null, 30);
harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $reg->key);
$wrong_by = abs(strtotime($reg->get('evr_expires_time') . ' UTC') - (time() + 30 * 86400));
check($wrong_by < 120, 'a new registration ends 30 days on, to the minute', "$wrong_by seconds off");
$reg = $single->add_registrant($guest->key, null, null, 30);
$reg->load();
$wrong_by = abs(strtotime($reg->get('evr_expires_time') . ' UTC') - (time() + 60 * 86400));
check($wrong_by < 120, '30 days more while it runs are added to its end', "$wrong_by seconds off");
$reg->set('evr_expires_time', gmdate('Y-m-d H:i:s', time() - 3600));
$reg->save();
$reg = $single->add_registrant($guest->key, null, null, 30);
$reg->load();
$wrong_by = abs(strtotime($reg->get('evr_expires_time') . ' UTC') - (time() + 30 * 86400));
check($wrong_by < 120, 'and so does one that had ended', "$wrong_by seconds off");
// Before noon a 12-hour time reads the same: hold the source to 24 hours too.
check(strpos((string)file_get_contents(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php')), "'Y-m-d g:i:s'") === false,
	'no time is stored in 12-hour form');

// ---------------------------------------------------------------------------
section('Sessions');

$session = function (string $title, ?string $start, ?string $end, bool $deleted = false) use ($held) {
	static $number = 0;
	$s = new EventSession(NULL);
	$s->set('evs_evt_event_id', $held->key);
	$s->set('evs_session_number', ++$number);
	$s->set('evs_title', $title);
	$s->set('evs_start_time', $start === null ? null : gmdate('Y-m-d H:i:s', strtotime($start)));
	$s->set('evs_end_time', $end === null ? null : gmdate('Y-m-d H:i:s', strtotime($end)));
	$s->save();
	$s->load();
	harness_register_row('evs_event_sessions', 'evs_event_session_id', $s->key);
	if ($deleted) { $s->soft_delete(); }
};
$session('gone', '+1 day', '+2 days', true);
$session('coming, no end', '+2 days', null);
$session('coming', '+3 days', '+4 days');
$session('past, no end', '-2 days', null);
$session('past', '-3 days', '-2 days');
$session('no time', null, null);
$titles = function (array $options) use ($held) {
	$found = array();
	foreach (new MultiEventSession($options + array('event_id' => $held->key, 'deleted' => false), array('evs_session_number' => 'ASC')) as $s) {
		$found[] = $s->get('evs_title');
	}
	return implode(' | ', $found);
};
check($titles(array('future' => 'now()')) === 'coming, no end | coming', 'coming sessions: one with no end by its start', $titles(array('future' => 'now()')));
check($titles(array('past' => 'now()')) === 'past, no end | past', 'past sessions: the same', $titles(array('past' => 'now()')));
check($titles(array('future_or_none' => true)) === 'coming, no end | coming | no time', 'coming, or with no time', $titles(array('future_or_none' => true)));
check($titles(array('past_or_none' => true)) === 'past, no end | past | no time', 'past, or with no time', $titles(array('past_or_none' => true)));
$next = $held->get_next_session();
check($next && $next->get('evs_title') === 'coming, no end', 'the next session is the first one coming, not a deleted one', $next ? $next->get('evs_title') : 'none');
$r = harness_call_logic('plugins/event_manager/logic/event_logic.php', 'event_logic', array('evt_event_id' => $held->key), 'GET');
$shown = array();
foreach ($r->data['future_event_sessions'] ?? array() as $s) { $shown[] = $s->get('evs_title'); }
check($shown && !in_array('gone', $shown, true), 'the event page lists no deleted session', implode(' | ', $shown));

harness_finish();
