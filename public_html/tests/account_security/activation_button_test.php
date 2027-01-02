<?php
/** @joinery-test
 * name: activation_button
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 120
 */
/**
 * Activation is a button (spec email_lists_plugin Q7) and proving an address
 * says so (G16, account.email_verified).
 *
 * Mail scanners open the links in incoming mail. Opening the activation link
 * must verify nothing and leave the code usable; pressing "Verify my email"
 * (a POST) verifies and fires account.email_verified once, with the method.
 *
 * What is pinned here:
 *  - /login?act_code=, /profile?act_code= and the event receipt's
 *    /profile/event_register_finish?act_code= send the code to /verify-email;
 *    the ScrollDaddy profile does the same and verifies nothing itself;
 *  - a GET of /verify-email shows the button, verifies nothing, fires nothing
 *    and leaves the code valid;
 *  - the POST verifies, fires account.email_verified once (method activation)
 *    and pressing it again fires nothing more;
 *  - the POST also signs the member in when the link was mailed within
 *    Activation::SIGN_IN_MINUTES, spending the code, and lands them where a
 *    plugin claims them (Activation::registerLanding); an older link verifies
 *    and asks for a sign-in;
 *  - a password reset fires it with method password_reset;
 *  - a recovery address is confirmed by its page's button, once, and only
 *    while it is still the account's choice; opening the link confirms nothing;
 *  - a confirmed address change fires it with method email_change, even for
 *    an account verified before.
 *
 * Signals are observed the way a receiver sees them: a delivery row queued for
 * a sandboxed plugin's receiver, for a plugin that does not exist, so the
 * minute's drain sends nothing anywhere.
 *
 * Run: php tests/run.php db --filter=activation_button
 *
 * @version 1.6 - a member with no password is signed in by the button for as long as any other is, and not by an older link
 * @version 1.5 - another site cannot press the button; a member with no password is signed in by it once
 * @version 1.4 - the button's sign-in lands where RouteHelper::memberHomepage() says
 * @version 1.3 - a recovery address is confirmed by the button too
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - the button signs in for a short while, once, and lands where a plugin says
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();

if (session_id() === '') @session_start();

harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('register_active', '1');

$db = DbConnector::get_instance()->get_db_link();

$receiver = new SignalReceiver(NULL);
$receiver->set('sgr_kind', SignalReceiver::KIND_SANDBOX);
$receiver->set('sgr_plugin', 'hts_' . bin2hex(random_bytes(3)));
$receiver->set('sgr_name', harness_fixture_name('email_verified'));
$receiver->set('sgr_signals', array('account.email_verified'));
$receiver->set('sgr_is_active', true);
$receiver->save();
$receiver->load();
harness_register_row('sgr_signal_receivers', 'sgr_signal_receiver_id', (int)$receiver->key);
SignalDeliveryQueue::reset_cache();

// This account's own: another suite on the same database fires them too.
$queued = function (int $after, User $user) use ($db, $receiver): array {
	$q = $db->prepare("SELECT sgd_payload FROM sgd_signal_deliveries
		WHERE sgd_sgr_signal_receiver_id = ? AND sgd_signal = 'account.email_verified' AND sgd_signal_delivery_id > ?
		ORDER BY sgd_signal_delivery_id");
	$q->execute(array((int)$receiver->key, $after));
	return array_values(array_filter(
		array_map(function ($p) { return json_decode((string)$p, true); }, $q->fetchAll(PDO::FETCH_COLUMN)),
		function ($p) use ($user) { return (int)($p['user_id'] ?? 0) === (int)$user->key; }));
};
$mark = function () use ($db): int {
	return (int)$db->query('SELECT COALESCE(MAX(sgd_signal_delivery_id), 0) FROM sgd_signal_deliveries')->fetchColumn();
};

/** An account whose address is not yet verified, and an activation code for it. */
$unverified = function (string $label) {
	$user = make_user($label);
	$user->set('usr_is_activated', false);
	$user->set('usr_email_is_verified', false);
	$user->save();
	$code = Activation::getTempCode($user->key, '30 days', Activation::EMAIL_VERIFY, NULL, $user->get('usr_email'));
	harness_defer(function () use ($code) {
		$q = DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM act_activation_codes WHERE act_code = ?');
		$q->execute(array(hash('sha256', $code)));
	});
	return array($user, $code);
};
$is_verified = function ($user): bool {
	$fresh = new User($user->key, TRUE);
	return (bool)$fresh->get('usr_email_is_verified');
};

/** Press the page's button, as its form does: with the token this session issued. */
$press = function (string $code) {
	new FormWriterV2HTML5('form1');
	return harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic',
		array('act_code' => $code, '_csrf_token' => $_SESSION['csrf_tokens']['form1']['token'] ?? ''), 'POST');
};

section('Declared');
$catalog = SignalBus::signals();
check(isset($catalog['account.email_verified']['payload']['method']), 'account.email_verified is in the catalog with a method');

section('The old links send the code to the button');
list($u1, $c1) = $unverified('ActBtnLogin');
$_SESSION = array();
$res = harness_call_logic('logic/login_logic.php', 'login_logic', array('act_code' => $c1), 'GET');
check($res->redirect === '/verify-email?act_code=' . rawurlencode($c1), '/login?act_code= goes to /verify-email', var_export($res->redirect, true));
$res = harness_call_logic('logic/profile_logic.php', 'profile_logic', array('act_code' => $c1), 'GET');
check($res->redirect === '/verify-email?act_code=' . rawurlencode($c1) . '&then=profile', '/profile?act_code= goes to /verify-email, then back to the profile', var_export($res->redirect, true));
check(!$is_verified($u1), 'and neither verified the address');
$dns = file_get_contents(PathHelper::getIncludePath('plugins/dns_filtering/logic/profile_logic.php'));
check(strpos($dns, 'ActivateUser') === false && strpos($dns, "'/verify-email?act_code='") !== false,
	'the ScrollDaddy profile sends the code to /verify-email and verifies nothing itself');
$finish = (string)file_get_contents(PathHelper::getIncludePath('views/profile/event_register_finish.php'));
check(strpos($finish, "'/profile/profile'") !== false && strpos($finish, "'?act_code=' . rawurlencode(\$act_code)") !== false,
	'the event receipt\'s confirmation link (/profile/event_register_finish?act_code=) hands the code to the profile, so it reaches /verify-email');

section('Opening the link verifies nothing');
$m = $mark();
$res = harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic', array('act_code' => $c1), 'GET');
check(($res->data['state'] ?? '') === 'confirm', 'a GET shows the Verify button', var_export($res->data['state'] ?? null, true));
check(!$is_verified($u1), 'the address is still unverified');
check(Activation::checkTempCode($c1, Activation::EMAIL_VERIFY), 'the code is still usable');
check($queued($m, $u1) === array(), 'nothing fired');

section('Another site cannot press the button');
foreach (array('no token' => array(), 'a token this session never issued' => array('_csrf_token' => str_repeat('ab', 32))) as $what => $token) {
	$_SESSION = array();
	$res = harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic', array('act_code' => $c1) + $token, 'POST');
	check(empty($_SESSION['usr_user_id']) && ($res->data['state'] ?? '') === 'confirm' && !$is_verified($u1) && Activation::checkTempCode($c1, Activation::EMAIL_VERIFY),
		"$what: nobody is signed in, nothing is verified, and the button is shown again", var_export($res->redirect ?? $res->data['state'] ?? null, true));
}

section('Pressing the button verifies, once');
$_SESSION = array();
$res = $press($c1);
check($is_verified($u1), 'the POST verifies the address');
check($res->redirect === '/profile' && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$u1->key,
	'and a link mailed a moment ago signs them in, where a sign-in lands', var_export($res->redirect, true));
check(!Activation::checkTempCode($c1, Activation::EMAIL_VERIFY), 'the sign-in spent the code');
$got = $queued($m, $u1);
check(count($got) === 1 && ($got[0]['user_id'] ?? 0) === (int)$u1->key && ($got[0]['method'] ?? '') === 'activation'
	&& ($got[0]['email'] ?? '') === $u1->get('usr_email'), 'account.email_verified fired once, method activation', json_encode($got));
$press($c1);
check(count($queued($m, $u1)) === 1, 'pressing it again fires nothing more');

list($u7, $c7) = $unverified('ActBtnHome');
$_SESSION = array();
harness_set_setting_mem('alternate_loggedin_homepage', '/welcome');
$res = $press($c7);
check($res->redirect === '/' && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$u7->key,
	'a signed-in homepage drawn at / is reached there', var_export($res->redirect, true));
harness_set_setting_mem('alternate_loggedin_homepage', '/profile');

section('The button signs in only for a short while, and once');
$age = function (string $code) use ($db) {
	$q = $db->prepare("UPDATE act_activation_codes SET act_create_time = NOW() - INTERVAL '" . (Activation::SIGN_IN_MINUTES + 5) . " minutes' WHERE act_activation_code_id = ?");
	$q->execute(array(Activation::codeRowId($code, Activation::EMAIL_VERIFY)));
};
list($u5, $c5) = $unverified('ActBtnOld');
$age($c5);
$_SESSION = array();
$res = $press($c5);
check($is_verified($u5) && empty($_SESSION['usr_user_id']) && $res->redirect === '/login?msgtext=email_verified',
	'an older link verifies, signs nobody in, and lands on the sign-in page saying so (never a content page a fresh site lacks)', var_export($res->redirect, true));
check(Activation::checkTempCode($c5, Activation::EMAIL_VERIFY), 'and its code is not spent');

$claimed = 0;
Activation::registerLanding(function (User $user) use (&$claimed) {
	return (int)$user->key === $claimed ? '/profile/harness-home' : '';
});
list($u6, $c6) = $unverified('ActBtnLand');
$claimed = (int)$u6->key;
$_SESSION = array();
$res = $press($c6);
check($res->redirect === '/profile/harness-home' && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$u6->key,
	'a member a plugin claims is signed in and lands on its page', var_export($res->redirect, true));
$_SESSION = array();
$res = $press($c6);
check(empty($_SESSION['usr_user_id']) && ($res->data['state'] ?? '') === 'invalid', 'pressing the same link again signs nobody in');

list($u7, $c7) = $unverified('ActBtnLandOld');
$claimed = (int)$u7->key;
$age($c7);
$_SESSION = array();
$res = $press($c7);
check(empty($_SESSION['usr_user_id']) && $res->redirect === '/login?msgtext=email_verified&return=' . rawurlencode('/profile/harness-home'),
	'an older link sends them to sign in, then to that page', var_export($res->redirect, true));

section('A member with no password is signed in under the same rules, and chooses one');
$passwordless = function (string $label, array $more = array()) use ($unverified) {
	list($user, $code) = $unverified($label);
	$user->set('usr_password', NULL);
	foreach ($more as $column => $value) { $user->set($column, $value); }
	$user->save();
	return array($user, $code);
};
list($u12, $c12) = $passwordless('ActBtnNoPwOld');
$age($c12);
$_SESSION = array();
$res = $press($c12);
check(empty($_SESSION['usr_user_id']) && $res->redirect === '/login?msgtext=email_verified_no_password' && $is_verified($u12),
	'an older link signs nobody in and sends them to choose a password by Forgot password', var_export($res->redirect, true));
list($u9, $c9) = $passwordless('ActBtnNoPw');
$_SESSION = array();
$res = $press($c9);
check((int)($_SESSION['usr_user_id'] ?? 0) === (int)$u9->key && $res->redirect === '/password-set' && $is_verified($u9),
	'the button signs them in, to choose a password', var_export($res->redirect, true));
$_SESSION = array();
$res = $press($c9);
check(empty($_SESSION['usr_user_id']) && ($res->data['state'] ?? '') === 'invalid', 'pressed again, it signs nobody in', var_export($res->redirect, true));
check(strpos((string)($res->data['message'] ?? ''), 'Forgot password') !== false, 'and the page says how to choose a password after that');
list($u10, $c10) = $passwordless('ActBtnNoPwIp', array('usr_allowed_ips' => json_encode(array('198.51.100.7'))));
$_SESSION = array();
$res = $press($c10);
check(empty($_SESSION['usr_user_id']) && $res->redirect === '/login?msgtext=email_verified_no_password', 'not from an address the account does not allow', var_export($res->redirect, true));
list($u11, $c11) = $passwordless('ActBtnNoPw2f', array('usr_2fa_cadence' => 'every_login'));
$u11->enable_totp('JBSWY3DPEHPK3PXP');
$_SESSION = array();
$res = $press($c11);
check(empty($_SESSION['loggedin']) && $res->redirect === '/verify-totp' && ($_SESSION['totp_pending_return'] ?? '') === '/password-set',
	'and an account that owes a second factor is asked for it first', var_export($res->redirect, true));
$_SESSION = array();

Activation::registerLanding(function (User $user) { return 'https://elsewhere.example/'; });
list($u8, $c8) = $unverified('ActBtnUnsafe');
$claimed = 0;
check(Activation::landingFor($u8) === '', 'a landing that is not a local path is ignored');
$_SESSION = array();

section('Registration closed');
harness_set_setting_mem('register_active', '0');
list($u4, $c4) = $unverified('ActBtnClosed');
$_SESSION = array();
$press($c4);
check($is_verified($u4), 'an admin-added member still verifies on a site that takes no sign-ups');
$res = harness_call_logic('logic/password_set_logic.php', 'password_set_logic', array(), 'GET');
check(empty($res->error), 'and the page where a member sets a first password opens there too', var_export($res->error ?? null, true));
harness_set_setting_mem('register_active', '1');
$_SESSION = array();   // the button signed that member in

section('A password reset proves the address too');
list($u2, $c2) = $unverified('ActBtnReset');
check(Activation::ActivateUser($c2, NULL, 'password_reset') === FALSE, 'a signup code is no password reset code');
$c2 = Activation::getTempCode($u2->key, '24 hours', Activation::PASSWORD_RESET, NULL, $u2->get('usr_email'));
$m = $mark();
$user = Activation::ActivateUser($c2, NULL, 'password_reset');
$got = $queued($m, $u2);
check($user && $is_verified($u2) && count($got) === 1 && ($got[0]['method'] ?? '') === 'password_reset',
	'method password_reset', json_encode($got));

section('A recovery address is confirmed by the button');
$u5 = make_user('ActBtnRecovery');
$recovery = harness_fixture_email('ActBtnRecoveryInbox');
$u5->set('usr_recovery_email', $recovery);
$u5->save();
$c5 = Activation::getTempCode($u5->key, '2 days', Activation::RECOVERY_VERIFY, NULL, strtolower($recovery));
$confirmed = function () use ($u5): bool {
	return (string)(new User($u5->key, TRUE))->get('usr_recovery_email_verified_time') !== '';
};
$confirm = function (string $method) use ($c5) {
	return harness_call_logic('logic/recovery_verify_logic.php', 'recovery_verify_logic', array('act_code' => $c5), $method)->data;
};
$_SESSION = array();
$got = $confirm('GET');
check($got['state'] === 'confirm' && $got['recovery_email'] === strtolower($recovery) && !$confirmed(), 'opening the link names the address and confirms nothing', json_encode($got['state']));
$u5->set('usr_recovery_email', harness_fixture_email('ActBtnRecoveryOther'));
$u5->save();
check($confirm('POST')['state'] === 'invalid' && !$confirmed(), 'the button does nothing for an address the member has since changed');
$u5->set('usr_recovery_email', $recovery);
$u5->save();
check($confirm('POST')['state'] === 'done' && $confirmed(), 'the button confirms it');
check($confirm('POST')['state'] === 'invalid' && $confirm('GET')['state'] === 'invalid', 'once');

section('A confirmed address change fires, verified before or not');
$u3 = make_user('ActBtnChange');
$u3->set('usr_email_is_verified', true);
$u3->save();
$new_email = harness_fixture_email('ActBtnChangeNew');
$code3 = Activation::getTempCode($u3->key, '30 days', Activation::EMAIL_CHANGE, NULL, $new_email);
$m = $mark();
$changed = Activation::ChangeEmailUser($code3);
$got = $queued($m, $u3);
check($changed && count($got) === 1 && ($got[0]['method'] ?? '') === 'email_change' && ($got[0]['email'] ?? '') === strtolower($new_email),
	'method email_change, with the new address', json_encode($got));

harness_finish();
