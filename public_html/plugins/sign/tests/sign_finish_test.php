<?php
/** @joinery-test
 * name: sign_finish
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * Making the finished PDF (SignFinisher) and sending it.
 *
 * What must not happen: a finished file that is not the document signed, a
 * seal nobody can verify, a certificate a long log makes too big to finish, a
 * failure that loses what signers did or retries forever, a missing piece on
 * the box counted as a failure, the finished document mailed twice.
 *
 * The timestamp in the seal is sign_timestamp_test.php.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_finish
 *
 * @version 1.1 - a log a hundred past what the certificate lists, not seven hundred
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare() || PdfSeal::identity() === null) {
	harness_skip('finishing', 'this box cannot prepare or seal PDFs (qpdf, a launcher that can hand it a file, or the sealing identity is missing)');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnFin' . $suffix, 8);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$scratch = harness_scratch_dir('sign_finish');
$seam = function (string $class, string $property, $value): void {
	$p = new ReflectionProperty($class, $property);
	$p->setValue(null, $value);
};
$signed = function (array $people) use ($aid, $caught): array {
	$s = sign_sent($aid, $people, array('words' => 'Finish test words'), $caught);
	foreach ($s['tokens'] as $token) sign_ok(sign_through($token), 'fixture: a signer signs');
	$caught();
	$s['request']->load();
	return $s;
};

// =====================================================================
section('a two-signer request becomes a sealed PDF');

$s = $signed(array(array('Ada Lovelace', 'ada@example.test', 1), array('Bob Builder', 'bob@example.test', 1), array('Carol Copy', 'carol@example.test', 1, 'copy')));
$request = $s['request'];
$rid = (int)$request->key;
check($request->status() === SignRequest::FINISHING, 'fixture: everyone has signed');
check(SignFinisher::finish($request) === 'completed', 'the finisher completes it');
$request->load();
check($request->status() === SignRequest::COMPLETED && (bool)$request->get('snr_completed_time') && (int)$request->get('snr_finish_attempts') === 0, 'the request is completed');
$final = new File((int)$request->get('snr_fil_file_id_final'), true);
$pdf = (string)$final->read_bytes();
check(strncmp($pdf, '%PDF-', 5) === 0 && $request->get('snr_final_sha256') === hash('sha256', $pdf), 'the finished file is stored, with its fingerprint on the request');
check($final->get('fil_title') === 'sign-final.pdf' && (int)$final->get('fil_min_permission') === 8 && !$final->get('fil_private') && $final->get('fil_source') === 'sign_document',
	'named for what it is, and opening for level 8 alone');
$described = PdfWriter::describe($pdf);
check($described['status'] === PdfWriter::OK && count($described['pages']) === count($request->pages()) + 1, 'it has the source\'s pages plus the certificate\'s',
	count($described['pages']) . ' vs ' . count($request->pages()));
$words = (string)DocumentText::extractBytes($pdf, 'application/pdf', 200000)['text'];
check(strpos($words, 'Finish test words') !== false, 'the document\'s own words are in it');
check(strpos($words, 'ada@example.test') !== false && strpos($words, 'bob@example.test') !== false, 'the certificate names each signer\'s email');
check(strpos($words, (string)$request->get('snr_source_sha256')) !== false, 'the fingerprint of the document as sent');
check(strpos($words, (string)$request->get('snr_all_signed_hash')) !== false, 'the log\'s last hash when everyone had signed');
check(strpos($words, 'Certificate of completion') !== false && strpos($words, 'All times are UTC') !== false && strpos($words, 'not trusted') !== false,
	'and says plainly what the seal is worth');
check(strpos($words, SignSigning::today($request)) !== false, 'a date box is stamped with the date');
check(substr_count($pdf, '/Subtype /Image') + substr_count($pdf, '/Subtype/Image') >= 1, 'the signature images are in the file');

$identity = PdfSeal::identity();
check($request->get('snr_seal_fingerprint') === $identity['fingerprint'] && strpos($words, $identity['fingerprint']) !== false, 'the seal\'s certificate fingerprint is on the request and printed on the certificate');
$openssl = trim((string)@shell_exec('command -v openssl 2>/dev/null'));
if ($openssl !== '' && preg_match('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m)) {
	list($a, $b, $c, $d) = array((int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]);
	check($a === 0 && $c + $d === strlen($pdf), 'the seal covers the whole file but its own place');
	$cms = (string)hex2bin(substr($pdf, $b + 1, $c - $b - 2));
	$len = ord($cms[1]) === 0x82 ? 4 + (ord($cms[2]) << 8) + ord($cms[3]) : strlen($cms);
	file_put_contents($scratch . '/seal.der', substr($cms, 0, $len));
	file_put_contents($scratch . '/covered.bin', substr($pdf, 0, $b) . substr($pdf, $c));
	file_put_contents($scratch . '/cert.pem', $identity['certificate']);
	$verify = $openssl . ' cms -verify -binary -inform DER -in ' . escapeshellarg($scratch . '/seal.der') . ' -content ' . escapeshellarg($scratch . '/covered.bin')
		. ' -CAfile ' . escapeshellarg($scratch . '/cert.pem') . ' -purpose any -out /dev/null 2>&1';
	exec($verify, $out, $exit);
	check($exit === 0, 'openssl verifies the seal against this site\'s certificate', implode(' ', $out));
	$changed = substr($pdf, 0, $b) . substr($pdf, $c);
	$changed[200] = $changed[200] === 'x' ? 'y' : 'x';
	file_put_contents($scratch . '/covered.bin', $changed);
	exec($verify, $out, $exit);
	check($exit !== 0, 'and refuses it after one byte changes');
} else {
	harness_skip('openssl verifies the seal', 'no openssl program on this box, or the file has no seal to read');
}

$kinds = array();
foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $rid), array('sne_sign_event_id' => 'ASC')) as $event) $kinds[] = (string)$event->get('sne_kind');
check(end($kinds) === 'completed' && SignLog::verify($request)['ok'], 'the log ends with completed, and verifies', json_encode(array_slice($kinds, -3)));

// =====================================================================
section('everyone gets the finished document, once');

$mail = $caught();
$to = array_column($mail, 'to');
sort($to);
$expected = array('ada@example.test', 'bob@example.test', 'carol@example.test', (string)$admin->get('usr_email'));
sort($expected);
check($to === $expected, 'every signer, the copy recipient and the sender', json_encode($to));
$by_to = array();
foreach ($mail as $one) $by_to[$one['to']] = $one;
$attachments = $by_to['ada@example.test']['attachments'];
check(count($attachments) === 1 && strlen($pdf) <= SignMail::MAX_ATTACHMENT_BYTES, 'a small finished PDF is attached', (string)count($attachments));
check(count(array_unique(array_column($mail, 'once'))) === 4 && !in_array(null, array_column($mail, 'once'), true), 'each with a send-once key of its own', json_encode(array_column($mail, 'once')));
$carol = sign_token_in($by_to['carol@example.test']);
check($carol !== '' && sign_step($carol) === 'completed', 'the copy recipient\'s link opens the completed status');
check((bool)$request->get('snr_completed_mail_time'), 'and the request records that the mail went');

SignFinisher::announce($request);
check(SignSweep::announceOwed() === 0 && $caught() === array(), 'a second announcement sends no second mail');
check(SignFinisher::finish($request) === 'skipped', 'and a second finish does nothing');

$r = sign_ok(sign_signer_call('signer_download', $carol), 'a signer downloads from the status page');
check(preg_match('~\?expires=\d+&sig=[0-9a-f]+$~', $r['download']['url']) === 1 && $r['download']['name'] === 'Agreement (signed).pdf' || substr($r['download']['name'], -13) === ' (signed).pdf',
	'the answer is a signed address and a name made from the title', json_encode($r['download']));
check(SignLog::count($rid, 'copy_downloaded') === 1, 'and the download is logged');
for ($i = 0; $i < SignLog::MAX_DOWNLOADS_LOGGED + 5; $i++) sign_signer_call('signer_download', $carol);
check(SignLog::count($rid, 'copy_downloaded') === SignLog::MAX_DOWNLOADS_LOGGED, 'a signer cannot fill the log with downloads: logging stops at twenty each');
harness_set_setting_mem('sign_copy_days', '1');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE snr_sign_requests SET snr_completed_time = snr_completed_time - interval '2 days' WHERE snr_sign_request_id = ?")->execute(array($rid));
sign_refused(sign_signer_call('signer_download', $carol), 'after the copy days the link no longer downloads', 'Ask the sender');
$state = sign_ok(sign_signer_call('signer_state', $carol), 'its status page still opens');
check($state['state']['step'] === 'completed' && $state['state']['can_download'] === false, 'and says to ask the sender');
harness_set_setting_mem('sign_copy_days', '30');

// A finished PDF too big to attach is linked, not attached.
$tokens = array();
foreach (SignTurns::signers($rid, true) as $person) $tokens[(int)$person->key] = str_repeat('a', 64);
$request->set('snr_completed_mail_time', null);
SignMail::completed($request, str_repeat('x', SignMail::MAX_ATTACHMENT_BYTES + 1), $tokens);
$big = $caught();
check($big === array(), 'the same keys again send nothing, whatever the size');

// =====================================================================
section('a long log makes a bounded certificate');

$s = $signed(array(array('Ada', 'ada@example.test', 1)));
$lid = (int)$s['request']->key;
for ($i = 0; $i < SignFinisher::MAX_EVENTS + 100; $i++) SignLog::append($lid, null, 'reminded', array('count' => 1), false);
check(SignFinisher::finish($s['request']) === 'completed', 'a request with more log entries than the certificate lists still finishes');
$s['request']->load();
$big_pdf = (string)(new File((int)$s['request']->get('snr_fil_file_id_final'), true))->read_bytes();
$big_words = (string)DocumentText::extractBytes($big_pdf, 'application/pdf', 400000)['text'];
check(preg_match('/and (\d+) more; the full log is kept by the site/', $big_words, $m) === 1 && (int)$m[1] > 100 && (int)$m[1] < 120, 'its certificate lists 300 entries and says how many more there are', $m[0] ?? 'no line');
$pages = PdfWriter::describe($big_pdf)['pages'];
check(count($pages) > 2 && count($pages) <= 1 + 20, 'and stays inside the pages kept free for it', (string)count($pages));
$caught();

// =====================================================================
section('a finish that fails backs off, and stops at five');

$s = $signed(array(array('Ada', 'ada@example.test', 1)));
$fid = (int)$s['request']->key;
$good_source = (int)$s['request']->get('snr_fil_file_id_source');
$broken = File::createFromBytes('this is not a PDF', 'sign-source.pdf', 'application/pdf', $aid, array('fil_source' => 'sign_document', 'fil_private' => false, 'fil_min_permission' => 8));
harness_register_model('File', (int)$broken->key);
$db = DbConnector::get_instance()->get_db_link();
$db->prepare('UPDATE snr_sign_requests SET snr_fil_file_id_source = ? WHERE snr_sign_request_id = ?')->execute(array((int)$broken->key, $fid));
$waits = array();
for ($i = 1; $i <= 5; $i++) {
	$request = new SignRequest($fid, true);
	$result = SignFinisher::finish($request);
	$request->load();
	$waits[] = (int)round((strtotime($request->get('snr_finish_after_time') . ' UTC') - time()) / 60);
	if ($result !== 'failed' || (int)$request->get('snr_finish_attempts') !== $i) break;
}
check($result === 'failed' && (int)$request->get('snr_finish_attempts') === 5 && $request->status() === SignRequest::FINISHING, 'five tries fail, each counted, and the request waits', $result . ' ' . $request->get('snr_finish_attempts'));
check(array_slice($waits, 0, 4) === array(1, 5, 30, 120), 'the next try waits 1, 5, 30, then 120 minutes', json_encode($waits));
check((string)$request->get('snr_finish_error') !== '' && SignLog::count($fid, 'finish_failed') === 5, 'each failure is logged with its reason', (string)$request->get('snr_finish_error'));
check(SignFinisher::finish($request) === 'skipped' && SignSweep::finishDue(10)['failed'] === 0, 'after five the task stops trying');
check((int)sign_scalar("SELECT COUNT(*) FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? AND sns_status = 'signed' AND sns_signature_png IS NOT NULL", array($fid)) === 1,
	'nothing the signer did is lost');
check($caught() === array(), 'and no mail went out');

$db->prepare('UPDATE snr_sign_requests SET snr_fil_file_id_source = ? WHERE snr_sign_request_id = ?')->execute(array($good_source, $fid));
sign_ok(sign_call('request_retry', $aid, array('request_id' => $fid)), 'an admin presses Try again');
$request->load();
check((int)$request->get('snr_finish_attempts') === 0, 'the tries start over');
$ran = SignSweep::finishDue(10);
$request->load();
check($ran['completed'] >= 1 && $request->status() === SignRequest::COMPLETED, 'and the task\'s next run finishes it', json_encode($ran));
$caught();

// =====================================================================
section('a piece missing on the box is not a failure');

$s = $signed(array(array('Ada', 'ada@example.test', 1)));
$uid = (int)$s['request']->key;
$seam('PdfWriter', 'qpdf_override', $scratch . '/no-such-qpdf');
$result = SignFinisher::finish($s['request']);
$seam('PdfWriter', 'qpdf_override', null);
$s['request']->load();
$wait = (int)round((strtotime($s['request']->get('snr_finish_after_time') . ' UTC') - time()) / 60);
check($result === 'unavailable' && (int)$s['request']->get('snr_finish_attempts') === 0 && SignLog::count($uid, 'finish_failed') === 0, 'with qpdf away, nothing is counted and nothing logged', $result);
check($wait === 15 && (string)$s['request']->get('snr_finish_error') !== '', 'it is tried again in 15 minutes, and the list page can say what is missing', $wait . ' ' . $s['request']->get('snr_finish_error'));
check(SignFinisher::finish($s['request']) === 'completed', 'and finishes once the piece is back');

harness_finish();
