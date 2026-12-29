<?php
/** @joinery-test
 * name: sign_access
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/plugins/sign/logic/*_logic.php]
 * timeout: 300
 */
/**
 * Who may reach Joinery Sign's requests, rows and documents.
 *
 * Senders are the site's admins (level 8). Signed contracts are not for an
 * Editor to read. What is pinned here is that no door forgets: every sender
 * action, the upload, each model's read and write, the stored documents'
 * /uploads gate, and the generic REST endpoint, which must not reach these
 * rows at all.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_access
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare()) {
	harness_skip('access', 'the qpdf program (or a launcher that can hand it a file) is not on this box');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnAcc' . $suffix, 8);
$second = make_user('SgnAc2' . $suffix, 8);
$editor = make_user('SgnAc7' . $suffix, 7);
$member = make_user('SgnAc0' . $suffix, 0);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$session = SessionControl::get_instance();
$as = function (int $user_id, callable $work, ?int $level = null) use ($session) {
	$session->set_api_user($user_id, null, $level);
	try { return $work($session); } finally { $session->clear_api_user(); }
};

$draft = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1)));
$did = (int)$draft['request']->key;
$sent = sign_sent($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1)), array(), $caught);
$rid = (int)$sent['request']->key;
$signer_id = (int)sign_scalar('SELECT sns_sign_signer_id FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? ORDER BY 1 LIMIT 1', array($rid));

// =====================================================================
section('every sender action needs an admin');

$actions = array(
	'request_create'      => array('file_id' => 1),
	'request_save'        => array('request_id' => $did, 'title' => 'Taken over'),
	'request_send'        => array('request_id' => $did, 'confirm' => true),
	'request_copy'        => array('request_id' => $rid),
	'request_verify'      => array('request_id' => $rid),
	'request_remind'      => array('request_id' => $rid),
	'request_email'       => array('request_id' => $rid, 'signer' => $signer_id, 'email' => 'mine@example.test'),
	'request_void'        => array('request_id' => $rid, 'reason' => 'x'),
	'request_sign_myself' => array('request_id' => $rid, 'signer' => $signer_id),
	'request_sign_alone'  => array('request_id' => $did, 'layout' => 'x'),
	'request_passkey_options' => array('request_id' => $did, 'layout' => 'x'),
	'request_retry'       => array('request_id' => $rid),
	'request_delete'      => array('request_id' => $rid),
);
$found = array();
foreach (glob(PathHelper::getIncludePath('plugins/sign/logic') . '/request_*_logic.php') as $file) $found[] = basename($file, '_logic.php');
sort($found);
$listed = array_keys($actions);
sort($listed);
check($found === $listed, 'this test knows every sender action the plugin has', json_encode(array_diff($found, $listed)));
foreach ($actions as $action => $input) {
	sign_refused(sign_call($action, (int)$editor->key, $input), $action . ' refuses a level-7 session', 'admin');
	sign_refused(sign_call($action, (int)$member->key, $input), $action . ' refuses a member', 'admin');
	$meta = call_user_func($action . '_logic_descriptor');
	check(($meta['auth']['min_user_permission'] ?? 0) === 8 && !empty($meta['auth']['requires_browser_session']) && ($meta['requires_setting'] ?? '') === 'sign_active',
		$action . ' declares level 8, a browser session and the plugin\'s switch at the API\'s own door');
}
// The level is the session's: the same admin, in a session lowered to 7.
$lowered = $as($aid, function () use ($did) {
	require_once(PathHelper::getIncludePath('plugins/sign/logic/request_save_logic.php'));
	return request_save_logic(array('request_id' => $did, 'title' => 'Lowered'));
}, 7);
check($lowered->error !== null, 'an admin in a session lowered to 7 is refused too');
check((new SignRequest($did, true))->get('snr_title') !== 'Taken over' && (new SignRequest($rid, true))->status() === SignRequest::SENT && $caught() === array(),
	'and nothing changed');

// =====================================================================
section('requests belong to the site: a second admin');

$r = sign_ok(sign_call('request_save', (int)$second->key, array('request_id' => $did, 'title' => 'Edited by the second admin',
	'signers' => $draft['state']['signers'], 'fields' => $draft['state']['fields'])), 'a second admin saves the first admin\'s draft');
check($r['title'] === 'Edited by the second admin', 'and it is saved');
sign_ok(sign_call('request_verify', (int)$second->key, array('request_id' => $rid)), 'checks the log of the first admin\'s request');
sign_ok(sign_call('request_void', (int)$second->key, array('request_id' => $rid, 'reason' => 'Second admin')), 'and cancels it');
$caught();

// =====================================================================
section('the models');

$sent = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$rid = (int)$sent['request']->key;
$rows = array(
	'SignRequest' => new SignRequest($rid, true),
	'SignSigner'  => SignTurns::signers($rid)[0],
	'SignField'   => SignRequests::fields($rid)[0],
	'SignLink'    => new SignLink((int)sign_scalar('SELECT snl_sign_link_id FROM snl_sign_links WHERE snl_snr_sign_request_id = ? LIMIT 1', array($rid)), true),
	'SignEvent'   => new SignEvent((int)sign_scalar('SELECT sne_sign_event_id FROM sne_sign_events WHERE sne_snr_sign_request_id = ? LIMIT 1', array($rid)), true),
);
foreach ($rows as $class => $row) {
	$can = array();
	foreach (array('editor' => $editor, 'member' => $member, 'admin' => $second) as $who => $user) {
		$can[$who] = $as((int)$user->key, function ($session) use ($row) { return array($row->can_read($session), $row->can_write($session)); });
	}
	check($can['editor'] === array(false, false) && $can['member'] === array(false, false), $class . ': a level-7 session and a member can neither read nor change a row', json_encode($can));
	check($can['admin'] === array(true, true), $class . ': any admin can, sender or not');
	check($class::$api_readable === false && $class::$api_writable === false && empty($class::$ai_readable), $class . ' is not a REST resource and not readable by the AI surface');
	check($class::access_level('read') === 8 && $class::access_level('write') === 8 && $class::$owner_column === false, $class . ' reads and writes at 8, with no owner rule');
}
// The sender is recorded, not an owner: the first admin, demoted, has no way in.
DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_permission = 0 WHERE usr_user_id = ?')->execute(array((int)$member->key));
$own = $as($aid, function ($session) use ($rows) { return $rows['SignRequest']->can_read($session); }, 0);
check($own === false, 'the admin who sent a request, in a session at level 0, cannot read it: sending is not owning');

check(SignSigner::access_level('permanent_delete') === 8 && SignField::access_level('permanent_delete') === 8, 'taking a signer or a box off a draft needs 8');
check(SignRequest::access_level('permanent_delete') === 9 && SignLink::access_level('permanent_delete') === 9 && SignEvent::access_level('permanent_delete') === 9,
	'removing a request or a link for good needs 9');
check(SignSigner::column_access_level('sns_signature_png', 'write') === 9 && SignLink::column_access_level('snl_token_sha256', 'write') === 9,
	'a stored signature and a link\'s token hash need 9 to change on an existing row: no admin action does');

$draft2 = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1)));
$d2 = (int)$draft2['request']->key;
$removed = $as((int)$second->key, function () use ($d2) {
	SignRequests::fields($d2)[0]->permanent_delete();
	SignTurns::signers($d2)[1]->permanent_delete();
	return array(count(SignRequests::fields($d2)), count(SignTurns::signers($d2)));
});
check($removed === array(1, 1), 'a level-8 session removes a box and a signer from a draft (the signer\'s boxes go with it)', json_encode($removed));
$refused = $as((int)$second->key, function () use ($rid) {
	$out = array();
	foreach (array(SignRequests::fields($rid)[0], SignTurns::signers($rid)[0]) as $row) {
		try { $row->permanent_delete(); $out[] = false; } catch (DisplayableUserException $e) { $out[] = true; }
	}
	return $out;
});
check($refused === array(true, true), 'and is refused on a request that has been sent');

// =====================================================================
section('the stored documents');

$source = new File((int)$rows['SignRequest']->get('snr_fil_file_id_source'), true);
$views = array();
foreach (array('editor' => array((int)$editor->key, null), 'member' => array((int)$member->key, null), 'the uploader, demoted' => array($aid, 0),
	'the uploader' => array($aid, null), 'another admin' => array((int)$second->key, null)) as $who => $pair) {
	$views[$who] = $as($pair[0], function ($session) use ($source) { return (bool)$source->is_viewable($session); }, $pair[1]);
}
check($views['editor'] === false && $views['member'] === false, 'a level-7 session and a member are refused at a document\'s /uploads address', json_encode($views));
check($views['the uploader, demoted'] === false, 'so is the admin who uploaded it, once demoted: there is no owner pass');
check($views['the uploader'] === true && $views['another admin'] === true, 'any admin opens it');
check(!$source->is_public(), 'and it is never treated as a public file');
$url = $source->mintSignedUrl('original', 60);
parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
check($source->verify_signed_request('original', $q['expires'], $q['sig']) === true && $source->verify_signed_request('original', $q['expires'], str_repeat('0', 64)) === false,
	'a signer reaches the bytes only through an address the plugin minted');

harness_finish();
