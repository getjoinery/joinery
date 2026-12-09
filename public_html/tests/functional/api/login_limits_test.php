<?php
/** @joinery-test
 * name: api_login_limits
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * auth/login holds the website's sign-in limits, on the same counts.
 *
 * The website's sign-in stops after ten failed tries from one network, for
 * one name as typed, or against one account (logic/login_logic.php). The
 * app's sign-in asks the same three of the same rows, so a guesser who
 * changes address for every try still meets the account's count, and a
 * guesser gets no second budget by changing door.
 *
 * Run: php tests/run.php db --filter=api_login_limits
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

$suffix = strtolower(LibraryFunctions::random_string(6));
$target = make_user('lim' . $suffix);
$other = make_user('limo' . $suffix);
$password = 'TestPassword_lim' . $suffix;
$db = DbConnector::get_instance()->get_db_link();

// Failed website sign-ins as they are stored, each from a different address
// of a documentation range: no address or network reaches its own limit.
$seed = function (array $row) use ($db, $suffix) {
	for ($i = 1; $i <= 10; $i++) {
		$ip = '198.51.' . (100 + $i) . '.' . $i;
		$db->prepare("INSERT INTO rql_request_logs (rql_feature, rql_action, rql_was_success, rql_ip_address, rql_ip_network, rql_usr_user_id, rql_key, rql_note)
			VALUES ('login', 'login_attempt', FALSE, ?, ?, ?, ?, ?)")
			->execute(array($ip, $ip, $row['user_id'] ?? null, $row['key'] ?? null, 'api_login_limits ' . $suffix));
	}
};
$clear = function () use ($db, $suffix, $target, $other) {
	$db->prepare("DELETE FROM rql_request_logs WHERE rql_note = ?")->execute(array('api_login_limits ' . $suffix));
	$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature IN ('login', 'api_auth') AND (rql_usr_user_id IN (?, ?) OR rql_note LIKE ?)")
		->execute(array((int)$target->key, (int)$other->key, '%' . $suffix . '%'));
};
harness_defer($clear);
$login = function (string $name, string $pw) {
	return api_request('POST', '/api/v1/auth/login', array(), array('email' => $name, 'password' => $pw, 'device_label' => 'Limits test'));
};
$forget_key = function (array $r) {
	foreach (new MultiApiKey(array('public_key' => (string)($r['json']['data']['public_key'] ?? ''))) as $key) {
		harness_register_key_id($key->key);
	}
};

section('nothing counted: the right password signs in');
$r = $login((string)$target->get('usr_email'), $password);
check($r['status'] === 200, 'a 200', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$forget_key($r);

section('ten failed tries against the account, each from another address');
$seed(array('user_id' => (int)$target->key));
$r = $login((string)$target->get('usr_email'), $password);
check($r['status'] === 429 && ($r['json']['errortype'] ?? '') === 'RateLimitError',
	'the right password is refused 429 from an address that has failed nothing', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$r = $login((string)$other->get('usr_email'), 'TestPassword_limo' . $suffix);
check($r['status'] === 200, 'another account signs in', 'status ' . $r['status']);
$forget_key($r);
$clear();

section('a key in the headers switches no limit off at sign-in');
// A session key is not held to the failed-auth limit where it is checked;
// auth/login reads no key, so sending one must change nothing.
// Hyphen spelling, as a real client sends it: Apache drops the underscore one.
$shaped = key_headers(ApiKey::SESSION_KEY_PREFIX . 'madeup' . $suffix, 'x');
$seed(array('user_id' => (int)$target->key));
$r = api_request('POST', '/api/v1/auth/login', $shaped, array('email' => (string)$target->get('usr_email'), 'password' => $password));
check($r['status'] === 429, 'the account\'s limit holds with a session-key-shaped header', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$clear();
for ($i = 1; $i <= 10; $i++) {
	$r = api_request('POST', '/api/v1/auth/login', $shaped, array('email' => 'spray' . $i . '-' . $suffix . '@example.com', 'password' => 'wrong-' . $suffix));
}
check($r['status'] === 401, 'ten wrong sign-ins for ten names, each with the header, are ten 401s', 'status ' . $r['status']);
$r = api_request('POST', '/api/v1/auth/login', $shaped, array('email' => 'spray11-' . $suffix . '@example.com', 'password' => 'wrong-' . $suffix));
check($r['status'] === 429, 'the eleventh from that address is refused 429, header or not', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature IN ('login', 'api_auth') AND rql_ip_address = ? AND rql_create_time > NOW() - INTERVAL '5 minutes'")
	->execute(array((string)($GLOBALS['__harness_http']['from'] ?? '')));
$clear();

// The per-address failed-auth limit on its own: a sign-in with no password is
// counted by nothing else.
for ($i = 1; $i <= 10; $i++) {
	$r = api_request('POST', '/api/v1/auth/login', $shaped, array('email' => 'empty-' . $suffix . '@example.com'));
}
check($r['status'] === 400, 'ten sign-ins with no password, each with the header, are ten 400s', 'status ' . $r['status']);
$r = api_request('POST', '/api/v1/auth/login', $shaped, array('email' => 'empty-' . $suffix . '@example.com'));
check($r['status'] === 429, 'the eleventh meets the failed-auth limit the header does not switch off', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature IN ('login', 'api_auth') AND rql_ip_address = ? AND rql_create_time > NOW() - INTERVAL '5 minutes'")
	->execute(array((string)($GLOBALS['__harness_http']['from'] ?? '')));

section('ten failed tries for a name as typed');
$typed = 'nobody-' . $suffix . '@example.com';
$seed(array('key' => RequestLogger::username_key($typed)));
$r = $login($typed, 'whatever-' . $suffix);
check($r['status'] === 429, 'a name no account has is counted the same way', 'status ' . $r['status']);
$clear();

section('a failed app sign-in counts for the website too');
$r = $login((string)$target->get('usr_email'), 'wrong-' . $suffix);
check($r['status'] === 401, 'a wrong password is a 401', 'status ' . $r['status']);
$q = $db->prepare("SELECT COUNT(*) FROM rql_request_logs WHERE rql_feature = 'login' AND rql_was_success = FALSE AND rql_usr_user_id = ? AND rql_key = ?");
$q->execute(array((int)$target->key, RequestLogger::username_key((string)$target->get('usr_email'))));
check((int)$q->fetchColumn() === 1, 'one row, under the account and the name typed');
$clear();

harness_teardown_data();
harness_finish();
