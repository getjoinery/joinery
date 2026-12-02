<?php
/** @joinery-test
 * name: sign_sweep
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * What Joinery Sign does on a timer (the SignSweep task) and an admin's
 * reminders.
 *
 * What must not happen: a request staying open past its last day, a stranger
 * who ignores the mail being reminded for ever, a reminder a day early, a
 * document some request still points at being removed, an upload nobody
 * claimed being kept.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_sweep
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare()) {
	harness_skip('the task', 'the qpdf program (or a launcher that can hand it a file) is not on this box');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnSwp' . $suffix, 8);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$db = DbConnector::get_instance()->get_db_link();
$age = function (int $request_id, string $column, string $interval) use ($db) {
	$db->prepare("UPDATE snr_sign_requests SET $column = (now() AT TIME ZONE 'UTC') - interval '$interval' WHERE snr_sign_request_id = ?")->execute(array($request_id));
};
$people = array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 2));

// =====================================================================
section('expiry');

$live = sign_sent($aid, $people, array('in_order' => true, 'remind_days' => 0), $caught);
$old = sign_sent($aid, $people, array('in_order' => true, 'remind_days' => 0), $caught);
$oid = (int)$old['request']->key;
$age($oid, 'snr_expires_time', '1 minute');
check(SignSweep::expire() >= 1, 'the task expires a request past its last day');
$old['request']->load();
$live['request']->load();
check($old['request']->status() === SignRequest::EXPIRED && $live['request']->status() === SignRequest::SENT, 'that one, and not one still inside its days');
check(SignLog::count($oid, 'expired') === 1 && SignLog::verify($old['request'])['ok'], 'it is logged');
$mail = $caught();
check(count($mail) === 1 && $mail[0]['to'] === (string)$admin->get('usr_email') && strpos($mail[0]['html'], 'Ada') !== false, 'the sender is told, with who had not signed',
	json_encode(array_column($mail, 'to')));
check(sign_step($old['tokens']['ada@example.test']) === 'expired', 'a signer\'s link says it expired');
sign_refused(sign_through($old['tokens']['ada@example.test']), 'and can no longer sign', 'no longer be signed');
check(SignSweep::expire() === 0 && $caught() === array(), 'a second run expires nothing twice');

// =====================================================================
section('reminders the task sends');

$r = sign_sent($aid, $people, array('in_order' => true, 'remind_days' => 3), $caught);
$rid = (int)$r['request']->key;
$ada_id = (int)sign_scalar("SELECT sns_sign_signer_id FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? AND sns_email = 'ada@example.test'", array($rid));
check(SignSweep::remind() === 0 && $caught() === array(), 'nothing is due on the day it was sent');
$age($rid, 'snr_last_remind_time', '2 days 23 hours');
check(SignSweep::remind() === 0, 'nor an hour short of three days');
$age($rid, 'snr_last_remind_time', '3 days 1 minute');
check(SignSweep::remind() === 1, 'three days after the invitation, one reminder goes out');
$mail = $caught();
check(count($mail) === 1 && $mail[0]['to'] === 'ada@example.test' && strpos($mail[0]['subject'], 'Reminder: ') !== false, 'to the signer whose turn it is, not to one still waiting',
	json_encode(array_column($mail, 'subject')));
check(strpos($mail[0]['html'], 'choose Decline') !== false, 'and it says how to make the reminders stop');
$fresh = sign_token_in($mail[0]);
check($fresh !== '' && $fresh !== $r['tokens']['ada@example.test'] && sign_step($fresh) === 'cover' && sign_step($r['tokens']['ada@example.test']) === 'cover',
	'it carries a new link, and the earlier one still works');
check(SignLog::count($rid, 'reminded') === 1 && (int)sign_scalar('SELECT sns_remind_count FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($ada_id)) === 1,
	'one log entry for the run, and one counted against the signer');
check(SignSweep::remind() === 0, 'the days start again from the reminder');

for ($i = 0; $i < 6; $i++) {
	$age($rid, 'snr_last_remind_time', '3 days 1 minute');
	SignSweep::remind();
}
$sent = $caught();
check(count($sent) === 4 && (int)sign_scalar('SELECT sns_remind_count FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($ada_id)) === 5,
	'a signer who ignores the mail gets five reminders and never a sixth', (string)count($sent));
$age($rid, 'snr_last_remind_time', '3 days 1 minute');
check(SignSweep::remind() === 0 && (int)sign_scalar("SELECT COUNT(*) FROM snr_sign_requests WHERE snr_sign_request_id = ? AND snr_last_remind_time > (now() AT TIME ZONE 'UTC') - interval '1 minute'", array($rid)) === 1,
	'and the task stops asking about that request every minute');

$off = sign_sent($aid, $people, array('in_order' => true, 'remind_days' => 0), $caught);
$age((int)$off['request']->key, 'snr_last_remind_time', '40 days');
check(SignSweep::remind() === 0 && $caught() === array(), 'a request with reminders set to 0 is never reminded');

// =====================================================================
section('an admin\'s reminder');

$m = sign_sent($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1)), array(), $caught);
$mid = (int)$m['request']->key;
$r1 = sign_ok(sign_call('request_remind', $aid, array('request_id' => $mid)), 'an admin reminds straight after sending');
check($r1['reminded'] === 2 && count($caught()) === 2, 'everyone whose turn it is gets one');
sign_refused(sign_call('request_remind', $aid, array('request_id' => $mid)), 'a second within the hour is refused', 'less than an hour ago');
sign_ok(sign_through($m['tokens']['ada@example.test']), 'fixture: Ada signs');
$db->prepare("UPDATE sne_sign_events SET sne_time = '2020-01-01 00:00:00' WHERE sne_snr_sign_request_id = ? AND sne_kind = 'reminded'")->execute(array($mid));
$r2 = sign_ok(sign_call('request_remind', $aid, array('request_id' => $mid)), 'an hour on');
$mail = $caught();
check($r2['reminded'] === 1 && array_column($mail, 'to') === array('bob@example.test'), 'only those who have not signed are reminded', json_encode(array_column($mail, 'to')));
sign_refused(sign_call('request_remind', $aid, array('request_id' => $oid)), 'an expired request cannot be reminded', 'out for signature');

// =====================================================================
section('files nobody points at');

$orphan_new = sign_upload($aid, pdffix_simple('Never claimed, today'));
$orphan_old = sign_upload($aid, pdffix_simple('Never claimed, last week'));
$db->prepare("UPDATE fil_files SET fil_create_time = now() - interval '2 days' WHERE fil_file_id = ?")->execute(array((int)$orphan_old->key));
$claimed_source = (int)$m['request']->get('snr_fil_file_id_source');
$db->prepare("UPDATE fil_files SET fil_create_time = now() - interval '30 days' WHERE fil_file_id = ?")->execute(array($claimed_source));
$trashed = (int)sign_scalar("SELECT fil_file_id FROM fil_files WHERE fil_source = 'sign_document' AND fil_delete_time IS NOT NULL AND fil_usr_user_id = ? ORDER BY fil_file_id DESC LIMIT 1", array($aid));
check($trashed > 0, 'fixture: a raw upload in the trash');
$other = File::createFromBytes('not ours', 'other.txt', 'text/plain', $aid, array('fil_private' => true));
harness_register_model('File', (int)$other->key);
$db->prepare("UPDATE fil_files SET fil_create_time = now() - interval '30 days', fil_delete_time = now() WHERE fil_file_id = ?")->execute(array((int)$other->key));

$removed = SignSweep::cleanFiles();
check($removed >= 2, 'the task removes files', (string)$removed);
check(!File::check_if_exists((int)$orphan_old->key), 'an upload a day old that no request points at');
check(!File::check_if_exists($trashed), 'a raw upload in the trash');
check(File::check_if_exists((int)$orphan_new->key), 'but not an upload made today, which may be about to become a request');
check(File::check_if_exists($claimed_source), 'nor a document a request points at, however old');
check(File::check_if_exists((int)$other->key), 'nor any file that is not the plugin\'s own');

// =====================================================================
section('the task as the scheduler runs it');

$task = new SignSweep();
$result = $task->run(array());
check($result['status'] === 'success' && strpos($result['message'], 'finished') !== false, 'a run reports what it did', json_encode($result));
harness_set_setting_mem('sign_active', '0');
check($task->run(array())['status'] === 'skipped', 'and does nothing with Joinery Sign switched off');
harness_set_setting_mem('sign_active', '1');

harness_finish();
