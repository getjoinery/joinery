<?php
/** @joinery-test
 * name: plain_http_password
 * tier: db
 * env: any
 * needs: []
 * covers: [includes/PlainHttpPassword.php, data/users_class.php, includes/SessionControl.php, logic/change_password_required_logic.php, views/login.php, theme/**]
 */
/**
 * Signing in before HTTPS (specs/plain_http_sign_in.md): a password that
 * crosses plain http marks the account, the first sign-in over HTTPS asks for
 * a new one, and the change ends what crossed in the clear.
 *
 * @version 1.4 - no theme ships its own sign-in page
 * @version 1.3 - a flagged account lands on a page it may open after choosing its password
 * @version 1.2 - a reset link refuses the password that crossed (reviewer2 B2)
 * @version 1.1 - the clean-up closes the vault window the old session id held (reviewer2 B1)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
if (session_id() === '') @session_start();
// Held output keeps the session's headers unsent, so session_regenerate_id() works here as on the web.
ob_start();

$saved_server = $_SERVER;
harness_defer(function () use ($saved_server) {
	$_SERVER = $saved_server;
	PlainHttpPassword::$web_request_override = null;
});

/** Make this process look like a web request over $scheme from $ip. */
function php_as_request(string $scheme, string $ip): void {
	PlainHttpPassword::$web_request_override = true;
	foreach (array('HTTPS', 'REQUEST_SCHEME', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_SSL',
			'HTTP_X_FORWARDED_PORT', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR') as $k) {
		unset($_SERVER[$k]);
	}
	$_SERVER['REMOTE_ADDR'] = $ip;
	if ($scheme === 'https') {
		$_SERVER['HTTPS'] = 'on';
		$_SERVER['SERVER_PORT'] = 443;
	} else {
		$_SERVER['SERVER_PORT'] = 80;
	}
}

function exposed_time(User $u): ?string {
	$fresh = new User($u->key, true);
	return $fresh->get('usr_password_exposed_time');
}

function clear_mark(User $u): void {
	DbConnector::get_instance()->get_db_link()
		->prepare('UPDATE usr_users SET usr_password_exposed_time = NULL WHERE usr_user_id = ?')->execute(array((int)$u->key));
}

$user = make_user('PlainHttp', 0);
$pw = 'TestPassword_PlainHttp';

// ======================================================================
section('A good password on plain http from outside marks the account');
// ======================================================================
php_as_request('http', '203.0.113.9');
check(PlainHttpPassword::exposing_request(), 'plain http from a remote address exposes');
check($user->check_password($pw) && exposed_time($user) !== null, 'a good password there sets the mark');
clear_mark($user);

php_as_request('http', '2001:db8::9');
check($user->check_password($pw) && exposed_time($user) !== null, 'and from a remote IPv6 address');
clear_mark($user);

// ======================================================================
section('Nothing is marked when nothing crossed');
// ======================================================================
foreach (array('127.0.0.1', '::1', '::ffff:127.0.0.1') as $ip) {
	php_as_request('http', $ip);
	check(!PlainHttpPassword::exposing_request() && $user->check_password($pw) && exposed_time($user) === null,
		"plain http from the server itself ($ip) is not marked");
}
php_as_request('https', '203.0.113.9');
check($user->check_password($pw) && exposed_time($user) === null, 'HTTPS is not marked');
php_as_request('http', '203.0.113.9');
check(!$user->check_password('not the password') && exposed_time($user) === null, 'a wrong password marks nothing');
PlainHttpPassword::$web_request_override = false;
check(!PlainHttpPassword::exposing_request(), 'the console is never a plain-http request');

// ======================================================================
section('A password saved over plain http marks it; over HTTPS clears it');
// ======================================================================
php_as_request('http', '203.0.113.9');
$user = new User($user->key, true);
$user->set('usr_password', User::GeneratePassword('Chosen_on_http_1'));
$user->save();
check(exposed_time($user) !== null, 'a new password chosen on plain http is marked');

php_as_request('https', '203.0.113.9');
$user = new User($user->key, true);
$user->set('usr_password', User::GeneratePassword('Chosen_on_https_1'));
$user->save();
check(exposed_time($user) === null, 'a new password chosen over HTTPS clears the mark');

$created = new User(NULL);
$created->set('usr_first_name', 'HarnessTest');
$created->set('usr_last_name', 'UserPlainHttpNew');
$created->set('usr_email', harness_fixture_email('PlainHttpNew'));
php_as_request('http', '203.0.113.9');
$created->set('usr_password', User::GeneratePassword('Signed_up_on_http'));
$created->save();
$created->load();
harness_register_user($created);
check(exposed_time($created) !== null, 'an account made on plain http with a password is marked');

// ======================================================================
section('The ask: only over HTTPS, right for one session crossing over');
// ======================================================================
php_as_request('http', '203.0.113.9');
$user = new User($user->key, true);
check($user->check_password('Chosen_on_https_1'), 'sign in on plain http');
$session = SessionControl::get_instance();
$_SESSION['usr_user_id'] = (int)$user->key;
$_SESSION['loggedin'] = true;
$_SESSION['session_generation'] = (int)(new User($user->key, true))->get('usr_session_generation');   // as every sign-in stamps it
unset($_SESSION['force_password_change'], $_SESSION['password_exposed']);
check(!$session->must_change_password(), 'on plain http, nothing is asked');
check($session->navigation_gate_target('/profile') !== '/change-password-required', 'and the gate lets the page through');
php_as_request('https', '203.0.113.9');
check($session->must_change_password(), 'the same session on HTTPS is asked');
check($session->navigation_gate_target('/profile') === '/change-password-required', 'and is held on the change page');
php_as_request('http', '203.0.113.9');
check(!$session->must_change_password(), 'and back on plain http is not');

$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic',
	array('new_password' => 'Typed_on_http_2', 'confirm_password' => 'Typed_on_http_2'), 'POST');
check($res->redirect !== null && exposed_time($user) !== null, 'the change page refuses a save on plain http made only for the mark',
	var_export($res->redirect, true));

php_as_request('https', '203.0.113.9');
$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic', array(), 'GET');
check(strpos((string)($res->data['exposed_line'] ?? ''), 'crossed the internet unprotected') !== false, 'the page says why');
$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic',
	array('new_password' => 'Chosen_on_https_1', 'confirm_password' => 'Chosen_on_https_1'), 'POST');
check($res->error !== null && exposed_time($user) !== null, 'the same password again is refused', (string)$res->error);

// ======================================================================
section('The change ends what crossed in the clear');
// ======================================================================
$tt = bin2hex(random_bytes(32));
$_COOKIE['tt'] = $tt;
$other = bin2hex(random_bytes(32));
$tokens = json_encode(array(
	array('hash' => hash('sha256', $tt), 'expires' => gmdate('Y-m-d H:i:s', time() + 86400)),
	array('hash' => hash('sha256', $other), 'expires' => gmdate('Y-m-d H:i:s', time() + 86400)),
));
DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_remember_tokens = ? WHERE usr_user_id = ?')
	->execute(array($tokens, (int)$user->key));
$before = new User($user->key, true);
$generation = (int)$before->get('usr_session_generation');
$sid = session_id();
// A vault window this session opened at its HTTPS sign-in (planted: only its name matters to the close).
harness_ram_store();
$window = 'vault:' . $sid . ':' . (int)$user->key . ':user';
RamStore::set($window, 'planted-window', 600, RamStore::LIFETIME);
$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic',
	array('new_password' => 'Fresh_over_https_3', 'confirm_password' => 'Fresh_over_https_3'), 'POST');
$after = new User($user->key, true);
check($res->redirect === '/' && $after->get('usr_password_exposed_time') === null, 'a new password over HTTPS clears the mark',
	var_export($res->redirect, true) . ' ' . (string)$res->error);
check($after->get('usr_remember_tokens') === null, 'every remembered device is dropped, this one included',
	(string)$after->get('usr_remember_tokens'));
check((int)$after->get('usr_session_generation') > $generation, 'other sessions are signed out (the generation moved on)');
check(session_status() === PHP_SESSION_ACTIVE && session_id() !== $sid, 'this browser has a new session id');
RamStore::get($window, $window_left, RamStore::LIFETIME);
check(!$window_left, 'the vault window under the old id is closed, not stranded');
check(!$session->must_change_password(), 'and nothing is asked any more');

section('An ordinary change keeps this browser\'s remembered device');
DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_remember_tokens = ? WHERE usr_user_id = ?')
	->execute(array($tokens, (int)$user->key));
$_SESSION['usr_user_id'] = (int)$user->key;
$plain = new User($user->key, true);
$plain->set('usr_password', User::GeneratePassword('Ordinary_change_4'));
$plain->save();
$kept = json_decode((string)(new User($user->key, true))->get('usr_remember_tokens'), true) ?: array();
check((count($kept) === 1 && hash_equals(hash('sha256', $tt), (string)$kept[0]['hash'])),
	'with no mark to clear, this browser\'s token stays', json_encode($kept));

unset($_COOKIE['tt'], $_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['force_password_change'], $_SESSION['password_exposed']);

// ======================================================================
section('A reset link does not take the password that crossed');
// ======================================================================
php_as_request('http', '203.0.113.9');
$user = new User($user->key, true);
check($user->check_password('Ordinary_change_4') && exposed_time($user) !== null, 'marked again by a plain-http sign-in');
php_as_request('https', '203.0.113.9');
$code = Activation::getTempCode($user->key, '1 day', Activation::PASSWORD_RESET);
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic',
	array('act_code' => $code, 'usr_password' => 'Ordinary_change_4', 'usr_password_again' => 'Ordinary_change_4'), 'POST');
check($res->error !== null && exposed_time($user) !== null && Activation::checkTempCode($code, Activation::PASSWORD_RESET),
	'the same password is refused over HTTPS, and the code is still good for another try', (string)$res->error);
$res = harness_call_logic('logic/password_reset_2_logic.php', 'password_reset_2_logic',
	array('act_code' => $code, 'usr_password' => 'Reset_over_https_5', 'usr_password_again' => 'Reset_over_https_5'), 'POST');
check($res->error === null && exposed_time($user) === null, 'a new one through the same link clears the mark', (string)$res->error);

// ======================================================================
section('A flagged account lands on a page it may open');
// ======================================================================
$flag = function (User $u, int $permission): ?string {
	DbConnector::get_instance()->get_db_link()
		->prepare('UPDATE usr_users SET usr_force_password_change = TRUE WHERE usr_user_id = ?')->execute(array((int)$u->key));
	$_SESSION['usr_user_id'] = (int)$u->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = $permission;
	$res = harness_call_logic('logic/change_password_required_logic.php', 'change_password_required_logic',
		array('new_password' => 'Chosen_when_flagged_6', 'confirm_password' => 'Chosen_when_flagged_6'), 'POST');
	unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission'], $_SESSION['force_password_change']);
	return $res->redirect;
};
$to = $flag(make_user('FlaggedMember', 0), 0);
check($to === '/', 'a member goes home, not to an admin page', var_export($to, true));
$to = $flag(make_user('FlaggedAdmin', 10), 10);
check($to === '/admin/admin_users', 'the site owner goes to the users page', var_export($to, true));

// ======================================================================
section('The sign-in page says it on every plain-http request from outside');
// ======================================================================
$login = (string)file_get_contents(PathHelper::getIncludePath('views/login.php'));
check(strpos($login, 'PlainHttpPassword::exposing_request()') !== false
	&& strpos($login, "you'll be asked to choose a new one") !== false, 'login.php shows the notice from exposing_request()');
$copies = glob(PathHelper::getIncludePath('theme') . '/*/views/login.php') ?: array();
check($copies === array(), 'and no theme replaces that page with a copy of its own, which would miss it', implode(', ', $copies));

harness_finish();
