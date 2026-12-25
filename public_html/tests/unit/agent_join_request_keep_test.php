<?php
/** @joinery-test
 * name: agent_join_request_keep
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Rerunning `agent_control.php --join` keeps an unanswered request (B19).
 *
 * The agent treats a newer requested_time as a new ask: it withdraws, drops
 * its staged keypair and asks again with a new key. `install.sh site` passes
 * --join on every run, so rebuilding a site before its join was approved
 * orphaned the waiting request (1788, then 1789). The CLI now keeps a request
 * for the same URL that is still recorded; the agent clears it on approval and
 * on rejection, so a recorded one is one nobody has answered.
 *
 * Run: php tests/run.php --only=tests/unit/agent_join_request_keep_test.php
 *
 * @version 1.2 - which addresses may be asked at all
 * @version 1.1 - the admin page's Connect writes through BetaPermissions::ask_to_join(), shared with the setup wizard
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));

$first = admin_management_node_cli_join_request('', 'https://manage.example.com/', '2026-09-25 10:00:00');
$req = json_decode((string)$first, true);

section('The first ask is recorded');
check(is_array($req) && $req['url'] === 'https://manage.example.com' && $req['requested_time'] === '2026-09-25 10:00:00',
	'no request yet: a request for the URL, at this time', (string)$first);

section('The same URL again keeps the request, and so the key');
check(admin_management_node_cli_join_request($first, 'https://manage.example.com', '2026-09-25 10:05:00') === null,
	'the same URL twice keeps requested_time');
check(admin_management_node_cli_join_request($first, ' https://manage.example.com/ ', '2026-09-25 10:05:00') === null,
	'a trailing slash or whitespace is the same URL');

section('Anything else is a fresh ask');
$other = json_decode((string)admin_management_node_cli_join_request($first, 'https://other.example.com', '2026-09-25 10:05:00'), true);
check(is_array($other) && $other['url'] === 'https://other.example.com' && $other['requested_time'] === '2026-09-25 10:05:00',
	'a different URL writes a new request');
// The agent clears the request on a rejection (and on approval).
$cleared = json_decode((string)admin_management_node_cli_join_request('', 'https://manage.example.com', '2026-09-25 10:05:00'), true);
check(is_array($cleared) && $cleared['requested_time'] === '2026-09-25 10:05:00',
	'a cleared request (after a rejection) writes a new one');
check(admin_management_node_cli_join_request('{not json', 'https://manage.example.com', 'T') !== null
	&& admin_management_node_cli_join_request('{"url":"https://manage.example.com"}', 'https://manage.example.com', 'T') !== null,
	'an unreadable or timeless request is replaced');

section('What it answers runs as root here, so it is asked over https');
foreach (array('https://getjoinery.com', 'https://plane.example.com:8443', 'http://10.0.0.5', 'http://192.168.1.20:8080',
		'http://100.101.102.103', 'http://[fd00::5]', 'http://localhost:8080') as $ok) {
	check(BetaPermissions::join_url_refusal($ok) === null, $ok . ' may be asked', (string)BetaPermissions::join_url_refusal($ok));
}
foreach (array('http://getjoinery.com', 'http://plane.example.com:8080', 'http://10.0.0.5.example.com', 'http://8.8.8.8',
		'http://[::ffff:8.8.8.8]', 'http://localhost@evil.example', 'ftp://10.0.0.5') as $bad) {
	check(strpos((string)BetaPermissions::join_url_refusal($bad), 'https://') !== false, $bad . ' may not', (string)BetaPermissions::join_url_refusal($bad));
}

section('Who uses the rule');
$cli = file_get_contents(PathHelper::getIncludePath('utils/agent_control.php'));
check(strpos($cli, 'admin_management_node_cli_join_request(') !== false, 'agent_control.php --join goes through it');
check(strpos($cli, 'admin_management_node_url_refusal(') !== false, 'and asks first whether the address may be asked');
$logic = file_get_contents(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
$connect = substr($logic, strpos($logic, "if (\$action === 'connect')"), 800);
$beta = file_get_contents(PathHelper::getIncludePath('includes/BetaPermissions.php'));
$ask = substr($beta, strpos($beta, 'public static function ask_to_join('), 1200);
check(strpos($connect, 'admin_management_node_cli_join_request') === false && strpos($connect, 'BetaPermissions::ask_to_join(') !== false
	&& strpos($ask, "'requested_time' => gmdate(") !== false,
	'the admin page\'s Connect stays a fresh ask (BetaPermissions::ask_to_join, shared with the setup wizard)');

harness_finish();
