<?php
/** @joinery-test
 * name: deliverability_report_ingest
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Deliverability report filing (specs/deliverability_report_ingest.md).
 *
 * The end-to-end ingest behavior the safe-tier suite cannot cover: a report
 * arriving at a hosted domain is FILED — dvr/dvs rows, transaction-log entry
 * — and never becomes a mailbox message (D3/D8); a provider retry dedups on
 * the report identity (D6); a report about an unhosted domain is discarded
 * (D9); an unreadable report keeps its raw for diagnosis (D6); ordinary mail
 * still stores; the D7 notice fires once for a new unaligned source, stays
 * silent for a known one, and fires once more on a sharp volume jump; and the
 * deferred relay-sealed path (D2's second plaintext moment) files at unlock and
 * removes its pending row.
 *
 * WP4 of specs/agent_words_outbox_email_window.md: an unread report says why,
 * one compiled word per way a part fails to open, with the shape of the last
 * part tried (name and type capped, the real size, the first four bytes), the
 * sender's domain and whether the kept original was cut; the free-text error
 * states the same reason, never a catch-all.
 *
 * Run: php tests/run.php db --filter=deliverability_report_ingest
 *
 * @version 1.3 - how many attachments of one message are tried, and which first
 * @version 1.2 - the Setup row and the Logs tab lead to the reports page
 * @version 1.1 - one test per unread reason word, the shape columns, the cut original
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/DeliverabilityReportIngest.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/deliverability_reports_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/deliverability_report_sources_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_logs_class.php'));
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));

$db = DbConnector::get_instance()->get_db_link();
$router = new InboundEmailRouter();

function dvi_domain(string $level = 'standard', bool $relay_seal = false): InboundEmailDomain {
	$dom = new InboundEmailDomain(NULL);
	$dom->set('ied_domain', 'dvi-' . bin2hex(random_bytes(4)) . '.example');
	$dom->set('ied_is_enabled', true);
	$dom->set('ied_security_level', $level);
	$dom->set('ied_relay_seals_to_owner', $relay_seal);
	$dom->set('ied_catch_all_mode', 'store');
	$dom->save();
	$dom->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom->key));
	return $dom;
}

/** An RFC 7489 aggregate XML about $domain from $org, one unaligned source. */
function dvi_xml(string $domain, string $org, string $report_id, string $ip, int $count): string {
	return '<?xml version="1.0" encoding="UTF-8" ?><feedback>'
		. '<report_metadata><org_name>' . $org . '</org_name>'
		. '<email>reports@' . $org . '</email>'
		. '<report_id>' . $report_id . '</report_id>'
		. '<date_range><begin>1787356800</begin><end>1787443199</end></date_range></report_metadata>'
		. '<policy_published><domain>' . $domain . '</domain><p>reject</p></policy_published>'
		. '<record><row><source_ip>' . $ip . '</source_ip><count>' . $count . '</count>'
		. '<policy_evaluated><disposition>reject</disposition><dkim>fail</dkim><spf>fail</spf></policy_evaluated></row>'
		. '<identifiers><header_from>' . $domain . '</header_from></identifiers>'
		. '<auth_results><spf><domain>elsewhere.example</domain><result>fail</result></spf></auth_results>'
		. '</record></feedback>';
}

/** A carrier email delivering $payload as a gzipped aggregate attachment. */
function dvi_carrier(string $domain, string $org, string $report_id, string $payload): string {
	$boundary = 'dvi_' . bin2hex(random_bytes(4));
	$name = $org . '!' . $domain . '!1787356800!1787443199.xml.gz';
	return "From: Reporter <noreply@" . $org . ">\r\n"
		. "To: <postmaster@" . $domain . ">\r\n"
		. "Subject: Report domain: " . $domain . " Submitter: " . $org . " Report-ID: " . $report_id . "\r\n"
		. "Message-ID: <" . bin2hex(random_bytes(6)) . "@" . $org . ">\r\n"
		. "Date: Sun, 24 Aug 2026 10:00:00 +0000\r\n"
		. "MIME-Version: 1.0\r\n"
		. "Content-Type: multipart/mixed; boundary=\"" . $boundary . "\"\r\n\r\n"
		. "--" . $boundary . "\r\nContent-Type: text/plain\r\n\r\nAttached.\r\n"
		. "--" . $boundary . "\r\n"
		. "Content-Type: application/gzip; name=\"" . $name . "\"\r\n"
		. "Content-Disposition: attachment; filename=\"" . $name . "\"\r\n"
		. "Content-Transfer-Encoding: base64\r\n\r\n"
		. chunk_split(base64_encode(gzencode($payload)), 76, "\r\n")
		. "--" . $boundary . "--\r\n";
}

/**
 * A carrier whose attachments are $parts, each [name, bytes, type], sent as
 * they are (no compression added): the bytes a part holds are the test.
 */
function dvi_carrier_parts(string $domain, string $org, array $parts): string {
	$boundary = 'dvi_' . bin2hex(random_bytes(4));
	$out = "From: Reporter <noreply@" . $org . ">\r\n"
		. "To: <postmaster@" . $domain . ">\r\n"
		. "Subject: Report domain: " . $domain . " Submitter: " . $org . " Report-ID: " . bin2hex(random_bytes(4)) . "\r\n"
		. "Message-ID: <" . bin2hex(random_bytes(6)) . "@" . $org . ">\r\n"
		. "Date: Sun, 24 Aug 2026 10:00:00 +0000\r\n"
		. "MIME-Version: 1.0\r\n"
		. "Content-Type: multipart/mixed; boundary=\"" . $boundary . "\"\r\n\r\n"
		. "--" . $boundary . "\r\nContent-Type: text/plain\r\n\r\nAttached.\r\n";
	foreach ($parts as list($name, $bytes, $type)) {
		$out .= "--" . $boundary . "\r\n"
			. "Content-Type: " . $type . "; name=\"" . $name . "\"\r\n"
			. "Content-Disposition: attachment; filename=\"" . $name . "\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. chunk_split(base64_encode($bytes), 76, "\r\n");
	}
	return $out . "--" . $boundary . "--\r\n";
}

/** File $raw at $dom and return the one new report row it made, or null. */
function dvi_file_one(PDO $db, InboundEmailRouter $router, InboundEmailDomain $dom, string $raw): ?array {
	$before = array_map('intval', dvi_register_reports($db, intval($dom->key)));
	$router->processEmail($raw, 'postmaster@' . strtolower($dom->get('ied_domain')));
	$after = array_map('intval', dvi_register_reports($db, intval($dom->key)));
	$new = array_values(array_diff($after, $before));
	if (count($new) !== 1) {
		return null;
	}
	$q = $db->prepare("SELECT dvr_deliverability_report_id, dvr_source_count, dvr_parse_status, dvr_kind, dvr_unread_reason, dvr_parse_error, dvr_sender_domain, dvr_payload_name,"
		. " dvr_payload_type, dvr_payload_size, dvr_payload_magic, dvr_raw_cut, length(dvr_raw_report) AS raw_len"
		. " FROM dvr_deliverability_reports WHERE dvr_deliverability_report_id = ?");
	$q->execute(array($new[0]));
	return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function dvi_register_reports(PDO $db, int $domain_id): array {
	$q = $db->prepare("SELECT dvr_deliverability_report_id FROM dvr_deliverability_reports WHERE dvr_ied_inbound_email_domain_id = ?");
	$q->execute(array($domain_id));
	$ids = $q->fetchAll(PDO::FETCH_COLUMN, 0);
	foreach ($ids as $id) {
		$s = $db->prepare("SELECT dvs_deliverability_report_source_id FROM dvs_deliverability_report_sources WHERE dvs_dvr_deliverability_report_id = ?");
		$s->execute(array($id));
		foreach ($s->fetchAll(PDO::FETCH_COLUMN, 0) as $sid) {
			harness_register_row('dvs_deliverability_report_sources', 'dvs_deliverability_report_source_id', intval($sid));
		}
		harness_register_row('dvr_deliverability_reports', 'dvr_deliverability_report_id', intval($id));
	}
	return $ids;
}

function dvi_register_logs(PDO $db, int $domain_id): void {
	$q = $db->prepare("SELECT iel_inbound_email_log_id FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ?");
	$q->execute(array($domain_id));
	foreach ($q->fetchAll(PDO::FETCH_COLUMN, 0) as $id) {
		harness_register_row('iel_inbound_email_logs', 'iel_inbound_email_log_id', intval($id));
	}
}

function dvi_message_count(PDO $db, int $domain_id): int {
	$q = $db->prepare("SELECT COUNT(*) FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ?");
	$q->execute(array($domain_id));
	return (int)$q->fetchColumn();
}

$notices = array();
DeliverabilityReportIngest::$notice_capture = function ($domain, $notable) use (&$notices) {
	$notices[] = $notable;
};

section('A report arriving at a hosted domain is filed, not delivered');

$dom = dvi_domain();
$name = strtolower($dom->get('ied_domain'));
$raw1 = dvi_carrier($name, 'reporter.example', 'rpt-001', dvi_xml($name, 'reporter.example', 'rpt-001', '203.0.113.50', 4));

$exit = $router->processEmail($raw1, 'postmaster@' . $name);
check($exit === 0, 'ingest accepts the report', 'exit ' . var_export($exit, true));
check(dvi_message_count($db, intval($dom->key)) === 0,
	'D3/D8: no mailbox message exists — counters describe human mail');

$report_ids = dvi_register_reports($db, intval($dom->key));
check(count($report_ids) === 1, 'one report row filed', count($report_ids) . ' rows');
$rpt = new DeliverabilityReport(intval($report_ids[0]), TRUE);
check($rpt->get('dvr_parse_status') === DeliverabilityReport::PARSE_PARSED, 'parsed', $rpt->get('dvr_parse_status'));
check((string)$rpt->get('dvr_raw_report') === '', 'D6: a parsed report keeps no raw');
check($rpt->get('dvr_org_name') === 'reporter.example' && (int)$rpt->get('dvr_message_count') === 4,
	'reporter and counts recorded');

$srcs = new MultiDeliverabilityReportSource(array('report_id' => intval($report_ids[0])));
$src_rows = array();
foreach ($srcs as $s) { $src_rows[] = $s; }
check(count($src_rows) === 1 && $src_rows[0]->get('dvs_source_ip') === '203.0.113.50',
	'source row written with the reported IP');
check(!$src_rows[0]->get('dvs_aligned'), 'and it reads unaligned');

$q = $db->prepare("SELECT COUNT(*) FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ? AND iel_status = ?");
$q->execute(array(intval($dom->key), InboundEmailLog::STATUS_REPORT_FILED));
check((int)$q->fetchColumn() === 1, 'the filing is visible in the transaction log');

section('The reports page has a way in once reports arrive');

$reports_row = new ReflectionMethod(InboundEmailSetupCheck::class, 'deliverabilityReportsResult');
$checker = new InboundEmailSetupCheck();
$row = $reports_row->invoke($checker, $name, $dom, false);
check(is_array($row) && $row['status'] === 'pass'
	&& strpos((string)($row['fix']['link']['url'] ?? ''), '/plugins/mailbox/admin/admin_mailbox_reports?domain_id=' . intval($dom->key)) === 0,
	'with reports filed, the Setup row links to them even when the DMARC lookup failed', json_encode($row));
$domain_rows = (new InboundEmailSetupCheck())->runDomainChecks($name);
check(in_array('domain.deliverability_reports', array_column($domain_rows, 'id'), true),
	'the Setup tab shows the row for a domain with reports and no DMARC record of its own', implode(', ', array_column($domain_rows, 'id')));
$empty = dvi_domain();
check($reports_row->invoke($checker, strtolower($empty->get('ied_domain')), $empty, false) === null,
	'with no reports and no DMARC record seen, there is no row');
$info = $reports_row->invoke($checker, strtolower($empty->get('ied_domain')), $empty, true);
check(is_array($info) && $info['status'] === 'info', 'with a DMARC record and no reports yet, the row says none have arrived');
$logs_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/admin/admin_mailbox_logs.php'));
check(strpos($logs_src, 'STATUS_REPORT_FILED') !== false && strpos($logs_src, '/plugins/mailbox/admin/admin_mailbox_reports') !== false,
	'a report_filed line on the Logs tab links to the reports page');

section('D7: a new unaligned source is worth one email, once');

check(count($notices) === 1 && count($notices[0]) === 1 && $notices[0][0]['reason'] === 'new',
	'the first sighting produced exactly one notice', json_encode($notices));

$raw2 = dvi_carrier($name, 'reporter.example', 'rpt-002', dvi_xml($name, 'reporter.example', 'rpt-002', '203.0.113.50', 6));
$router->processEmail($raw2, 'postmaster@' . $name);
dvi_register_reports($db, intval($dom->key));
check(count($notices) === 1, 'the same source in a later report stays silent');

$raw3 = dvi_carrier($name, 'reporter.example', 'rpt-003', dvi_xml($name, 'reporter.example', 'rpt-003', '203.0.113.50', 500));
$router->processEmail($raw3, 'postmaster@' . $name);
dvi_register_reports($db, intval($dom->key));
check(count($notices) === 2 && $notices[1][0]['reason'] === 'escalation',
	'a sharp volume jump notifies once more', json_encode(count($notices)));

section('D6: a provider retry dedups on the report identity');

$exit = $router->processEmail($raw1, 'postmaster@' . $name);
check($exit === 0, 'the retry is accepted (the sender must not requeue)');
$q = $db->prepare("SELECT COUNT(*) FROM dvr_deliverability_reports WHERE dvr_ied_inbound_email_domain_id = ?");
$q->execute(array(intval($dom->key)));
$n = (int)$q->fetchColumn();
 check($n === 3, 'but no second row for the same report id', $n . ' rows');
check(dvi_message_count($db, intval($dom->key)) === 0, 'and still no mailbox message');

section('D9: a report about an unhosted domain is discarded');

$raw_foreign = dvi_carrier($name, 'reporter.example', 'rpt-foreign',
	dvi_xml('not-hosted-here.example', 'reporter.example', 'rpt-foreign', '203.0.113.60', 2));
$exit = $router->processEmail($raw_foreign, 'postmaster@' . $name);
check($exit === 0, 'accepted (never bounced back at the reporter)');
$q = $db->prepare("SELECT COUNT(*) FROM dvr_deliverability_reports WHERE dvr_report_id = 'rpt-foreign'");
$q->execute();
check((int)$q->fetchColumn() === 0, 'no rows recorded for a domain this platform does not host');
check(dvi_message_count($db, intval($dom->key)) === 0, 'and no message delivered');

section('D6: an unreadable report keeps its original for diagnosis');

$raw_broken = dvi_carrier($name, 'reporter.example', 'rpt-broken', '<feedback><report_metadata>truncated');
$exit = $router->processEmail($raw_broken, 'postmaster@' . $name);
check($exit === 0, 'accepted');
$new_ids = dvi_register_reports($db, intval($dom->key));
$broken = null;
foreach ($new_ids as $id) {
	$r = new DeliverabilityReport(intval($id), TRUE);
	if ($r->get('dvr_parse_status') !== DeliverabilityReport::PARSE_PARSED) { $broken = $r; }
}
check($broken !== null, 'an unparseable report row exists');
check($broken !== null && strlen((string)$broken->get('dvr_raw_report')) > 0,
	'and it kept the raw carrier message');
check(dvi_message_count($db, intval($dom->key)) === 0, 'without becoming a mailbox message');

section('Acceptance 3: ordinary mail still stores');

$boundary = 'ord_' . bin2hex(random_bytes(4));
$ordinary = "From: Someone <someone@elsewhere.example>\r\n"
	. "To: <postmaster@" . $name . ">\r\n"
	. "Subject: Holiday photos\r\n"
	. "Message-ID: <ordinary-" . bin2hex(random_bytes(6)) . "@elsewhere.example>\r\n"
	. "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"" . $boundary . "\"\r\n\r\n"
	. "--" . $boundary . "\r\nContent-Type: text/plain\r\n\r\nSee attached.\r\n"
	. "--" . $boundary . "\r\nContent-Type: application/zip; name=\"photos.zip\"\r\n"
	. "Content-Disposition: attachment; filename=\"photos.zip\"\r\n"
	. "Content-Transfer-Encoding: base64\r\n\r\n"
	. chunk_split(base64_encode(file_get_contents(__DIR__ . '/fixtures/deliverability/google_aggregate.zip')), 76, "\r\n")
	. "--" . $boundary . "--\r\n";
$exit = $router->processEmail($ordinary, 'postmaster@' . $name);
check($exit === 0, 'stored without error');
check(dvi_message_count($db, intval($dom->key)) === 1,
	'a human message carrying a zip lands in the mailbox untouched');
$q = $db->prepare("SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ?");
$q->execute(array(intval($dom->key)));
foreach ($q->fetchAll(PDO::FETCH_COLUMN, 0) as $id) {
	harness_register_model('InboundEmailMessage', intval($id));
	$a = $db->prepare("SELECT ima_inbound_message_attachment_id, ima_fil_file_id FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?");
	$a->execute(array(intval($id)));
	foreach ($a->fetchAll(PDO::FETCH_ASSOC) as $att) {
		harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', intval($att['ima_inbound_message_attachment_id']));
		if ($att['ima_fil_file_id']) {
			harness_register_model('File', intval($att['ima_fil_file_id']));
		}
	}
}

section('D2: the deferred relay-sealed path files at unlock');

$fdom = dvi_domain('private', true);
$fname = strtolower($fdom->get('ied_domain'));
$kp = (new SealedBox())->generateKeypair();
$fraw = dvi_carrier($fname, 'reporter.example', 'rpt-relay-sealed', dvi_xml($fname, 'reporter.example', 'rpt-relay-sealed', '203.0.113.70', 9));
$sealed = (new SealedBox())->sealDek($fraw, $kp['public']);

$result = $router->storeRelayPending(
	array('recipient' => 'postmaster@' . $fname, 'message_id' => '<relay-sealed-' . bin2hex(random_bytes(6)) . '@reporter.example>',
		'size' => strlen($fraw), 'received_utc' => gmdate('Y-m-d H:i:s'), 'spool_id' => 'dvi-' . bin2hex(random_bytes(8))),
	$sealed, $fdom, null, User::USER_SYSTEM);
check($result['message'] !== null, 'the pending row stored');
$pending_id = intval($result['message']->key);
harness_register_model('InboundEmailMessage', $pending_id);

$msg = new InboundEmailMessage($pending_id, TRUE);
$done = $router->parsePendingMessage($msg, vault_fixture_key($kp['secret']));
check($done === true, 'deferred parse reports the row handled');

$freports = dvi_register_reports($db, intval($fdom->key));
check(count($freports) === 1, 'the report filed for the relay-sealed domain — the case a post-hoc parser cannot serve');
$q = $db->prepare("SELECT COUNT(*) FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?");
$q->execute(array($pending_id));
check((int)$q->fetchColumn() === 0, 'and the pending message row is gone');

// The same moment is the first at which the From line of waiting mail is known,
// so a DMARC pass stored at the pull is held against it here.
$reader = make_user('DviReader', 0);
$kp = vault_fixture_server_vault((int)$reader->key);
$dmarc_after = function (string $from, string $passed) use ($router, $fdom, $fname, $kp, $reader): string {
	$id = bin2hex(random_bytes(6));
	$line = 'relay.example; spf=pass smtp.mailfrom=' . $passed . '; dmarc=pass header.from=' . $passed;
	$raw = 'Authentication-Results: ' . $line . "\r\nFrom: " . $from . "\r\nTo: postmaster@" . $fname
		. "\r\nSubject: Hello\r\nMessage-ID: <" . $id . "@x.example>\r\n\r\nHello\r\n";
	$stored = $router->storeRelayPending(array('recipient' => 'postmaster@' . $fname, 'message_id' => '<' . $id . '@x.example>',
		'size' => strlen($raw), 'received_utc' => gmdate('Y-m-d H:i:s'), 'spool_id' => 'dvi-' . $id, 'authentication_results' => array($line)),
		(new SealedBox())->sealDek($raw, $kp['public']), $fdom, null, (int)$reader->key, 'relay.example');
	$row_id = intval($stored['message']->key);
	harness_register_model('InboundEmailMessage', $row_id);
	$before = (string)(new InboundEmailMessage($row_id, TRUE))->get('iem_dmarc_result');
	$error = '';
	try {
		$router->parsePendingMessage(new InboundEmailMessage($row_id, TRUE), vault_fixture_key($kp['secret']));
	} catch (\Throwable $e) { $error = ' ' . $e->getMessage(); }
	return $before . ' ' . (new InboundEmailMessage($row_id, TRUE))->get('iem_dmarc_result') . $error;
};
$got = $dmarc_after('Shop <news@shop.example>', 'shop.example');
check($got === 'pass pass', 'waiting mail keeps a pass for the address it shows', $got);
$got = $dmarc_after('Bank <service@bank.example>', 'shop.example');
check($got === 'pass none', 'and loses one for another address when it is opened', $got);

section('What one day files has a limit');

$ldom = dvi_domain();
$lname = strtolower($ldom->get('ied_domain'));
$records = '';
for ($i = 1; $i <= 1200; $i++) {
	$records .= '<record><row><source_ip>203.0.' . intdiv($i, 250) . '.' . ($i % 250) . '</source_ip><count>' . $i . '</count>'
		. '<policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated></row>'
		. '<identifiers><header_from>' . $lname . '</header_from></identifiers><auth_results><spf><domain>' . str_repeat('d', 500)
		. '</domain><result>pass</result></spf></auth_results></record>';
}
$large = '<?xml version="1.0"?><feedback><report_metadata><org_name>big.example</org_name><report_id>big-1</report_id>'
	. '<date_range><begin>1787356800</begin><end>1787443199</end></date_range></report_metadata><policy_published><domain>'
	. $lname . '</domain><p>reject</p></policy_published>' . $records . '</feedback>';
$row = dvi_file_one($db, $router, $ldom, dvi_carrier($lname, 'big.example', 'big-1', $large));
$q = $db->prepare("SELECT COUNT(*) AS n, MIN(dvs_count) AS least, MAX(octet_length(dvs_auth_detail::text)) AS detail
	FROM dvs_deliverability_report_sources WHERE dvs_dvr_deliverability_report_id = ?");
$q->execute(array(intval($row['dvr_deliverability_report_id'] ?? 0)));
$kept = $q->fetch(PDO::FETCH_ASSOC);
check((int)$kept['n'] === DeliverabilityReportIngest::MAX_SOURCES && (int)$kept['least'] === 201 && (int)($row['dvr_source_count'] ?? 0) === 1200,
	'of 1,200 sources the 1,000 that sent the most are kept, and the real number', json_encode(array($kept, $row['dvr_source_count'] ?? null)));
check((int)$kept['detail'] < 400, 'a reporter\'s words are kept in a usual length', (string)$kept['detail']);

// The day is filled with rows of made-up reports; the next real one goes on as mail.
$fill = function (int $reports, int $sources, string $status) use ($db, $ldom): void {
	$db->prepare("DELETE FROM dvr_deliverability_reports WHERE dvr_ied_inbound_email_domain_id = ? AND dvr_org_name = 'fill'")->execute(array(intval($ldom->key)));
	$db->prepare("INSERT INTO dvr_deliverability_reports (dvr_ied_inbound_email_domain_id, dvr_kind, dvr_org_name, dvr_report_id, dvr_domain, dvr_parse_status, dvr_source_count, dvr_create_time)
		SELECT ?, 'dmarc_aggregate', 'fill', 'fill-' || g, 'x', ?, ?, now() AT TIME ZONE 'UTC' - interval '2 hours' FROM generate_series(1, ?) g")
		->execute(array(intval($ldom->key), $status, $sources, $reports));
};
$small = function (string $id) use ($lname): string { return dvi_carrier($lname, 'small.example', $id, dvi_xml($lname, 'small.example', $id, '203.0.113.90', 1)); };
$mails = function () use ($db, $ldom): int {
	$q = $db->prepare("SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ?");
	$q->execute(array(intval($ldom->key)));
	$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	foreach ($ids as $id) { harness_register_model('InboundEmailMessage', intval($id)); }
	return count($ids);
};
$fill(DeliverabilityReportIngest::DAY_REPORTS - 2, 1, DeliverabilityReport::PARSE_PARSED);
check(dvi_file_one($db, $router, $ldom, $small('day-50')) !== null && $mails() === 0, 'the fiftieth report of a day is filed');
check(dvi_file_one($db, $router, $ldom, $small('day-51')) === null && $mails() === 1, 'the next is delivered as ordinary mail');
$fill(4, 1000, DeliverabilityReport::PARSE_PARSED);
check(dvi_file_one($db, $router, $ldom, $small('src')) === null && $mails() === 2, 'so is one over the day\'s source rows');
$fill(DeliverabilityReportIngest::DAY_UNREAD, 0, DeliverabilityReport::PARSE_FAILED);
check(dvi_file_one($db, $router, $ldom, dvi_carrier($lname, 'broken.example', 'broken', 'not a report')) === null && $mails() === 3,
	'and an unread one over the day\'s unread');
check(dvi_file_one($db, $router, $ldom, $small('read')) !== null && $mails() === 3, 'while one that can be read is still filed');
$fill(0, 0, DeliverabilityReport::PARSE_PARSED);

section('WP4: an unread report says why, one word per way a part fails');

$udom = dvi_domain();
$uname = strtolower($udom->get('ied_domain'));
$part_name = 'reporter.example!' . $uname . '!1787356800!1787443199.xml.gz';
$catch_all = 'No parser for this report kind';

$t = DeliverabilityReportIngest::tryParts(array());
check($t['unread_reason'] === DeliverabilityReportIngest::REASON_NO_CANDIDATE_PART && $t['shape'] === null && $t['kind'] === null,
	'no_candidate_part: no part to try, and no shape', json_encode($t));
$tried = array();
$candidate = function (string $name, bool $named) use (&$tried): array {
	return array('name' => $name, 'name_match' => $named, 'part' => new class($name, $tried) {
		public function __construct(private string $name, private array &$tried) {}
		public function getContents($o = array()) { $this->tried[] = $this->name; return ''; }
		public function getType() { return 'application/gzip'; }
		public function getName() { return $this->name; }
	});
};
$list = array();
for ($i = 1; $i <= 40; $i++) { $list[] = $candidate("a$i.gz", $i === 30); }
DeliverabilityReportIngest::tryParts($list);
check(array_values(array_unique($tried)) === array('a30.gz', 'a1.gz', 'a2.gz'), 'of forty attachments three are tried, the one named like a report first', json_encode($tried));

$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example',
	array(array($part_name, gzencode('this is plain text, not a report'), 'application/gzip'))));
check($r !== null && $r['dvr_unread_reason'] === 'unknown_structure' && $r['dvr_parse_status'] === DeliverabilityReport::PARSE_UNPARSED,
	'unknown_structure: a gzip whose payload is not XML', json_encode($r));
check($r !== null && $r['dvr_payload_magic'] === '1f8b0800' && $r['dvr_payload_name'] === $part_name
	&& $r['dvr_payload_type'] === 'application/gzip' && (int)$r['dvr_payload_size'] > 0 && $r['dvr_raw_cut'] === false,
	'with the part\'s magic, name, type, real size, and an original kept whole', json_encode($r));
check($r !== null && $r['dvr_sender_domain'] === 'reporter.example', 'the sender\'s domain, from the last @ of the From');
check($r !== null && strpos((string)$r['dvr_parse_error'], $catch_all) === false && $r['dvr_parse_error'] !== '',
	'the free text states the real reason, not the catch-all', (string)($r['dvr_parse_error'] ?? ''));

$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example',
	array(array($part_name, "\x1f\x8b\x08\x00" . random_bytes(64), 'application/gzip'))));
check($r !== null && $r['dvr_unread_reason'] === 'not_extractable' && strpos((string)$r['dvr_payload_magic'], '1f8b') === 0,
	'not_extractable: a gzip header over bytes that do not inflate', json_encode($r));

$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example',
	array(array($part_name, gzencode('<feedback><report_metadata><org_name>x</org_name></report_metadata></feedback>'), 'application/gzip'))));
check($r !== null && $r['dvr_unread_reason'] === 'parse_exception' && $r['dvr_kind'] === DeliverabilityReport::KIND_DMARC_AGGREGATE
	&& $r['dvr_parse_status'] === DeliverabilityReport::PARSE_FAILED,
	'parse_exception: an aggregate report with no policy domain', json_encode($r));

$big = random_bytes(DeliverabilityReportIngest::MAX_COMPRESSED_BYTES + 1048576);
$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example',
	array(array($part_name, $big, 'application/gzip'))));
check($r !== null && $r['dvr_unread_reason'] === 'part_empty_or_too_big' && (int)$r['dvr_payload_size'] === strlen($big),
	'part_empty_or_too_big: over the cap, with its real size', json_encode(array_diff_key((array)$r, array('dvr_parse_error' => 1))));
check($r !== null && $r['dvr_raw_cut'] === true && (int)$r['raw_len'] === DeliverabilityReportIngest::RAW_KEEP_CAP_BYTES,
	'an original over 4 MB is kept cut, and says so', json_encode(array('cut' => $r['dvr_raw_cut'] ?? null, 'len' => $r['raw_len'] ?? null)));

DeliverabilityReportIngest::$parser_class = 'NoSuchDeliverabilityParser';
$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example',
	array(array($part_name, gzencode('anything'), 'application/gzip'))));
DeliverabilityReportIngest::$parser_class = null;
check($r !== null && $r['dvr_unread_reason'] === 'jail_failed', 'jail_failed: the parser subprocess gave no answer', json_encode($r));

check(DeliverabilityReportIngest::reasonFor(array('kind' => 'bimi_report', 'extract' => null, 'error' => null)) === 'no_parser',
	'no_parser: a kind the jail named that this site has no parser for');
check(DeliverabilityReportIngest::reasonFor(array('kind' => 'dmarc_aggregate', 'extract' => array('x' => 1), 'error' => null)) === null,
	'a report that parsed has no reason');

$hostile = str_repeat('a', 280) . ' "quoted" <script>alert(1)</script>.xml.gz';
$r = dvi_file_one($db, $router, $udom, dvi_carrier_parts($uname, 'reporter.example', array(
	array($part_name, gzencode('not a report'), 'application/gzip'),
	array($hostile, gzencode('not a report either'), 'application/x-evil/two'),
)));
check($r !== null && mb_strlen((string)$r['dvr_payload_name']) === DeliverabilityReportIngest::PAYLOAD_NAME_CAP,
	'the shape is the LAST part tried, its name capped at filing', json_encode(array('name_len' => mb_strlen((string)($r['dvr_payload_name'] ?? '')))));
check($r !== null && mb_strlen((string)$r['dvr_payload_type']) <= DeliverabilityReportIngest::PAYLOAD_TYPE_CAP,
	'and its type capped');

$parser_src = file_get_contents(PathHelper::getIncludePath('plugins/mailbox/includes/DeliverabilityReportIngest.php'));
check(strpos($parser_src, "'" . $catch_all . "'") === false, 'the catch-all error text is gone from the ingest');

dvi_register_logs($db, intval($dom->key));
dvi_register_logs($db, intval($fdom->key));
dvi_register_logs($db, intval($udom->key));
DeliverabilityReportIngest::$notice_capture = null;

harness_finish();
