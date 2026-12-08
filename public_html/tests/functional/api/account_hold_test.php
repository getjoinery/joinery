<?php
/** @joinery-test
 * name: api_account_hold
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A person who owes a password change or terms is held on the API as on the
 * website (includes/AccountHold.php).
 *
 * - A session key of a held person is refused 403 AccountHold on records and
 *   actions, naming the debt and the page that settles it.
 * - /api/v1/auth/session still answers, and the settling actions are let
 *   through to their own checks.
 * - Settling the debt lifts the hold. A machine key of the same account is
 *   never held.
 *
 * Run: php tests/run.php db --filter=api_account_hold
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

$suffix = strtoupper(LibraryFunctions::random_string(6));
$held = make_user($suffix . 'H');
$free = make_user($suffix . 'F');
$kh = ApiKey::CreateSessionKey($held->key, 'Held phone ' . $suffix);
$kf = ApiKey::CreateSessionKey($free->key, 'Free phone ' . $suffix);
harness_register_key_id($kh['api_key']->key);
harness_register_key_id($kf['api_key']->key);
$hh = key_headers($kh['api_key']->get('apk_public_key'), $kh['secret_key']);
$hf = key_headers($kf['api_key']->get('apk_public_key'), $kf['secret_key']);

section('nothing owed: the API answers');
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 200, 'a record read is a 200', 'status ' . $r['status']);

section('a password change owed holds the person\'s own credential');
$held->set('usr_force_password_change', true);
$held->save();
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold'
	&& ($r['json']['data']['owed'] ?? '') === 'password_change' && ($r['json']['data']['settle'] ?? '') === '/change-password-required',
	'a record read is refused 403 AccountHold, naming the debt and its page', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/vault_status', $hh, array());
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold', 'an action too', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/auth/session', $hh);
check($r['status'] === 200 && ($r['json']['data']['hold']['owed'] ?? '') === 'password_change'
	&& ($r['json']['data']['hold']['settle'] ?? '') === '/change-password-required',
	'auth/session still says who they are, and what they owe', 'status ' . $r['status'] . ' ' . json_encode($r['json']['data']['hold'] ?? null));
$r = api_request('POST', '/api/v1/action/change_password_required', $hh, array());
check(($r['json']['errortype'] ?? '') !== 'AccountHold', 'the action that settles it is let through to its own checks',
	'status ' . $r['status'] . ' ' . ($r['json']['errortype'] ?? ''));
$r = api_request('GET', '/api/v1/User/' . $free->key, $hf);
check($r['status'] === 200, 'another person is not held', 'status ' . $r['status']);
$machine = make_machine_key($held->key, 'mkeyH-' . $suffix);
$r = api_request('GET', '/api/v1/User/' . $held->key, key_headers($machine['api_key']->get('apk_public_key'), $machine['secret_key']));
check($r['status'] === 200, 'the account\'s machine key is not a person at a screen: not held', 'status ' . $r['status']);

section('settled, the hold lifts');
$held->set('usr_force_password_change', false);
$held->save();
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 200, 'the record read is a 200 again', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/auth/session', $hh);
check($r['status'] === 200 && array_key_exists('hold', $r['json']['data'] ?? array()) && $r['json']['data']['hold'] === null,
	'and auth/session says nothing is owed', json_encode($r['json']['data']['hold'] ?? 'missing'));

section('terms owed are the second debt');
// In this process only: a terms address written to the site's settings would
// hold every member using this box for as long as the test ran.
harness_set_setting_mem('terms_url', 'https://example.com/terms-' . strtolower($suffix));
$held->set('usr_terms_accepted_time', NULL);
$hold = AccountHold::owed($held);
check($hold !== null && $hold['owed'] === 'terms' && $hold['settle'] === '/terms-accept', 'terms not accepted are owed', json_encode($hold));
$held->set('usr_force_password_change', true);
check((AccountHold::owed($held)['owed'] ?? '') === 'password_change', 'the password change comes first, as on the website');
$held->set('usr_force_password_change', false);
$held->set('usr_terms_accepted_time', 'now');
check(AccountHold::owed($held) === null, 'accepted, nothing is owed');
check(AccountHold::admits(array('api', 'v1', 'auth', 'session')) && AccountHold::admits(array('api', 'v1', 'action', 'terms_accept'))
	&& !AccountHold::admits(array('api', 'v1', 'action', 'vault_status')) && !AccountHold::admits(array('api', 'v1', 'Users')),
	'held, only the auth family and the settling actions are answered');

harness_teardown_data();
harness_finish();
