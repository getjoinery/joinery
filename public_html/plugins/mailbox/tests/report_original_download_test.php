<?php
/** @joinery-test
 * name: report_original_download
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 180
 */
/**
 * The Download original button on the deliverability reports page
 * (specs/agent_words_outbox_email_window.md WP5, B26-B28), over the real
 * page:
 *
 *   - a level 6 admin sees the page (personal:read) and is refused the
 *     download (personal:write), with nothing served and no download row;
 *   - a parsed row's id, a deleted row's id, a row on a deleted domain and an
 *     unknown id each get the page's not-found;
 *   - a level 8 admin gets the bytes, with exactly the three named headers and
 *     a file name made of the row id only, and an event row is written;
 *   - the page shows the reason and shape escaped, and flags a cut original.
 *
 * Run: php tests/run.php db --filter=report_original_download
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
harness_http_boot($argv);

if (!class_exists('DeliverabilityReportDownload')) {
	section('report original download');
	harness_skip('the mailbox plugin is not active');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$suffix = strtoupper(LibraryFunctions::random_string(6));
$url = '/plugins/mailbox/admin/admin_mailbox_reports';

$mk_domain = function (bool $deleted) use ($suffix) {
	$d = new InboundEmailDomain(NULL);
	$d->set('ied_domain', 'rod-' . strtolower($suffix) . ($deleted ? '-gone' : '') . '.invalid');
	$d->set('ied_is_enabled', true);
	$d->save();
	$d->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($d->key));
	if ($deleted) {
		DbConnector::get_instance()->get_db_link()->prepare('UPDATE ied_inbound_email_domains SET ied_delete_time = now() WHERE ied_inbound_email_domain_id = ?')
			->execute(array(intval($d->key)));
	}
	return $d;
};
$dom = $mk_domain(false);
$gone = $mk_domain(true);

$mk_report = function (InboundEmailDomain $d, string $status, bool $deleted, string $raw, bool $cut = false) use ($db) {
	$st = $db->prepare("INSERT INTO dvr_deliverability_reports (dvr_ied_inbound_email_domain_id, dvr_kind, dvr_report_id,"
		. " dvr_parse_status, dvr_raw_report, dvr_raw_cut, dvr_unread_reason, dvr_payload_name, dvr_parse_error, dvr_delete_time)"
		. " VALUES (?, 'unknown', ?, ?, ?, ?, 'unknown_structure', ?, ?, " . ($deleted ? 'now()' : 'NULL') . ")"
		. " RETURNING dvr_deliverability_report_id");
	$st->execute(array(intval($d->key), 'rod-' . bin2hex(random_bytes(8)), $status, $raw, $cut ? 'true' : 'false',
		'x!y!1!2.xml.gz<script>alert(1)</script>', 'The attachment <b>opened</b>'));
	$id = (int)$st->fetchColumn();
	harness_register_row('dvr_deliverability_reports', 'dvr_deliverability_report_id', $id);
	return $id;
};
$raw = "From: Someone <someone@example.org>\r\nSubject: Report domain: x Submitter: y\r\n\r\nRAW-" . $suffix . " body\r\n";
$unread = $mk_report($dom, 'unparsed', false, $raw, true);
$parsed = $mk_report($dom, 'parsed', false, $raw);
$deleted = $mk_report($dom, 'failed', true, $raw);
$on_gone = $mk_report($gone, 'failed', false, $raw);

$jars = array();
$users = array();
foreach (array(6, 8) as $level) {
	$user = make_user($suffix . 'R' . $level, $level);
	$users[$level] = $user;
	$jar = harness_jar_new('rod' . $level);
	if (harness_web_login($jar, $user->get('usr_email'), 'TestPassword_' . $suffix . 'R' . $level) === null) {
		check(false, "a level $level user signs in");
		harness_finish();
	}
	$jars[$level] = $jar;
}
$downloads = function () use ($db, $users) {
	$q = $db->prepare('SELECT evl_event_log_id, evl_usr_user_id, evl_note FROM evl_event_logs WHERE evl_event = ? AND evl_usr_user_id IN (?, ?)');
	$q->execute(array(DeliverabilityReportDownload::EVENT, (int)$users[6]->key, (int)$users[8]->key));
	$rows = $q->fetchAll(PDO::FETCH_ASSOC);
	foreach ($rows as $r) {
		harness_register_row('evl_event_logs', 'evl_event_log_id', (int)$r['evl_event_log_id']);
	}
	return $rows;
};
$post = function (int $level, int $id) use ($jars, $url) {
	return harness_request('POST', $url, array('jar' => $jars[$level], 'accept' => null, 'follow' => false, 'encode' => 'form',
		'body' => array('action' => DeliverabilityReportDownload::ACTION, 'dvr_deliverability_report_id' => $id)));
};
$header = function (array $r, string $name): array {
	$out = array();
	foreach ($r['headers'] as $h) {
		if (stripos($h, $name . ':') === 0) $out[] = trim(substr($h, strlen($name) + 1));
	}
	return $out;
};

section('A level 6 admin sees the page and is refused the download');
$page = harness_request('GET', $url . '?domain_id=' . intval($dom->key) . '&window=7', array('jar' => $jars[6], 'accept' => null));
check($page['status'] === 200 && strpos($page['body'], 'Reports received') !== false, 'the page opens at level 6', (string)$page['status']);
check(strpos($page['body'], 'Download original') !== false, 'the button is shown, marked as needing a higher level');
$r = $post(6, $unread);
check($r['status'] === 403 && strpos($r['body'], 'RAW-' . $suffix) === false, 'the download is refused, nothing served', (string)$r['status']);
check(count($downloads()) === 0, 'and no download row is written');

section('Rows with nothing to serve are the page\'s not-found');
foreach (array('a parsed row' => $parsed, 'a deleted row' => $deleted, 'a row on a deleted domain' => $on_gone, 'an unknown id' => 999999999) as $what => $id) {
	$r = $post(8, $id);
	check($r['status'] === 404 && strpos($r['body'], 'RAW-' . $suffix) === false, $what . ': not found', (string)$r['status']);
}
check(count($downloads()) === 0, 'none of them wrote a download row');

section('A level 8 admin downloads the original');
$r = $post(8, $unread);
check($r['status'] === 200 && $r['body'] === $raw, 'the bytes are the kept original, unchanged', $r['status'] . ' ' . strlen($r['body']));
check($header($r, 'Content-Type') === array('application/octet-stream'), 'Content-Type: application/octet-stream',
	json_encode($header($r, 'Content-Type')));
check($header($r, 'X-Content-Type-Options') === array('nosniff'), 'X-Content-Type-Options: nosniff');
check($header($r, 'Content-Disposition') === array('attachment; filename="report-' . $unread . '.eml"'),
	'Content-Disposition names the file from the id only', json_encode($header($r, 'Content-Disposition')));
check(strpos($r['header_string'], 'someone@example.org') === false && strpos($r['header_string'], 'Report domain') === false
	&& strpos($r['header_string'], 'RAW-') === false, 'nothing from the message is in any header');
$rows = $downloads();
check(count($rows) === 1 && (int)$rows[0]['evl_usr_user_id'] === (int)$users[8]->key
	&& strpos((string)$rows[0]['evl_note'], (string)$unread) !== false, 'one event row: who, and which report', json_encode($rows));

section('The page escapes what a stranger wrote, and flags a cut original');
$page = harness_request('GET', $url . '?domain_id=' . intval($dom->key) . '&window=7', array('jar' => $jars[8], 'accept' => null));
check(strpos($page['body'], '<script>alert(1)</script>') === false && strpos($page['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') !== false,
	'the part name is escaped');
check(strpos($page['body'], 'The attachment <b>opened</b>') === false, 'the free-text error is escaped');
check(strpos($page['body'], 'unknown_structure') !== false, 'the reason word is shown');
check(strpos($page['body'], 'Cut at 4 MB') !== false, 'a cut original says so beside its button');
check(strpos($page['body'], 'may contain someone') !== false, 'the confirm text says the file may contain a message');

harness_finish();
