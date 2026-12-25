<?php
/** @joinery-test
 * name: session_elsewhere
 * tier: db
 * env: dev-only
 * needs: [http]
 * timeout: 120
 * covers: [public_html/includes/SessionControl.php, public_html/includes/ApiAuth.php]
 */
/**
 * A session cookie used from another network than the one that signed in
 * (docs/account_security.md, Where a session is used from), asked of the site
 * as a browser asks it.
 *
 *  - A staff session is signed out by the first request from elsewhere, a page
 *    or an API call, before anything is answered; the sign-in page then shows
 *    its form, and the copy at the old address is signed out too. Signing in
 *    there works at the first try and leads to the page asked for; the
 *    browser's alerts stay on.
 *  - A member's session goes on.
 *  - Another address of the same network changes nothing.
 *
 * The networks are loopback addresses: the whole of 127.0.0.0/8 is this
 * machine, and two that differ in the second number are two networks.
 *
 * Run: php tests/run.php db --filter=session_elsewhere
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/http.php');

$second = random_int(2, 120);
$third = random_int(0, 250);
$home = '127.' . $second . '.' . $third . '.7';
$home_too = '127.' . $second . '.' . ($third + 1) . '.9';
$elsewhere = '127.' . ($second + 125) . '.' . $third . '.7';

$run = strtolower(LibraryFunctions::random_string(5));
$ask = function (string $jar, string $path, string $from, array $more = array()): array {
	$r = harness_request($more['method'] ?? 'GET', $path, array('jar' => $jar, 'from' => $from, 'accept' => null) + $more);
	return array('status' => $r['status'], 'to' => preg_match('/^Location:\s*(\S+)/mi', (string)$r['header_string'], $m) ? $m[1] : '', 'body' => (string)$r['body']);
};
/** Signed in at $home: the cookie jar and the page's API token. */
$sign_in = function (string $label, int $level) use ($run, $home): array {
	$user = make_user($label . $run, $level);
	$GLOBALS['elsewhere_ids'][$label] = $user->key;
	$jar = harness_jar_new(strtolower($label));
	harness_http_send_from($home);
	$token = harness_web_login($jar, $user->get('usr_email'), 'TestPassword_' . $label . $run);
	harness_http_send_from(null);
	return array($jar, (string)$token);
};
$call = function (string $jar, string $token, string $from) use ($ask): array {
	return $ask($jar, '/api/v1/action/conversation_list', $from, array('method' => 'POST', 'body' => array(),
		'headers' => harness_csrf_header($token)));
};

section('A staff session');
list($jar, $token) = $sign_in('ElsewherePage', 8);
check($token !== '', 'a manager signs in');
$r = $ask($jar, '/admin/admin_users', $home_too);
check($r['status'] === 200, 'another address of the same network opens an admin page', $r['status'] . ' ' . $r['to']);
$r = $ask($jar, '/admin/admin_users', $elsewhere);
check($r['status'] === 302 && strpos((string)parse_url($r['to'], PHP_URL_PATH), '/login') === 0, 'another network is sent to sign in', $r['status'] . ' ' . $r['to']);
$r = $ask($jar, '/login', $elsewhere);
check($r['status'] === 200 && strpos($r['body'], 'name="password"') !== false, 'where the sign-in form is shown, not a way back to the page', $r['status'] . ' ' . $r['to']);

/** Sign in with the form on $page, from elsewhere. */
$use_form = function (string $jar, array $page, string $label) use ($ask, $run, $elsewhere): array {
	$form = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', $page['body'], $m) ? html_entity_decode($m[1]) : '';
	return $ask($jar, '/login', $elsewhere, array('method' => 'POST', 'encode' => 'form', 'body' => array('_csrf_token' => $form,
		'email' => User::GetByColumn('usr_user_id', $GLOBALS['elsewhere_ids'][$label])->get('usr_email'), 'password' => 'TestPassword_' . $label . $run)));
};
list($jar) = $sign_in('ElsewhereForm', 8);
$r = $use_form($jar, $ask($jar, '/login', $elsewhere), 'ElsewhereForm');
check($r['status'] === 302 && strpos($r['to'], 'msgtext') === false, 'the form of the very page that signed the session out signs in', $r['status'] . ' ' . $r['to']);
list($jar) = $sign_in('ElsewhereBack', 8);
$ask($jar, '/admin/admin_users?offset=20', $elsewhere);
$r = $use_form($jar, $ask($jar, '/login', $elsewhere), 'ElsewhereBack');
check(strpos($r['to'], '/admin/admin_users') !== false, 'and the page asked for opens after it', $r['status'] . ' ' . $r['to']);

list($jar) = $sign_in('ElsewhereAlerts', 8);
$device = bin2hex(random_bytes(32));
$alerts = new PushDestination(NULL);
$alerts->set('psh_usr_user_id', $elsewhere_ids['ElsewhereAlerts']);
$alerts->set('psh_kind', PushDestination::KIND_WEB);
$alerts->set('psh_endpoint', 'https://push.example.org/' . $device);
$alerts->set('psh_device_hash', hash('sha256', $device));
$alerts->save();
harness_register_row('psh_push_destinations', 'psh_push_destination_id', $alerts->key);
// The device cookie, beside the ones the jar holds (Netscape's seven columns).
$cookies = array_values(array_filter(file($jar, FILE_IGNORE_NEW_LINES), function ($line) { return substr_count($line, "\t") === 6; }));
$cookie = explode("\t", preg_replace('/^#HttpOnly_/', '', $cookies[0]));
file_put_contents($jar, implode("\t", array($cookie[0], $cookie[1], $cookie[2], $cookie[3], time() + 3600, PushSender::DEVICE_COOKIE, $device)) . "\n", FILE_APPEND);
$kept = function () use ($alerts): bool { return (bool)(new MultiPushDestination(array('psh_push_destination_id' => $alerts->key)))->first(); };
$r = $ask($jar, '/profile/profile', $elsewhere);
check($r['status'] === 302 && $kept(), 'a browser signed out for its network keeps its alerts', $r['status'] . ($kept() ? '' : ' gone'));

list($jar, $token) = $sign_in('ElsewhereApi', 8);
$copied = harness_jar_new('copied');
copy($jar, $copied);
$r = $call($jar, $token, $home);
check($r['status'] === 200, 'an API call from the page answers', $r['status'] . ' ' . substr($r['body'], 0, 200));
$r = $call($copied, $token, $elsewhere);
check(in_array($r['status'], array(401, 403), true), 'the same call with the copied cookie from another network is refused', $r['status'] . ' ' . substr($r['body'], 0, 200));
$r = $call($jar, $token, $home);
check(in_array($r['status'], array(401, 403), true), 'and the session is over for both', $r['status'] . ' ' . substr($r['body'], 0, 200));

section('A member\'s session');
list($jar, $token) = $sign_in('ElsewhereMember', 0);
$r = $ask($jar, '/profile/profile', $elsewhere);
check($r['status'] === 200, 'goes on from another network: a phone leaving the house stays signed in', $r['status'] . ' ' . $r['to']);
$r = $call($jar, $token, $elsewhere);
check($r['status'] === 200, 'its API calls too', $r['status'] . ' ' . substr($r['body'], 0, 200));

harness_finish();
