<?php
/** @joinery-test
 * name: account_password_reset
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Password reset and activation codes — the bearer tokens that hand out account
 * access without a password.
 *
 * A reset code IS the account for as long as it is valid, so the properties that
 * matter are the boring ones: it expires, it works once, it cannot be guessed,
 * it belongs to exactly one account, and consuming it kills it everywhere — not
 * merely on the one code path that remembered to check.
 *
 * That last property is the reason this suite exists. Validity is expressed in
 * three lookups: checkTempCode filters act_delete_time, while getIdFromTempCode and
 * getTempCodeInfo resolve a code for callers that grant real access
 * (Activation::ActivateUser, reached straight from login_logic). Any lookup that
 * ignores act_delete_time turns a spent code back into a live one for the remainder
 * of its lifetime, so the replay checks below exercise the resolvers directly
 * rather than trusting one flow's ordering to save the others.
 *
 * Sections: code issue properties; expiry; single-use across all three lookups;
 * ownership; the reset completion flow; the credential-event consequences a
 * completed reset must trigger; which open links a new password, a new address
 * or a new request ends; the two fields of the change-password form; and which
 * resets confirm the account's address (only one whose code was mailed to it).
 *
 * Run: php tests/account_security/password_reset_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/mail_capture.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));

if (session_id() === '') @session_start();

harness_set_setting_mem('email_dry_run', '1');
// Sign-ups are closed for the whole suite: resetting a password is not
// registering, and a site that takes no sign-ups still lets its members reset.
harness_set_setting_mem('register_active', '0');

// Reset flows are rate limited per IP; pin a documentation address so the suite
// never consumes a real client's budget.
$_SERVER['REMOTE_ADDR'] = '192.0.2.60';
harness_defer(function () {
	try {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("DELETE FROM rql_request_logs WHERE rql_ip_address LIKE '192.0.2.6%'");
		$q->execute();
	} catch (\Throwable $e) {
		echo "  WARNING: could not clean reset request logs: " . $e->getMessage() . "\n";
	}
});

/** Mint a password reset code for $user and register it for teardown. */
function pr_code($user, $interval = '30 days') {
	$code = Activation::getTempCode($user->key, $interval, Activation::PASSWORD_RESET);
	harness_defer(function () use ($code) {
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare("DELETE FROM act_activation_codes WHERE act_code = ?");
			$q->execute(array(hash('sha256', $code)));
		} catch (\Throwable $e) {
			echo "  WARNING: could not delete activation code: " . $e->getMessage() . "\n";
		}
	});
	return $code;
}

$user = make_user('ResetOwner');
$other = make_user('ResetOther');

// ---------------------------------------------------------------------------
section('Code issue properties');

$code = pr_code($user);

check(is_string($code) && $code !== '', 'a code is issued');
check(strlen($code) >= 12, 'the code is at least 12 characters',
	'length: ' . strlen($code));
check(preg_match('/^[A-Za-z0-9]+$/', $code) === 1,
	'the code is alphanumeric (URL-safe in an emailed link)',
	'code shape: ' . preg_replace('/[A-Za-z0-9]/', 'x', $code));

// Codes must not be predictable from each other: a run of issues has to be
// distinct, or one user's link narrows the search for another's.
$batch = array();
for ($i = 0; $i < 25; $i++) { $batch[] = strtolower(pr_code($user)); }
check(count(array_unique($batch)) === count($batch),
	'25 consecutively issued codes are all distinct',
	'unique: ' . count(array_unique($batch)) . '/' . count($batch));

check(Activation::getIdFromTempCode($code, Activation::PASSWORD_RESET) == $user->key,
	'a fresh code resolves to the account it was issued for');
check(Activation::checkTempCode($code, Activation::PASSWORD_RESET),
	'a fresh code passes the validity check');

// Codes are stored and compared lowercased, so a link mangled to upper case by
// a mail client still works.
check(Activation::checkTempCode(strtoupper($code), Activation::PASSWORD_RESET),
	'code matching is case-insensitive');

// ---------------------------------------------------------------------------
section('Expiry');

$expired = pr_code($user, '30 days');
$db = DbConnector::get_instance()->get_db_link();
$q = $db->prepare("UPDATE act_activation_codes SET act_expires_time = NOW() - INTERVAL '1 minute'
	WHERE act_activation_code_id = ?");
$q->execute(array(Activation::codeRowId($expired, Activation::PASSWORD_RESET)));

check(!Activation::checkTempCode($expired, Activation::PASSWORD_RESET),
	'an expired code fails the validity check');
check(Activation::getIdFromTempCode($expired, Activation::PASSWORD_RESET) === FALSE,
	'an expired code resolves to nothing');
check(Activation::getTempCodeInfo($expired, Activation::PASSWORD_RESET) === FALSE,
	'an expired code returns no record');
check(Activation::ActivateUser($expired, NULL, 'password_reset') === FALSE,
	'an expired code cannot activate an account');

// ---------------------------------------------------------------------------
section('Single use — every lookup, not just the guarded one');

$spent = pr_code($user);
check(Activation::checkTempCode($spent, Activation::PASSWORD_RESET),
	'the code is valid before being consumed');

Activation::deleteTempCode($spent);

check(!Activation::checkTempCode($spent, Activation::PASSWORD_RESET),
	'a consumed code fails the validity check');
check(Activation::getIdFromTempCode($spent, Activation::PASSWORD_RESET) === FALSE,
	'a consumed code resolves to nothing (replay through getIdFromTempCode)',
	'returned: ' . var_export(Activation::getIdFromTempCode($spent, Activation::PASSWORD_RESET), true));
check(Activation::getTempCodeInfo($spent, Activation::PASSWORD_RESET) === FALSE,
	'a consumed code returns no record (replay through getTempCodeInfo)');

// The path that matters: ActivateUser resolves through getIdFromTempCode and is
// reached straight from login_logic with no prior checkTempCode. For an account
// with no password set, that flow SIGNS THE VISITOR IN. A spent code reaching it
// is account takeover from an old email, so this is the load-bearing check.
check(Activation::ActivateUser($spent, NULL, 'password_reset') === FALSE,
	'a consumed code cannot activate an account (replay through ActivateUser)',
	'returned: ' . var_export(Activation::ActivateUser($spent, NULL, 'password_reset'), true));

// And through the front door it is reached by.
$passwordless = make_user('ResetPasswordless');
$passwordless->set('usr_password', '');
$passwordless->set('usr_is_activated', FALSE);
$passwordless->save();

$pw_code = pr_code($passwordless);
Activation::deleteTempCode($pw_code);

$_SESSION = array();
$res = harness_call_logic('logic/verify_email_logic.php', 'verify_email_logic',
	array('act_code' => $pw_code), 'POST');
check(empty($_SESSION['loggedin']) && empty($_SESSION['usr_user_id']),
	'a consumed activation code replayed at the Verify button does not sign anyone in',
	'session user: ' . var_export($_SESSION['usr_user_id'] ?? null, true));
check($res->redirect !== '/password-set',
	'a consumed activation code does not reach the set-a-password screen',
	'redirect: ' . var_export($res->redirect, true));

// ---------------------------------------------------------------------------
section('Ownership');

$owned = pr_code($user);

check(Activation::getIdFromTempCode($owned, Activation::PASSWORD_RESET) == $user->key,
	'a code resolves to its own account');
check(Activation::ActivateUser($owned, $other->key, 'password_reset') === FALSE,
	'a code cannot be redeemed against a different account');
check(Activation::checkTempCode($owned, Activation::PASSWORD_RESET),
	'the failed cross-account attempt leaves the code intact for its owner');

// Purpose is part of identity: an email-verification code must not act as a
// recovery or email-change code.
check(!Activation::checkTempCode($owned, Activation::EMAIL_CHANGE),
	'a code issued for one purpose does not validate for another');
check(Activation::getIdFromTempCode($owned, Activation::RECOVERY_VERIFY) === FALSE,
	'a code issued for one purpose does not resolve under another');

// A code nobody issued resolves to nobody.
check(Activation::getIdFromTempCode('nosuchcode123456', Activation::PASSWORD_RESET) === FALSE,
	'an unissued code resolves to nothing');
check(!Activation::checkTempCode('', Activation::PASSWORD_RESET),
	'an empty code is not valid');

// ---------------------------------------------------------------------------
section('Reset completion');

$resetter = make_user('ResetComplete');
$resetter->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
// An owner who lost the one-time password a new site hands out resets by email.
$resetter->set('usr_force_password_change', true);
$resetter->save();
$old_hash = $resetter->get('usr_password');

$reset_code = pr_code($resetter);
$new_password = 'BrandNew_Passw0rd';

$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $reset_code,
	'usr_password'       => $new_password,
	'usr_password_again' => $new_password,
), 'POST');

check($res->error === null, 'the reset completes',
	'error: ' . var_export($res->error, true));

$resetter->load();
check($resetter->check_password($new_password), 'the new password verifies');
check((string)$resetter->get('usr_password') !== (string)$old_hash,
	'the stored hash changed');
check(!$resetter->check_password('TestPassword_ResetComplete'),
	'the previous password no longer works');
check(!$resetter->get('usr_force_password_change'),
	'a password chosen by reset is not asked for again at sign-in');

// Single use, through the flow rather than the resolver.
check(!Activation::checkTempCode($reset_code, Activation::PASSWORD_RESET),
	'completing a reset consumes the code');

$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $reset_code,
	'usr_password'       => 'SecondTry_Passw0rd',
	'usr_password_again' => 'SecondTry_Passw0rd',
), 'POST');
check($res->error !== null, 'the same reset code cannot be used twice',
	'error: ' . var_export($res->error, true));
$resetter->load();
check($resetter->check_password($new_password),
	'the replayed attempt did not change the password again');

// Mismatched confirmation must not touch the account.
$mismatch_code = pr_code($resetter);
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $mismatch_code,
	'usr_password'       => 'Mismatch_Passw0rd_A',
	'usr_password_again' => 'Mismatch_Passw0rd_B',
), 'POST');
check($res->error !== null && stripos((string)$res->error, 'did not match') !== false,
	'mismatched password fields are refused',
	'error: ' . var_export($res->error, true));
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $mismatch_code,
	'usr_password'       => '10000000',
	'usr_password_again' => '1e7',
), 'POST');
check($res->error !== null && stripos((string)$res->error, 'did not match') !== false,
	'and so are two that are the same number written two ways',
	'error: ' . var_export($res->error, true));
$resetter->load();
check($resetter->check_password($new_password),
	'a refused reset leaves the existing password in place');
check(Activation::checkTempCode($mismatch_code, Activation::PASSWORD_RESET),
	'a refused reset does not burn the code');

// A signup verification link sets no password, and is not spent trying.
$signup_code = Activation::getTempCode($resetter->key, '30 days', Activation::EMAIL_VERIFY);
harness_defer(function () use ($signup_code) {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM act_activation_codes WHERE act_code = ?')->execute(array(hash('sha256', $signup_code)));
});
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $signup_code,
	'usr_password'       => 'Signup_Link_Passw0rd',
	'usr_password_again' => 'Signup_Link_Passw0rd',
), 'POST');
$resetter->load();
check($res->error !== null && $resetter->check_password($new_password), 'a signup verification code does not set a password',
	'error: ' . var_export($res->error, true));
check(Activation::checkTempCode($signup_code, Activation::EMAIL_VERIFY), 'and it still verifies the address');

// An account with recovery disabled cannot be reset by this path at all.
$disabled = make_user('ResetDisabled');
$disabled->set('usr_password_recovery_disabled', TRUE);
$disabled->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
$disabled->save();
$disabled_code = pr_code($disabled);
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $disabled_code,
	'usr_password'       => 'Blocked_Passw0rd',
	'usr_password_again' => 'Blocked_Passw0rd',
), 'POST');
check($res->error !== null, 'an account with recovery disabled cannot be reset',
	'error: ' . var_export($res->error, true));
$disabled->load();
check(!$disabled->check_password('Blocked_Passw0rd'),
	'the recovery-disabled account keeps its password');

// ---------------------------------------------------------------------------
section('The code is in the mail and nowhere else');

$held = make_user('CodeHeld');
$mails = harness_captured_mail(function () use ($held) { Activation::email_forgotpw_send(new User($held->key, TRUE)); });
$mailed = (string)($mails[0]['vars']['act_code'] ?? '');
harness_defer(function () use ($held) {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array((int)$held->key));
});
$kept = function () use ($held): string {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT act_code FROM act_activation_codes WHERE act_usr_user_id = ? ORDER BY act_activation_code_id DESC LIMIT 1');
	$q->execute(array((int)$held->key));
	return (string)$q->fetchColumn();
};
check(preg_match('/^[0-9a-f]{32}$/', $mailed) === 1 && Activation::checkTempCode($mailed, Activation::PASSWORD_RESET), 'the mail\'s code opens the reset', (string)strlen($mailed));
check($kept() !== $mailed && !Activation::checkTempCode($kept(), Activation::PASSWORD_RESET), 'what the table holds is another thing, and opens nothing');
check(Activation::checkTempCode(strtoupper($mailed), Activation::PASSWORD_RESET), 'capitals count the same');

// A code of the time before, kept as it was mailed: the migration turns it, once.
$migrations = array();
require(PathHelper::getIncludePath('migrations/migrations.php'));
$turn = current(array_filter($migrations, function ($m) { return strpos((string)$m['migration_sql'], 'UPDATE act_activation_codes SET act_code = encode(') === 0; }));
$db = DbConnector::get_instance()->get_db_link();
$db->prepare('UPDATE act_activation_codes SET act_code = ? WHERE act_usr_user_id = ?')->execute(array('a1b2c3d4e5f6', (int)$held->key));
check(!Activation::checkTempCode('a1b2c3d4e5f6', Activation::PASSWORD_RESET), 'a code kept readable opens nothing by itself');
foreach (array('turned', 'turned twice') as $time) {
	$db->prepare(str_replace('WHERE length', 'WHERE act_usr_user_id = ' . (int)$held->key . ' AND length', (string)$turn['migration_sql']))->execute();
	check(Activation::checkTempCode('A1b2c3d4e5f6', Activation::PASSWORD_RESET) && strlen($kept()) === 64, "$time by the migration, the mailed link opens", $kept());
}

// ---------------------------------------------------------------------------
section('A new password or address ends the links mailed before it');

/** An account with one open link of each kind, and whether each still opens. */
$linked = function (string $tag) {
	$u = make_user('Links' . $tag);
	$codes = array(
		'change'  => Activation::getTempCode($u->key, '30 days', Activation::EMAIL_CHANGE, NULL, 'harness-' . strtolower($tag) . '-' . bin2hex(random_bytes(4)) . '@example.com'),
		'reset'   => pr_code($u),
		'recovery' => Activation::getTempCode($u->key, '2 days', Activation::RECOVERY_VERIFY, NULL, 'harness-rec-' . bin2hex(random_bytes(4)) . '@example.com'),
		'site'    => Activation::getTempCode($u->key, '10 minutes', Activation::SITE_CONNECT),
		'signup'  => Activation::getTempCode($u->key, '30 days', Activation::EMAIL_VERIFY),
	);
	harness_defer(function () use ($u) {
		DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array((int)$u->key));
	});
	return array(new User($u->key, TRUE), $codes);
};
$open = function (array $codes): string {
	return ($codes['change'] && Activation::checkTempCode($codes['change'], Activation::EMAIL_CHANGE) ? 'change ' : '')
		. (Activation::checkTempCode($codes['reset'], Activation::PASSWORD_RESET) ? 'reset ' : '')
		. (Activation::checkTempCode($codes['recovery'], Activation::RECOVERY_VERIFY) ? 'recovery ' : '')
		. (Activation::checkTempCode($codes['site'], Activation::SITE_CONNECT) ? 'site ' : '')
		. (Activation::checkTempCode($codes['signup'], Activation::EMAIL_VERIFY) ? 'signup' : '');
};

list($u, $codes) = $linked('Edit');
check($open($codes) === 'change reset recovery site signup', 'the five open', $open($codes));
$_SESSION['usr_user_id'] = (int)$u->key;
$_SESSION['permission'] = 0;
$_SESSION['loggedin'] = 1;
$edit = function (array $fields) {
	return harness_call_logic('logic/password_edit_logic.php', 'password_edit_logic', $fields, 'POST');
};
$res = $edit(array('usr_old_password' => 'TestPassword_LinksEdit', 'usr_password' => 'Typed_Passw0rd_A', 'usr_password_again' => 'Typed_Passw0rd_B'));
$u = new User($u->key, TRUE);
check($res->error !== null && stripos((string)$res->error, 'did not match') !== false && $u->check_password('TestPassword_LinksEdit'),
	'two new passwords that differ change nothing', var_export($res->error, true));
check($open($codes) === 'change reset recovery site signup', 'and end no link', $open($codes));
$res = $edit(array('usr_old_password' => 'TestPassword_LinksEdit', 'usr_password' => 'Typed_Passw0rd_A', 'usr_password_again' => 'Typed_Passw0rd_A'));
$u = new User($u->key, TRUE);
check($res->error === null && $u->check_password('Typed_Passw0rd_A'), 'two that match change it', var_export($res->error, true));
check($open($codes) === 'signup', 'and end the open email change, password reset, recovery address and site connection', $open($codes));
unset($_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['loggedin']);

ob_start();
$writer = new FormWriterV2HTML5('form1');
$writer->begin_form();
password_edit_logic_form($writer, $u);
$writer->end_form();
$html = (string)ob_get_clean();
check(strpos($html, 'at least 8 characters') !== false && strpos($html, 'at least 5') === false, 'the form names the length that is asked for');
check(preg_match('/equalTo[^}]*usr_password/', $html) === 1, 'and compares the two fields as they are typed');

// The page an account without a password sets its first one on.
$none = make_user('SetFirst');
DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_password = NULL WHERE usr_user_id = ?')->execute(array((int)$none->key));
$_SESSION['usr_user_id'] = (int)$none->key;
$_SESSION['permission'] = 0;
$_SESSION['loggedin'] = 1;
$set_page = function (): string {
	$_SERVER['REQUEST_URI'] = '/password-set';
	$params = array();
	ob_start();
	include(PathHelper::getIncludePath('views/password-set.php'));
	return (string)ob_get_clean();
};
$html = $set_page();
check(strpos($html, 'Must be at least ' . User::PASSWORD_MIN_LENGTH . ' characters.') !== false, 'the Set a Password page names the length that is asked for',
	preg_match('/Must be at least[^<]*/', $html, $m) ? $m[0] : 'nothing');
$set = function (string $password) {
	return harness_call_logic('logic/password_set_logic.php', 'password_set_logic', array('usr_password' => $password, 'usr_password_again' => $password, 'accept_terms' => '1'));
};
$short = str_repeat('a', User::PASSWORD_MIN_LENGTH - 1);
$said = '';
try { $set($short); } catch (DisplayableUserException $e) { $said = $e->getMessage(); }
check($said === 'Your password must be at least ' . User::PASSWORD_MIN_LENGTH . ' characters' && (new User($none->key, TRUE))->get('usr_password') === null,
	'one character fewer is refused, naming the same number', $said);
$res = $set($short . 'a');
check(($res->data['message_title'] ?? '') === 'Password set' && (new User($none->key, TRUE))->check_password($short . 'a'),
	'that many are taken, and the box says the password is set', json_encode(array($res->error, $res->data['message_title'] ?? null)));
unset($_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['loggedin'], $_SESSION['terms_accepted']);

list($u, $codes) = $linked('Reset');
$other_reset = pr_code($u);
$u->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
$u->save();
check($open($codes) === 'change reset recovery site signup', 'a save that touches neither leaves them', $open($codes));
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code' => $other_reset, 'usr_password' => 'Reset_Passw0rd', 'usr_password_again' => 'Reset_Passw0rd'), 'POST');
check($res->error === null && $open($codes) === 'signup', 'a completed reset ends the other reset link, the email change, the recovery address asked for and the site connection',
	var_export($res->error, true) . ' ' . $open($codes));

list($u, $codes) = $linked('First');
DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_password = NULL WHERE usr_user_id = ?')->execute(array((int)$u->key));
$u = new User($u->key, TRUE);
$u->set('usr_password', User::GeneratePassword('First_Passw0rd'));
$u->save();
check($open($codes) === 'signup', 'so does a first password on an account that had none', $open($codes));

list($u, $codes) = $linked('Rehash');
$before = (string)$u->get('usr_password');
User::$allow_test_rehash = true;
$signed_in = $u->check_password('TestPassword_LinksRehash');
User::$allow_test_rehash = false;
$u = new User($u->key, TRUE);
check($signed_in && (string)$u->get('usr_password') !== $before && $open($codes) === 'change reset recovery site signup',
	'the silent rehash at sign-in is no new password: the links still open', $open($codes));

list($u, $codes) = $linked('Asked');
$mails = harness_captured_mail(function () use ($u) { Activation::email_change_send($u->key, 'harness-second-' . bin2hex(random_bytes(4)) . '@example.com'); });
$second = (string)($mails[0]['vars']['act_code'] ?? '');
check(Activation::checkTempCode($second, Activation::EMAIL_CHANGE) && !Activation::checkTempCode($codes['change'], Activation::EMAIL_CHANGE),
	'a new email change request ends the one before it', count($mails) . ' mails');
$codes['change'] = Activation::getTempCode($u->key, '30 days', Activation::EMAIL_CHANGE, NULL, 'harness-third-' . bin2hex(random_bytes(4)) . '@example.com');
$changed = SystemBase::rule_checked_write(function () use ($second) { return Activation::ChangeEmailUser($second); });
check($changed && strpos((string)$changed->get('usr_email'), 'harness-second-') === 0 && $open($codes) === '',
	'a completed change ends every other link', $open($codes));

list($u, $codes) = $linked('Same');
$same = Activation::getTempCode($u->key, '30 days', Activation::EMAIL_CHANGE, NULL, strtolower((string)$u->get('usr_email')));
SystemBase::rule_checked_write(function () use ($same) { return Activation::ChangeEmailUser($same); });
check($open($codes) === 'signup' && !Activation::checkTempCode($same, Activation::EMAIL_CHANGE), 'also when the address is the one the account has', $open($codes));

list($u, $codes) = $linked('Moved');
$u->set('usr_email', 'harness-moved-' . bin2hex(random_bytes(4)) . '@example.com');
$u->save();
check($open($codes) === '', 'an address staff change ends them all: a signup link mailed to the old one would confirm the new', $open($codes));

list($u, $codes) = $linked('Recovery');
$u->set('usr_recovery_email', 'harness-out-' . bin2hex(random_bytes(4)) . '@example.com');
$u->save();
check($open($codes) === 'change recovery site signup', 'a new recovery address ends an open reset, and only that', $open($codes));
$codes['reset'] = pr_code($u);
$u = new User($u->key, TRUE);
$u->set('usr_recovery_email_verified_time', gmdate('Y-m-d H:i:s'));
$u->save();
check($open($codes) === 'change reset recovery site signup', 'confirming it ends none', $open($codes));
$u = new User($u->key, TRUE);
$u->set('usr_recovery_email', strtoupper((string)$u->get('usr_recovery_email')));
$u->save();
check((new User($u->key, TRUE))->has_verified_recovery_email(), 'the same address in other letters stays confirmed');
$codes['reset'] = pr_code($u);
$u = new User($u->key, TRUE);
$u->set('usr_recovery_email', 'harness-other-' . bin2hex(random_bytes(4)) . '@example.com');
$u->save();
$stored = new User($u->key, TRUE);
check(!$stored->has_verified_recovery_email() && $stored->recovery_email() === '',
	'another address is not confirmed by the old one\'s mark, so no reset goes there', (string)$stored->get('usr_recovery_email_verified_time'));
$u = new User($u->key, TRUE);
$u->set('usr_recovery_email', 'harness-both-' . bin2hex(random_bytes(4)) . '@example.com');
$u->set('usr_recovery_email_verified_time', gmdate('Y-m-d H:i:s'));
$u->save();
check((new User($u->key, TRUE))->has_verified_recovery_email(), 'a save that says the new address was confirmed is believed');
$codes['reset'] = pr_code($u);
$u->set('usr_recovery_email', NULL);
$u->save();
check($open($codes) === 'change recovery site signup', 'giving it up ends the reset that may have gone there', $open($codes));

// ---------------------------------------------------------------------------
section('A reset confirms the address only when its code was mailed there');

$_SERVER['REMOTE_ADDR'] = '192.0.2.64';
/** An account whose address was never confirmed; its codes go with the suite. */
$unconfirmed = function (string $tag, array $fields = array()): User {
	$u = make_user($tag);
	foreach ($fields + array('usr_is_activated' => false, 'usr_email_is_verified' => false, 'usr_terms_accepted_time' => gmdate('Y-m-d H:i:s')) as $field => $value) {
		$u->set($field, $value);
	}
	$u->save();
	harness_defer(function () use ($u) {
		DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array((int)$u->key));
	});
	return new User($u->key, TRUE);
};
/** Set $password with the code in $link (a reset page's address, or a bare code): how the account stands after it. */
$finish = function (User $u, string $link, string $password): string {
	$code = strpos($link, 'act_code=') === false ? $link : substr($link, strpos($link, 'act_code=') + 9);
	$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
		'act_code' => $code, 'usr_password' => $password, 'usr_password_again' => $password), 'POST');
	$after = new User($u->key, TRUE);
	return ($res->error === null && $after->check_password($password) ? 'reset' : 'refused')
		. ($after->get('usr_email_is_verified') ? ', confirmed' : ', not confirmed')
		. ($after->get('usr_is_activated') ? ', activated' : ', not activated');
};

$by_app = $unconfirmed('ResetByApp');
$by_app->enable_totp('JBSWY3DPEHPK3PXP');
$res = harness_call_logic('logic/password_reset_totp_logic.php', 'password_reset_totp_logic', array(
	'email' => $by_app->get('usr_email'), 'totp_code' => \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP')->at(time())), 'POST');
check(strpos((string)$res->redirect, '/password-reset-2?act_code=') === 0, 'an authenticator code opens the reset page', json_encode(array($res->redirect === null, $res->error)));
$got = $finish($by_app, (string)$res->redirect, 'ByApp_Passw0rd');
check($got === 'reset, not confirmed, not activated', 'and the reset leaves an unconfirmed address unconfirmed', $got);

// What a passkey's reset, with or without its second factor, hands the browser.
$by_passkey = $unconfirmed('ResetByPasskey');
$got = $finish($by_passkey, PasswordResetAuthorizers::issueResetUrl($by_passkey), 'ByPasskey_Passw0rd');
check($got === 'reset, not confirmed, not activated', 'so does the link a passkey hands over', $got);

/** The code mailed to each address by one forgotten-password request. */
$mailed = function (User $u): array {
	$codes = array();
	harness_set_setting_mem('email_dry_run', '0');
	EmailSender::$capture = function ($template, $to, $vars) use (&$codes) { $codes[strtolower((string)$to)] = (string)($vars['act_code'] ?? ''); return true; };
	try {
		Activation::email_forgotpw_send($u);
	} finally {
		EmailSender::$capture = null;
		harness_set_setting_mem('email_dry_run', '1');
	}
	return $codes;
};
$by_mail = $unconfirmed('ResetByMail');
$codes = $mailed($by_mail);
check(array_keys($codes) === array(strtolower((string)$by_mail->get('usr_email'))), 'fixture: one mail, to the sign-in address', json_encode(array_keys($codes)));
$got = $finish($by_mail, (string)reset($codes), 'ByMail_Passw0rd');
check($got === 'reset, confirmed, activated', 'the code mailed to the sign-in address confirms it', $got);

$inbox = harness_fixture_email('reset-recovery-' . bin2hex(random_bytes(3)));
$recovering = array('usr_recovery_email' => $inbox, 'usr_recovery_email_verified_time' => gmdate('Y-m-d H:i:s'));
$by_recovery = $unconfirmed('ResetByRecovery', $recovering);
$codes = $mailed($by_recovery);
$at_login = $codes[strtolower((string)$by_recovery->get('usr_email'))] ?? '';
$at_recovery = $codes[strtolower($inbox)] ?? '';
check(count($codes) === 2 && $at_login !== '' && $at_recovery !== '' && $at_login !== $at_recovery, 'with a recovery address, two mails with a code each', json_encode(array_keys($codes)));
$got = $finish($by_recovery, $at_recovery, 'ByRecovery_Passw0rd');
check($got === 'reset, not confirmed, not activated', 'the recovery inbox\'s code sets the password and says nothing of the sign-in address', $got);
check(!Activation::checkTempCode($at_login, Activation::PASSWORD_RESET), 'and using it ends the other one');

$both = $unconfirmed('ResetByEither', array('usr_recovery_email' => harness_fixture_email('reset-recovery-' . bin2hex(random_bytes(3)))) + $recovering);
$codes = $mailed($both);
$at_login = $codes[strtolower((string)$both->get('usr_email'))] ?? '';
$got = $finish($both, $at_login, 'Either_Passw0rd');
check($got === 'reset, confirmed, activated' && count($codes) === 2
	&& count(array_filter($codes, function ($c) { return Activation::checkTempCode($c, Activation::PASSWORD_RESET); })) === 0,
	'the sign-in address\'s own code confirms it, and ends the recovery inbox\'s', $got);

// The address on the code is compared with the one the account has now.
$renamed = $unconfirmed('ResetRenamed');
$old_code = Activation::getTempCode($renamed->key, '1 day', Activation::PASSWORD_RESET, NULL, 'harness-was-' . bin2hex(random_bytes(3)) . '@example.com');
$got = $finish($renamed, $old_code, 'Renamed_Passw0rd');
check($got === 'reset, not confirmed, not activated', 'a code mailed to some other address confirms nothing', $got);

// ---------------------------------------------------------------------------
section('Reset request throttling');

// password_reset_1 counts ALL attempts, not just failures, so a flood of reset
// emails at one address is capped whether or not the addresses exist.
$_SERVER['REMOTE_ADDR'] = '192.0.2.61';
check(RequestLogger::check_attempt_limit('password_reset', 5, 900, null),
	'a fresh address starts inside the reset-request budget');

for ($i = 0; $i < 5; $i++) {
	harness_call_logic('logic/password_reset_1_logic.php', 'password_reset_1_logic',
		array('email' => $user->get('usr_email')), 'POST');
}
check(!RequestLogger::check_attempt_limit('password_reset', 5, 900, null),
	'five reset requests exhaust the budget for that address');

$res = harness_call_logic('logic/password_reset_1_logic.php', 'password_reset_1_logic',
	array('email' => $user->get('usr_email')), 'POST');
check($res->error !== null,
	'a sixth reset request from the same address is refused',
	'error: ' . var_export($res->error, true));

// ---------------------------------------------------------------------------
section('Reset code guessing is limited');

// The form that takes the code counts every code that does not open, so its
// five-tries limit stops a guesser instead of counting nothing.
$_SERVER['REMOTE_ADDR'] = '192.0.2.62';
for ($i = 0; $i < 5; $i++) {
	harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
		'act_code'           => 'guess' . $i . bin2hex(random_bytes(6)),
		'usr_password'       => 'Guessed_Passw0rd',
		'usr_password_again' => 'Guessed_Passw0rd',
	), 'POST');
}
check(!RequestLogger::check_attempt_limit('password_reset_complete', 5, 900, false),
	'five codes that do not open exhaust the budget for that address');

$guessed_code = pr_code($resetter);
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic', array(
	'act_code'           => $guessed_code,
	'usr_password'       => 'Guessed_Passw0rd',
	'usr_password_again' => 'Guessed_Passw0rd',
), 'POST');
check($res->error !== null && stripos((string)$res->error, 'Too many') !== false,
	'a sixth try is refused, even with a code that opens',
	'error: ' . var_export($res->error, true));
$resetter->load();
check(!$resetter->check_password('Guessed_Passw0rd'), 'and it changed no password');

$_SERVER['REMOTE_ADDR'] = '192.0.2.63';
check(RequestLogger::check_attempt_limit('password_reset_complete', 5, 900, false),
	'another address has its own budget');

harness_finish();
