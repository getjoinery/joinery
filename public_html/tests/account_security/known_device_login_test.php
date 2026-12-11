<?php
/** @joinery-test
 * name: known_device_login
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A stranger guessing at a username cannot lock its owner out of the owner's
 * own browser.
 *
 * Ten wrong passwords in fifteen minutes close an account's sign-in, whoever
 * typed them and from wherever (logic/login_logic.php), which caps guessing
 * and also lets anyone who knows a username keep its owner out. A browser
 * that has signed in to the account before carries the kd cookie
 * (SessionControl::mark_known_device()) and is counted apart: the stranger's
 * guesses do not close it, and its own wrong passwords are capped on their
 * own count.
 *
 * Run: php tests/run.php db --filter=known_device_login
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/http.php');
harness_http_boot($argv);
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));

$suffix = strtolower(LibraryFunctions::random_string(6));
$db = DbConnector::get_instance()->get_db_link();
$note = 'known_device_login ' . $suffix;

/** One sign-in through the form; where it was sent. */
$sign_in = function ($jar, string $email, string $password) {
	$form = harness_request('GET', '/login', array('jar' => $jar, 'accept' => null));
	$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
	$r = harness_request('POST', '/login', array('jar' => $jar, 'follow' => false, 'encode' => 'form',
		'body' => array('email' => $email, 'password' => $password, '_csrf_token' => $token)));
	return (string)$r['redirect_url'];
};
$refused = function (string $to) { return strpos($to, 'too_many_attempts') !== false; };
$signed_in = function (string $to) { return $to !== '' && strpos($to, '/login') === false; };

/** Ten failed sign-ins as they are stored, each from another address, so no address or network reaches its own limit. */
$seed = function (array $row) use ($db, $note) {
	for ($i = 1; $i <= 10; $i++) {
		$ip = '198.51.' . (100 + $i) . '.' . $i;
		$db->prepare("INSERT INTO rql_request_logs (rql_feature, rql_action, rql_was_success, rql_ip_address, rql_ip_network, rql_usr_user_id, rql_key, rql_note)
			VALUES ('login', 'login_attempt', FALSE, ?, ?, ?, ?, ?)")
			->execute(array($ip, $ip, $row['user_id'] ?? null, $row['key'] ?? null, $note));
	}
};

try {
	$owner = make_user('kd' . $suffix);
	$owner->set('usr_is_activated', true);
	$owner->save();
	$email = (string)$owner->get('usr_email');
	$password = 'TestPassword_kd' . $suffix;

	$clear = function () use ($db, $note, $owner, $suffix) {
		$db->prepare("DELETE FROM rql_request_logs WHERE rql_note = ?")->execute(array($note));
		$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'login' AND (rql_usr_user_id = ? OR rql_key = ? OR rql_note LIKE ?)")
			->execute(array((int)$owner->key, RequestLogger::known_device_key($owner->key), '%kd' . $suffix . '%'));
		$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'login' AND rql_ip_address = ? AND rql_create_time > NOW() - INTERVAL '5 minutes'")
			->execute(array((string)($GLOBALS['__harness_http']['from'] ?? '')));
	};
	harness_defer($clear);

	section('Signing in makes the browser known to the account');
	$home = harness_jar_new('kd');
	$to = $sign_in($home, $email, $password);
	check($signed_in($to), 'the owner signs in', $to);
	// As the browser holds it (the separators are percent-encoded on the wire).
	$kd = (string)harness_jar_cookie($home, 'kd');
	check((bool)preg_match('/^' . (int)$owner->key . ';\d+;[0-9a-f]{64}$/', rawurldecode($kd)), 'and the browser holds a kd cookie for that account', $kd);

	// The owner's browser, signed out: only the kd cookie is left of it.
	$known = harness_jar_new('kd');
	$known_headers = array('Cookie: kd=' . $kd);
	$sign_in_known = function (string $pw) use ($email, &$known_headers) {
		$form = harness_request('GET', '/login', array('accept' => null, 'headers' => $known_headers));
		$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
		$session = preg_match('/^set-cookie:\s*(PHPSESSID=[^;\s]+)/mi', $form['header_string'], $c) ? $c[1] : '';
		$r = harness_request('POST', '/login', array('follow' => false, 'encode' => 'form',
			'headers' => array($known_headers[0] . ($session !== '' ? '; ' . $session : '')),
			'body' => array('email' => $email, 'password' => $pw, '_csrf_token' => $token)));
		return (string)$r['redirect_url'];
	};

	section('A stranger fills the account\'s count');
	$seed(array('user_id' => (int)$owner->key, 'key' => RequestLogger::username_key($email)));
	$stranger = harness_jar_new('kd');
	$to = $sign_in($stranger, $email, $password);
	check($refused($to), 'a browser the account has never seen is refused, right password or not', $to);
	$to = $sign_in_known($password);
	check($signed_in($to), 'the owner\'s own browser still signs in', $to);

	section('A cookie that is not the account\'s changes nothing');
	$other = make_user('kdo' . $suffix);
	$forged = rawurlencode((int)$owner->key . ';' . (time() + 86400) . ';' . str_repeat('a', 64));
	$r = harness_request('GET', '/login', array('accept' => null, 'headers' => array('Cookie: kd=' . $forged)));
	$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$r['body'], $m) ? html_entity_decode($m[1]) : '';
	$session = preg_match('/^set-cookie:\s*(PHPSESSID=[^;\s]+)/mi', $r['header_string'], $c) ? $c[1] : '';
	$r = harness_request('POST', '/login', array('follow' => false, 'encode' => 'form',
		'headers' => array('Cookie: kd=' . $forged . ($session !== '' ? '; ' . $session : '')),
		'body' => array('email' => $email, 'password' => $password, '_csrf_token' => $token)));
	check($refused((string)$r['redirect_url']), 'a kd cookie with a made-up signature is a stranger', (string)$r['redirect_url']);
	$session_obj = SessionControl::get_instance();
	$_COOKIE['kd'] = rawurldecode($kd);
	$owner = new User($owner->key, TRUE);
	check($session_obj->has_known_device_cookie($owner) && !$session_obj->has_known_device_cookie($other),
		'the cookie is known to its own account and to no other');
	$owner->rotate_second_factor_hmac_key();
	check(!$session_obj->has_known_device_cookie(new User($owner->key, TRUE)), 'rotating the account\'s key forgets every browser');
	unset($_COOKIE['kd']);
	$clear();

	section('A known browser\'s own wrong passwords are capped too');
	$home2 = harness_jar_new('kd');
	$to = $sign_in($home2, $email, $password);
	$kd = (string)harness_jar_cookie($home2, 'kd');
	$known_headers = array('Cookie: kd=' . $kd);
	check($signed_in($to) && $kd !== '', 'the owner signs in again and is known again', $to);
	$seed(array('key' => RequestLogger::known_device_key($owner->key)));
	$to = $sign_in_known($password);
	check($refused($to), 'ten wrong passwords from known browsers close the known browsers\' count', $to);
	$stranger2 = harness_jar_new('kd');
	$to = $sign_in($stranger2, $email, $password);
	check($signed_in($to), 'and do not close the account to everyone else', $to);
	$clear();

	$to = $sign_in_known('wrong-' . $suffix);
	$q = $db->prepare("SELECT COUNT(*) FILTER (WHERE rql_key = ?), COUNT(*) FILTER (WHERE rql_usr_user_id = ?) FROM rql_request_logs
		WHERE rql_feature = 'login' AND rql_was_success = FALSE AND rql_create_time > NOW() - INTERVAL '5 minutes' AND (rql_key = ? OR rql_usr_user_id = ?)");
	$q->execute(array(RequestLogger::known_device_key($owner->key), (int)$owner->key, RequestLogger::known_device_key($owner->key), (int)$owner->key));
	$counts = $q->fetch(PDO::FETCH_NUM);
	check((int)$counts[0] === 1 && (int)$counts[1] === 0, 'a wrong password from a known browser is one row on the known count and none on the account\'s',
		json_encode($counts));
} finally {
	harness_teardown_data();
}

harness_finish();
