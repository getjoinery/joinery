<?php
/** @joinery-test
 * name: sign_request
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * Making and sending a signing request (SignRequests, the sender's actions).
 *
 * What must not happen: a PDF that cannot be stamped later being accepted
 * now, somebody else's upload ending up in a request, the raw upload staying
 * readable, a stored document opening for a level below 8, a request sent
 * that nobody could sign.
 *
 * The upload is normalized by the `qpdf` program; where it is absent the
 * suite checks that creation says so and skips the rest.
 *
 * Run: php tests/run.php test-db --filter=sign_request
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnReq' . $suffix, 8);
$other = make_user('SgnOth' . $suffix, 8);
$editor = make_user('SgnEd' . $suffix, 7);
$aid = (int)$admin->key;

if (!sign_can_prepare()) {
	section('a site that cannot prepare PDFs');
	$upload = sign_upload($aid, pdffix_simple('Hello'));
	sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$upload->key)), 'creation says the site cannot prepare PDFs yet', 'cannot prepare');
	harness_skip('everything else', 'the qpdf program (or a launcher that can hand it a file) is not on this box');
	harness_finish();
	return;
}

// =====================================================================
section('a draft from an uploaded PDF');

$bytes = pdffix_simple('Agreement between two parties');
$upload = sign_upload($aid, $bytes, 'Service Agreement 2026.pdf');
check((int)$upload->get('fil_min_permission') === 8 && !$upload->get('fil_private') && $upload->get('fil_source') === 'sign_document',
	'the upload lands with a minimum level of 8 and no private flag');

$made = sign_ok(sign_call('request_create', $aid, array('file_id' => (int)$upload->key)), 'an admin makes a draft');
$request = new SignRequest((int)($made['request_id'] ?? 0), true);
sign_register($request);
check($request->status() === SignRequest::DRAFT && (int)$request->get('snr_usr_user_id') === $aid, 'it is a draft, sent by nobody yet, made by the admin');
check($request->get('snr_title') === 'Service Agreement 2026', 'titled from the file\'s name', (string)$request->get('snr_title'));
check($request->get('snr_upload_sha256') === hash('sha256', $bytes), 'the fingerprint of the file as uploaded is kept');
check($request->pages() === array(array('width' => 612, 'height' => 792)) || $request->pages() === array(array('width' => 612.0, 'height' => 792.0)),
	'each page\'s size is kept', json_encode($request->pages()));
check($request->uploadWarnings() === array(), 'with nothing to warn about');
check((int)$request->get('snr_expire_days') === 30 && (int)$request->get('snr_remind_days') === 3, 'expiry and reminders start from the site\'s settings');
check($made['edit_url'] === '/plugins/sign/admin/admin_sign_edit?id=' . (int)$request->key, 'the answer says where the editor is');

$source = new File((int)$request->get('snr_fil_file_id_source'), true);
check($source->get('fil_title') === 'sign-source.pdf' && $source->get('fil_source') === 'sign_document', 'the stored document is named for what it is, never for its title');
check((int)$source->get('fil_min_permission') === 8 && !$source->get('fil_private'), 'and opens for level 8 alone');
$stored = (string)$source->read_bytes();
check(strncmp($stored, '%PDF-', 5) === 0 && strpos((string)DocumentText::extractBytes($stored, 'application/pdf', 20000)['text'], 'Agreement between two parties') !== false,
	'it is the normalized PDF, with the document\'s words');
$upload->load();
check((bool)$upload->get('fil_delete_time'), 'the raw upload is in the trash');

$events = new MultiSignEvent(array('sne_snr_sign_request_id' => (int)$request->key));
$kinds = array();
foreach ($events as $event) $kinds[] = $event->get('sne_kind');
check($kinds === array('created') && SignLog::verify($request)['ok'], 'the log has one entry, created, and verifies');

// =====================================================================
section('uploads that are refused');

sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$upload->key)), 'the same upload cannot make a second request', 'no longer available');
sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$source->key)), 'nor can a stored document be claimed as an upload', 'no longer available');
$theirs = sign_upload((int)$other->key, $bytes);
sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$theirs->key)), 'another admin\'s upload is refused', 'no longer available');
$plain = File::createFromBytes($bytes, 'other.pdf', 'application/pdf', $aid, array('fil_private' => true));
harness_register_model('File', (int)$plain->key);
sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$plain->key)), 'a file that did not come through the plugin\'s upload is refused', 'no longer available');
sign_refused(sign_call('request_create', $aid, array('file_id' => 999999999)), 'an id that names nothing is refused', 'no longer available');

$mine = sign_upload((int)$editor->key, $bytes);
sign_refused(sign_call('request_create', (int)$editor->key, array('file_id' => (int)$mine->key)), 'a level-7 session cannot make a request', 'admin');
$session = SessionControl::get_instance();
$session->set_api_user((int)$editor->key, null);
$said = UploadPurposeRegistry::authorize('sign_document', (int)$editor->key, array('name' => 'a.pdf', 'size_bytes' => 100));
$session->clear_api_user();
check(is_string($said) && stripos($said, 'admin') !== false, 'nor open the upload', (string)$said);
$session->set_api_user($aid, null);
$ok = UploadPurposeRegistry::authorize('sign_document', $aid, array('name' => 'a.pdf', 'size_bytes' => 100));
$not_pdf = UploadPurposeRegistry::authorize('sign_document', $aid, array('name' => 'a.docx', 'size_bytes' => 100));
$too_big = UploadPurposeRegistry::authorize('sign_document', $aid, array('name' => 'a.pdf', 'size_bytes' => PdfWriter::MAX_SOURCE_BYTES + 1));
// The level is the session's: the same admin in a session lowered to 7 is refused.
$session->set_api_user($aid, null, 7);
$lowered = UploadPurposeRegistry::authorize('sign_document', $aid, array('name' => 'a.pdf', 'size_bytes' => 100));
$session->clear_api_user();
check($ok === null, 'an admin may open the upload', (string)$ok);
check(is_string($not_pdf) && is_string($too_big), 'but not for a file that is not a PDF, or one over 15 MB', $not_pdf . ' / ' . $too_big);
check(is_string($lowered), 'and not from a session lowered below 8, whatever the account\'s own level', (string)$lowered);

$broken = sign_upload($aid, 'this is not a PDF at all');
sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$broken->key)), 'a file that is not a PDF is refused in words', 'could not be read');
$broken->load();
check((bool)$broken->get('fil_delete_time'), 'and its upload is in the trash all the same');

// =====================================================================
section('locked and password-protected PDFs');

$qpdf = PdfWriter::qpdfPath();
// qpdf makes them, in the temporary directory under names ending .pdf: a
// distribution's AppArmor profile (Ubuntu's) lets it read and write little else.
$tmp = harness_owned_scratch_dir('sign_request');
file_put_contents($tmp . '/plain.pdf', $bytes);
$run = function (array $cmd): int {
	$proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	return proc_close($proc);
};
$made_owner = $run(array($qpdf, '--encrypt', '', 'owner-secret', '256', '--modify=none', '--', $tmp . '/plain.pdf', $tmp . '/owner.pdf'));
$made_user = $run(array($qpdf, '--encrypt', 'open-secret', 'owner-secret', '256', '--', $tmp . '/plain.pdf', $tmp . '/user.pdf'));
check($made_owner === 0 && $made_user === 0, 'fixture: a locked and a password-protected copy');

$locked = sign_upload($aid, (string)file_get_contents($tmp . '/owner.pdf'), 'Locked.pdf');
$made = sign_ok(sign_call('request_create', $aid, array('file_id' => (int)$locked->key, 'title' => "  A  title\twith   a tab  ")), 'a PDF its author locked against editing is accepted');
$request = new SignRequest((int)($made['request_id'] ?? 0), true);
sign_register($request);
check($request->uploadWarnings() === array('restrictions_removed'), 'with the warning kept on the request', json_encode($request->uploadWarnings()));
check(strpos(SignRequests::warningWords('restrictions_removed'), 'lock was removed') !== false, 'which the editor shows in plain words');
check($request->get('snr_title') === 'A  title with   a tab', 'a title given is used, trimmed, on one line', (string)$request->get('snr_title'));

$secured = sign_upload($aid, (string)file_get_contents($tmp . '/user.pdf'), 'Secret.pdf');
sign_refused(sign_call('request_create', $aid, array('file_id' => (int)$secured->key)), 'a PDF that needs a password to open is refused, saying what to do', 'without the password');

// =====================================================================
section('the editor saves a layout');

$caught = sign_capture_mail();
$draft = sign_draft($aid, 'Layout words');
$rid = (int)$draft->key;
$state = sign_ok(sign_call('request_save', $aid, array(
	'request_id' => $rid, 'title' => " Lease\n2027 ", 'message' => "Please\0 sign.\nThanks", 'in_order' => true, 'expire_days' => 9999, 'remind_days' => -4,
	'signers' => array(
		array('key' => 'a', 'role' => 'signer', 'name' => ' Ada  Lovelace ', 'email' => ' ADA@Example.Test ', 'order' => 2),
		array('key' => 'b', 'role' => 'signer', 'name' => 'Bob', 'email' => 'bob@example.test', 'order' => 1),
		array('key' => 'c', 'role' => 'copy', 'name' => 'Carol', 'email' => 'carol@example.test', 'order' => 1),
	),
	'fields' => array(
		array('key' => 'f1', 'signer' => 'a', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 600, 'w' => 180, 'h' => 10),
		array('key' => 'f2', 'signer' => 'a', 'kind' => 'initials', 'page' => 1, 'x' => 5000, 'y' => -20, 'w' => 60, 'h' => 500),
		array('key' => 'f3', 'signer' => 'b', 'kind' => 'text', 'page' => 9, 'x' => 100, 'y' => 100, 'w' => 200, 'h' => 18, 'label' => 'Your title', 'size' => 99, 'required' => false),
		array('key' => 'f4', 'signer' => 'c', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 300, 'w' => 150, 'h' => 50),
		array('key' => 'f5', 'signer' => 'nobody', 'kind' => 'date', 'page' => 1, 'x' => 72, 'y' => 300, 'w' => 100, 'h' => 16),
		array('key' => 'f6', 'signer' => 'b', 'kind' => 'signature', 'page' => 1, 'x' => 300, 'y' => 600, 'w' => 150, 'h' => 50, 'required' => false),
	),
)), 'a layout is saved');
check($state['title'] === 'Lease 2027' && $state['message'] === "Please sign.\nThanks" && $state['in_order'] === true, 'the title is one line; the note keeps its lines, and all of it but a NUL', json_encode(array($state['title'], $state['message'])));
check($state['expire_days'] === 365 && $state['remind_days'] === 0, 'expiry is held to 365 days and reminders to zero or more', $state['expire_days'] . ' ' . $state['remind_days']);
check(count($state['signers']) === 3 && count($state['keys']) === 3 && ctype_digit($state['keys']['a']), 'three people, and the answer says which row each of the browser\'s keys became', json_encode($state['keys']));
$by_name = array();
foreach ($state['signers'] as $one) $by_name[$one['name']] = $one;
check(isset($by_name['Ada Lovelace']) || isset($by_name['Ada  Lovelace']), 'a name is trimmed', json_encode(array_keys($by_name)));
$ada = $by_name['Ada  Lovelace'] ?? $by_name['Ada Lovelace'];
check($ada['email'] === 'ada@example.test', 'an email is trimmed and lower-cased', $ada['email']);
check(count($state['fields']) === 4, 'a box for a copy recipient or for nobody is not kept', (string)count($state['fields']));
$boxes = array();
foreach ($state['fields'] as $one) $boxes[$one['kind'] . ':' . $one['signer']] = $one;
$sig = $boxes['signature:' . $state['keys']['a']];
check(abs($sig['h'] - 60) < 0.01 && $sig['required'] === true, 'a signature box is 3:1 and always required', json_encode($sig));
$ini = $boxes['initials:' . $state['keys']['a']];
check(abs($ini['h'] - 40) < 0.01 && abs($ini['x'] - (612 - 60)) < 0.01 && $ini['y'] == 0, 'an initials box is 3:2 and is held inside its page', json_encode($ini));
$txt = $boxes['text:' . $state['keys']['b']];
check($txt['page'] === 1 && $txt['size'] === 14 && $txt['required'] === false && $txt['label'] === 'Your title', 'a box on a page that does not exist goes to the last page; text size is 8 to 14', json_encode($txt));
check($boxes['signature:' . $state['keys']['b']]['required'] === true, 'a signature box cannot be made optional');

// Saved again with one person and one box gone, using the rows' real ids.
$keep = array_values(array_filter($state['signers'], function ($one) { return $one['name'] !== 'Carol'; }));
$keep_boxes = array_values(array_filter($state['fields'], function ($one) { return $one['kind'] !== 'text'; }));
$again = sign_ok(sign_call('request_save', $aid, array('request_id' => $rid, 'signers' => $keep, 'fields' => $keep_boxes)), 'saved again without one person and one box');
check(count($again['signers']) === 2 && count($again['fields']) === 3, 'they come off the draft', count($again['signers']) . ' ' . count($again['fields']));
check((int)sign_scalar('SELECT COUNT(*) FROM sns_sign_signers WHERE sns_snr_sign_request_id = ?', array($rid)) === 2
	&& (int)sign_scalar('SELECT COUNT(*) FROM snf_sign_fields WHERE snf_snr_sign_request_id = ?', array($rid)) === 3, 'in the tables too');
check($again['signers'][0]['key'] === $state['keys']['b'] && $again['fields'][0]['key'] === $keep_boxes[0]['key'], 'and the rows that stayed kept their ids');
$gone = sign_ok(sign_call('request_save', $aid, array('request_id' => $rid, 'signers' => array($keep[0]), 'fields' => $keep_boxes)), 'a signer removed while their boxes are still sent');
check(count($gone['signers']) === 1 && count($gone['fields']) < 3, 'takes their boxes along', count($gone['fields']) . ' boxes');

$many = array();
for ($i = 0; $i < Sign::MAX_PEOPLE + 1; $i++) $many[] = array('key' => 'm' . $i, 'role' => 'signer', 'name' => 'P' . $i, 'email' => "p$i@example.test", 'order' => 1);
sign_refused(sign_call('request_save', $aid, array('request_id' => $rid, 'signers' => $many, 'fields' => array())), 'a twenty-first person is refused', 'at most');
sign_refused(sign_call('request_save', (int)$editor->key, array('request_id' => $rid, 'title' => 'x')), 'a level-7 session cannot save', 'admin');
sign_ok(sign_call('request_save', (int)$other->key, array('request_id' => $rid, 'title' => 'Renamed by another admin', 'signers' => array($keep[0]), 'fields' => $gone['fields'])), 'a second admin can save the first admin\'s draft');

// =====================================================================
section('what stops a draft being sent');

$problems = function (int $request_id) use ($aid): string {
	$r = sign_call('request_send', $aid, array('request_id' => $request_id));
	return implode(' | ', (array)($r->data['problems'] ?? array('ERROR ' . $r->error)));
};
$bare = sign_draft($aid);
check(strpos($problems((int)$bare->key), 'at least one signer') !== false, 'a draft with no signer');
$l = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'ADA@example.test', 1), array('', 'not-an-email', 1), array('Dee', 'dee@example.test', 1, 'copy')));
$said = $problems((int)$l['request']->key);
check(strpos($said, 'listed twice') !== false, 'the same address twice, whatever its capitals', $said);
check(strpos($said, 'needs a valid email') !== false && strpos($said, 'needs a name') !== false, 'a person with no name or no real address', $said);
$l = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1)));
sign_ok(sign_call('request_save', $aid, array('request_id' => (int)$l['request']->key, 'signers' => $l['state']['signers'],
	'fields' => array_values(array_filter($l['state']['fields'], function ($one) { return $one['kind'] !== 'signature'; })))), 'fixture: the signature box removed');
check(strpos($problems((int)$l['request']->key), 'no signature box') !== false, 'a signer with no signature box');
$l = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1)));
DbConnector::get_instance()->get_db_link()->prepare('UPDATE snf_sign_fields SET snf_x = 600 WHERE snf_snr_sign_request_id = ?')->execute(array((int)$l['request']->key));
check(strpos($problems((int)$l['request']->key), 'not inside its page') !== false, 'a box that is not inside its page');
sign_refused(sign_call('request_send', $aid, array('request_id' => (int)$l['request']->key, 'confirm' => true)), 'and confirming does not send it', 'not inside its page');
check((new SignRequest((int)$l['request']->key, true))->status() === SignRequest::DRAFT && $caught() === array(), 'it stays a draft and no mail goes out');

$l = sign_laid_out($aid, array(array('王小明', 'wang@example.test', 1)));
$r = sign_ok(sign_call('request_send', $aid, array('request_id' => (int)$l['request']->key)), 'a name the PDF fonts cannot print is allowed');
check($r['problems'] === array() && count($r['notes']) === 1 && strpos($r['notes'][0], '王小明') !== false && $r['sent'] === false,
	'and the sender is told which characters will show as ?', json_encode($r));

$l = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 1)));
$real_text = (string)get_setting_raw('sign_disclosure');
harness_set_setting_mem('sign_disclosure', ' ');
$said = $problems((int)$l['request']->key);
harness_set_setting_mem('sign_disclosure', $real_text);
check(strpos($said, 'consent text is empty') !== false, 'an empty consent text: a signer must be shown what they agree to', $said);

// =====================================================================
section('sending');

$l = sign_laid_out($aid, array(array('Ada Lovelace', 'ada@example.test', 2), array('Bob', 'bob@example.test', 1), array('Bea', 'bea@example.test', 1), array('Carol', 'carol@example.test', 1, 'copy')),
	array('in_order' => true, 'message' => 'Please sign <b>soon</b>', 'expire_days' => 10));
$rid = (int)$l['request']->key;
$session = SessionControl::get_instance();
$sent = sign_ok(sign_call('request_send', $aid, array('request_id' => $rid, 'confirm' => true)), 'an admin sends it');
$request = new SignRequest($rid, true);
check($sent['sent'] === true && $request->status() === SignRequest::SENT && $sent['view_url'] === '/plugins/sign/admin/admin_sign_view?id=' . $rid, 'it is sent');
$source = new File((int)$request->get('snr_fil_file_id_source'), true);
check($request->get('snr_source_sha256') === hash('sha256', (string)$source->read_bytes()), 'the document\'s fingerprint is fixed');
check($request->get('snr_disclosure') === get_setting_raw('sign_disclosure') && (string)$request->get('snr_disclosure') !== '', 'the consent text is copied onto it');
check(in_array((string)$request->get('snr_timezone'), timezone_identifiers_list(), true), 'with the sender\'s zone', (string)$request->get('snr_timezone'));
$span = strtotime($request->get('snr_expires_time') . ' UTC') - strtotime($request->get('snr_sent_time') . ' UTC');
check($span === 10 * 86400, 'it expires the chosen number of days after it was sent', (string)$span);

$mail = $caught();
$to = array_column($mail, 'to');
sort($to);
check($to === array('bea@example.test', 'bob@example.test'), 'in order: only the first group is invited', json_encode($to));
$one = $mail[0];
check(strpos($one['subject'], 'sent you') !== false && strpos($one['subject'], (string)$request->get('snr_title')) !== false, 'the subject says who sent what', $one['subject']);
check(strpos($one['html'], 'Please sign &lt;b&gt;soon&lt;/b&gt;') !== false && strpos($one['html'], '<b>soon</b>') === false, 'the note is in the body, escaped');
check($one['reply_to'] === (string)$admin->get('usr_email'), 'replies go to the sender', json_encode($one['reply_to']));
$token = sign_token_in($one);
$link = SignLink::byToken($token);
check($token !== '' && $link !== null && sign_scalar('SELECT snl_token_sha256 FROM snl_sign_links WHERE snl_sign_link_id = ?', array((int)$link->key)) === hash('sha256', $token),
	'it carries a link whose token is stored only as its SHA-256');
check((int)sign_scalar('SELECT COUNT(*) FROM snl_sign_links WHERE snl_snr_sign_request_id = ?', array($rid)) === 2, 'one link per invited signer');
$statuses = array();
foreach (SignTurns::signers($rid, true) as $person) $statuses[(string)$person->get('sns_name')] = (string)$person->get('sns_status');
check($statuses === array('Bob' => 'invited', 'Bea' => 'invited', 'Carol' => 'waiting', 'Ada Lovelace' => 'waiting'), 'the first group is invited; the rest wait', json_encode($statuses));
$kinds = array();
foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $rid), array('sne_sign_event_id' => 'ASC')) as $event) $kinds[] = (string)$event->get('sne_kind');
check($kinds === array('created', 'sent', 'invited', 'invited') && SignLog::verify($request)['ok'], 'the log says so, and verifies', json_encode($kinds));
check(SignMail::senderName($request) === SignPeople::name($aid), 'the sender\'s name at send time is in the log');

sign_refused(sign_call('request_save', $aid, array('request_id' => $rid, 'title' => 'Changed')), 'a sent request cannot be edited', 'no longer be changed');
sign_refused(sign_call('request_send', $aid, array('request_id' => $rid, 'confirm' => true)), 'nor sent twice', 'already been sent');
$session->set_api_user($aid, null);
$refused = array();
foreach (array(SignTurns::signers($rid)[0], SignRequests::fields($rid)[0]) as $row) {
	try { $row->permanent_delete(); $refused[] = false; } catch (DisplayableUserException $e) { $refused[] = true; }
}
$session->clear_api_user();
check($refused === array(true, true), 'nor can a signer or a box be removed from it');

$l2 = sign_laid_out($aid, array(array('Ada', 'ada@example.test', 3), array('Bob', 'bob@example.test', 1)));
sign_ok(sign_call('request_send', (int)$other->key, array('request_id' => (int)$l2['request']->key, 'confirm' => true)), 'a second admin sends the first admin\'s draft, not in order');
$to = array_column($caught(), 'to');
sort($to);
check($to === array('ada@example.test', 'bob@example.test'), 'without "in order" everyone is invited at once', json_encode($to));
check((int)(new SignRequest((int)$l2['request']->key, true))->get('snr_usr_user_id') === (int)$other->key, 'and the request records who sent it');

// =====================================================================
section('copy as a new draft');

$copied = sign_ok(sign_call('request_copy', $aid, array('request_id' => $rid)), 'a sent request is copied');
$copy = new SignRequest((int)$copied['request_id'], true);
sign_register($copy);
$cstate = SignRequests::state($copy);
check($copy->status() === SignRequest::DRAFT && count($cstate['signers']) === 4 && count($cstate['fields']) === 6 && $cstate['in_order'] === true,
	'the copy is a draft with the same people, boxes and options', count($cstate['signers']) . ' ' . count($cstate['fields']));
check((int)$copy->get('snr_fil_file_id_source') !== (int)$request->get('snr_fil_file_id_source') && !$copy->get('snr_sent_time') && !$copy->get('snr_source_sha256'),
	'with a document of its own and nothing sent');
check(array_unique(array_column($cstate['signers'], 'status')) === array('waiting') && (int)sign_scalar('SELECT COUNT(*) FROM snl_sign_links WHERE snl_snr_sign_request_id = ?', array((int)$copy->key)) === 0,
	'nobody invited and no link');

harness_finish();
