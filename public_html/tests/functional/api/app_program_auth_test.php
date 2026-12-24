<?php
/** @joinery-test
 * name: app_program_auth
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * ApiAuth::authenticateProgram(): a program signs in to a page of a plugin
 * with an app password (docs/api.md § App credentials).
 *
 *  - the right password of the right purpose is the person who made it
 *  - every other one is refused with a sentence: a wrong secret, half a
 *    password, another purpose, one removed or run out, an ordinary key
 *  - a purpose with a `permission` is asked for at every use, so somebody who
 *    has lost the level is refused with the password they made before
 *  - a refusal answers as an array and sends nothing, and no log row holds the
 *    password
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

AppAccess::setDeclarationsForTests(array('t' => array(
	'program_test' => array('label' => 'Test programs', 'permission' => 8),
	'other_test'   => array('label' => 'Other programs'),
)));
$user = make_user('program', 8);
$uid = (int)$user->key;
$make = function (string $purpose) use ($uid): array {
	$made = ApiKey::CreateAppPassword($uid, $purpose, 'Test PC');
	harness_register_model('ApiKey', (int)$made['api_key']->key);
	return $made;
};
$made = $make('program_test');
$other = $make('other_test');
$pw = $made['password'];
$ask = function (string $password, string $purpose = 'program_test'): array { return ApiAuth::authenticateProgram($password, $purpose); };
$refused = function (array $r): bool { return is_string($r['refused'] ?? null) && $r['refused'] !== '' && !isset($r['api_user']); };

section('The right password');
$r = $ask($pw);
check(!isset($r['refused']) && (int)$r['api_user']->key === $uid, 'signs in the person who made it', json_encode($r['refused'] ?? null));
check((string)$r['api_entry']->purpose() === 'program_test', 'for its own purpose');

section('Every other one');
$last = substr($pw, -1);
$wrong = substr($pw, 0, -1) . ($last === 'a' ? 'b' : 'a');
check($refused($ask($wrong)), 'a wrong secret');
check($refused($ask(substr($pw, 0, 30))) && $refused($ask('')), 'half a password, and none');
check($refused($ask($other['password'])) && !$refused($ask($other['password'], 'other_test')), 'one made for something else, which still opens that');
$ordinary = $make('other_test');
$ordinary['api_key']->set('apk_type', ApiKey::TYPE_MACHINE); $ordinary['api_key']->set('apk_purpose', null); $ordinary['api_key']->save();
check(!(new ApiKey((int)$ordinary['api_key']->key, TRUE))->is_app_credential() && $refused($ask($ordinary['password'], 'other_test'))
	&& $refused($ask($ordinary['password'], '')), 'an ordinary key, though its text has the right shape');

section('Asked at every use');
$user->set('usr_permission', 5); $user->save();
check($refused($ask($pw)), 'somebody who lost the level is refused');
$failed = false;
try { $make('program_test'); } catch (Exception $e) { $failed = true; }
check($failed, 'and makes no new one');
$user->set('usr_permission', 8); $user->save();
check(!$refused($ask($pw)), 'with the level back it opens again');

$key = new ApiKey((int)$made['api_key']->key, TRUE);
$key->set('apk_expires_time', '2020-01-01 00:00:00'); $key->save();
check($refused($ask($pw)), 'one that ran out');
$key->set('apk_expires_time', null); $key->set('apk_is_active', false); $key->save();
check($refused($ask($pw)), 'one that was removed');

section('What is written down');
$db = DbConnector::get_instance()->get_db_link();
$rows = function (string $like) use ($db): int {
	$q = $db->prepare("SELECT COUNT(*) FROM rql_request_logs WHERE rql_create_time > now() - interval '5 minutes' AND rql_request_logs::text ILIKE ?");
	$q->execute(array('%' . $like . '%'));
	return (int)$q->fetchColumn();
};
check($rows(ApiAuth::PROGRAM_FEATURE) > 0, 'a refusal is in the request log');
check($rows(ApiKey::SplitAppPassword($pw)['secret_key']) === 0, 'and no row holds the password');

harness_finish();
