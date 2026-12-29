<?php
/** @joinery-test
 * name: sign_check
 * tier: test-db
 * env: dev-only
 * needs: [test-db, node]
 * covers: [public_html/plugins/sign/includes/SignCheck.php, public_html/plugins/sign/assets/js/sign-check.js, public_html/plugins/sign/logic/document_check_logic.php, public_html/plugins/sign/views/check.php, public_html/includes/PdfSeal.php]
 * timeout: 120
 */
/**
 * The Check a document page (/sign/check): what it says about a finished PDF,
 * changed ones, and strangers' files.
 *
 * What must not happen: a changed file called unchanged, somebody else's file
 * called this site's, the document itself sent to the site, a file's details
 * told to somebody who does not have the file.
 *
 * The page's own script reads each file, under Node (sign_check_page.mjs), and
 * what it would send goes to the action.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_check
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');
require_once(__DIR__ . '/../../../tests/lib/fake_timestamp_service.php');

if (!sign_can_prepare() || PdfSeal::identity() === null || !FakeTimestampService::available()) {
	harness_skip('checking a document', 'this box cannot make a sealed, timestamped PDF (qpdf, a launcher that can hand it a file, the sealing identity or openssl is missing)');
	harness_finish();
	return;
}
$suffix = strtoupper(LibraryFunctions::random_string(5));
$aid = (int)make_user('SgnChk' . $suffix, 8)->key;
$caught = sign_capture_mail();
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(2, 250);
$scratch = harness_scratch_dir('sign_check');
$tsa = new FakeTimestampService(harness_scratch_dir('sign_check_tsa'));
$tsa->trust();
harness_set_setting_mem(PdfSeal::TIMESTAMP_SETTING, FakeTimestampService::URL);

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array('words' => 'Check page words'), $caught);
foreach ($s['tokens'] as $token) sign_ok(sign_through($token), 'fixture: the signer signs');
$request = $s['request'];
$request->load();
check(SignFinisher::finish($request) === 'completed', 'fixture: a finished, sealed, timestamped PDF');
$request->load();
$pdf = (string)(new File((int)$request->get('snr_fil_file_id_final'), true))->read_bytes();

/** What the page's script sends for each file, and what the page then shows. */
$read = function (array $files) use ($scratch): array {
	$paths = array();
	foreach ($files as $name => $bytes) {
		file_put_contents($scratch . '/' . $name . '.pdf', $bytes);
		$paths[] = escapeshellarg($scratch . '/' . $name . '.pdf');
	}
	$out = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/sign_check_page.mjs') . ' ' . implode(' ', $paths) . ' 2>&1'), true);
	return is_array($out) ? array_combine(array_keys($files), $out) : array();
};
/** The action's answer to what the script sent. */
$ask = function (?array $sent): array {
	require_once(PathHelper::getIncludePath('plugins/sign/logic/document_check_logic.php'));
	$input = sign_through_schema('document_check', (array)($sent['body'] ?? array()));
	$r = $input instanceof LogicResult ? $input : document_check_logic($input);
	return $r->error !== null ? array('result' => 'REFUSED', 'message' => $r->error, 'facts' => array()) : $r->data;
};
$fact = function (array $answer, string $label): string {
	foreach ($answer['facts'] as $f) if (strpos($f['label'], $label) === 0) return (string)$f['value'];
	return '';
};
$range = preg_match('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m) ? array_map('intval', array_slice($m, 1)) : array(0, 0, 0, 0);

$changed = $pdf;
$at = strpos($pdf, 'endstream') - 40;
$changed[$at] = $changed[$at] === 'x' ? 'y' : 'x';
$padding = $pdf;
$padding[$range[2] - 3] = 'a';
$identity = new ReflectionProperty('PdfSeal', 'identity');
$ours = $identity->getValue();
$minted = PdfSeal::mint('sign.test');
$identity->setValue(null, PdfSeal::fromPem((string)$minted['certificate'], (string)$minted['key']));
$theirs = (string)PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'seal' => true))['bytes'];
$identity->setValue(null, $ours);
$blank = (string)PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792)))))['bytes'];
// Our signature, lifted out of the finished PDF into another file's room for one.
$room = strpos($theirs, '<30') + 1;
$lifted = substr_replace($theirs, substr($pdf, $range[1] + 1, strpos($theirs, '>', $room) - $room), $room, strpos($theirs, '>', $room) - $room);

$files = $read(array(
	'finished'  => $pdf,
	'changed'   => $changed,
	'added'     => $pdf . "\n% a note\n%%EOF\n",
	'before'    => "% first\n" . $pdf,
	'padding'   => $padding,
	'theirs'    => $theirs,
	'lifted'    => $lifted,
	'unsigned'  => $blank,
	'not_a_pdf' => 'Just words',
));
check(count($files) === 9, 'the page\'s script reads every file under Node');

// =====================================================================
section('the finished PDF');

$sent = $files['finished']['sent'];
check(($sent['action'] ?? '') === 'sign/document_check' && array_keys($sent['body']) === array('file_sha256', 'seals') && count($sent['body']['seals']) === 1, 'the script sends two things: the file\'s fingerprint and its seals', json_encode(array_keys((array)($sent['body'] ?? array()))));
check(strlen((string)json_encode($sent)) < 20000 && strlen((string)json_encode($sent)) < strlen($pdf) / 2, 'and never the document', strlen((string)json_encode($sent)) . ' bytes of ' . strlen($pdf));
check($sent['body']['file_sha256'] === $request->get('snr_final_sha256') && $sent['body']['seals'][0]['whole'] === true, 'its fingerprint is the one on record, and the seal covers it all');
$a = $ask($sent);
check($a['result'] === SignCheck::GENUINE, 'the answer: genuine and unchanged', json_encode($a));
check(strpos($fact($a, 'Time'), (string)substr((string)$request->get('snr_timestamp_time'), 0, 19)) === 0 && strpos($fact($a, 'Time'), FakeTimestampService::NAME) !== false, 'with the outside clock\'s time', $fact($a, 'Time'));
check(strpos($fact($a, 'On record'), 'Request ' . (int)$request->key . ',') === 0 && $fact($a, 'Seal certificate') === PdfSeal::identity()['fingerprint'], 'the request it belongs to, and the seal\'s certificate', json_encode($a['facts']));
check(strpos((string)json_encode($a), 'ada@') === false && strpos((string)json_encode($a), (string)$request->get('snr_title')) === false, 'and nothing about who signed or what it is called');
check(strpos($files['finished']['shown'], 'TITLE') !== false && strpos($files['finished']['shown'], 'LABEL') !== false && strpos($files['finished']['shown'], 'VALUE') !== false, 'the page shows the answer and its facts');

// =====================================================================
section('files that are not it');

$a = $ask($files['changed']['sent']);
check($a['result'] === SignCheck::CHANGED && $a['facts'] === array(), 'one byte changed: not what was sealed, and no facts that would vouch for it', json_encode($a));
$a = $ask($files['added']['sent']);
check($a['result'] === SignCheck::ADDED && $fact($a, 'On record') === '', 'something added at the end: the sealed part is unchanged, and the addition is said', json_encode($a));
check(in_array($ask($files['before']['sent'])['result'], array(SignCheck::NONE, SignCheck::OTHER, SignCheck::CHANGED), true), 'bytes put in front: not genuine', $ask($files['before']['sent'])['result']);
check($ask($files['padding']['sent'])['result'] === SignCheck::ADDED, 'something hidden beside the signature is not called unchanged', $ask($files['padding']['sent'])['result']);
check($ask($files['theirs']['sent'])['result'] === SignCheck::OTHER, 'a seal by another key, in our name, is not ours');
check($ask($files['lifted']['sent'])['result'] === SignCheck::CHANGED, 'our seal pasted into another file is a changed document', $ask($files['lifted']['sent'])['result']);
$a = $ask($files['unsigned']['sent']);
check($a['result'] === SignCheck::NONE && $a['facts'] === array(), 'a PDF with no seal says so');
check($files['not_a_pdf']['sent'] === null && strpos($files['not_a_pdf']['shown'], 'not a PDF') !== false, 'a file that is no PDF is told so on the page, and nothing is sent', $files['not_a_pdf']['shown']);

$a = $ask(array('body' => array('file_sha256' => (string)$request->get('snr_final_sha256'), 'seals' => array())));
check($a['result'] === SignCheck::NONE && $a['facts'] === array(), 'a fingerprint with no seal learns nothing about the request', json_encode($a));
$a = $ask(array('body' => array('file_sha256' => 'x', 'seals' => array(array('cms' => '%%%'), array('cms' => base64_encode('junk'), 'sha256' => 'y', 'whole' => 1)))));
check($a['result'] === SignCheck::OTHER, 'junk is a signature that is not ours, and no fault', json_encode($a));
check($ask(array('body' => array('file_sha256' => 'x', 'seals' => array_fill(0, 20, array('cms' => 'AAAA')))))['result'] === 'REFUSED', 'more seals than a file has are refused');

// =====================================================================
section('a certificate no longer used, a deleted request, and too many tries');

$row = new PdfSealCertificate(NULL);
$row->set('psc_fingerprint', $ours['fingerprint']);
$row->set('psc_certificate', $ours['certificate']);
$row->set('psc_valid_from', '2026-01-01 00:00:00');
$row->set('psc_valid_to', '2036-01-01 00:00:00');
$row->save();
$row_id = (int)$row->key;
harness_defer(function () use ($row_id) { (new PdfSealCertificate($row_id, true))->permanent_delete(); });
$identity->setValue(null, PdfSeal::fromPem((string)$minted['certificate'], (string)$minted['key']));
check($ask($files['finished']['sent'])['result'] === SignCheck::GENUINE, 'a document sealed with an earlier certificate is still genuine');
$listed = array();
foreach (PdfSeal::certificates() as $c) $listed[$c['fingerprint']] = $c['live'];
check(($listed[$ours['fingerprint']] ?? null) === false, 'and the page lists that certificate as no longer used', json_encode($listed));
$identity->setValue(null, $ours);

sign_ok(sign_call('request_delete', $aid, array('request_id' => (int)$request->key)), 'fixture: the request is moved to the trash');
$a = $ask($files['finished']['sent']);
check($a['result'] === SignCheck::GENUINE && $fact($a, 'On record') === '', 'its PDF is still genuine, and the request is no longer named', json_encode($a['facts']));

for ($i = 0; $i < SignCheck::LIMIT; $i++) RequestLogger::log('sign_check', 'check', true);
$a = $ask($files['finished']['sent']);
check($a['result'] === 'REFUSED' && strpos($a['message'], 'Too many') === 0, 'one address checks only so many an hour', $a['message']);

harness_finish();
