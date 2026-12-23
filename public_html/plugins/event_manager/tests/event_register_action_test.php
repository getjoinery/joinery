<?php
/** @joinery-test
 * name: event_register_action
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/event_manager/logic/event_register_logic.php, public_html/plugins/event_manager/logic/event_logic.php, public_html/plugins/event_manager/views/event.php]
 */
/**
 * What the API action event_register answers a member: whether they are
 * registered and where they can register, as the event's page shows it, and
 * nothing else of the event.
 *
 *  - a date of a recurring event with no record of its own: not the notes for
 *    registrants, nor a description kept for a tier;
 *  - an event kept for a tier: the page's sentence, and no links;
 *  - an event the member may not open is not there, a series included, whose
 *    next date would give its address away;
 *  - it registers no one, and says so.
 *
 * Run: php plugins/event_manager/tests/event_register_action_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_set_setting_mem('events_active', '1');

if (!PluginHelper::isPluginActive('event_manager') || !PluginHelper::isPluginActive('store')) {
	section('event_register');
	harness_skip('event_manager and store active', 'a plugin is inactive on this deployment');
	harness_finish();
	return;
}

$run = bin2hex(random_bytes(3));
$start = new DateTime('tomorrow 18:00', new DateTimeZone('UTC'));
$make = function (string $name, array $fields = array()) use ($run, $start): Event {
	$event = new Event(NULL);
	foreach ($fields + array(
		'evt_name' => harness_fixture_name($name), 'evt_link' => 'harnesstest-reg-' . str_replace(' ', '-', $name) . '-' . $run, 'evt_timezone' => 'UTC',
		'evt_start_time' => $start->format('Y-m-d H:i:s'), 'evt_start_time_local' => $start->format('Y-m-d H:i:s'),
		'evt_end_time' => $start->format('Y-m-d 19:00:00'), 'evt_end_time_local' => $start->format('Y-m-d 19:00:00'),
		'evt_status' => Event::STATUS_ACTIVE, 'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_is_accepting_signups' => true,
		'evt_description' => 'BODY' . $run, 'evt_private_info' => 'NOTES' . $run) as $field => $value) {
		$event->set($field, $value);
	}
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	return $event;
};
$ask = function ($event_id, array $more = array()): LogicResult {
	return harness_call_logic('plugins/event_manager/logic/event_register_logic.php', 'event_register_logic', array('evt_event_id' => $event_id) + $more);
};
$fields = array('is_registered', 'tier_locked', 'registration_message', 'register_urls');

$member = make_user('EvRegister');
$_SESSION = array();
SessionControl::get_instance()->store_session_variables($member);

section('A date of a recurring event with no record of its own');
$series = $make('series', array('evt_recurrence_type' => 'daily', 'evt_recurrence_interval' => 1));
$date = array('instance_date' => (clone $start)->modify('+2 days')->format('Y-m-d'));
$answer = $ask($series->key, $date);
$sent = (string)json_encode($answer->data);
check(array_keys($answer->data) === $fields, 'the four fields, and no more', implode(', ', array_keys($answer->data)));
check(strpos($sent, 'NOTES' . $run) === false, 'not the notes for registrants');
check(strpos($sent, 'BODY' . $run) === false, 'nor the description');
check($answer->data['registration_message'] === 'Registration is not yet open for this date.' && $answer->data['register_urls'] === array() && $answer->data['is_registered'] === false,
	'registration is not open for it yet', substr($sent, 0, 200));
$series->set('evt_tier_min_level', 987);
$series->save();
$answer = $ask($series->key, $date);
check(($answer->data['tier_locked'] ?? null) === true && strpos((string)json_encode($answer->data), 'BODY' . $run) === false, 'kept for a tier, it says so');
$next = $ask($series->key);
check($next->redirect === Event::page_url($series, $start->format('Y-m-d')), 'asked for no date, it names the next one\'s page', (string)$next->redirect);

section('An event with a record');
$event = $make('event');
$product = new Product(NULL);
foreach (array('pro_name' => harness_fixture_name('seat'), 'pro_link' => 'harnesstest-reg-seat-' . $run, 'pro_is_active' => true,
	'pro_fulfillment_provider' => 'event_registration', 'pro_fulfillment_ref' => (int)$event->key) as $field => $value) {
	$product->set($field, $value);
}
$product->save();
$product->load();
harness_register_row('pro_products', 'pro_product_id', $product->key);
$answer = $ask($event->key);
check($answer->data === array('is_registered' => false, 'tier_locked' => false, 'registration_message' => '',
	'register_urls' => array(array('label' => 'Register Now', 'link' => $product->get_url()))), 'the link to register at', json_encode($answer->data));
$seats = function () use ($event) { return (new MultiEventRegistrant(array('event_id' => $event->key)))->count_all(); };
check($seats() === 0, 'asking registers no one');

$event->set('evt_tier_min_level', 987);
$event->save();
$answer = $ask($event->key);
$sentence = 'Upgrade your subscription to register for this event.';
check($answer->data === array('is_registered' => false, 'tier_locked' => true, 'registration_message' => $sentence, 'register_urls' => array()),
	'kept for a tier the member lacks: no link', json_encode($answer->data));
check(strpos((string)file_get_contents(PathHelper::getIncludePath('plugins/event_manager/views/event.php')), $sentence) !== false, 'and the page\'s own sentence');
$event->set('evt_tier_min_level', null);
$event->save();

$seat = new EventRegistrant(NULL);
$seat->set('evr_evt_event_id', $event->key);
$seat->set('evr_usr_user_id', $member->key);
$seat->save();
$seat->load();
harness_register_row('evr_event_registrants', 'evr_event_registrant_id', $seat->key);
$answer = $ask($event->key);
check(($answer->data['is_registered'] ?? null) === true, 'a registrant is told they are one', json_encode($answer->data));

section('An event the member may not open');
$hidden = array('evt_visibility' => Event::VISIBILITY_PRIVATE);
$answer = $ask($make('hidden event', $hidden)->key);
check($answer->isNotFound(), 'is not there', (string)$answer->error);
$hidden_series = $make('hidden series', $hidden + array('evt_recurrence_type' => 'daily', 'evt_recurrence_interval' => 1));
$answer = $ask($hidden_series->key);
check($answer->isNotFound() && !$answer->redirect, 'nor is a series, and no address of it is given', (string)$answer->redirect);
check($ask($hidden_series->key, $date)->isNotFound(), 'nor one of its dates');
check($ask(2147483000)->isNotFound(), 'an id that is no event\'s is answered the same');
$_SESSION = array();

section('What it says it does');
$descriptor = event_register_logic_descriptor();
check($descriptor['mutates'] === false && $descriptor['ai_agent'] === 'auto' && strpos($descriptor['description'], 'It does not register them.') !== false, 'it looks up, and registers no one', $descriptor['description']);

harness_finish();
