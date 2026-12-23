<?php
/** @joinery-test
 * name: account_second_factor_divert
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The sign-in second-factor divert, over real HTTP.
 *
 * A browser holding a remember-me cookie for an account that still owes a
 * second factor is sent to /verify-totp when it opens a page that needs a
 * member (check_permission) or the sign-in form. A public page renders signed
 * out, as to any visitor: diverting every request kept a remembered visitor
 * from reading the public site at all. A divert that also fires on its own
 * target is an infinite redirect: the browser reports ERR_TOO_MANY_REDIRECTS
 * and the site reads as down while every component of it is healthy.
 *
 * The state is only reachable when a remember-me cookie outlives the
 * trusted-device cookie, because proving the factor normally grants a
 * trusted-device cookie that skips the divert entirely. Forgetting trusted
 * devices (security_logic 'revoke_trusted_devices') produces exactly that
 * pairing, which is how it was found.
 *
 * The checks below are deliberately split between the two halves of the rule,
 * because a fix that only satisfies one half is worse than the bug: skip too
 * little and the loop returns; skip too much and a browser owing a factor
 * wanders the site signed out with nothing ever asking it for the factor.
 *
 * Sections: the divert fires for a page that needs a member and for the
 * sign-in form; a public page renders signed out; the factor page
 * renders instead of diverting to itself; a redirect-following browser arrives
 * rather than looping; the pending state is stashed once; the passkey actions
 * the factor page calls are answered; proving the factor returns to the page
 * that was asked for; a remembered sign-in that proved the factor is carried
 * on without asking again (and asks again once the key rotates, or for a proof
 * copied to another token); and the way out stays reachable.
 *
 * Run: php tests/account_security/second_factor_divert_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/http.php');
harness_boot();
harness_http_boot($argv);

require_once(PathHelper::getIncludePath('data/users_class.php'));

// ---------------------------------------------------------------------------
// Fixture: an account that owes a second factor, remembered on this browser.
// ---------------------------------------------------------------------------

$user = make_user('2fadivert');
// A real secret, so a later section can prove the factor with a code.
$totp_secret = 'JBSWY3DPEHPK3PXP';
$user->enable_totp($totp_secret);

// A remember-me cookie exactly as save_user_to_cookie() mints one: the browser
// carries the raw token, the row carries only its hash.
$raw_token = bin2hex(random_bytes(32));
$user->set('usr_remember_tokens', json_encode(array(array(
	'hash'    => hash('sha256', $raw_token),
	'expires' => time() + 3600,
	'created' => time(),
))));
$user->save();
$user->load();

// No sf_trusted cookie anywhere below — that absence IS the condition under
// test, so it is never sent, not even incidentally.
$remembered = 'tt=' . $raw_token;

// ---------------------------------------------------------------------------
section('The divert fires where a member is needed');

$r = harness_request('GET', '/profile/security', array('cookies' => $remembered, 'accept' => null));
check(in_array($r['status'], array(301, 302, 303), true),
	'a page that needs a member is a redirect for a remembered user owing a factor',
	'status ' . $r['status']);
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false,
	'the redirect target is the factor page, not the sign-in form',
	'-> ' . $r['redirect_url']);

$r = harness_request('GET', '/login', array('cookies' => $remembered, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false,
	'the sign-in form sends a remembered user to the factor page instead of asking for a password',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// ---------------------------------------------------------------------------
section('A public page renders signed out');

// A page anyone may see. A missing page is used because every site has one:
// it must answer as it would to any visitor (404), not divert.
$r = harness_request('GET', '/no-such-page-divert-test', array('cookies' => $remembered, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') === false && $r['status'] === 404,
	'a public page answers as to any visitor, not with a divert',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
$r = harness_request('GET', '/api/v1/ping', array('cookies' => $remembered, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') === false,
	'an API call is not diverted to an HTML page',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// ---------------------------------------------------------------------------
section('The factor page renders instead of diverting to itself');

$r = harness_request('GET', '/verify-totp', array('cookies' => $remembered, 'accept' => null));
check($r['status'] === 200,
	'/verify-totp answers 200, not another redirect',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
check(stripos($r['body'], 'Confirm it&rsquo;s you') !== false,
	'the body is the factor page, not a redirect stub');

// ---------------------------------------------------------------------------
section('A browser that follows redirects arrives rather than looping');

// This is the regression check proper. curl abandons the request once it passes
// the hop cap, yielding status 0 and an empty body — the loop's exact signature,
// and what the browser was showing.
$r = harness_request('GET', '/profile/security', array('cookies' => $remembered, 'accept' => null, 'follow' => 5));
check($r['status'] === 200,
	'following the divert reaches a page within the hop limit',
	'status ' . $r['status'] . ' ' . $r['error']);
check(stripos($r['body'], 'Confirm it&rsquo;s you') !== false,
	'the page it reaches is the factor page');

// ---------------------------------------------------------------------------
section('The pending state is stashed once, not re-stashed per request');

// Stashing rotates the session id. Doing it on every request discards the id the
// browser was handed a moment earlier — the one carrying the pending state — so
// the factor page could never find what the divert had just written.
$jar = harness_jar_new();
harness_request('GET', '/verify-totp', array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
$first_session = harness_jar_cookie($jar, 'PHPSESSID');
harness_request('GET', '/verify-totp', array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
$second_session = harness_jar_cookie($jar, 'PHPSESSID');

check($first_session !== null, 'the first request establishes a session');
check($first_session === $second_session,
	'the session id survives the following request',
	'first ' . substr((string)$first_session, 0, 8) . '…, second ' . substr((string)$second_session, 0, 8) . '…');

// ---------------------------------------------------------------------------
section('The passkey actions the factor page calls are answered');

// The page offers a passkey instead of a typed code, and those two actions are
// how it is offered. Diverting them hands JavaScript an HTML redirect where it
// expects JSON, which breaks the passkey option without breaking the page — the
// failure would land on whoever has no authenticator app.
foreach (array('login_2fa_passkey_options', 'login_2fa_passkey_verify') as $action) {
	$r = harness_request('POST', '/api/v1/action/' . $action, array(
		'cookies' => $remembered,
		'body'    => array(),
	));
	check(strpos((string)$r['redirect_url'], '/verify-totp') === false,
		$action . ' is answered, not diverted to the page that calls it',
		'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
}

// ---------------------------------------------------------------------------
section('Proving the factor returns to the page that was asked for');

// The session is new when the divert fires, so nothing had saved a return and
// the browser landed on /profile instead of the admin page it had opened.
$asked = '/profile/security?from=divert_test';
$jar = harness_jar_new();
$r = harness_request('GET', $asked, array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false,
	'the asked-for page diverts to the factor page', '-> ' . $r['redirect_url']);
$r = harness_request('POST', '/verify-totp', array(
	'cookies' => $remembered, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($totp_secret)->at(time())),
));
check(in_array($r['status'], array(301, 302, 303), true)
		&& substr((string)$r['redirect_url'], -strlen($asked)) === $asked,
	'a proved code returns to the page that was asked for',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// Proving the code above put the proof on this browser's cookie (it is carried
// on from now on); rotating the key voids it, so the cookie owes the factor again.
$user->rotate_second_factor_hmac_key();
$user->load();

// An API call is not a page a person opened: it never becomes the return.
$jar = harness_jar_new();
harness_request('GET', '/api/v1/ping', array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
$user->set('usr_totp_last_used_step', null);
$user->save();
$r = harness_request('POST', '/verify-totp', array(
	'cookies' => $remembered, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($totp_secret)->at(time())),
));
check(strpos((string)$r['redirect_url'], '/api/') === false,
	'a pending login first seen on an API call does not return to the API',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

$user->rotate_second_factor_hmac_key();
$user->load();

// A public page first, then the plain Sign in link: the code returns to where a
// sign-in lands, not to the page the visitor happened to open first.
$jar = harness_jar_new();
harness_request('GET', '/no-such-page-divert-test', array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
$r = harness_request('GET', '/login', array('cookies' => $remembered, 'jar' => $jar, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false, 'the Sign in link diverts to the factor page');
$user->set('usr_totp_last_used_step', null);
$user->save();
$r = harness_request('POST', '/verify-totp', array(
	'cookies' => $remembered, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($totp_secret)->at(time())),
));
check(in_array($r['status'], array(301, 302, 303), true)
		&& strpos((string)$r['redirect_url'], 'no-such-page-divert-test') === false,
	'the code returns where a sign-in lands, not to the first public page seen',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// ---------------------------------------------------------------------------
section('A remembered sign-in that proved the factor is carried on, not asked again');

// As save_user_to_cookie(true) mints one after the factor was proved: the row
// carries a proof signed with the account's second-factor key.
if ($user->second_factor_hmac_key() === null) {
	$user->rotate_second_factor_hmac_key();
	$user->load();
}
$proved_raw = bin2hex(random_bytes(32));
$proved_hash = hash('sha256', $proved_raw);
$rows = json_decode((string)$user->get('usr_remember_tokens'), true) ?: array();
$rows[] = array('hash' => $proved_hash, 'expires' => time() + 3600, 'created' => time(),
	'factor' => hash_hmac('sha256', 'remember:' . $user->key . ':' . $proved_hash, $user->second_factor_hmac_key()));
User::updateColumns((int)$user->key, array('usr_remember_tokens' => json_encode($rows)));
$user->load();
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $proved_raw, 'accept' => null));
check($r['status'] === 200, 'a remember-me token carrying the factor proof opens a member page with no factor asked',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// Removing a factor rotates the key, and the proof made with the old one no
// longer counts: the next sign-in carried on from that cookie asks again.
$user->rotate_second_factor_hmac_key();
$user->load();
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $proved_raw, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false,
	'after the key rotates, the same cookie is asked for the factor', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// Proving the code on that browser puts the proof back on its own cookie: the
// next session it starts is carried on, not asked again (a cookie voided by a
// rotation, or older than the proof, asks once, not at every session).
$jar = harness_jar_new();
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $proved_raw, 'jar' => $jar, 'accept' => null));
$user->set('usr_totp_last_used_step', null);
$user->save();
harness_request('POST', '/verify-totp', array('cookies' => 'tt=' . $proved_raw, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($totp_secret)->at(time()))));
$user->load();
$row = array_values(array_filter(json_decode((string)$user->get('usr_remember_tokens'), true) ?: array(),
	function ($t) use ($proved_hash) { return ($t['hash'] ?? '') === $proved_hash; }));
check(count($row) === 1 && !empty($row[0]['factor']) && (int)$row[0]['expires'] <= time() + 3600,
	'proving the code on a remembered browser puts the proof back on its cookie, expiry unchanged');
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $proved_raw, 'accept' => null));
check($r['status'] === 200, 'and the next session that cookie starts asks nothing',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
// Rotate again for the checks below, which need a voided proof.
$user->rotate_second_factor_hmac_key();
$user->load();

// The key is minted once and kept: a second ensure changes nothing.
$minted = make_user('2fadivert_key');
$minted->ensure_second_factor_hmac_key();
$k1 = $minted->second_factor_hmac_key();
$minted->ensure_second_factor_hmac_key();
$fresh = new User((int)$minted->key, TRUE);
check($k1 !== null && $minted->second_factor_hmac_key() === $k1 && $fresh->second_factor_hmac_key() === $k1,
	'a missing key is minted once, and this object and the row agree on it');

// A proof copied onto another token proves nothing: it is bound to its own token.
$other_raw = bin2hex(random_bytes(32));
$rows = json_decode((string)$user->get('usr_remember_tokens'), true) ?: array();
$rows[] = array('hash' => hash('sha256', $other_raw), 'expires' => time() + 3600, 'created' => time(),
	'factor' => hash_hmac('sha256', 'remember:' . $user->key . ':' . $proved_hash, $user->second_factor_hmac_key()));
User::updateColumns((int)$user->key, array('usr_remember_tokens' => json_encode($rows)));
$user->load();
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $other_raw, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false,
	'a proof made for another token is refused', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// Proving the code at the factor page with remember-me ticked mints a cookie
// that carries the proof, and it lasts 30 days.
$before = array_column(json_decode((string)$user->get('usr_remember_tokens'), true) ?: array(), 'hash');
$user->set('usr_totp_last_used_step', null);
$user->save();
$jar = harness_jar_new();
$form = harness_request('GET', '/login', array('jar' => $jar, 'accept' => null));
$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
$r = harness_request('POST', '/login', array('jar' => $jar, 'encode' => 'form', 'accept' => null,
	'body' => array('email' => $user->get('usr_email'), 'password' => 'TestPassword_2fadivert', 'setcookie' => '1', '_csrf_token' => $token)));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false, 'a password sign-in with remember-me ticked is asked for the code',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
harness_request('POST', '/verify-totp', array('jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($totp_secret)->at(time()))));
$user->load();
$new = array_values(array_filter(json_decode((string)$user->get('usr_remember_tokens'), true) ?: array(),
	function ($t) use ($before) { return !in_array($t['hash'] ?? '', $before, true); }));
check(count($new) === 1 && !empty($new[0]['factor']), 'proving the code mints a remember-me cookie that carries the proof', json_encode(array_map(function ($t) { return array_keys($t); }, $new)));
check(count($new) === 1 && abs((int)$new[0]['expires'] - (time() + 30 * 86400)) < 120, 'and it lasts 30 days',
	count($new) ? (string)((int)$new[0]['expires'] - time()) : 'none');

// ---------------------------------------------------------------------------
section('A password sign-in in progress is not replaced by the remembered account');

// Somebody signs in to a second account in a browser that remembers the first,
// and both owe a code: the code they are asked for is the second account's.
$second = make_user('2fadivert_b');
$second_secret = 'KRSXG5CTMVRXEZLU';
$second->enable_totp($second_secret);
$both_raw = bin2hex(random_bytes(32));
User::updateColumns((int)$user->key, array('usr_totp_last_used_step' => null, 'usr_remember_tokens' => json_encode(array(array(
	'hash' => hash('sha256', $both_raw), 'expires' => time() + 3600, 'created' => time())))));
$user->load();
$jar = harness_jar_new();
$form = harness_request('GET', '/login', array('jar' => $jar, 'accept' => null));
$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
$r = harness_request('POST', '/login', array('jar' => $jar, 'encode' => 'form', 'accept' => null,
	'body' => array('email' => $second->get('usr_email'), 'password' => 'TestPassword_2fadivert_b', '_csrf_token' => $token)));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false, 'the password is accepted and a code is asked for',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
// The remembered cookie comes along on every request from here on.
harness_request('GET', '/no-such-page-divert-test', array('cookies' => 'tt=' . $both_raw, 'jar' => $jar, 'accept' => null));
$r = harness_request('POST', '/verify-totp', array('cookies' => 'tt=' . $both_raw, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($second_secret)->at(time()))));
check(in_array($r['status'], array(301, 302, 303), true) && strpos((string)$r['redirect_url'], '/verify-totp') === false && strpos((string)$r['redirect_url'], '/login') === false,
	'its code is the one that counts', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
$r = harness_request('GET', '/profile/account_edit', array('cookies' => 'tt=' . $both_raw, 'jar' => $jar, 'accept' => null));
check($r['status'] === 200 && strpos($r['body'], (string)$second->get('usr_email')) !== false && strpos($r['body'], (string)$user->get('usr_email')) === false,
	'and the browser is signed in as the account whose password was typed', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// ---------------------------------------------------------------------------
section('Disabling an account signs out its remembered browsers for good');

$gone = make_user('2fadisable');
$gone_raw = bin2hex(random_bytes(32));
User::updateColumns((int)$gone->key, array('usr_remember_tokens' => json_encode(array(array(
	'hash' => hash('sha256', $gone_raw), 'expires' => time() + 3600, 'created' => time())))));
$gone = new User((int)$gone->key, TRUE);
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $gone_raw, 'accept' => null));
check($r['status'] === 200, 'a remembered browser is signed in (precondition)', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
$gone->set('usr_is_disabled', true);
$gone->save();
$gone = new User((int)$gone->key, TRUE);
check(empty(json_decode((string)$gone->get('usr_remember_tokens'), true)), 'disabling the account drops every remembered browser');
$gone->set('usr_is_disabled', false);
$gone->save();
$r = harness_request('GET', '/profile/security', array('cookies' => 'tt=' . $gone_raw, 'accept' => null));
check($r['status'] !== 200 && strpos((string)$r['redirect_url'], '/login') !== false,
	're-enabled, the account is not signed back in by a browser remembered before', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

// ---------------------------------------------------------------------------
section('The way out stays reachable');

// Runs last: logging out spends the remember-me token the fixture above minted.
// Without this exemption the Cancel link bounced straight back to the factor
// page, leaving no escape short of clearing cookies by hand.
$r = harness_request('GET', '/logout', array('cookies' => $remembered, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') === false,
	'/logout is reachable while a factor is pending',
	'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
check($r['status'] === 200,
	'/logout renders its own page',
	'status ' . $r['status']);
$user->load();
$left = json_decode((string)$user->get('usr_remember_tokens'), true) ?: array();
check(!in_array(hash('sha256', $raw_token), array_column($left, 'hash'), true),
	'and Cancel forgets this browser\'s remember-me token, not only its cookie');

harness_finish();
