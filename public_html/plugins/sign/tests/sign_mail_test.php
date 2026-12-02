<?php
/** @joinery-test
 * name: sign_mail
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * Who gets which Joinery Sign email, and the sender rule.
 *
 * A request outlives its sender's standing. What must not happen: mail going
 * to an admin who has been demoted, disabled or deleted, a signer's reply
 * reaching such an account, an invitation that stops naming who sent it, an
 * attachment too big for a message the queue may have to store, the sender
 * told twice about a completed document.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_mail
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare() || PdfSeal::identity() === null) {
	harness_skip('mail', 'this box cannot prepare or seal PDFs');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnMail' . $suffix, 8);
$aid = (int)$admin->key;
$sender_email = (string)$admin->get('usr_email');
$caught = sign_capture_mail();
$db = DbConnector::get_instance()->get_db_link();
$tos = function (array $mail): array { $to = array_column($mail, 'to'); sort($to); return $to; };

// =====================================================================
section('cancelling tells everyone who was invited');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 2), array('Cy', 'cy@example.test', 1, 'copy')), array('in_order' => true), $caught);
$rid = (int)$s['request']->key;
sign_refused(sign_call('request_void', $aid, array('request_id' => (int)sign_draft($aid)->key, 'reason' => 'x')), 'a draft cannot be cancelled', 'out for signature');
sign_ok(sign_call('request_void', $aid, array('request_id' => $rid, 'reason' => 'Wrong <version>')), 'an admin cancels with a reason');
$mail = $caught();
check($tos($mail) === array('ada@example.test'), 'the signer who was invited is told; one still waiting and the copy recipient are not', json_encode($tos($mail)));
check(strpos($mail[0]['html'], 'Wrong &lt;version&gt;') !== false && strpos($mail[0]['subject'], 'Cancelled') !== false, 'with the reason, escaped');
$s['request']->load();
check($s['request']->status() === SignRequest::VOIDED && SignLog::count($rid, 'voided') === 1, 'the request is cancelled and it is logged');
sign_refused(sign_call('request_void', $aid, array('request_id' => $rid)), 'it cannot be cancelled twice', 'out for signature');

// =====================================================================
section('the finished document: attached only when small');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$tokens = array();
foreach (SignTurns::signers((int)$s['request']->key, true) as $person) $tokens[(int)$person->key] = str_repeat('a', 64);
SignMail::completed($s['request'], '%PDF-' . str_repeat('x', SignMail::MAX_ATTACHMENT_BYTES + 1), $tokens);
$mail = $caught();
check(count($mail) === 2 && $mail[0]['attachments'] === array() && $mail[1]['attachments'] === array(), 'over 700 KB it is not attached', (string)count($mail));
check(strpos($mail[0]['html'], '/sign/d?t=') !== false && strpos($mail[0]['html'], 'too large to attach') !== false, 'the mail says so and carries the link');
$s2 = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$tokens = array();
foreach (SignTurns::signers((int)$s2['request']->key, true) as $person) $tokens[(int)$person->key] = str_repeat('b', 64);
SignMail::completed($s2['request'], '%PDF-' . str_repeat('x', SignMail::MAX_ATTACHMENT_BYTES - 5), $tokens);
$mail = $caught();
check(count($mail) === 2 && count($mail[0]['attachments']) === 1 && count($mail[1]['attachments']) === 1, 'at 700 KB or under it is attached, to the sender\'s copy too');
check(strpos(json_encode($mail[0]['attachments']), '(signed).pdf') !== false, 'under the document\'s title, not the stored file\'s name', substr(json_encode(array_keys($mail[0]['attachments'][0])), 0, 120));
check(strpos($mail[0]['html'], '/sign/d?t=') !== false, 'and the link is carried either way');

// =====================================================================
section('the sender is told once when everyone has signed');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
sign_ok(sign_through($s['tokens']['ada@example.test']), 'fixture: Ada signs');
$caught();
$notes_before = (int)sign_scalar('SELECT COUNT(*) FROM ntf_notifications WHERE ntf_usr_user_id = ?', array($aid));
$s['request']->load();
check(SignFinisher::finish($s['request']) === 'completed', 'fixture: the request is finished');
$mail = $caught();
$to_sender = array_values(array_filter($mail, function ($one) use ($sender_email) { return $one['to'] === $sender_email; }));
check(count($to_sender) === 1, 'the sender gets one email: the plugin\'s own', (string)count($to_sender));
$notes = (int)sign_scalar('SELECT COUNT(*) FROM ntf_notifications WHERE ntf_usr_user_id = ?', array($aid)) - $notes_before;
check($notes === 1, 'and one on-site notification, from sign.completed', (string)$notes);
$note = sign_scalar('SELECT ntf_link FROM ntf_notifications WHERE ntf_usr_user_id = ? ORDER BY ntf_notification_id DESC LIMIT 1', array($aid));
check($note === '/plugins/sign/admin/admin_sign_view?id=' . (int)$s['request']->key, 'which links to the request', (string)$note);

// =====================================================================
section('a sender who is no longer an admin');

$check_sender = function (string $what, callable $change) use ($caught, $db, $tos) {
	$sender = make_user('SgnGone' . strtoupper(LibraryFunctions::random_string(5)), 8);
	$sid = (int)$sender->key;
	$email = (string)$sender->get('usr_email');
	$name = SignPeople::name($sid);
	$s = sign_sent($sid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1)), array('remind_days' => 1), $caught);
	$rid = (int)$s['request']->key;
	$change($sender);
	$request = new SignRequest($rid, true);
	check(SignPeople::liveSender($request) === null, $what . ': no longer someone mail goes to');

	$db->prepare("UPDATE snr_sign_requests SET snr_last_remind_time = (now() AT TIME ZONE 'UTC') - interval '2 days' WHERE snr_sign_request_id = ?")->execute(array($rid));
	SignSweep::remind();
	$mail = $caught();
	check(count($mail) === 2 && $mail[0]['reply_to'] === null, $what . ': a reminder carries no Reply-To', json_encode(array_column($mail, 'reply_to')));
	check(strpos($mail[0]['html'], htmlspecialchars($name)) !== false && strpos($mail[0]['subject'], $name) !== false, $what . ': and still names who sent it');

	sign_signer_call('signer_open', $s['tokens']['ada@example.test']);
	sign_signer_call('signer_decline', $s['tokens']['ada@example.test'], array('reason' => 'no'));
	check(!in_array($email, $tos($caught()), true), $what . ': a decline is not mailed to them');
	check(sign_scalar('SELECT snr_sign_request_id FROM snr_sign_requests WHERE snr_sign_request_id = ? AND snr_delete_time IS NULL', array($rid)) == $rid,
		$what . ': the request is still there for every other admin');
};
$check_sender('demoted', function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_permission = 7 WHERE usr_user_id = ?')->execute(array((int)$u->key));
});
$check_sender('disabled', function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_is_disabled = true WHERE usr_user_id = ?')->execute(array((int)$u->key));
});
$check_sender('in the trash', function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_delete_time = now() WHERE usr_user_id = ?')->execute(array((int)$u->key));
});

// A sender still in good standing, for contrast.
$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
sign_ok(sign_call('request_remind', $aid, array('request_id' => (int)$s['request']->key)), 'a live sender');
$mail = $caught();
check($mail[0]['reply_to'] === $sender_email, 'is the Reply-To', json_encode($mail[0]['reply_to']));

harness_finish();
