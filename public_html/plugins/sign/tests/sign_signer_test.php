<?php
/** @joinery-test
 * name: sign_signer
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * A signer's side of Joinery Sign (SignSigning, the six signer actions).
 *
 * A signer has no account: the link's token is the only credential, and the
 * actions are callable by anyone on the internet. What is pinned here is what
 * such a caller must not be able to do: sign with a token that names nothing
 * or a link that was revoked, sign out of turn, skip the consent step, lean on
 * consent given through a different link, fill another signer's box, hand
 * over a picture or a character the finished PDF could not carry, sign twice,
 * sign after the request stopped, or fill the log.
 *
 * Needs the `qpdf` program (a request is made from a normalized PDF); skipped
 * where it is absent.
 *
 * Run: php tests/run.php test-db --filter=sign_signer
 *
 * @version 1.1 - the signer's page is pinned to credential_in_address
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

if (!sign_can_prepare()) {
	harness_skip('the signer\'s side', 'the qpdf program (or a launcher that can hand it a file) is not on this box');
	harness_finish();
	return;
}

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnSig' . $suffix, 8);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(2, 250);
$_SERVER['HTTP_USER_AGENT'] = 'SignerTest/1.0';
$count = function (int $request_id, string $kind): int { return SignLog::count($request_id, $kind); };

// A request with every kind of box: Ada first, then Bob.
$draft = sign_draft($aid, 'Signer test words');
$rid = (int)$draft->key;
$state = sign_ok(sign_call('request_save', $aid, array('request_id' => $rid, 'in_order' => true,
	'signers' => array(
		array('key' => 'a', 'role' => 'signer', 'name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'order' => 1),
		array('key' => 'b', 'role' => 'signer', 'name' => 'Bob', 'email' => 'bob@example.test', 'order' => 2),
	),
	'fields' => array(
		array('key' => 'as', 'signer' => 'a', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 500, 'w' => 150, 'h' => 50),
		array('key' => 'ai', 'signer' => 'a', 'kind' => 'initials', 'page' => 1, 'x' => 300, 'y' => 500, 'w' => 60, 'h' => 40),
		array('key' => 'ad', 'signer' => 'a', 'kind' => 'date', 'page' => 1, 'x' => 72, 'y' => 580, 'w' => 110, 'h' => 16),
		array('key' => 'aw', 'signer' => 'a', 'kind' => 'datetime', 'page' => 1, 'x' => 360, 'y' => 580, 'w' => 170, 'h' => 16),
		array('key' => 'an', 'signer' => 'a', 'kind' => 'name', 'page' => 1, 'x' => 200, 'y' => 580, 'w' => 150, 'h' => 16),
		array('key' => 'at', 'signer' => 'a', 'kind' => 'text', 'page' => 1, 'x' => 72, 'y' => 620, 'w' => 100, 'h' => 16, 'required' => true, 'label' => 'Title'),
		array('key' => 'ac', 'signer' => 'a', 'kind' => 'checkbox', 'page' => 1, 'x' => 72, 'y' => 650, 'w' => 14, 'h' => 14, 'required' => false),
		array('key' => 'bs', 'signer' => 'b', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 700, 'w' => 150, 'h' => 50),
		array('key' => 'bt', 'signer' => 'b', 'kind' => 'text', 'page' => 1, 'x' => 300, 'y' => 700, 'w' => 100, 'h' => 16, 'required' => false),
	))), 'fixture: a request with every kind of box');
$box = $state['field_keys'];
sign_ok(sign_call('request_send', $aid, array('request_id' => $rid, 'confirm' => true)), 'fixture: it is sent');
$mail = $caught();
$ada = sign_token_in($mail[0]);
check(count($mail) === 1 && $mail[0]['to'] === 'ada@example.test' && $ada !== '', 'fixture: Ada, who is first, has her link');
$ada_id = (int)$state['keys']['a'];
$bob_id = (int)$state['keys']['b'];
$good = array('values' => array($box['at'] => 'Director', $box['an'] => 'Ada Lovelace', $box['ac'] => '1', $box['aw'] => 'January 1, 2020 1:00 AM UTC'),
	'signature_png' => sign_png(600, 200), 'initials_png' => sign_png(300, 200), 'how' => 'drawn');

// =====================================================================
section('a link that opens nothing');

check(strpos(sign_step(str_repeat('0', 64)), 'not valid') !== false, 'a token that names nothing is not valid');
check(strpos(sign_step('short'), 'REFUSED') === 0 && strpos(sign_step(''), 'REFUSED') === 0, 'nor is one of the wrong shape, or none');
foreach (array('signer_open', 'signer_consent', 'signer_finish', 'signer_decline', 'signer_download') as $action) {
	sign_refused(sign_signer_call($action, str_repeat('1', 64), array('agree' => true)), $action . ' refuses it', 'not valid');
}
check($count($rid, 'link_opened') === 0, 'and nothing is logged on any request');

// =====================================================================
section('the cover, and consent');

check(sign_step($ada) === 'cover', 'a fresh link stands at the cover');
check($count($rid, 'link_opened') === 0 && !sign_scalar('SELECT sns_viewed_time FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($ada_id)),
	'reading where a link stands logs nothing and changes nothing: a mail scanner opening the link is not a person');
sign_refused(sign_signer_call('signer_finish', $ada, $good), 'signing straight from the cover is refused', 'Agree to sign');
sign_refused(sign_signer_call('signer_consent', $ada, array('agree' => true)), 'so is consent before the document is opened', 'Open the document first');

$r = sign_ok(sign_signer_call('signer_open', $ada), 'the cover\'s button');
check($r['state']['step'] === 'consent' && $r['state']['disclosure'] === get_setting_raw('sign_disclosure'), 'leads to the consent step, with the text as it stood at send');
check(!isset($r['state']['file_url']) && !isset($r['state']['fields']), 'nothing of the document is served before consent');
sign_signer_call('signer_open', $ada);
check($count($rid, 'link_opened') === 1, 'pressed twice, it is logged once');
check(sign_scalar('SELECT sns_status FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($ada_id)) === 'viewed', 'the signer is marked as having opened it');

sign_refused(sign_signer_call('signer_consent', $ada, array('agree' => false)), 'Continue without the tick is refused', 'Tick the box');
sign_refused(sign_signer_call('signer_finish', $ada, $good), 'and so is signing', 'Agree to sign');
$r = sign_ok(sign_signer_call('signer_consent', $ada, array('agree' => true)), 'with the tick');
check($r['state']['step'] === 'document', 'the document is served');
sign_signer_call('signer_consent', $ada, array('agree' => true));
$consent = sign_scalar("SELECT sne_detail FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = 'consented'", array($rid));
check($count($rid, 'consented') === 1 && strpos((string)$consent, hash('sha256', (string)get_setting_raw('sign_disclosure'))) !== false,
	'consent is logged once, with the fingerprint of the text agreed to', (string)$consent);

$doc = $r['state'];
check(count($doc['fields']) === 7 && $doc['others'] === array() && preg_match('~^/.+\?expires=\d+&sig=[0-9a-f]+$~', $doc['file_url']) === 1,
	'the document step carries her seven boxes, nobody else\'s, and a signed address for the pages', count($doc['fields']) . ' ' . $doc['file_url']);
$by_kind = array();
foreach ($doc['fields'] as $f) $by_kind[$f['kind']] = $f;
check($by_kind['date']['value'] === SignSigning::today(new SignRequest($rid, true)) && $by_kind['name']['value'] === 'Ada Lovelace',
	'a date box holds today in the sender\'s zone and a name box starts with her name', $by_kind['date']['value']);
check($by_kind['datetime']['value'] === '', 'a date and time box is empty: the time is set at Finish', $by_kind['datetime']['value']);
check($by_kind['text']['max'] === 20 && $by_kind['text']['label'] === 'Title', 'a text box says how many characters fit: floor(w / (0.5 x size))', (string)$by_kind['text']['max']);
check(strpos(json_encode($doc), 'png') === false || $doc['images'] === array(), 'no signature image is in it');

// =====================================================================
section('consent belongs to one link');

$second = SignLink::mint(new SignSigner($ada_id, true))['token'];
check(sign_step($second) === 'cover', 'her second link starts at the cover, though the first has consented');
sign_refused(sign_signer_call('signer_finish', $second, $good), 'and cannot sign on the first link\'s consent', 'Agree to sign');
sign_signer_call('signer_open', $second);
check(sign_step($second) === 'consent' && $count($rid, 'link_opened') === 2, 'it has its own cover and its own consent step');

// =====================================================================
section('out of turn');

$bob = SignLink::mint(new SignSigner($bob_id, true))['token'];
check(sign_step($bob) === 'waiting', 'a link for a signer whose turn has not come says so');
sign_signer_call('signer_open', $bob);
sign_refused(sign_signer_call('signer_consent', $bob, array('agree' => true)), 'he cannot consent', 'no longer be signed');
sign_refused(sign_signer_call('signer_finish', $bob, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'or sign', 'no longer be signed');
sign_refused(sign_signer_call('signer_decline', $bob, array('reason' => 'no')), 'or decline', 'no longer be declined');
check($count($rid, 'link_opened') === 2, 'and his pressing the cover logs nothing');

// =====================================================================
section('what a finish must carry');

$with = function (array $change) use ($good) { return array_replace($good, $change); };
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('values' => $good['values'] + array($box['bt'] => 'mine now')))), 'a value for another signer\'s box', 'not yours');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('values' => array($box['an'] => 'Ada')))), 'a required box left empty', 'required box');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('values' => array($box['at'] => str_repeat('x', 21), $box['an'] => 'Ada')))), 'text longer than its box holds', 'too long');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('values' => array($box['at'] => array('a', 'b'), $box['an'] => 'Ada')))), 'a value that is not text', 'not text');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => ''))), 'no signature', 'signature is missing');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('initials_png' => ''))), 'no initials where there is an initials box', 'initials is missing');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => base64_encode(str_repeat('A', 200))))), 'a file that is not a PNG', 'could not be read');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => sign_png(300, 200)))), 'a PNG that is not 600 x 200', 'could not be read');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('initials_png' => sign_png(600, 200)))), 'initials that are not 300 x 200', 'could not be read');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => 'not base64 !!'))), 'a picture that is not base64', 'too large');
$big = sign_png(600, 200, true);
check(strlen(base64_decode($big)) > Sign::MAX_IMAGE_BYTES, 'fixture: a 600 x 200 PNG over 100 KB', (string)strlen(base64_decode($big)));
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => $big))), 'a picture over 100 KB', 'too large');
// A true PNG header in front of bytes that are no picture: only the jail's parse can tell.
$fake = base64_encode(substr(base64_decode(sign_png(600, 200)), 0, 33) . str_repeat("\x00\x11\x22", 200));
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('signature_png' => $fake))), 'a picture the PDF writer cannot read is refused now, by the proof run', 'could not be read');
sign_refused(sign_signer_call('signer_finish', $ada, $with(array('values' => array($box['at'] => '王 Director', $box['an'] => 'Ada')))),
	'a character no font has is refused and named', '王');
check(sign_scalar('SELECT sns_status FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($ada_id)) === 'viewed' && $count($rid, 'signed') === 0,
	'after all of that she has not signed, and nothing was stored');

// =====================================================================
section('signing');

$r = sign_ok(sign_signer_call('signer_finish', $ada, $good), 'a good finish signs');
check($r['state']['step'] === 'signed' && $r['all_signed'] === false, 'she has signed; others are still due');
$row = new SignSigner($ada_id, true);
check($row->get('sns_status') === 'signed' && (bool)$row->get('sns_signed_time') && $row->get('sns_signature_how') === 'drawn', 'the signer is marked signed');
check($row->get('sns_signature_png') === $good['signature_png'] && $row->get('sns_initials_png') === $good['initials_png'], 'with the images');
check((bool)$row->get('sns_consent_time') && $row->get('sns_signed_ip') === $_SERVER['REMOTE_ADDR'] && $row->get('sns_signed_agent') === 'SignerTest/1.0',
	'the consent time of the link that signed, and where it came from');
$stored = array();
foreach (SignRequests::fields($rid) as $f) $stored[(int)$f->key] = (string)$f->get('snf_value');
check($stored[(int)$box['at']] === 'Director' && $stored[(int)$box['ac']] === '1' && $stored[(int)$box['ad']] === SignSigning::today(new SignRequest($rid, true)),
	'her values are stored, and the date is the server\'s, not the browser\'s', json_encode($stored));
$signed_at = (int)strtotime($row->get('sns_signed_time') . ' UTC');
$times = array_map(function (int $back) use ($rid, $signed_at): string { return SignSigning::dateAndTime(new SignRequest($rid, true), $signed_at - $back); }, range(0, 20));
check(in_array($stored[(int)$box['aw']], $times, true), 'so is the date and time: when she finished, whatever the browser sent', $stored[(int)$box['aw']]);
$zoned = new SignRequest($rid, true);
$said = array();
foreach (array('America/New_York', 'Asia/Kathmandu', '') as $zone) {
	$zoned->set('snr_timezone', $zone);
	$said[] = SignSigning::dateAndTime($zoned, gmmktime(17, 5, 0, 7, 4, 2026));
}
check($said === array('July 4, 2026 1:05 PM EDT', 'July 4, 2026 10:50 PM UTC+0545', 'July 4, 2026 5:05 PM UTC'), 'it names its zone, summer time included, by offset where the zone has no letters', json_encode($said));
check($stored[(int)$box['as']] === '' && $stored[(int)$box['bt']] === '', 'a signature box holds no text, and Bob\'s box is untouched');
$detail = json_decode((string)sign_scalar("SELECT sne_detail FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = 'signed'", array($rid)), true);
check($detail['signature_sha256'] === hash('sha256', base64_decode($good['signature_png'])) && $detail['initials_sha256'] === hash('sha256', base64_decode($good['initials_png']))
	&& strlen($detail['values_sha256']) === 64 && $detail['how'] === 'drawn', 'the log says what was signed: fingerprints of the images and of the values', json_encode($detail));

$mail = $caught();
check(count($mail) === 1 && $mail[0]['to'] === 'bob@example.test', 'the next signer is invited, after the commit', json_encode(array_column($mail, 'to')));
$bob_invited = sign_token_in($mail[0]);

sign_refused(sign_signer_call('signer_finish', $ada, $good), 'the same signer finishing again is refused', 'no longer be signed');
sign_refused(sign_signer_call('signer_finish', $second, $good), 'on her other link too', 'no longer be signed');
check($count($rid, 'signed') === 1 && sign_step($ada) === 'signed' && sign_step($second) === 'signed', 'she signed once, and both her links say so');
sign_refused(sign_signer_call('signer_decline', $ada, array('reason' => 'changed my mind')), 'and she cannot decline afterwards', 'no longer be declined');

// Bob, who is last.
check(sign_step($bob) === 'cover' && sign_step($bob_invited) === 'cover', 'now it is Bob\'s turn, on either of his links');
sign_signer_call('signer_open', $bob_invited);
$r = sign_ok(sign_signer_call('signer_consent', $bob_invited, array('agree' => true)), 'Bob consents');
check(count($r['state']['others']) === 7 && count($r['state']['images']) === 2, 'and sees what Ada filled, her signature and initials included',
	count($r['state']['others']) . ' ' . count($r['state']['images']));
$r = sign_ok(sign_signer_call('signer_finish', $bob_invited, array('values' => array(), 'signature_png' => sign_png(600, 200), 'how' => 'typed')), 'Bob signs, leaving his optional box empty');
$request = new SignRequest($rid, true);
check($r['all_signed'] === true && $r['state']['step'] === 'finishing' && $request->status() === SignRequest::FINISHING, 'nobody is left: the request moves on to be finished');
$all = sign_scalar("SELECT sne_hash FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = 'all_signed'", array($rid));
check($count($rid, 'all_signed') === 1 && $request->get('snr_all_signed_hash') === $all && SignLog::verify($request)['ok'],
	'with exactly one all-signed entry, whose hash is kept on the request');
check($caught() === array(), 'and no more invitations');
sign_refused(sign_signer_call('signer_finish', $bob, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'a finish after that is refused', 'no longer be signed');

// =====================================================================
section('declining');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1), array('Bob', 'bob@example.test', 1), array('Cy', 'cy@example.test', 1, 'copy')), array(), $caught);
$did = (int)$s['request']->key;
sign_ok(sign_through($s['tokens']['ada@example.test']), 'fixture: Ada signs');
$caught();
sign_refused(sign_signer_call('signer_decline', $s['tokens']['bob@example.test'], array('reason' => 'x')), 'declining from the cover is refused', 'Open the document first');
sign_signer_call('signer_open', $s['tokens']['bob@example.test']);
$r = sign_ok(sign_signer_call('signer_decline', $s['tokens']['bob@example.test'], array('reason' => "The price is wrong.\nSee clause 4.")), 'Bob declines, with a reason');
$request = new SignRequest($did, true);
check($r['state']['step'] === 'declined' && $request->status() === SignRequest::DECLINED, 'the request is declined');
check(sign_scalar('SELECT sns_decline_reason FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? AND sns_status = ?', array($did, 'declined')) === "The price is wrong.\nSee clause 4.",
	'with his reason kept');
$mail = $caught();
$to = array_column($mail, 'to');
sort($to);
check($to === array('ada@example.test', (string)$admin->get('usr_email')) || $to === array((string)$admin->get('usr_email'), 'ada@example.test'),
	'the sender and those who had signed are told; the copy recipient and the decliner are not', json_encode($to));
check(strpos($mail[0]['html'], 'The price is wrong.') !== false, 'with the reason');
check(sign_step($s['tokens']['ada@example.test']) === 'declined', 'everyone\'s link now says it was declined');
sign_refused(sign_signer_call('signer_finish', $s['tokens']['bob@example.test'], array('values' => array(), 'signature_png' => sign_png(600, 200))), 'and nobody can sign it', 'no longer be signed');

// =====================================================================
section('a request that stopped, and a link that was revoked');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$t = $s['tokens']['ada@example.test'];
sign_signer_call('signer_open', $t);
sign_signer_call('signer_consent', $t, array('agree' => true));
sign_ok(sign_call('request_void', $aid, array('request_id' => (int)$s['request']->key, 'reason' => 'Sent by mistake')), 'fixture: the sender cancels');
sign_refused(sign_signer_call('signer_finish', $t, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'a finish after a void is refused', 'no longer be signed');
check(sign_step($t) === 'voided', 'and the link says the request was cancelled');
$caught();

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$t = $s['tokens']['ada@example.test'];
$sid = (int)sign_scalar('SELECT sns_sign_signer_id FROM sns_sign_signers WHERE sns_snr_sign_request_id = ?', array((int)$s['request']->key));
sign_signer_call('signer_open', $t);
sign_signer_call('signer_consent', $t, array('agree' => true));
sign_ok(sign_call('request_email', $aid, array('request_id' => (int)$s['request']->key, 'signer' => $sid, 'email' => 'ada.new@example.test')), 'fixture: the sender corrects her email');
check(sign_step($t) === 'revoked', 'her old link no longer works, consent and all');
sign_refused(sign_signer_call('signer_finish', $t, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'and cannot sign', 'no longer be signed');
$mail = $caught();
$fresh = sign_token_in($mail[0] ?? array('html' => ''));
check(count($mail) === 1 && $mail[0]['to'] === 'ada.new@example.test' && sign_step($fresh) === 'cover', 'the new address has a link that starts at the cover');
check(!sign_scalar('SELECT sns_viewed_time FROM sns_sign_signers WHERE sns_sign_signer_id = ?', array($sid)), 'and "opened" is cleared');

// =====================================================================
section('past its last moment, before the task has run');

$s = sign_sent($aid, array(array('Ada', 'ada@example.test', 1)), array(), $caught);
$late = $s['tokens']['ada@example.test'];
sign_signer_call('signer_open', $late);
sign_signer_call('signer_consent', $late, array('agree' => true));
DbConnector::get_instance()->get_db_link()->prepare("UPDATE snr_sign_requests SET snr_expires_time = (now() AT TIME ZONE 'UTC') - interval '1 second' WHERE snr_sign_request_id = ?")->execute(array((int)$s['request']->key));
check(sign_step($late) === 'expired' && (new SignRequest((int)$s['request']->key, true))->status() === SignRequest::SENT, 'a link says expired the moment the time passes, though the task has not moved the request yet');
sign_refused(sign_signer_call('signer_finish', $late, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'and cannot sign', 'no longer be signed');
$caught();

// =====================================================================
section('a signer cannot wear the site out');

sign_signer_call('signer_open', $fresh);
sign_signer_call('signer_consent', $fresh, array('agree' => true));
for ($i = 0; $i < 15; $i++) {
	$last = sign_signer_call('signer_finish', $fresh, array('values' => array(), 'signature_png' => ''));
}
check($last->error !== null && stripos($last->error, 'missing') !== false, 'a finish refused before the proof run costs nothing and is not counted', (string)$last->error);
for ($i = 0; $i < SignSigning::FINISH_LIMIT; $i++) {
	$last = sign_signer_call('signer_finish', $fresh, array('values' => array(), 'signature_png' => $fake));
}
check($last->error !== null && stripos($last->error, 'could not be read') !== false, 'ten finishes that reach the proof run on one link are each answered for what they are', (string)$last->error);
sign_refused(sign_signer_call('signer_finish', $fresh, array('values' => array(), 'signature_png' => sign_png(600, 200))), 'the eleventh in an hour is refused, good or not', 'Too many tries');

$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(2, 250);
for ($i = 0; $i < SignSigning::UNKNOWN_TOKEN_LIMIT; $i++) sign_step(hash('sha256', 'guess' . $i . $suffix));
check(strpos(sign_step(hash('sha256', 'one more' . $suffix)), 'Too many links') !== false, 'the twenty-first token that names nothing from one network is refused for an hour');
check(sign_step($ada) === 'finishing', 'while a person on that network holding a real link is not locked out');

// =====================================================================
section('switched off, and the page\'s own declarations');

harness_set_setting_mem('sign_active', '0');
foreach (array('signer_state', 'signer_open', 'signer_consent', 'signer_finish', 'signer_decline', 'signer_download') as $action) {
	sign_refused(sign_signer_call($action, $ada, array('agree' => true)), $action . ' refuses with Joinery Sign switched off', 'turned off');
}
harness_set_setting_mem('sign_active', '1');
foreach (array('signer_state', 'signer_open', 'signer_consent', 'signer_finish', 'signer_decline', 'signer_download') as $action) {
	$meta = call_user_func($action . '_logic_descriptor');
	check(($meta['requires_session'] ?? true) === false && ($meta['requires_setting'] ?? '') === 'sign_active',
		$action . ' is sessionless and gated on sign_active at the API\'s own door');
}
$routes = array();
include(PathHelper::getIncludePath('plugins/sign/serve.php'));
$route = $routes['dynamic']['/sign/d'] ?? array();
check(($route['valid_page'] ?? true) === false && ($route['static_cache'] ?? true) === false && ($route['check_setting'] ?? '') === 'sign_active',
	'the signer\'s page records no page view (so no stored address ever holds a token), is never cached, and is gated on the same switch');
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
$view = (string)file_get_contents(PathHelper::getIncludePath('plugins/sign/views/d.php'));
check(strpos($view, "'credential_in_address' => true") !== false,
	'and it declares the token in its address: it tells nothing it loads where it came from (credential_in_address)');

// The page must not carry the site's analytics snippet: a script on it can read the token in the address.
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
harness_set_setting_mem('tracking_code', '<script src="/assets/js/SIGN-TEST-TRACKER.js"></script>');
$probe = new PublicPage();
ob_start();
$probe->public_header(array('is_valid_page' => false, 'title' => 'x', 'header_only' => true));
$with_code = (string)ob_get_clean();
ob_start();
$probe->public_header(array('title' => 'x', 'header_only' => true, 'credential_in_address' => true));
$without_code = (string)ob_get_clean();
check(strpos($with_code, 'SIGN-TEST-TRACKER') !== false, 'fixture: a page header carries the site\'s analytics snippet');
check(strpos($without_code, 'SIGN-TEST-TRACKER') === false,
	'the signer\'s page asks for it to be left out, and it is');

harness_finish();
