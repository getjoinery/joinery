<?php
/** @joinery-test
 * name: passkey_ceremony
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * Signed passkey ceremonies end to end through PasskeyService, with a software
 * authenticator written here: it makes ES256 and RSA keys, builds `none`
 * attestation objects in CBOR and signs assertions exactly as a browser and an
 * authenticator would. This is WP1 of specs/passkey_library_removal.md, and it
 * stands on its own: before it, nothing in the suite signed a ceremony.
 *
 * What is pinned:
 *  - registration, sign-in, step-up and PRF derivation succeed for a genuine
 *    response, for ES256 and RS256, and for a stored record with the optional
 *    members absent (the shape of older rows);
 *  - the refusal list: everything in it is refused today and must stay refused
 *    whatever library (or none) does the checking;
 *  - who may answer: the four checks in our own code that stand in for an
 *    allow list;
 *  - an account that may not sign in: the reason, and no session; and which of
 *    those reasons also stop a passkey's password reset;
 *  - the option JSON each get*Options() method sends, against golden fixtures
 *    in tests/account_security/fixtures/passkey_options/ (rewrite them with
 *    PASSKEY_WRITE_FIXTURES=1 only for a deliberate change);
 *  - the stated exceptions: the cases in the spec's 'What changes result'
 *    table, each recorded with TODAY's result. When the new code decides
 *    (the spec's WP4), each flips, and its expected value here flips with it.
 *
 * Run: php tests/run.php db --filter=passkey_ceremony
 *
 * @version 1.3 - an account that may not sign in is refused at the website's passkey sign-in, in the password form's words
 * @version 1.2
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
// PasskeyService declares classes against WebAuthn library interfaces at file
// level, so the composer autoloader must be in place before the include.
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(PathHelper::getIncludePath('logic/password_reset_2fa_passkey_verify_logic.php'));

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('passkey ceremony suite', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');

$db = DbConnector::get_instance()->get_db_link();
$session_ids = array();
harness_defer(function () use (&$session_ids, $db) {
	$session_ids[] = session_id();
	foreach (array_unique($session_ids) as $sid) {
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array($sid));
	}
});

require_once(__DIR__ . '/../lib/soft_authenticator.php');

// ── fixtures: users, service, ceremony runners ───────────────────────────────

$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$rp_id = (string)parse_url($origin, PHP_URL_HOST);
$session = SessionControl::get_instance();

$owner = make_user('PkCerOwner');
$other = make_user('PkCerOther');

$sign_in_as = function (User $u) use ($session, &$session_ids) {
	// A check that signs out ends the PHP session; every ceremony needs one.
	if (session_id() === '') @session_start();
	$session_ids[] = session_id();
	$session->store_session_variables($u);
	$session_ids[] = session_id();
};

/** Does $fn throw? Returns the message, or null when it returned. */
function pkt_throws(callable $fn): ?string {
	try {
		$fn();
		return null;
	} catch (\Throwable $e) {
		return get_class($e) . ': ' . $e->getMessage();
	}
}

/** Register $k for the signed-in $u; returns the saved Passkey (or throws). */
$register = function (User $u, SoftKey $k, array $mut = array()) use ($origin, $rp_id, $sign_in_as) {
	$sign_in_as($u);
	$svc = new PasskeyService();
	$options = $svc->getRegistrationOptions($u);
	list($passkey) = $svc->verifyRegistration(pkt_register_response($k, $options, $origin, $rp_id, $mut), 'test ' . $k->alg);
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	return $passkey;
};

/** The registration options for $u, and the response built for them, for a check that wants both. */
$register_response = function (User $u, SoftKey $k, array $mut = array()) use ($origin, $rp_id, $sign_in_as) {
	$sign_in_as($u);
	$svc = new PasskeyService();
	$options = $svc->getRegistrationOptions($u);
	return array($svc, pkt_register_response($k, $options, $origin, $rp_id, $mut));
};

$handle_of = function (User $u) { return pkt_b64u((string)$u->key); };

$sign_in = function (SoftKey $k, User $u, array $mut = array()) use ($origin, $rp_id, $handle_of) {
	$svc = new PasskeyService();
	$options = $svc->getAuthenticationOptions();
	return $svc->verifyAuthentication(pkt_assert_response($k, $options, $origin, $rp_id, $handle_of($u), $mut));
};

$step_up = function (SoftKey $k, User $as, User $handle_user, array $mut = array()) use ($origin, $rp_id, $handle_of) {
	$svc = new PasskeyService();
	$options = $svc->getStepUpOptions($as);
	return $svc->verifyStepUp(pkt_assert_response($k, $options, $origin, $rp_id, $handle_of($handle_user), $mut), $as);
};

$derive = function (SoftKey $k, User $for, User $handle_user, array $mut = array()) use ($origin, $rp_id, $handle_of) {
	$svc = new PasskeyService();
	$options = $svc->getDerivationOptions($for, 'vault-kek');
	$mut += array('prf' => random_bytes(32));
	return $svc->verifyDerivation(pkt_assert_response($k, $options, $origin, $rp_id, $handle_of($handle_user), $mut), 'vault-kek');
};

// ─────────────────────────────────────────────────────────────────────────────
section('Genuine ceremonies succeed');

$es = new SoftKey(-7);
$es_pk = null;
$err = pkt_throws(function () use (&$es_pk, $register, $owner, $es) { $es_pk = $register($owner, $es); });
check($err === null && $es_pk && $es_pk->key, 'an ES256 passkey registers', (string)$err);

$src = $es_pk ? json_decode((string)$es_pk->get('pkc_source_json'), true) : array();
check(($src['credentialPublicKey'] ?? '') !== '' && ($src['userHandle'] ?? '') === $handle_of($owner) && ($src['attestationType'] ?? '') === 'none'
	&& ($src['trustPath'] ?? null) === array() && ($src['publicKeyCredentialId'] ?? '') === pkt_b64u($es->id),
	'its stored record has the shape the spec names', json_encode(array_keys($src)));
check(strpos((string)($src['publicKeyCredentialId'] ?? ''), '=') === false && strpos((string)($src['credentialPublicKey'] ?? ''), '=') === false,
	'and its binary members are base64url without padding');

$err = pkt_throws(function () use ($sign_in, $es, $owner) {
	$u = $sign_in($es, $owner);
	if ((int)$u->key !== (int)$owner->key) throw new Exception('signed in as user ' . $u->key);
});
check($err === null, 'it signs in as its owner', (string)$err);

$err = pkt_throws(function () use ($step_up, $es, $owner, $es_pk) {
	if ($step_up($es, $owner, $owner) !== $es_pk->get('pkc_credential_id')) throw new Exception('wrong credential id returned');
});
check($err === null, 'it steps up, and step-up names the credential that answered', (string)$err);

$prf = random_bytes(32);
$err = pkt_throws(function () use ($derive, $es, $owner, $prf) {
	list($u, $pk, $out) = $derive($es, $owner, $owner, array('prf' => $prf));
	if ((int)$u->key !== (int)$owner->key || $out !== $prf) throw new Exception('wrong user or PRF output');
});
check($err === null, 'it derives a PRF secret, returned unchanged', (string)$err);

$rsa = new SoftKey(-257, 2048);
$rsa_pk = null;
$err = pkt_throws(function () use (&$rsa_pk, $register, $owner, $rsa) { $rsa_pk = $register($owner, $rsa); });
check($err === null, 'an RS256 (2048-bit) passkey registers', (string)$err);
$err = pkt_throws(function () use ($sign_in, $rsa, $owner) { $sign_in($rsa, $owner); });
check($err === null, 'and signs in', (string)$err);

// An older row: backupEligible, backupStatus, uvInitialized and otherUI absent.
$old = new SoftKey(-7);
$old_pk = $register($owner, $old);
$old_src = json_decode((string)$old_pk->get('pkc_source_json'), true);
foreach (array('backupEligible', 'backupStatus', 'uvInitialized', 'otherUI') as $member) {
	unset($old_src[$member]);
}
$old_pk->set('pkc_source_json', json_encode($old_src));
$old_pk->save();
$err = pkt_throws(function () use ($sign_in, $old, $owner) { $sign_in($old, $owner); });
check($err === null, 'a stored record without the optional members still signs in', (string)$err);

$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('counter' => 0)); });
check($err === null, 'a sign-count that goes backwards is logged, not refused');

$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('flags' => FLAG_UP)); });
check(strpos((string)$err, 'did not check that it is you') !== false, 'sign-in without user verification is refused for an account with a password', (string)$err);
check((new PasskeyService())->getAuthenticationOptions()['userVerification'] === 'required', 'and that browser is asked again with verification required');
$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner); });
check($err === null, 'which signs it in', (string)$err);
DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'must_verify'")
	->execute(array(session_id()));

$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('user_handle' => '')); });
check($err === null, 'an empty user handle is skipped, not refused', (string)$err);
$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('user_handle' => false)); });
check($err === null, 'and so is an absent one', (string)$err);
$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('user_handle' => null)); });
check($err === null, 'and a null one', (string)$err);

// ─────────────────────────────────────────────────────────────────────────────
section('Refused today, and must stay refused');

/*
 * Each refusal must be refused for the reason its label names, not merely
 * refused: a typo in a closure, or an unrelated library error, would otherwise
 * pass. These are the reasons today's library (and our own code) gives. If the
 * spec's WP2-WP5 ever resume, these fragments become a class-of-reason tag
 * carried by the new code's single exception type.
 * PASSKEY_PRINT_REASONS=1 prints the reason behind every refusal.
 */
$reasons = array(
	'id and rawId that differ' => 'Invalid ID',
	'type other than public-key' => 'Shall be "public-key"',
	'a missing signature' => 'Unable to create the response object',
	'a missing authenticatorData' => 'Missing authenticatorData',
	'a signature that is not a string' => '"signature". Shall be a string',
	'a real signature sent in standard base64 (+ and /)' => 'Shall be base64url encoded',
	'client data type webauthn.create on sign-in' => 'is not "webauthn.get"',
	'the wrong challenge' => 'Invalid challenge',
	'an empty challenge' => '"challenge". Shall not be empty',
	'another origin' => 'Invalid origin',
	'an http origin for an https site' => 'Invalid origin',
	'crossOrigin that is not a boolean' => '$crossOrigin of type bool',
	'topOrigin present' => 'cross-origin response was received',
	'a replayed response' => 'has expired or is invalid',
	'a challenge from another ceremony (a step-up challenge used to sign in)' => 'has expired or is invalid',
	'the wrong RP ID hash' => 'rpId hash mismatch',
	'user presence missing' => 'User was not present',
	'user verification missing on step-up' => 'User authentication required',
	'user verification missing on derivation' => 'User authentication required',
	'BS set without BE at sign-in' => 'backup is not eligible',
	'BE changed from the stored value at sign-in' => 'backup eligibility flag does not match',
	'authData shorter than 37 bytes' => 'Out of range',
	'leftover bytes after authData' => 'Presence of extra bytes',
	'ED set with no extension map' => 'Out of range',
	'a bad signature' => 'Invalid signature',
	'a signature by another key' => 'Invalid signature',
	'a non-empty user handle that is not the owner' => 'Invalid user handle',
	'an unknown credential' => 'not recognized',
	'registration with fmt packed' => 'format "packed" is not supported',
	'registration with fmt none and a non-empty attStmt' => 'Invalid attestation object',
	'registration without the AT flag (and no attested data)' => 'Not attested credential data',
	'registration without user presence' => 'User was not present',
	'registration with BS set without BE' => 'backup is not eligible',
	'registration with client data type webauthn.get' => 'is not "webauthn.create"',
	'registration with the wrong challenge' => 'Invalid challenge',
	'registration from another origin' => 'Invalid origin',
	'registration of a credential already registered' => 'may already be registered',
	'registration of an algorithm not offered (EdDSA)' => 'Invalid algorithm',
	'registration while signed out' => 'must be signed in',
	'a truncated attestation object' => 'Out of range',
	'a declared length longer than the input' => 'Out of range',
	'a duplicate key (two authData)' => 'is defined more than once',
	'a truncated COSE key inside authData' => 'Out of range',
	'authData that is not a byte string' => 'Out of range',
	'an attestation object that is not CBOR at all' => 'Out of range',
	'step-up answered by another user\'s passkey' => 'does not belong to your account',
	'derivation answered by another user\'s passkey' => 'has expired or is invalid',
	'a soft-deleted passkey' => 'not recognized',
	'an RSA key with exponent 1 never signs in' => 'Invalid signature',
);
$refused = function (string $label, callable $fn) use ($reasons) {
	$err = pkt_throws($fn);
	if (getenv('PASSKEY_PRINT_REASONS') === '1') { echo "REASON\t" . $label . "\t" . $err . "\n"; }
	$want = $reasons[$label] ?? null;
	check($want !== null && $err !== null && strpos($err, $want) !== false,
		$label . ' (refused: ' . ($want ?? 'NO EXPECTED REASON LISTED') . ')', $err === null ? 'accepted' : $err);
};

// The response envelope.
$refused('id and rawId that differ', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('id' => pkt_b64u(random_bytes(16)))); });
$refused('type other than public-key', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('type' => 'password')); });
$refused('a missing signature', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('drop' => array('signature'))); });
$refused('a missing authenticatorData', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('drop' => array('authenticatorData'))); });
$refused('a signature that is not a string', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('signature_field' => 12345)); });
$refused('a real signature sent in standard base64 (+ and /)', function () use ($sign_in, $es, $owner) {
	$sign_in($es, $owner, array('signature_std' => true));
});

// Client data.
$refused('client data type webauthn.create on sign-in', function () use ($sign_in, $es, $owner) {
	$sign_in($es, $owner, array('client_extra' => array('type' => 'webauthn.create')));
});
$refused('the wrong challenge', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('challenge' => pkt_b64u(random_bytes(32))))); });
$refused('an empty challenge', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('challenge' => ''))); });
$refused('another origin', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('origin' => 'https://evil.example'))); });
$refused('an http origin for an https site', function () use ($sign_in, $es, $owner, $origin) {
	$sign_in($es, $owner, array('client_extra' => array('origin' => preg_replace('#^https:#', 'http:', $origin))));
});
$refused('crossOrigin that is not a boolean', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('crossOrigin' => 'no'))); });
$refused('topOrigin present', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('topOrigin' => 'https://evil.example', 'crossOrigin' => true))); });
$replay_svc = new PasskeyService();
$replay_options = $replay_svc->getAuthenticationOptions();
$replay = pkt_assert_response($es, $replay_options, $origin, $rp_id, $handle_of($owner));
$err = pkt_throws(function () use ($replay_svc, $replay) { $replay_svc->verifyAuthentication($replay); });
check($err === null, 'a response is accepted the first time', (string)$err);
$refused('a replayed response', function () use ($replay_svc, $replay) { $replay_svc->verifyAuthentication($replay); });
$refused('a challenge from another ceremony (a step-up challenge used to sign in)', function () use ($es, $owner, $origin, $rp_id, $handle_of) {
	$svc = new PasskeyService();
	$options = $svc->getStepUpOptions($owner);
	$svc->verifyAuthentication(pkt_assert_response($es, $options, $origin, $rp_id, $handle_of($owner)));
});

// authData.
$refused('the wrong RP ID hash', function () use ($es, $owner, $origin, $handle_of) {
	$svc = new PasskeyService();
	$options = $svc->getAuthenticationOptions();
	$svc->verifyAuthentication(pkt_assert_response($es, $options, $origin, 'evil.example', $handle_of($owner)));
});
$refused('user presence missing', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('flags' => FLAG_UV)); });
$refused('user verification missing on step-up', function () use ($step_up, $es, $owner) { $step_up($es, $owner, $owner, array('flags' => FLAG_UP)); });
$refused('user verification missing on derivation', function () use ($derive, $es, $owner) { $derive($es, $owner, $owner, array('flags' => FLAG_UP)); });
$refused('BS set without BE at sign-in', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('flags' => FLAG_UP | FLAG_UV | FLAG_BS)); });
$refused('BE changed from the stored value at sign-in', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('flags' => FLAG_UP | FLAG_UV | FLAG_BE)); });
$refused('authData shorter than 37 bytes', function () use ($sign_in, $es, $owner, $rp_id) { $sign_in($es, $owner, array('auth_data' => substr(pkt_auth_data($rp_id, FLAG_UP | FLAG_UV, 9), 0, 36))); });
$refused('leftover bytes after authData', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('auth_suffix' => "\x00\x01")); });
$refused('ED set with no extension map', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('flags' => FLAG_UP | FLAG_UV | FLAG_ED)); });

// Signature and identity.
$refused('a bad signature', function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('sign_over' => 'something else')); });
$refused('a signature by another key', function () use ($sign_in, $es, $owner) {
	$sign_in($es, $owner, array('signature' => (new SoftKey(-7))->sign('x')));
});
$refused('a non-empty user handle that is not the owner', function () use ($sign_in, $es, $owner, $other, $handle_of) {
	$sign_in($es, $owner, array('user_handle' => $handle_of($other)));
});
$refused('an unknown credential', function () use ($sign_in, $owner) { $sign_in(new SoftKey(-7), $owner); });

// Registration.
$refused('registration with fmt packed', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('fmt' => 'packed')); });
$refused('registration with fmt none and a non-empty attStmt', function () use ($register, $owner) {
	$register($owner, new SoftKey(-7), array('att_stmt' => cbor_map(array(array(cbor_text('alg'), cbor_int(-7))))));
});
$refused('registration without the AT flag (and no attested data)', function () use ($register, $owner, $rp_id) {
	$register($owner, new SoftKey(-7), array('auth_data' => pkt_auth_data($rp_id, FLAG_UP | FLAG_UV, 0)));
});
$refused('registration without user presence', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('flags' => FLAG_UV | FLAG_AT)); });
$refused('registration with BS set without BE', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('flags' => FLAG_UP | FLAG_UV | FLAG_AT | FLAG_BS)); });
$refused('registration with client data type webauthn.get', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('client_extra' => array('type' => 'webauthn.get'))); });
$refused('registration with the wrong challenge', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('client_extra' => array('challenge' => pkt_b64u(random_bytes(32))))); });
$refused('registration from another origin', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('client_extra' => array('origin' => 'https://evil.example'))); });
$refused('registration of a credential already registered', function () use ($register, $owner, $es) { $register($owner, $es); });
$refused('registration of an algorithm not offered (EdDSA)', function () use ($register, $owner) {
	$k = new SoftKey(-7);
	$k->cose_override = cbor_map(array(array(cbor_int(1), cbor_int(1)), array(cbor_int(3), cbor_int(-8)), array(cbor_int(-1), cbor_int(6)), array(cbor_int(-2), cbor_bytes(random_bytes(32)))));
	$register($owner, $k);
});
$refused('registration while signed out', function () use ($owner, $origin, $rp_id, $sign_in_as, $session) {
	$sign_in_as($owner);
	$svc = new PasskeyService();
	$options = $svc->getRegistrationOptions($owner);
	// Signed out, with the same browser session (a logout here would end the
	// CLI session, which this process cannot start again).
	$saved = $_SESSION;
	$_SESSION['loggedin'] = false;
	try {
		$svc->verifyRegistration(pkt_register_response(new SoftKey(-7), $options, $origin, $rp_id), 'x');
	} finally {
		$_SESSION = $saved;
	}
});

// Malformed CBOR in the attestation object.
// authData for the SAME key the response is sent for: a different key's ID inside
// authData would be its own stated exception (rawId mismatch), and would refuse
// every case below for that reason once the new code decides.
$good_auth = function (SoftKey $k) use ($rp_id) { return pkt_auth_data($rp_id, FLAG_UP | FLAG_UV | FLAG_AT, 0, pkt_attested($k)); };
$att_of = function (string $auth, array $extra_pairs = array()) {
	return cbor_map(array_merge(array(
		array(cbor_text('fmt'), cbor_text('none')),
		array(cbor_text('attStmt'), cbor_map(array())),
		array(cbor_text('authData'), cbor_bytes($auth)),
	), $extra_pairs));
};
$refused('a truncated attestation object', function () use ($register, $owner, $good_auth, $att_of) {
	$k = new SoftKey(-7);
	$att = $att_of($good_auth($k));
	$register($owner, $k, array('att_object' => substr($att, 0, strlen($att) - 10)));
});
$refused('a declared length longer than the input', function () use ($register, $owner, $good_auth) {
	$k = new SoftKey(-7);
	$auth = $good_auth($k);
	$att = cbor_map(array(array(cbor_text('fmt'), cbor_text('none')), array(cbor_text('attStmt'), cbor_map(array())),
		array(cbor_text('authData'), cbor_head(2, strlen($auth) + 5000) . $auth)));
	$register($owner, $k, array('att_object' => $att));
});
$refused('a duplicate key (two authData)', function () use ($register, $owner, $good_auth) {
	$k = new SoftKey(-7);
	$att = cbor_map(array(array(cbor_text('fmt'), cbor_text('none')), array(cbor_text('attStmt'), cbor_map(array())),
		array(cbor_text('authData'), cbor_bytes($good_auth($k))), array(cbor_text('authData'), cbor_bytes($good_auth($k)))));
	$register($owner, $k, array('att_object' => $att));
});
$refused('a truncated COSE key inside authData', function () use ($register, $owner, $rp_id) {
	$k = new SoftKey(-7);
	$k->cose_override = substr($k->cose(), 0, 40);
	$register($owner, $k);
});
$refused('authData that is not a byte string', function () use ($register, $owner) {
	$att = cbor_map(array(array(cbor_text('fmt'), cbor_text('none')), array(cbor_text('attStmt'), cbor_map(array())), array(cbor_text('authData'), cbor_int(5))));
	$register($owner, new SoftKey(-7), array('att_object' => $att));
});
$refused('an attestation object that is not CBOR at all', function () use ($register, $owner) { $register($owner, new SoftKey(-7), array('att_object' => '{"fmt":"none"}')); });

// ─────────────────────────────────────────────────────────────────────────────
section('Who may answer: the checks in our own code');

$other_key = new SoftKey(-7);
$register($other, $other_key);
$sign_in_as($owner);

$refused('step-up answered by another user\'s passkey', function () use ($step_up, $other_key, $owner, $other) { $step_up($other_key, $owner, $other); });
$refused('derivation answered by another user\'s passkey', function () use ($derive, $other_key, $owner, $other) { $derive($other_key, $owner, $other); });

$gone = new SoftKey(-7);
$gone_pk = $register($owner, $gone);
$gone_pk->set('pkc_delete_time', gmdate('Y-m-d H:i:s'));
$gone_pk->save();
$refused('a soft-deleted passkey', function () use ($sign_in, $gone, $owner) { $sign_in($gone, $owner); });

// The vault-holder password reset: its step-up must be a DIFFERENT passkey.
// The refusal writes a failed attempt to rql_request_logs, which also counts
// toward the reset's rate limit (10 per 15 minutes per network, and every CLI
// run is one network): remove what this check wrote.
$rql_before = (int)$db->query('SELECT COALESCE(MAX(rql_request_log_id), 0) FROM rql_request_logs')->fetchColumn();
harness_defer(function () use ($db, $rql_before) {
	$db->prepare("DELETE FROM rql_request_logs WHERE rql_request_log_id > ? AND rql_feature = 'password_reset' AND rql_action = 'passkey_reset_2fa_passkey' AND rql_ip_address = '0.0.0.0'")
		->execute(array($rql_before));
});
$_SESSION['pwreset_pk_user_id'] = (int)$owner->key;
$_SESSION['pwreset_pk_used_cred'] = (string)$es_pk->get('pkc_credential_id');
$_SESSION['pwreset_pk_expires'] = time() + 600;
$svc = new PasskeyService();
$options = $svc->getStepUpOptions($owner, array((string)$es_pk->get('pkc_credential_id')));
check(!in_array(pkt_b64u($es->id), array_column($options['allowCredentials'] ?? array(), 'id'), true), 'the reset step-up does not offer the passkey that started the reset');
$r = password_reset_2fa_passkey_verify_logic(array('credential' => json_decode(pkt_assert_response($es, $options, $origin, $rp_id, $handle_of($owner)), true)));
check($r->error !== null && stripos((string)$r->error, 'different passkey') !== false, 'and refuses it if it answers anyway', json_encode(array($r->error, $r->data)));

// Which passkey answered is the verified passkey's own row. The id a browser
// sends beside its answer is not signed, so a reset that remembered that one
// could be told the first passkey was some other, and take the same passkey
// again as the second.
$svc = new PasskeyService();
check($svc->verifiedCredentialId() === '', 'before a sign-in, no passkey is named as verified');
$forged = json_decode(pkt_assert_response($es, $svc->getAuthenticationOptions(), $origin, $rp_id, $handle_of($owner)), true);
$forged['id'] = 'bWFkZS11cA';
$err = pkt_throws(function () use ($svc, $forged) { $svc->verifySignInAssertion(json_encode($forged)); });
check($err !== null || $svc->verifiedCredentialId() === (string)$es_pk->get('pkc_credential_id'),
	'an answer carrying a made-up id is refused, or names the passkey that really signed',
	'error ' . var_export($err, true) . ' named ' . $svc->verifiedCredentialId());
$step1 = (string)file_get_contents(PathHelper::getIncludePath('logic/password_reset_passkey_verify_logic.php'));
check(strpos($step1, '$used_cred = $service->verifiedCredentialId();') !== false && strpos($step1, 'usedCredentialId(') === false,
	'the reset remembers the passkey the service verified, never the id the browser sent');

// A ticket that names no first passkey proves nothing about the second.
$_SESSION['pwreset_pk_user_id'] = (int)$owner->key;
$_SESSION['pwreset_pk_used_cred'] = '';
$_SESSION['pwreset_pk_expires'] = time() + 600;
$svc = new PasskeyService();
$options = $svc->getStepUpOptions($owner);
$r = password_reset_2fa_passkey_verify_logic(array('credential' => json_decode(pkt_assert_response($es, $options, $origin, $rp_id, $handle_of($owner)), true)));
check($r->error !== null && empty($r->data['reset_authorized']), 'a reset ticket naming no first passkey is refused', json_encode(array($r->error, $r->data)));
unset($_SESSION['pwreset_pk_user_id'], $_SESSION['pwreset_pk_used_cred'], $_SESSION['pwreset_pk_expires']);

// ─────────────────────────────────────────────────────────────────────────────
section('An account that may not sign in');

harness_set_setting_mem('email_dry_run', '1');
$held = make_user('PkCerHeld');
$held_key = new SoftKey(-7);
$register($held, $held_key);
// A refused reset counts toward its network's limit: this section has a network of its own.
$address_before = $_SERVER['REMOTE_ADDR'] ?? null;
$held_address = '2001:db8:' . dechex(random_int(0x1000, 0xffff)) . '::1';
$_SERVER['REMOTE_ADDR'] = $held_address;
harness_defer(function () use ($db, $held, $held_address) {
	$db->prepare('DELETE FROM act_activation_codes WHERE act_usr_user_id = ?')->execute(array((int)$held->key));
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($held_address));
});
/** Set $fields on the held account, everything else as it was. */
$hold = function (array $fields) use ($held) {
	$u = new User($held->key, TRUE);
	foreach ($fields + array('usr_is_disabled' => false, 'usr_is_machine' => false, 'usr_allowed_ips' => null, 'usr_is_activated' => true) as $field => $value) {
		$u->set($field, $value);
	}
	$u->save();
};
/** Sign in with the held account's passkey from a signed-out browser: what is thrown, and who is signed in after. */
$held_sign_in = function () use ($sign_in, $held, $held_key, $session, &$session_ids): array {
	$_SESSION = array();
	$err = pkt_throws(function () use ($sign_in, $held, $held_key) { $sign_in($held_key, $held); });
	$session_ids[] = session_id();
	return array(preg_replace('/^\w+: /', '', (string)$err), (int)$session->get_user_id());
};
/** The first step of a password reset with it. */
$held_reset = function () use ($held, $held_key, $origin, $rp_id, $handle_of, $session, &$session_ids): array {
	require_once(PathHelper::getIncludePath('logic/password_reset_passkey_verify_logic.php'));
	$_SESSION = array();
	$options = (new PasskeyService())->getAuthenticationOptions();
	$r = password_reset_passkey_verify_logic(array('credential' => json_decode(pkt_assert_response($held_key, $options, $origin, $rp_id, $handle_of($held)), true)));
	$session_ids[] = session_id();
	return array((string)$r->error, (string)($r->data['redirect'] ?? ''), (int)$session->get_user_id());
};

harness_set_setting_mem('activation_required_login', '1');
list($err, $who) = $held_sign_in();
check($err === '' && $who === (int)$held->key, 'fixture: with nothing against it, it signs in', $err);
$ip_words = ApiAuth::refusalWords('ip_blocked', '', $held_address);
$held_email = (string)$held->get('usr_email');
$reasons_held = array(
	'an email not confirmed, where the site asks for it' => array(array('usr_is_activated' => false), ApiAuth::refusalWords('activation_required', $held_email)),
	'a disabled account' => array(array('usr_is_disabled' => true), ApiAuth::refusalWords('disabled')),
	'a machine account' => array(array('usr_is_machine' => true), ApiAuth::refusalWords('machine')),
	'an address outside the account\'s list' => array(array('usr_allowed_ips' => json_encode(array('198.51.100.7', '2001:db8:77::1'))), $ip_words),
);
foreach ($reasons_held as $label => $case) {
	$hold($case[0]);
	list($err, $who) = $held_sign_in();
	check($err === $case[1] && $who === 0, $label . ': the passkey is refused with the reason, and nobody is signed in', $err . ' / user ' . $who);
	list($err, $to, $who) = $held_reset();
	if (isset($case[0]['usr_is_activated'])) {
		check($err === '' && strpos($to, '/password-reset-2?act_code=') === 0 && $who === 0,
			$label . ': it may still reset the password, and that signs nobody in', $err . ' / ' . ($to !== '' ? 'link' : 'no link') . ' / user ' . $who);
	} else {
		check($err === $case[1] && $to === '' && $who === 0, $label . ': nor may it reset the password', $err . ' / user ' . $who);
	}
}
// The password form says the same, word for word.
require_once(PathHelper::getIncludePath('logic/login_logic.php'));
$_SESSION = array();
login_logic(array('msgtext' => 'activation_sent', 'e' => $held_email));
$said = array_map(function ($m) { return html_entity_decode($m->message, ENT_QUOTES); }, $session->get_messages('/login'));
check($said === array(ApiAuth::refusalWords('activation_required', $held_email)), 'the password form says the same of an unconfirmed email', json_encode($said));
$hold(array());
harness_set_setting_mem('activation_required_login', null);
list($err, $who) = $held_sign_in();
check($err === '' && $who === (int)$held->key, 'with the reasons gone it signs in again', $err);
if ($address_before === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $address_before; }
$sign_in_as($owner);

// ─────────────────────────────────────────────────────────────────────────────
section('Origin forms');

foreach (array('an explicit :443 in webDir' => $rp_id . ':443', 'a path in webDir' => $rp_id . '/sub') as $label => $web_dir) {
	harness_set_setting_mem('webDir', $web_dir);
	$err = pkt_throws(function () use ($sign_in, $es, $owner) { $sign_in($es, $owner); });
	check($err === null, 'sign-in from https://' . $rp_id . ' passes with ' . $label, (string)$err);
}
harness_set_setting_mem('webDir', null);
$sign_in_as($owner);

// ─────────────────────────────────────────────────────────────────────────────
section('Stated exceptions: today\'s result (flips at the spec\'s WP4)');

// Each entry: label, TODAY's result (true = accepted), and the ceremony.
$exceptions = array(
	array('registration whose authData credential ID differs from rawId', true, function () use ($register, $owner) {
		$register($owner, new SoftKey(-7), array('cred_id_in_auth' => random_bytes(16)));
	}),
	array('standard base64 in rawId and attestationObject', true, function () use ($register, $owner) {
		$k = new SoftKey(-7);
		$k->id = str_repeat("\xfb\xff", 8);   // encodes with + and /
		$register($owner, $k, array('raw_id_encoding' => 'std'));
	}),
	array('= padding on id', false, function () use ($sign_in, $es, $owner) {
		$sign_in($es, $owner, array('id' => strtr(base64_encode($es->id), '+/', '-_')));
	}),
	array('= padding on clientDataJSON', false, function () use ($es, $owner, $origin, $rp_id, $handle_of) {
		$svc = new PasskeyService();
		$options = $svc->getAuthenticationOptions();
		$resp = json_decode(pkt_assert_response($es, $options, $origin, $rp_id, $handle_of($owner)), true);
		$cdj = pkt_b64u_dec($resp['response']['clientDataJSON']);
		// Pad it to a length that needs '=' (append spaces inside the JSON is not
		// allowed, so add a member until it does).
		$data = json_decode($cdj, true);
		$data['x'] = '';
		while (strlen(json_encode($data, JSON_UNESCAPED_SLASHES)) % 3 === 0) { $data['x'] .= 'a'; }
		$cdj = json_encode($data, JSON_UNESCAPED_SLASHES);
		$auth = pkt_b64u_dec($resp['response']['authenticatorData']);
		$resp['response']['clientDataJSON'] = strtr(base64_encode($cdj), '+/', '-_');
		$resp['response']['signature'] = pkt_b64u($es->sign($auth . hash('sha256', $cdj, true)));
		$svc->verifyAuthentication(json_encode($resp, JSON_UNESCAPED_SLASHES));
	}),
	array('an indefinite-length CBOR map in the attestation object', true, function () use ($register, $owner, $good_auth) {
		$k = new SoftKey(-7);
		$att = "\xbf" . cbor_text('fmt') . cbor_text('none') . cbor_text('attStmt') . cbor_map(array()) . cbor_text('authData') . cbor_bytes($good_auth($k)) . "\xff";
		$register($owner, $k, array('att_object' => $att));
	}),
	array('crossOrigin true with no topOrigin', true, function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('client_extra' => array('crossOrigin' => true))); }),
	array('ES256 signature as raw r||s', true, function () use ($sign_in, $es, $owner) { $sign_in($es, $owner, array('raw_sig' => true)); }),
	array('AT flag set on an assertion (attested data appended)', true, function () use ($sign_in, $es, $owner) {
		$sign_in($es, $owner, array('flags' => FLAG_UP | FLAG_UV | FLAG_AT, 'auth_suffix' => pkt_attested($es)));
	}),
	array('RSA key with exponent 1 registers', true, function () use ($register, $owner) {
		$k = new SoftKey(-257);
		$k->cose_override = SoftKey::rsa_cose(openssl_pkey_get_details($k->key)['rsa']['n'], "\x01");
		$register($owner, $k);
	}),
	array('RSA key with exponent 3 registers', true, function () use ($register, $owner) {
		$k = new SoftKey(-257);
		$k->cose_override = SoftKey::rsa_cose(openssl_pkey_get_details($k->key)['rsa']['n'], "\x03");
		$register($owner, $k);
	}),
	array('RSA key over 4096 bits registers', true, function () use ($register, $owner) {
		$k = new SoftKey(-257);
		$k->cose_override = SoftKey::rsa_cose("\xc1" . random_bytes(519), "\x01\x00\x01");
		$register($owner, $k);
	}),
	array('a malformed tokenBinding in client data', false, function () use ($sign_in, $es, $owner) {
		$sign_in($es, $owner, array('client_extra' => array('tokenBinding' => array('status' => 'bogus'))));
	}),
);
foreach ($exceptions as $e) {
	list($label, $accepted_today, $fn) = $e;
	$err = pkt_throws($fn);
	check(($err === null) === $accepted_today, $label . ': ' . ($accepted_today ? 'accepted' : 'refused') . ' today',
		$err === null ? 'accepted' : $err);
}

// RSA 1024: registers and signs in today (a PHP warning only); refused at WP4.
$weak = new SoftKey(-257, 1024);
$err = pkt_throws(function () use ($register, $owner, $weak, $sign_in) {
	$register($owner, $weak);
	@$sign_in($weak, $owner);
});
check($err === null, 'RSA 1024-bit key: registers and signs in today', (string)$err);

// RSA exponent 1: registered above, but can never sign in (cose-lib refuses at verify).
$e1 = new SoftKey(-257);
$e1->cose_override = SoftKey::rsa_cose(openssl_pkey_get_details($e1->key)['rsa']['n'], "\x01");
$register($owner, $e1);
$refused('an RSA key with exponent 1 never signs in', function () use ($sign_in, $e1, $owner) { $sign_in($e1, $owner); });

// ─────────────────────────────────────────────────────────────────────────────
section('The option JSON matches its golden fixtures');

$fixture_dir = __DIR__ . '/fixtures/passkey_options';
$write = getenv('PASSKEY_WRITE_FIXTURES') === '1';

/** Replace what varies per run (challenge, ids, names) with placeholders, keeping every key and its type. */
function pkt_normalize($v, string $path = '') {
	if (is_array($v)) {
		$out = array();
		foreach ($v as $k => $item) {
			$out[$k] = pkt_normalize($item, $path . '/' . $k);
		}
		return $out;
	}
	if (is_string($v) && preg_match('#/(challenge|id|rpId|name|displayName)$#', $path) && !preg_match('#/pubKeyCredParams/#', $path)) {
		return '<' . basename($path) . '>';
	}
	return $v;
}

$sign_in_as($owner);
$svc = new PasskeyService();
$golden = array(
	'registration' => $svc->getRegistrationOptions($owner),
	'authentication' => $svc->getAuthenticationOptions(),
	'authentication_by_email' => $svc->getAuthenticationOptions((string)$owner->get('usr_email')),
	'stepup' => $svc->getStepUpOptions($owner),
	'derivation' => $svc->getDerivationOptions($owner, 'vault-kek'),
	'derivation_two_contexts' => $svc->getDerivationOptions($owner, 'vault-kek', null, '', 'vault-root-kek'),
	'diagnostic' => $svc->getDiagnosticOptions($owner, array('uv' => 'preferred', 'prf' => true)),
);
// A name with no passkey to list gets made-up ids: the same each time, its
// own, and never an empty list, so the answer does not say who has an account.
$ids_of = function (array $options) {
	return array_map(function ($c) { return (string)$c['id']; }, $options['allowCredentials'] ?? array());
};
$nobody = 'nobody_' . strtolower(LibraryFunctions::random_string(8)) . '@example.com';
$decoy_a = $ids_of($svc->getAuthenticationOptions($nobody));
$decoy_b = $ids_of($svc->getAuthenticationOptions(strtoupper($nobody)));
$decoy_other = $ids_of($svc->getAuthenticationOptions('x' . $nobody));
check(count($decoy_a) >= 1 && count($decoy_a) <= 3, 'a name with no account is listed one to three credentials', json_encode($decoy_a));
check($decoy_a === $decoy_b, 'the same ones on every ask, however the name is typed');
check($decoy_a !== $decoy_other, 'and another name gets its own');
check(!array_intersect($decoy_a, $ids_of($golden['authentication_by_email'])) && count($ids_of($golden['authentication_by_email'])) >= 1,
	'an account with passkeys is listed its own, none made up');
check($ids_of($svc->getAuthenticationOptions()) === array(), 'no name typed lists none (any passkey on the device may answer)');

// What the placeholders hide, checked directly. (Note: the options are decoded
// to PHP arrays, so a fixture cannot tell {} from []: registration.json's
// "prf": [] is what the service really returns today, not a fixture bug.)
$live_ids = array();
foreach (new MultiPasskey(array('user_id' => $owner->key, 'deleted' => false)) as $pk) {
	$live_ids[] = (string)$pk->get('pkc_credential_id');
}
sort($live_ids);
$b64u_ok = function ($s) { return is_string($s) && preg_match('/^[A-Za-z0-9_-]+$/', $s) === 1; };
foreach ($golden as $name => $options) {
	$rp = $options['rp']['id'] ?? ($options['rpId'] ?? null);
	check($rp === $rp_id, $name . ': the RP ID is the site host', (string)$rp);
	check($b64u_ok($options['challenge'] ?? null) && strlen(pkt_b64u_dec($options['challenge'])) === 32,
		$name . ': the challenge is 32 bytes, unpadded base64url', (string)($options['challenge'] ?? ''));
	if (isset($options['user'])) {
		check(($options['user']['id'] ?? '') === $handle_of($owner), $name . ': user.id is base64url of the user key');
	}
	$list = $options['allowCredentials'] ?? ($options['excludeCredentials'] ?? null);
	if ($list !== null && $name !== 'authentication') {
		$ids = array_column($list, 'id');
		sort($ids);
		check($ids === $live_ids, $name . ': the credential list is exactly the user\'s live passkeys',
			count($ids) . ' listed, ' . count($live_ids) . ' live');
	}
}
check(($golden['authentication']['allowCredentials'] ?? array()) === array(), 'usernameless sign-in offers no credential list');

foreach ($golden as $name => $options) {
	// The exclude and allow lists depend on how many passkeys this run made;
	// keep one entry so the shape is pinned and the count is not.
	foreach (array('excludeCredentials', 'allowCredentials') as $list) {
		if (!empty($options[$list])) {
			$options[$list] = array($options[$list][0]);
		}
	}
	$shape = json_encode(pkt_normalize($options), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	$file = $fixture_dir . '/' . $name . '.json';
	if ($write) {
		if (!is_dir($fixture_dir)) mkdir($fixture_dir, 0755, true);
		file_put_contents($file, $shape);
	}
	check(is_file($file) && file_get_contents($file) === $shape, $name . ' options match ' . basename($file),
		is_file($file) ? "got:\n" . $shape : 'fixture missing (PASSKEY_WRITE_FIXTURES=1 writes it)');
}

harness_finish();
