<?php
/** @joinery-test
 * name: problem_report_bundle
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A problem report carries what it promises and nothing private.
 *
 * The bundle is what leaves the site, so this pins its privacy rules against
 * real rows: every section is present for an operator, a member's report
 * carries none of the site-wide sections, a member cannot attach another
 * member's error, and no email address, IP address, stack argument or
 * setting value appears anywhere in the JSON. Then the local record and the
 * sender: a report saves, a 2xx marks it sent with the remote id, a refusal
 * marks it failed with the reason, retries stop at the limit, the operator's
 * switch keeps reports local, and the retention rule removes old ones.
 * Automatic reports (Part 2): the same-fault key, which errors count, what an
 * automatic report carries, and one report per fault with its count sent as
 * updates.
 *
 * The sender talks to a stand-in HTTP client; nothing leaves this box.
 *
 * Writes users, err_general_errors rows and prr_problem_reports rows, and
 * removes them.
 * Run: php tests/core/problem_report_bundle_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (session_id() === '') { @session_start(); }

/** A stand-in for the upgrade source: answers with a fixed status and body. */
class PrbStubClient extends SafeHttpClient {
	public $status = 200;
	public $body = '{"api_version":"1.0","data":{"report_id":777}}';
	public $calls = array();
	/** @var callable|null Run with the body while the report is on its way, as the receiver's callback is. */
	public $meanwhile = null;
	public function post(string $url, string $body, array $headers = array()): SafeHttpResponse {
		$this->calls[] = array('url' => $url, 'body' => $body, 'headers' => $headers);
		if ($this->meanwhile !== null) { ($this->meanwhile)($body); }
		return new SafeHttpResponse($this->status, array(), $this->body, $url);
	}
}

function prb_error_row(int $user_id, string $message): GeneralError {
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id);
	$id = ErrorReference::log(prb_throw($message, 'jane.doe@example.com', '203.0.113.9'));
	$session->clear_api_user();
	harness_register_row('err_general_errors', 'err_general_error_id', $id);
	return new GeneralError($id, TRUE);
}

/** Throw from a frame whose arguments carry personal data, so the trace has some to drop. */
function prb_throw($message, $email_arg, $ip_arg) {
	return prb_inner($message, $email_arg, $ip_arg);
}
function prb_inner($message, $email_arg, $ip_arg) {
	return new RuntimeException($message);
}

/** Render a page in its own scope, so its variables do not overwrite this test's. */
function prb_render($path) {
	ob_start();
	try {
		include PathHelper::getIncludePath($path);
	} catch (\Throwable $e) {
		echo 'RENDER FAILED: ' . $e->getMessage();
	}
	return ob_get_clean();
}

$member = make_user('prb_member');
$other = make_user('prb_other');
$operator = make_user('prb_operator', 10);

$own_error = prb_error_row((int)$member->key, 'Could not save row 17 for jane.doe@example.com from 203.0.113.9');
$others_error = prb_error_row((int)$other->key, 'Another member\'s failure for bob@example.com');

// ---------------------------------------------------------------- the bundle

section('An operator\'s report has every section');

$op_bundle = ProblemReportBundle::build((int)$operator->key, 10, false, (int)$own_error->key,
	'/profile/thing?id=42&q=jane.doe@example.com', '');
foreach (array_keys(ProblemReportBundle::SECTIONS) as $key) {
	check(array_key_exists($key, $op_bundle), 'section present: ' . $key);
}
check($op_bundle['scope'] === 'operator', 'marked as an operator report');
$applied = (string)DbConnector::get_instance()->get_db_link()->query('SELECT MAX(mig_version) FROM mig_migrations')->fetchColumn();
check($op_bundle['site']['version'] !== '' && $op_bundle['site']['schema_version'] === $applied,
	'the site names its version and the highest migration applied', $op_bundle['site']['schema_version']);
check($op_bundle['error']['id'] === (int)$own_error->key, 'the error row is attached');
check($op_bundle['error']['hash'] === ErrorReference::hashForRow($own_error), 'the error carries its grouping hash');
check($op_bundle['request']['path'] === '/profile/thing?id=42&q=…',
	'the path is whole, a numeric query value is kept and any other is masked', $op_bundle['request']['path']);

section('A member\'s report carries only its own part');

$member_bundle = ProblemReportBundle::build((int)$member->key, 0, false, (int)$own_error->key, '/profile', '');
foreach (array('recent_errors', 'runtime', 'plugins', 'settings', 'health') as $key) {
	check(!array_key_exists($key, $member_bundle), 'no ' . $key . ' in a member\'s report');
}
check($member_bundle['error']['id'] === (int)$own_error->key, 'a member attaches an error recorded on their own account');

$stolen = ProblemReportBundle::build((int)$member->key, 0, false, (int)$others_error->key, '/profile', 'what I saw');
check($stolen['error']['id'] === null && $stolen['error']['message'] === 'what I saw',
	'a member cannot attach another member\'s error: the report falls back to what they saw');
check(strpos(json_encode($stolen), 'Another member') === false, 'the other member\'s error text appears nowhere');

section('A suggestion carries no error');

check($op_bundle['kind'] === 'problem' && $member_bundle['kind'] === 'problem', 'a report says it is a problem');
$idea = ProblemReportBundle::build((int)$operator->key, 10, false, (int)$own_error->key, '/profile', 'what I saw', ProblemReportBundle::KIND_SUGGESTION);
check($idea['kind'] === 'suggestion', 'a suggestion says it is one');
check(!array_key_exists('error', $idea) && !array_key_exists('recent_errors', $idea), 'it carries no error and no recent errors');
check(isset($idea['site']['version'], $idea['runtime'], $idea['plugins']), 'an administrator\'s still carries the site and its versions');
$idea_inputs = ProblemReport::inputs(array('ref' => (string)$own_error->key, 'from' => '/profile', 'msg' => 'x', 'kind' => 'suggestion'));
check($idea_inputs === array('ref' => null, 'from' => '/profile', 'msg' => '', 'kind' => 'suggestion'), 'its inputs keep neither the error nor the message', json_encode($idea_inputs));
check(ProblemReport::inputs(array('kind' => 'anything'))['kind'] === 'problem' && ProblemReport::inputs(array())['kind'] === 'problem', 'any other kind is a problem');
$rows = ProblemReportBundle::displayRows($idea);
check($rows[0][0] === 'Kind' && $rows[0][1][0][1] === 'suggestion', 'the page shows the kind first', json_encode($rows[0]));

section('Nothing private is in the JSON');

$json = json_encode($op_bundle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(!preg_match('/[A-Za-z0-9._%+\-]+@(?:[A-Za-z0-9\-]+\.)+[A-Za-z]{2,}/', str_replace('<email>@', '', $json)),
	'no email address (only the <email>@domain mask)');
check(!preg_match('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $json), 'no IPv4 address');
check(strpos($json, 'jane.doe') === false && strpos($json, '203.0.113.9') === false,
	'the stack frames\' arguments are dropped, not just masked');
check(!empty($op_bundle['error']['trace']) && strpos(implode("\n", $op_bundle['error']['trace']), 'prb_inner()') !== false,
	'the frames still name the functions', implode(' | ', $op_bundle['error']['trace']));

$leaked = array();
$db = DbConnector::get_instance()->get_db_link();
$site_values = array_map('strval', array_values($op_bundle['site']));
foreach ($op_bundle['plugins'] as $plugin) {
	$site_values[] = (string)$plugin['name'];
}
// The site's own address is stated in its own right (site.host), and its
// error log lines carry it; a setting that names the site itself, as dev's
// support_url does, is not a leak.
$site_values[] = 'https://' . $op_bundle['site']['host'];
$site_values[] = 'http://' . $op_bundle['site']['host'];
foreach ($op_bundle['settings']['changed_from_default'] as $name) {
	$value = (string)$db->query('SELECT stg_value FROM stg_settings WHERE stg_name = ' . $db->quote($name))->fetchColumn();
	// Short or generic values ("1", "default") and values the bundle states in
	// their own right (a plugin's name) appear by coincidence; a distinctive
	// one appearing anywhere else is a value that leaked.
	if (strlen($value) < 12 || in_array($value, $site_values, true) || ctype_digit($value)) {
		continue;
	}
	if (strpos($json, $value) !== false) {
		$leaked[] = $name;
	}
}
check($leaked === array(), 'no setting value appears, only names', implode(', ', $leaked));

// ------------------------------------------------------- the record and sender

section('A report saves and sends');

$client = new PrbStubClient();
ProblemReport::useClient($client);
harness_set_setting_mem('problem_reports_send', '1');

$reporter = array('user_id' => (int)$member->key, 'permission' => 0, 'logged_in_as' => false);
$inputs = ProblemReport::inputs(array('ref' => (string)$own_error->key, 'from' => '/profile', 'msg' => ''));
$report = ProblemReport::submit($reporter, $inputs, 'I pressed save and it broke.', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $report->key);

check((int)$report->key > 0, 'the report is saved');
check($report->get('prr_status') === ProblemReport::STATUS_SENT, 'a 2xx answer marks it sent', $report->get('prr_status'));
check($report->get('prr_remote_report_id') === '777', 'the upgrade source\'s report id is kept');
check(count($client->calls) === 1 && substr($client->calls[0]['url'], -strlen(ProblemReport::ACTION_PATH)) === ProblemReport::ACTION_PATH,
	'it went to the receiving action on the upgrade source', $client->calls[0]['url'] ?? '');
check(strpos($client->calls[0]['body'], 'I pressed save and it broke.') !== false
		&& strpos($client->calls[0]['body'], 'name="bundle"') !== false,
	'the body carries the bundle and the comment');
check($report->get('prr_bundle') === json_encode($report->bundle(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
	'the stored bundle is the one that was sent');

section('Where a report goes');

$spp_url = get_setting_raw('support_url');
harness_defer(function () use ($spp_url) { set_setting_raw('support_url', (string)$spp_url); });
harness_set_setting_mem('upgrade_source', 'https://publishes.example.net/');
harness_set_setting_mem('support_url', 'https://desk.example.org/');
check(ProblemReport::destinationUrl() === 'https://desk.example.org' && ProblemReport::destinationHost() === 'desk.example.org',
	'to the support desk, whatever site the releases come from', ProblemReport::destinationUrl());
$desk_report = ProblemReport::submit($reporter, $inputs, 'Does the desk hear this?', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $desk_report->key);
$last = end($client->calls);
check($last['url'] === 'https://desk.example.org' . ProblemReport::ACTION_PATH && $desk_report->get('prr_destination') === 'desk.example.org',
	'and that is where it is sent and what its row says', $last['url']);
check(SupportChatClient::destinationUrl() === ProblemReport::destinationUrl(), 'the Help panel asks the same site');
harness_set_setting_mem('support_url', 'desk.example.org');
check(ProblemReport::destinationUrl() === 'https://publishes.example.net', 'an address that is not https names no desk: the upgrade source has it');
set_setting_raw('support_url', '');
Globalvars::get_instance()->forget_setting('support_url');
check(ProblemReport::destinationUrl() === 'https://publishes.example.net' && SupportChatClient::destinationUrl() === 'https://publishes.example.net',
	'a blank support desk sends both to the upgrade source');

section('The receiver can ask whether a report came from here');

require_once(PathHelper::getIncludePath('logic/support_origin_confirm_logic.php'));
$code_in = function (string $body): string {
	return preg_match('/name="nonce"\r\n[^\r]*\r\n\r\n([0-9a-f]{48})\r\n/', $body, $m) ? $m[1] : '';
};
$during = array();
$client->meanwhile = function (string $body) use (&$during, $code_in) {
	// Asked while the report is still being sent, twice.
	$during = array($code_in($body), support_origin_confirm_logic(array('nonce' => $code_in($body)))->data,
		support_origin_confirm_logic(array('nonce' => $code_in($body)))->data);
};
$asked = ProblemReport::submit($reporter, $inputs, 'Is it really me?', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $asked->key);
$client->meanwhile = null;
check(strlen($during[0]) === 48 && $during[1]['confirmed'] === true && $during[1]['destination'] === ProblemReport::destinationHost()
		&& $during[1]['version'] === (string)LibraryFunctions::get_joinery_version(),
	'the code it carries is confirmed while it is on its way, naming the host it went to and this site\'s version', json_encode($during));
check($during[2]['confirmed'] === false && $during[2]['version'] === '', 'and only once; a used code says nothing about the site');
$stored = new ProblemReport($asked->key, TRUE);
check($stored->get('prr_nonce_hash') === hash('sha256', $during[0]) && $stored->get('prr_nonce_time') === null
		&& $stored->get('prr_status') === ProblemReport::STATUS_SENT,
	'only its hash is kept, and saving the answer does not make a used code good again');
$sent_code = $code_in($client->calls[0]['body']);
$db->prepare("UPDATE prr_problem_reports SET prr_nonce_time = now() - INTERVAL '1 hour' WHERE prr_problem_report_id = ?")->execute(array((int)$report->key));
check($sent_code !== '' && ProblemReport::consumeNonce($sent_code) === null, 'an hour-old code is not confirmed');
check(ProblemReport::consumeNonce(str_repeat('x', 48)) === null, 'nor is one this site never issued');

$nul = ProblemReport::submit($reporter, $inputs, "I pressed\0 save.", null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $nul->key);
$nul->load();
check($nul->get('prr_comment') === 'I pressed save.', 'a NUL in the description loses nothing after it', json_encode($nul->get('prr_comment')));

section('The admin page shows a report, escaped');

$escaped = ProblemReport::submit($reporter, $inputs, '<script>alert(9)</script> it broke', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $escaped->key);
$session_for_page = SessionControl::get_instance();
$session_for_page->set_api_user((int)$operator->key);
$saved_get = $_GET;
$_GET = array('prr_problem_report_id' => (string)$escaped->key);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/admin/admin_problem_reports';
$page_html = prb_render('adm/admin_problem_reports.php');
$_GET = $saved_get;
$session_for_page->clear_api_user();
check(strpos($page_html, 'RENDER FAILED') === false && strpos($page_html, 'What was sent') !== false,
	'the report page renders', substr($page_html, 0, 200));
check(strpos($page_html, '<script>alert(9)') === false && strpos($page_html, '&lt;script&gt;alert(9)') !== false,
	'the member\'s words are shown escaped');

section('Refusals, retries and the switch');

try {
	ProblemReport::submit($reporter, $inputs, '   ', null);
	check(false, 'an empty description is refused');
} catch (ProblemReportException $e) {
	check(true, 'an empty description is refused');
}

$client->status = 503;
$client->body = '{"api_version":"1.0","errortype":"ServerError","error":"Down for maintenance"}';
$failing = ProblemReport::submit($reporter, $inputs, 'Second report.', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $failing->key);
check($failing->get('prr_status') === ProblemReport::STATUS_FAILED, 'a refusal marks it failed');
check(strpos((string)$failing->get('prr_last_reason'), 'HTTP 503') !== false
		&& strpos((string)$failing->get('prr_last_reason'), 'Down for maintenance') !== false,
	'the reason says what the upgrade source answered', $failing->get('prr_last_reason'));

for ($i = 0; $i < ProblemReport::MAX_ATTEMPTS + 2; $i++) {
	$row = new ProblemReport($failing->key, TRUE);
	if ($row->is_sendable()) {
		$row->send();
	}
}
$row = new ProblemReport($failing->key, TRUE);
check((int)$row->get('prr_attempts') === ProblemReport::MAX_ATTEMPTS && !$row->is_sendable(),
	'retries stop at the limit', 'attempts ' . $row->get('prr_attempts'));

harness_set_setting_mem('problem_reports_send', '0');
$calls_before = count($client->calls);
$kept = ProblemReport::submit($reporter, $inputs, 'Third report.', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $kept->key);
check($kept->get('prr_status') === ProblemReport::STATUS_KEPT && count($client->calls) === $calls_before,
	'with sending switched off, a report is kept here and nothing is sent');
harness_set_setting_mem('problem_reports_send', '1');

// ------------------------------------------------- hearing how it stands

section('The upgrade source\'s answer reaches the reporter');

$client->status = 200;
$client->body = '{"api_version":"1.0","data":{"report_id":4001,"status_token":"' . str_repeat('ab', 16) . '"}}';
$asked_about = ProblemReport::submit($reporter, $inputs, 'It broke again.', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $asked_about->key);
check($asked_about->get('prr_remote_token') === str_repeat('ab', 16), 'the token the upgrade source answered is kept');
check($asked_about->remote_label() === '', 'nothing is said of it before it has been asked about');

$status_calls = function () use ($client) {
	return array_values(array_filter($client->calls, function ($c) { return substr($c['url'], -strlen(ProblemReport::STATUS_PATH)) === ProblemReport::STATUS_PATH; }));
};
$notes_for = function ($user_id) {
	$q = DbConnector::GetPreparedStatement("SELECT ntf_notification_id FROM ntf_notifications WHERE ntf_usr_user_id = ? AND ntf_title LIKE 'The problem you reported%'");
	$q->execute(array((int)$user_id));
	return $q->fetchAll(PDO::FETCH_COLUMN);
};

$client->body = '{"api_version":"1.0","data":{"reports":[{"id":4001,"state":"tracked","fixed_in":null},{"id":999999,"state":"fixed","fixed_in":"0.0.1"},{"id":777,"state":"nonsense"}]}}';
$r = ProblemReport::askStatus();
$calls = $status_calls();
parse_str($calls ? $calls[count($calls) - 1]['body'] : '', $posted);
$pairs = json_decode((string)($posted['reports'] ?? ''), true);
check(count($calls) === 1 && is_array($pairs) && in_array(array('id' => 4001, 'token' => str_repeat('ab', 16)), $pairs, true),
	'it asks the status action about the report, with its token', json_encode($pairs));
check(!in_array(777, array_map('intval', array_column((array)$pairs, 'id')), true), 'a report sent before tokens is not asked about');
$row = new ProblemReport($asked_about->key, TRUE);
check($row->get('prr_remote_state') === 'tracked' && $row->remote_label() === 'Being worked on', 'the answer is kept', (string)$row->get('prr_remote_state'));
check($r['answered'] === 1, 'an answer about a report not asked about, or with an unknown state, is dropped', json_encode($r));
check(ProblemReport::tellFixed() === 0 && $notes_for($member->key) === array(), 'nobody is told while it is being worked on');

$ahead = '999.0.0';
$client->body = '{"api_version":"1.0","data":{"reports":[{"id":4001,"state":"fixed","fixed_in":"' . $ahead . '"}]}}';
ProblemReport::askStatus();
$row = new ProblemReport($asked_about->key, TRUE);
check($row->get('prr_remote_state') === 'fixed' && $row->get('prr_fixed_in') === $ahead && $row->remote_label() === 'Fixed in ' . $ahead, 'fixed, with the version');
check(ProblemReport::tellFixed() === 0 && $notes_for($member->key) === array(), 'the member is not told while this site runs an older version');
$before = count($status_calls());
ProblemReport::askStatus();
check(count($status_calls()) === $before, 'a fixed report is not asked about again');

$row->set('prr_fixed_in', '0.0.1');
$row->save();
check(ProblemReport::tellFixed() === 1, 'once this site runs the fixed version, the reporter is told');
$notes = $notes_for($member->key);
foreach ($notes as $note_id) { harness_register_row('ntf_notifications', 'ntf_notification_id', $note_id); }
check(count($notes) === 1, 'one notification, to the member who reported it', (string)count($notes));
check((new ProblemReport($asked_about->key, TRUE))->get('prr_reporter_told_time') !== null && ProblemReport::tellFixed() === 0, 'and only once');

$client->status = 404;
$client->body = '{"error":"no such action"}';
$older = ProblemReport::submit($reporter, $inputs, 'Another one.', null);
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $older->key);
$older = new ProblemReport($older->key, TRUE);
$older->set('prr_status', ProblemReport::STATUS_SENT);
$older->set('prr_remote_report_id', '4002');
$older->set('prr_remote_token', str_repeat('cd', 16));
$older->save();
$r = ProblemReport::askStatus();
check($r['error'] !== null && strpos($r['error'], 'HTTP 404') !== false && (new ProblemReport($older->key, TRUE))->get('prr_remote_state') === null,
	'an upgrade source that does not answer the question changes nothing', (string)$r['error']);
$client->status = 200;

// A fix is finished before the release that carries it, so the first 'fixed'
// names no version; the release writes it later. A site that stopped asking
// at that first answer never heard the version, and its reporter was never
// told (a person's report on 2026-12-26). So such a report is asked about
// again: once a day, for a week from the first answer, and then left alone.
$hour = 3600;
$day = 86400;
// Put report 4002 where it waits for a version: first heard and last asked
// about so many seconds ago (null: that time is not known).
$waits = function (?int $heard_ago, ?int $asked_ago) use ($older) {
	$row = new ProblemReport($older->key, TRUE);
	$row->set('prr_remote_state', ProblemReport::REMOTE_FIXED);
	$row->set('prr_fixed_in', null);
	$row->set('prr_fixed_heard_time', $heard_ago === null ? null : gmdate('Y-m-d H:i:s', time() - $heard_ago));
	$row->set('prr_fixed_asked_time', $asked_ago === null ? null : gmdate('Y-m-d H:i:s', time() - $asked_ago));
	$row->save();
};
// Run the hourly asking; whether it asked about report 4002.
$asks = function () use ($status_calls) {
	$before = count($status_calls());
	ProblemReport::askStatus();
	$calls = $status_calls();
	if (count($calls) === $before) {
		return false;
	}
	parse_str($calls[count($calls) - 1]['body'], $posted);
	return in_array(4002, array_map('intval', array_column((array)json_decode((string)($posted['reports'] ?? ''), true), 'id')), true);
};
$no_version = '{"api_version":"1.0","data":{"reports":[{"id":4002,"state":"fixed","fixed_in":null}]}}';
$client->body = $no_version;
check($asks() === true, 'a report not yet answered about is asked about');
$row = new ProblemReport($older->key, TRUE);
check($row->get('prr_remote_state') === 'fixed' && $row->get('prr_fixed_in') === null && $row->remote_label() === 'Settled'
	&& $row->get('prr_fixed_heard_time') !== null && $row->get('prr_fixed_asked_time') !== null,
	'fixed with no version yet: kept, with when that was first heard and last asked',
	json_encode(array($row->get('prr_remote_state'), $row->get('prr_fixed_in'), $row->get('prr_fixed_heard_time'), $row->get('prr_fixed_asked_time'))));
check(ProblemReport::tellFixed() === 0, '  nobody is told of a fix with no version');
check($asks() === false, '  it is not asked about again the same hour');
$waits(2 * $day, 22 * $hour);
check($asks() === false, '  nor 22 hours after the last time');
$waits(2 * $day, 24 * $hour);
check($asks() === true, '  a day after the last time it is asked about again');
$row = new ProblemReport($older->key, TRUE);
check(abs(strtotime((string)$row->get('prr_fixed_heard_time') . ' UTC') - (time() - 2 * $day)) < 120
	&& abs(strtotime((string)$row->get('prr_fixed_asked_time') . ' UTC') - time()) < 120,
	'  the week still runs from the first answer, and the last asking is now',
	json_encode(array($row->get('prr_fixed_heard_time'), $row->get('prr_fixed_asked_time'))));
$waits(6 * $day, 2 * $day);
check($asks() === true, '  on the sixth day it is still asked about');
$waits(8 * $day, 2 * $day);
check($asks() === false, '  after a week it is not asked about again');
$row = new ProblemReport($older->key, TRUE);
check($row->get('prr_remote_state') === 'fixed' && $row->get('prr_fixed_in') === null && $row->remote_label() === 'Settled',
	'  and it stays settled, with no version');
$waits(null, null);
check($asks() === true, 'one that stopped being asked about before the times were kept is asked about');
check((new ProblemReport($older->key, TRUE))->get('prr_fixed_heard_time') !== null, '  and its week starts then');
$waits($day, 25 * $hour);
$client->body = '{"api_version":"1.0","data":{"reports":[{"id":4002,"state":"tracked","fixed_in":null}]}}';
check($asks() === true, 'a waiting report can be taken up again');
$row = new ProblemReport($older->key, TRUE);
check($row->get('prr_remote_state') === 'tracked' && $row->get('prr_fixed_heard_time') === null && $row->get('prr_fixed_asked_time') === null,
	'  and then waits for nothing: a later fix starts a week of its own',
	json_encode(array($row->get('prr_remote_state'), $row->get('prr_fixed_heard_time'), $row->get('prr_fixed_asked_time'))));
$client->body = $no_version;
$asks();
$waits($day, 25 * $hour);
$client->body = '{"api_version":"1.0","data":{"reports":[{"id":4002,"state":"fixed","fixed_in":"0.0.1"}]}}';
check($asks() === true, 'the release names the version a day later');
$row = new ProblemReport($older->key, TRUE);
check($row->get('prr_fixed_in') === '0.0.1' && $row->remote_label() === 'Fixed in 0.0.1'
	&& $row->get('prr_fixed_heard_time') === null && $row->get('prr_fixed_asked_time') === null,
	'  it is kept, and nothing more is waited for', json_encode(array($row->get('prr_fixed_in'), $row->get('prr_fixed_heard_time'))));
check(ProblemReport::tellFixed() === 1, '  and the reporter is told');
foreach (array_diff($notes_for($member->key), $notes) as $note_id) { harness_register_row('ntf_notifications', 'ntf_notification_id', $note_id); }
check($asks() === false, '  and the report is not asked about again');

// ------------------------------------------------------- automatic reports

section('The same-fault key');

$base_error = array('kind' => 'Exception', 'file' => 'includes/Thing.php', 'line' => '40', 'message' => 'Row 17 not found',
	'trace' => array('#0 includes/Thing.php(12): Thing->load()', '#1 views/page.php(88): Thing->show()'));
$fp = ProblemReportBundle::fingerprint($base_error);
check(is_string($fp) && strlen($fp) === 32, 'an error with frames has a key');
$moved = $base_error;
$moved['line'] = '52';
$moved['message'] = 'Row 99 not found';
$moved['trace'] = array('#0 includes/Thing.php(19): Thing->load()', '#1 views/page.php(101): Thing->show()');
check(ProblemReportBundle::fingerprint($moved) === $fp, 'line numbers and the message do not split a fault that has frames');
$other_path = $base_error;
$other_path['trace'][1] = '#1 views/other.php(88): Thing->show()';
check(ProblemReportBundle::fingerprint($other_path) !== $fp, 'a different caller is a different fault');
$other_kind = $base_error;
$other_kind['kind'] = 'Database Error';
check(ProblemReportBundle::fingerprint($other_kind) !== $fp, 'a different kind is a different fault');

$bare = array('kind' => 'Exception', 'file' => 'includes/Thing.php', 'message' => "User 'bob' has 3 items (ref 9f8e7d6c5b4a)");
$bare2 = array('kind' => 'Exception', 'file' => 'includes/Thing.php', 'message' => "User 'alice' has 12 items (ref 0a1b2c3d4e5f)");
check(ProblemReportBundle::fingerprint($bare) === ProblemReportBundle::fingerprint($bare2),
	'with no frames, numbers, quoted text and hex runs do not split a fault');
check(ProblemReportBundle::fingerprint($bare) !== ProblemReportBundle::fingerprint(array('kind' => 'Exception', 'file' => 'includes/Thing.php', 'message' => 'Disk full')),
	'with no frames, a different message is a different fault');
check(ProblemReportBundle::fingerprint(array('message' => '')) === null, 'an error naming neither a place nor a message has no key');

section('Which errors are sent automatically');

check(ProblemReport::isUnexpected(new RuntimeException('boom')), 'an ordinary exception is unexpected');
check(!ProblemReport::isUnexpected(new SystemDisplayableError('Enter a date.')), 'a message marked safe to show is not');
check(!ProblemReport::isUnexpected(new SystemAuthenticationError('No permission.')), 'a permission refusal is not');
check(!ProblemReport::isUnexpected(new SystemRowNotFoundError('No such entry in usr_users.')), 'a page asked for a row that is not there is not');
$site_root = dirname(PathHelper::getIncludePath(''), 1);
$outside = tempnam(sys_get_temp_dir(), 'prr_scratch_');
check(ProblemReport::fromOutsideScript('cli', $outside, $site_root), 'a command-line script outside the site is not reported');
check(!ProblemReport::fromOutsideScript('cli', __FILE__, $site_root), 'a command-line script inside the site is');
check(!ProblemReport::fromOutsideScript('fpm-fcgi', $outside, $site_root), 'a web request is, wherever its script is');
check(ProblemReport::fromOutsideScript('cli', '', $site_root), 'code run with php -r is not reported');
check(ProblemReport::fromOutsideScript('cli', 'Standard input code', $site_root), 'code piped into php is not reported');
@unlink($outside);

section('What an automatic report carries');

check(ProblemReportBundle::pathShape('/profile/jane-doe/posts/42?id=7&q=Jane') === '/profile/…/posts/42?id=7&q=Jane',
	'a path is masked to its shape (request() masks the query)', ProblemReportBundle::pathShape('/profile/jane-doe/posts/42?id=7&q=Jane'));
$auto = ProblemReportBundle::automatic($own_error, 'RuntimeException', '/profile/Jane.Doe/edit?id=5&q=secret');
check($auto['scope'] === 'automatic', 'marked automatic');
check(!isset($auto['who']) && !isset($auto['recent_errors']), 'no reporter and no log lines');
check(isset($auto['runtime'], $auto['plugins'], $auto['settings'], $auto['health']), 'the site-wide sections are there');
check($auto['request']['path'] === '/profile/…/edit?id=5&q=…', 'the path is its shape', $auto['request']['path']);
check(!isset($auto['request']['timezone']), 'no time zone');
check($auto['error']['class'] === 'RuntimeException', 'the exception class is carried');
check(ProblemReportBundle::maskQuoted("User 'bob' said \"hi\"") === "User '…' said \"…\"", 'quoted text in a message is masked');

section('An unexpected error starts one automatic report, and recurrences count');

$db = DbConnector::get_instance()->get_db_link();
harness_set_setting_mem('problem_reports_send', '1');
harness_set_setting_mem('problem_reports_auto_send', '0');
$off_id = ErrorReference::log(new RuntimeException('prb automatic off'));
harness_register_row('err_general_errors', 'err_general_error_id', $off_id);
$auto_count = function () use ($db) {
	return (int)$db->query("SELECT COUNT(*) FROM prr_problem_reports WHERE prr_automatic")->fetchColumn();
};
$before = $auto_count();
ErrorReference::log(new RuntimeException('prb automatic off, again'));
check($auto_count() === $before, 'with the switch off, nothing is noted');

harness_set_setting_mem('problem_reports_auto_send', '1');
$test_id = ErrorReference::log(new RuntimeException('prb automatic on, but a test caused it'));
harness_register_row('err_general_errors', 'err_general_error_id', $test_id);
check($auto_count() === $before, 'an error under the test harness is not noted');
check(ProblemReport::fromTest(), 'the harness is loaded, so this process is a test');
$marked = array(ProblemReport::TEST_HEADER => '1', 'SERVER_ADDR' => '203.0.113.5');
check(ProblemReport::requestMarkedAsTest($marked + array('REMOTE_ADDR' => '127.44.3.9')), 'a marked request from the loopback is a test\'s');
check(ProblemReport::requestMarkedAsTest($marked + array('REMOTE_ADDR' => '::1')), 'from the IPv6 loopback too');
check(ProblemReport::requestMarkedAsTest($marked + array('REMOTE_ADDR' => '::ffff:203.0.113.5')), 'from the server\'s own address, however written');
check(ProblemReport::requestMarkedAsTest(array(ProblemReport::TEST_HEADER => '1', 'SERVER_ADDR' => '2001:db8::5', 'REMOTE_ADDR' => '2001:DB8:0::5')),
	'from the server\'s own IPv6 address');
check(!ProblemReport::requestMarkedAsTest($marked + array('REMOTE_ADDR' => '198.51.100.7')), 'a marked request from anywhere else is not');
check(!ProblemReport::requestMarkedAsTest(array('SERVER_ADDR' => '203.0.113.5', 'REMOTE_ADDR' => '127.0.0.1')), 'an unmarked request from the loopback is not');
ProblemReport::noteTestErrors(true);
harness_defer(function () { ProblemReport::noteTestErrors(false); });
/** Thrown from one place, so every call is the same fault. */
function prb_auto_fault($n) {
	return new RuntimeException('prb automatic fault number ' . $n);
}
$first_id = ErrorReference::log(prb_auto_fault(1));
harness_register_row('err_general_errors', 'err_general_error_id', $first_id);
check($auto_count() === $before + 1, 'an unexpected error starts an automatic report');
$auto_id = (int)$db->query("SELECT MAX(prr_problem_report_id) FROM prr_problem_reports WHERE prr_automatic")->fetchColumn();
harness_register_row('prr_problem_reports', 'prr_problem_report_id', $auto_id);
$auto_row = new ProblemReport($auto_id, TRUE);
check($auto_row->get('prr_status') === ProblemReport::STATUS_QUEUED && $auto_row->get('prr_usr_user_id') === null,
	'it waits for the task, with no reporter', $auto_row->get('prr_status'));
check((int)$auto_row->get('prr_occurrences') === 1 && $auto_row->bundle()['scope'] === 'automatic', 'counted once, with an automatic bundle');

$second_id = ErrorReference::log(prb_auto_fault(2));
harness_register_row('err_general_errors', 'err_general_error_id', $second_id);
$auto_row = new ProblemReport($auto_id, TRUE);
check($auto_count() === $before + 1 && (int)$auto_row->get('prr_occurrences') === 2,
	'the same fault again adds to the count and starts nothing new', 'occurrences ' . $auto_row->get('prr_occurrences'));

$wall_id = ErrorReference::log(new SystemDisplayableError('prb a wall, not a bug'));
harness_register_row('err_general_errors', 'err_general_error_id', $wall_id);
check($auto_count() === $before + 1, 'an error with a message safe to show is not noted');

section('Sending an automatic report, then its count');

$client->status = 200;
$client->body = '{"api_version":"1.0","data":{"report_id":888}}';
$calls_before = count($client->calls);
check($auto_row->is_sendable() && $auto_row->send(), 'the task sends it');
$sent_body = $client->calls[$calls_before]['body'] ?? '';
check(strpos($sent_body, '"occurrences":2') !== false && strpos($sent_body, '"scope":"automatic"') !== false,
	'it carries both occurrences and the automatic scope');
$auto_row = new ProblemReport($auto_id, TRUE);
check((int)$auto_row->get('prr_occurrences_sent') === 2 && !$auto_row->is_sendable(), 'what was sent is recorded; nothing is due');

$third_id = ErrorReference::log(prb_auto_fault(3));
harness_register_row('err_general_errors', 'err_general_error_id', $third_id);
$auto_row = new ProblemReport($auto_id, TRUE);
check($auto_row->is_sendable() && $auto_row->unsentOccurrences() === 1, 'a recurrence after sending makes it due again');
$due = new MultiProblemReport(array('sendable' => true));
$ids = array();
foreach ($due as $d) { $ids[] = (int)$d->key; }
check(in_array($auto_id, $ids, true), 'the task\'s list includes it');
$auto_row->send();
$update_body = $client->calls[count($client->calls) - 1]['body'];
check(strpos($update_body, '"occurrences":1') !== false, 'the update carries only the new count');
$auto_row = new ProblemReport($auto_id, TRUE);
check((int)$auto_row->get('prr_occurrences') === 3 && (int)$auto_row->get('prr_occurrences_sent') === 3, 'all three are now heard');
harness_set_setting_mem('problem_reports_auto_send', '0');

section('Retention');

$db->prepare("UPDATE prr_problem_reports SET prr_create_time = now() - INTERVAL '400 days' WHERE prr_problem_report_id = ?")
	->execute(array((int)$kept->key));
$result = ProblemReport::purgeExpired(365);
check(!ProblemReport::check_if_exists((int)$kept->key), 'a report past the window is removed', $result['message']);
check(ProblemReport::check_if_exists((int)$report->key), 'a report inside the window stays');

ProblemReport::useClient(null);
harness_finish();
