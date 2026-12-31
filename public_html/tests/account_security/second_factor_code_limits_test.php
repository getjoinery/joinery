<?php
/** @joinery-test
 * name: second_factor_code_limits
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 180
 */
/**
 * Guessing an authenticator or backup code is limited at every page that takes
 * one (SecondFactorCode), and for the account, not only for the caller's
 * network: a caller with many networks has ten guesses, not ten from each.
 *
 *  - sign-in: the website's code page and an app's sign-in share one count;
 *  - the confirmation before a sensitive action, and turning the app off on
 *    the Security page, share another;
 *  - a passkey's password reset and the page for trying the app have their own;
 *  - at each, the right code is refused once the ten are spent, a backup code
 *    is not used up by that, another account is untouched, and it is over
 *    after fifteen minutes;
 *  - the password reset with a code takes no password first, so ten wrong
 *    codes close it for a day, by the name typed as well: a name nobody has
 *    reads exactly like one that somebody has, or one that protects sealed
 *    mail. It closes nothing else;
 *  - no page checks a code without it;
 *  - and a code, of either kind, is good for one of two requests that carry it
 *    at the same moment.
 *
 * Every wrong code comes from a network of its own, an IPv6 /64 out of a
 * documentation range picked for this run, so no per-network limit is met.
 *
 * Run: php tests/account_security/second_factor_code_limits_test.php
 *
 * @version 1.1 - one code signs in one of two requests that carry it together
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
require_once(PathHelper::getComposerAutoloadPath());

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('second factor code limits suite', 'no session could be started on the CLI');
	harness_finish();
}

harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('activation_required_login', '0');

const SFL_SECRET = 'JBSWY3DPEHPK3PXP';

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$session_ids = array(session_id());

// ── fixtures ─────────────────────────────────────────────────────────────────

$range = '2001:db8:' . dechex(random_int(0x1000, 0xffff)) . ':';
harness_defer(function () use ($db, $range, &$session_ids) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address LIKE ?')->execute(array($range . '%'));
	$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')');
	foreach (array_unique($session_ids) as $sid) { $q->execute(array($sid)); }
});
/** The next request comes from a network nothing has come from yet. */
$new_network = function () use ($range) {
	static $n = 0;
	$_SERVER['REMOTE_ADDR'] = $range . dechex(++$n) . '::1';
};
/** Every row this run wrote is $seconds older. */
$later = function (int $seconds) use ($db, $range) {
	$db->prepare("UPDATE rql_request_logs SET rql_create_time = rql_create_time - (? || ' seconds')::interval WHERE rql_ip_address LIKE ?")
		->execute(array($seconds, $range . '%'));
};
$rows = function () use ($db, $range): int {
	$q = $db->prepare('SELECT COUNT(*) FROM rql_request_logs WHERE rql_ip_address LIKE ?');
	$q->execute(array($range . '%'));
	return (int)$q->fetchColumn();
};

/** An account with an authenticator app. */
$holder = function (string $tag): User {
	$u = make_user('Sfl' . $tag);
	$u->set('usr_2fa_cadence', 'every_login');
	$u->enable_totp(SFL_SECRET);
	return new User($u->key, TRUE);
};
/** The code the app shows; $u may be given it again. */
$right = function (User $u) use ($db): string {
	$db->prepare('UPDATE usr_users SET usr_totp_last_used_step = NULL WHERE usr_user_id = ?')->execute(array((int)$u->key));
	return \OTPHP\TOTP::createFromSecret(SFL_SECRET)->at(time());
};
/** Six digits the app shows neither now nor in the minutes around it. */
$wrong = function (): string {
	$totp = \OTPHP\TOTP::createFromSecret(SFL_SECRET);
	$near = array();
	for ($step = -4; $step <= 4; $step++) { $near[] = $totp->at(time() + 30 * $step); }
	do { $code = sprintf('%06d', random_int(0, 999999)); } while (in_array($code, $near, true));
	return $code;
};
$signed_in = function (User $u) use ($session, &$session_ids) {
	$_SESSION = array();
	$session->store_session_variables($u);
	$session_ids[] = session_id();
};

// ── the doors: each answers 'ok', or what the page says ──────────────────────

$doors = array(
	'sign-in' => function (User $u, string $code) use (&$session_ids): string {
		$_SESSION = array('totp_pending_user_id' => (int)$u->key, 'totp_pending_expires' => time() + 600, 'totp_pending_generation' => (int)$u->get('usr_session_generation'));
		$r = harness_call_logic('logic/verify_totp_logic.php', 'verify_totp_logic', array('totp_code' => $code));
		$session_ids[] = session_id();
		return !empty($_SESSION['loggedin']) && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$u->key ? 'ok' : (string)$r->error;
	},
	'app sign-in' => function (User $u, string $code) use ($db): string {
		$r = ApiAuth::attemptLogin($u->get('usr_email'), 'TestPassword_' . substr((string)$u->get('usr_last_name'), 4), 'limits test', $code);
		if ($r['ok']) {
			harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$r['api_key']->key);
		}
		return $r['ok'] ? 'ok' : (string)($r['reason'] ?? 'password');
	},
	'confirmation' => function (User $u, string $code) use ($signed_in, $db): string {
		$signed_in($u);
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
		$r = harness_call_logic('logic/verify_stepup_logic.php', 'verify_stepup_logic', array('totp_code' => $code, 'return' => '/profile/security'));
		return $r->redirect === '/profile/security' ? 'ok' : (string)($r->error ?? $r->data['error'] ?? '');
	},
	'turning it off' => function (User $u, string $code) use ($signed_in, $session): string {
		$signed_in($u);
		// It clears the trusted-device cookie, and this script has printed already.
		set_error_handler(function ($no, $said) { return strpos($said, 'Cannot modify header information') === 0; }, E_WARNING);
		try {
			harness_call_logic('logic/security_logic.php', 'security_logic', array('action' => 'disable', 'confirm_code' => $code));
		} finally {
			restore_error_handler();
		}
		$said = array_map(function ($m) { return $m->message; }, $session->get_messages('/profile/security'));
		return !(new User($u->key, TRUE))->has_totp_enabled() ? 'ok' : (string)end($said);
	},
	'passkey reset' => function (User $u, string $code): string {
		$_SESSION = array('pwreset_pk_user_id' => (int)$u->key, 'pwreset_pk_used_cred' => 'some-passkey', 'pwreset_pk_expires' => time() + 600);
		$r = harness_call_logic('logic/password_reset_2fa_logic.php', 'password_reset_2fa_logic', array('totp_code' => $code));
		return strpos((string)$r->redirect, '/password-reset-2?act_code=') === 0 ? 'ok' : (string)($r->error ?? $r->data['error'] ?? '');
	},
	'trying the app' => function (User $u, string $code) use ($signed_in): string {
		$signed_in($u);
		$r = harness_call_logic('logic/test_authenticator_logic.php', 'test_authenticator_logic', array('action' => 'test_totp', 'totp_code' => $code));
		return ($r->data['result'] ?? '') === 'match' ? 'ok' : (string)($r->error ?? $r->data['result'] ?? '');
	},
);
harness_defer(function () use ($db) {
	foreach ($GLOBALS['sfl_users'] ?? array() as $uid) {
		$db->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array($uid));
	}
});
$by_code = function (string $name, string $code) {
	$_SESSION = array();
	$r = harness_call_logic('logic/password_reset_totp_logic.php', 'password_reset_totp_logic', array('email' => $name, 'totp_code' => $code));
	return strpos((string)$r->redirect, '/password-reset-2?act_code=') === 0 ? 'ok' : (string)($r->error ?? $r->data['error'] ?? '');
};

// ─────────────────────────────────────────────────────────────────────────────
section('A code is good once, also for two requests at the same moment');

// Two requests at once have both read the account before either writes: two
// copies loaded before the first is asked.
$u = $holder('Once');
$GLOBALS['sfl_users'][] = (int)$u->key;
$code = $right($u);
$one = new User($u->key, TRUE);
$two = new User($u->key, TRUE);
$new_network();
$first = $one->verify_totp($code);
$second = SecondFactorCode::check('sign_in', $two, $code);
check($first === true && $second['ok'] === false, 'the same six digits sign in one of the two', json_encode(array($first, $second)));
check($second['reason'] === 'used', 'and the other is told the code was just used', (string)$second['reason']);
$codes = $u->generate_backup_codes();
$one = new User($u->key, TRUE);
$two = new User($u->key, TRUE);
$three = new User($u->key, TRUE);
$one->set('usr_first_name', 'Unsaved');
check($one->verify_backup_code($codes[3]) === true && $two->verify_backup_code($codes[3]) === false, 'the same backup code signs in one of the two');
check($three->verify_backup_code($codes[4]) === true, 'another backup code from a third copy is good');
$left = json_decode((string)(new User($u->key, TRUE))->get('usr_totp_backup_codes'), true);
check(is_array($left) && count($left) === 8, 'two codes are gone and eight are left: no copy put a spent one back', json_encode(is_array($left) ? count($left) : $left));
check((new User($u->key, TRUE))->get('usr_first_name') !== 'Unsaved', 'and spending a code saves nothing else the caller had set');
$fresh = new User($u->key, TRUE);
check(!$fresh->verify_backup_code($codes[3]) && !$fresh->verify_backup_code($codes[4]) && $fresh->verify_backup_code($codes[0]), 'a spent one is refused later, one of the eight is good');

// ─────────────────────────────────────────────────────────────────────────────
section('Ten wrong codes an account, from however many networks');

// Doors that share a count are taken in turn. 'reads' is what the last of the
// ten says: still about the code, so ten are really allowed.
$limited = SecondFactorCode::ACCOUNT_LIMITED;
$cases = array(
	array('doors' => array('sign-in', 'app sign-in'), 'limited' => array('app sign-in' => 'second_factor_limited_account')),
	array('doors' => array('confirmation', 'turning it off'), 'limited' => array()),
	array('doors' => array('passkey reset'), 'limited' => array()),
	array('doors' => array('trying the app'), 'limited' => array()),
);
$bystander = $holder('Bystander');
$GLOBALS['sfl_users'][] = (int)$bystander->key;
foreach ($cases as $n => $case) {
	$names = implode(' and ', $case['doors']);
	$u = $holder('Case' . $n);
	$GLOBALS['sfl_users'][] = (int)$u->key;
	$backup = $u->generate_backup_codes()[0];
	$last = '';
	for ($i = 0; $i < 10; $i++) {
		$new_network();
		$last = $doors[$case['doors'][$i % count($case['doors'])]]($u, $wrong());
	}
	check(!in_array($last, array('ok', '', $limited, 'second_factor_limited_account'), true), "$names: the tenth wrong code is still answered about the code", $last);
	foreach ($case['doors'] as $name) {
		$new_network();
		$got = $doors[$name]($u, $right($u));
		check($got === ($case['limited'][$name] ?? $limited), "$name: after them the right code is refused, from a network that never tried", $got);
	}
	$new_network();
	$got = $doors[$case['doors'][0]]($u, $backup);
	check($got !== 'ok' && (new User($u->key, TRUE))->verify_backup_code($backup), "$names: a backup code is refused too, and not used up", $got);
	$new_network();
	$got = $doors[$case['doors'][0]]($bystander, $right($bystander));
	check($got === 'ok', "$names: another account is not held up", $got);
	$later(901);
	$new_network();
	$got = $doors[$case['doors'][0]]($u, $right($u));
	check($got === 'ok', "$names: fifteen minutes later the right code is taken", $got);
}

// ─────────────────────────────────────────────────────────────────────────────
section('What is counted');

$u = $holder('Counted');
$GLOBALS['sfl_users'][] = (int)$u->key;
$new_network();
$before = $rows();
$got = $doors['turning it off']($u, '');
check(strpos($got, 'Please confirm') === 0 && $rows() === $before, 'an empty box on the Security page is no guess', $got);
for ($i = 0; $i < 12; $i++) {
	$new_network();
	$got = $doors['confirmation']($u, $right($u));
}
$new_network();
check($got === 'ok' && $doors['turning it off']($u, $right($u)) === 'ok', 'twelve right codes use up nothing, and the app can be turned off', $got);
$q = $db->prepare("SELECT rql_feature || ' ' || rql_action || ' ' || rql_was_success::text FROM rql_request_logs WHERE rql_usr_user_id = ? AND rql_ip_address LIKE ? ORDER BY rql_request_log_id DESC LIMIT 1");
$q->execute(array((int)$u->key, $range . '%'));
check(($last = (string)$q->fetchColumn()) === 'stepup totp_disable true', 'which is logged under the confirmation\'s count', $last);

$u = $holder('OneNetwork');
$GLOBALS['sfl_users'][] = (int)$u->key;
$new_network();
for ($i = 0; $i < 5; $i++) { $doors['turning it off']($u, $wrong()); }
$got = $doors['turning it off']($u, $right($u));
check(strpos($got, 'Too many attempts') === 0 && (new User($u->key, TRUE))->has_totp_enabled(), 'five wrong codes from one network stop that network from turning the app off', $got);

// ─────────────────────────────────────────────────────────────────────────────
section('The reset that takes a code and no password');

$_SESSION = array();   // nobody is signed in: the fixtures below are made as the system
$victim = $holder('Victim');
$GLOBALS['sfl_users'][] = (int)$victim->key;
$victim->set('usr_username', 'sfl' . bin2hex(random_bytes(5)));
$victim->save();
$sealed = vault_fixture_vault('SfLimitSealed')['user'];
$GLOBALS['sfl_users'][] = (int)$sealed->key;
$sealed->enable_totp(SFL_SECRET);
$sealed = new User($sealed->key, TRUE);
$sealed_backup = $sealed->generate_backup_codes()[0];
$nobody = harness_fixture_email('sf-limit-nobody');
$names = array('somebody' => (string)$victim->get('usr_email'), 'nobody' => $nobody, 'a vault holder' => (string)$sealed->get('usr_email'));

$new_network();
$got = $by_code($names['a vault holder'], $sealed_backup);
check($got !== 'ok' && (new User($sealed->key, TRUE))->verify_backup_code($sealed_backup), 'a vault holder\'s backup code is refused and not used up', $got);
$later(86401);

$answers = array();
foreach ($names as $who => $name) {
	for ($i = 0; $i < 12; $i++) {
		$new_network();
		// Any capitals: the name is counted, not the way it was typed.
		$answers[$who][] = $by_code($i % 2 ? strtoupper($name) : $name, $wrong());
	}
}
check(count(array_unique(array_slice($answers['somebody'], 0, 10))) === 1 && strpos($answers['somebody'][0], 'was not recognized') !== false,
	'ten wrong codes get the one answer', json_encode(array_unique($answers['somebody'])));
check($answers['somebody'][10] === $answers['somebody'][11] && strpos($answers['somebody'][10], 'Too many wrong codes for that email or username.') === 0,
	'the eleventh is told to wait a day', $answers['somebody'][10]);
check($answers['nobody'] === $answers['somebody'], 'a name nobody has gets the same twelve answers', json_encode(array_unique($answers['nobody'])));
check($answers['a vault holder'] === $answers['somebody'], 'so does a vault holder\'s', json_encode(array_unique($answers['a vault holder'])));

$new_network();
check($by_code($names['somebody'], $right($victim)) !== 'ok', 'the right code is refused as well');
$new_network();
$by_username = $by_code((string)$victim->get('usr_username'), $right($victim));
check($by_username === $answers['somebody'][0], 'also by the account\'s username, in the words an unknown name gets', $by_username);
for ($i = 0; $i < 10; $i++) { $new_network(); $by_username = $by_code((string)$victim->get('usr_username'), $wrong()); }
check($by_username === $answers['somebody'][10], 'and that name fills up like any other', $by_username);

$new_network();
$got = $doors['passkey reset']($victim, $right($victim));
check($got === 'ok', 'a stranger filling that count does not hold up the owner\'s passkey reset', $got);
$new_network();
$got = $doors['sign-in']($victim, $right($victim));
check($got === 'ok', 'nor their sign-in', $got);
$_SESSION = array();
$new_network();
$r = harness_call_logic('logic/password_reset_1_logic.php', 'password_reset_1_logic', array('email' => $names['somebody']));
check($r->error === null, 'nor the mailed reset', (string)$r->error);

$later(82800);
$new_network();
check($by_code($names['somebody'], $right($victim)) !== 'ok', 'after 23 hours it is still closed');
$later(3700);
$new_network();
$got = $by_code($names['somebody'], $right($victim));
check($got === 'ok', 'after a day it is open again', $got);

// ─────────────────────────────────────────────────────────────────────────────
section('No page checks a code by itself');

$root = PathHelper::getIncludePath('');
$by_itself = array();
foreach (array('adm', 'ajax', 'api', 'includes', 'logic', 'plugins', 'theme', 'utils', 'views') as $dir) {
	foreach (tree_walk($root . $dir) as $file) {
		if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
		if (preg_match('/->verify_(totp|backup_code)\(/', (string)file_get_contents($file->getPathname()))) {
			$by_itself[] = substr($file->getPathname(), strlen($root));
		}
	}
}
check($by_itself === array('includes/SecondFactorCode.php'), 'only SecondFactorCode asks an account whether a code is right', implode(', ', $by_itself));

$_SESSION = array();
harness_finish();
