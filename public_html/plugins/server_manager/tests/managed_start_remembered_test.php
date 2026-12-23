<?php
/** @joinery-test
 * name: managed_start_remembered
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The start page (/server_manager/start) opened by a member this browser
 * remembers, over real HTTP. One who owes a second factor is asked for the
 * code, and comes back to step 2 of the purchase; a visitor gets the page.
 *
 * Without the divert the member saw step 1, "create an account", beside the
 * account they have. What the page does once the session is settled is
 * managed_start_page_test's.
 *
 * Run: php plugins/server_manager/tests/managed_start_remembered_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
harness_http_boot($argv);

$member = make_user('MsrOwes');
$secret = 'JBSWY3DPEHPK3PXP';
$member->enable_totp($secret);
$raw = bin2hex(random_bytes(32));
$member->set('usr_remember_tokens', json_encode(array(array('hash' => hash('sha256', $raw), 'expires' => time() + 3600, 'created' => time()))));
$member->save();

section('A remembered member who owes a code');
$jar = harness_jar_new();
$r = harness_request('GET', ManagedSiteDraft::START_URL, array('cookies' => 'tt=' . $raw, 'jar' => $jar, 'accept' => null));
check(strpos((string)$r['redirect_url'], '/verify-totp') !== false, 'is asked for it, not offered a new account', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);
$r = harness_request('POST', '/verify-totp', array('cookies' => 'tt=' . $raw, 'jar' => $jar, 'encode' => 'form',
	'body' => array('totp_code' => \OTPHP\TOTP::createFromSecret($secret)->at(time()))));
check(substr((string)$r['redirect_url'], -strlen(ManagedSiteDraft::CONFIGURE_URL)) === ManagedSiteDraft::CONFIGURE_URL,
	'and goes on to step 2 once it is proved', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

section('A visitor');
$r = harness_request('GET', ManagedSiteDraft::START_URL, array('accept' => null));
check($r['status'] === 200 && strpos($r['body'], 'Step 1: Your account') !== false, 'gets step 1', 'status ' . $r['status'] . ' -> ' . $r['redirect_url']);

harness_finish();
