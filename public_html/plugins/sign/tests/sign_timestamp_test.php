<?php
/** @joinery-test
 * name: sign_timestamp
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/plugins/sign/includes/SignFinisher.php, public_html/plugins/sign/tasks/SignSweep.php, public_html/includes/PdfSeal.php]
 */
/**
 * The timestamp in a finished document's seal (SignFinisher, SignSweep).
 *
 * What must not happen: a document finished without the timestamp the site
 * asks for, an outage of the service counted as a failure or holding the task
 * up, a finished document that claims a timestamp it does not carry, any of
 * the document sent to the service.
 *
 * The service is a stand-in (tests/lib/fake_timestamp_service.php). The seal
 * itself is tests/unit/pdf_seal_timestamp_test.php.
 *
 * Needs the `qpdf` and `openssl` programs; skipped where one is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_timestamp
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');
require_once(__DIR__ . '/../../../tests/lib/fake_timestamp_service.php');

if (!sign_can_prepare() || PdfSeal::identity() === null || !FakeTimestampService::available()) {
	harness_skip('timestamps', 'this box cannot make a sealed, timestamped PDF (qpdf, a launcher that can hand it a file, the sealing identity or openssl is missing)');
	harness_finish();
	return;
}
$aid = (int)make_user('SgnTsa' . strtoupper(LibraryFunctions::random_string(5)), 8)->key;
$caught = sign_capture_mail();
$signed = function (array $people) use ($aid, $caught): array {
	$s = sign_sent($aid, $people, array('words' => 'Timestamp test words'), $caught);
	foreach ($s['tokens'] as $token) sign_ok(sign_through($token), 'fixture: a signer signs');
	$caught();
	$s['request']->load();
	return $s;
};

// =====================================================================
section('no service set');

$s = $signed(array(array('Ada', 'ada@example.test', 1)));
check(SignFinisher::finish($s['request']) === 'completed', 'a document finishes');
$s['request']->load();
check($s['request']->get('snr_timestamp_time') === null && $s['request']->get('snr_timestamp_by') === null, 'and claims no timestamp');

// =====================================================================
section('a service that is away, then back');

$tsa = new FakeTimestampService(harness_scratch_dir('sign_timestamp_tsa'));
harness_set_setting_mem(PdfSeal::TIMESTAMP_SETTING, FakeTimestampService::URL);

$s = $signed(array(array('Ada', 'ada@example.test', 1)));
$request = $s['request'];
$tid = (int)$request->key;
$tsa->answerWith(function () { throw new SafeHttpException('connection refused'); });
$result = SignFinisher::finish($request);
$request->load();
$wait = (int)round((strtotime($request->get('snr_finish_after_time') . ' UTC') - time()) / 60);
check($result === 'unavailable' && $request->status() === SignRequest::FINISHING && !$request->get('snr_fil_file_id_final'), 'while the service does not answer, no document is finished without it', $result);
check($wait === 15 && (int)$request->get('snr_finish_attempts') === 0 && SignLog::count($tid, 'finish_failed') === 0, 'it waits 15 minutes, and that is no failure', (string)$wait);
check(strpos((string)$request->get('snr_finish_error'), 'timestamp.example.test') !== false, 'and the status page can name the service', (string)$request->get('snr_finish_error'));

$second = $signed(array(array('Bea', 'bea@example.test', 1)));
$db = DbConnector::get_instance()->get_db_link();
$db->prepare("UPDATE snr_sign_requests SET snr_finish_after_time = (now() AT TIME ZONE 'UTC') - interval '1 minute' WHERE snr_sign_request_id IN (?, ?)")->execute(array($tid, (int)$second['request']->key));
$tries = 0;
$tsa->answerWith(function () use (&$tries) { $tries++; throw new SafeHttpException('connection refused'); });
$ran = SignSweep::finishDue(50);
check($ran['unavailable'] === 1 && $tries === 1, 'the task asks once a run and leaves the rest for the next, so a service that is away never holds it up', json_encode($ran) . ' ' . $tries);

$tsa->trust();
$request->load();
$from = time();
check(SignFinisher::finish($request) === 'completed', 'with the service back it finishes', (string)$request->get('snr_finish_error'));
$request->load();
$at = strtotime($request->get('snr_timestamp_time') . ' UTC');
check($at >= $from - 2 && $at <= time() + 2 && $request->get('snr_timestamp_by') === FakeTimestampService::NAME, 'the request keeps the service\'s time and name',
	$request->get('snr_timestamp_time') . ' ' . $request->get('snr_timestamp_by'));
$said = '';
foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $tid, 'sne_kind' => 'completed')) as $event) $said = SignWords::event('completed', $event->detail());
check(strpos($said, gmdate('Y-m-d H:i:s', $at)) !== false && strpos($said, FakeTimestampService::NAME) !== false && SignLog::verify($request)['ok'], 'so does the log, in words', $said);
$pdf = (string)(new File((int)$request->get('snr_fil_file_id_final'), true))->read_bytes();
$words = (string)preg_replace('/\s+/', ' ', (string)DocumentText::extractBytes($pdf, 'application/pdf', 200000)['text']);
check(strpos($words, 'a timestamp from timestamp.example.test') !== false, 'the certificate names the service');
check(strpos($words, '/sign/check') !== false, 'and says where the file can be checked');
$asked = end($tsa->asked);
check(strlen($asked) < 200 && strpos($asked, (string)hex2bin((string)$request->get('snr_final_sha256'))) === false, 'the service was sent one hash: nothing of the document', strlen($asked) . ' bytes');

harness_finish();
