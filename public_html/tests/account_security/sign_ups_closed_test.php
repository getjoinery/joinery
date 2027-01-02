<?php
/** @joinery-test
 * name: sign_ups_closed
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/users_class.php, public_html/includes/SessionControl.php, public_html/includes/Activation.php, public_html/logic/password_reset_2_logic.php, public_html/logic/verify_email_logic.php, public_html/logic/register_logic.php, public_html/adm/admin_user.php, public_html/adm/logic/admin_user_logic.php, public_html/adm/logic/admin_user_add_logic.php, public_html/adm/logic/admin_user_login_as_logic.php]
 */
/**
 * A site that takes no sign-ups (register_active) still makes accounts in
 * passing: a booking, a waiting list, a newsletter, an order. Nobody signs in
 * to one of those while it is closed, and choosing a first password is signing
 * up (User::waits_for_sign_ups()).
 *
 *  - The account shows by itself that nobody signed up with it: no password,
 *    no passkey ever, no authenticator app, no level. Nothing is marked, so
 *    opening sign-ups lets all of them choose a password, with nothing to do
 *    for any one.
 *  - While closed: no website session opens on it, by any way; Forgot password
 *    mails its owner that sign-ups are closed; the button in a signup email
 *    confirms the address and no more.
 *  - An admin's Log in as user enters it, an admin's button lets its person
 *    in, and a person an admin adds is let in from the start.
 *  - Sign up with such an address, on an open site, offers the mailed link.
 *
 * The makers have their own: checkout_account_mail, event_waiting_list_guest,
 * booking_flow, double_opt_in, joinery_sso, api_crud_authorization.
 *
 * Mail is kept here; nothing is sent.
 *
 * Run: php tests/run.php db --filter=sign_ups_closed
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
if (session_id() === '') { @session_start(); }
harness_set_setting_mem('email_dry_run', '0');
harness_set_setting_mem('activation_required_login', '0');
$closed = function (bool $closed = true): void { harness_set_setting_mem('register_active', $closed ? '0' : '1'); };

/** Every mail kept: [template or '', address, its values, the message]. */
$mails = array();
EmailSender::$capture = function ($template, $to, $vars, $message = null) use (&$mails) {
	$mails[] = array((string)$template, (string)$to, (array)$vars, $message);
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });
$run = bin2hex(random_bytes(3));

/** An account as a newsletter or a waiting list makes one. */
$passing = function (string $label, bool $mail = false) use ($run): User {
	$user = User::CreateNew(array('usr_first_name' => 'In', 'usr_last_name' => 'Passing', 'usr_email' => harness_fixture_email($label . $run),
		'password' => NULL, 'send_emails' => $mail));
	harness_register_user($user);
	return new User($user->key, TRUE);
};
$fresh = function (User $user): User { return new User($user->key, TRUE); };
$signed_in_as = function (): int { return empty($_SESSION['loggedin']) ? 0 : (int)($_SESSION['usr_user_id'] ?? 0); };
$opens = function (User $user, bool $by_admin = false) use ($signed_in_as): array {
	$_SESSION = array();
	$said = '';
	try { SessionControl::get_instance()->store_session_variables($user, $by_admin); } catch (SystemDisplayablePermanentError $e) { $said = $e->getMessage(); }
	$in = $signed_in_as() === (int)$user->key;
	$_SESSION = array();
	return array($in, $said);
};
$code_for = function (User $user, string $purpose, string $life = '24 hours'): string {
	return Activation::getTempCode($user->key, $life, $purpose, NULL, $user->get('usr_email'));
};
$network = 0;
$choose = function (string $code, string $password) use (&$network): LogicResult {
	$_SERVER['REMOTE_ADDR'] = '2001:db8:51::' . dechex(++$network);   // the form takes five tries from one address
	return harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic',
		array('act_code' => $code, 'usr_password' => $password, 'usr_password_again' => $password, 'accept_terms' => '1'));
};
$previous_address = $_SERVER['REMOTE_ADDR'] ?? null;
harness_defer(function () use ($previous_address) {
	if ($previous_address === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $previous_address; }
	DbConnector::get_instance()->get_db_link()->exec("DELETE FROM rql_request_logs WHERE rql_ip_address LIKE '2001:db8:51:%'");
});

section('What says that nobody signed up');
$closed();
$u = $passing('Rule');
check($u->get('usr_password') === NULL && $u->never_signed_up() && $u->waits_for_sign_ups(), 'an account made in passing holds no password, and waits');
check(!make_user('RuleMember' . $run)->never_signed_up(), 'one with a password does not');
$held = make_user('RuleBare' . $run);
$as = function (array $columns) use ($held): bool {
	$user = new User($held->key, TRUE);
	foreach ($columns as $column => $value) { $user->set($column, $value); }
	return $user->never_signed_up();
};
check($as(array('usr_password' => NULL)) && $as(array('usr_password' => '')), 'an empty one is none');
check(!$as(array('usr_password' => '!')), 'the first admin of a new site has one that opens nothing, and is no such account');
check(!$as(array('usr_password' => NULL, 'usr_permission' => Access::staffLevel())), 'nor is somebody given a level');
check(!$as(array('usr_password' => NULL, 'usr_totp_enabled_time' => gmdate('Y-m-d H:i:s'))), 'nor somebody with an authenticator app');
foreach (array('a passkey' => array(), 'one made for another address of the site' => array('pkc_rp_id' => 'elsewhere.example'), 'one since taken away' => array('pkc_delete_time' => gmdate('Y-m-d H:i:s'))) as $which => $columns) {
	$holder = $passing('Key' . substr(md5($which), 0, 6));
	$passkey = new Passkey(NULL);
	foreach ($columns + array('pkc_usr_user_id' => $holder->key, 'pkc_credential_id' => bin2hex(random_bytes(16)), 'pkc_source_json' => '{}', 'pkc_rp_id' => Passkey::current_rp_id(), 'pkc_label' => 'Key') as $column => $value) { $passkey->set($column, $value); }
	$passkey->save();
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', $passkey->key);
	check(!$holder->never_signed_up() && $opens($holder)[0], 'nor somebody with ' . $which . ': they still sign in');
}

section('While sign-ups are closed');
$u = $passing('Closed', true);
check($mails === array(), 'the account is made without a welcome or a link to confirm it', json_encode(array_column($mails, 0)));
check($opens($u) === array(false, User::SIGN_UPS_CLOSED), 'no session opens on it');
check($opens($u, true)[0], 'but an administrator\'s');
check($u->check_password('') === false && $u->check_password('anything') === false, 'no password matches it');

$_SESSION = array('usr_user_id' => (int)$u->key);
$tt = bin2hex(random_bytes(32));
$u->set('usr_remember_tokens', array(array('hash' => hash('sha256', $tt), 'expires' => time() + 86400, 'issued' => time())));
$u->save();
$remembered = function () use ($tt, $u, $signed_in_as): int {
	$_SESSION = array();
	$_COOKIE['tt'] = $tt;
	SessionControl::forget_user((int)$u->key);
	@SessionControl::get_instance()->get_user_from_cookie();
	$in = $signed_in_as();
	unset($_COOKIE['tt']);
	$_SESSION = array();
	return $in;
};
check($remembered() === 0, 'nor does a remembered browser come back to it');

$mails = array();
Activation::email_forgotpw_send($u);
$message = $mails[0][3] ?? null;
$words = $message ? (string)$message->getTextBody() : '';
check(count($mails) === 1 && $mails[0][0] === '' && $mails[0][1] === $u->get('usr_email') && strpos($words, 'not taking sign-ups') !== false && strpos($words, 'act_code') === false,
	'Forgot password mails its owner that sign-ups are closed, and no link', $words);
$code = $code_for($u, Activation::PASSWORD_RESET);
$res = $choose($code, 'First_Passw0rd');
check($res->error === User::SIGN_UPS_CLOSED && $fresh($u)->get('usr_password') === NULL && Activation::checkTempCode($code, Activation::PASSWORD_RESET),
	'a link from before sets no password, and is not used up', var_export($res->error, true));
$member = make_user('ClosedMember' . $run);
$res = $choose($code_for($member, Activation::PASSWORD_RESET), 'Second_Passw0rd');
check($res->error === null && $fresh($member)->check_password('Second_Passw0rd'), 'a member\'s own does', var_export($res->error, true));
$mails = array();
Activation::email_forgotpw_send($member);
check(count($mails) === 1 && !empty($mails[0][2]['act_code']), 'and a member is mailed a link as ever', json_encode(array_column($mails, 0)));

$press = function (string $code): LogicResult {
	$_SESSION = array();
	new FormWriterV2HTML5('form1');
	return harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic',
		array('act_code' => $code, '_csrf_token' => $_SESSION['csrf_tokens']['form1']['token'] ?? ''), 'POST');
};
$signup = $code_for($u, Activation::EMAIL_VERIFY, '30 days');
$res = $press($signup);
check(!$res->redirect && ($res->data['state'] ?? '') === 'verified' && strpos((string)($res->data['message'] ?? ''), 'is confirmed') !== false
	&& strpos((string)$res->data['message'], 'not taking sign-ups') !== false && $signed_in_as() === 0 && $fresh($u)->get('usr_email_is_verified'),
	'the button in a signup email confirms the address, says so, and signs nobody in', json_encode(array($res->redirect, $res->data['message'] ?? null)));
check(Activation::checkTempCode($signup, Activation::EMAIL_VERIFY), 'and is good for the day they open');

section('The day sign-ups open');
$closed(false);
check(!$fresh($u)->waits_for_sign_ups() && $fresh($u)->never_signed_up(), 'nothing on the account changed, and it waits no more');
$res = $choose($code, 'First_Passw0rd');
check($res->error === null && $fresh($u)->check_password('First_Passw0rd'), 'the same link sets the password now', var_export($res->error, true));
$other = $passing('Opened', true);
check(in_array('activation_content', array_column($mails, 0), true), 'an account made in passing is mailed its link', json_encode(array_column($mails, 0)));
$res = $press($code_for($other, Activation::EMAIL_VERIFY, '30 days'));
check($res->redirect === '/password-set' && $signed_in_as() === (int)$other->key, 'whose button signs its owner in to choose a password', var_export($res->redirect, true));
check($fresh($u)->get('usr_remember_tokens') !== null && $remembered() === (int)$u->key, 'a remembered browser of a member is');
$closed();
check(!$fresh($u)->waits_for_sign_ups() && $opens($fresh($u))[0], 'and once they have signed up, closing again keeps nobody out');

section('Signing up with such an address');
$closed(false);
$known = $passing('Known');
harness_set_setting_mem('use_captcha', '0');
$_SERVER['REMOTE_ADDR'] = '2001:db8:51:1::1';
$_SESSION = array();
$register = function (string $email): LogicResult {
	new FormWriterV2HTML5('form1');
	return harness_call_logic('logic/register_logic.php', 'register_logic', array('_csrf_token' => $_SESSION['csrf_tokens']['form1']['token'] ?? '', 'usr_first_name' => 'In', 'usr_last_name' => 'Passing',
		'usr_email' => $email, 'password' => 'Third_Passw0rd', 'usr_password' => 'Third_Passw0rd', 'usr_password_again' => 'Third_Passw0rd', 'usr_timezone' => 'UTC',
		'usr_nickname' => '', 'privacy' => 'yes', 'accept_terms' => '1', 'antispam_question' => (string)Globalvars::get_instance()->get_setting('anti_spam_answer')));
};
$res = $register((string)$known->get('usr_email'));
check(strpos((string)$res->error, '/password-reset-1?e=' . rawurlencode((string)$known->get('usr_email'))) !== false && $fresh($known)->never_signed_up() && $signed_in_as() === 0,
	'says the address is known, and that a mailed link lets them choose a password', (string)$res->error);
$res = $register((string)$member->get('usr_email'));
check((string)$res->error !== '' && strpos((string)$res->error, 'nobody has signed up') === false, 'a member\'s address is answered as ever', (string)$res->error);

section('Letting one person in');
$closed();
$staff = make_user('ClosedAdmin' . $run, 10);
$be = function (?User $user): void {
	$_SESSION = $user ? array('usr_user_id' => (int)$user->key, 'loggedin' => true, 'permission' => (int)$user->get('usr_permission')) : array();
};
$page = function (User $target): LogicResult {
	return harness_call_logic('adm/logic/admin_user_logic.php', 'admin_user_logic', array('usr_user_id' => $target->key), 'GET');
};
$button = function (User $target, string $method = 'POST'): LogicResult {
	return harness_call_logic('adm/logic/admin_user_logic.php', 'admin_user_logic', array('usr_user_id' => $target->key, 'action' => 'let_in'), $method);
};
$waiting = $passing('LetIn');
$be($staff);
$vars = $page($waiting)->data;
check($vars['never_signed_up'] === true && $vars['may_let_in'] === true, 'the user page says nobody has signed up, and offers the button');
$vars = $page($member)->data;
check($vars['never_signed_up'] === false && $vars['may_let_in'] === false, 'not for a member');
$button($waiting, 'GET');
check($fresh($waiting)->never_signed_up(), 'opening its address lets nobody in');
$be(make_user('ClosedHelper' . $run, Access::staffLevel()));
$refused = false;
try { $refused = (string)$button($waiting)->error !== ''; } catch (Throwable $e) { $refused = true; }
check($refused && $fresh($waiting)->never_signed_up(), 'nor does somebody who may not change members');
$be($staff);
$mails = array();
$button($waiting);
check(!$fresh($waiting)->waits_for_sign_ups() && $fresh($waiting)->never_signed_up() === false, 'pressed, the person is let in');
$link = (string)($mails[0][2]['act_code'] ?? '');
check(count($mails) === 1 && $mails[0][1] === $waiting->get('usr_email') && $link !== '', 'and mailed a link to choose a password', json_encode(array_column($mails, 0)));
$res = $choose($link, 'Fourth_Passw0rd');
check($res->error === null && $fresh($waiting)->check_password('Fourth_Passw0rd'), 'which works while sign-ups stay closed', var_export($res->error, true));
$mails = array();
$be($staff);
$button($waiting);
check($mails === array() && $fresh($waiting)->check_password('Fourth_Passw0rd'), 'pressed again, it changes nothing and mails nobody');

$stale = $passing('Stale');
$chosen = $fresh($stale);
$chosen->set('usr_password', User::GeneratePassword('Fifth_Passw0rd'));
$chosen->save();
check($stale->let_in() === false && $fresh($stale)->check_password('Fifth_Passw0rd'), 'a password chosen since this copy was read stays');
$late = $passing('Late');
$kept = $code_for($late, Activation::PASSWORD_RESET);
check($late->let_in() && Activation::checkTempCode($kept, Activation::PASSWORD_RESET) && (string)$late->get('usr_password') !== '', 'letting in ends no link already mailed, and this copy knows');
$late->set('usr_first_name', 'Later');
$late->save();
check((string)$fresh($late)->get('usr_password') === (string)$late->get('usr_password') && Activation::checkTempCode($kept, Activation::PASSWORD_RESET), 'nor does this copy\'s next save');

$late = $passing('Later');
(new User($late->key, TRUE))->let_in();
$late->set('usr_first_name', 'Older');
$late->save();
check(!$fresh($late)->never_signed_up() && $fresh($late)->get('usr_first_name') === 'Older', 'a copy read before keeps the person in when it is saved');

$be($staff);
$email = harness_fixture_email('ClosedAdded' . $run);
$mails = array();
$res = harness_call_logic('adm/logic/admin_user_add_logic.php', 'admin_user_add_logic',
	array('usr_first_name' => 'Ad', 'usr_last_name' => 'Ded', 'usr_email' => $email, 'send_activation_email' => '1'));
$added = User::GetByEmail($email);
if ($added) { harness_register_user($added); }
check($added && !$added->waits_for_sign_ups() && in_array('activation_content', array_column($mails, 0), true), 'a person an admin adds is let in, and mailed', json_encode(array((string)$res->error, array_column($mails, 0))));
$email = harness_fixture_email('ClosedAddedAgain' . $run);
$known = $passing('ClosedAddedAgain');
$be($staff);
harness_call_logic('adm/logic/admin_user_add_logic.php', 'admin_user_add_logic', array('usr_first_name' => 'Ad', 'usr_last_name' => 'Ded', 'usr_email' => $email));
check(!$fresh($known)->waits_for_sign_ups(), 'also when the address is known already');
$waiting = $passing('Enter');
$be($staff);
$res = harness_call_logic('adm/logic/admin_user_login_as_logic.php', 'admin_user_login_as_logic', array('usr_user_id' => $waiting->key));
check($res->redirect === '/' && $signed_in_as() === (int)$waiting->key && $fresh($waiting)->never_signed_up(), 'Log in as user enters one that waits, and lets nobody else in',
	json_encode(array($res->redirect, $res->error)));
$typed = array('usr_password' => 'Sixth_Passw0rd', 'usr_password_again' => 'Sixth_Passw0rd', 'accept_terms' => '1');
foreach (array('password_set', 'password_edit') as $form) {
	$res = harness_call_logic('logic/' . $form . '_logic.php', $form . '_logic', $typed);
	check(strpos((string)$res->error, 'Log in as user') !== false && $fresh($waiting)->never_signed_up() && !$fresh($waiting)->get('usr_terms_accepted_time'),
		'nor does the administrator choose its first password there (' . $form . ')', var_export($res->error, true));
}
$closed(false);
$_SESSION = array();
$press($code_for($waiting, Activation::EMAIL_VERIFY, '30 days'));
$res = harness_call_logic('logic/password_set_logic.php', 'password_set_logic', $typed);
check($res->error === null && $fresh($waiting)->check_password('Sixth_Passw0rd'), 'the person does, once they may', var_export($res->error, true));
$_SESSION = array();

harness_finish();
