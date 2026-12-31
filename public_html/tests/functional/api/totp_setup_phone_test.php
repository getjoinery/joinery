<?php
/** @joinery-test
 * name: totp_setup_phone
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Setting up an authenticator app from a phone app (TotpSetup). The phone sends
 * its session key and no cookie, so nothing but that key ties the step that
 * makes the authenticator's key to the step that checks its first code.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);
require_once(PathHelper::getComposerAutoloadPath());

try {
	$user = make_user('TSP' . strtoupper(LibraryFunctions::random_string(6)));
	$user->set('usr_is_activated', true);
	$user->set('usr_email_is_verified', true);
	$user->save();
	$phone = ApiKey::CreateSessionKey($user->key, 'Phone');
	$tablet = ApiKey::CreateSessionKey($user->key, 'Tablet');
	harness_register_key_id($phone['api_key']->key);
	harness_register_key_id($tablet['api_key']->key);

	$ask = function (array $device, string $action, string $code = ''): array {
		return api_request('POST', '/api/v1/action/security', key_headers($device['api_key']->get('apk_public_key'), $device['secret_key']),
			array('action' => $action) + ($code !== '' ? array('totp_code' => $code) : array()));
	};
	$code = function (string $secret): string { return \OTPHP\TOTP::createFromSecret($secret)->now(); };
	$enabled = function () use ($user): bool { return (new User($user->key, TRUE))->has_totp_enabled(); };
	$db = DbConnector::get_instance()->get_db_link();
	$rows = function () use ($db, $user): array {
		$q = $db->prepare("SELECT pks_challenge FROM pks_passkey_ceremonies WHERE pks_kind = 'totp_setup' AND pks_purpose = ?");
		$q->execute(array((string)$user->key));
		return $q->fetchAll(PDO::FETCH_COLUMN);
	};

	section('The first step');
	$r = $ask($phone, 'start_enable');
	$secret = (string)($r['json']['data']['secret'] ?? '');
	check($r['status'] === 200 && preg_match('/^[A-Z2-7]{32}$/', $secret) === 1, 'the phone is given a key of 32 characters', $r['status']);
	check(strpos((string)($r['json']['data']['provisioning_uri'] ?? ''), 'secret=' . $secret) !== false, 'and the address for the square code holds it');
	check(count($rows()) === 1 && stripos(implode('', $rows()), $secret) === false && stripos(implode('', $rows()), bin2hex(\ParagonIE\ConstantTime\Base32::decodeUpper($secret))) === false,
		'one row is kept, and the key is not in it');

	section('The second step');
	$r = $ask($tablet, 'confirm_enable', $code($secret));
	check($r['status'] >= 400 && strpos((string)$r['raw'], 'Setup expired') !== false && !$enabled(), 'another device of the account cannot finish it, and hears why', $r['status']);
	$r = $ask($phone, 'confirm_enable', $code($secret) === '000000' ? '111111' : '000000');
	check($r['status'] === 200 && empty($r['json']['data']['just_enabled']) && ($r['json']['data']['secret'] ?? '') === $secret && !$enabled(),
		'a wrong code: the same key is shown for another try', $r['status']);
	$db->prepare("UPDATE pks_passkey_ceremonies SET pks_expires_time = now() - interval '1 minute' WHERE pks_kind = 'totp_setup' AND pks_purpose = ?")->execute(array((string)$user->key));
	$r = $ask($phone, 'confirm_enable', $code($secret));
	check($r['status'] >= 400 && strpos((string)$r['raw'], 'Setup expired') !== false && !$enabled(), 'after its quarter of an hour it is over, and the phone hears so', $r['status']);

	section('Begun again, and given up');
	$again = (string)($ask($phone, 'start_enable')['json']['data']['secret'] ?? '');
	check($again !== '' && $again !== $secret && count($rows()) === 1, 'a new start makes a new key in place of the old one');
	$ask($phone, 'cancel_enable');
	check($rows() === array(), 'Cancel leaves nothing behind');

	section('Switched on');
	$secret = (string)($ask($phone, 'start_enable')['json']['data']['secret'] ?? '');
	$r = $ask($phone, 'confirm_enable', $code($secret));
	check(!empty($r['json']['data']['just_enabled']) && count((array)($r['json']['data']['backup_codes'] ?? array())) > 0, 'the right code: on, with backup codes', $r['status']);
	check($enabled() && (new User($user->key, TRUE))->totp_secret() === $secret, 'the account holds that key');
	check($rows() === array(), 'and the pending row is gone');

	section('The last step sent four times at once');
	$other = make_user('TSQ' . strtoupper(LibraryFunctions::random_string(6)));
	$other->set('usr_is_activated', true);
	$other->set('usr_email_is_verified', true);
	$other->save();
	$handset = ApiKey::CreateSessionKey($other->key, 'Handset');
	harness_register_key_id($handset['api_key']->key);
	$secret = (string)($ask($handset, 'start_enable')['json']['data']['secret'] ?? '');
	$last_step = array('POST', '/api/v1/action/security', array('encode' => 'json',
		'headers' => key_headers($handset['api_key']->get('apk_public_key'), $handset['secret_key']),
		'body' => array('action' => 'confirm_enable', 'totp_code' => $code($secret))));
	$answers = harness_requests(array_fill(0, 4, $last_step));
	$shown = array_filter($answers, function ($r) { return !empty($r['json']['data']['backup_codes']); });
	check(count($shown) === 1, 'one answer shows backup codes', count($shown));
	check((new User($other->key, TRUE))->has_totp_enabled(), 'and the app is on');
	check(!array_filter($answers, function ($r) { return strpos((string)$r['raw'], 'Setup expired') !== false; }), 'and none of the others says the set-up expired');
} finally {
	section('Cleanup');
	harness_teardown_data();
}

harness_finish();
