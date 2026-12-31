<?php
/** @joinery-test
 * name: touch_only_key
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * Security keys that only answer to a touch (Passkey::touch_only()): an old U2F
 * key, or a newer one with no PIN.
 *
 * Such a key signs its owner in beside the password, and confirms nothing
 * sensitive. An account that holds nothing else sets up an authenticator app
 * with its password and a touch, and that proof opens the set-up alone. Every
 * other key must verify its person everywhere, as must this one from the day it
 * can. Signed answers come from the software authenticator.
 *
 * Run: php tests/run.php db --filter=touch_only_key
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

// Held output keeps the headers unsent, so the session id changes here as on the web.
ob_start();
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(PathHelper::getIncludePath('tests/lib/soft_authenticator.php'));
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('touch-only key suite', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('activation_required_login', '0');

$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$rp_id = (string)parse_url($origin, PHP_URL_HOST);
$session = SessionControl::get_instance();
$db = DbConnector::get_instance()->get_db_link();

// ── fixtures ─────────────────────────────────────────────────────────────────

/** Every session id a check ran under, so its ceremony rows go with it. */
$session_ids = array();
$seen = function () use (&$session_ids) { $session_ids[session_id()] = true; };
harness_defer(function () use (&$session_ids, $seen, $db) {
	$seen();
	$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')');
	foreach (array_keys($session_ids) as $sid) $q->execute(array($sid));
});

/** A documentation network per section, so no count reaches another section's or a person's. */
$from = function (int $n) use ($db) {
	$ip = '2001:db8:7c:' . dechex($n) . '::1';
	$_SERVER['REMOTE_ADDR'] = $ip;
	harness_defer(function () use ($db, $ip) {
		$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($ip));
	});
};

/** One of the page's API actions; an action this code does not have answers with an error. */
$call = function (string $action, array $input = array()) use ($seen): LogicResult {
	$seen();
	if (!is_file(PathHelper::getIncludePath('logic/' . $action . '_logic.php'))) {
		return LogicResult::error('there is no ' . $action);
	}
	$res = harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $input, 'POST');
	$seen();
	return $res;
};
$security = function (string $action, array $input = array()) use ($call): LogicResult {
	return $call('security', array('action' => $action) + $input);
};

/** What a result said or where it sent the browser, for a check's detail line. */
$said = function (LogicResult $r): string {
	return 'error: ' . var_export($r->error, true) . ' redirect: ' . var_export($r->redirect, true);
};
$to_step_up = function (LogicResult $r): bool {
	return strpos((string)$r->redirect, '/profile/verify-stepup') === 0;
};

/** A fresh browser: an empty session with an id of its own. */
$new_browser = function () use ($seen) {
	$seen();
	$_SESSION = array();
	SessionGuard::rotate();
	$seen();
};
$sign_in_as = function (User $u) use ($session, $new_browser, $seen) {
	$new_browser();
	$session->store_session_variables($u);
	$seen();
};

/** Is there a row of $kind in any session this suite used, for the browser it is in now? */
$rows = function (string $kind) use (&$session_ids, $seen, $db): int {
	$seen();
	$n = 0;
	$q = $db->prepare('SELECT COUNT(*) FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\') AND pks_kind = ?');
	foreach (array_keys($session_ids) as $sid) {
		$q->execute(array($sid, $kind));
		$n += (int)$q->fetchColumn();
	}
	return $n;
};
/** Forget what earlier checks confirmed, so a count of rows is this check's own. */
$forget = function () use (&$session_ids, $seen, $db) {
	$seen();
	$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')');
	foreach (array_keys($session_ids) as $sid) $q->execute(array($sid));
};

/**
 * Register $k for $u the way a browser reports it: 'touch' a key of its own that
 * verified nobody, 'key' a key of its own with a PIN, 'device' one built in.
 */
$register = function (User $u, SoftKey $k, string $sort, array $report = array()) use ($origin, $rp_id, $sign_in_as): Passkey {
	$sign_in_as($u);
	$svc = new PasskeyService();
	$flags = ($sort === 'touch' ? FLAG_UP : FLAG_UP | FLAG_UV) | FLAG_AT;
	$json = json_decode(pkt_register_response($k, $svc->getRegistrationOptions($u), $origin, $rp_id, array('flags' => $flags)), true);
	if ($sort !== 'device') {
		$json['authenticatorAttachment'] = 'cross-platform';
		$json['response']['transports'] = array('usb');
		$json['clientExtensionResults'] = array('credProps' => array('rk' => false));
	}
	list($passkey) = $svc->verifyRegistration(json_encode($json), 'test ' . $sort);
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	foreach ($report as $column => $value) $passkey->set($column, $value);
	if ($report) $passkey->save();
	return new Passkey($passkey->key, TRUE);
};

/** $k answers $options: a touch, or with its person verified. */
$answer = function (SoftKey $k, array $options, User $u, bool $verified) use ($origin, $rp_id): array {
	return json_decode(pkt_assert_response($k, $options, $origin, $rp_id, pkt_b64u((string)$u->key),
		array('flags' => $verified ? FLAG_UP | FLAG_UV : FLAG_UP)), true);
};

/** Type the password on the sign-in form of a new browser. */
$type_password = function (User $u, string $label) use ($new_browser): LogicResult {
	$new_browser();
	new FormWriterV2HTML5('login_form');
	return harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $u->get('usr_email'),
		'password' => 'TestPassword_' . $label, '_csrf_token' => $_SESSION['csrf_tokens']['login_form']['token'] ?? ''), 'POST');
};
/** One go at the passkey step of a sign-in: array(what the options asked, the result). */
$second_step = function (SoftKey $k, User $u, bool $verified) use ($call, $answer): array {
	$options = $call('login_2fa_passkey_options');
	if ($options->error !== null) return array('', $options);
	return array((string)($options->data['options']['userVerification'] ?? ''),
		$call('login_2fa_passkey_verify', array('credential' => $answer($k, $options->data['options'], $u, $verified))));
};
$signed_in = function (User $u): bool {
	return !empty($_SESSION['loggedin']) && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$u->key;
};

/** The password and a touch, for the app: what the Security page's form sends. */
$prove = function (SoftKey $k, User $u, string $password) use ($call, $answer): LogicResult {
	$options = $call('totp_setup_passkey_options');
	if (empty($options->data['options'])) return $options;
	return $call('totp_setup_passkey_verify', array('current_password' => $password,
		'credential' => $answer($k, $options->data['options'], $u, false)));
};
$proven = function (User $u): bool {
	return method_exists('PasskeyService', 'appSetupProven') && PasskeyService::appSetupProven($u);
};
$touch_only = function (Passkey $p): ?bool {
	return method_exists($p, 'touch_only') ? (new Passkey($p->key, TRUE))->touch_only() : null;
};
$no_password = function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_password = NULL WHERE usr_user_id = ?')->execute(array((int)$u->key));
	$u->load();
};
/** Does $fn throw? Its message, or null when it returned. */
$throws = function (callable $fn): ?string {
	try { $fn(); return null; } catch (\Throwable $e) { return $e->getMessage(); }
};

$owner = make_user('TouchOwner');
$key = new SoftKey(-7);
$key_row = $register($owner, $key, 'touch');

// ─────────────────────────────────────────────────────────────────────────────
section('1. Password and a touch sign in, and confirm nothing');

$from(1);
$res = $type_password($owner, 'TouchOwner');
check($res->redirect === '/verify-totp' && !$signed_in($owner), 'the password alone stops at the second factor', $said($res));
$forget();
list($asked, $res) = $second_step($key, $owner, false);
check($asked === 'preferred', 'the browser is asked to verify if it can', 'asked: ' . $asked);
check($res->error === null && $signed_in($owner), 'a touch signs the account in', $said($res));
check($rows('stepup') === 0 && !$session->has_recent_second_factor(3600), 'and no step-up is recorded');
check($touch_only($key_row) === true, 'the key is still one that can only be touched');

// ─────────────────────────────────────────────────────────────────────────────
section('2. A key that verified once is held to it');

$from(2);
$mixed = make_user('TouchMixed');
$old_key = new SoftKey(-7);
$pin_key = new SoftKey(-7);
$register($mixed, $old_key, 'touch');
$pin_row = $register($mixed, $pin_key, 'key');
check($touch_only($pin_row) !== true, 'a key that verified its person at registration is not touch-only');
$type_password($mixed, 'TouchMixed');
$forget();
list($asked, $res) = $second_step($pin_key, $mixed, false);
check($res->error !== null && !$signed_in($mixed), 'its touch alone is refused, though the account holds a touch-only key too', $said($res));
check($rows('stepup') === 0, 'and nothing is recorded as confirmed');

// ─────────────────────────────────────────────────────────────────────────────
section('13. The next ceremony of that sign-in requires verification');

check($asked === 'preferred', 'the first ceremony preferred it', 'asked: ' . $asked);
list($asked, $res) = $second_step($pin_key, $mixed, true);
check($asked === 'required', 'the one after the refusal requires it', 'asked: ' . $asked);
check($res->error === null && $signed_in($mixed), 'and a verified answer signs in', $said($res));
$type_password($mixed, 'TouchMixed');
$forget();
list($asked, $res) = $second_step($old_key, $mixed, false);
check($asked === 'preferred' && $res->error === null && $signed_in($mixed),
	'a new sign-in is not held to it: the touch-only key still signs in', 'asked: ' . $asked . ' ' . $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('3. The key confirms nothing at the step-up');

$from(3);
$sign_in_as($owner);
$forget();
$options = $call('passkey_stepup_options');
check(($options->data['options']['userVerification'] ?? '') === 'required', 'the step-up requires verification', $said($options));
$res = $call('passkey_stepup_verify', array('credential' => $answer($key, $options->data['options'], $owner, false)));
check($res->error !== null && $rows('stepup') === 0, 'a touch is refused there', $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('4. An answer given at one ceremony is none at the other');

$svc = new PasskeyService();
if (method_exists($svc, 'getSecondFactorOptions')) {
	// Verified answers, so only the ceremony is wrong.
	foreach (array('getSecondFactorOptions' => 'verifyStepUp', 'getStepUpOptions' => 'verifySecondFactor',
		'getAppSetupOptions' => 'verifySecondFactor') as $begin => $finish) {
		$json = json_encode($answer($pin_key, $svc->$begin($mixed), $mixed, true));
		$err = $throws(function () use ($svc, $finish, $json, $mixed) { $svc->$finish($json, $mixed); });
		check($err !== null, "an answer to $begin() is refused by $finish()", (string)$err);
	}
	$json = json_encode($answer($key, $svc->getSecondFactorOptions($owner), $owner, false));
	$err = $throws(function () use ($svc, $json, $owner) { $svc->verifyAppSetup($json, $owner, 'TestPassword_TouchOwner'); });
	check($err !== null && !$proven($owner), 'a sign-in touch does not prove the set-up of an app', (string)$err);
} else {
	check(false, 'password sign-in has a ceremony of its own');
}

// ─────────────────────────────────────────────────────────────────────────────
section('5. An account with only such a key sets up an authenticator app');

$from(5);
$sign_in_as($owner);
$forget();
$res = harness_call_logic('logic/verify_stepup_logic.php', 'verify_stepup_logic', array('return' => '/profile/password_edit'), 'GET');
check(!empty($res->data['touch_only']) && !empty($res->data['touch_only_app']), 'the step-up page leads to an app', json_encode(array_keys((array)$res->data)));
$res = harness_call_logic('logic/security_logic.php', 'security_logic', array(), 'GET');
check(($res->data['app_setup_asks'] ?? null) === 'key', 'and the Security page asks for the password and a touch');

$res = $security('start_enable');
check($to_step_up($res) && empty($_SESSION['totp_setup_secret']), 'the set-up does not start on the session alone', $said($res));
$res = $call('totp_setup_passkey_verify', array('current_password' => 'TestPassword_TouchOwner'));
check($res->error !== null && !$proven($owner) && $to_step_up($security('start_enable')), 'nor on the password alone', $said($res));
$res = $prove($key, $owner, '');
check($res->error !== null && !$proven($owner) && $to_step_up($security('start_enable')), 'nor on a touch alone', $said($res));
$res = $prove($key, $owner, 'not the password');
check($res->error !== null && !$proven($owner) && $to_step_up($security('start_enable')), 'nor with a wrong password', $said($res));

$res = $prove($key, $owner, 'TestPassword_TouchOwner');
check(!empty($res->data['proven']) && $proven($owner), 'the password and a touch prove it', $said($res));
check($rows('stepup') === 0 && !$session->has_recent_second_factor(3600), 'which is no step-up');
$expires = $db->prepare("UPDATE pks_passkey_ceremonies SET pks_expires_time = ? WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'app_setup'");
$expires->execute(array(gmdate('Y-m-d H:i:s', time() - 1), session_id()));
check(!$proven($owner) && $to_step_up($security('start_enable')), 'and runs out');
$res = $prove($key, $owner, 'TestPassword_TouchOwner');
$q = $db->prepare("SELECT EXTRACT(EPOCH FROM pks_expires_time - (now() AT TIME ZONE 'UTC')) FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'app_setup'");
$q->execute(array(session_id()));
$left = (float)$q->fetchColumn();
check($proven($owner) && $left > 800 && $left <= 901, 'after 15 minutes', (string)$left);

// ─────────────────────────────────────────────────────────────────────────────
section('9. That proof opens nothing else, nowhere else');

$owner->set('usr_recovery_email', harness_fixture_email('TouchRecovery'));
$owner->save();
$res = $call('passkey_revoke', array('credential_id' => (int)$key_row->key));
check(!empty($res->data['second_factor_required']) && (new Passkey($key_row->key, TRUE))->get('pkc_delete_time') === null,
	'the key cannot be removed', $said($res));
$res = $security('remove_recovery_email');
$owner->load();
check($to_step_up($res) && (string)$owner->get('usr_recovery_email') !== '', 'the recovery address cannot be removed', $said($res));
$res = $security('set_recovery_email', array('recovery_email' => harness_fixture_email('TouchThief')));
$owner->load();
check($to_step_up($res) && $owner->get('usr_recovery_email') !== strtolower(harness_fixture_email('TouchThief')), 'nor changed', $said($res));
$res = $call('password_edit', array('usr_old_password' => 'TestPassword_TouchOwner', 'usr_password' => 'Another_Passw0rd', 'usr_password_again' => 'Another_Passw0rd'));
$owner->load();
check($to_step_up($res) && $owner->check_password('TestPassword_TouchOwner'), 'nor the password', $said($res));
check(!$proven($mixed), 'the proof is not another account\'s');

$proving_session = session_id();
$sign_in_as($owner);
$_SESSION['totp_setup_secret'] = 'JBSWY3DPEHPK3PXP';
$res = $security('confirm_enable', array('totp_code' => \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP')->at(time())));
$owner->load();
check(session_id() !== $proving_session && $to_step_up($res) && !$owner->has_totp_enabled(),
	'another session of the same account cannot use it: a right code there sets up nothing', $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('5. ... and from then on confirms with the app');

$from(6);
$res = $prove($key, $owner, 'TestPassword_TouchOwner');
$res = $security('start_enable');
$secret = (string)($_SESSION['totp_setup_secret'] ?? '');
check($res->redirect === null && $secret !== '', 'proven, the set-up starts', $said($res));
$res = $secret === '' ? $res : $security('confirm_enable', array('totp_code' => \OTPHP\TOTP::createFromSecret($secret)->at(time())));
$owner->load();
check($owner->has_totp_enabled(), 'and the first code turns the app on', $said($res));
check(!$proven($owner), 'the proof is gone with it');
if ($secret !== '' && $owner->has_totp_enabled()) {
	$res = $call('totp_setup_passkey_options');
	check(!empty($res->data['second_factor_required']), 'an account with an app is not offered this way again', $said($res));
	// The code that turned the app on is spent; the next one is good a step early.
	$res = $call('verify_stepup', array('return' => '/profile/password_edit',
		'totp_code' => \OTPHP\TOTP::createFromSecret($secret)->at(time() + 30)));
	check($session->has_recent_second_factor(), 'a code of the app is a step-up', $said($res));
}

// ─────────────────────────────────────────────────────────────────────────────
section('6. A vault holder signs in with the password and a touch');

$from(7);
$new_browser();   // the vault is its owner's to make, not the last account's
$fixture = vault_fixture_vault('TouchVault');
$holder = $fixture['user'];
$vault_key = new SoftKey(-7);
$register($holder, $vault_key, 'touch');
// The vault's own passkey is gone: the touch-only key is all that is left.
$fixture['passkey']->soft_delete();
check($holder->has_active_vault(), 'the account holds a vault');
$type_password($holder, 'VaultTouchVault');
$forget();
list($asked, $res) = $second_step($vault_key, $holder, false);
check($res->error === null && $signed_in($holder), 'the touch signs it in', 'asked: ' . $asked . ' ' . $said($res));
check($rows('stepup') === 0, 'and no step-up is recorded');

// ─────────────────────────────────────────────────────────────────────────────
section('7. An account that can verify is not offered the way out');

$from(8);
$both = make_user('TouchBoth');
$both_touch = new SoftKey(-7);
$both_device = new SoftKey(-7);
$register($both, $both_touch, 'touch');
$register($both, $both_device, 'device');
$sign_in_as($both);
$forget();
$res = harness_call_logic('logic/verify_stepup_logic.php', 'verify_stepup_logic', array(), 'GET');
check(empty($res->data['touch_only']), 'its step-up page is the usual one');
$res = $prove($both_touch, $both, 'TestPassword_TouchBoth');
check(empty($res->data['proven']) && !$proven($both), 'its password and a touch set up no app', $said($res));
check($to_step_up($security('start_enable')), 'it confirms with the passkey that can');

// ─────────────────────────────────────────────────────────────────────────────
section('Guesses at the password count for the account');

$guessed = make_user('TouchGuess');
$guess_key = new SoftKey(-7);
$register($guessed, $guess_key, 'touch');
$sign_in_as($guessed);
harness_defer(function () use ($db, $guessed) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_key = ?')->execute(array('app_setup:' . (int)$guessed->key));
});
list($most) = SecondFactorCode::ACCOUNT;
for ($i = 0; $i < $most; $i++) {
	$from(0x100 + $i);
	$res = $prove($guess_key, $guessed, 'guess ' . $i);
}
check($res->error === 'That password is not correct.', "guess $most is still answered", $said($res));
$from(0x200);
$res = $prove($guess_key, $guessed, 'TestPassword_TouchGuess');
check(strpos((string)$res->error, 'Too many attempts') === 0 && !$proven($guessed), 'after that the right one is not taken either, from any network', $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('8 and 12. Which keys those are');

$kind = make_user('TouchKinds');
$with = function (array $columns, bool $verified = false) use ($register, $kind, $touch_only): ?bool {
	return $touch_only($register($kind, new SoftKey(-7), $verified ? 'key' : 'touch', $columns));
};
check($with(array('pkc_attachment' => 'platform', 'pkc_transports' => json_encode(array('internal')))) === false,
	'a passkey built into a device that never verified is not one');
check($with(array('pkc_attachment' => 'platform', 'pkc_transports' => json_encode(array('usb')))) === false,
	'what the browser reported comes before the transports');
check($with(array('pkc_transports' => null)) === true, 'with no transports, a key of its own is one');
check($with(array('pkc_attachment' => null)) === true, 'with no attachment, the transports decide');
check($with(array('pkc_attachment' => null, 'pkc_transports' => null)) === false, 'with neither on record it is not');
check($with(array(), true) === false, 'a key that has verified is not');

// ─────────────────────────────────────────────────────────────────────────────
section('Sign in with a passkey: a touch alone, where the account has a password');

$from(12);
$both_ways = make_user('TouchDoor', 10);
$door_key = new SoftKey(-7);
$register($both_ways, $door_key, 'touch');
$by_key = function (SoftKey $k, User $u, bool $verified) use ($call, $answer): LogicResult {
	$options = $call('passkey_login_options');
	return $call('passkey_login_verify', array('credential' => $answer($k, (array)($options->data['options'] ?? array()), $u, $verified)));
};
$new_browser();
$res = $by_key($door_key, $both_ways, false);
check(strpos((string)$res->error, 'Sign in with your password, then touch your key.') !== false && !$signed_in($both_ways), 'opens no session and says how to sign in', $said($res));
$new_browser();
$res = $by_key($door_key, $both_ways, true);
check($res->error === null && $signed_in($both_ways), 'the same key with a PIN does', $said($res));
$new_browser();
harness_set_setting_mem('alternate_loggedin_homepage', '/welcome');
$res = $by_key($door_key, $both_ways, true);
check(($res->data['redirect'] ?? '') === '/' && $signed_in($both_ways), 'and lands at / when the signed-in homepage is drawn there', var_export($res->data['redirect'] ?? null, true));
harness_set_setting_mem('alternate_loggedin_homepage', '/profile');
$beside = new SoftKey(-7);
$register($both_ways, $beside, 'key');
$new_browser();
$res = $by_key($beside, $both_ways, false);
check($res->error !== null && !$signed_in($both_ways), 'nor does the touch of a key that can verify', $said($res));
check(($call('passkey_login_options')->data['options']['userVerification'] ?? '') === 'required', 'which is asked again, to verify');

// ─────────────────────────────────────────────────────────────────────────────
section('An administrator signed in by a touch alone');

$from(13);
$boss = make_user('TouchBoss', 10);
$register($boss, new SoftKey(-7), 'touch');
$sign_in_as($boss);
$forget();
$out = harness_page_in_child('adm/admin_users_password_edit.php', array('user' => (int)$boss->key, 'level' => 10,
	'post' => array('usr_user_id' => (int)$boss->key, 'usr_password' => 'Chosen_Passw0rd')));
check(!(new User($boss->key, TRUE))->check_password('Chosen_Passw0rd'), 'the Users pages do not let them choose a password, their own too', substr((string)json_encode($out), 0, 300));
$change = function () use ($boss): LogicResult {
	return harness_call_logic('adm/logic/admin_users_edit_logic.php', 'admin_users_edit_logic', array('edit_primary_key_value' => $boss->key,
		'usr_email_new' => 'elsewhere-' . $boss->key . '@example.com'), 'POST');
};
$was = (string)$boss->get('usr_email');
$res = $change();
check($to_step_up($res) && (string)(new User($boss->key, TRUE))->get('usr_email') === $was, 'nor the address a reset goes to', $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('10. Without a password, the touch signs in and changes nothing');

$from(9);
$bare = make_user('TouchBare');
$bare_key = new SoftKey(-7);
$register($bare, $bare_key, 'touch');
$no_password($bare);
$new_browser();
$options = $call('passkey_login_options');
$res = $call('passkey_login_verify', array('credential' => $answer($bare_key, (array)($options->data['options'] ?? array()), $bare, false)));
check($res->error === null && $signed_in($bare), 'the key signs the account in by a touch', $said($res));
$forget();
$res = $call('password_set', array('usr_password' => 'First_Passw0rd', 'usr_password_again' => 'First_Passw0rd', 'accept_terms' => '1'));
check($to_step_up($res) && (new User($bare->key, TRUE))->get('usr_password') === null, 'it cannot choose a password', $said($res));
$no_password($bare);
$res = harness_call_logic('logic/password_set_logic.php', 'password_set_logic', array(), 'GET');
check($to_step_up($res), 'and is told so before it types one', $said($res));
$res = harness_call_logic('logic/verify_stepup_logic.php', 'verify_stepup_logic', array(), 'GET');
check(!empty($res->data['touch_only']) && empty($res->data['touch_only_app']), 'the step-up page names the administrator, not the app');
$res = $prove($bare_key, $bare, '');
check(empty($res->data['proven']) && !$proven($bare) && $to_step_up($security('start_enable')), 'and no app can be added', $said($res));
if (class_exists('InboundEmailDomain')) {
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'touch-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
	// The fixtures' own domain may be one this site takes mail for.
	$outside = 'bare-' . bin2hex(random_bytes(4)) . '@outside.example';
	$reset_to = function (string $address, string $mailed_to = '') use ($bare, $call, $no_password): LogicResult {
		$u = new User($bare->key, TRUE);
		$u->set('usr_email', $address);
		$u->save();
		$no_password($bare);
		$code = Activation::getTempCode($bare->key, '1 day', Activation::PASSWORD_RESET, NULL, $mailed_to ?: $address);
		return $call('password_reset_2', array('act_code' => $code, 'usr_password' => 'First_Passw0rd', 'usr_password_again' => 'First_Passw0rd', 'accept_terms' => '1'));
	};
	$res = $reset_to('bare@' . $domain->get('ied_domain'));
	check(strpos((string)$res->error, 'sent to a mailbox on this site') !== false && (string)(new User($bare->key, TRUE))->get('usr_password') === '',
		'nor a password be chosen by a code mailed to the webmail it opens', $said($res));
	$res = $reset_to($outside);
	check((string)(new User($bare->key, TRUE))->get('usr_password') !== '', 'one mailed elsewhere chooses it', $said($res));
	$res = $reset_to('bare@' . $domain->get('ied_domain'), $outside);
	check((string)(new User($bare->key, TRUE))->get('usr_password') !== '', 'also for an account whose own address is a mailbox here: a recovery address elsewhere is for that', $said($res));
	$res = $reset_to($outside, 'bare@' . $domain->get('ied_domain'));
	check((string)(new User($bare->key, TRUE))->get('usr_password') === '', 'and one mailed here does not, whatever the address of the account is', $said($res));
	$no_password($bare);
}

// ─────────────────────────────────────────────────────────────────────────────
section('A reset by a touch alone');

$from(10);
$lost = make_user('TouchLost');
$lost_key = new SoftKey(-7);
$lost_row = $register($lost, $lost_key, 'touch');
$reset = function (bool $verified) use ($call, $answer, $lost, $lost_key, $new_browser): LogicResult {
	$new_browser();
	$options = $call('password_reset_passkey_options', array('email' => $lost->get('usr_email')));
	return $call('password_reset_passkey_verify', array('credential' => $answer($lost_key, (array)($options->data['options'] ?? array()), $lost, $verified)));
};
$res = $reset(false);
check($res->error !== null && empty($res->data['reset_authorized']), 'is refused: with it, the key alone would be the password and the touch', $said($res));
$res = $reset(true);
check(!empty($res->data['reset_authorized']), 'the same key with a PIN resets', $said($res));

// What else the account holds changes nothing: the finder's touch would be the
// second factor at the next sign-in too.
$also = make_user('TouchAlsoApp');
$also_key = new SoftKey(-7);
$register($also, $also_key, 'touch');
$db->prepare('UPDATE usr_users SET usr_totp_enabled_time = now() WHERE usr_user_id = ?')->execute(array((int)$also->key));
$pinned = make_user('TouchPinned');
$pinned_key = new SoftKey(-7);
$register($pinned, $pinned_key, 'key');
$reset_of = function (User $u, SoftKey $k, bool $verified) use ($call, $answer, $new_browser): array {
	$new_browser();
	$asked = array();
	$go = function (bool $v) use ($call, $answer, $u, $k, &$asked): LogicResult {
		$options = $call('password_reset_passkey_options', array('email' => $u->get('usr_email')));
		$asked[] = (string)($options->data['options']['userVerification'] ?? '');
		return $call('password_reset_passkey_verify', array('credential' => $answer($k, (array)($options->data['options'] ?? array()), $u, $v)));
	};
	return array($go($verified), $go(true), $asked);
};
list($res) = $reset_of($also, $also_key, false);
check($res->error !== null && empty($res->data['reset_authorized']) && strpos((string)$res->error, Passkey::TOUCH_ONLY_WORDS) === 0,
	'a touch is refused beside an authenticator app too', $said($res));
list($res, $again, $asked) = $reset_of($pinned, $pinned_key, false);
check($res->error === PasskeyService::VERIFY_AGAIN && empty($res->data['reset_authorized']), 'and from a key that has a PIN and was not asked for it', $said($res));
check($asked === array('preferred', 'required') && !empty($again->data['reset_authorized']), 'which is asked again, for its PIN, and then resets',
	implode(', ', $asked) . ' ' . $said($again));

// ─────────────────────────────────────────────────────────────────────────────
section('A password the site asks to be changed');

$from(11);
$owes = make_user('TouchOwes');
$owes->set('usr_password', User::GeneratePassword('Handed_0ut!'));
$owes->set('usr_force_password_change', true);
$owes->save();
$register($owes, new SoftKey(-7), 'touch');
$owes->set('usr_force_password_change', true);
$owes->save();
$sign_in_as($owes);
$choose = function (array $more) use ($call): LogicResult {
	return $call('change_password_required', $more + array('new_password' => 'Chosen_Passw0rd', 'confirm_password' => 'Chosen_Passw0rd'));
};
$is = function (string $password) use ($owes): bool { return (bool)(new User($owes->key, TRUE))->check_password($password); };
$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic', array(), 'GET');
check(!empty($res->data['ask_current']), 'the page asks for the current one', $said($res));
$res = $choose(array());
check($res->error !== null && $is('Handed_0ut!'), 'is not changed by a session the key alone may have opened', $said($res));
$res = $choose(array('current_password' => 'wrong'));
check($res->error !== null && $is('Handed_0ut!'), 'nor with a wrong one', $said($res));
$res = $choose(array('current_password' => 'Handed_0ut!'));
check($res->error === null && $is('Chosen_Passw0rd') && !(new User($owes->key, TRUE))->get('usr_force_password_change'), 'and is with the right one', $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('11. A key given a PIN confirms, and is no longer touch-only');

$from(11);
$later = make_user('TouchLater');
$later_key = new SoftKey(-7);
$later_row = $register($later, $later_key, 'touch');
$sign_in_as($later);
$forget();
$options = $call('passkey_stepup_options');
$res = $call('passkey_stepup_verify', array('credential' => $answer($later_key, $options->data['options'], $later, true)));
check($res->error === null && $session->has_recent_second_factor(), 'its verified answer is a step-up', $said($res));
check($touch_only($later_row) === false, 'and it is not touch-only from then on');
$type_password($later, 'TouchLater');
$forget();
list($asked, $res) = $second_step($later_key, $later, false);
check($asked === 'required' && $res->error !== null && !$signed_in($later), 'so its touch alone no longer signs in', 'asked: ' . $asked . ' ' . $said($res));

// ─────────────────────────────────────────────────────────────────────────────
section('A vault secret made at creation is taken only from a key that verified');

$maker = make_user('TouchMaker');
$made = function (int $flags) use ($maker, $origin, $rp_id, $sign_in_as): array {
	$sign_in_as($maker);
	$svc = new PasskeyService();
	$json = json_decode(pkt_register_response(new SoftKey(-7), $svc->getRegistrationOptions($maker), $origin, $rp_id, array('flags' => $flags | FLAG_AT)), true);
	$json['authenticatorAttachment'] = 'cross-platform';
	$json['response']['transports'] = array('usb');
	$json['clientExtensionResults']['prf'] = array('enabled' => true, 'results' => array('first' => pkt_b64u(random_bytes(32))));
	$out = $svc->verifyRegistration(json_encode($json), 'made');
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$out[0]->key);
	return $out;
};
list($no_pin, $no_pin_secret) = $made(FLAG_UP);
check($no_pin_secret === null, 'a secret made on a touch alone is dropped: vault unlock would never get it again');
check($no_pin->vault_capability() === Passkey::VAULT_CAPABLE && $no_pin->export_for_api()['touch_only'] === true,
	'the key can still hold a vault key once it has a PIN, and the page is told it only answered to a touch');
list($with_pin, $with_pin_secret) = $made(FLAG_UP | FLAG_UV);
check(is_string($with_pin_secret) && $with_pin->export_for_api()['touch_only'] === false, 'one made with the PIN is used');

// ─────────────────────────────────────────────────────────────────────────────
section('The pages say it');

$page = function (string $view, User $u) use ($sign_in_as): string {
	$sign_in_as($u);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/' . $view;
	$_POST = $_GET = $_REQUEST = array();
	$params = array();
	ob_start();
	include(PathHelper::getIncludePath('views/' . $view . '.php'));
	return (string)ob_get_clean();
};
$only = make_user('TouchPages');
$register($only, new SoftKey(-7), 'touch');
$html = $page('profile/verify-stepup', $only);
check(strpos($html, 'This key can only confirm that you have it, not that it is you. Add an authenticator app to do this.') !== false
	&& strpos($html, 'href="/profile/security#authenticator-app"') !== false && strpos($html, 'I have set a PIN on this key') !== false,
	'the step-up page: the sentence, the way to an app, and the PIN');
$html = $page('profile/security', $only);
check(strpos($html, 'id="app-setup-form"') !== false && strpos($html, 'id="app-setup-password"') !== false && strpos($html, 'id="authenticator-app"') !== false,
	'the Security page: the password form of the app\'s set-up');
$html = $page('profile/security', $both);
check(strpos($html, 'id="app-setup-form"') === false && strpos($html, 'name="action" value="start_enable"') !== false,
	'an account that can verify gets the usual button');
$html = $page('profile/security', $bare);
check(strpos($html, 'id="app-setup-form"') === false && strpos($html, 'Ask this site&#039;s administrator to help you.') !== false,
	'an account with no password gets the administrator');

harness_finish();
