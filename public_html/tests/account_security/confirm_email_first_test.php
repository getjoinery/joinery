<?php
/** @joinery-test
 * name: confirm_email_first
 * tier: db
 * env: dev-only
 * needs: [db]
 */
/**
 * A passkey, an authenticator app and a recovery address outlive a password
 * reset, so an account adds one only once its own email address is confirmed
 * (User::confirm_email_first()). Otherwise whoever registers with somebody
 * else's address keeps a way in after that person takes the account over.
 *
 * What is pinned:
 *  - who is asked: an account with an address nobody proved, on a site that
 *    can send mail, and nobody else;
 *  - every door that adds one refuses, and stores nothing;
 *  - a password reset ends the link of a recovery address asked for before it;
 *  - the page says so in place of the controls, and sends the link again;
 *  - an account proved long ago but never activated is activated by the link.
 *
 * Run: php tests/run.php db --only=tests/account_security/confirm_email_first_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(PathHelper::getIncludePath('logic/security_logic.php'));
require_once(__DIR__ . '/../lib/soft_authenticator.php');
require_once(__DIR__ . '/../lib/mail_capture.php');

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('confirm the address first', 'no session could be started on the CLI');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$sender = 'site@' . bin2hex(random_bytes(4)) . '.example.com';
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('defaultemail', $sender);
harness_set_setting_mem('email_service', 'resend');
harness_set_setting_mem('resend_api_key', 're_TESTKEY_abcdefghijklmnop');

// An address of this run's own, so nobody else's requests count against its limits.
$ip = '198.18.' . random_int(0, 255) . '.' . random_int(1, 254);
$_SERVER['REMOTE_ADDR'] = $ip;

$session_ids = array(session_id());
harness_defer(function () use (&$session_ids, $db, $ip) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($ip));
	foreach (array_unique($session_ids) as $sid) {
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array($sid));
	}
});

/** An account whose address nobody has proved. */
$unconfirmed = function (string $label): User {
	$user = make_user($label);
	$user->set('usr_is_activated', false);
	$user->set('usr_email_is_verified', false);
	$user->save();
	return new User($user->key, TRUE);
};
$sign_in_as = function (User $u) use ($session, &$session_ids) {
	if (session_id() === '') @session_start();
	$session->store_session_variables($u);
	$session_ids[] = session_id();
};
/** Press a button of the security page as $u. */
$press = function (User $u, string $action, array $input = array()) use ($sign_in_as) {
	$sign_in_as($u);
	return harness_call_logic('logic/security_logic.php', 'security_logic', array('action' => $action) + $input, 'POST');
};
$refusal = function (callable $fn): string {
	try {
		$fn();
		return '';
	} catch (\Throwable $e) {
		return $e->getMessage();
	}
};
$passkeys_of = function (User $u): int { return (new MultiPasskey(array('user_id' => (int)$u->key, 'any_domain' => 1)))->count_all(); };

// ---------------------------------------------------------------------------
section('Who is asked');
check(EmailSender::canSendMail(), 'the site in this test can send mail');
$new = $unconfirmed('CefNew');
$said = (string)$new->confirm_email_first();
check(strpos($said, 'Confirm your email address first') === 0 && strpos($said, (string)$new->get('usr_email')) !== false,
	'an account whose address nobody proved is asked, and told which address', $said);
foreach (array('usr_is_activated', 'usr_email_is_verified') as $flag) {
	$u = $unconfirmed('CefFlag');
	$u->set($flag, true);
	check($u->confirm_email_first() === null, $flag . ' alone says the address was proved');
}
$u = $unconfirmed('CefNoEmail');
$u->set('usr_email', NULL);
check($u->confirm_email_first() === null, 'an account with no email has nothing to prove');
harness_set_setting_mem('defaultemail', 'no address');
check($new->confirm_email_first() === null, 'a site that cannot send mail asks nobody');
harness_set_setting_mem('defaultemail', $sender);

// ---------------------------------------------------------------------------
section('A passkey');
$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$rp_id = (string)parse_url($origin, PHP_URL_HOST);
$sign_in_as($new);
$_SERVER['REQUEST_METHOD'] = 'POST';
$res = harness_call_logic('logic/passkey_register_options_logic.php', 'passkey_register_options_logic',
	array('current_password' => 'TestPassword_CefNew'), 'POST');
check($res->error === $said && empty($res->data['options']), 'adding one is refused before the key is asked for', (string)$res->error);

// Its answer is refused too: a set-up begun while the address was a confirmed one.
$k = new SoftKey(-7);
$db->prepare('UPDATE usr_users SET usr_is_activated = true WHERE usr_user_id = ?')->execute(array($new->key));
$options = (new PasskeyService())->getRegistrationOptions(new User($new->key, TRUE));
$answer = pkt_register_response($k, $options, $origin, $rp_id);
$db->prepare('UPDATE usr_users SET usr_is_activated = false WHERE usr_user_id = ?')->execute(array($new->key));
SessionControl::forget_user((int)$new->key);
$got = $refusal(function () use ($answer) { (new PasskeyService())->verifyRegistration($answer, 'x'); });
check($got === $said && $passkeys_of($new) === 0, 'and so is the key\'s answer: no passkey is kept', $got);

// ---------------------------------------------------------------------------
section('An authenticator app');
unset($_SESSION['totp_setup_secret']);
$res = $press($new, 'start_enable');
check($res->redirect === '/profile/security' && empty($_SESSION['totp_setup_secret']), 'set-up does not start', var_export($res->redirect, true));
$sign_in_as($new);
$_SESSION['totp_setup_secret'] = 'JBSWY3DPEHPK3PXP';
$res = harness_call_logic('logic/security_logic.php', 'security_logic', array('action' => 'confirm_enable',
	'totp_code' => \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP')->now()), 'POST');
$fresh = new User($new->key, TRUE);
check($res->redirect === '/profile/security' && !$fresh->has_totp_enabled() && empty($_SESSION['totp_setup_secret']),
	'nor does one begun earlier finish, with the right code', var_export($res->redirect, true));

$session->set_api_user($new->key, null, 0);
$res = harness_call_logic('logic/security_logic.php', 'security_logic', array('action' => 'start_enable'), 'POST');
$session->clear_api_user();
check($res->error === $said, 'a phone app is given the reason, not a redirect', var_export($res->error, true));

// ---------------------------------------------------------------------------
section('A recovery address');
$inbox = harness_fixture_email('CefInbox');
$mails = harness_captured_mail(function () use ($press, $new, $inbox, &$res) { $res = $press($new, 'set_recovery_email', array('recovery_email' => $inbox)); });
$fresh = new User($new->key, TRUE);
check($res->redirect === '/profile/security' && (string)$fresh->get('usr_recovery_email') === '' && !$mails,
	'none is kept and nothing is mailed', (string)$fresh->get('usr_recovery_email') . ' / ' . count($mails) . ' mails');

// One asked for earlier: its link confirms nothing yet, and does not name the account's address.
$fresh->set('usr_recovery_email', $inbox);
$fresh->save();
$code = Activation::getTempCode($new->key, '2 days', Activation::RECOVERY_VERIFY, NULL, strtolower($inbox));
harness_defer(function () use ($code, $db) {
	$db->prepare('DELETE FROM act_activation_codes WHERE act_code = ?')->execute(array(hash('sha256', $code)));
});
$confirm = function (string $method) use ($code) {
	return harness_call_logic('logic/recovery_verify_logic.php', 'recovery_verify_logic', array('act_code' => $code), $method)->data;
};
$get = $confirm('GET');
$post = $confirm('POST');
check($get['state'] === 'invalid' && $post['state'] === 'invalid' && !(new User($new->key, TRUE))->has_verified_recovery_email(),
	'the link mailed to one asked for earlier confirms nothing', $get['state'] . ' / ' . $post['state']);
check(stripos($post['message'], (string)$new->get('usr_email')) === false, 'and does not name the account\'s own address there', $post['message']);

// ---------------------------------------------------------------------------
section('A recovery address asked for before a password reset');
// By whoever registered with the address, and by a stolen session of a confirmed account.
foreach (array('an unconfirmed account' => false, 'a confirmed one' => true) as $which => $confirmed) {
	$u = $unconfirmed('CefTakeover');
	$u->set('usr_is_activated', $confirmed);
	$u->set('usr_recovery_email', harness_fixture_email('CefThief' . (int)$confirmed));
	$u->save();
	$asked = Activation::getTempCode($u->key, '2 days', Activation::RECOVERY_VERIFY, NULL, strtolower((string)$u->get('usr_recovery_email')));
	$reset = Activation::getTempCode($u->key, '1 day', Activation::PASSWORD_RESET, NULL, strtolower((string)$u->get('usr_email')));
	harness_defer(function () use ($u, $db) {
		$db->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array($u->key));
	});
	$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array('act_code' => $reset,
		'usr_password' => 'NewOwner_Pass_99', 'usr_password_again' => 'NewOwner_Pass_99', 'accept_terms' => '1'), 'POST');
	$state = harness_call_logic('logic/recovery_verify_logic.php', 'recovery_verify_logic', array('act_code' => $asked), 'POST')->data['state'] ?? '';
	$u = new User($u->key, TRUE);
	check($u->check_password('NewOwner_Pass_99') && $u->confirm_email_first() === null && $state === 'invalid' && !$u->has_verified_recovery_email(),
		'on ' . $which . ': its link confirms nothing after the reset', var_export($res->error, true) . ' ' . $state);
}

// ---------------------------------------------------------------------------
section('The page');
$page = function (User $u) use ($sign_in_as): string {
	$sign_in_as($u);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/profile/security';
	$_POST = $_GET = $_REQUEST = array();
	$params = array();
	ob_start();
	include(PathHelper::getIncludePath('views/profile/security.php'));
	return (string)ob_get_clean();
};
$controls = function (string $html): string {
	return implode(' ', array_keys(array_filter(array(
		'notice'   => strpos($html, 'id="confirm-email-first"') !== false,
		'resend'   => strpos($html, 'name="action" value="resend_confirmation"') !== false,
		'app'      => strpos($html, 'name="action" value="start_enable"') !== false,
		'recovery' => strpos($html, 'value="set_recovery_email"') !== false,
		'passkey'  => preg_match('/class="btn btn-primary jy-mt-2" id="passkey-add-btn"/', $html) === 1,
	))));
};
$plain = $unconfirmed('CefPage');
check($controls($page($plain)) === 'notice resend', 'says what to do and offers the link again, in place of the three controls', $controls($page($plain)));

/** The setup wizard's step, as views/setup.php includes it. */
$step = function (User $viewer) use ($sign_in_as): string {
	$sign_in_as($viewer);
	$settings = Globalvars::get_instance();
	ob_start();
	include(PathHelper::getIncludePath('includes/setup_steps/signin_security.php'));
	return (string)ob_get_clean();
};
$html = $step($plain);
check(strpos($html, 'value="resend_confirmation"') !== false && strpos($html, 'id="setup-pk-add"') === false, 'and so does the setup wizard\'s step');

// ---------------------------------------------------------------------------
section('The link again');
$mails = harness_captured_mail(function () use ($press, $plain) {
	for ($i = 0; $i < 4; $i++) { $press($plain, 'resend_confirmation'); }
});
$links = array_filter($mails, function ($m) use ($plain) {
	return strtolower($m['to']) === strtolower((string)$plain->get('usr_email')) && !empty($m['vars']['act_code']);
});
check(count($links) === 3 && count($mails) === 3, 'is mailed to the account\'s own address, three times in 15 minutes', count($links) . ' links in ' . count($mails) . ' mails');
if ($links) {
	$mailed = end($links)['vars']['act_code'];
	new FormWriterV2HTML5('form1');
	harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic',
		array('act_code' => $mailed, '_csrf_token' => $_SESSION['csrf_tokens']['form1']['token'] ?? ''), 'POST');
	$plain = new User($plain->key, TRUE);
	check($plain->confirm_email_first() === null, 'and its button confirms the address');
	check($controls($page($plain)) === 'app recovery passkey', 'after which the page offers all three', $controls($page($plain)));
	check(strpos($step($plain), 'id="setup-pk-add"') !== false, 'and the setup wizard the passkey');
	$mails = harness_captured_mail(function () use ($press, $plain) { $press($plain, 'resend_confirmation'); });
	check(!$mails, 'a confirmed account is mailed nothing');
	$res = $press($plain, 'start_enable');
	check($res->redirect === null && !empty($_SESSION['totp_setup_secret']), 'the app\'s set-up starts', var_export($res->redirect, true));
	unset($_SESSION['totp_setup_secret']);
	$sign_in_as($plain);
	$svc = new PasskeyService();
	list($passkey) = $svc->verifyRegistration(pkt_register_response($k, $svc->getRegistrationOptions($plain), $origin, $rp_id), 'x');
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	check($passkeys_of($plain) === 1, 'and a passkey is added');
}

// ---------------------------------------------------------------------------
section('An address proved long ago on an account never activated');
foreach (array('activation' => Activation::EMAIL_VERIFY, 'password_reset' => Activation::PASSWORD_RESET, 'admin' => Activation::EMAIL_VERIFY) as $method => $purpose) {
	$old = $unconfirmed('CefOld' . $method);
	$old->set('usr_email_is_verified', true);
	$old->save();
	$code = Activation::getTempCode($old->key, '1 day', $purpose, NULL, $old->get('usr_email'));
	Activation::ActivateUser($code, NULL, $method);
	check((bool)(new User($old->key, TRUE))->get('usr_is_activated'), $method . ' activates it, so it can sign in');
}

harness_finish();
