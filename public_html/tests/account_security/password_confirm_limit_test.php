<?php
/** @joinery-test
 * name: password_confirm_limit
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A page that asks a signed-in person for the current password again is no way
 * to guess it (User::confirm_password()).
 *
 *  - changing the password and adding a first passkey share one count: ten
 *    wrong ones an account in fifteen minutes, whatever network they come from;
 *  - then the right one is refused too, untried, and it is over when the
 *    fifteen minutes are;
 *  - another account is untouched, an empty field is no guess, and nothing
 *    typed is written down;
 *  - the count is its own: a full one keeps nobody from signing in or from
 *    proving a second factor.
 *
 * Run: php tests/account_security/password_confirm_limit_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('logic/password_edit_logic.php'));
require_once(PathHelper::getIncludePath('logic/passkey_register_options_logic.php'));

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('password confirmation limit suite', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('passkeys_enabled', '1');

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$range = '2001:db8:' . dechex(random_int(0x1000, 0xffff)) . ':';
harness_defer(function () use ($db, $range) {
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address LIKE ?')->execute(array($range . '%'));
	$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
});
// Every request comes from a network nothing has come from yet.
$from_elsewhere = function () use ($range) {
	static $n = 0;
	$_SERVER['REMOTE_ADDR'] = $range . dechex(++$n) . '::1';
};
$rows = function () use ($db, $range): array {
	$q = $db->prepare('SELECT * FROM rql_request_logs WHERE rql_ip_address LIKE ?');
	$q->execute(array($range . '%'));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};

$limited = 'Too many wrong passwords. Please wait 15 minutes and try again.';
$member = make_user('PwConfirm');
$right = 'TestPassword_PwConfirm';
$as = function (User $u) use ($session) { $session->store_session_variables(new User($u->key, TRUE)); };
$change = function (string $old) use ($from_elsewhere): ?string {
	$from_elsewhere();
	$_POST = array('usr_old_password' => $old, 'usr_password' => 'TestPassword_PwConfirm', 'usr_password_again' => 'TestPassword_PwConfirm');
	try {
		return password_edit_logic($_POST)->error;
	} finally {
		$_POST = array();
	}
};
$enrol = function (string $current) use ($from_elsewhere): array {
	$from_elsewhere();
	$r = passkey_register_options_logic(array('current_password' => $current));
	return array($r->error, !empty($r->data['options']));
};

section('One count for the account, at both pages');
$as($member);
check($change($right) === null, 'the right password changes the password');
check($enrol($right) === array(null, true), 'and starts a first passkey');
check($rows() === array(), 'and neither is counted');
check($change('') === 'Sorry, the old password you typed in was not correct.' && $rows() === array(), 'an empty field is refused and is no guess');
$said = array();
for ($i = 0; $i < 5; $i++) {
	$said[] = $change('wrong-guess-' . $i);
	$said[] = $enrol('wrong-guess-' . $i)[0];
}
check(array_count_values($said) === array('Sorry, the old password you typed in was not correct.' => 5, 'Please confirm your current password to add your first passkey.' => 5),
	'ten wrong ones, five at each, are answered as wrong', json_encode($said));
check($change($right) === $limited, 'after ten, the right password does not change the password');
check($enrol($right) === array($limited, false), 'nor start a passkey');
check(count($rows()) === 10, 'a refused try adds none', (string)count($rows()));
check(strpos(json_encode($rows()), 'wrong-guess') === false, 'and what was typed is written nowhere');

section('Nobody else is held, nor any other door');
$other = make_user('PwConfirmOther');
$as($other);
$from_elsewhere();
check($enrol('TestPassword_PwConfirmOther')[1], 'another account goes on');
$login = SystemBase::rule_checked_write(function () use ($member, $right) { return ApiAuth::attemptLogin((string)$member->get('usr_email'), $right); });
check(!empty($login['ok']), 'the account still signs in', json_encode($login['reason'] ?? null));
check(RequestLogger::rate_limit_state('totp', 10, 900, false, null, 'factor:' . (int)$member->key)['count'] === 0
	&& RequestLogger::rate_limit_state('login', 10, 900, false, $member->key)['count'] === 0, 'and nothing was counted against its second factor or its sign-in');

section('It ends');
$db->prepare("UPDATE rql_request_logs SET rql_create_time = rql_create_time - interval '901 seconds' WHERE rql_ip_address LIKE ?")->execute(array($range . '%'));
$as($member);
check($enrol($right)[1] && $change($right) === null, 'after fifteen minutes the right password works again');

$_SESSION = array();
harness_finish();
