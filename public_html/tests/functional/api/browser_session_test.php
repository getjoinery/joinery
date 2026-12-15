<?php
/**
 * Browser-session credential functional suite.
 *
 * Proves the second /api/v1 credential end to end against a running site:
 * a real web login (cookie jar), the joinery-api-csrf meta tag scraped from a
 * rendered page, and API calls authenticated by cookie + X-Joinery-Csrf.
 *
 *   1. Logged-in cookie + valid token → sessioned endpoints work as the user
 *      (auth/session, form face, and a mutating action verified in the DB).
 *   2. Missing or wrong token → 403 even with a valid cookie.
 *   3. Key headers take precedence when both credentials are present.
 *   4. The management API rejects browser sessions (machine-key gate),
 *      even for a permission-10 user.
 *   5. auth/logout is a website concern for browser sessions (403).
 *   6. Anonymous keyless requests (no cookie) fail exactly as before (400).
 *   7. A website session ends when its account is disabled or deleted, and
 *      lifting that does not sign the old session back in.
 *   8. A password change made on the website ends the account's other
 *      sessions and remembered devices, and keeps the browser that made it.
 *   9. A session whose account was deleted for good ends without writing a
 *      row that names the missing account.
 *  10. A page left open past its session's life gets a working session back
 *      from one refused call; a request on an id replaced at sign-in does not.
 *
 * Usage: php browser_session_test.php [base_url] [origin_ip]
 *
 * @version 1.4.0 - section 10, a page left open past its session gets a working session back
 * @version 1.3.0 - section 9, a deleted account's session ends leaving no orphan rows
 * @version 1.2.0 - section 8, a password change ends the other sessions
 * @version 1.1.0 - section 7, a barred account's website session ends
 */

/** @joinery-test
 * name: api_browser_session
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/api_test_harness.php');

api_test_boot($argv);

/**
 * A cookie-jar request against the browser-session API. $body defaults to JSON.
 */
function browser_request($method, $path, $jar, $headers = array(), $body = null) {
	return harness_request($method, $path, array(
		'jar' => $jar, 'headers' => $headers, 'body' => $body));
}

/**
 * Web-login a user (make_user() password convention) into a fresh jar, then
 * scrape the joinery-api-csrf meta tag from a rendered page.
 * Returns [$jar, $token]; the check may fail the suite.
 */
function web_login_and_scrape_token($user, $suffix) {
	// The WEB login enforces the activation_required_login gate (the API login
	// does not) — activate the account so the form login succeeds.
	$user->set('usr_is_activated', TRUE);
	$user->save();

	$jar = harness_jar_new('jybrw');
	$token = harness_web_login($jar, $user->get('usr_email'), 'TestPassword_' . $suffix);
	check($token !== null,
		"web login for $suffix succeeds and the joinery-api-csrf meta tag is present");
	return array($jar, $token);
}

try {

	section('Setup: users and web sessions');
	// Suffixes must be unique ACROSS runs, not just within one: teardown can
	// leave soft-deleted users behind (permanent_delete FK-sweep failures), and
	// the web login's GetByEmail would match such a ghost — same email, same
	// deterministic password, but unactivated → login fails.
	$run_id = substr(md5(uniqid('', true)), 0, 6);
	$member = make_user('BrwA' . $run_id);
	$other  = make_user('BrwB' . $run_id);
	$admin  = make_user('BrwC' . $run_id, 10);
	list($member_jar, $member_token) = web_login_and_scrape_token($member, 'BrwA' . $run_id);
	list($admin_jar, $admin_token)   = web_login_and_scrape_token($admin, 'BrwC' . $run_id);

	section('1. Cookie + valid token authenticates as the session user');
	$r = browser_request('GET', '/api/v1/auth/session', $member_jar, harness_csrf_header($member_token));
	check($r['status'] === 200, 'auth/session returns 200', $r['raw']);
	check((int)($r['json']['data']['user_id'] ?? 0) === (int)$member->key,
		'auth/session identifies the web-session user', $r['raw']);

	$r = browser_request('GET', '/api/v1/form/account_edit', $member_jar, harness_csrf_header($member_token));
	check($r['status'] === 200, 'sessioned form face (GET form/account_edit) returns 200', $r['raw']);

	$r = browser_request('POST', '/api/v1/action/account_edit', $member_jar, harness_csrf_header($member_token), array(
		'usr_first_name' => 'Browserized',
		'usr_last_name' => 'Member',
		'usr_timezone' => 'America/New_York',
	));
	check($r['status'] === 200, 'sessioned action (POST action/account_edit) returns 200', $r['raw']);
	$member->load();
	check($member->get('usr_first_name') === 'Browserized',
		'action executed AS the session user (DB shows the new first name)',
		'got: ' . $member->get('usr_first_name'));

	section('1b. Idempotency-Key replays for browser sessions (user-scoped)');
	require_once(PathHelper::getIncludePath('data/api_idempotency_keys_class.php'));
	$idem_key = 'brw-idem-' . $run_id;
	$idem_body = array('usr_first_name' => 'IdemBrw', 'usr_last_name' => 'Member',
		'usr_timezone' => 'America/New_York');
	$idem_headers = array_merge(harness_csrf_header($member_token), array('Idempotency-Key: ' . $idem_key));
	$r1 = browser_request('POST', '/api/v1/action/account_edit', $member_jar, $idem_headers, $idem_body);
	check($r1['status'] === 200, 'first request with Idempotency-Key executes', $r1['raw']);
	$member->load();
	check($member->get('usr_first_name') === 'IdemBrw', 'first request reached the DB');
	// Mutate out-of-band; the retry must replay, not re-execute over this.
	$member->set('usr_first_name', 'MutatedBrw');
	$member->save();
	$r2 = browser_request('POST', '/api/v1/action/account_edit', $member_jar, $idem_headers, $idem_body);
	check($r2['status'] === 200 && $r2['raw'] === $r1['raw'],
		'retry replays the stored response verbatim', $r2['raw']);
	$member->load();
	check($member->get('usr_first_name') === 'MutatedBrw', 'retry did NOT re-execute (DB untouched)');
	$aik_rows = new MultiApiIdempotencyKey(array('credential_scope' => 'user:' . $member->key));
	$aik_rows->load();
	foreach ($aik_rows as $aik) {
		harness_register_row(ApiIdempotencyKey::$tablename, ApiIdempotencyKey::$pkey_column, $aik->key);
	}

	section('2. Missing or wrong token is refused despite a valid cookie');
	$r = browser_request('GET', '/api/v1/auth/session', $member_jar);
	check($r['status'] === 403, 'no X-Joinery-Csrf header → 403', 'status ' . $r['status'] . ' ' . $r['raw']);
	$r = browser_request('GET', '/api/v1/auth/session', $member_jar, harness_csrf_header(str_repeat('0', 64)));
	check($r['status'] === 403, 'wrong X-Joinery-Csrf token → 403', 'status ' . $r['status'] . ' ' . $r['raw']);

	section('3. Key headers take precedence over the browser session');
	$other_key = make_machine_key($other->key, 'BrwPrecedence');
	$headers = array_merge(
		key_headers($other_key['api_key']->get('apk_public_key'), $other_key['secret_key']),
		harness_csrf_header($member_token)
	);
	$r = browser_request('GET', '/api/v1/auth/session', $member_jar, $headers);
	check($r['status'] === 200, 'both credentials present → request authenticates', $r['raw']);
	check((int)($r['json']['data']['user_id'] ?? 0) === (int)$other->key,
		'the KEY user wins, not the cookie user', $r['raw']);

	section('4. Management API rejects browser sessions (even permission 10)');
	$r = browser_request('GET', '/api/v1/management', $admin_jar, harness_csrf_header($admin_token));
	check($r['status'] === 403, 'superadmin browser session → 403 on management discovery',
		'status ' . $r['status'] . ' ' . $r['raw']);
	check(strpos($r['raw'], 'machine key') !== false,
		'403 names the machine-key requirement', $r['raw']);

	section('5. auth/logout is a website concern for browser sessions');
	$r = browser_request('POST', '/api/v1/auth/logout', $member_jar, harness_csrf_header($member_token), array());
	check($r['status'] === 403, 'browser session logout via API → 403', 'status ' . $r['status'] . ' ' . $r['raw']);
	// JSON-encoded body escapes slashes, so match on the surrounding phrase.
	check(strpos($r['raw'], 'sign out on the website') !== false, '403 points at the website /logout', $r['raw']);
	// And the session is still alive — logout must not have side effects.
	$r = browser_request('GET', '/api/v1/auth/session', $member_jar, harness_csrf_header($member_token));
	check($r['status'] === 200, 'web session still authenticates after the refused logout', $r['raw']);

	section('6. Anonymous keyless requests are unchanged');
	$r = api_request('GET', '/api/v1/auth/session');
	check($r['status'] === 400, 'no cookie, no keys → 400 (pre-existing shape)', 'status ' . $r['status'] . ' ' . $r['raw']);
	check(strpos($r['raw'], 'keys not present') !== false,
		'error body unchanged for anonymous callers', $r['raw']);

	section('7. A website session ends when its account is disabled or deleted');
	// Each case: signed in, the account barred, the next page sends it to sign
	// in, and lifting the bar does not sign the old session back in, because it
	// was ended rather than refused.
	$cases = array(
		'disabled' => array(
			function ($u) { $u->set('usr_is_disabled', true); $u->save(); },
			function ($u) { $u->set('usr_is_disabled', false); $u->save(); },
		),
		'deleted' => array(
			function ($u) { $u->soft_delete(); },
			function ($u) { $u->undelete(); },
		),
	);
	foreach ($cases as $case => $steps) {
		$barred = make_user('BrwE' . $case . $run_id);
		list($barred_jar, $barred_token) = web_login_and_scrape_token($barred, 'BrwE' . $case . $run_id);
		$r = harness_request('GET', '/profile/profile', array('jar' => $barred_jar, 'accept' => null));
		check($r['status'] === 200, "$case: signed in to begin with", 'status ' . $r['status'] . ' ' . $r['redirect_url']);
		$steps[0](new User($barred->key, TRUE));
		$r = harness_request('GET', '/profile/profile', array('jar' => $barred_jar, 'accept' => null));
		check(in_array($r['status'], array(301, 302, 303), true) && strpos($r['redirect_url'], '/login') !== false,
			"$case: the next page sends it to sign in", 'status ' . $r['status'] . ' ' . $r['redirect_url']);
		$steps[1](new User($barred->key, TRUE));
		$r = harness_request('GET', '/profile/profile', array('jar' => $barred_jar, 'accept' => null));
		check($r['status'] !== 200 && strpos($r['redirect_url'], '/login') !== false,
			"$case: lifting it does not bring the old session back", 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	}

	section('8. A password change ends the account\'s other sessions, not the one that made it');
	$changer = make_user('BrwF' . $run_id);
	$old_password = 'TestPassword_BrwF' . $run_id;
	list($jar_here, $token_here) = web_login_and_scrape_token($changer, 'BrwF' . $run_id);
	$jar_there = harness_jar_new('jybrw');
	check(harness_web_login($jar_there, $changer->get('usr_email'), $old_password) !== null, 'a second browser signs in too');
	// A device remembered elsewhere, which the change must forget.
	$seeded = new User($changer->key, TRUE);
	$seeded->set('usr_remember_tokens', json_encode(array(array('hash' => hash('sha256', 'elsewhere-' . $run_id),
		'expires' => gmdate('Y-m-d H:i:s', time() + 86400)))));
	$seeded->save();
	foreach (array('here' => $jar_here, 'there' => $jar_there) as $which => $jar) {
		$r = harness_request('GET', '/profile/profile', array('jar' => $jar, 'accept' => null));
		check($r['status'] === 200, "the browser $which is signed in", 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	}
	$new_password = 'Changed-' . $run_id . '-Password-9';
	$r = harness_request('POST', '/profile/password_edit', array('jar' => $jar_here, 'accept' => null, 'encode' => 'form',
		'body' => array('usr_old_password' => $old_password, 'usr_password' => $new_password, 'usr_password_again' => $new_password)));
	$fresh = new User($changer->key, TRUE);
	check($fresh->check_password($new_password), 'the password changed through the website form', 'status ' . $r['status']);
	check((int)$fresh->get('usr_session_generation') >= 1, 'and the account\'s session generation moved on');
	check(empty(json_decode((string)$fresh->get('usr_remember_tokens'), true)), 'and the device remembered elsewhere is forgotten',
		(string)$fresh->get('usr_remember_tokens'));
	$r = harness_request('GET', '/profile/profile', array('jar' => $jar_here, 'accept' => null));
	check($r['status'] === 200, 'the browser that changed it stays signed in', 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	$r = harness_request('GET', '/profile/profile', array('jar' => $jar_there, 'accept' => null));
	check(in_array($r['status'], array(301, 302, 303), true) && strpos($r['redirect_url'], '/login') !== false,
		'the other browser is signed out at its next page', 'status ' . $r['status'] . ' ' . $r['redirect_url']);

	section('8b. A level change holds for a session already signed in');
	$staff = make_user('BrwL' . $run_id, 5);
	list($staff_jar, $staff_token) = web_login_and_scrape_token($staff, 'BrwL' . $run_id);
	$r = harness_request('GET', '/admin/admin_videos', array('jar' => $staff_jar, 'accept' => null));
	check($r['status'] === 200, 'at 5 the session opens a content admin page', 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	$demoted = new User($staff->key, TRUE);
	$demoted->set('usr_permission', 0);
	$demoted->save();
	$r = harness_request('GET', '/admin/admin_videos', array('jar' => $staff_jar, 'accept' => null));
	check($r['status'] === 401 || $r['status'] === 403, 'demoted to 0, the same session is refused it at once',
		'status ' . $r['status'] . ' ' . $r['redirect_url']);
	$r = harness_request('GET', '/profile/profile', array('jar' => $staff_jar, 'accept' => null));
	check($r['status'] === 200, 'and stays signed in as a member', 'status ' . $r['status'] . ' ' . $r['redirect_url']);

	section('9. A session whose account was deleted for good ends leaving nothing that names it');
	// The account's rows go with it; the sign-out its next page triggers must
	// not write a fresh one (a logout row, a vault audit row) against an id
	// that no longer exists.
	$gone = make_user('BrwG' . $run_id);
	$gone_id = (int)$gone->key;
	list($gone_jar, $gone_token) = web_login_and_scrape_token($gone, 'BrwG' . $run_id);
	$r = harness_request('GET', '/profile/profile', array('jar' => $gone_jar, 'accept' => null));
	check($r['status'] === 200, 'signed in to begin with', 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	(new User($gone_id, TRUE))->permanent_delete();
	check(!User::check_if_exists($gone_id), 'the account is deleted for good');
	$r = harness_request('GET', '/profile/profile', array('jar' => $gone_jar, 'accept' => null));
	check(in_array($r['status'], array(301, 302, 303), true) && strpos($r['redirect_url'], '/login') !== false,
		'the next page sends it to sign in', 'status ' . $r['status'] . ' ' . $r['redirect_url']);
	$dblink = DbConnector::get_instance()->get_db_link();
	foreach (array('log_logins' => 'log_usr_user_id', 'evl_event_logs' => 'evl_usr_user_id') as $table => $col) {
		$q = $dblink->prepare("SELECT COUNT(*) FROM $table WHERE $col = ?");
		$q->execute(array($gone_id));
		check((int)$q->fetchColumn() === 0, "no $table row names the deleted account");
	}

	section('10. A page left open past its session gets a working session back');
	// The page's own request (not a navigation) arrives on an id whose session
	// is gone. It is refused once, handed a fresh session and its token, and
	// the retry runs on that session. The refusal is not a failed sign-in.
	$sname = session_name();
	$background = array('Sec-Fetch-Dest: empty');
	$dead_id = bin2hex(random_bytes(13));
	$stale_jar = harness_jar_new('jybrx');
	$r = harness_request('POST', '/api/v1/action/account_edit', array('jar' => $stale_jar, 'cookies' => $sname . '=' . $dead_id,
		'headers' => array_merge($background, harness_csrf_header(str_repeat('a', 64))), 'body' => array()));
	check($r['status'] === 403 && strpos((string)($r['json']['error'] ?? ''), 'session ended') !== false,
		'the call on an expired session is refused as an ended session', $r['raw']);
	$fresh_id = harness_jar_cookie($stale_jar, $sname);
	$fresh_token = harness_jar_csrf($stale_jar);
	check($fresh_id !== null && $fresh_id !== $dead_id, 'and is sent a fresh session cookie', (string)$fresh_id);
	check(is_string($fresh_token) && strlen($fresh_token) === 64, 'with that session\'s token beside it');
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT rql_feature FROM rql_request_logs
		WHERE rql_action IN ('session_ended', 'auth_failure') AND rql_create_time > now() - interval '30 seconds'
		AND rql_note LIKE 'Browser session ended%' ORDER BY rql_create_time DESC LIMIT 1");
	$q->execute();
	check($q->fetchColumn() === 'api', 'the refusal is counted on the address budget, not as a failed sign-in');
	$r = harness_request('POST', '/api/v1/action/account_edit', array('jar' => $stale_jar,
		'headers' => array_merge($background, harness_csrf_header((string)$fresh_token)), 'body' => array()));
	check($r['status'] !== 403, 'the retry with the fresh token passes the token check', 'status ' . $r['status'] . ' ' . $r['raw']);

	// The same page with a remember-me cookie: the refused call restores the
	// sign-in, so the retry runs as the member.
	$rem = make_user('BrwM' . $run_id);
	$rem->set('usr_is_activated', TRUE);
	$rem->save();
	$rem_jar = harness_jar_new('jybrz');
	$form = harness_request('GET', '/login', array('jar' => $rem_jar, 'accept' => null));
	$form_token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
	harness_request('POST', '/login', array('jar' => $rem_jar, 'encode' => 'form', 'body' => array(
		'email' => $rem->get('usr_email'), 'password' => 'TestPassword_BrwM' . $run_id, 'setcookie' => 1, '_csrf_token' => $form_token)));
	$remember = harness_jar_cookie($rem_jar, 'tt');
	check(is_string($remember) && $remember !== '', 'a sign-in that asks to be remembered sets the remember-me cookie');
	$old_token = (string)harness_jar_csrf($rem_jar);
	$woke_jar = harness_jar_new('jybrw');
	$r = harness_request('POST', '/api/v1/action/account_edit', array('jar' => $woke_jar,
		'cookies' => $sname . '=' . bin2hex(random_bytes(13)) . '; tt=' . $remember,
		'headers' => array_merge($background, harness_csrf_header($old_token)), 'body' => array()));
	check($r['status'] === 403, 'its call on the expired session is refused once', $r['raw']);
	$r = harness_request('GET', '/api/v1/auth/session', array('jar' => $woke_jar, 'cookies' => 'tt=' . $remember,
		'headers' => array_merge($background, harness_csrf_header((string)harness_jar_csrf($woke_jar)))));
	check($r['status'] === 200 && (int)($r['json']['data']['user_id'] ?? 0) === (int)$rem->key,
		'and the retry runs as the remembered member', 'status ' . $r['status'] . ' ' . $r['raw']);

	// An id the site replaced a moment ago is different: the browser already
	// holds its successor, so a request still arriving on the old one is sent
	// neither cookie.
	$race_jar = harness_jar_new('jybry');
	harness_request('GET', '/login', array('jar' => $race_jar, 'accept' => null));
	$before_id = harness_jar_cookie($race_jar, $sname);
	$racer = make_user('BrwR' . $run_id);
	$racer->set('usr_is_activated', TRUE);
	$racer->save();
	check(harness_web_login($race_jar, $racer->get('usr_email'), 'TestPassword_BrwR' . $run_id) !== null, 'a sign-in replaces the session id');
	$after_id = harness_jar_cookie($race_jar, $sname);
	check($before_id && $after_id && $before_id !== $after_id, 'the id did change', $before_id . ' -> ' . $after_id);
	$r = harness_request('POST', '/api/v1/action/account_edit', array('cookies' => $sname . '=' . $before_id,
		'headers' => array_merge($background, harness_csrf_header(str_repeat('a', 64))), 'body' => array()));
	check($r['status'] === 403, 'a late request on the replaced id is refused', $r['raw']);
	check(stripos($r['header_string'], 'set-cookie') === false, 'and is sent no cookie to overwrite the signed-in one', $r['header_string']);

} finally {
	harness_teardown_data();
}

harness_finish();
