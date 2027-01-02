<?php
/** @joinery-test
 * name: bug_reports_intake
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The receiving end of problem reports files what a Joinery site sends and
 * refuses what is not a report.
 *
 * Pins the intake order from plugins/bug_reports/docs/overview.md: a
 * well-formed report is stored with the callback's verdict (verified, version
 * mismatch, unverified; the claimed site is asked about the report's one-time
 * code, and a report with none is unverified), the fourth unverified report
 * from one address in an hour is refused instead of stored, a bad image is
 * noted without refusing the report, an image the disk has no room for is not kept, a bundle that is not a JSON object naming a site is refused,
 * and nothing in a hostile bundle reaches the admin page unescaped.
 *
 * The callback talks to a stand-in client; nothing leaves this box. Skips,
 * saying so, where the plugin is not active: an inactive plugin's classes do
 * not resolve.
 *
 * Writes rbr_received_bug_reports rows and removes them.
 * Run: php plugins/bug_reports/tests/report_intake_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!class_exists('BugReportIntake')) {
	section('Bug Reports intake');
	check(true, 'skipped: the bug_reports plugin is not active on this site (nothing to test)');
	harness_finish();
	return;
}

if (session_id() === '') { @session_start(); }

/**
 * A stand-in for the claimed site: confirms the codes it issued, or fails. It
 * counts every question, so a page asked for is seen too.
 */
class BriStubClient extends SafeHttpClient {
	public $version = '0.8.435';
	public $fail = false;
	public $asked = array();
	public $issued = array();
	public $destination = '';
	public function post(string $url, string $body, array $headers = array()): SafeHttpResponse {
		$this->asked[] = $url;
		if ($this->fail) {
			throw new SafeHttpException('HTTP transport error (28): timed out');
		}
		$known = in_array(json_decode($body, true)['nonce'] ?? '', $this->issued, true);
		return new SafeHttpResponse(200, array(), json_encode(array('api_version' => '1.0', 'data' => array('confirmed' => $known,
			'destination' => $known ? $this->destination : '', 'version' => $known ? $this->version : ''))), $url);
	}
	public function head(string $url, array $headers = array()): SafeHttpResponse {
		$this->asked[] = $url;
		return new SafeHttpResponse(200, array(), '', $url);
	}
}

$client = new BriStubClient();
$bri_code = str_repeat('c0de', 12);
$client->issued = array($bri_code);
$client->destination = ServicesClient::host();
BugReportIntake::useClient($client);
harness_set_setting_mem('bug_reports_notify_email', '');

function bri_bundle(array $overrides = array()) {
	$bundle = array(
		'format' => 1,
		'site'   => array('host' => 'site.example.org', 'version' => '0.8.435'),
		'error'  => array('id' => 12, 'kind' => 'Exception', 'file' => 'logic/x_logic.php', 'line' => '40',
			'message' => 'Something broke', 'hash' => str_repeat('a', 32)),
	);
	return json_encode(array_replace_recursive($bundle, $overrides));
}

function bri_receive($bundle, $ip, $image = null, $nonce = null) {
	global $bri_code;
	$report = BugReportIntake::receive($bundle, 'It broke when I saved.', $image, $ip, null, $nonce ?? $bri_code);
	harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $report->key);
	return $report;
}

/** Render a page in its own scope, so its variables do not overwrite this test's. */
function bri_render($path) {
	ob_start();
	try {
		include PathHelper::getIncludePath($path);
	} catch (\Throwable $e) {
		echo 'RENDER FAILED: ' . $e->getMessage();
	}
	return ob_get_clean();
}

function bri_refused(callable $fn, $status = null) {
	try {
		$fn();
		return false;
	} catch (BugReportRefusal $e) {
		return $status === null || $e->status === $status;
	}
}

$ip = '198.51.100.' . random_int(1, 250);

// ------------------------------------------------------------------ verdicts

section('The callback decides the verdict');

$r = bri_receive(bri_bundle(), $ip);
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_VERIFIED, 'the claimed site confirmed the code and the version: verified');
check(end($client->asked) === 'https://site.example.org' . BugReportIntake::CONFIRM_PATH, 'the callback asked the claimed host, over HTTPS, about the code');
check($r->get('rbr_status') === ReceivedBugReport::STATUS_NEW && $r->get('rbr_error_hash') === str_repeat('a', 32),
	'stored as new, with the error hash that groups it');
check($r->get('rbr_error_location') === 'logic/x_logic.php:40', 'the place is kept for the list');

$client->version = '0.8.400';
$r = bri_receive(bri_bundle(), $ip);
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_MISMATCH
		&& strpos((string)$r->get('rbr_verdict_reason'), '0.8.400') !== false,
	'another version answered: version_mismatch, naming it');

// A report naming a site that did not send it: the site is real and runs the
// claimed version, and does not know the code.
$other_ip = '198.51.100.251';
$client->version = '0.8.435';
$r = bri_receive(bri_bundle(), $other_ip, null, str_repeat('f00d', 12));
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_UNVERIFIED, 'a code the claimed site did not issue: unverified, whatever it runs');
$client->destination = 'elsewhere.example.org';
$r = bri_receive(bri_bundle(), $other_ip);
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_UNVERIFIED
		&& strpos((string)$r->get('rbr_verdict_reason'), 'elsewhere.example.org') !== false,
	'a code the site issued for a report to another host: unverified, naming it');
$client->destination = ServicesClient::host();

// Whatever release a report claims, a code is the only proof of who sent it.
$asked = count($client->asked);
$r = bri_receive(bri_bundle(), $ip, null, '');
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_UNVERIFIED && count($client->asked) === $asked,
	'a report with no code: unverified, and the site is not asked');

$client->fail = true;
$r = bri_receive(bri_bundle(), $ip);
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_UNVERIFIED
		&& strpos((string)$r->get('rbr_verdict_reason'), 'timed out') !== false,
	'a timeout: unverified, saying why');

section('Unverified reports from one address are capped');

$r = bri_receive(bri_bundle(), $ip);
check($r->key > 0, 'the third unverified report from an address is stored');
check(bri_refused(function () use ($ip) { bri_receive(bri_bundle(), $ip); }, 429),
	'the fourth in the hour is refused with 429, not stored');
$client->fail = false;
$r = bri_receive(bri_bundle(), $ip);
check($r->get('rbr_verdict') === ReceivedBugReport::VERDICT_VERIFIED, 'a verified report from the same address is still taken');

// Three an hour is for a network: one IPv6 customer holds a /64 of addresses.
$client->fail = true;
$v6 = '2001:db8:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535));
$taken = function (array $ips): int {
	$taken = 0;
	foreach ($ips as $from) { $taken += bri_refused(function () use ($from) { bri_receive(bri_bundle(), $from); }, 429) ? 0 : 1; }
	return $taken;
};
check($taken(array("$v6::1", "$v6::2", "$v6:9:9:9:9", "$v6::4", "$v6::1")) === 3, 'three from the addresses of one IPv6 network, then no more');
check($taken(array($v6 . '1::1')) === 1 || $taken(array('2001:db8:aaaa:' . dechex(random_int(1, 65535)) . '::1')) === 1, 'the next network is taken');
$one = '2001:db8:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535)) . '::7';
check($taken(array_fill(0, 5, $one)) === 3, 'and one IPv6 address on its own is held to three as well');
$desk_files = function (string $from): int {
	$filed = 0;
	for ($i = 0; $i < 4; $i++) {
		try {
			$r = BugReportIntake::receive(bri_bundle(), 'From support thread #1: it broke.', null, $from, null, '', true);
			harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key);
			$filed++;
		} catch (BugReportRefusal $e) { }
	}
	return $filed;
};
check($desk_files("$v6::8") === 4, 'this site\'s own support desk files past it, for a customer of that same network');
$fresh = '2001:db8:bbbb:' . dechex(random_int(1, 65535)) . '::1';
check($desk_files($fresh) === 4 && BugReportIntake::unverifiedFrom($fresh) === 0, 'and what it files is not counted against that network');
$client->fail = false;

// -------------------------------------------------------------------- shapes

section('What is not a report is refused');

check(bri_refused(function () use ($ip) { bri_receive('not json', $ip); }, 422), 'text that is not JSON: 422');
check(bri_refused(function () use ($ip) { bri_receive('[1,2,3]', $ip); }, 422), 'a JSON list: 422');
check(bri_refused(function () use ($ip) { bri_receive('{"site":{"version":"1.0"}}', $ip); }, 422), 'no host: 422');
check(bri_refused(function () use ($ip) { bri_receive(bri_bundle(array('site' => array('host' => '127.0.0.1'))), $ip); }, 422),
	'an address instead of a host name: 422');
check(bri_refused(function () use ($ip) { bri_receive(bri_bundle(array('site' => array('host' => 'evil.example.org/../x'))), $ip); }, 422),
	'a host carrying a path: 422');
check(bri_refused(function () use ($ip) { bri_receive(bri_bundle(array('site' => array('version' => '<b>1</b>'))), $ip); }, 422),
	'a version that is not a version: 422');
check(bri_refused(function () use ($ip, $bri_code) { BugReportIntake::receive(bri_bundle(), '   ', null, $ip, null, $bri_code); }, 422),
	'no description: 422');

$r = BugReportIntake::receive(bri_bundle(), "It broke\0 on save.", null, $ip, null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key);
$r->load();
check($r->get('rbr_comment') === 'It broke on save.', 'a NUL in the description loses nothing after it', json_encode($r->get('rbr_comment')));

section('A bad image is noted, not fatal');

$r = bri_receive(bri_bundle(), $ip, 'this is not an image');
check($r->key > 0 && !$r->get('rbr_fil_file_id') && strpos((string)$r->get('rbr_image_note'), 'not a PNG') !== false,
	'a non-image is dropped and the row says why');
$r = bri_receive(bri_bundle(), $ip, str_repeat('x', BugReportIntake::IMAGE_MAX_BYTES + 1));
check($r->key > 0 && strpos((string)$r->get('rbr_image_note'), 'larger than 5 MB') !== false,
	'an oversize image is dropped and the row says why');

// A good image, with the disk's free room held still at each answer.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$kept_with = function (int $free) use ($png, $ip): array {
	DiskSpace::readWith(function () use ($free) { return $free; });
	try {
		$r = bri_receive(bri_bundle(), $ip, $png);
	} finally {
		DiskSpace::readWith(null);
	}
	$file = $r->get('rbr_fil_file_id') ? new File((int)$r->get('rbr_fil_file_id'), TRUE) : null;
	$source = $file ? (string)$file->get('fil_source') : '';
	if ($file) { $file->permanent_delete(); }
	return array($r->key > 0, $source, (string)$r->get('rbr_image_note'));
};
check($kept_with(DiskSpace::DEFAULT_FLOOR_BYTES + 1048576) === array(true, BugReportIntake::FILE_SOURCE, ''), 'a good image is kept while the disk has room for it');
$full = $kept_with(DiskSpace::DEFAULT_FLOOR_BYTES);
check($full[0] && $full[1] === '' && strpos($full[2], 'no room') !== false, 'with no room beside the disk\'s reserve it is dropped, and the row says why', json_encode($full));

// ----------------------------------------------------------- hostile content

section('A hostile bundle reaches the admin page escaped');

$hostile = bri_bundle(array('error' => array(
	'message' => '<script>alert(1)</script> for someone@example.com',
	'file'    => '../../../../etc/passwd',
	'kind'    => '<img src=x onerror=alert(2)>',
)));
$r = BugReportIntake::receive($hostile, '<script>alert(3)</script>', null, $ip, null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key);

$admin = make_user('bri_admin', 10);
$session = SessionControl::get_instance();
$session->set_api_user($admin->key);
$_GET = array('rbr_received_bug_report_id' => (string)$r->key);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/plugins/bug_reports/admin/admin_bug_report';
$html = bri_render('plugins/bug_reports/admin/admin_bug_report.php');
$_GET = array('view' => 'grouped');
$list_html = bri_render('plugins/bug_reports/admin/admin_bug_reports.php');
$session->clear_api_user();

check(strpos($html, 'RENDER FAILED') === false && strpos($html, 'What the site sent') !== false,
	'the report page renders', substr($html, 0, 200));
foreach (array('<script>alert(1)', '<script>alert(3)', '<img src=x onerror') as $raw) {
	check(strpos($html, $raw) === false && strpos($list_html, $raw) === false, 'not raw on either page: ' . $raw);
}
check(strpos($html, '&lt;script&gt;alert(3)') !== false, 'the comment is shown, escaped');
check(strpos($list_html, 'RENDER FAILED') === false, 'the grouped list renders');

section('What waits is counted for the header line');

$reader = make_user('bri_reader', 9);
$session->set_api_user($reader->key);
$count = BugReportTracking::count($session);
check($count['needs_you'] > 0 && strpos($count['sentence'], 'need') !== false && $count['url'] === BugReportTracking::LIST_URL,
	'an admin who can read reports is counted for', (string)($count['sentence'] ?? ''));
check(isset(Tracking::counts($session)[BugReportTracking::FAULT]), 'core\'s header line carries the sentence');
$session->clear_api_user();
check(BugReportTracking::count($session)['needs_you'] === 0, 'no one below the reports\' read level is counted for');

section('Automatic reports: one per fault, site and version, with a count');

$client->fail = false;
$client->version = '0.8.435';
$auto_host = 'auto-' . substr(md5(uniqid('', true)), 0, 8) . '.example.org';
$auto_error = array('kind' => 'Exception', 'file' => 'includes/Auto.php', 'line' => '9', 'message' => 'Automatic fault',
	'trace' => array('#0 includes/Auto.php(3): Auto->run()', '#1 serve.php(12): include()'));
$auto_bundle = function ($occurrences, $version = '0.8.435', $line = '9') use ($auto_host, $auto_error) {
	$error = $auto_error;
	$error['line'] = $line;
	return json_encode(array('format' => 1, 'scope' => 'automatic', 'occurrences' => $occurrences,
		'site' => array('host' => $auto_host, 'version' => $version), 'error' => $error));
};
$auto_receive = function ($bundle_json) use ($bri_code) {
	$r = BugReportIntake::receive($bundle_json, '', null, '198.51.100.40', null, $bri_code);
	harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key);
	return $r;
};

$first = $auto_receive($auto_bundle(5));
check((bool)$first->get('rbr_automatic') && (int)$first->get('rbr_occurrences') === 5,
	'an automatic report needs no description, and is stored with its count', 'occurrences ' . $first->get('rbr_occurrences'));
check($first->get('rbr_fingerprint') === ProblemReportBundle::fingerprint($auto_error), 'its fingerprint is computed here');

$again = $auto_receive($auto_bundle(3, '0.8.435', '11'));
$first = new ReceivedBugReport($first->key, TRUE);
check((int)$again->key === (int)$first->key && (int)$first->get('rbr_occurrences') === 8,
	'the same fault from the same site and version adds to the stored report instead of a new one', 'occurrences ' . $first->get('rbr_occurrences'));
$rows_for_host = count(new MultiReceivedBugReport(array('host' => $auto_host)));
check($rows_for_host === 1, 'still one row for the site', $rows_for_host . ' rows');

$first->triage(ReceivedBugReport::STATUS_RESOLVED, 1);
$first = new ReceivedBugReport($first->key, TRUE);
check($first->status() === ReceivedBugReport::STATUS_RESOLVED && $first->get('rbr_closed_time') !== null,
	'Resolve resolves it, saying when', $first->get('rbr_status'));
$auto_receive($auto_bundle(1));
$first = new ReceivedBugReport($first->key, TRUE);
check($first->get('rbr_status') === ReceivedBugReport::STATUS_NEW && $first->get('rbr_closed_time') === null
		&& (int)$first->get('rbr_occurrences') === 9,
	'a resolved report that recurs needs you again', $first->get('rbr_status'));

$bogus = $auto_receive(str_replace('"occurrences":1', '"occurrences":"lots"', $auto_bundle(1)));
$first = new ReceivedBugReport($first->key, TRUE);
check((int)$first->get('rbr_occurrences') === 10, 'a count that is not a number counts as one');

$client->version = '0.8.436';
$newer = $auto_receive($auto_bundle(2, '0.8.436'));
check((int)$newer->key !== (int)$first->key && (int)$newer->get('rbr_occurrences') === 2, 'a newer version is a new report');
$client->version = '0.8.435';

// Anyone can send a report that names any site. What a site confirmed and what
// it did not are two reports, whichever came first.
$standing_host = 'standing-' . $auto_host;
$standing_error = array('file' => 'includes/Standing.php') + $auto_error;
$standing_filed = array();
$standing_send = function (int $n, bool $proven, string $ip) use (&$standing_host, &$standing_filed, $standing_error, $bri_code): ReceivedBugReport {
	$r = BugReportIntake::receive(json_encode(array('format' => 1, 'scope' => 'automatic', 'occurrences' => $n,
		'site' => array('host' => $standing_host, 'version' => '0.8.435'), 'error' => $standing_error)), '', null, $ip, null, $proven ? $bri_code : '');
	if (!isset($standing_filed[$r->key])) { harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key); }
	$standing_filed[$r->key] = true;
	return new ReceivedBugReport($r->key, TRUE);
};
$own = $standing_send(5, true, '198.51.100.41');
$own->triage(ReceivedBugReport::STATUS_RESOLVED, 1);
$forged = $standing_send(1000000, false, '203.0.113.41');
$own = new ReceivedBugReport($own->key, TRUE);
check((int)$forged->key !== (int)$own->key && (int)$own->get('rbr_occurrences') === 5 && $own->get('rbr_status') === ReceivedBugReport::STATUS_RESOLVED,
	'an unconfirmed report naming a site leaves the one that site sent as it was', $own->get('rbr_occurrences') . ' ' . $own->get('rbr_status'));
$allowlisted = $standing_send(2, false, '203.0.113.42');
check((int)$allowlisted->key === (int)$forged->key && (int)$allowlisted->get('rbr_occurrences') === 1000002, 'a second unconfirmed one adds to the first: a site behind an allowlist is one row, not one an hour');
$client->version = '0.8.400';
$mismatch = $standing_send(1, true, '198.51.100.41');
$client->version = '0.8.435';
check((int)$mismatch->key === (int)$own->key && (int)$mismatch->get('rbr_occurrences') === 6, 'a site that upgraded before it sent has confirmed it too', (string)$mismatch->get('rbr_occurrences'));
$standing_host = 'standing-two-' . $auto_host;
$first_in = array($standing_send(1, false, '203.0.113.43'), $standing_send(1, true, '198.51.100.41'));
check((int)$first_in[0]->key !== (int)$first_in[1]->key && $first_in[1]->get('rbr_verdict') === ReceivedBugReport::VERDICT_VERIFIED,
	'a site\'s own report is filed as its own, though a stranger named the fault first', $first_in[1]->get('rbr_verdict'));

$by_member = BugReportIntake::receive(json_encode(array('format' => 1, 'site' => array('host' => $auto_host, 'version' => '0.8.435'),
	'error' => $auto_error)), 'It broke for me too.', null, '198.51.100.40', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $by_member->key);
check((int)$by_member->key !== (int)$first->key && !(bool)$by_member->get('rbr_automatic')
		&& $by_member->get('rbr_fingerprint') === $first->get('rbr_fingerprint'),
	'a member\'s report of the same fault is always stored, in the same group');

try {
	BugReportIntake::receive(json_encode(array('format' => 1, 'site' => array('host' => $auto_host, 'version' => '0.8.435'), 'error' => $auto_error)),
		'', null, '198.51.100.40', null, $bri_code);
	check(false, 'a member\'s report still needs a description');
} catch (BugReportRefusal $e) {
	check(true, 'a member\'s report still needs a description');
}

$group = null;
foreach (ReceivedBugReport::groups(500) as $g) {
	if ($g['hash'] === $first->get('rbr_fingerprint')) { $group = $g; }
}
check($group !== null && (int)$group['reports'] === 3 && (int)$group['occurrences'] === 13,
	'the grouped view counts reports and times seen across versions', json_encode($group));
check(count(new MultiReceivedBugReport(array('group' => (string)$first->get('rbr_fingerprint')))) === 3,
	'the group filter finds every report in the group');

section('Ignore: quiet on the versions already reported, news on a newer one');

$fp = (string)$first->get('rbr_fingerprint');
$state_of = function (string $fp) {
	foreach (ReceivedBugReport::groups('all', 500) as $g) {
		if ($g['hash'] === $fp) { return $g; }
	}
	return null;
};
check(ReceivedBugReport::newest_version(array('0.8.99', '0.8.550', '0.8.436')) === '0.8.550', 'the newest version is by version, not by text');
check(ReceivedBugReport::triage_group($fp, ReceivedBugReport::STATUS_IGNORED, 1) === 3, 'Ignore reaches every report of the fault');
check(ReceivedBugReport::triage_group('', ReceivedBugReport::STATUS_IGNORED, 1) === 0, 'reports with no recorded error are not a fault to triage');
$first = new ReceivedBugReport($first->key, TRUE);
check($first->status() === ReceivedBugReport::STATUS_IGNORED && $first->get('rbr_ignored_through') === '0.8.436',
	'it is ignored through the newest version reported', (string)$first->get('rbr_ignored_through'));
$auto_receive($auto_bundle(4));
$first = new ReceivedBugReport($first->key, TRUE);
check($first->status() === ReceivedBugReport::STATUS_IGNORED && (int)$first->get('rbr_occurrences') === 14,
	'a recurrence adds to the count and the report stays ignored', $first->get('rbr_status'));
$other_host = BugReportIntake::receive(str_replace($auto_host, 'other-' . $auto_host, $auto_bundle(1)), '', null, '198.51.100.40', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $other_host->key);
check($other_host->status() === ReceivedBugReport::STATUS_IGNORED && $other_host->get('rbr_ignored_through') === '0.8.436',
	'another site on a version already reported arrives ignored', $other_host->get('rbr_status'));
$member_again = BugReportIntake::receive(json_encode(array('format' => 1, 'site' => array('host' => $auto_host, 'version' => '0.8.435'),
	'error' => $auto_error)), 'Still broken for me.', null, '198.51.100.40', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $member_again->key);
check($member_again->status() === ReceivedBugReport::STATUS_NEW, 'a member\'s report of an ignored fault still arrives needing you');
$g = $state_of($fp);
check($g !== null && $g['state'] === 'needs_you' && (int)$g['needs_you'] === 1, 'so the fault needs you, for that one report', json_encode($g));
$member_again->triage(ReceivedBugReport::STATUS_IGNORED, 1);
$g = $state_of($fp);
check($g !== null && $g['state'] === 'ignored' && (int)$g['needs_you'] === 0, 'ignoring it again quiets every report', json_encode($g));
$client->version = '0.8.437';
$newer_release = $auto_receive($auto_bundle(1, '0.8.437'));
$client->version = '0.8.435';
$first = new ReceivedBugReport($first->key, TRUE);
check($newer_release->status() === ReceivedBugReport::STATUS_NEW && $first->status() === ReceivedBugReport::STATUS_NEW
		&& $first->get('rbr_ignored_through') === null,
	'the first report from a newer version makes the whole fault new', $newer_release->get('rbr_status') . '/' . $first->get('rbr_status'));

section('Snooze and Reopen');

check(ReceivedBugReport::triage_group($fp, 'snooze_24', 1) > 0, 'Snooze reaches every report of the fault');
$g = $state_of($fp);
check($g !== null && $g['state'] === 'snoozed' && (int)$g['needs_you'] === 0, 'it stands snoozed and needs no one', json_encode($g));
$while_snoozed = $auto_receive($auto_bundle(1, '0.8.435', '9'));
$snoozed_new = BugReportIntake::receive(str_replace($auto_host, 'third-' . $auto_host, $auto_bundle(1)), '', null, '198.51.100.40', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $snoozed_new->key);
check($snoozed_new->status() === ReceivedBugReport::STATUS_SNOOZED, 'a new site\'s report during the snooze arrives snoozed', $snoozed_new->get('rbr_status'));
DbConnector::get_instance()->get_db_link()->prepare("UPDATE rbr_received_bug_reports SET rbr_snooze_until = now() AT TIME ZONE 'UTC' - INTERVAL '1 minute'
	WHERE " . ReceivedBugReport::GROUP_KEY . " = ?")->execute(array($fp));
$first = new ReceivedBugReport($first->key, TRUE);
$g = $state_of($fp);
check($first->status() === ReceivedBugReport::STATUS_NEW && $g['state'] === 'needs_you'
		&& count(new MultiReceivedBugReport(array('needs_you' => true, 'group' => $fp))) === (int)$g['reports'],
	'a snooze that ended reads as needing you, in the report, the group and the count', json_encode($g));
check(ReceivedBugReport::triage_group($fp, ReceivedBugReport::STATUS_RESOLVED, 1) > 0
		&& ReceivedBugReport::triage_group($fp, ReceivedBugReport::STATUS_NEW, 1) > 0 && $state_of($fp)['state'] === 'needs_you',
	'Reopen puts a resolved fault back in Needs you');
try {
	ReceivedBugReport::triage_group($fp, 'snooze_5', 1);
	check(false, 'a snooze that is not offered is refused');
} catch (ReceivedBugReportException $e) {
	check(true, 'a snooze that is not offered is refused');
}

section('The pages offer an incident\'s choices');

$session->set_api_user($admin->key);
$_GET = array('rbr_received_bug_report_id' => (string)$first->key);
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = bri_render('plugins/bug_reports/admin/admin_bug_report.php');
$_GET = array('view' => 'grouped', 'state' => 'needs_you');
$list_html = bri_render('plugins/bug_reports/admin/admin_bug_reports.php');
$session->clear_api_user();
check(strpos($html, 'RENDER FAILED') === false && strpos($html, '>Resolve<') !== false && strpos($html, '>Ignore<') !== false
		&& strpos($html, 'Snooze for') !== false && strpos($html, '>Reopen<') === false,
	'the report page offers Resolve, Ignore and Snooze, and not Reopen while it needs you', substr(strip_tags($html), 0, 300));
check(strpos($list_html, 'RENDER FAILED') === false && strpos($list_html, 'With the selected') !== false
		&& strpos($list_html, 'value="' . $fp . '"') !== false && strpos($list_html, 'Mute') === false,
	'the list ticks faults for one choice, and says nothing of Mute');

section('Following a fault: tracked');

// A made-up tracker stands in for wherever the site follows work.
$trk = 'britest.t' . substr(md5(uniqid('', true)), 0, 6);
$trk_notes = array();
Tracking::tracker($trk, array(
	'label'    => 'Follow it',
	'start'    => function ($source, $ref) { return '/profile/x/track?source=' . rawurlencode($source) . '&ref=' . rawurlencode($ref); },
	'describe' => function ($ref, $session) { return array('label' => 'Thing ' . $ref, 'url' => '/profile/x?c=' . $ref); },
	'note'     => function ($ref, $text) use (&$trk_notes) { $trk_notes[] = $text; },
));
$bri_cleanup_links = function () {
	foreach (array(BugReportTracking::FAULT, BugReportTracking::REPORT) as $source) {
		foreach (new MultiTrackingLink(array('trl_source' => $source)) as $link) {
			if (strpos((string)$link->get('trl_tracker'), 'britest.') === 0) {
				$link->permanent_delete();
			}
		}
	}
};
$bri_cleanup_links();   // anything an earlier run that crashed left behind
register_shutdown_function($bri_cleanup_links);

$trk_host = 'trk-' . substr(md5(uniqid('', true)), 0, 8) . '.example.org';
// A file name of this run's own, so the fault's fingerprint is too.
$trk_file = 'includes/Tracked' . substr(md5(uniqid('', true)), 0, 8) . '.php';
$trk_error = array('kind' => 'Exception', 'file' => $trk_file, 'line' => '7', 'message' => 'Tracked fault',
	'trace' => array('#0 ' . $trk_file . '(3): Tracked->run()'));
$trk_bundle = function ($version, $automatic = true, $host = null) use ($trk_host, $trk_error) {
	$b = array('format' => 1, 'occurrences' => 1, 'site' => array('host' => $host ?: $trk_host, 'version' => $version), 'error' => $trk_error);
	if ($automatic) { $b['scope'] = 'automatic'; }
	return json_encode($b);
};
$trk_receive = function ($bundle_json, $comment = '') use ($bri_code) {
	$r = BugReportIntake::receive($bundle_json, $comment, null, '198.51.100.41', null, $bri_code);
	harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $r->key);
	return $r;
};
$client->version = '0.8.700';
$t1 = $trk_receive($trk_bundle('0.8.700'));
$tfp = (string)$t1->get('rbr_fingerprint');
$state_of = function ($id) { return (string)(new ReceivedBugReport($id, TRUE))->get('rbr_status'); };

$session->set_api_user($admin->key);
$d = Tracking::describe(BugReportTracking::FAULT, $tfp, $session);
check($d !== null && strpos($d['title'], 'Tracked fault') !== false && strpos($d['text'], $trk_file . ':7') !== false && $d['state'] === 'Needs you',
	'a reader gets the fault described: title, where, how it stands', json_encode($d));
$inbox = array_filter(Tracking::inbox($session, 500), function ($r) use ($tfp) { return $r['ref'] === $tfp; });
check(count($inbox) === 1, 'the fault is in the inbox while it needs someone');
$session->clear_api_user();
check(Tracking::describe(BugReportTracking::FAULT, $tfp, $session) === null, 'someone who cannot read reports gets nothing');

Tracking::link(BugReportTracking::FAULT, $tfp, $trk, '900', (int)$admin->key);
check($state_of($t1->key) === 'tracked', 'linking sets the fault tracked');
$session->set_api_user($admin->key);
$inbox = array_filter(Tracking::inbox($session, 500), function ($r) use ($tfp) { return $r['ref'] === $tfp; });
check(count($inbox) === 0, 'a tracked fault is out of the inbox');
$refusal = '';
try { Tracking::triage(BugReportTracking::FAULT, $tfp, 'resolved', $session); } catch (TrackingException $e) { $refusal = $e->getMessage(); }
check($refusal !== '' && $state_of($t1->key) === 'tracked', 'a tracked fault cannot be settled from the inbox', $refusal);
check(ReceivedBugReport::triage_group($tfp, 'resolved', (int)$admin->key) === 0 && $state_of($t1->key) === 'tracked', 'nor by a triage choice on its own page');

$_GET = array('rbr_received_bug_report_id' => (string)$t1->key);
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = bri_render('plugins/bug_reports/admin/admin_bug_report.php');
check(strpos($html, 'RENDER FAILED') === false && strpos($html, '>Unlink<') !== false && strpos($html, 'Followed on') !== false
		&& strpos($html, '>Resolve<') === false && strpos($html, 'Snooze for') === false,
	'its page says where it is followed and offers only Unlink', substr(strip_tags($html), 0, 300));
$_GET = array('view' => 'grouped', 'state' => 'tracked');
$list_html = bri_render('plugins/bug_reports/admin/admin_bug_reports.php');
check(strpos($list_html, 'RENDER FAILED') === false && strpos($list_html, 'Thing 900') !== false && strpos($list_html, '>Unlink<') !== false
		&& strpos($list_html, 'name="groups[]" value="' . $tfp . '"') === false,
	'the Tracked tab lists it with where and Unlink, and no tick');
$session->clear_api_user();

$t2 = $trk_receive($trk_bundle('0.8.701'));
check((string)$t2->get('rbr_status') === 'tracked', 'an automatic report of a tracked fault is filed tracked');
$trk_notes = array();
$t3 = $trk_receive($trk_bundle('0.8.700', false), 'It broke for me too.');
check((string)$t3->get('rbr_status') === 'tracked', 'a person\'s report of a tracked fault is filed tracked');
check(count($trk_notes) === 1 && strpos($trk_notes[0], 'It broke for me too.') !== false && strpos($trk_notes[0], $trk_host) !== false,
	'and their words go where the fault is followed', implode(' | ', $trk_notes));

section('Fixed in a release');

Tracking::released($trk, '900', '0.8.705');
$r1 = new ReceivedBugReport($t1->key, TRUE);
check((string)$r1->get('rbr_status') === 'resolved' && (string)$r1->get('rbr_fixed_in') === '0.8.705', 'a release resolves the fault, fixed in that version');
$session->set_api_user($admin->key);
$d = Tracking::describe(BugReportTracking::FAULT, $tfp, $session);
$session->clear_api_user();
check($d !== null && $d['state'] === 'Resolved, fixed in 0.8.705', 'and says so', (string)($d['state'] ?? ''));

$before = (int)$r1->get('rbr_occurrences');
$trk_receive($trk_bundle('0.8.700'));
$r1 = new ReceivedBugReport($t1->key, TRUE);
check((string)$r1->get('rbr_status') === 'resolved' && (int)$r1->get('rbr_occurrences') === $before + 1,
	'the same site, still on the old version, adds to the count and stays resolved');
$other_old = $trk_receive($trk_bundle('0.8.702', true, 'other-' . $trk_host));
check((string)$other_old->get('rbr_status') === 'resolved' && (string)$other_old->get('rbr_fixed_in') === '0.8.705',
	'another site on an older version is filed resolved, with the fix\'s version');
$trk_notes = array();
$newer = $trk_receive($trk_bundle('0.8.706'));
check((string)$newer->get('rbr_status') === 'new', 'a report from a version that has the fix makes the fault new');
check(count($trk_notes) === 1 && strpos($trk_notes[0], 'after the fix in 0.8.705') !== false, 'and where it was followed hears the fix did not hold', implode(' | ', $trk_notes));

section('Finished, reopened, unlinked');

$f_error = $trk_error;
$f_error['file'] = str_replace('Tracked', 'Second', $trk_file);
$f_error['trace'] = array('#0 ' . $f_error['file'] . '(3): Second->run()');
$f1 = $trk_receive(json_encode(array('format' => 1, 'scope' => 'automatic', 'occurrences' => 1,
	'site' => array('host' => $trk_host, 'version' => '0.8.700'), 'error' => $f_error)));
$ffp = (string)$f1->get('rbr_fingerprint');
Tracking::link(BugReportTracking::FAULT, $ffp, $trk, '901', (int)$admin->key);
Tracking::finished($trk, '901');
$r = new ReceivedBugReport($f1->key, TRUE);
check((string)$r->get('rbr_status') === 'resolved' && $r->get('rbr_fixed_in') === null, 'finishing with no release resolves the fault, as a person\'s Resolve does');
Tracking::reopened($trk, '901');
check($state_of($f1->key) === 'tracked', 'reopening where it is followed makes it tracked again');
Tracking::unlink(BugReportTracking::FAULT, $ffp);
check($state_of($f1->key) === 'new', 'unlinking puts it back in Needs you');

section('A message with no recorded error is its own ticket');

$lone = BugReportIntake::receive(json_encode(array('format' => 1, 'site' => array('host' => $trk_host, 'version' => '0.8.700'))), 'The events page confuses me.', null, '198.51.100.41', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $lone->key);
check(BugReportTracking::ticket_of($lone) === array(BugReportTracking::REPORT, (string)(int)$lone->key), 'it is followed by its own id');
$session->set_api_user($admin->key);
$d = Tracking::describe(BugReportTracking::REPORT, (string)(int)$lone->key, $session);
$session->clear_api_user();
check($d !== null && $d['title'] === 'The events page confuses me.', 'described by the member\'s words');
Tracking::link(BugReportTracking::REPORT, (string)(int)$lone->key, $trk, '902', (int)$admin->key);
check($state_of($lone->key) === 'tracked', 'linking sets it tracked');
Tracking::finished($trk, '902');
check($state_of($lone->key) === 'resolved', 'finishing resolves it');

section('A suggestion');

$sug_error = array('id' => 5, 'kind' => 'Exception', 'file' => 'logic/y_logic.php', 'line' => '7', 'message' => 'Should not group', 'hash' => str_repeat('c', 32));
$sug = BugReportIntake::receive(json_encode(array('format' => 1, 'kind' => 'suggestion', 'scope' => 'member',
	'site' => array('host' => $trk_host, 'version' => '0.8.700'), 'error' => $sug_error)), 'Let me sort events by place.', null, '198.51.100.42', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $sug->key);
$sug = new ReceivedBugReport($sug->key, TRUE);
check($sug->is_suggestion() && $sug->get('rbr_kind') === 'suggestion', 'it is stored as a suggestion');
check($sug->get('rbr_fingerprint') === null && $sug->get('rbr_error_hash') === null && $sug->get('rbr_error_message') === null,
	'whatever error section came with it is not filed: it belongs to no fault');
check(BugReportTracking::ticket_of($sug) === array(BugReportTracking::REPORT, (string)(int)$sug->key), 'it is one item on its own');
check($state_of($sug->key) === 'new', 'it arrives needing someone');
$session->set_api_user($admin->key);
$d = Tracking::describe(BugReportTracking::REPORT, (string)(int)$sug->key, $session);
$session->clear_api_user();
check($d !== null && $d['title'] === 'Suggestion: Let me sort events by place.', 'its title says it is a suggestion', (string)($d['title'] ?? ''));

$odd = BugReportIntake::receive(json_encode(array('format' => 1, 'kind' => 'praise', 'site' => array('host' => $trk_host, 'version' => '0.8.700'))), 'Nice.', null, '198.51.100.42', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $odd->key);
check((new ReceivedBugReport($odd->key, TRUE))->get('rbr_kind') === 'problem', 'any other kind is filed as a problem');
check($lone->get('rbr_kind') === 'problem' || (new ReceivedBugReport($lone->key, TRUE))->get('rbr_kind') === 'problem', 'a bundle with no kind (an older sender) is a problem');

$auto_sug = json_decode($trk_bundle('0.8.701'), true);
$auto_sug['kind'] = 'suggestion';
$auto_row = BugReportIntake::receive(json_encode($auto_sug), '', null, '198.51.100.42', null, $bri_code);
harness_register_row('rbr_received_bug_reports', 'rbr_received_bug_report_id', $auto_row->key);
check((new ReceivedBugReport($auto_row->key, TRUE))->get('rbr_kind') === 'problem', 'an automatic report is never a suggestion');

section('A sender asks how its report stands');

$tok = (string)(new ReceivedBugReport($sug->key, TRUE))->get('rbr_status_token');
check((bool)preg_match('/^[0-9a-f]{32}$/', $tok), 'a person\'s report is given a token');
check((new ReceivedBugReport($auto_row->key, TRUE))->get('rbr_status_token') === null, 'an automatic report is given none');
$ask = function (array $pairs) { return ReceivedBugReport::statuses($pairs); };
check($ask(array(array('id' => (int)$sug->key, 'token' => $tok))) === array(array('id' => (int)$sug->key, 'state' => 'open', 'fixed_in' => null)), 'new is open');
check($ask(array(array('id' => (int)$sug->key, 'token' => str_repeat('0', 32)))) === array(), 'a wrong token answers as an unknown id');
check($ask(array(array('id' => (int)$auto_row->key, 'token' => str_repeat('0', 32)), array('id' => 'x', 'token' => $tok), 'junk', array('id' => (int)$sug->key))) === array(),
	'a report with no token, and anything that is not a pair, answer nothing');
Tracking::link(BugReportTracking::REPORT, (string)(int)$sug->key, $trk, '903', (int)$admin->key);
check($ask(array(array('id' => (string)(int)$sug->key, 'token' => $tok)))[0]['state'] === 'tracked', 'followed is tracked');
Tracking::released($trk, '903', '0.8.760');
check($ask(array(array('id' => (int)$sug->key, 'token' => $tok))) === array(array('id' => (int)$sug->key, 'state' => 'fixed', 'fixed_in' => '0.8.760')), 'released is fixed, with the version');
$session->set_api_user($admin->key);
(new ReceivedBugReport($odd->key, TRUE))->triage('ignored', (int)$admin->key);
$session->clear_api_user();
$odd_tok = (string)(new ReceivedBugReport($odd->key, TRUE))->get('rbr_status_token');
check($ask(array(array('id' => (int)$odd->key, 'token' => $odd_tok)))[0]['state'] === 'closed', 'ignored is closed');
$many = array();
for ($i = 0; $i < 60; $i++) { $many[] = array('id' => 900000000 + $i, 'token' => str_repeat('0', 32)); }
$many[] = array('id' => (int)$sug->key, 'token' => $tok);
check($ask($many) === array(), 'only the first ' . ReceivedBugReport::STATUS_ASK_MAX . ' pairs of a question are read');

require_once(PathHelper::getIncludePath('plugins/bug_reports/logic/report_status_logic.php'));
$_SERVER['REMOTE_ADDR'] = '198.51.100.42';
$res = report_status_logic(array('reports' => json_encode(array(array('id' => (int)$sug->key, 'token' => $tok)))));
check($res->error === null && ($res->data['reports'][0]['state'] ?? '') === 'fixed', 'the action answers the same', json_encode($res->data));
check(report_status_logic(array('reports' => 'not json'))->error !== null, 'and refuses what is not a list');

$bri_cleanup_links();
BugReportIntake::useClient(null);
harness_finish();
