<?php
/** @joinery-test
 * name: long_email_address
 * tier: db
 * env: dev-only
 * needs: [db]
 */
/**
 * An address longer than an account can hold is refused in plain words
 * wherever one is changed, before a confirmation code is made or a link is
 * mailed: the link could only fail. The width is the column's
 * (User::email_too_long()), and an address is never cut to fit.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_users_edit_logic.php'));
require_once(PathHelper::getIncludePath('logic/account_edit_logic.php'));

/** A harness address of exactly $length characters. */
function lea_address(string $label, int $length): string {
	$address = strtolower(harness_fixture_email($label));
	return str_repeat('a', $length - strlen($address)) . $address;
}
/** The email change codes made for this account. */
function lea_codes(User $user): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT count(*) FROM act_activation_codes WHERE act_usr_user_id = ? AND act_purpose = ?');
	$q->execute(array((int)$user->key, Activation::EMAIL_CHANGE));
	return (int)$q->fetchColumn();
}

$sent = array();
EmailSender::$capture = function ($template, $to) use (&$sent) {
	$sent[] = $template . ' ' . strtolower((string)$to);
	return true;
};
$session = SessionControl::get_instance();
$_SERVER['REQUEST_METHOD'] = 'POST';

section('The rule');
$long = lea_address('lea_long', 65);
$fits = lea_address('lea_fits', 64);
check(User::email_too_long($fits) === null && User::email_too_long('') === null && User::email_too_long(null) === null, '64 characters, or none, are not too many');
check(strpos((string)User::email_too_long($long), 'is too long: use one of 64 characters or fewer.') !== false, '65 are, said in plain words', (string)User::email_too_long($long));

section('A staff edit');
$super = make_user('lea_super', 10);
$user = make_user('lea_user');
$was = (string)$user->get('usr_email');
$session->set_api_user($super->key, null, 10);
$sent = array();
$res = admin_users_edit_logic(array('edit_primary_key_value' => $user->key, 'usr_email_new' => $long, 'usr_first_name' => 'Changed'));
$after = new User($user->key, TRUE);
check(strpos((string)$res->error, 'too long') !== false && strpos((string)$res->error, 'Nothing was saved') !== false, 'a too long address is refused', (string)$res->error);
check($after->get('usr_email') === $was && $after->get('usr_first_name') !== 'Changed' && $sent === array(), 'nothing is saved and nobody is mailed', json_encode($sent));
$res = admin_users_edit_logic(array('edit_primary_key_value' => $user->key, 'usr_email_new' => $fits));
$after = new User($user->key, TRUE);
check(!$res->error && $after->get('usr_email') === $fits, 'one of 64 characters is saved whole', (string)$res->error);

section('The member\'s own edit');
$edit = array('usr_first_name' => 'Lea', 'usr_last_name' => 'Long', 'usr_timezone' => 'America/New_York');
$session->set_api_user($user->key, null, 0);
$sent = array();
$words = function () use ($session) {
	$out = '';
	foreach ($session->get_messages('/profile/account_edit') as $m) { $out .= $m->message . "\n"; }
	$session->clear_clearable_messages();
	return $out;
};
$words();
$marked = 'x<b>' . $long;
account_edit_logic($edit + array('usr_email_new' => $marked));
$said = $words();
check(strpos($said, 'too long') !== false && strpos($said, 'click the link') === false, 'a too long address is refused, with no word of a link', $said);
check(strpos($said, '<b>') === false, 'and is shown as text', $said);
check(lea_codes($user) === 0 && $sent === array(), 'no code is made and nothing is mailed', json_encode($sent));
$next = lea_address('lea_next', 64);
account_edit_logic($edit + array('usr_email_new' => $next));
$said = $words();
check(strpos($said, 'click the link') !== false && lea_codes($user) === 1 && $sent === array('email_change_content ' . $next), 'one of 64 characters gets its link', $said . json_encode($sent));

section('Five changes asked for in an hour');
// Asked before the look-up, so a sixth address is not even said to be taken.
$_SERVER['REMOTE_ADDR'] = '2001:db8:' . dechex(random_int(0x1000, 0xffff)) . ':1::1';
$forget_asked = function () use ($user) {
	DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'email_change_send' AND rql_usr_user_id = ?")->execute(array((int)$user->key));
};
$forget_asked();
harness_defer($forget_asked);
// The page's newest message.
$said_last = function () use ($words): string {
	$lines = explode("\n", trim($words()));
	return (string)end($lines);
};
$taken = (string)$super->get('usr_email');
$sent = array();
$answers = array();
for ($i = 0; $i < 7; $i++) {
	account_edit_logic($edit + array('usr_email_new' => $i % 2 ? $taken : lea_address('lea_again' . $i, 50)));
	$answers[] = $said_last();
}
$mailed = count($sent);
check(strpos($answers[1], 'already been registered') !== false && strpos($answers[4], 'click the link') !== false, 'the first are answered', json_encode($answers));
check(strpos($answers[5], 'wait an hour') !== false && $answers[5] === $answers[6], 'after five, a taken address and a free one are answered alike', json_encode(array($answers[5], $answers[6])));
check($mailed <= 3, 'and no more mail goes out', json_encode($sent));
$_SERVER['REMOTE_ADDR'] = '2001:db8:' . dechex(random_int(0x1000, 0xffff)) . ':2::1';
account_edit_logic($edit + array('usr_email_new' => $taken));
check(strpos($said_last(), 'wait an hour') !== false, 'another network does not start the count again');

section('A save that leaves the address alone');
$user = new User($user->key, TRUE);
$user->set('usr_nickname', 'Lea');
$user->prepare();
$user->save();
check((new User($user->key, TRUE))->get('usr_nickname') === 'Lea', 'goes through');

$session->clear_api_user();
unset($_SERVER['REQUEST_METHOD']);
EmailSender::$capture = null;
harness_finish();
