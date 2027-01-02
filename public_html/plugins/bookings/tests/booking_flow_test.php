<?php
/** @joinery-test
 * name: booking_flow
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The public booking flow: picking a time, holding it, and changing it later.
 *
 * A booking system has one property everything else hangs off — a time that is
 * taken must stop being offered, to everyone, immediately. Three separate
 * mechanisms have to agree for that to hold: BookingItemSource has to project
 * the new row into the host's busy blocks, SlotGenerator has to subtract those
 * blocks from the working hours, and book_logic has to re-check the slot inside
 * its advisory lock rather than trusting the slot the browser posted. Any one
 * of them failing quietly produces a double booking that nobody notices until
 * two people show up. Each is pinned here through the real flow rather than in
 * isolation, because the failure mode is the seam between them.
 *
 * The second property is that the invitee's emailed link is a credential. There
 * is no login on the manage page: whoever holds bkn_action_token can cancel or
 * reschedule. So the token has to be unguessable, has to resolve to exactly one
 * booking, and must not act on any other.
 *
 * Times are the third area. Everything is stored UTC and rendered in somebody's
 * zone — the host's for caps and their calendar, the invitee's for the times on
 * their confirmation. The provider is exercised across a DST boundary here (the
 * pure generator has its own suite); what this adds is that the working hours
 * an admin typed as wall-clock still mean 9am local on both sides of the change.
 *
 * Sections: resolving the page; what the form refuses; a taken slot disappears;
 * the double-booking guard; times in two zones; per-period caps; intake
 * questions; and the manage link.
 *
 * Run: php plugins/bookings/tests/booking_flow_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/schedules_class.php'));
require_once(PathHelper::getIncludePath('data/schedule_windows_class.php'));
require_once(PathHelper::getIncludePath('data/surveys_class.php'));
require_once(PathHelper::getIncludePath('data/questions_class.php'));
require_once(PathHelper::getIncludePath('data/survey_questions_class.php'));
require_once(PathHelper::getIncludePath('data/survey_answers_class.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('plugins/bookings/data/booking_types_class.php'));
require_once(PathHelper::getIncludePath('plugins/bookings/data/bookings_class.php'));
require_once(PathHelper::getIncludePath('plugins/bookings/includes/SchedulingProviderRegistry.php'));

if (session_id() === '') { @session_start(); }
if (!isset($_SERVER['REQUEST_URI'])) { $_SERVER['REQUEST_URI'] = '/'; }

$db = DbConnector::get_instance()->get_db_link();
$RUN = bin2hex(random_bytes(4));

// Rows this suite creates indirectly — invitees and bookings are made by the
// logic under test, not by the fixture builders, so they are swept by owner at
// the end rather than registered one at a time.
$BK_TYPE_IDS = array();
$BK_HOST_IDS = array();

// --- Fixture builders -------------------------------------------------------

function bk_host($suffix, $tz = 'UTC') {
	global $BK_HOST_IDS;
	$host = make_user('Bk' . $suffix, 5);
	$host->set('usr_timezone', $tz);
	$host->save();
	$host->load();
	$BK_HOST_IDS[] = $host->key;
	return $host;
}

function bk_schedule($host, $tz = 'UTC') {
	$s = new Schedule(NULL);
	$s->set('sch_subject_type', 'user');
	$s->set('sch_subject_id', $host->key);
	$s->set('sch_timezone', $tz);
	$s->save();
	$s->load();
	harness_register_row('sch_schedules', 'sch_schedule_id', $s->key);
	return $s;
}

function bk_window($schedule, $day_of_week, $start = '09:00:00', $end = '12:00:00') {
	$w = new ScheduleWindow(NULL);
	$w->set('scw_sch_schedule_id', $schedule->key);
	$w->set('scw_day_of_week', $day_of_week);
	$w->set('scw_start_time', $start);
	$w->set('scw_end_time', $end);
	$w->save();
	$w->load();
	harness_register_row('scw_schedule_windows', 'scw_schedule_window_id', $w->key);
	return $w;
}

/** An active native booking type on $host, emails suppressed. */
function bk_type($host, array $overrides = array()) {
	global $BK_TYPE_IDS, $RUN;
	static $n = 0;
	$n++;
	$t = new BookingType(NULL);
	$t->set('bty_usr_user_id', $host->key);
	$t->set('bty_name', harness_fixture_name('Booking ' . $n));
	$t->set('bty_slug', 'harnesstest-' . $RUN . '-' . $n);
	$t->set('bty_status', BookingType::BOOKING_STATUS_ACTIVE);
	$t->set('bty_duration_minutes', 60);
	$t->set('bty_slot_increment_minutes', 60);
	$t->set('bty_min_notice_minutes', 0);
	$t->set('bty_rolling_days', 300);
	// Sending is a side effect of a successful booking, not part of what this
	// suite asserts; leaving it on would put real mail in the queue on every run.
	$t->set('bty_send_native_emails', false);
	foreach ($overrides as $k => $v) { $t->set($k, $v); }
	$t->save();
	$t->load();
	harness_register_row('bty_booking_types', 'bty_booking_type_id', $t->key);
	$BK_TYPE_IDS[] = $t->key;
	return $t;
}

/** A date $days_ahead from now, plus its day-of-week, for windowing a schedule. */
function bk_future_day($days_ahead = 10) {
	$date = gmdate('Y-m-d', strtotime('+' . $days_ahead . ' days'));
	return array($date, (int)gmdate('w', strtotime($date)));
}

/** Open slot start times for a type on one UTC day. */
function bk_slots($type, $day) {
	$provider = SchedulingProviderRegistry::get($type->get('bty_provider'));
	$slots = $provider->getAvailableSlots($type, $day . ' 00:00:00', $day . ' 23:59:59');
	return array_column($slots, 'start');
}

/**
 * Submit the public booking form. Returns the LogicResult.
 *
 * Booking is rate limited per network and this suite books far more often than
 * a person would, so each call comes from its own documentation-range address
 * unless $extra names one ('_remote_addr'). The anti-spam answer is supplied the
 * way a person types it.
 */
function bk_submit($slug, $slot_start, array $extra = array()) {
	global $RUN;
	static $n = 0;
	$n++;
	$_SERVER['REMOTE_ADDR'] = $extra['_remote_addr'] ?? ('198.51.100.' . (1 + ($n % 200)));
	unset($extra['_remote_addr']);
	$data = array_merge(array(
		'slug'             => $slug,
		'book_submit'      => '1',
		'slot_start'       => $slot_start,
		'invitee_name'     => 'Harness Invitee' . $n,
		'invitee_email'    => 'bkflow_' . $RUN . '_' . $n . '@dev.getjoinery.com',
		'invitee_notes'    => '',
		'invitee_timezone' => 'UTC',
		'antispam_question' => (string)Globalvars::get_instance()->get_setting('anti_spam_answer'),
	), $extra);
	return harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', $data, 'POST');
}

/** Live (non-canceled, non-deleted) booking rows for a type. */
function bk_rows($type) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare('SELECT * FROM bkn_bookings WHERE bkn_bty_booking_type_id = ? AND bkn_delete_time IS NULL ORDER BY bkn_booking_id');
	$q->execute(array($type->key));
	return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** The booking a submission created, resolved through its confirmation redirect. */
function bk_from_redirect($result) {
	if (!$result->redirect || strpos($result->redirect, 'confirmed=') === false) { return false; }
	$token = substr($result->redirect, strpos($result->redirect, 'confirmed=') + 10);
	return Booking::GetByToken($token);
}

function bk_errors($result) {
	return isset($result->data['errors']) ? $result->data['errors'] : array();
}

/** Sign the CLI session in as $user, or out when passed null. */
function bk_signin($user) {
	if ($user === null) {
		unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
		return;
	}
	$_SESSION['usr_user_id'] = $user->key;
	$_SESSION['loggedin'] = TRUE;
	$_SESSION['permission'] = (int)$user->get('usr_permission');
}

// Bot defences: the honeypot on (an empty field passes it), the CAPTCHA off —
// it would call out to its provider. In memory only, restored at teardown.
harness_set_setting_mem('use_honeypot', '1');
harness_set_setting_mem('use_captcha', '0');

// The request-log rows the booking rate limit wrote for this suite's addresses.
harness_defer(function () {
	try {
		DbConnector::get_instance()->get_db_link()
			->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'booking' AND rql_ip_address LIKE '198.51.100.%'")->execute();
	} catch (\Throwable $e) {
		echo '  WARNING: could not clean booking request logs: ' . $e->getMessage() . "\n";
	}
});

// ============================================================================
section('Resolving the public booking page');

require_once(__DIR__ . '/../../../tests/lib/page.php');
$host = bk_host('Host', 'UTC');
$sched = bk_schedule($host, 'UTC');
list($day, $dow) = bk_future_day(10);
bk_window($sched, $dow, '09:00:00', '12:00:00');
$type = bk_type($host);

$res = harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', array('slug' => $type->get('bty_slug')), 'GET');
check(!isset($res->data['is_valid_page']) || $res->data['is_valid_page'] !== false,
	'An active slug renders the booking page');
check(isset($res->data['type']) && $res->data['type'] && $res->data['type']->key == $type->key,
	'The page resolves the booking type from the slug');
check(isset($res->data['host']) && $res->data['host']->key == $host->key,
	'The page resolves the host whose schedule is being offered');

$res = harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', array('slug' => 'no-such-slug-' . $RUN), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'An unknown slug is not a valid page');

$res = harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', array(), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'No slug at all is not a valid page');

// Answered as found, every made-up name would be a page of its own to keep.
$bk_answers = array();
foreach (array((string)$type->get('bty_slug'), 'no-such-slug-' . $RUN) as $slug) {
	list(, $bk_answers[]) = harness_page_in_child('', array('uri' => '/book/' . $slug,
		'code' => '$params = ' . var_export(array('slug' => $slug), true) . '; $is_valid_page = true;'
			. 'require PathHelper::getIncludePath("plugins/bookings/views/book.php");'));
}
check($bk_answers === array(200, 404), 'Its page answers, and the page of an unknown slug says not found', implode(' ', $bk_answers));

// A type an admin has switched off must stop taking bookings, not just stop
// being linked to — the URL stays valid and guessable after deactivation.
$off = bk_type($host, array('bty_status' => BookingType::BOOKING_STATUS_INACTIVE));
$res = harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', array('slug' => $off->get('bty_slug')), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'An inactive booking type is not bookable through its URL');
$res = harness_call_logic('plugins/bookings/logic/booking_slots_logic.php', 'booking_slots_logic',
	array('slug' => $off->get('bty_slug'), 'start' => $day . ' 00:00:00', 'end' => $day . ' 23:59:59'), 'GET');
check(isset($res->data['slots']) && count($res->data['slots']) === 0,
	'The public slot endpoint offers nothing for an inactive type');

$res = harness_call_logic('plugins/bookings/logic/booking_slots_logic.php', 'booking_slots_logic',
	array('slug' => $type->get('bty_slug'), 'start' => $day . ' 00:00:00', 'end' => $day . ' 23:59:59'), 'GET');
check(isset($res->data['slots']) && count($res->data['slots']) === 3,
	'The public slot endpoint offers the three open hours', json_encode(array_column($res->data['slots'], 'start')));

// The endpoint is called by public, possibly cached, pages: a caller supplying
// nonsense must get an empty list rather than an error page or a stack trace.
$res = harness_call_logic('plugins/bookings/logic/booking_slots_logic.php', 'booking_slots_logic',
	array('slug' => $type->get('bty_slug'), 'start' => 'not-a-date', 'end' => 'also-not'), 'GET');
check(isset($res->data['slots']) && count($res->data['slots']) === 0,
	'A malformed range yields no slots rather than an error');

// Switching the whole subsystem off closes the public door everywhere.
harness_set_setting_mem('bookings_active', '0');
$res = harness_call_logic('plugins/bookings/logic/book_logic.php', 'book_logic', array('slug' => $type->get('bty_slug')), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'With bookings switched off, no booking page is valid');
$res = harness_call_logic('plugins/bookings/logic/booking_slots_logic.php', 'booking_slots_logic',
	array('slug' => $type->get('bty_slug'), 'start' => $day . ' 00:00:00', 'end' => $day . ' 23:59:59'), 'GET');
check(isset($res->data['slots']) && count($res->data['slots']) === 0,
	'With bookings switched off, the slot endpoint offers nothing');
harness_set_setting_mem('bookings_active', '1');


// ============================================================================
section('What the booking form refuses');

$slots = bk_slots($type, $day);
check(count($slots) === 3, 'A 9-12 window at 60-minute slots offers three times', json_encode($slots));
check($slots[0] === $day . ' 09:00:00', 'The first slot is the start of the window', $slots[0]);

$before = count(bk_rows($type));

$res = bk_submit($type->get('bty_slug'), 'tomorrow at noon');
check(in_array('Please pick a time.', bk_errors($res)), 'A slot that is not a UTC timestamp is refused');
check(!$res->redirect, 'A refused submission does not redirect to the confirmation');

$res = bk_submit($type->get('bty_slug'), $slots[0], array('invitee_name' => '   '));
check(in_array('Please enter your name.', bk_errors($res)), 'A blank name is refused');

$res = bk_submit($type->get('bty_slug'), $slots[0], array('invitee_email' => 'not-an-email'));
check(in_array('Please enter a valid email.', bk_errors($res)), 'An unparseable email is refused');

// Being handed the form back with empty fields is the difference between a
// typo and starting over, so the accepted values have to survive the round trip.
$res = bk_submit($type->get('bty_slug'), $slots[0], array(
	'invitee_email' => 'not-an-email', 'invitee_name' => 'Jo Smith', 'invitee_notes' => 'about the roof',
));
check(isset($res->data['old']['name']) && $res->data['old']['name'] === 'Jo Smith',
	'The name is handed back with the errors');
check(isset($res->data['old']['notes']) && $res->data['old']['notes'] === 'about the roof',
	'The notes are handed back with the errors');

check(count(bk_rows($type)) === $before, 'None of the refused submissions created a booking');
check(count(bk_slots($type, $day)) === 3, 'None of the refused submissions consumed a slot');

// A slot that parses but is not on offer — outside the working hours — must be
// refused by the server. The picker only ever shows real slots, so anything
// else arrives from a hand-made post.
$res = bk_submit($type->get('bty_slug'), $day . ' 22:00:00');
check(bk_errors($res) && strpos(implode(' ', bk_errors($res)), 'just taken') !== false,
	'A time outside the host working hours is refused', json_encode(bk_errors($res)));
check(count(bk_rows($type)) === $before, 'A time outside working hours created no booking');

// Same test one step subtler: a well-formed time inside the window but off the
// increment grid (09:30 when slots start on the hour) is not a slot either.
$res = bk_submit($type->get('bty_slug'), $day . ' 09:30:00');
check(count(bk_rows($type)) === $before, 'A time off the increment grid created no booking');


// ============================================================================
section('A taken slot stops being offered');

$res = bk_submit($type->get('bty_slug'), $day . ' 10:00:00', array('invitee_notes' => 'first booking'));
check(!bk_errors($res), 'A valid submission is accepted', json_encode(bk_errors($res)));
check($res->redirect && strpos($res->redirect, 'confirmed=') !== false,
	'A booking redirects to its confirmation', (string)$res->redirect);

$booking = bk_from_redirect($res);
check($booking && $booking->key, 'The confirmation token resolves to the new booking');
check((int)$booking->get('bkn_status') === Booking::BOOKING_STATUS_BOOKED,
	'The new booking is BOOKED, not a pending hold');
check($booking->get('bkn_start_time') === $day . ' 10:00:00', 'It holds the time that was picked',
	(string)$booking->get('bkn_start_time'));
check($booking->get('bkn_end_time') === $day . ' 11:00:00',
	'Its end is the start plus the type duration', (string)$booking->get('bkn_end_time'));
check((int)$booking->get('bkn_usr_user_id_booked') === (int)$host->key, 'The host is recorded as the booked party');

$after = bk_slots($type, $day);
check(!in_array($day . ' 10:00:00', $after), 'The booked hour is no longer offered', json_encode($after));
check(count($after) === 2, 'The other two hours are still offered', json_encode($after));

// The invitee is matched or created from the email — a booker with no account
// still has to become a real user for the booking to point at somebody.
$client = new User($booking->get('bkn_usr_user_id_client'), TRUE);
check($client->key, 'The booking points at an invitee user record');
check($client->get('usr_email') !== '', 'The invitee record carries the email that was booked with');

// Typing an address proves nothing about owning it. A visitor who types the
// email of an existing account must not have the booking, its intake answers
// and its manage link filed under that account; they are asked to sign in.
$repeat_email = $client->get('usr_email');
$rows_before_claim = count(bk_rows($type));
$res_claim = bk_submit($type->get('bty_slug'), $day . ' 11:00:00', array('invitee_email' => $repeat_email));
check(!$res_claim->redirect, 'A visitor typing an existing account\'s email gets no confirmation or manage token',
	(string)$res_claim->redirect);
check(strpos(implode(' ', bk_errors($res_claim)), 'sign in') !== false,
	'The visitor is asked to sign in to book with that email', json_encode(bk_errors($res_claim)));
check(count(bk_rows($type)) === $rows_before_claim, 'No booking was filed under the existing account');

$member = make_user('BkMember');
$res_claim = bk_submit($type->get('bty_slug'), $day . ' 11:00:00', array('invitee_email' => $member->get('usr_email')));
check(!$res_claim->redirect && bk_errors($res_claim), 'A visitor cannot book under a member\'s email',
	json_encode(bk_errors($res_claim)));
bk_signin($host);
$res_claim = bk_submit($type->get('bty_slug'), $day . ' 11:00:00', array('invitee_email' => $member->get('usr_email')));
check(!$res_claim->redirect && bk_errors($res_claim), 'Being signed in as someone else does not admit a member\'s email either',
	json_encode(bk_errors($res_claim)));
bk_signin(null);

// Signed in as that account, booking again reuses the record rather than
// piling up a new half-populated user on every appointment.
bk_signin($client);
$res2 = bk_submit($type->get('bty_slug'), $day . ' 11:00:00', array('invitee_email' => $repeat_email));
bk_signin(null);
check(!bk_errors($res2), 'A second booking by the same person, signed in, is accepted', json_encode(bk_errors($res2)));
$booking2 = bk_from_redirect($res2);
check($booking2 && (int)$booking2->get('bkn_usr_user_id_client') === (int)$client->key,
	'The returning invitee is matched to their existing record, not duplicated');
check($booking2->get('bkn_action_token') !== $booking->get('bkn_action_token'),
	'Each booking gets its own action token');
check(strlen((string)$booking->get('bkn_action_token')) >= 40,
	'The action token is long enough to be unguessable', strlen((string)$booking->get('bkn_action_token')) . ' chars');

// Cancelling has to give the time back — a canceled booking that keeps blocking
// its slot silently removes availability the host never gets back.
$booking2->set('bkn_status', Booking::BOOKING_STATUS_CANCELED);
$booking2->save();
$freed = bk_slots($type, $day);
check(in_array($day . ' 11:00:00', $freed), 'A canceled booking releases its time', json_encode($freed));
check(!in_array($day . ' 10:00:00', $freed), 'The still-live booking keeps holding its time');


// ============================================================================
section('The double-booking guard');

// The picker's slot list can be minutes old by the time the form is posted, so
// the slot the browser sends is a claim, not a fact. book_logic re-checks it
// inside a per-host advisory lock; without that re-check, two people who loaded
// the page together both get a confirmation for the same hour.
$host_d = bk_host('Dbl', 'UTC');
$sched_d = bk_schedule($host_d, 'UTC');
list($day_d, $dow_d) = bk_future_day(11);
bk_window($sched_d, $dow_d, '09:00:00', '11:00:00');
$type_d = bk_type($host_d);

$slots_d = bk_slots($type_d, $day_d);
check(count($slots_d) === 2, 'The contested day starts with two open hours', json_encode($slots_d));

$first = bk_submit($type_d->get('bty_slug'), $day_d . ' 09:00:00');
check(!bk_errors($first), 'The first booker gets the slot', json_encode(bk_errors($first)));

$loser_email = 'bkflow_loser_' . $RUN . '@dev.getjoinery.com';
$second = bk_submit($type_d->get('bty_slug'), $day_d . ' 09:00:00', array('invitee_email' => $loser_email));
check(bk_errors($second), 'The second booker for the same hour is refused');
check(strpos(implode(' ', bk_errors($second)), 'just taken') !== false,
	'The refusal tells them the time was taken', json_encode(bk_errors($second)));
check(!$second->redirect, 'The losing booker is not sent to a confirmation page');

$rows = bk_rows($type_d);
check(count($rows) === 1, 'Exactly one booking exists for the contested hour', count($rows) . ' rows');

// A lost race must not mint a user: the invitee is matched-or-created only
// after the slot is confirmed free, inside the booking transaction, so the
// loser's email leaves no usr_users row behind.
$loser_q = DbConnector::get_instance()->get_db_link()->prepare(
	'SELECT usr_user_id FROM usr_users WHERE usr_email = ?');
$loser_q->execute(array($loser_email));
$loser_row = $loser_q->fetchColumn();
check($loser_row === false, 'The losing booker leaves no user row behind',
	$loser_row ? 'user id ' . $loser_row : '');
if ($loser_row) { harness_register_row('usr_users', 'usr_user_id', $loser_row); }

// The loser must still be able to take a different time — a conflict is not a
// dead end, and the failed attempt must not have consumed anything.
$third = bk_submit($type_d->get('bty_slug'), $day_d . ' 10:00:00');
check(!bk_errors($third), 'The other hour is still bookable after the conflict', json_encode(bk_errors($third)));
check(count(bk_rows($type_d)) === 2, 'Two bookings now exist, one per hour');
check(count(bk_slots($type_d, $day_d)) === 0, 'With both hours taken, nothing is offered');

// A second booking type sharing the host must respect the same busy time: the
// host is one person, so a booking made through one type blocks the other.
$type_d2 = bk_type($host_d);
check(count(bk_slots($type_d2, $day_d)) === 0,
	'A different booking type on the same host sees the host as busy');


// ============================================================================
section('Times are stored in both zones');

// The host types working hours as wall-clock ("9am"), so what a booking becomes
// in UTC depends on the date, not on a fixed offset. Two dates are chosen by
// their actual New York offset so the assertion can name the UTC hour outright
// instead of recomputing it with the same conversion the code uses.
function bk_first_date_with_offset($tz, $wanted_offset_hours, $max_days = 280) {
	for ($d = 8; $d <= $max_days; $d++) {
		$date = gmdate('Y-m-d', strtotime('+' . $d . ' days'));
		$dtz = new DateTimeZone($tz);
		$off = $dtz->getOffset(new DateTime($date . ' 12:00:00', $dtz)) / 3600;
		if ((int)$off === $wanted_offset_hours) { return $date; }
	}
	return null;
}

$edt_date = bk_first_date_with_offset('America/New_York', -4);
$est_date = bk_first_date_with_offset('America/New_York', -5);
check($edt_date !== null, 'Found a date on New York summer time to test against', (string)$edt_date);
check($est_date !== null, 'Found a date on New York winter time to test against', (string)$est_date);

$host_tz = bk_host('Tz', 'America/New_York');
$sched_tz = bk_schedule($host_tz, 'America/New_York');
$type_tz = bk_type($host_tz);

if ($edt_date && $est_date) {
	bk_window($sched_tz, (int)gmdate('w', strtotime($edt_date)), '09:00:00', '10:00:00');
	$edt_slots = bk_slots($type_tz, $edt_date);
	check(in_array($edt_date . ' 13:00:00', $edt_slots),
		'9am New York on summer time is 13:00 UTC', json_encode($edt_slots));

	bk_window($sched_tz, (int)gmdate('w', strtotime($est_date)), '09:00:00', '10:00:00');
	$est_slots = bk_slots($type_tz, $est_date);
	check(in_array($est_date . ' 14:00:00', $est_slots),
		'The same 9am on winter time is 14:00 UTC', json_encode($est_slots));
	check($edt_date . ' 13:00:00' !== $est_date . ' 14:00:00',
		'The two sides of the change produce different UTC hours for one wall-clock time');

	// The invitee sees their own zone on the confirmation and the calendar
	// invite, so their local rendering is stored alongside the UTC instant.
	$res = bk_submit($type_tz->get('bty_slug'), $edt_date . ' 13:00:00', array('invitee_timezone' => 'Asia/Tokyo'));
	check(!bk_errors($res), 'A booking across zones is accepted', json_encode(bk_errors($res)));
	$btz = bk_from_redirect($res);
	check($btz && $btz->get('bkn_invitee_timezone') === 'Asia/Tokyo', 'The invitee timezone is recorded');
	// 13:00 UTC is 22:00 the same day in Tokyo (UTC+9, no DST).
	check($btz && substr((string)$btz->get('bkn_start_time_local'), 11, 5) === '22:00',
		'The invitee local start is their own wall-clock time',
		(string)($btz ? $btz->get('bkn_start_time_local') : ''));
	check($btz && substr((string)$btz->get('bkn_end_time_local'), 11, 5) === '23:00',
		'The invitee local end follows the same conversion',
		(string)($btz ? $btz->get('bkn_end_time_local') : ''));
	check($btz && $btz->get('bkn_start_time') === $edt_date . ' 13:00:00',
		'The stored UTC instant is untouched by the invitee zone');
	// Chrome reports India's zone by the name it had long ago, which PHP does not know.
	$btz->set('bkn_status', Booking::BOOKING_STATUS_CANCELED);
	$btz->save();
	$res = bk_submit($type_tz->get('bty_slug'), $edt_date . ' 13:00:00', array('invitee_timezone' => 'Asia/Calcutta'));
	$old = bk_errors($res) ? null : bk_from_redirect($res);
	check($old && $old->get('bkn_invitee_timezone') === 'Asia/Kolkata' && substr((string)$old->get('bkn_start_time_local'), 11, 5) === '18:30',
		'A guest whose browser says Asia/Calcutta can book, in their own zone', json_encode(bk_errors($res)));
} else {
	harness_skip('New York DST comparisons', 'could not locate both offsets in the search window');
}


// ============================================================================
section('Per-period booking caps');

// A cap is a promise about the host's day, not about one booking type's day.
// It is counted in the host's zone because "two a day" means their day.
$host_c = bk_host('Cap', 'UTC');
$sched_c = bk_schedule($host_c, 'UTC');
list($day_c, $dow_c) = bk_future_day(12);
bk_window($sched_c, $dow_c, '09:00:00', '13:00:00');
$type_c = bk_type($host_c, array('bty_max_per_day' => 2));

check(count(bk_slots($type_c, $day_c)) === 4, 'The capped day starts with four open hours');

$r1 = bk_submit($type_c->get('bty_slug'), $day_c . ' 09:00:00');
check(!bk_errors($r1), 'The first booking under the cap is accepted', json_encode(bk_errors($r1)));
check(count(bk_slots($type_c, $day_c)) === 3, 'One booking leaves three hours (cap not yet reached)');

$r2 = bk_submit($type_c->get('bty_slug'), $day_c . ' 10:00:00');
check(!bk_errors($r2), 'The second booking reaches the cap', json_encode(bk_errors($r2)));
check(count(bk_slots($type_c, $day_c)) === 0,
	'At the cap the rest of the day stops being offered, not just the booked hours',
	json_encode(bk_slots($type_c, $day_c)));

// A cap that only hides slots but still accepts a posted one is not a cap.
$r3 = bk_submit($type_c->get('bty_slug'), $day_c . ' 11:00:00');
check(bk_errors($r3), 'A posted time past the daily cap is refused', json_encode(bk_errors($r3)));
check(count(bk_rows($type_c)) === 2, 'The cap holds at two bookings for the day');

// The cap is per period, so the next week is unaffected.
$day_c_next = gmdate('Y-m-d', strtotime($day_c . ' +7 days'));
check(count(bk_slots($type_c, $day_c_next)) === 4, 'The following week opens fresh under a daily cap');

// A live paid hold counts toward the cap exactly like a confirmation — slot
// availability and the cap counter answer through one predicate
// (Booking::occupies_host_time), so they cannot disagree about what a hold
// is. An expired hold counts for neither.
$host_h = bk_host('HoldCap', 'UTC');
$sched_h = bk_schedule($host_h, 'UTC');
list($day_h, $dow_h) = bk_future_day(19);
bk_window($sched_h, $dow_h, '09:00:00', '13:00:00');
$type_h = bk_type($host_h, array('bty_max_per_day' => 1));

check(count(bk_slots($type_h, $day_h)) === 4, 'The hold-cap day starts with four open hours');

$holder = make_user('BkHoldCap');
$hold = new Booking(NULL);
$hold->set('bkn_provider', 'native');
$hold->set('bkn_bty_booking_type_id', $type_h->key);
$hold->set('bkn_usr_user_id_booked', $host_h->key);
$hold->set('bkn_usr_user_id_client', $holder->key);
$hold->set('bkn_start_time', $day_h . ' 09:00:00');
$hold->set('bkn_end_time', $day_h . ' 10:00:00');
$hold->set('bkn_status', Booking::BOOKING_STATUS_CREATED);
$hold->set('bkn_hold_expires_time', gmdate('Y-m-d H:i:s', time() + 900));
$hold->set('bkn_action_token', Booking::make_action_token());
$hold->save();
harness_register_row('bkn_bookings', 'bkn_booking_id', $hold->key);

check(count(bk_slots($type_h, $day_h)) === 0,
	'A live paid hold consumes the daily cap, not just its own hour',
	json_encode(bk_slots($type_h, $day_h)));

$hold->set('bkn_hold_expires_time', gmdate('Y-m-d H:i:s', time() - 60));
$hold->save();
check(count(bk_slots($type_h, $day_h)) === 4,
	'An expired hold releases the cap along with its hour',
	json_encode(bk_slots($type_h, $day_h)));


// ============================================================================
section('Intake questions travel with the booking');

$host_q = bk_host('Intake', 'UTC');
$sched_q = bk_schedule($host_q, 'UTC');
list($day_q, $dow_q) = bk_future_day(13);
bk_window($sched_q, $dow_q, '09:00:00', '11:00:00');

$survey = new Survey(NULL);
$survey->set('svy_name', harness_fixture_name('Intake ' . $RUN));
$survey->save();
$survey->load();
harness_register_row('svy_surveys', 'svy_survey_id', $survey->key);

$question = new Question(NULL);
$question->set('qst_question', 'What is this about?');
$question->set('qst_type', Question::TYPE_SHORT_TEXT);
$question->save();
$question->load();
harness_register_row('qst_questions', 'qst_question_id', $question->key);

$sq = new SurveyQuestion(NULL);
$sq->set('srq_svy_survey_id', $survey->key);
$sq->set('srq_qst_question_id', $question->key);
$sq->save();
$sq->load();
harness_register_row('srq_survey_questions', 'srq_survey_question_id', $sq->key);

$type_q = bk_type($host_q, array('bty_svy_survey_id' => $survey->key));
$res = bk_submit($type_q->get('bty_slug'), $day_q . ' 09:00:00', array(
	'question_' . $question->key => 'A leaking gutter',
));
check(!bk_errors($res), 'A booking with intake answers is accepted', json_encode(bk_errors($res)));
$bq = bk_from_redirect($res);

$ans = $db->prepare('SELECT sva_answer, sva_usr_user_id FROM sva_survey_answers WHERE sva_svy_survey_id = ? AND sva_qst_question_id = ?');
$ans->execute(array($survey->key, $question->key));
$ans_rows = $ans->fetchAll(PDO::FETCH_ASSOC);
check(count($ans_rows) === 1, 'The intake answer is stored once', count($ans_rows) . ' rows');
check($ans_rows && $ans_rows[0]['sva_answer'] === 'A leaking gutter', 'The answer text is what was submitted');
check($bq && $ans_rows && (int)$ans_rows[0]['sva_usr_user_id'] === (int)$bq->get('bkn_usr_user_id_client'),
	'The answer is filed against the invitee, not the host');
foreach ($ans_rows as $r) {
	$db->prepare('DELETE FROM sva_survey_answers WHERE sva_svy_survey_id = ? AND sva_qst_question_id = ?')
		->execute(array($survey->key, $question->key));
}

// An unanswered intake question must not store an empty row that later reads
// as "they said nothing" rather than "they were never asked".
$res = bk_submit($type_q->get('bty_slug'), $day_q . ' 10:00:00', array('question_' . $question->key => ''));
$ans->execute(array($survey->key, $question->key));
check(count($ans->fetchAll(PDO::FETCH_ASSOC)) === 0, 'A blank intake answer stores nothing');

// A person has one answer to a question of a survey: booking again changes it.
$again = make_user('BkAgain');
harness_defer(function () use ($db, $again) { $db->prepare('DELETE FROM sva_survey_answers WHERE sva_usr_user_id = ?')->execute(array($again->key)); });
list($day_r, $dow_r) = bk_future_day(15);
bk_window($sched_q, $dow_r, '09:00:00', '11:00:00');
bk_signin($again);
$given = array();
foreach (array('09:00:00' => 'A new roof', '10:00:00' => 'The roof, and a window') as $time => $answer) {
	$res = bk_submit($type_q->get('bty_slug'), $day_r . ' ' . $time, array('invitee_email' => $again->get('usr_email'), 'question_' . $question->key => $answer));
	$given[] = bk_errors($res) ?: 'booked';
}
bk_signin(null);
$ans->execute(array($survey->key, $question->key));
$ans_rows = $ans->fetchAll(PDO::FETCH_ASSOC);
check($given === array('booked', 'booked') && count($ans_rows) === 1 && (int)$ans_rows[0]['sva_usr_user_id'] === (int)$again->key
	&& $ans_rows[0]['sva_answer'] === 'The roof, and a window', 'The same person booking again changes their intake answer', json_encode(array($given, $ans_rows)));


// ============================================================================
section('The manage link is the invitee credential');

$host_m = bk_host('Manage', 'UTC');
$sched_m = bk_schedule($host_m, 'UTC');
list($day_m, $dow_m) = bk_future_day(14);
bk_window($sched_m, $dow_m, '09:00:00', '13:00:00');
$type_m = bk_type($host_m, array('bty_cancel_notice_minutes' => 0));

$res = bk_submit($type_m->get('bty_slug'), $day_m . ' 09:00:00');
$bm = bk_from_redirect($res);
check($bm && $bm->key, 'A booking to manage was created');
$token = $bm->get('bkn_action_token');

$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $token), 'GET');
check(isset($res->data['booking']) && $res->data['booking'] && $res->data['booking']->key == $bm->key,
	'The token opens its own booking');

// The token is the whole credential, so a wrong one must resolve to nothing —
// not to the most recent booking, and not to a page that still offers actions.
$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => str_repeat('a', 40)), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'A wrong token opens nothing');
$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array(), 'GET');
check(isset($res->data['is_valid_page']) && $res->data['is_valid_page'] === false,
	'No token opens nothing');
check(Booking::GetByToken('') === false, 'An empty token resolves to no booking');
check(Booking::GetByToken(null) === false, 'A null token resolves to no booking');

// Cancel through the link.
$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $token, 'cancel_booking' => '1', 'cancel_reason' => 'schedule clash'), 'POST');
check($res->redirect && strpos($res->redirect, 'canceled=1') !== false,
	'Cancelling redirects to the confirmation', (string)$res->redirect);
$bm->load();
check((int)$bm->get('bkn_status') === Booking::BOOKING_STATUS_CANCELED, 'The booking is canceled');
check($bm->get('bkn_canceled_by') === 'invitee', 'The cancellation is attributed to the invitee');
check($bm->get('bkn_cancel_reason') === 'schedule clash', 'The reason is kept');
check(in_array($day_m . ' 09:00:00', bk_slots($type_m, $day_m)), 'The canceled hour is offered again');

// A booking that is already finished must not be cancelable a second time —
// the emailed link lives forever in an inbox and gets clicked again.
$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $token), 'GET');
check(isset($res->data['already_done']) && $res->data['already_done'] === true,
	'A canceled booking is shown as already resolved');

// Reschedule moves the row rather than making a second one, so the old time
// comes back and the invitee keeps one booking, not two.
$res = bk_submit($type_m->get('bty_slug'), $day_m . ' 10:00:00', array('invitee_timezone' => 'America/New_York'));
$br = bk_from_redirect($res);
check($br && $br->key, 'A booking to reschedule was created');
$rtoken = $br->get('bkn_action_token');
$rows_before = count(bk_rows($type_m));

$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $rtoken, 'reschedule_booking' => '1', 'slot_start' => $day_m . ' 12:00:00'), 'POST');
check($res->redirect && strpos($res->redirect, 'rescheduled=1') !== false,
	'Rescheduling redirects to the confirmation', (string)$res->redirect);
$br->load();
check($br->get('bkn_start_time') === $day_m . ' 12:00:00', 'The booking now holds the new time',
	(string)$br->get('bkn_start_time'));
check($br->get('bkn_end_time') === $day_m . ' 13:00:00', 'The end moved with it');
check(count(bk_rows($type_m)) === $rows_before, 'Rescheduling did not create a second booking');
check($br->get('bkn_action_token') === $rtoken, 'The manage link still works after a reschedule');
$slots_m = bk_slots($type_m, $day_m);
check(in_array($day_m . ' 10:00:00', $slots_m), 'The old time is released', json_encode($slots_m));
check(!in_array($day_m . ' 12:00:00', $slots_m), 'The new time is held');
// The local rendering has to be recomputed, or the invitee is emailed the old
// wall-clock time for the new appointment. 12:00 UTC is 08:00 in New York on
// summer time and 07:00 on winter time, so the hour follows the day's offset.
$ny = new DateTimeZone('America/New_York');
$ny_hour = 12 + (int)($ny->getOffset(new DateTime($day_m . ' 12:00:00', $ny)) / 3600);
check(substr((string)$br->get('bkn_start_time_local'), 11, 5) === sprintf('%02d:00', $ny_hour),
	'The invitee local time was recomputed for the new slot',
	(string)$br->get('bkn_start_time_local'));

// A reschedule onto a taken time is the same race as a first booking.
$res = bk_submit($type_m->get('bty_slug'), $day_m . ' 11:00:00');
check(!bk_errors($res), 'A second booking fills another hour', json_encode(bk_errors($res)));
$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $rtoken, 'reschedule_booking' => '1', 'slot_start' => $day_m . ' 11:00:00'), 'POST');
check(bk_errors($res), 'Rescheduling onto a taken hour is refused', json_encode(bk_errors($res)));
$br->load();
check($br->get('bkn_start_time') === $day_m . ' 12:00:00', 'The refused reschedule left the booking where it was');

$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $rtoken, 'reschedule_booking' => '1', 'slot_start' => 'sometime next week'), 'POST');
check(in_array('Please pick a new time.', bk_errors($res)), 'A malformed reschedule time is refused');


// ============================================================================
section('A slot that ends on another UTC day than it starts on');

// 3 pm to 6 pm where the host is (UTC-8, no summer time) is 23:00 to 02:00 UTC.
$host_n = bk_host('Midnight', 'Etc/GMT+8');
$sched_n = bk_schedule($host_n, 'Etc/GMT+8');
for ($d = 0; $d < 7; $d++) { bk_window($sched_n, $d, '15:00:00', '18:00:00'); }
$type_n = bk_type($host_n, array('bty_cancel_notice_minutes' => 0, 'bty_slot_increment_minutes' => 30));
$last = gmdate('Y-m-t', strtotime(gmdate('Y-m-01') . ' +1 month'));   // the last day of next month
$after = gmdate('Y-m-d', strtotime($last . ' +1 day'));

$res = bk_submit($type_n->get('bty_slug'), $last . ' 23:00:00');
check(!bk_errors($res) && $res->redirect, 'A slot that ends at midnight UTC can be booked', json_encode(bk_errors($res)));
$bn = bk_from_redirect($res);
if ($bn) {
	$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
		array('token' => $bn->get('bkn_action_token'), 'reschedule_booking' => '1', 'slot_start' => $after . ' 23:30:00'), 'POST');
	$bn->load();
	check(!bk_errors($res) && $bn->get('bkn_start_time') === $after . ' 23:30:00', 'A booking can be moved to a slot that crosses midnight UTC',
		json_encode(bk_errors($res)));
}
$range = function ($from, $to) use ($type_n) {
	$res = harness_call_logic('plugins/bookings/logic/booking_slots_logic.php', 'booking_slots_logic',
		array('slug' => $type_n->get('bty_slug'), 'start' => $from . ' 00:00:00', 'end' => $to . ' 00:00:00'), 'GET');
	return array_column($res->data['slots'], 'start');
};
$month = $range(substr($last, 0, 8) . '01', $after);
$next = $range($after, gmdate('Y-m-d', strtotime($after . ' +3 days')));
check(in_array($last . ' 23:30:00', $month, true), 'The month\'s list holds a slot that crosses its end', json_encode(array_slice($month, -3)));
check(!in_array($after . ' 00:00:00', $month, true) && $next[0] === $after . ' 00:00:00', 'and the next one starts with the next slot, none twice', json_encode(array_slice($next, 0, 3)));

// The free time kept after a booking reaches past midnight as well.
$type_b = bk_type($host_n, array('bty_slot_increment_minutes' => 15, 'bty_buffer_after_minutes' => 30));
$res = bk_submit($type_b->get('bty_slug'), $last . ' 23:00:00');
check(!bk_errors($res), 'A booking from 23:00 to 00:00 is made', json_encode(bk_errors($res)));
$res = bk_submit($type_b->get('bty_slug'), $after . ' 00:15:00');
check((bool)bk_errors($res), 'A time inside the half hour kept free after it is refused', (string)$res->redirect);
$res = bk_submit($type_b->get('bty_slug'), $after . ' 00:30:00');
check(!bk_errors($res), 'The first time after it is not', json_encode(bk_errors($res)));


// ============================================================================
section('The cancellation notice window');

// The policy exists so a host is not stood up with an hour's warning. It has to
// bind the invitee's self-service actions, which are the only ones it applies to.
$host_n = bk_host('Notice', 'UTC');
$sched_n = bk_schedule($host_n, 'UTC');
list($day_n, $dow_n) = bk_future_day(15);
bk_window($sched_n, $dow_n, '09:00:00', '11:00:00');
// Wider than the distance to the booking, so every slot on that day is inside
// the window and the rule is guaranteed to bind.
$type_n = bk_type($host_n, array('bty_cancel_notice_minutes' => 60 * 24 * 60));

$res = bk_submit($type_n->get('bty_slug'), $day_n . ' 09:00:00');
$bn = bk_from_redirect($res);
check($bn && $bn->key, 'A booking inside the notice window was created');

$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $bn->get('bkn_action_token'), 'cancel_booking' => '1'), 'POST');
check(bk_errors($res), 'Cancelling inside the notice window is refused', json_encode(bk_errors($res)));
check(!$res->redirect, 'The refused cancellation does not redirect');
$bn->load();
check((int)$bn->get('bkn_status') === Booking::BOOKING_STATUS_BOOKED, 'The booking is still live');

$res = harness_call_logic('plugins/bookings/logic/booking_manage_logic.php', 'booking_manage_logic',
	array('token' => $bn->get('bkn_action_token'), 'reschedule_booking' => '1', 'slot_start' => $day_n . ' 10:00:00'), 'POST');
check(bk_errors($res), 'Rescheduling inside the notice window is refused too');
$bn->load();
check($bn->get('bkn_start_time') === $day_n . ' 09:00:00', 'The booking did not move');

// The host is not bound by the invitee notice rule — they cancel their own day.
bk_signin($host_n);
$res = harness_call_logic('plugins/bookings/logic/my_bookings_logic.php', 'my_bookings_logic',
	array('cancel_booking' => '1', 'bkn_booking_id' => $bn->key, 'cancel_reason' => 'host is ill'), 'POST');
check($res->redirect && strpos($res->redirect, 'canceled=1') !== false, 'The host can cancel from their own list');
$bn->load();
check((int)$bn->get('bkn_status') === Booking::BOOKING_STATUS_CANCELED, 'The host cancellation took effect');
check($bn->get('bkn_canceled_by') === 'host', 'The cancellation is attributed to the host');

// Another host must not be able to cancel a booking that is not on their calendar.
$res = bk_submit($type_n->get('bty_slug'), $day_n . ' 10:00:00');
$bn2 = bk_from_redirect($res);
check($bn2 && $bn2->key, 'A booking on the first host was created for the ownership check');
bk_signin($host);
$res = harness_call_logic('plugins/bookings/logic/my_bookings_logic.php', 'my_bookings_logic',
	array('cancel_booking' => '1', 'bkn_booking_id' => $bn2->key, 'cancel_reason' => 'not mine'), 'POST');
$bn2->load();
check((int)$bn2->get('bkn_status') === Booking::BOOKING_STATUS_BOOKED,
	'A different host cannot cancel someone else\'s booking');
check($bn2->get('bkn_canceled_by') === '' || $bn2->get('bkn_canceled_by') === NULL,
	'The other host is not recorded against it');

// The refusal must be reported as a refusal — a foreign or missing id gets
// the error flag, never the success banner.
check($res->redirect && strpos($res->redirect, 'cancel_error=1') !== false
	&& strpos($res->redirect, 'canceled=1') === false,
	'The refused cancellation reports an error, not success',
	'redirect: ' . var_export($res->redirect, true));
$res = harness_call_logic('plugins/bookings/logic/my_bookings_logic.php', 'my_bookings_logic',
	array('cancel_booking' => '1', 'bkn_booking_id' => 999999999), 'POST');
check($res->redirect && strpos($res->redirect, 'cancel_error=1') !== false,
	'Cancelling a nonexistent booking reports an error, not success',
	'redirect: ' . var_export($res->redirect, true));

// A page opened earlier still shows its Cancel button. Only a booking that is
// still booked is cancelled by it, so its invitee is not mailed a second time.
$type_n->set('bty_send_native_emails', true);
$type_n->save();
$bk_mails = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$bk_mails) { $bk_mails[] = $message->getHtmlBody(); return true; };
$bk_admin = make_user('BkAdmin', 10);
$bk_cancel = array(
	'the host' => function ($b, $reason = 'from a stale page') use ($host_n) {
		bk_signin($host_n);
		return (string)harness_call_logic('plugins/bookings/logic/my_bookings_logic.php', 'my_bookings_logic',
			array('cancel_booking' => '1', 'bkn_booking_id' => $b->key, 'cancel_reason' => $reason), 'POST')->redirect;
	},
	'an admin' => function ($b, $reason = 'from a stale page') use ($bk_admin) {
		bk_signin($bk_admin);
		$_SESSION['permission'] = 10;
		return (string)harness_call_logic('plugins/bookings/logic/admin_booking_logic.php', 'admin_booking_logic',
			array('cancel_booking' => '1', 'bkn_booking_id' => $b->key, 'cancel_reason' => $reason), 'POST')->redirect;
	},
);
require_once(__DIR__ . '/../../../tests/lib/page.php');
$bk_forms = array(
	'the host' => array('plugins/bookings/views/profile/my_bookings.php', array('uri' => '/profile/bookings/my_bookings', 'user' => (int)$host_n->key, 'level' => 0)),
	'an admin' => array('plugins/bookings/admin/admin_booking.php', array('uri' => '/plugins/bookings/admin/admin_booking', 'get' => array('bkn_booking_id' => (int)$bn2->key), 'user' => (int)$bk_admin->key, 'level' => 10)),
);
foreach ($bk_cancel as $who => $cancel) {
	foreach (array(
		'already cancelled' => Booking::BOOKING_STATUS_CANCELED,
		'completed'         => Booking::BOOKING_STATUS_COMPLETED,
		'only held'         => Booking::BOOKING_STATUS_CREATED,
	) as $what => $status) {
		$bn2->set('bkn_status', $status);
		$bn2->set('bkn_canceled_by', NULL);
		$bn2->set('bkn_cancel_reason', NULL);
		SystemBase::rule_checked_write(function () use ($bn2) { $bn2->save(); });
		$bk_mails = array();
		$to = $cancel($bn2);
		$bn2->load();
		check(preg_match('/(cancel|change)_error=1/', $to) === 1 && (int)$bn2->get('bkn_status') === $status && !$bn2->get('bkn_cancel_reason') && $bk_mails === array(),
			"A booking $what is not cancelled by $who, and nobody is mailed", $to . ' status ' . $bn2->get('bkn_status') . ', ' . count($bk_mails) . ' mails');
	}
	$bn2->set('bkn_status', Booking::BOOKING_STATUS_BOOKED);
	SystemBase::rule_checked_write(function () use ($bn2) { $bn2->save(); });
	list($html) = harness_page_in_child(...$bk_forms[$who]);
	check(preg_match('~<form(?:(?!</form>).)*name="cancel_reason".*?</form>~s', $html, $m) === 1 && strpos($m[0], 'The invitee will read it') !== false
		&& strpos($m[0], 'name="cancel_booking"') !== false,
		"The form of $who says who reads the reason", strip_tags($m[0] ?? substr(strip_tags($html), 0, 200)));
	$bk_mails = array();
	$to = $cancel($bn2);
	$bn2->load();
	check(strpos($to, '_error') === false && (int)$bn2->get('bkn_status') === Booking::BOOKING_STATUS_CANCELED && count($bk_mails) === 1,
		"One still booked is cancelled by $who, and its invitee is mailed once", $to . ' ' . count($bk_mails) . ' mails');
	// The invitee reads the reason typed for this cancellation, and only that one.
	foreach (array('I am <ill> & away' => 'Reason: I am  &amp; away<', '' => null) as $typed => $said) {
		$bn2->set('bkn_status', Booking::BOOKING_STATUS_BOOKED);
		$bn2->set('bkn_cancel_reason', 'an old private note');
		SystemBase::rule_checked_write(function () use ($bn2) { $bn2->save(); });
		$bk_mails = array();
		$cancel($bn2, $typed);
		$mail = (string)($bk_mails[0] ?? 'no mail');
		check(count($bk_mails) === 1 && strpos($mail, 'an old private note') === false
			&& ($said === null ? strpos($mail, 'Reason') === false : strpos($mail, $said) !== false),
			$said === null ? "With no reason typed by $who, the mail gives none, though an old one is saved" : "A reason typed by $who is in the invitee's mail", $mail);
	}
}
EmailSender::$capture = null;
// The last one is cancelled: neither of the other two buttons of a stale admin page undoes that.
bk_signin($bk_admin);
$_SESSION['permission'] = 10;
foreach (array('mark_completed', 'mark_no_show') as $button) {
	$to = (string)harness_call_logic('plugins/bookings/logic/admin_booking_logic.php', 'admin_booking_logic',
		array($button => '1', 'bkn_booking_id' => $bn2->key), 'POST')->redirect;
	$bn2->load();
	check(strpos($to, 'change_error=1') !== false && (int)$bn2->get('bkn_status') === Booking::BOOKING_STATUS_CANCELED && !$bn2->get('bkn_is_no_show'),
		"A cancelled booking stays cancelled when $button is pressed", $to . ' status ' . $bn2->get('bkn_status'));
}
bk_signin(null);


// ============================================================================
section('The hours a host saves');

$host_h = bk_host('Hours', 'America/New_York');
$sched_h = bk_schedule($host_h, 'America/New_York');
harness_defer(function () use ($sched_h) {
	foreach (array('MultiScheduleWindow', 'MultiScheduleOverride') as $rows) {
		foreach (new $rows(array('schedule_id' => $sched_h->key)) as $r) { $r->permanent_delete(); }
	}
});
$type_h = bk_type($host_h, array('bty_rolling_days' => 300));
/** Post the availability form as the host: what it answers, and the hours stored afterwards. */
$save_hours = function (array $post) use ($host_h, $sched_h) {
	bk_signin($host_h);
	$res = harness_call_logic('plugins/bookings/logic/availability_logic.php', 'availability_logic',
		$post + array('save_availability' => '1', 'sch_timezone' => 'America/New_York'), 'POST');
	bk_signin(null);
	$stored = array();
	foreach (new MultiScheduleWindow(array('schedule_id' => $sched_h->key, 'deleted' => false), array('scw_schedule_window_id' => 'ASC')) as $w) {
		$stored[] = $w->get('scw_day_of_week') . ' ' . $w->get('scw_start_time') . '-' . $w->get('scw_end_time');
	}
	foreach (new MultiScheduleOverride(array('schedule_id' => $sched_h->key, 'deleted' => false), array('sco_schedule_override_id' => 'ASC')) as $o) {
		$stored[] = substr($o->get('sco_date'), 0, 10) . ' ' . ($o->get('sco_start_time') === NULL ? 'closed' : $o->get('sco_start_time') . '-' . $o->get('sco_end_time'));
	}
	return array($res, $stored);
};
list($evening, $evening_dow) = bk_future_day(20);
$closed_day = gmdate('Y-m-d', strtotime($evening . ' +1 day'));
$late_day = gmdate('Y-m-d', strtotime($evening . ' +2 days'));
$good = array(
	'win_day' => array((string)$evening_dow, '3'), 'win_start' => array('20:00:00', ''), 'win_end' => array('24:00:00', ''),
	'ovr_date' => array($closed_day, $late_day, ''), 'ovr_unavailable' => array(0 => '1'), 'ovr_start' => array('', '22:00:00', ''), 'ovr_end' => array('', '00:00:00', ''),
);
$hours = array("$evening_dow 20:00:00-24:00:00", "$closed_day closed", "$late_day 22:00:00-24:00:00");
list($res, $stored) = $save_hours($good);
check($res->redirect === '/profile/bookings/availability?saved=1' && $stored === $hours, 'hours that end at midnight are kept', json_encode(array(bk_errors($res), $stored)));

$offered = array();
foreach (array($evening, $closed_day) as $utc_day) {
	foreach (bk_slots($type_h, $utc_day) as $slot) { $offered[] = LibraryFunctions::convert_time($slot, 'UTC', 'America/New_York', 'Y-m-d H:i'); }
}
check($offered === array("$evening 20:00", "$evening 21:00", "$evening 22:00", "$evening 23:00"), 'and the hour before midnight is offered', json_encode($offered));

foreach (array(
	'a window that ends before it starts'       => array('win_day' => array('1', '2'), 'win_start' => array('09:00:00', '17:00:00'), 'win_end' => array('12:00:00', '09:00:00')),
	'a window with no end'                      => array('win_day' => array('1'), 'win_start' => array('09:00:00'), 'win_end' => array('')),
	'an override that ends before it starts'    => array('win_day' => array('1'), 'win_start' => array('09:00:00'), 'win_end' => array('12:00:00'),
		'ovr_date' => array($closed_day), 'ovr_start' => array('15:00:00'), 'ovr_end' => array('10:00:00')),
	'an override with neither hours nor a tick' => array('win_day' => array('1'), 'win_start' => array('09:00:00'), 'win_end' => array('12:00:00'),
		'ovr_date' => array($closed_day), 'ovr_start' => array(''), 'ovr_end' => array('')),
	'a time that is not one'                    => array('win_day' => array('1'), 'win_start' => array('nine'), 'win_end' => array('12:00:00')),
) as $what => $bad) {
	try { list($res, $stored) = $save_hours($bad + array('sch_timezone' => 'Europe/London')); }
	catch (\Throwable $e) { $res = LogicResult::render(array('errors' => array())); $stored = array($e->getMessage()); }
	$sched_h->load();
	check(bk_errors($res) && $stored === $hours && $sched_h->get('sch_timezone') === 'America/New_York',
		"$what is refused, and the hours stored stay as they were", json_encode(array(bk_errors($res), $stored, $sched_h->get('sch_timezone'))));
}
require_once(__DIR__ . '/../../../tests/lib/page.php');
$form = function (array $post = array()) use ($host_h) {
	list($html) = harness_page_in_child('plugins/bookings/views/profile/availability.php', array('uri' => '/profile/bookings/availability',
		'post' => $post, 'user' => (int)$host_h->key, 'level' => 0));
	$picked = array();
	preg_match_all('~<select name="((?:win|ovr)_(?:day|start|end))\[\d+\]">.*?</select>~s', $html, $m, PREG_SET_ORDER);
	foreach ($m as $select) { $picked[] = preg_match('~value="([^"]*)" selected~', $select[0], $v) ? $v[1] : ''; }
	return array($html, $picked, preg_match_all('~data-av-unavailable checked~', $html));
};
list($html, $picked, $ticks) = $form();
check($picked === array((string)$evening_dow, '20:00:00', '24:00:00', '', '', '22:00:00', '24:00:00') && $ticks === 1, 'the page opens with them, midnight chosen', json_encode($picked) . " $ticks");
check(preg_match('~<select name="win_end\[0\]">(.*?)</select>~s', $html, $m) === 1 && strpos($m[1], 'value="00:00:00"') === false
	&& preg_match('~"end_options":(\[\[.*?\]\])~', $html, $c) === 1 && strpos($c[1], '24:00:00') !== false && strpos($c[1], '["00:00:00"') === false,
	'an end time is never the start of its day, in a row added later either');
list($html, $picked, $ticks) = $form(array('save_availability' => '1', 'sch_timezone' => 'Europe/London', 'win_day' => array('1', '2'), 'win_start' => array('09:00:00', '17:00:00'),
	'win_end' => array('12:00:00', '09:00:00'), 'ovr_date' => array($closed_day), 'ovr_start' => array(''), 'ovr_end' => array('')));
check(strpos($html, 'class="av-error"') !== false && $picked === array('1', '09:00:00', '12:00:00', '2', '17:00:00', '09:00:00', '', '') && $ticks === 0
	&& strpos($html, 'value="' . $closed_day . '"') !== false, 'a refused form comes back as it was filled in', json_encode($picked) . " $ticks");


// ============================================================================
section('The bookable window');

// Working hours say which hours of a day are open; the window says which days
// are open at all. They are separate gates and a booking has to clear both —
// a host with Monday hours forever still should not be booked eleven months out.
$host_w = bk_host('Window', 'UTC');
$sched_w = bk_schedule($host_w, 'UTC');
for ($d = 0; $d < 7; $d++) { bk_window($sched_w, $d, '09:00:00', '12:00:00'); }

$in7 = gmdate('Y-m-d', strtotime('+7 days'));
$yesterday = gmdate('Y-m-d', strtotime('-1 day'));

// Rolling horizon: bookable from now out to N days, and no further.
$type_roll = bk_type($host_w, array('bty_rolling_days' => 14));
check(count(bk_slots($type_roll, $in7)) === 3, 'A day inside the rolling horizon is open');
check(count(bk_slots($type_roll, gmdate('Y-m-d', strtotime('+20 days')))) === 0,
	'A day past the rolling horizon is closed');
check(count(bk_slots($type_roll, $yesterday)) === 0, 'A day in the past is closed');
$res = bk_submit($type_roll->get('bty_slug'), $yesterday . ' 09:00:00');
check(bk_errors($res), 'A time in the past is refused, not just hidden', json_encode(bk_errors($res)));
$res = bk_submit($type_roll->get('bty_slug'), gmdate('Y-m-d', strtotime('+20 days')) . ' 09:00:00');
check(bk_errors($res), 'A time past the horizon is refused, not just hidden', json_encode(bk_errors($res)));

// Fixed window: a type that only runs between two dates, e.g. a conference.
$w_start = gmdate('Y-m-d', strtotime('+10 days'));
$w_end   = gmdate('Y-m-d', strtotime('+12 days'));
$type_fix = bk_type($host_w, array('bty_window_start' => $w_start, 'bty_window_end' => $w_end));
check(count(bk_slots($type_fix, $in7)) === 0, 'Before the fixed window opens, nothing is offered');
check(count(bk_slots($type_fix, gmdate('Y-m-d', strtotime('+11 days')))) === 3,
	'Inside the fixed window the working hours apply as normal');
check(count(bk_slots($type_fix, $w_end)) === 3, 'The last day of the window is included, not cut off');
check(count(bk_slots($type_fix, gmdate('Y-m-d', strtotime('+13 days')))) === 0,
	'After the window closes, nothing is offered');

// Minimum notice: how much warning the host insists on.
$type_notice = bk_type($host_w, array('bty_min_notice_minutes' => 60 * 24 * 3));
check(count(bk_slots($type_notice, gmdate('Y-m-d', strtotime('+1 day')))) === 0,
	'A day inside the minimum-notice period is closed');
check(count(bk_slots($type_notice, gmdate('Y-m-d', strtotime('+5 days')))) === 3,
	'A day beyond the minimum-notice period is open');
$res = bk_submit($type_notice->get('bty_slug'), gmdate('Y-m-d', strtotime('+1 day')) . ' 09:00:00');
check(bk_errors($res), 'A too-soon time is refused, not just hidden', json_encode(bk_errors($res)));


// ============================================================================
section('Bot defences on the public form');

$host_s = bk_host('Spam', 'UTC');
$sched_s = bk_schedule($host_s, 'UTC');
list($day_s, $dow_s) = bk_future_day(16);
bk_window($sched_s, $dow_s, '09:00:00', '12:00:00');
$type_s = bk_type($host_s);
$spam_email = 'bkflow_' . $RUN . '_spam@dev.getjoinery.com';

$res = bk_submit($type_s->get('bty_slug'), $day_s . ' 09:00:00', array('invitee_email' => $spam_email, 'website_url' => 'http://spam.example'));
check(!$res->redirect && bk_errors($res), 'A filled honeypot field refuses the booking', json_encode(bk_errors($res)));
$answer = (string)Globalvars::get_instance()->get_setting('anti_spam_answer');
if ($answer !== '') {
	$res = bk_submit($type_s->get('bty_slug'), $day_s . ' 09:00:00', array('invitee_email' => $spam_email, 'antispam_question' => $answer . '_wrong'));
	check(!$res->redirect && strpos(implode(' ', bk_errors($res)), 'anti-spam') !== false,
		'A wrong anti-spam answer refuses the booking', json_encode(bk_errors($res)));
} else {
	harness_skip('A wrong anti-spam answer refuses the booking', 'no anti_spam_answer is configured');
}
check(count(bk_rows($type_s)) === 0 && !User::GetByEmail($spam_email),
	'The refused bot made no booking and no account');

// The attempt limit counts every attempt from one network, successes included.
$flood_ip = '198.51.100.250';
$flood_res = null;
for ($i = 0; $i < 11; $i++) {
	$flood_res = bk_submit($type_s->get('bty_slug'), 'not-a-slot', array('_remote_addr' => $flood_ip));
}
check(strpos(implode(' ', bk_errors($flood_res)), 'Too many') !== false,
	'An eleventh attempt from one network inside fifteen minutes is refused', json_encode(bk_errors($flood_res)));
$res = bk_submit($type_s->get('bty_slug'), 'not-a-slot');
check(strpos(implode(' ', bk_errors($res)), 'Too many') === false,
	'A different network is unaffected', json_encode(bk_errors($res)));


// ============================================================================
// Sweep the rows the logic created on its own: bookings for every type this run
// made, the invitees it minted, and the host notifications it raised. Registered
// last so it runs first — the fixture rows they point at go afterwards.
harness_defer(function () use ($BK_TYPE_IDS, $BK_HOST_IDS, $RUN) {
	$db = DbConnector::get_instance()->get_db_link();
	try {
		foreach ($BK_TYPE_IDS as $tid) {
			$db->prepare('DELETE FROM bkn_bookings WHERE bkn_bty_booking_type_id = ?')->execute(array($tid));
		}
		foreach ($BK_HOST_IDS as $hid) {
			$db->prepare('DELETE FROM ntf_notifications WHERE ntf_usr_user_id = ?')->execute(array($hid));
		}
		harness_delete_users('usr_email LIKE ?', array('bkflow_' . $RUN . '_%'));
	} catch (\Throwable $e) {
		echo '  WARNING: booking sweep failed: ' . $e->getMessage() . "\n";
	}
});

section('Addresses: the book area');

// Links follow the word the site gave the book area (plugin.json "areas"),
// and a booking page may not take a fixed page's word as its slug.
$book_base = PluginAreas::areaPath('bookings', 'book');
check($type_s->page_url() === $book_base . '/' . $type_s->get('bty_slug'),
	'A booking page is /{book word}/{slug}', (string)$type_s->page_url());
$probe = new Booking(NULL);
$probe->set('bkn_action_token', 'abc123');
check($probe->manage_url() === PluginHelper::url('bookings', 'book', 'manage') . '?token=abc123'
	&& strpos($probe->manage_url(), $book_base . '/manage?') === 0,
	'The manage link is /{book word}/manage?token=', $probe->manage_url());
$reserved = new BookingType(NULL);
$reserved->set('bty_slug', 'Manage');
$refused = false;
try { $reserved->prepare(); } catch (DisplayableBookingTypeException $e) { $refused = true; }
check($refused, 'A booking page cannot take the slug manage');

// ============================================================================
section('Where the site takes no sign-ups');

harness_set_setting_mem('register_active', '0');
bk_signin(null);
$host9 = bk_host('Closed', 'UTC');
list($day, $dow) = bk_future_day(11);
bk_window(bk_schedule($host9, 'UTC'), $dow, '09:00:00', '12:00:00');
$type = bk_type($host9);
$again = 'bkflow_' . $RUN . '_again@dev.getjoinery.com';
$first = bk_from_redirect(bk_submit($type->get('bty_slug'), $day . ' 09:00:00', array('invitee_email' => $again)));
$second = bk_from_redirect(bk_submit($type->get('bty_slug'), $day . ' 10:00:00', array('invitee_email' => $again)));
$client = $first ? (int)$first->get('bkn_usr_user_id_client') : 0;
check($client && $second && (int)$second->get('bkn_usr_user_id_client') === $client,
	'A guest books again with the same address, on the same account: there is no sign-in to ask for');
check($client && (new User($client, TRUE))->waits_for_sign_ups(), 'And nobody can sign in to that account');
$res = bk_submit($type->get('bty_slug'), $day . ' 11:00:00', array('invitee_email' => (string)make_user('BkClosedMember')->get('usr_email')));
check(!$res->redirect && strpos(implode(' ', bk_errors($res)), 'sign in') !== false, 'A member is still asked to sign in', implode(' ', bk_errors($res)));

harness_finish();
