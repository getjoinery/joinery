<?php
/** @joinery-test
 * name: event_waiting_list_guest
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A visitor who is not signed in joins a full event's waiting list
 * (event_waiting_list_logic) as a web POST under the model write-path check
 * (spec declared_permissions 3.2):
 *
 *   - a new address makes the guest's account and waiting-list row, which no
 *     one is signed in to own, so the logic writes them under its own rule
 *     (the honeypot, anti-spam question and CAPTCHA admitted the request);
 *   - an address an account already uses is refused with a sign-in message,
 *     and that account is not changed: typing an address proves nothing;
 *   - where the site takes no sign-ups, the guest's account waits
 *     (User::waits_for_sign_ups()): nobody can sign in to it, so its address
 *     joins again as a guest, and the account stays as it was.
 *
 * Run: php tests/run.php --filter=event_waiting_list_guest
 *
 * @version 1.3 - a guest on a site that takes no sign-ups joins again
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - the page's address is /events/waiting_list
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$settings = Globalvars::get_instance();
if (!$settings->get_setting('events_active') || $settings->get_setting('use_captcha')) {
	harness_skip('the guest waiting list', 'events are off or a CAPTCHA is required on this database');
	harness_finish();
}

$full = array();
for ($i = 0; $i < 2; $i++) {
	$event = new Event(NULL);
	$event->set('evt_name', harness_fixture_name('waitlist ' . bin2hex(random_bytes(3))));
	$event->set('evt_start_time', gmdate('Y-m-d H:i:s', time() + 86400));
	$event->set('evt_end_time', gmdate('Y-m-d H:i:s', time() + 90000));
	$event->set('evt_status', Event::STATUS_ACTIVE);
	$event->set('evt_visibility', Event::VISIBILITY_PUBLIC);
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	$full[] = $event;
}
list($event, $second) = $full;
$member = make_user('WlMember' . bin2hex(random_bytes(3)), 0);

$previous_method = $_SERVER['REQUEST_METHOD'] ?? null;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/events/waiting_list';
// An address of its own: the page allows one address few sign-ups, whoever else ran this suite just before.
$previous_address = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::1';
Access::$sapi = 'fpm-fcgi';
$session = SessionControl::get_instance();
$session->set_api_user(0, null, 0);
harness_defer(function () use ($previous_method, $previous_address, $session) {
	Access::$sapi = PHP_SAPI;
	if ($previous_method === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $previous_method;
	if ($previous_address === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $previous_address;
	$session->clear_api_user();
	$_POST = array();
});
require_once(PathHelper::getIncludePath('plugins/event_manager/logic/event_waiting_list_logic.php'));

function wl_post(array $post) {
	$_POST = $post + array('antispam_question' => (string)Globalvars::get_instance()->get_setting('anti_spam_answer'),
		'usr_timezone' => 'America/New_York', 'usr_nickname' => '', 'newsletter' => '');
	try {
		return array(event_waiting_list_logic($_POST), null);
	} catch (Throwable $e) {
		return array(null, get_class($e) . ': ' . $e->getMessage());
	}
}

section('a guest with a new address joins');
$email = 'wl-guest-' . bin2hex(random_bytes(4)) . '@example.com';
list($result, $error) = wl_post(array('event_id' => $event->key, 'usr_first_name' => 'Wait', 'usr_last_name' => 'Lister', 'usr_email' => $email));
check($error === null, 'not refused', (string)$error);
$guest = User::GetByEmail($email);
if ($guest) harness_register_model('User', $guest->key);
check($guest && $guest->key, 'the guest\'s account is made');
$row = $guest ? $db->prepare('SELECT ewl_waiting_list_id FROM ewl_waiting_lists WHERE ewl_usr_user_id = ? AND ewl_evt_event_id = ?') : null;
if ($row) $row->execute(array($guest->key, $event->key));
$wl_id = $row ? $row->fetchColumn() : false;
if ($wl_id) harness_register_row('ewl_waiting_lists', 'ewl_waiting_list_id', $wl_id);
check((bool)$wl_id, 'and its waiting-list row');

section('an address an account already uses is refused, the account unchanged');
$before = $db->prepare('SELECT usr_nickname, usr_timezone FROM usr_users WHERE usr_user_id = ?');
$before->execute(array($member->key));
$before = $before->fetch(PDO::FETCH_ASSOC);
list($result, $error) = wl_post(array('event_id' => $event->key, 'usr_first_name' => 'X', 'usr_last_name' => 'Y',
	'usr_email' => $member->get('usr_email'), 'usr_nickname' => 'hijacked', 'usr_timezone' => 'Asia/Tokyo'));
check($error === null && $result && $result->error && stripos((string)$result->error, 'sign in') !== false,
	'the visitor is told to sign in', (string)($error ?? ($result->error ?? '')));
$after = $db->prepare('SELECT usr_nickname, usr_timezone FROM usr_users WHERE usr_user_id = ?');
$after->execute(array($member->key));
check($after->fetch(PDO::FETCH_ASSOC) == $before, 'the account is not changed');
$on = $db->prepare('SELECT COUNT(*) FROM ewl_waiting_lists WHERE ewl_usr_user_id = ?');
$on->execute(array($member->key));
check((int)$on->fetchColumn() === 0, 'and is not put on the list');

section('where the site takes no sign-ups');
harness_set_setting_mem('register_active', '0');
harness_set_setting_mem('email_dry_run', '0');
$sent = array();
EmailSender::$capture = function ($template, $to) use (&$sent) { $sent[] = $template . ' ' . $to; return true; };
harness_defer(function () { EmailSender::$capture = null; });
$email = 'wl-closed-' . bin2hex(random_bytes(4)) . '@example.com';
list($result, $error) = wl_post(array('event_id' => $event->key, 'usr_first_name' => 'Wait', 'usr_last_name' => 'Closed', 'usr_email' => $email));
$guest = User::GetByEmail($email);
if ($guest) harness_register_model('User', $guest->key);
check($error === null && $guest && $guest->waits_for_sign_ups(), 'the guest joins, and the account waits', (string)$error);
check($sent === array(), 'no welcome, and no link to an account nobody can sign in to', implode(', ', $sent));
list($result, $error) = wl_post(array('event_id' => $second->key, 'usr_first_name' => 'X', 'usr_last_name' => 'Y', 'usr_email' => $email, 'usr_nickname' => 'hijacked'));
check($error === null && $result && !$result->error, 'the same address joins another event\'s list as a guest', (string)($error ?? $result->error));
$q = $db->prepare('SELECT ewl_waiting_list_id FROM ewl_waiting_lists WHERE ewl_usr_user_id = ?');
$q->execute(array($guest->key));
$rows = $q->fetchAll(PDO::FETCH_COLUMN);
foreach ($rows as $id) harness_register_row('ewl_waiting_lists', 'ewl_waiting_list_id', $id);
$now = new User($guest->key, TRUE);
check(count($rows) === 2 && $now->get('usr_first_name') === 'Wait' && (string)$now->get('usr_nickname') === '', 'on the one account, which keeps the names it had', count($rows) . ' rows');
list($result, $error) = wl_post(array('event_id' => $second->key, 'usr_first_name' => 'X', 'usr_last_name' => 'Y', 'usr_email' => $member->get('usr_email')));
check($result && stripos((string)$result->error, 'sign in') !== false, 'a member is still asked to sign in', (string)($error ?? $result->error));

harness_finish();
