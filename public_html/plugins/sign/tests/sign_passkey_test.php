<?php
/** @joinery-test
 * name: sign_passkey
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 300
 */
/**
 * Signers who confirm with a passkey (SignPasskey, specs/sign_cryptographic_proof.md Part 4).
 *
 * A software authenticator (tests/lib/soft_authenticator.php) registers real
 * ES256 and RS256 passkeys through PasskeyService and signs as a browser
 * would. What is pinned: who is offered their passkey, and that nobody is
 * stopped for want of one; the statement the passkey signs, byte for byte; every way a confirmation is refused (none,
 * another account's passkey, no user verification, entries changed, a used
 * or stale nonce); a genuine one stored, logged, checked again by openssl
 * from the stored proof alone, and printed on the certificate; a changed
 * proof caught by Verify; an email correction re-binding the account; a
 * copy carrying none of it; a signer who leaves it out, and the log saying so.
 *
 * Needs the `qpdf` program and the sealing identity; skipped where absent.
 *
 * Run: php tests/run.php test-db --filter=sign_passkey
 *
 * @version 1.3 - a key that can only be touched is not offered
 * @version 1.2 - offered, never required
 * @version 1.1 - the only signer
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(__DIR__ . '/../../../tests/lib/soft_authenticator.php');

if (!sign_can_prepare() || PdfSeal::identity() === null) {
	harness_skip('passkey signers', 'this box cannot prepare or seal PDFs (qpdf, a launcher that can hand it a file, or the sealing identity is missing)');
	harness_finish();
	return;
}
if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('passkey signers', 'no session could be started on the CLI, and registering a passkey needs one');
	harness_finish();
	return;
}
harness_set_setting_mem('passkeys_enabled', '1');
$db = DbConnector::get_instance()->get_db_link();
harness_defer(function () use ($db) {
	$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
});

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnPk' . $suffix, 8);
$aid = (int)$admin->key;
$caught = sign_capture_mail();
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(2, 250);
$_SERVER['HTTP_USER_AGENT'] = 'SignPasskeyTest/1.0';

$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$rp_id = (string)parse_url($origin, PHP_URL_HOST);
$session = SessionControl::get_instance();

/** Register $k on $u through the real ceremony; $verified = false makes it a key that can only be touched. */
$register = function (User $u, SoftKey $k, bool $verified = true) use ($origin, $rp_id, $session) {
	if (session_id() === '') @session_start();
	$session->store_session_variables($u);
	$svc = new PasskeyService();
	$options = $svc->getRegistrationOptions($u);
	$response = json_decode(pkt_register_response($k, $options, $origin, $rp_id, $verified ? array() : array('flags' => FLAG_UP | FLAG_AT)), true);
	if (!$verified) $response = array('authenticatorAttachment' => 'cross-platform') + $response;
	list($passkey) = $svc->verifyRegistration(json_encode($response), 'sign test ' . $k->alg);
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	return $passkey;
};

$alice = make_user('SgnPkAlice' . $suffix);
$rita = make_user('SgnPkRita' . $suffix);
$nopk = make_user('SgnPkNone' . $suffix);
$touch = make_user('SgnPkTouch' . $suffix);
$alice_key = new SoftKey(-7);
$rita_key = new SoftKey(-257);
$register($alice, $alice_key);
$register($rita, $rita_key);
check($register($touch, new SoftKey(-7), false)->touch_only(), 'fixture: a key that can only be touched');
// Registering signs a person in; a signer has no session, and the finisher
// runs as the server. Signed out, keeping the browser session (a logout
// would end the CLI session, which this process cannot start again).
$_SESSION = array('loggedin' => false);
$email = function (User $u): string { return strtolower((string)$u->get('usr_email')); };

/** A draft with one signer, marked or not, with a signature box and a text box. */
$draft = function (string $name, string $mail, bool $passkey) use ($aid): array {
	$request = sign_draft($aid, 'Passkey test words');
	$state = sign_ok(sign_call('request_save', $aid, array('request_id' => (int)$request->key,
		'signers' => array(
			array('key' => 'a', 'role' => 'signer', 'name' => $name, 'email' => $mail, 'order' => 1, 'passkey' => $passkey ? 1 : 0),
			array('key' => 'c', 'role' => 'copy', 'name' => 'Carol Copy', 'email' => 'carol@example.test', 'order' => 1, 'passkey' => 1),
		),
		'fields' => array(
			array('key' => 'as', 'signer' => 'a', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 500, 'w' => 150, 'h' => 50),
			array('key' => 'at', 'signer' => 'a', 'kind' => 'text', 'page' => 1, 'x' => 72, 'y' => 620, 'w' => 100, 'h' => 16, 'required' => true),
			array('key' => 'ad', 'signer' => 'a', 'kind' => 'date', 'page' => 1, 'x' => 300, 'y' => 620, 'w' => 100, 'h' => 16),
			array('key' => 'aw', 'signer' => 'a', 'kind' => 'datetime', 'page' => 1, 'x' => 300, 'y' => 650, 'w' => 170, 'h' => 16),
		))), 'fixture: a draft for ' . $name);
	$request->load();
	return array('request' => $request, 'state' => $state);
};
/** Send it and read the signer's token from the invitation. */
$send = function (SignRequest $request) use ($aid, $caught): array {
	$caught();
	sign_ok(sign_call('request_send', $aid, array('request_id' => (int)$request->key, 'confirm' => true)), 'fixture: it is sent');
	$mail = $caught();
	$request->load();
	return $mail;
};
$assert = function (SoftKey $k, array $options, array $mut = array()) use ($origin, $rp_id): string {
	return pkt_assert_response($k, $options, $origin, $rp_id, null, $mut);
};
$signer_row = function (int $id): SignSigner { return new SignSigner($id, true); };

// =====================================================================
section('sending asks nothing about passkeys');

$d = $draft('Alice', $email($alice), true);
$marked = sign_scalar('SELECT COUNT(*) FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? AND sns_passkey_required', array((int)$d['request']->key));
check((int)$marked === 0, 'the sender cannot require one of anybody: the tick is an only signer\'s alone', (string)$marked);

/** Send a draft for one person, open the link and agree. */
$opened = function (string $name, string $mail) use ($draft, $send): array {
	$d = $draft($name, $mail, false);
	$sent = $send($d['request']);
	$token = sign_token_in($sent[0]);
	sign_signer_call('signer_open', $token);
	$r = sign_ok(sign_signer_call('signer_consent', $token, array('agree' => true)), 'fixture: ' . $name . ' is sent a document and opens it');
	return array('request' => $d['request'], 'signer' => (int)$d['state']['keys']['a'], 'token' => $token, 'state' => $r['state'], 'mail' => (string)$sent[0]['html'],
		'body' => array('values' => array($d['state']['field_keys']['at'] => 'Owner'), 'signature_png' => sign_png(600, 200), 'how' => 'drawn'));
};
/** The signed entry of a request's one signer. */
$signed_entry = function (int $id): array {
	$entry = array();
	foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $id, 'sne_kind' => 'signed')) as $event) $entry = $event->detail();
	return $entry;
};
foreach (array(array('Sam Stranger', 'sam' . strtolower($suffix) . '@example.test', 'no account'), array('Nora', $email($nopk), 'an account and no passkey'),
		array('Tia', $email($touch), 'only a key that can be touched')) as $who) {
	$o = $opened($who[0], $who[1]);
	check($o['state']['passkey'] === false && stripos($o['mail'], 'passkey') === false && (int)$signer_row($o['signer'])->get('sns_usr_user_id') === 0, 'a signer with ' . $who[2] . ' never hears of passkeys');
	sign_ok(sign_signer_call('signer_finish', $o['token'], $o['body']), 'and signs');
	check(!isset($signed_entry((int)$o['request']->key)['passkey']), 'the log has nothing to say of one');
}

$mail = $send($d['request']);
$request = $d['request'];
$rid = (int)$request->key;
$sid = (int)$d['state']['keys']['a'];
$box = $d['state']['field_keys'];
check((int)$signer_row($sid)->get('sns_usr_user_id') === (int)$alice->key, 'a signer who has a passkey here is bound at send to the account their email belongs to');
check((int)$signer_row((int)$d['state']['keys']['c'])->get('sns_usr_user_id') === 0, 'a copy recipient is bound to nothing');
$token = sign_token_in($mail[0]);
check($token !== '' && strpos((string)$mail[0]['html'], 'you can confirm with the passkey on your') !== false, 'the invitation says they can confirm with a passkey');

// =====================================================================
section('the statement and the options');

sign_signer_call('signer_open', $token);
$r = sign_ok(sign_signer_call('signer_consent', $token, array('agree' => true)), 'fixture: opened and agreed');
check($r['state']['step'] === 'document' && $r['state']['passkey'] === true, 'the document step offers this signer their passkey');
$body = array('values' => array($box['at'] => 'Director'), 'signature_png' => sign_png(600, 200), 'how' => 'typed');

sign_refused(sign_signer_call('signer_finish', $token, $body), 'Finish that neither answers nor skips is refused', 'Sign without my passkey');
check($signer_row($sid)->get('sns_status') !== SignSigner::SIGNED, 'and nothing is signed');

$r = sign_ok(sign_signer_call('signer_passkey_options', $token, $body), 'the options call');
$options = $r['passkey_options'];
$link = SignLink::byToken($token);
$nonce = (string)$link->get('snl_passkey_nonce');
check(preg_match('/^[0-9a-f]{64}$/', $nonce) === 1 && (bool)$link->get('snl_passkey_nonce_time'), 'keeps a fresh nonce on the link');
$ctx = SignSigning::resolve($token);
$asked = SignPasskey::askedAt($link);
$prepared = SignSigning::prepare($ctx, $body, $asked);
$statement = SignPasskey::statement($ctx['request'], $ctx['signer'], $prepared, $nonce);
$dated = function (int $at) use ($box, $request): string {
	return $box['ad'] . "\t" . SignSigning::today($request, $at) . "\n" . $box['aw'] . "\t" . SignSigning::dateAndTime($request, $at);
};
$expected = implode("\n", array(
	'Joinery Sign passkey statement 1',
	'site: ' . $rp_id,
	'request: ' . $rid,
	'title: ' . (string)$request->get('snr_title'),
	'signer: ' . $sid,
	'name: Alice',
	'email: ' . $email($alice),
	'account: ' . (int)$alice->key,
	'document_sha256: ' . (string)$request->get('snr_source_sha256'),
	'disclosure_sha256: ' . hash('sha256', (string)$request->get('snr_disclosure')),
	'values_sha256: ' . hash('sha256', $box['at'] . "\tDirector\n" . $dated($asked)),
	'signature_sha256: ' . hash('sha256', base64_decode($body['signature_png'])),
	'initials_sha256: -',
	'how: typed',
	'nonce: ' . $nonce,
));
check($statement === $expected, 'the statement is exactly the spec\'s fifteen lines', $statement);
check($options['challenge'] === pkt_b64u(hash('sha256', $statement, true)), 'and the challenge is its SHA-256');
check(($options['userVerification'] ?? '') === 'required' && count($options['allowCredentials'] ?? array()) === 1
	&& $options['allowCredentials'][0]['id'] === pkt_b64u($alice_key->id), 'user verification is required, and only her passkey is asked', json_encode($options));
check(strpos(json_encode($options), pkt_b64u($rita_key->id)) === false, 'no other account\'s passkey is named');

// =====================================================================
section('confirmations that are refused');

$refused = function (array $extra, string $label, string $needle) use ($token, $body, $sid, $signer_row) {
	sign_refused(sign_signer_call('signer_finish', $token, $extra + $body), $label, $needle);
	check($signer_row($sid)->get('sns_status') !== SignSigner::SIGNED, '... and nothing is signed');
};
$refused(array('passkey' => $assert($rita_key, $options)), 'another account\'s passkey', 'not on the account this document was sent to');
$refused(array('passkey' => $assert($alice_key, $options, array('flags' => FLAG_UP))), 'her passkey without user verification', 'Press Finish again');
$refused(array('passkey' => $assert($alice_key, array('challenge' => pkt_b64u(random_bytes(32))))), 'her passkey over another challenge', 'Press Finish again');
$refused(array('passkey' => $assert($alice_key, $options, array('client_extra' => array('origin' => 'https://elsewhere.example')))), 'from another origin', 'Press Finish again');
$refused(array('passkey' => '{"not":"an assertion"}'), 'something that is not an assertion', 'Press Finish again');
sign_refused(sign_signer_call('signer_finish', $token, array('passkey' => $assert($alice_key, $options), 'values' => array($box['at'] => 'Chairman')) + $body),
	'a genuine answer, with the entries changed after the options', 'Your entries changed');
$db->prepare('UPDATE snl_sign_links SET snl_passkey_nonce_time = ? WHERE snl_sign_link_id = ?')->execute(array(gmdate('Y-m-d H:i:s', time() - 400), (int)$link->key));
sign_refused(sign_signer_call('signer_finish', $token, array('passkey' => $assert($alice_key, $options)) + $body), 'a genuine answer after five minutes', 'took too long');
check($signer_row($sid)->get('sns_status') !== SignSigner::SIGNED, 'nothing was signed by any of them');

// =====================================================================
section('a genuine confirmation');

// Asked two minutes ago, so the minute has changed since: what signer_passkey_options does, then.
$asked = time() - 120;
$ctx = SignSigning::resolve($token);
$options = SystemBase::rule_checked_write(function () use ($ctx, $body, $asked) { return SignPasskey::options($ctx, SignSigning::prepare($ctx, $body, $asked)); });
$answer = $assert($alice_key, $options);
$r = sign_ok(sign_signer_call('signer_finish', $token, array('passkey' => $answer) + $body), 'Finish with her passkey\'s answer');
$signer = $signer_row($sid);
check($signer->get('sns_status') === SignSigner::SIGNED, 'she has signed');
check((string)(new SignField((int)$box['aw'], true))->get('snf_value') === SignSigning::dateAndTime($request, $asked), 'the date and time box says when her passkey was asked, which is what it signed',
	(string)(new SignField((int)$box['aw'], true))->get('snf_value'));
$proof = SignPasskey::decode($signer);
check(is_array($proof) && strpos((string)$proof['statement'], 'Joinery Sign passkey statement 1') === 0 && strpos((string)$proof['public_key_pem'], 'BEGIN PUBLIC KEY') !== false,
	'the proof is kept: the statement and the public key', json_encode($proof));
$link = SignLink::byToken($token);
check((string)$link->get('snl_passkey_nonce') === '', 'the nonce is used up');
$entry = null;
foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $rid, 'sne_kind' => 'signed')) as $event) $entry = $event->detail();
check(($entry['passkey_proof_sha256'] ?? '') === hash('sha256', (string)$signer->get('sns_passkey_proof'))
	&& ($entry['passkey_credential'] ?? '') === pkt_b64u($alice_key->id), 'the signed log entry carries the proof\'s fingerprint and the passkey\'s id');
check(SignPasskey::check($proof, (string)$request->get('snr_source_sha256')) === null, 'the stored proof checks');

// The same check with nothing but openssl and the stored JSON.
$client = pkt_b64u_dec($proof['client_data_json']);
$plain = openssl_verify(pkt_b64u_dec($proof['authenticator_data']) . hash('sha256', $client, true), pkt_b64u_dec($proof['signature']), $proof['public_key_pem'], OPENSSL_ALGO_SHA256);
$client_data = json_decode($client, true);
check($plain === 1 && $client_data['challenge'] === pkt_b64u(hash('sha256', $proof['statement'], true)) && $client_data['type'] === 'webauthn.get',
	'openssl alone verifies the signature, and the client data names the statement\'s hash');
$r = sign_ok(sign_call('request_verify', $aid, array('request_id' => $rid)), 'Verify');
check($r['ok'] === true, 'Verify says the log and the passkey proof hold', $r['message']);

sign_refused(sign_signer_call('signer_finish', $token, array('passkey' => $answer) + $body), 'the same answer a second time', 'can no longer be signed');

// =====================================================================
section('the certificate');

$request = new SignRequest($rid, true);
check($request->status() === SignRequest::FINISHING, 'fixture: everyone has signed');
check(SignFinisher::finish($request) === 'completed', 'the request finishes');
$request = new SignRequest($rid, true);
$pdf = (string)(new File((int)$request->get('snr_fil_file_id_final'), true))->read_bytes();
$words = (string)DocumentText::extractBytes($pdf, 'application/pdf', 400000)['text'];
$flat = preg_replace('/\s+/', '', $words);
check(strpos($words, 'Confirmed with a passkey') !== false && strpos($words, 'Passkey signatures') !== false, 'the certificate has the passkey row and section');
check(strpos($flat, SignPasskey::keyFingerprint($proof['public_key_pem'])) !== false, 'with the key\'s fingerprint');
check(strpos($flat, 'nonce:' . $nonce) === false && strpos($flat, preg_replace('/\s+/', '', 'values_sha256: ' . hash('sha256', $box['at'] . "\tDirector\n" . $dated($asked)))) !== false,
	'and the statement the passkey signed');
check(strpos($flat, substr($proof['signature'], 0, 40)) !== false, 'and the signature');
check(strpos($words, 'confirmed with their passkey') !== false, 'the log line for her signing says so');

// =====================================================================
section('Verify catches a changed proof');

$changed = $proof;
$changed['statement'] = str_replace('how: typed', 'how: drawn', $changed['statement']);
$db->prepare('UPDATE sns_sign_signers SET sns_passkey_proof = ? WHERE sns_sign_signer_id = ?')->execute(array(SignPasskey::encode($changed), $sid));
$r = sign_ok(sign_call('request_verify', $aid, array('request_id' => $rid)), 'Verify, after the proof is edited in the database');
check($r['ok'] === false && strpos($r['message'], 'Alice') !== false, 'says it does not hold, naming her', $r['message']);
check(SignPasskey::check($changed, (string)$request->get('snr_source_sha256')) === 'the passkey signed something other than this statement', 'the check says why');
$db->prepare('UPDATE sns_sign_signers SET sns_passkey_proof = NULL, sns_usr_user_id = NULL WHERE sns_sign_signer_id = ?')->execute(array($sid));
$r = sign_ok(sign_call('request_verify', $aid, array('request_id' => $rid)), 'Verify, after the proof is taken off the signer');
check($r['ok'] === false && strpos($r['message'], 'the proof is not on record') !== false, 'says the log speaks of a proof that is gone', $r['message']);
$db->prepare('UPDATE sns_sign_signers SET sns_passkey_proof = ?, sns_usr_user_id = ? WHERE sns_sign_signer_id = ?')->execute(array(SignPasskey::encode($proof), (int)$alice->key, $sid));

// =====================================================================
section('an RSA passkey, an email correction, and a copy');

$d2 = $draft('Wrong Address', $email($alice), false);
$send($d2['request']);
$sid2 = (int)$d2['state']['keys']['a'];
$id2 = (int)$d2['request']->key;
sign_ok(sign_call('request_email', $aid, array('request_id' => $id2, 'signer' => $sid2, 'email' => $email($nopk))), 'an email is corrected to one with no passkey');
check((int)$signer_row($sid2)->get('sns_usr_user_id') === 0, 'which is offered none: the earlier account is let go');
$caught();
sign_ok(sign_call('request_email', $aid, array('request_id' => $id2, 'signer' => $sid2, 'email' => $email($rita))), 'and then to one that has one');
check((int)$signer_row($sid2)->get('sns_usr_user_id') === (int)$rita->key, 'which binds the new account');
$token2 = '';
foreach ($caught() as $m) if ($m['to'] === $email($rita)) $token2 = sign_token_in($m);
sign_signer_call('signer_open', $token2);
sign_signer_call('signer_consent', $token2, array('agree' => true));
$body2 = array('values' => array($d2['state']['field_keys']['at'] => 'Owner'), 'signature_png' => sign_png(600, 200), 'how' => 'drawn');
$o2 = sign_ok(sign_signer_call('signer_passkey_options', $token2, $body2), 'Rita\'s options');
sign_refused(sign_signer_call('signer_finish', $token2, array('passkey' => $assert($alice_key, $o2['passkey_options'])) + $body2),
	'the passkey of the account the address used to name is refused', 'not on the account');
$o2 = sign_ok(sign_signer_call('signer_passkey_options', $token2, $body2), 'Rita\'s options again');
sign_ok(sign_signer_call('signer_finish', $token2, array('passkey' => $assert($rita_key, $o2['passkey_options'])) + $body2), 'Rita signs with her RSA passkey');
$proof2 = SignPasskey::decode($signer_row($sid2));
check(SignPasskey::check((array)$proof2, (string)(new SignRequest((int)$d2['request']->key, true))->get('snr_source_sha256')) === null
	&& openssl_pkey_get_details(openssl_pkey_get_public($proof2['public_key_pem']))['type'] === OPENSSL_KEYTYPE_RSA, 'and her proof holds, with an RSA key');

$copy = sign_ok(sign_call('request_copy', $aid, array('request_id' => $rid)), 'Copy as new draft');
$copy_id = (int)($copy['id'] ?? $copy['request_id'] ?? 0);
$clean = sign_scalar('SELECT COUNT(*) FROM sns_sign_signers WHERE sns_snr_sign_request_id = ? AND sns_usr_user_id IS NULL AND sns_passkey_proof IS NULL AND NOT sns_passkey_required', array($copy_id));
check((int)$clean === 2, 'carries neither the account nor the proof', json_encode($copy));

// =====================================================================
section('a passkey never stands in the way');

$o = $opened('Alice', $email($alice));
$oid = (int)$o['request']->key;
check(SignPasskey::standing(new SignRequest($oid, true), $signer_row($o['signer'])) === ', can confirm with a passkey', 'before she signs the status page says she can');
sign_ok(sign_signer_call('signer_passkey_options', $o['token'], $o['body']), 'she is asked for her passkey');
sign_ok(sign_signer_call('signer_finish', $o['token'], array('skip_passkey' => 1) + $o['body']), 'it is on another device, so she signs without it');
$row = $signer_row($o['signer']);
check($row->get('sns_status') === SignSigner::SIGNED && SignPasskey::decode($row) === null && ($signed_entry($oid)['passkey'] ?? '') === 'skipped', 'signed, with no proof, and the log says she left it out', json_encode($signed_entry($oid)));
check(SignPasskey::standing(new SignRequest($oid, true), $row) === ', without their passkey' && SignWords::event('signed', $signed_entry($oid), 'Alice') === 'Alice signed (signature drawn), without their passkey', 'and so do the status page and the certificate', SignWords::event('signed', $signed_entry($oid), 'Alice'));
check(sign_ok(sign_call('request_verify', $aid, array('request_id' => $oid)), 'Verify')['ok'] === true, 'the log is intact');

$o = $opened('Alice', $email($alice));
$options = sign_ok(sign_signer_call('signer_passkey_options', $o['token'], $o['body']), 'she is asked again, on another document')['passkey_options'];
harness_set_setting_mem('passkeys_enabled', '0');
sign_refused(sign_signer_call('signer_finish', $o['token'], array('passkey' => $assert($alice_key, $options)) + $o['body']), 'passkeys go off before she answers: her answer is not quietly dropped', 'Press "Sign without my passkey"');
sign_refused(sign_signer_call('signer_passkey_options', $o['token'], $o['body']), 'nor is she asked again', 'Press "Sign without my passkey"');
check(sign_signer_call('signer_state', $o['token'])->data['state']['passkey'] === false, 'a page opened now does not offer it');
sign_ok(sign_signer_call('signer_finish', $o['token'], $o['body']), 'and she signs from it');
harness_set_setting_mem('passkeys_enabled', '1');
check(($signed_entry((int)$o['request']->key)['passkey'] ?? '') === 'unavailable', 'the log says it was no longer to be had', json_encode($signed_entry((int)$o['request']->key)));

// =====================================================================
section('an admin who is the only signer confirms with their own passkey');

/** A draft for an only signer, saved by $user with the passkey tick as given. */
$alone = function (int $user, bool $tick) use ($aid): array {
	$request = sign_draft($aid, 'Only signer passkey words');
	$state = sign_ok(sign_call('request_save', $user, array('request_id' => (int)$request->key, 'only_signer' => true,
		'signers' => array(array('key' => 'me', 'role' => 'signer', 'name' => 'x', 'email' => 'x@example.test', 'order' => 1, 'passkey' => $tick ? 1 : 0)),
		'fields' => array(
			array('key' => 's', 'signer' => 'me', 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 500, 'w' => 150, 'h' => 50),
			array('key' => 't', 'signer' => 'me', 'kind' => 'text', 'page' => 1, 'x' => 72, 'y' => 620, 'w' => 100, 'h' => 16, 'required' => true),
			array('key' => 'w', 'signer' => 'me', 'kind' => 'datetime', 'page' => 1, 'x' => 300, 'y' => 620, 'w' => 170, 'h' => 16)))), 'fixture: a draft for an only signer');
	return array('id' => (int)$request->key, 'state' => $state, 'box' => (int)$state['field_keys']['t'], 'when' => (int)$state['field_keys']['w']);
};
$page = function (int $user, int $id): array {
	$session = SessionControl::get_instance();
	$session->set_api_user($user, null);
	try { return SignAlone::page(new SignRequest($id, true), $user); } finally { $session->clear_api_user(); }
};
$fill = function (array $d, string $layout, string $text = 'Director'): array {
	return array('request_id' => $d['id'], 'layout' => $layout, 'values' => array($d['box'] => $text), 'signature_png' => sign_png(600, 200), 'how' => 'drawn');
};
$drafted = function (int $id): bool { return (new SignRequest($id, true))->status() === SignRequest::DRAFT && SignLog::count($id, 'signed') === 0; };

$none = $alone($aid, true);
check($none['state']['signers'][0]['passkey'] === false && $page($aid, $none['id'])['state']['passkey'] === false, 'the tick does not hold for an admin with no passkey');
sign_refused(sign_call('request_passkey_options', $aid, $fill($none, $page($aid, $none['id'])['layout'])), 'and there are no options to ask for', 'not set to be confirmed');

$admin_key = new SoftKey(-7);
$register($admin, $admin_key);
$_SESSION = array('loggedin' => false);
$other = make_user('SgnPkOther' . $suffix, 8);

$off = $alone($aid, false);
check($off['state']['signers'][0]['passkey'] === false, 'an admin with one can leave it unticked');
$done = sign_ok(sign_call('request_sign_alone', $aid, $fill($off, $page($aid, $off['id'])['layout'])), 'and signs with no passkey, as before');

$d = $alone($aid, true);
$shown = $page($aid, $d['id']);
check($d['state']['signers'][0]['passkey'] === true && $shown['state']['passkey'] === true, 'ticked, it is saved and the signing page asks for the passkey');
$body = $fill($d, $shown['layout']);
sign_refused(sign_call('request_sign_alone', $aid, $body), 'signing with no passkey answer is refused', 'needs your passkey');
sign_refused(sign_call('request_passkey_options', $aid, array('layout' => str_repeat('0', 64)) + $body), 'the options call checks the layout as signing does', 'was changed after you opened it');
sign_refused(sign_call('request_passkey_options', $aid, array('values' => array()) + $body), 'and the entries', 'is empty');

$r = sign_ok(sign_call('request_passkey_options', $aid, $body), 'the options call');
$options = $r['passkey_options'];
$row = $signer_row((int)$d['state']['signers'][0]['key']);
$nonce = (string)$row->get('sns_passkey_nonce');
check(preg_match('/^[0-9a-f]{64}$/', $nonce) === 1 && (int)$row->get('sns_usr_user_id') === 0 && $drafted($d['id']), 'keeps a nonce on the signer, and the draft is still a draft');
check(count($options['allowCredentials']) === 1 && $options['allowCredentials'][0]['id'] === pkt_b64u($admin_key->id) && ($options['userVerification'] ?? '') === 'required',
	'only the admin\'s own passkey is asked, with their fingerprint, face or PIN');

sign_refused(sign_call('request_sign_alone', $aid, array('passkey' => $assert($alice_key, $options)) + $body), 'another account\'s passkey is refused', 'not on your account');
sign_refused(sign_call('request_sign_alone', $aid, array('passkey' => $assert($admin_key, $options, array('flags' => FLAG_UP))) + $body), 'their passkey without the person verified', 'Press Finish again');
sign_refused(sign_call('request_sign_alone', $aid, array('passkey' => $assert($admin_key, $options)) + $fill($d, $shown['layout'], 'Chairman')), 'entries changed after the passkey', 'Your entries changed');
check($drafted($d['id']), 'after each refusal it is an unsigned draft');
$db->prepare('UPDATE sns_sign_signers SET sns_passkey_nonce_time = ? WHERE sns_sign_signer_id = ?')->execute(array(gmdate('Y-m-d H:i:s', time() - 400), (int)$row->key));
sign_refused(sign_call('request_sign_alone', $aid, array('passkey' => $assert($admin_key, $options)) + $body), 'an answer after five minutes', 'took too long');

// Asked two minutes ago, as above: what request_passkey_options does, then.
$asked = time() - 120;
$session = SessionControl::get_instance();
$session->set_api_user($aid, null);
$options = SystemBase::rule_checked_write(function () use ($d, $body, $aid, $asked) {
	$request = new SignRequest($d['id'], true);
	$ready = (new ReflectionMethod('SignAlone', 'ready'))->invoke(null, $request, $body, $aid, false);
	return SignPasskey::options(array('request' => $request, 'signer' => $ready['signer']), SignSigning::entries($request, $ready['signer'], $body, $asked));
});
$session->clear_api_user();
$answer = $assert($admin_key, $options);
$done = sign_ok(sign_call('request_sign_alone', $aid, array('passkey' => $answer) + $body), 'their passkey confirms, and it is signed');
$request = new SignRequest($d['id'], true);
$row = $signer_row((int)$d['state']['signers'][0]['key']);
$proof = SignPasskey::decode($row);
check($request->status() === SignRequest::COMPLETED && !empty($done['download']['url']), 'the finished PDF is ready in the same call');
check(is_array($proof) && SignPasskey::check($proof, (string)$request->get('snr_source_sha256')) === null, 'the proof is kept and holds');
check((string)(new SignField($d['when'], true))->get('snf_value') === SignSigning::dateAndTime($request, $asked), 'the date and time box says when their passkey was asked', (string)(new SignField($d['when'], true))->get('snf_value'));
check(strpos($proof['statement'], "\naccount: " . $aid . "\n") !== false && strpos($proof['statement'], "\nrequest: " . $d['id'] . "\n") !== false
	&& strpos($proof['statement'], "\ndisclosure_sha256: " . hash('sha256', SignAlone::AGREEMENT) . "\n") !== false, 'the statement names the account, the request and what they agreed to', $proof['statement']);
check((string)$row->get('sns_passkey_nonce') === '' && !$row->get('sns_passkey_nonce_time'), 'the nonce is used up');
$r = sign_ok(sign_call('request_verify', $aid, array('request_id' => $d['id'])), 'Verify');
check($r['ok'] === true, 'says the log and the proof hold', $r['message']);
$words = (string)DocumentText::extractBytes((string)(new File((int)$request->get('snr_fil_file_id_final'), true))->read_bytes(), 'application/pdf', 400000)['text'];
check(strpos($words, 'Passkey signatures') !== false && strpos(preg_replace('/\s+/', '', $words), substr($proof['signature'], 0, 40)) !== false, 'and the certificate prints it');
sign_refused(sign_call('request_sign_alone', $aid, array('passkey' => $answer) + $body), 'the same answer a second time', 'already been signed');

$d = $alone($aid, true);
$shown = $page((int)$other->key, $d['id']);
check($shown['state']['passkey'] === false, 'an admin with no passkey, at a draft another admin ticked, is not asked for one');
sign_refused(sign_call('request_sign_alone', (int)$other->key, $fill($d, $page($aid, $d['id'])['layout'])), 'a page that said a passkey would sign is not signed without one', 'was changed after you opened it');
sign_ok(sign_call('request_sign_alone', (int)$other->key, $fill($d, $shown['layout'])), 'they sign it as themselves');
$row = $signer_row((int)$d['state']['signers'][0]['key']);
check(!$row->needsPasskey() && SignPasskey::decode($row) === null && (int)$row->get('sns_usr_user_id') === (int)$other->key, 'and the record claims no passkey');

harness_finish();
