<?php
/** @joinery-test
 * name: pdf_seal_timestamp
 * tier: safe
 * env: any
 * needs: []
 * covers: [includes/PdfSeal.php, includes/PdfWriter.php, includes/PdfComposer.php]
 */
/**
 * The timestamp in a seal, and reading a seal back (PdfSeal).
 *
 * What must not happen: a seal made without the timestamp that was asked for,
 * a timestamp believed from a service no authority vouches for or over
 * another signature, anything but a hash sent to the service, a file that was
 * changed read back as unchanged, somebody else's signature read back as ours.
 *
 * The service is a stand-in with an authority of its own
 * (tests/lib/fake_timestamp_service.php); nothing leaves this box.
 *
 * Run: php tests/unit/pdf_seal_timestamp_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/fake_timestamp_service.php');

if (!FakeTimestampService::available()) {
	harness_skip('timestamps', 'no openssl program on this box to play the timestamp service');
	harness_finish();
	return;
}
$seam = new ReflectionProperty('PdfSeal', 'identity');
$minted = PdfSeal::mint('stamp.test');
$identity = PdfSeal::fromPem((string)$minted['certificate'], (string)$minted['key']);
$seam->setValue(null, $identity);

$url = FakeTimestampService::URL;
$tsa = new FakeTimestampService(harness_scratch_dir('pdf_seal_tsa'));
$tsa->trust();
$compose = function (string $words, string $service): array {
	return PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))),
		'marks' => array(array('page' => 1, 'kind' => 'text', 'text' => $words, 'x' => 72, 'y' => 100)), 'seal' => true, 'timestamp' => $service));
};
/** A sealed file's signature data, and the SHA-256 of what it covers. */
$take = function (string $pdf): array {
	if (!preg_match('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m)) return array('', '', '');
	list($a, $b, $c, $d) = array((int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]);
	$raw = (string)hex2bin(substr($pdf, $b + 1, $c - $b - 2));
	return array(substr($raw, 0, 4 + (ord($raw[2]) << 8) + ord($raw[3])), hash('sha256', substr($pdf, 0, $b) . substr($pdf, $c)), $raw);
};

// =====================================================================
section('a seal with a timestamp');

$before = time();
$r = $compose('Stamped words', $url);
check($r['status'] === PdfWriter::OK, 'a document is sealed with a timestamp', (string)$r['detail']);
$stamp = $r['seal']['timestamp'] ?? null;
$at = is_array($stamp) ? strtotime($stamp['time'] . ' UTC') : 0;
check($at >= $before - 2 && $at <= time() + 2, 'the answer gives the service\'s time', json_encode($stamp));
check(($stamp['by'] ?? '') === FakeTimestampService::NAME, 'and whose clock it is, from the service\'s certificate');
check(count($tsa->asked) === 1 && strlen($tsa->asked[0]) < 200 && strpos($tsa->asked[0], 'Stamped') === false, 'the service was asked once, and sent a hash and no document', strlen($tsa->asked[0] ?? '') . ' bytes');
$pdf = (string)$r['bytes'];
list($cms, $covered) = $take($pdf);
check(PdfWriter::carriesSignature($pdf) && $cms !== '', 'the file carries the seal');

$plain = $compose('Stamped words', '');
check($plain['status'] === PdfWriter::OK && $plain['seal']['timestamp'] === null && count($tsa->asked) === 1, 'with no service named, a seal has no timestamp and nobody is asked');

// =====================================================================
section('never a seal without the timestamp asked for');

$refused = function (string $label, string $needle, string $service = '') use ($compose, $url) {
	$r = $compose('Words', $service !== '' ? $service : $url);
	check($r['status'] === PdfWriter::UNAVAILABLE && $r['bytes'] === null && $r['seal'] === null && stripos((string)$r['detail'], $needle) !== false,
		$label . ': no file, and it can be tried again', $r['status'] . ' ' . $r['detail']);
};
$tsa->answerWith(function () { throw new SafeHttpException('connection refused'); });
$refused('a service that does not answer', 'connection refused');
$tsa->answerWith(function () { return '<html>Busy</html>'; });
$refused('a page where the answer should be', 'timestamp.example.test');
$old = $tsa->reply($tsa->asked[0]);
$tsa->answerWith(function () use ($old) { return $old; });
$refused('a genuine answer to another request', 'timestamp.example.test');
$tsa->distrust();
$refused('a clock no authority this server trusts vouches for', 'does not trace to an authority');
$tsa->trust();
$refused('an address that is not one', 'no timestamp', 'nonsense');
check($compose('Words', $url)['status'] === PdfWriter::OK, 'and the next try, with the service back, seals');

// =====================================================================
section('reading a seal back');

$c = PdfSeal::check($cms, $covered);
check($c['ours'] && $c['holds'] && $c['fingerprint'] === $identity['fingerprint'], 'our seal over the bytes it covers holds', json_encode($c));
check($c['timestamp'] === $stamp, 'and its timestamp reads back as it was given', json_encode($c['timestamp']));
$c = PdfSeal::check($cms, hash('sha256', 'something else'));
check($c['ours'] && !$c['holds'], 'over any other bytes it is ours and does not hold');
list($plain_cms, $plain_covered) = $take((string)$plain['bytes']);
$c = PdfSeal::check($plain_cms, strtoupper($plain_covered));
check($c['ours'] && $c['holds'] && $c['timestamp'] === null, 'a seal with no timestamp says so');
$tsa->distrust();
$c = PdfSeal::check($cms, $covered);
check($c['holds'] && $c['timestamp'] === null, 'a timestamp nobody trusted vouches for is not repeated, and the seal still holds');
$tsa->trust();

$stamp_of = new ReflectionMethod('PdfSeal', 'stamp');
$why = '';
try { $stamp_of->invoke(null, $cms, 'another signature'); } catch (Throwable $e) { $why = $e->getMessage(); }
check(strpos($why, 'something else') !== false, 'a timestamp over another signature is refused', $why);

$der = function (string $pem): string { return (string)base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $pem)); };
// As long as ours to the byte, so that ours fits in its place below (a certificate's random serial number varies in length).
for ($try = 0; $try < 40; $try++) {
	$theirs = PdfSeal::mint('stamp.test');
	if (strlen($der($theirs['certificate'])) === strlen($der($minted['certificate']))) break;
}
$them = PdfSeal::fromPem((string)$theirs['certificate'], (string)$theirs['key']);
$seam->setValue(null, $them);
list($their_cms, $their_covered) = $take((string)$compose('Stamped words', '')['bytes']);
$seam->setValue(null, $identity);
$c = PdfSeal::check($their_cms, $their_covered);
check(!$c['ours'] && !$c['holds'] && $c['fingerprint'] === null, 'a seal by another key is not ours, though its certificate carries our name', json_encode($c));

// Our certificate, which anyone can copy out of a sealed file, beside their signature.
$forged = str_replace($der($theirs['certificate']), $der($minted['certificate']), $their_cms, $swapped);
$c = PdfSeal::check($forged, $their_covered);
check($swapped === 1 && strlen($der($theirs['certificate'])) === strlen($der($minted['certificate'])), 'fixture: their signature with our certificate in it');
check(!$c['ours'], 'is not ours: the key decides, not the certificate', json_encode($c));

foreach (array('nothing' => '', 'words' => 'not a signature', 'half a seal' => substr($cms, 0, 900), 'a seal with bytes after it' => $cms . 'x', 'too much' => str_repeat("\x30", 40000)) as $label => $bytes) {
	$c = PdfSeal::check($bytes, $covered);
	check($c === array('ours' => false, 'holds' => false, 'fingerprint' => null, 'timestamp' => null), $label . ' is no seal, and no fault');
}

harness_finish();
