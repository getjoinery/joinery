<?php
/** @joinery-test
 * name: sign_alone
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * "I am the only signer" (SignAlone): an admin signs their own draft and has
 * the finished PDF in the same call.
 *
 * What must not happen: a signature under anybody's name but the signed-in
 * admin's, a layout signed that is not the one shown, an email or a link to
 * anyone, a draft lost or frozen when signing is refused, a second signature,
 * a signature lost because the PDF could not be made at once.
 *
 * Needs the `qpdf` program; skipped where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_alone
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare() || PdfSeal::identity() === null) {
	harness_skip('signing alone', 'this box cannot prepare or seal PDFs (qpdf, a launcher that can hand it a file, or the sealing identity is missing)');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnAlo' . $suffix, 8);
$second = make_user('SgnAl2' . $suffix, 8);
$aid = (int)$admin->key;
$sid = (int)$second->key;
$caught = sign_capture_mail();
/** On-site notifications an admin has had. */
$notes = function (int $user): int { return (int)sign_scalar('SELECT COUNT(*) FROM ntf_notifications WHERE ntf_usr_user_id = ?', array($user)); };

$box = function (string $key, string $kind, array $more = array()): array {
	return $more + array('key' => $key, 'signer' => 'someone', 'kind' => $kind, 'page' => 1, 'x' => 72, 'y' => 500, 'w' => 150, 'h' => 50, 'required' => true, 'size' => 10);
};
/** A draft marked for an only signer, saved by $user with the given boxes. */
$alone = function (int $user, array $boxes) use ($aid): array {
	$request = sign_draft($aid, 'Only signer words');
	$state = sign_ok(sign_call('request_save', $user, array('request_id' => (int)$request->key, 'only_signer' => true, 'signers' => array(), 'fields' => $boxes)),
		'fixture: a draft for an only signer');
	$request->load();
	return array('request' => $request, 'state' => $state);
};
/** The signing page's boot data, as this admin sees it. */
$page = function (int $user, int $id): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/sign/admin/logic/admin_sign_alone_logic.php'));
	$session = SessionControl::get_instance();
	$session->set_api_user($user, null);
	try { return admin_sign_alone_logic(array('id' => $id)); } finally { $session->clear_api_user(); }
};
$sign = function (int $user, int $id, string $layout, array $values = array()): LogicResult {
	return sign_call('request_sign_alone', $user, array('request_id' => $id, 'layout' => $layout, 'values' => $values, 'signature_png' => sign_png(600, 200), 'how' => 'typed'));
};

// =====================================================================
section('the draft: the only signer is the admin at the keyboard');

$request = sign_draft($aid, 'Only signer words');
$id = (int)$request->key;
$state = sign_ok(sign_call('request_save', $aid, array('request_id' => $id, 'only_signer' => true,
	'signers' => array(
		array('key' => 'x', 'role' => 'signer', 'name' => 'Somebody Else', 'email' => 'else@example.test', 'order' => 4, 'passkey' => true),
		array('key' => 'y', 'role' => 'copy', 'name' => 'Carol', 'email' => 'carol@example.test')),
	'fields' => array($box('s', 'signature', array('signer' => 'x')), $box('n', 'name', array('signer' => 'nobody', 'y' => 600, 'h' => 16)), $box('d', 'date', array('y' => 640, 'h' => 16)), $box('w', 'datetime', array('y' => 670, 'w' => 170, 'h' => 16))))),
	'a draft is saved with "I am the only signer"');
check($state['only_signer'] === true && count($state['signers']) === 1, 'it has one signer, whoever the browser listed', json_encode($state['signers']));
$one = $state['signers'][0];
$me = SignAlone::identity($aid);
check($one['email'] === strtolower((string)$admin->get('usr_email')) && $one['name'] === $me['name'] && $me['name'] !== '' && $one['passkey'] === false,
	'named from the admin\'s account, never from the browser', json_encode($one));
check(count($state['fields']) === 4 && array_column($state['fields'], 'kind') === array('signature', 'name', 'date', 'datetime') && array_unique(array_column($state['fields'], 'signer')) === array($one['key']), 'every box is theirs, none dropped');
check($state['keys'] === array('x' => $one['key']), 'and the browser\'s key for the signer became the row\'s', json_encode($state['keys']));

$again = sign_ok(sign_call('request_save', $aid, array('request_id' => $id, 'signers' => $state['signers'], 'fields' => $state['fields'])), 'a save that does not say keeps the mark');
check($again['only_signer'] === true, 'still for an only signer');

// =====================================================================
section('nothing about sending stands in the way');

harness_set_setting_mem('sign_disclosure', ' ');
$checked = sign_ok(sign_call('request_send', $aid, array('request_id' => $id)), 'the editor\'s check');
check($checked['problems'] === array() && $checked['sign_url'] === '/plugins/sign/admin/admin_sign_alone?id=' . $id, 'has no problem, and says where to sign', json_encode($checked));
sign_refused(sign_call('request_send', $aid, array('request_id' => $id, 'confirm' => true)), 'it cannot be sent', 'only signer');

$bare = $alone($aid, array($box('d', 'date')));
$checked = sign_ok(sign_call('request_send', $aid, array('request_id' => (int)$bare['request']->key)), 'a draft with no signature box');
check(count($checked['problems']) === 1 && stripos($checked['problems'][0], 'signature box') !== false, 'is told to place one', json_encode($checked['problems']));
$r = $page($aid, (int)$bare['request']->key);
check($r->redirect === '/plugins/sign/admin/admin_sign_edit?id=' . (int)$bare['request']->key, 'and its signing page goes back to the editor', (string)$r->redirect);

$normal = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1)));
$r = $page($aid, (int)$normal['request']->key);
check((string)$r->redirect !== '', 'a draft with other signers has no signing page');
sign_refused($sign($aid, (int)$normal['request']->key, 'x'), 'and cannot be signed this way', 'not set up for one signer');

// =====================================================================
section('signing');

$shown = $page($aid, $id)->data['boot'];
check($shown['state']['step'] === 'document' && count($shown['state']['fields']) === 4 && $shown['state']['name'] === $me['name'], 'the page opens on the document, with the boxes');
$name_box = 0;
foreach ($shown['state']['fields'] as $f) if ($f['kind'] === 'name') { $name_box = $f['id']; check($f['value'] === $me['name'], 'the name box holds their name', $f['value']); }
$layout = $shown['alone']['layout'];
check((new SignRequest($id, true))->status() === SignRequest::DRAFT && SignLog::count($id, 'only_signer') === 0, 'looking at it changes nothing: it is still a draft that can be edited');

sign_refused($sign($aid, $id, $layout), 'a required box left empty is refused', 'is empty');
sign_refused(sign_call('request_sign_alone', $aid, array('request_id' => $id, 'layout' => $layout, 'values' => array($name_box => 'Me'))), 'so is a missing signature', 'signature is missing');
$moved = $state['fields'];
$moved[0]['y'] = 300;
sign_ok(sign_call('request_save', $aid, array('request_id' => $id, 'fields' => $moved)), 'fixture: a box is moved in another tab');
sign_refused($sign($aid, $id, $layout, array($name_box => 'Me')), 'a layout that is not the one shown is refused', 'was changed after you opened it');
check((new SignRequest($id, true))->status() === SignRequest::DRAFT && SignLog::count($id, 'signed') === 0, 'after each refusal it is an unsigned draft');

Access::setPerson($aid, $sid);
sign_refused($sign($aid, $id, $layout, array($name_box => 'Me')), 'an administrator in their account through Log in as user cannot sign for them', 'Log in as user');
$r = $page($aid, $id);
check($r->redirect === '/plugins/sign/admin/admin_sign_edit?id=' . $id, 'nor open the signing page', (string)$r->redirect);
$copy = sign_ok(sign_call('request_copy', $aid, array('request_id' => $id)), 'what they may do');
$entry = (new MultiSignEvent(array('sne_snr_sign_request_id' => (int)$copy['request_id'], 'sne_kind' => 'created')))->first();
$facts = $entry ? $entry->detail() : array();
check((int)($facts['user_id'] ?? 0) === $aid && (int)($facts['administrator_id'] ?? 0) === $sid
	&& strpos(SignWords::event('created', $facts), SignPeople::name($sid)) !== false, 'is in the log under both names', json_encode($facts));
Access::setPerson($aid, $aid);

$layout = $page($aid, $id)->data['boot']['alone']['layout'];
$before = $notes($aid);
$done = sign_ok($sign($aid, $id, $layout, array($name_box => $me['name'])), 'the admin signs');
$request = new SignRequest($id, true);
check($request->status() === SignRequest::COMPLETED && !empty($done['download']['url']), 'the finished PDF is ready in the same call', json_encode($done));
check(substr($done['download']['name'], -13) === ' (signed).pdf', 'with a name made from the title', $done['download']['name']);
$final = new File((int)$request->get('snr_fil_file_id_final'), true);
check($done['download']['url'] === (string)$final->get_url() && (int)$final->get('fil_min_permission') === 8 && !$final->get('fil_private'), 'at an address that opens for level 8 alone');

$words = (string)DocumentText::extractBytes((string)$final->read_bytes(), 'application/pdf', 200000)['text'];
check(strpos($words, 'Only signer words') !== false && strpos($words, 'Certificate of completion') !== false, 'it is the document, with the certificate');
check(strpos($words, 'Not sent') !== false && strpos($words, 'Signed in as') !== false && strpos($words, 'Opened the document') === false && strpos($words, 'as sent') === false,
	'which says it was signed here by its only signer, and claims no sending');
$stamped = (string)(new SignField((int)$state['field_keys']['w'], true))->get('snf_value');
check($stamped !== '' && strpos($words, $stamped) !== false, 'the date and time box is stamped on the page', $stamped);
check(strpos($words, strtolower((string)$admin->get('usr_email'))) !== false, 'and names them');

$kinds = array();
foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $id), array('sne_sign_event_id' => 'ASC')) as $event) $kinds[] = (string)$event->get('sne_kind');
check($kinds === array('created', 'only_signer', 'consented', 'signed', 'all_signed', 'completed'), 'the log tells that story', json_encode($kinds));
$verified = sign_ok(sign_call('request_verify', $aid, array('request_id' => $id)), 'the log is checked');
check($verified['ok'] === true, 'and is intact', $verified['message']);
$signer = SignTurns::signers($id)[0];
check((int)$signer->get('sns_usr_user_id') === $aid && $signer->get('sns_status') === SignSigner::SIGNED && $signer->get('sns_signature_how') === 'typed', 'the signer row holds the account that signed');
check($request->get('snr_disclosure') === SignAlone::AGREEMENT && $request->get('snr_source_sha256') !== '' && !$request->get('snr_sent_time'), 'the request keeps what they agreed to, and was never sent');

check($caught() === array() && (int)sign_scalar('SELECT COUNT(*) FROM snl_sign_links WHERE snl_snr_sign_request_id = ?', array($id)) === 0, 'no email went out and no link was made');
check(SignSweep::announceOwed() === 0 && $caught() === array(), 'and the task owes nobody one');
check($notes($aid) === $before, 'nor is the admin notified of what is on their screen');

sign_refused($sign($aid, $id, $layout, array($name_box => 'Me')), 'it cannot be signed twice', 'already been signed');
sign_refused(sign_call('request_save', $aid, array('request_id' => $id, 'title' => 'Changed')), 'nor edited');

// =====================================================================
section('another admin at the same draft signs as themselves');

$d = $alone($aid, array($box('s', 'signature')));
$did = (int)$d['request']->key;
$layout = $page($sid, $did)->data['boot']['alone']['layout'];
sign_ok($sign($sid, $did, $layout), 'a second admin signs the first admin\'s draft');
$signer = SignTurns::signers($did)[0];
$request = new SignRequest($did, true);
check($signer->get('sns_email') === strtolower((string)$second->get('usr_email')) && (int)$signer->get('sns_usr_user_id') === $sid && (int)$request->get('snr_usr_user_id') === $sid,
	'under their own name: nobody signs as somebody else', (string)$signer->get('sns_email'));

$copied = sign_ok(sign_call('request_copy', $aid, array('request_id' => $did)), 'it is copied as a new draft');
$copy = new SignRequest((int)$copied['request_id'], true);
sign_register($copy);
check($copy->onlySigner() && $copy->status() === SignRequest::DRAFT, 'the copy is still for an only signer');
$state = SignRequests::state($copy);
$state = sign_ok(sign_call('request_save', $aid, array('request_id' => (int)$copy->key, 'only_signer' => false,
	'signers' => array_merge($state['signers'], array(array('key' => 'b', 'role' => 'signer', 'name' => 'Bob', 'email' => 'bob@example.test'))), 'fields' => $state['fields'])), 'unticked, it takes other signers again');
check($state['only_signer'] === false && count($state['signers']) === 2, 'and is an ordinary draft');

// =====================================================================
section('a PDF that cannot be made at once is made later');

$d = $alone($aid, array($box('s', 'signature')));
$lid = (int)$d['request']->key;
$request = $d['request'];
$before = $notes($aid);
// The finisher is stopped after the signature is written: everything up to
// `finishing` is what sign() commits before it asks for the PDF.
$session = SessionControl::get_instance();
$session->set_api_user($aid, null);
$locked = new ReflectionMethod('SignAlone', 'signLocked');
$layout = $page($aid, $lid)->data['boot']['alone']['layout'];
$session->set_api_user($aid, null);
SystemBase::rule_checked_write(function () use ($locked, $lid, $layout, $aid) {
	DbConnector::transaction(function ($db) use ($locked, $lid, $layout, $aid) {
		$locked->invoke(null, SignRequests::lock($db, $lid), array('layout' => $layout, 'signature_png' => sign_png(600, 200), 'how' => 'drawn'), $aid);
	});
});
$session->clear_api_user();
$request->load();
check($request->status() === SignRequest::FINISHING, 'signed, with the PDF still to make');
SignSweep::finishDue(50);
$request->load();
check($request->status() === SignRequest::FINISHING, 'the task leaves it alone while the call that signed may be making it');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE snr_sign_requests SET snr_finish_after_time = (now() AT TIME ZONE 'UTC') - interval '1 minute' WHERE snr_sign_request_id = ?")->execute(array($lid));
SignSweep::finishDue(50);
$request->load();
check($request->status() === SignRequest::COMPLETED, 'and makes it once that time has passed');
check($notes($aid) === $before + 1 && $caught() === array(), 'the admin, no longer waiting, is notified on the site; still no email', (string)($notes($aid) - $before));

harness_finish();
