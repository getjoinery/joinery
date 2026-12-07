<?php
/** @joinery-test
 * name: sign_delete
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * Deleting a signing request, its people and the admin who sent it.
 *
 * What must not happen: a request removed for good leaving a signer, a box,
 * a log entry, a link or a document behind; a document deleted from elsewhere
 * silently emptying a request; a request vanishing because the admin who sent
 * it was deleted; a level-8 admin removing a request for good.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_delete
 *
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare() || PdfSeal::identity() === null) {
	harness_skip('deleting', 'this box cannot prepare or seal PDFs');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnDel' . $suffix, 8);
$owner = make_user('SgnDl9' . $suffix, 9);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$rules = (int)sign_scalar("SELECT COUNT(*) FROM del_deletion_rules WHERE del_target_table IN ('snr_sign_requests','sns_sign_signers','snf_sign_fields','sne_sign_events','snl_sign_links')");
check($rules === 11, 'fixture: the plugin\'s eleven deletion rules are registered', (string)$rules);

$complete = function () use ($aid, $caught): SignRequest {
	$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1), array('Cy', 'cy@example.test', 1, 'copy')), array(), $caught);
	foreach ($s['tokens'] as $token) sign_through($token);
	$s['request']->load();
	SignFinisher::finish($s['request']);
	$s['request']->load();
	$caught();
	return $s['request'];
};
$counts = function (int $rid): array {
	$out = array();
	foreach (array('sns_sign_signers' => 'sns', 'snf_sign_fields' => 'snf', 'sne_sign_events' => 'sne', 'snl_sign_links' => 'snl') as $table => $prefix) {
		$out[$table] = (int)sign_scalar("SELECT COUNT(*) FROM $table WHERE {$prefix}_snr_sign_request_id = ?", array($rid));
	}
	return $out;
};

// =====================================================================
section('the trash');

$request = $complete();
$rid = (int)$request->key;
check($request->status() === SignRequest::COMPLETED, 'fixture: a completed request with two signers and a copy recipient');
$token = SignLink::mint(SignTurns::signers($rid)[0])['token'];
sign_ok(sign_call('request_delete', $aid, array('request_id' => $rid)), 'an admin moves it to the trash');
$request->load();
check((bool)$request->get('snr_delete_time') && min($counts($rid)) > 0, 'it is in the trash, with everything still there');
check(strpos(sign_step($token), 'not valid') !== false, 'a signer\'s link stops working while it is there');
sign_refused(sign_call('request_delete', $aid, array('request_id' => $rid, 'purge' => true)), 'a level-8 admin cannot remove it for good', 'level 9');
sign_ok(sign_call('request_delete', $aid, array('request_id' => $rid, 'undo' => true)), 'and can bring it back');
$request->load();
check(!$request->get('snr_delete_time') && sign_step($token) === 'completed', 'with its links working again');
sign_refused(sign_call('request_delete', (int)$owner->key, array('request_id' => $rid, 'purge' => true)), 'a request that is not in the trash cannot be removed for good', 'in the trash');

// =====================================================================
section('a document cannot be deleted out from under a request');

$source_id = (int)$request->get('snr_fil_file_id_source');
$final_id = (int)$request->get('snr_fil_file_id_final');
foreach (array('the document as sent' => $source_id, 'the finished PDF' => $final_id) as $what => $file_id) {
	$refused = false;
	try {
		(new File($file_id, true))->permanent_delete();
	} catch (Throwable $e) {
		$refused = true;
	}
	check($refused && File::check_if_exists($file_id), 'deleting ' . $what . ' from elsewhere is refused while the request points at it');
}

// =====================================================================
section('removed for good, nothing is left');

$before = $counts($rid);
check($before['sns_sign_signers'] === 3 && $before['snf_sign_fields'] === 4 && $before['sne_sign_events'] > 8 && $before['snl_sign_links'] >= 5, 'before: signers, boxes, log entries and links', json_encode($before));
sign_ok(sign_call('request_delete', (int)$owner->key, array('request_id' => $rid)), 'into the trash');
$r = sign_ok(sign_call('request_delete', (int)$owner->key, array('request_id' => $rid, 'purge' => true)), 'a level-9 admin removes it for good');
check(!SignRequest::check_if_exists($rid), 'the request is gone');
check(array_sum($counts($rid)) === 0, 'with every signer, box, log entry and link', json_encode($counts($rid)));
check(!File::check_if_exists($source_id) && !File::check_if_exists($final_id), 'and both documents');
check(strpos(sign_step($token), 'not valid') !== false, 'a link to it opens nothing');

// The engine's own path, for a caller that never heard of the plugin's action.
$request = $complete();
$rid = (int)$request->key;
$files = array((int)$request->get('snr_fil_file_id_source'), (int)$request->get('snr_fil_file_id_final'));
$request->permanent_delete();
check(!SignRequest::check_if_exists($rid) && array_sum($counts($rid)) === 0 && !File::check_if_exists($files[0]) && !File::check_if_exists($files[1]),
	'the model\'s own permanent delete does the whole job, whoever calls it');

// =====================================================================
section('deleting the admin who sent a request');

$sender = make_user('SgnDlS' . $suffix, 8);
$s = sign_sent((int)$sender->key, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$rid = (int)$s['request']->key;
$name = SignPeople::name((int)$sender->key);
$source_id = (int)$s['request']->get('snr_fil_file_id_source');
$dry = $sender->permanent_delete_dry_run();
$blocked = array_filter($dry['dependencies'] ?? array(), function ($d) { return !empty($d['blocks_deletion']) && strpos((string)($d['table'] ?? ''), 'sn') === 0; });
check($blocked === array(), 'nothing of the plugin\'s stands in the way of deleting the admin', json_encode($blocked));
DbConnector::get_instance()->get_db_link()->prepare('UPDATE snr_sign_requests SET snr_usr_user_id = ? WHERE snr_usr_user_id = ?')->execute(array(User::USER_DELETED, (int)$sender->key));
$s['request']->load();
check(SignRequest::check_if_exists($rid) && File::check_if_exists($source_id) && (int)$s['request']->get('snr_usr_user_id') === User::USER_DELETED,
	'the request and its document stay, sent by the deleted-user placeholder');
check(SignMail::senderName($s['request']) === $name && SignPeople::liveSender($s['request']) === null && SignPeople::name(User::USER_DELETED) === 'A former admin',
	'the sender\'s name at send time is still in the log, and no mail goes to the placeholder');
$rule = sign_scalar("SELECT del_action || ':' || COALESCE(del_action_value::text, '') FROM del_deletion_rules WHERE del_target_table = 'snr_sign_requests' AND del_target_column = 'snr_usr_user_id'");
check($rule === 'set_value:' . User::USER_DELETED, 'which is what the registered rule does when the user is deleted', (string)$rule);

harness_finish();
