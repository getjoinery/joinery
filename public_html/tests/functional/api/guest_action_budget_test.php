<?php
/**
 * A plugin action's own guest budget, end to end (specs/calls_plugin.md §7.1).
 *
 * A guest's request to an action whose descriptor declares
 * 'guest_rate_limit' is counted and written under 'action:{plugin}', its
 * refusals included, and not under 'api'. A poll on a live call token is
 * counted for that person alone, under 'action:joinery_calls:each'. A guest's request to any other
 * action stays under 'api', and so does a signed-in member's request to the
 * budgeted action. Drives joinery_calls, the first action to declare one.
 *
 * Usage: php guest_action_budget_test.php [base_url] [origin_ip]
 *
 * @version 1.1 - a live token's poll is counted per person
 */

/** @joinery-test
 * name: api_guest_action_budget
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/api_test_harness.php');

api_test_boot($argv);

if (!PluginHelper::isPluginActive('joinery_calls')) {
	harness_skip('joinery_calls is not active on this site', 'it carries the only budgeted action');
	harness_finish();
	exit;
}

/** Rows written since $since for one action, by feature. */
function budget_rows(string $since, string $action): array {
	$q = DbConnector::GetPreparedStatement("SELECT rql_feature, COUNT(*) AS n FROM rql_request_logs
		WHERE rql_create_time >= ? AND rql_action = ? GROUP BY rql_feature");
	$q->execute(array($since, 'action ' . $action));
	$out = array();
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$out[$row['rql_feature']] = (int)$row['n'];
	}
	return $out;
}

try {
	$since = gmdate('Y-m-d H:i:s', time() - 1);
	$suffix = substr(md5(uniqid('', true)), 0, 6);

	section('A member starts a call');
	$member = make_user('Bdg' . $suffix);
	$member_jar = harness_jar_new('jybdgm');
	$member_csrf = harness_web_login($member_jar, $member->get('usr_email'), 'TestPassword_Bdg' . $suffix);
	check($member_csrf !== null, 'the member signs in');
	$start = harness_request('POST', '/api/v1/action/joinery_calls/call_start', array(
		'jar' => $member_jar, 'headers' => harness_csrf_header($member_csrf), 'body' => array()));
	check($start['status'] === 200, 'the member starts a call', $start['raw']);
	$room_id = (int)($start['json']['data']['room_id'] ?? 0);
	$code = (string)($start['json']['data']['code'] ?? '');
	if ($room_id) {
		harness_register_row('clr_call_rooms', 'clr_call_room_id', $room_id);
	}
	check(budget_rows($since, 'joinery_calls/call_start') === array('api' => 1),
		'a member\'s request to a budgeted action is written under api', json_encode(budget_rows($since, 'joinery_calls/call_start')));

	section('A guest joins and polls');
	$jar = harness_jar_new('jybdgg');
	$page = harness_request('GET', '/page/quickstart', array('jar' => $jar));
	$token = harness_jar_csrf($jar);
	check($token !== null, 'the guest has the CSRF mirror cookie');

	$join = harness_request('POST', '/api/v1/action/joinery_calls/call_join', array(
		'jar' => $jar, 'headers' => harness_csrf_header($token),
		'body' => array('code' => $code, 'name' => 'Guest ' . $suffix)));
	check($join['status'] === 200, 'the guest joins', $join['raw']);
	$guest_token = (string)($join['json']['data']['token'] ?? '');

	$poll = harness_request('POST', '/api/v1/action/joinery_calls/call_poll', array(
		'jar' => $jar, 'headers' => harness_csrf_header($token),
		'body' => array('token' => $guest_token, 'signals' => array())));
	check($poll['status'] === 200, 'the guest polls', $poll['raw']);

	$refused = harness_request('POST', '/api/v1/action/joinery_calls/call_poll', array(
		'jar' => $jar, 'headers' => harness_csrf_header($token),
		'body' => array('token' => 'nottherighttokenatall0', 'signals' => array())));
	check($refused['status'] >= 400 && $refused['status'] < 500, 'a guest poll with a wrong token is refused', $refused['raw']);

	$invalid = harness_request('POST', '/api/v1/action/joinery_calls/call_poll', array(
		'jar' => $jar, 'headers' => harness_csrf_header($token), 'body' => array()));
	check($invalid['status'] === 422, 'a guest poll with no token fails validation', $invalid['raw']);

	check(budget_rows($since, 'joinery_calls/call_join') === array('action:joinery_calls' => 1),
		'the guest\'s join is written under action:joinery_calls', json_encode(budget_rows($since, 'joinery_calls/call_join')));
	check(budget_rows($since, 'joinery_calls/call_poll') === array('action:joinery_calls' => 2, 'action:joinery_calls:each' => 1),
		'its poll on a live token is counted for that person alone; the refused and invalid ones stay on the address count, none under api',
		json_encode(budget_rows($since, 'joinery_calls/call_poll')));
	$q = DbConnector::GetPreparedStatement("SELECT DISTINCT rql_key FROM rql_request_logs
		WHERE rql_create_time >= ? AND rql_action = 'action joinery_calls/call_poll' AND rql_feature = 'action:joinery_calls:each'");
	$q->execute(array($since));
	$keys = $q->fetchAll(PDO::FETCH_COLUMN);
	check(count($keys) === 1 && strpos((string)$keys[0], 'caller:') === 0, 'the person\'s rows carry their caller key', json_encode($keys));
	check(strpos((string)($keys[0] ?? ''), $guest_token) === false, 'which is not the token itself');

	section('A guest\'s other actions stay on the general budget');
	$consent = harness_request('POST', '/api/v1/action/consent_record', array(
		'jar' => $jar, 'headers' => harness_csrf_header($token),
		'body' => array('analytics' => false, 'marketing' => false),
		'cookies' => 'visitor_id=budgettest' . $suffix));
	check($consent['status'] === 200, 'the guest records consent', $consent['raw']);
	check(budget_rows($since, 'consent_record') === array('api' => 1), 'that request is written under api',
		json_encode(budget_rows($since, 'consent_record')));
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT vse_visitor_event_id FROM vse_visitor_events WHERE vse_visitor_id = ?");
	$q->execute(array('budgettest' . $suffix));
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
		harness_register_row('vse_visitor_events', 'vse_visitor_event_id', $id);
	}

} catch (Throwable $e) {
	check(false, 'suite ran to completion', $e->getMessage());
}

harness_finish();
