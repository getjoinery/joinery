<?php
/**
 * User Session API Keys — functional test suite
 *
 * Covers the spec's test list (specs/implemented/user_session_api_keys.md):
 *   - Management boundary (LOAD-BEARING): a session key owned by a
 *     permission-10 user gets 403 on management/* endpoints; a machine key
 *     owned by the same user still works. This test is the enforcement
 *     mechanism for the single-table design — never delete it. The third
 *     credential's side of this boundary — a permission-10 BROWSER SESSION
 *     also gets 403 on management/* — is enforced by
 *     browser_session_test.php § 4 (it needs the web-login machinery that
 *     lives there); treat that case as equally load-bearing.
 *   - Model: CreateSessionKey row shape; SHA-256 verify path; machine-key
 *     verify path unchanged; expiry honored.
 *   - Login happy path returns a working pair; wrong password counts toward
 *     the auth rate limit and locks out at the threshold.
 *   - Session-key requests reach CRUD and action endpoints as the right user;
 *     object write ownership enforced across users.
 *   - A disabled account: its session and machine keys get 401 while it stays
 *     disabled (refused, not revoked; re-enabling restores them) and auth/login
 *     with the right password gets 403.
 *   - A machine account (machine_accounts.md): its machine key works, a
 *     session key it holds gets 401, and auth/login with the right password 403.
 *   - Expired and revoked keys get 401; logout revokes only the presented key
 *     and refuses machine keys; password change revokes all session keys and
 *     no machine keys (and a silent hash upgrade revokes nothing).
 *   - Sessioned action smoke test: account_edit via session key persists.
 *   - Version handshake: below-minimum client_version gets 426 on every
 *     endpoint including auth/login; requests with no client headers are
 *     unaffected.
 *
 * USAGE (CLI only — the rate-limit test locks out a loopback address of its
 * own for the api_auth feature, then removes its own log rows):
 *   php tests/functional/api/session_keys_test.php [base_url] [origin_ip]
 *
 * Default base_url: https://dev.getjoinery.com, pinned to the origin IP so
 * requests bypass Cloudflare (stable REMOTE_ADDR for the rate-limit test).
 * Custom headers are sent in hyphen form (public-key) because Apache→FPM
 * drops header names containing underscores; the API accepts both forms.
 *
 * Creates its own users and keys and removes them afterwards. Requires the
 * apk_type / apk_last_used_time / rql_api_key_type columns (run
 * update_database after deploying the feature).
 */


/** @joinery-test
 * name: api_session_keys
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

$settings = Globalvars::get_instance();
$saved_min_versions = null;

try {
	$suffix = strtoupper(LibraryFunctions::random_string(6));
	echo "Base URL: $BASE_URL\nTest suffix: $suffix\n";

	// ------------------------------------------------------------------
	section('Setup');
	$user_a = make_user($suffix . 'A');
	$user_b = make_user($suffix . 'B');
	$superadmin = make_user($suffix . 'S', 10);
	$password_a = 'TestPassword_' . $suffix . 'A';
	$password_s = 'TestPassword_' . $suffix . 'S';
	echo "  Created users " . $user_a->key . ", " . $user_b->key . ", superadmin " . $superadmin->key . "\n";

	$machine_a = make_machine_key($user_a->key, 'mkey-' . $suffix);
	$machine_s = make_machine_key($superadmin->key, 'mkeyS-' . $suffix);

	// ------------------------------------------------------------------
	section('Model: CreateSessionKey row shape');
	$minted = ApiKey::CreateSessionKey($user_a->key, "Jeremy's iPhone " . $suffix);
	$skey = $minted['api_key'];
	harness_register_key_id($skey->key);
	check($skey->get('apk_type') === ApiKey::TYPE_SESSION, 'type is session');
	check($skey->is_session(), 'is_session() true');
	check((int)$skey->get('apk_permission') === 4, 'permission is 4');
	check((bool)$skey->get('apk_is_active'), 'active');
	check(strpos($skey->get('apk_public_key'), 'sess_') === 0, 'public key prefixed sess_');
	check(strlen($minted['secret_key']) === 64, 'secret plaintext is 64 hex chars (256-bit)');
	check($skey->get('apk_secret_key') === hash('sha256', $minted['secret_key']), 'stored secret is SHA-256 of plaintext');
	check($skey->get('apk_ip_restriction') === NULL, 'no IP restriction');
	check($skey->get('apk_start_time') === NULL, 'no start time');
	$lifetime_days = (int)($settings->get_setting('api_session_key_lifetime_days') ?: 365);
	$expected_expiry_day = LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), $lifetime_days . ' days', 'Y-m-d');
	check(substr($skey->get('apk_expires_time'), 0, 10) === $expected_expiry_day,
		'expiry honors api_session_key_lifetime_days', $skey->get('apk_expires_time'));
	check($skey->get('apk_name') === substr("Jeremy's iPhone " . $suffix, 0, 32), 'device label stored in apk_name');

	// ------------------------------------------------------------------
	section('Model: secret verification paths');
	check($skey->check_secret_key($minted['secret_key']), 'session key verifies via SHA-256');
	check(!$skey->check_secret_key('wrong-secret'), 'session key rejects wrong secret');
	check($machine_a['api_key']->check_secret_key($machine_a['secret_key']), 'machine key verifies via phpass (unchanged)');
	check(!$machine_a['api_key']->check_secret_key($minted['secret_key']), 'machine key rejects wrong secret');

	// ------------------------------------------------------------------
	section('auth/login happy path');
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_a->get('usr_email'),
		'password' => $password_a,
		'device_label' => 'Test Phone ' . $suffix,
	));
	check($r['status'] === 200, 'login returns 200', $r['raw']);
	$login_data = $r['json']['data'] ?? array();
	check(!empty($login_data['public_key']) && strpos($login_data['public_key'], 'sess_') === 0, 'login returns public_key');
	check(!empty($login_data['secret_key']), 'login returns secret_key plaintext');
	check(!empty($login_data['expires_time']), 'login returns expires_time');
	check(($login_data['user']['user_id'] ?? null) == $user_a->key, 'login returns user summary with user_id');
	check(array_key_exists('tier', $login_data['user'] ?? array()), 'user summary includes tier');
	$phone_pub = $login_data['public_key'] ?? '';
	$phone_sec = $login_data['secret_key'] ?? '';
	$phone_key_row = ApiKey::GetByColumn('apk_public_key', $phone_pub);
	if ($phone_key_row && $phone_key_row->key) {
		harness_register_key_id($phone_key_row->key);
	}

	// ------------------------------------------------------------------
	section('auth/session round-trip (acceptance #1)');
	$r = api_request('GET', '/api/v1/auth/session', key_headers($phone_pub, $phone_sec));
	check($r['status'] === 200, 'auth/session returns 200', $r['raw']);
	check(($r['json']['data']['user_id'] ?? null) == $user_a->key, 'session reports the logged-in user');
	check(($r['json']['data']['email'] ?? null) === $user_a->get('usr_email'), 'session reports email');

	$r = api_request('GET', '/api/v1/auth/session', key_headers($machine_a['api_key']->get('apk_public_key'), $machine_a['secret_key']));
	check($r['status'] === 200, 'auth/session works for machine keys too');

	// ------------------------------------------------------------------
	section('Bad login');
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_a->get('usr_email'),
		'password' => 'definitely-wrong',
	));
	check($r['status'] === 401, 'wrong password returns 401', $r['raw']);
	check(($r['json']['errortype'] ?? '') === 'AuthenticationError', 'wrong password errortype AuthenticationError');

	// ------------------------------------------------------------------
	section('Activation gate (model layer, hermetic)');
	// The same activation_required_login setting gates both sign-in doors:
	// login_logic pins its side in tests/account_security/login_test.php, this
	// pins ApiAuth::attemptLogin. In-memory setting pins keep it hermetic;
	// email_dry_run stops the re-sent activation email from actually sending.
	require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
	harness_set_setting_mem('email_dry_run', '1');
	$unactivated = make_user($suffix . 'U');
	$unactivated_pass = 'TestPassword_' . $suffix . 'U';
	$unactivated->set('usr_is_activated', FALSE);
	$unactivated->save();

	harness_set_setting_mem('activation_required_login', '1');
	$res = ApiAuth::attemptLogin($unactivated->get('usr_email'), $unactivated_pass);
	check($res['ok'] === false && ($res['reason'] ?? '') === 'activation_required',
		'an unactivated account is refused session keys when activation is required',
		var_export($res['reason'] ?? $res['ok'], true));

	$res = ApiAuth::attemptLogin($unactivated->get('usr_email'), 'definitely-wrong');
	check($res['ok'] === false && !isset($res['reason']),
		'a wrong password stays the generic failure — activation state is only revealed after the password verifies');

	harness_set_setting_mem('activation_required_login', '0');
	$res = ApiAuth::attemptLogin($unactivated->get('usr_email'), $unactivated_pass);
	check($res['ok'] === true, 'the same account gets keys when the site does not require activation');
	if (!empty($res['ok'])) { harness_register_key_id($res['api_key']->key); }

	$unactivated->set('usr_is_activated', TRUE);
	$unactivated->save();
	harness_set_setting_mem('activation_required_login', '1');
	$res = ApiAuth::attemptLogin($unactivated->get('usr_email'), $unactivated_pass);
	check($res['ok'] === true, 'an activated account gets keys with activation required');
	if (!empty($res['ok'])) { harness_register_key_id($res['api_key']->key); }

	// ------------------------------------------------------------------
	section('auth/login asks what the website\'s sign-in asks: the address list and the second factor');
	$guarded = make_user($suffix . 'G');
	$guarded_pass = 'TestPassword_' . $suffix . 'G';
	$guarded->set('usr_allowed_ips', json_encode(array('198.51.100.7')));
	$guarded->save();
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass);
	check($res['ok'] === false && ($res['reason'] ?? '') === 'ip_blocked',
		'the right password from an address the account\'s list does not hold mints no key', var_export($res['reason'] ?? $res['ok'], true));
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), 'definitely-wrong');
	check($res['ok'] === false && !isset($res['reason']), 'a wrong password there stays the generic failure');
	$guarded->set('usr_allowed_ips', NULL);
	$guarded->save();

	$totp_secret = 'JBSWY3DPEHPK3PXP';
	$guarded->enable_totp($totp_secret);
	$guarded = new User($guarded->key, TRUE);
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass);
	check($res['ok'] === false && ($res['reason'] ?? '') === 'second_factor_required',
		'an every-login account gets no key on its password alone', var_export($res['reason'] ?? $res['ok'], true));
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass, NULL, '000000');
	check($res['ok'] === false && ($res['reason'] ?? '') === 'second_factor_invalid', 'nor with a wrong code',
		var_export($res['reason'] ?? $res['ok'], true));
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), 'definitely-wrong', NULL, \OTPHP\TOTP::createFromSecret($totp_secret)->at(time()));
	check($res['ok'] === false && !isset($res['reason']), 'a wrong password with a right code is the generic failure, and the code is not spent');
	$code = \OTPHP\TOTP::createFromSecret($totp_secret)->at(time());
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass, NULL, $code);
	check($res['ok'] === true, 'the password and the code mint a key', var_export($res['reason'] ?? $res['ok'], true));
	if (!empty($res['ok'])) { harness_register_key_id($res['api_key']->key); }
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass, NULL, $code);
	check($res['ok'] === false && ($res['reason'] ?? '') === 'second_factor_used', 'the same code does not mint a second',
		var_export($res['reason'] ?? $res['ok'], true));
	$guarded = new User($guarded->key, TRUE);
	$guarded->set('usr_2fa_cadence', 'sensitive_only');
	$guarded->save();
	$res = ApiAuth::attemptLogin($guarded->get('usr_email'), $guarded_pass);
	check($res['ok'] === true, 'a sensitive-only account signs in on its password, as on the website');
	if (!empty($res['ok'])) { harness_register_key_id($res['api_key']->key); }
	$r = harness_request('POST', '/api/v1/auth/login', array(
		'body' => array('email' => $guarded->get('usr_email'), 'password' => $guarded_pass), 'encode' => 'json'));
	check($r['status'] === 200, 'over HTTP the sensitive-only sign-in is a 200', 'status ' . $r['status']);
	if (!empty($r['json']['data']['public_key'])) {
		$minted_row = ApiKey::GetByColumn('apk_public_key', $r['json']['data']['public_key']);
		if ($minted_row) { harness_register_key_id($minted_row->key); }
	}
	$guarded->set('usr_2fa_cadence', 'every_login');
	$guarded->save();
	$r = harness_request('POST', '/api/v1/auth/login', array(
		'body' => array('email' => $guarded->get('usr_email'), 'password' => $guarded_pass), 'encode' => 'json'));
	check($r['status'] === 401 && ($r['json']['errortype'] ?? '') === 'SecondFactorRequired'
		&& ($r['json']['data']['reason'] ?? '') === 'second_factor_required',
		'and the every-login one a 401 SecondFactorRequired naming the reason', 'status ' . $r['status'] . ' ' . substr((string)$r['body'], 0, 200));

	// ------------------------------------------------------------------
	section('CRUD via session key (acceptance #2)');
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, key_headers($phone_pub, $phone_sec));
	check($r['status'] === 200, 'GET own User returns 200', $r['raw']);
	check(($r['json']['data']['usr_user_id'] ?? null) == $user_a->key, 'GET own User returns own row');

	// Object-level write authorization across users (authenticate_write)
	$r = api_request('PUT', '/api/v1/User/' . $user_b->key . '?usr_first_name=Hacked', key_headers($phone_pub, $phone_sec));
	check($r['status'] >= 400, 'PUT another user is rejected', $r['raw']);
	$user_b_check = new User($user_b->key, TRUE);
	check($user_b_check->get('usr_first_name') !== 'Hacked', 'other user row unchanged');

	// ------------------------------------------------------------------
	section('Sessioned action via session key: account_edit (acceptance #2)');
	// account_edit strips non-letter characters from names — submit letters only
	$r = api_request('POST', '/api/v1/action/account_edit', key_headers($phone_pub, $phone_sec), array(
		'usr_first_name' => 'RenamedByPhone',
		'usr_last_name' => $user_a->get('usr_last_name'),
		'usr_email' => $user_a->get('usr_email'),
		'usr_timezone' => 'America/Chicago',
		'btn_submit' => 'Save',
	));
	check($r['status'] === 200, 'account_edit via session key returns 200', $r['raw']);
	$user_a_check = new User($user_a->key, TRUE);
	check($user_a_check->get('usr_first_name') === 'RenamedByPhone', 'account_edit persisted as the right user',
		'got: ' . $user_a_check->get('usr_first_name'));

	// ------------------------------------------------------------------
	section('Sessionless action dispatch (no key headers)');
	$r = api_request('POST', '/api/v1/action/password_reset_1', array(), array(
		'usr_email' => 'nonexistent_' . strtolower($suffix) . '@dev.getjoinery.com',
	));
	check(($r['json']['errortype'] ?? '') !== 'AuthenticationError',
		'password_reset_1 without keys is not rejected for missing keys', $r['raw']);
	check(in_array($r['status'], array(200, 422)), 'password_reset_1 without keys reaches the logic layer', $r['raw']);

	// ------------------------------------------------------------------
	section('Logout (acceptance #4 surface)');
	// Mint a second phone session; logout must revoke only the presented key.
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_a->get('usr_email'),
		'password' => $password_a,
		'device_label' => 'Second Phone ' . $suffix,
	));
	$phone2_pub = $r['json']['data']['public_key'] ?? '';
	$phone2_sec = $r['json']['data']['secret_key'] ?? '';
	$phone2_row = ApiKey::GetByColumn('apk_public_key', $phone2_pub);
	if ($phone2_row && $phone2_row->key) {
		harness_register_key_id($phone2_row->key);
	}

	$r = api_request('POST', '/api/v1/auth/logout', key_headers($machine_a['api_key']->get('apk_public_key'), $machine_a['secret_key']));
	check($r['status'] === 403, 'machine key on logout gets 403', $r['raw']);

	$r = api_request('POST', '/api/v1/auth/logout', key_headers($phone2_pub, $phone2_sec));
	check($r['status'] === 200, 'session key logout returns 200', $r['raw']);

	$r = api_request('GET', '/api/v1/auth/session', key_headers($phone2_pub, $phone2_sec));
	check($r['status'] === 401, 'revoked (logged-out) key gets 401', $r['raw']);

	$r = api_request('GET', '/api/v1/auth/session', key_headers($phone_pub, $phone_sec));
	check($r['status'] === 200, 'other session key still works after logout of sibling');

	// ------------------------------------------------------------------
	section('Expired key gets 401');
	$expiring = ApiKey::CreateSessionKey($user_a->key, 'Expiring ' . $suffix);
	harness_register_key_id($expiring['api_key']->key);
	$expiring['api_key']->set('apk_expires_time', LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-1 hour', 'Y-m-d H:i:s'));
	$expiring['api_key']->save();
	$r = api_request('GET', '/api/v1/auth/session',
		key_headers($expiring['api_key']->get('apk_public_key'), $expiring['secret_key']));
	check($r['status'] === 401, 'expired session key gets 401', $r['raw']);

	// ------------------------------------------------------------------
	section('A disabled account is refused on every key, and at login');
	$user_d = make_user($suffix . 'D');
	$password_d = 'TestPassword_' . $suffix . 'D';
	$d_session = ApiKey::CreateSessionKey($user_d->key, 'D Phone ' . $suffix);
	harness_register_key_id($d_session['api_key']->key);
	$d_machine = make_machine_key($user_d->key, 'mkeyD-' . $suffix);
	$d_session_h = key_headers($d_session['api_key']->get('apk_public_key'), $d_session['secret_key']);
	$d_machine_h = key_headers($d_machine['api_key']->get('apk_public_key'), $d_machine['secret_key']);
	$r = api_request('GET', '/api/v1/auth/session', $d_session_h);
	check($r['status'] === 200, 'before: the session key works', $r['raw']);

	$set_disabled = function (bool $disabled) use ($user_d) {
		$u = new User($user_d->key, TRUE);
		$u->set('usr_is_disabled', $disabled);
		$u->save();
	};
	$set_disabled(true);
	$r = api_request('GET', '/api/v1/auth/session', $d_session_h);
	check($r['status'] === 401, 'a disabled account\'s session key gets 401', $r['raw']);
	$r = api_request('GET', '/api/v1/auth/session', $d_machine_h);
	check($r['status'] === 401, 'and its machine key gets 401', $r['raw']);
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_d->get('usr_email'),
		'password' => $password_d,
	));
	check($r['status'] === 403 && stripos($r['raw'], 'de-activated') !== false,
		'auth/login with the right password refuses it, saying so', $r['raw']);
	$d_key_after = new ApiKey($d_session['api_key']->key, TRUE);
	check($d_key_after->get('apk_delete_time') === NULL && (bool)$d_key_after->get('apk_is_active'),
		'the keys are refused, not revoked');
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_d->get('usr_email'),
		'password' => 'definitely-wrong',
	));
	check($r['status'] === 401, 'a wrong password on it is the ordinary 401, which says nothing about the account', $r['raw']);

	$set_disabled(false);
	$r = api_request('GET', '/api/v1/auth/session', $d_session_h);
	check($r['status'] === 200, 're-enabled: the same session key works again', $r['raw']);
	$r = api_request('GET', '/api/v1/auth/session', $d_machine_h);
	check($r['status'] === 200, 'and the machine key', $r['raw']);

	// A deleted owner: said only to a caller holding the secret.
	(new User($user_d->key, TRUE))->soft_delete();
	$r = api_request('GET', '/api/v1/auth/session', key_headers($d_machine['api_key']->get('apk_public_key'), 'wrong-secret'));
	check($r['status'] === 401 && stripos($r['raw'], 'deleted') === false,
		'a deleted owner\'s key with a wrong secret gets the ordinary 401, saying nothing about the account', $r['raw']);
	$r = api_request('GET', '/api/v1/auth/session', $d_machine_h);
	check($r['status'] === 400 && stripos($r['raw'], 'deleted') !== false, 'with its secret it is told the owner is deleted', $r['raw']);

	// ------------------------------------------------------------------
	section('A machine account works only through its machine keys');
	// The disabled-account refusals above count toward the failed-auth limit
	// from this address; clear them so this section is not locked out.
	$q = DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM rql_request_logs
		WHERE rql_feature = 'api_auth' AND rql_was_success = FALSE AND rql_ip_address = ?");
	$q->execute([(string)$GLOBALS['__harness_http']['from']]);
	$user_m = make_user($suffix . 'M', 5);
	$password_m = 'TestPassword_' . $suffix . 'M';
	$m_session = ApiKey::CreateSessionKey($user_m->key, 'M Phone ' . $suffix);
	harness_register_key_id($m_session['api_key']->key);
	$m_machine = make_machine_key($user_m->key, 'mkeyM-' . $suffix);
	$m_session_h = key_headers($m_session['api_key']->get('apk_public_key'), $m_session['secret_key']);
	$m_machine_h = key_headers($m_machine['api_key']->get('apk_public_key'), $m_machine['secret_key']);
	$um = new User($user_m->key, TRUE);
	$um->set('usr_is_machine', TRUE);
	$um->save();
	$r = api_request('GET', '/api/v1/auth/session', $m_machine_h);
	check($r['status'] === 200, 'its machine key works', $r['raw']);
	$r = api_request('GET', '/api/v1/auth/session', $m_session_h);
	check($r['status'] === 401 && stripos($r['raw'], 'machine account') !== false,
		'a session key it holds from before it was marked gets 401, saying why', $r['raw']);
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_m->get('usr_email'),
		'password' => $password_m,
	));
	check($r['status'] === 403 && stripos($r['raw'], 'machine account') !== false,
		'auth/login with the right password refuses it, saying so', $r['raw']);
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $user_m->get('usr_email'),
		'password' => 'definitely-wrong',
	));
	check($r['status'] === 401, 'a wrong password on it is the ordinary 401', $r['raw']);

	// Those refusals count toward the failed-auth limit from this run's
	// address; clear them, as Cleanup does, so the sections after this one
	// are not locked out.
	$q = DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM rql_request_logs
		WHERE rql_feature = 'api_auth' AND rql_was_success = FALSE AND rql_ip_address = ?");
	$q->execute([(string)$GLOBALS['__harness_http']['from']]);

	// ------------------------------------------------------------------
	section('Management boundary (LOAD-BEARING — acceptance #6)');
	// Superadmin logs in on a "phone" — that session key must never reach the
	// management API, while the same user's machine key still works.
	$r = api_request('POST', '/api/v1/auth/login', array(), array(
		'email' => $superadmin->get('usr_email'),
		'password' => $password_s,
		'device_label' => 'Superadmin Phone ' . $suffix,
	));
	check($r['status'] === 200, 'superadmin can log in', $r['raw']);
	$sa_pub = $r['json']['data']['public_key'] ?? '';
	$sa_sec = $r['json']['data']['secret_key'] ?? '';
	$sa_row = ApiKey::GetByColumn('apk_public_key', $sa_pub);
	if ($sa_row && $sa_row->key) {
		harness_register_key_id($sa_row->key);
	}

	foreach (array('/api/v1/management', '/api/v1/management/stats') as $mgmt_path) {
		$r = api_request('GET', $mgmt_path, key_headers($sa_pub, $sa_sec));
		check($r['status'] === 403, "superadmin SESSION key gets 403 on $mgmt_path", $r['raw']);
	}
	$r = api_request('GET', '/api/v1/management', key_headers($machine_s['api_key']->get('apk_public_key'), $machine_s['secret_key']));
	check($r['status'] === 200, 'superadmin MACHINE key still reaches management discovery', $r['raw']);

	// ------------------------------------------------------------------
	section('Capability boundaries — non-monotonic apk_permission (ApiAuth::authorize)');
	// apk_permission is NOT a linear scale: permission 1 is read-only and
	// permission 2 is write-only. These pins catch a regression in the
	// capability mapping that a "minimum level" refactor would silently cause.
	$readonly_key  = make_machine_key($user_a->key, 'ro-' . $suffix, 1);  // read-only
	$writeonly_key = make_machine_key($user_a->key, 'wo-' . $suffix, 2);  // write-only
	$ro_h = key_headers($readonly_key['api_key']->get('apk_public_key'), $readonly_key['secret_key']);
	$wo_h = key_headers($writeonly_key['api_key']->get('apk_public_key'), $writeonly_key['secret_key']);

	// Read capability: permission 1 may read; permission 2 (write-only) may NOT.
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, $ro_h);
	check($r['status'] === 200, 'read-only key (perm 1) may GET own object', $r['raw']);
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, $wo_h);
	check($r['status'] === 403, 'write-only key (perm 2) is denied reads (non-monotonic)', $r['raw']);
	check(($r['json']['errortype'] ?? '') === 'AuthenticationError', 'write-only read denial is AuthenticationError');

	// Write capability: permission 2 may run an action; permission 1 may NOT.
	$r = api_request('POST', '/api/v1/action/account_edit', $ro_h, array(
		'usr_first_name' => 'ReadOnlyAttempt', 'usr_last_name' => $user_a->get('usr_last_name'),
		'usr_email' => $user_a->get('usr_email'), 'usr_timezone' => 'America/Chicago', 'btn_submit' => 'Save',
	));
	check($r['status'] === 403, 'read-only key (perm 1) is denied actions (write capability)', $r['raw']);
	$r = api_request('POST', '/api/v1/action/account_edit', $wo_h, array(
		'usr_first_name' => 'WriteOnlyOk', 'usr_last_name' => $user_a->get('usr_last_name'),
		'usr_email' => $user_a->get('usr_email'), 'usr_timezone' => 'America/Chicago', 'btn_submit' => 'Save',
	));
	check($r['status'] === 200, 'write-only key (perm 2) may run an action (write capability)', $r['raw']);

	// ------------------------------------------------------------------
	section('Password change revokes session keys, not machine keys (acceptance #3)');
	$user_a_fresh = new User($user_a->key, TRUE);
	$user_a_fresh->set('usr_password', User::GeneratePassword('NewPassword_' . $suffix));
	$user_a_fresh->save();

	$phone_row_check = new ApiKey($phone_key_row->key, TRUE);
	check($phone_row_check->get('apk_delete_time') !== NULL, 'session key soft-deleted on password change');
	$machine_row_check = new ApiKey($machine_a['api_key']->key, TRUE);
	check($machine_row_check->get('apk_delete_time') === NULL, 'machine key survives password change');
	$r = api_request('GET', '/api/v1/auth/session', key_headers($phone_pub, $phone_sec));
	check($r['status'] === 401, 'revoked-by-password-change key gets 401 over HTTP', $r['raw']);
	$r = api_request('GET', '/api/v1/auth/session', key_headers($machine_a['api_key']->get('apk_public_key'), $machine_a['secret_key']));
	check($r['status'] === 200, 'machine key still authenticates after password change');

	// ------------------------------------------------------------------
	section('Silent hash upgrade does NOT revoke session keys');
	require_once(PathHelper::getIncludePath('includes/PasswordHash.php'));
	$hasher = new PasswordHash(8, TRUE);
	$legacy_plain = 'LegacyPassword_' . $suffix;
	$user_b_fresh = new User($user_b->key, TRUE);
	$user_b_fresh->set('usr_password', $hasher->HashPassword($legacy_plain));
	$user_b_fresh->save();

	$b_session = ApiKey::CreateSessionKey($user_b->key, 'B Phone ' . $suffix);
	harness_register_key_id($b_session['api_key']->key);

	// Test processes disable rehash-on-login (a production hash must never be
	// rewritten at test cost). This section IS the rehash mechanism's test and
	// user_b is its own fixture, so opt back in for exactly this sign-in.
	User::$allow_test_rehash = true;
	$user_b_login = new User($user_b->key, TRUE);
	check($user_b_login->check_password($legacy_plain), 'legacy password verifies (triggers rehash)');
	User::$allow_test_rehash = false;
	$user_b_after = new User($user_b->key, TRUE);
	check(strpos($user_b_after->get('usr_password'), '$argon2id$') === 0, 'hash silently upgraded to Argon2id');
	$b_session_check = new ApiKey($b_session['api_key']->key, TRUE);
	check($b_session_check->get('apk_delete_time') === NULL, 'session key SURVIVES silent hash upgrade');

	// ------------------------------------------------------------------
	section('Client version handshake (426 UpgradeRequired)');
	$saved_min_versions = get_setting_raw('api_min_client_versions');
	set_setting_raw('api_min_client_versions', json_encode(array('joinery-test-app' => '2.0.0')));

	$version_headers = array('client-app: joinery-test-app', 'client-version: 1.0.0');
	$r = api_request('POST', '/api/v1/auth/login', $version_headers, array(
		'email' => $user_b_after->get('usr_email'), 'password' => $legacy_plain,
	));
	check($r['status'] === 426, 'below-minimum client gets 426 on auth/login', $r['raw']);
	check(($r['json']['errortype'] ?? '') === 'UpgradeRequired', 'errortype is UpgradeRequired');

	$r = api_request('GET', '/api/v1/auth/session',
		array_merge(key_headers($machine_s['api_key']->get('apk_public_key'), $machine_s['secret_key']), $version_headers));
	check($r['status'] === 426, 'below-minimum client gets 426 on authenticated endpoints too', $r['raw']);

	$r = api_request('GET', '/api/v1/auth/session',
		array_merge(key_headers($machine_s['api_key']->get('apk_public_key'), $machine_s['secret_key']),
			array('client-app: joinery-test-app', 'client-version: 2.0.0')));
	check($r['status'] === 200, 'at-minimum client version passes');

	$r = api_request('GET', '/api/v1/auth/session',
		key_headers($machine_s['api_key']->get('apk_public_key'), $machine_s['secret_key']));
	check($r['status'] === 200, 'request with no client headers is unaffected by the setting');

	set_setting_raw('api_min_client_versions', $saved_min_versions === null ? '{}' : $saved_min_versions);
	$saved_min_versions = null;

	// ------------------------------------------------------------------
	section('A revoked session key locks out nobody at its address');
	$device_ip = harness_http_loopback_source();
	$from_device = function ($headers) use ($device_ip) {
		return harness_request('GET', '/api/v1/auth/session', array('headers' => $headers, 'from' => $device_ip));
	};
	$revoked = ApiKey::CreateSessionKey($user_b_after->key, 'Revoked Phone ' . $suffix);
	harness_register_key_id($revoked['api_key']->key);
	$working = ApiKey::CreateSessionKey($user_b_after->key, 'Working Phone ' . $suffix);
	harness_register_key_id($working['api_key']->key);
	$revoked_h = key_headers($revoked['api_key']->get('apk_public_key'), $revoked['secret_key']);
	$working_h = key_headers($working['api_key']->get('apk_public_key'), $working['secret_key']);
	$revoked['api_key']->soft_delete();
	$device_limit = (int)($settings->get_setting('api_auth_rate_limit_requests') ?: 10);
	$told_revoked = 0;
	for ($i = 0; $i < $device_limit + 5; $i++) {
		$r = $from_device($revoked_h);
		if ($r['status'] === 401 && stripos($r['raw'], 'revoked') !== false) {
			$told_revoked++;
		}
	}
	check($told_revoked === $device_limit + 5, 'past the failed-auth limit, the revoked key is still told it was revoked', "$told_revoked told");
	$r = $from_device($working_h);
	check($r['status'] === 200, 'a working session key at that address still works', $r['raw']);
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT COUNT(*) FROM rql_request_logs
		WHERE rql_feature = 'api_auth' AND rql_was_success = FALSE AND rql_ip_address = ?");
	$q->execute([$device_ip]);
	check((int)$q->fetchColumn() === 0, 'none of its refusals counted as failed sign-ins');
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT COUNT(*) FROM rql_request_logs
		WHERE rql_feature = 'session_key_auth' AND rql_was_success = FALSE AND rql_ip_address = ?");
	$q->execute([$device_ip]);
	check((int)$q->fetchColumn() === $device_limit, 'they are on record apart, and only up to the limit');

	// ------------------------------------------------------------------
	section('Failed-auth rate limit lockout (acceptance #5 — runs LAST)');
	// The bad logins come from a loopback address of this run's own, so the
	// lockout they earn falls on an address no other suite, session or
	// browser on this box sends from.
	$auth_limit = (int)($settings->get_setting('api_auth_rate_limit_requests') ?: 10);
	$lockout_ip = harness_http_loopback_source();
	$bad_login = function ($n) use ($user_b_after, $lockout_ip) {
		return harness_request('POST', '/api/v1/auth/login', array(
			'body' => array('email' => $user_b_after->get('usr_email'), 'password' => 'wrong-' . $n),
			'encode' => 'json',
			'from' => $lockout_ip,
		));
	};
	$answered = 0;
	for ($i = 0; $i < $auth_limit; $i++) {
		$r = $bad_login($i);
		if ($r['status'] === 401) {
			$answered++;
		}
	}
	check($answered === $auth_limit, "the first $auth_limit bad logins are answered 401", "$answered answered");
	$r = $bad_login($auth_limit);
	check($r['status'] === 429, 'the next is refused 429: the address is locked out at ' . $auth_limit, $r['raw']);
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT COUNT(*) FROM rql_request_logs
		WHERE rql_feature = 'api_auth' AND rql_was_success = FALSE AND rql_ip_address = ?");
	$q->execute([$lockout_ip]);
	check((int)$q->fetchColumn() === $auth_limit, 'the failures were counted against the loopback address, not the suites\' shared one');

} catch (\Throwable $e) {
	// Record the crash as a failing check so it reaches the result contract.
	// (The old `$failed++` incremented an undefined local, not the harness
	// counter, so a mid-suite exception produced a GREEN contract.)
	check(false, 'unhandled exception mid-suite', $e->getMessage());
	echo "\nEXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {
	section('Cleanup');
	if ($saved_min_versions !== null) {
		set_setting_raw('api_min_client_versions', $saved_min_versions);
	}

	$db = DbConnector::get_instance()->get_db_link();

	// Remove the failed-auth log rows this run created, from its own two
	// addresses only: a concurrent run's rows are that run's to count.
	$q = $db->prepare("DELETE FROM rql_request_logs
		WHERE rql_feature = 'api_auth' AND rql_was_success = FALSE AND rql_ip_address IN (?, ?)");
	$q->execute([(string)$GLOBALS['__harness_http']['from'], isset($lockout_ip) ? $lockout_ip : '']);
	echo "  Removed " . $q->rowCount() . " failed-auth log rows from this run\n";
	$q = $db->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'session_key_auth' AND rql_ip_address = ?");
	$q->execute([isset($device_ip) ? $device_ip : '']);

	harness_teardown_data();
}

harness_finish();
