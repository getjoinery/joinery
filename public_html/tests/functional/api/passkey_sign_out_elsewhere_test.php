<?php
/** @joinery-test
 * name: api_passkey_sign_out_elsewhere
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/logic/passkey_revoke_logic.php, public_html/includes/SessionControl.php]
 */
/**
 * Removing a passkey, from the page and through the running site: on its own it
 * signs nobody out; with sign_out_elsewhere it ends every other browser, app
 * session and remembered browser of the account, and the browser that asked
 * goes on with the session and the token it has.
 *
 * Run: php tests/run.php db --filter=api_passkey_sign_out_elsewhere
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');

api_test_boot($argv);

try {

	$run_id = substr(md5(uniqid('', true)), 0, 6);

	section('One account, two browsers, a phone app and a remembered browser');
	$loser = make_user('SignOut' . $run_id);
	$loser->set('usr_is_activated', TRUE);
	$loser->save();
	$jar_here = harness_jar_new('jyhere');
	$token_here = harness_web_login($jar_here, $loser->get('usr_email'), 'TestPassword_SignOut' . $run_id);
	check($token_here !== null, 'this browser signs in');
	$jar_there = harness_jar_new('jythere');
	check(harness_web_login($jar_there, $loser->get('usr_email'), 'TestPassword_SignOut' . $run_id) !== null, 'another browser signs in too');
	$phone = ApiKey::CreateSessionKey((int)$loser->key, 'Lost phone')['api_key'];
	harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$phone->key);
	$seeded = new User($loser->key, TRUE);
	$seeded->set('usr_remember_tokens', json_encode(array(array('hash' => hash('sha256', 'lost-' . $run_id),
		'expires' => gmdate('Y-m-d H:i:s', time() + 86400)))));
	$seeded->save();
	// Two passkeys, and this browser confirmed a moment ago.
	$passkeys = array();
	foreach (array('Old laptop', 'Lost laptop') as $label) {
		$p = new Passkey(NULL);
		$p->set('pkc_usr_user_id', (int)$loser->key);
		$p->set('pkc_credential_id', 'browser-session-' . bin2hex(random_bytes(10)));
		$p->set('pkc_source_json', '{"uvInitialized":true}');
		$p->set('pkc_transports', '["internal"]');
		$p->set('pkc_label', $label);
		$p->save();
		harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$p->key);
		$passkeys[$label] = (int)$p->key;
	}
	$confirmed = new PasskeyCeremony(NULL);
	$confirmed->set('pks_session_id', PasskeyCeremony::sessionKey((string)harness_jar_cookie($jar_here, session_name())));
	$confirmed->set('pks_kind', 'stepup');
	$confirmed->set('pks_purpose', (string)$loser->key);
	$confirmed->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + 3600));
	$confirmed->save();
	harness_register_row('pks_passkey_ceremonies', 'pks_passkey_ceremony_id', (int)$confirmed->key);
	$signed_in = function ($jar) {
		$r = harness_request('GET', '/profile/profile', array('jar' => $jar, 'accept' => null));
		return $r['status'] === 200;
	};
	$phone_lives = function () use ($phone) { return !(new ApiKey($phone->key, TRUE))->get('apk_delete_time'); };

	$revoke = function (array $body) use ($jar_here, $token_here) {
		return harness_request('POST', '/api/v1/action/passkey_revoke', array('jar' => $jar_here,
			'headers' => harness_csrf_header($token_here), 'body' => $body));
	};

	section('Removed on its own');
	$r = $revoke(array('credential_id' => $passkeys['Old laptop']));
	check(!empty($r['json']['data']['revoked']) && $r['json']['data']['signed_out_elsewhere'] === null, 'a passkey is removed', $r['raw']);
	check($signed_in($jar_here) && $signed_in($jar_there) && $phone_lives(), 'and every browser and app stays signed in');

	section('Removed, and signed out everywhere else');
	$r = $revoke(array('credential_id' => $passkeys['Lost laptop'], 'sign_out_elsewhere' => true));
	check(!empty($r['json']['data']['revoked']) && $r['json']['data']['signed_out_elsewhere'] === true, 'another is removed, signing out everywhere else', $r['raw']);
	check($signed_in($jar_here), 'the browser that asked stays signed in');
	$r = harness_request('GET', '/profile/profile', array('jar' => $jar_there, 'accept' => null));
	check(in_array($r['status'], array(301, 302, 303), true) && strpos($r['redirect_url'], '/login') !== false,
		'the other browser is signed out at its next page', 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	check(!$phone_lives(), 'the phone app is signed out');
	check(empty(json_decode((string)(new User($loser->key, TRUE))->get('usr_remember_tokens'), true)), 'and the remembered browser is forgotten');
	$r = harness_request('GET', '/api/v1/auth/session', array('jar' => $jar_here, 'headers' => harness_csrf_header($token_here)));
	check($r['status'] === 200, 'the page that asked goes on working with the token it has', 'status ' . $r['status'] . ' ' . $r['raw']);

} finally {
	harness_teardown_data();
}

harness_finish();
