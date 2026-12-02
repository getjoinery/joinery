<?php
/** @joinery-test
 * name: fortress_proof
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressProof.php, public_html/includes/FortressAnchor.php, public_html/includes/FortressAnchorStore.php, public_html/includes/VaultClientCustody.php, public_html/logic/vault_proof_challenge_logic.php]
 */
/**
 * The vault proof (FortressProof; specs/fortress_new_material_anchors.md § 2, WP2).
 *
 * Pins: a challenge opens only with the secret of the key that proves the
 * change, and only under the proof's own scope (never as a key seal); a right
 * answer is spent once; a proof for one change is refused for another; a
 * session-less client's record lives in the anchor store under its credential
 * and no other credential can spend it; a vault key planted by SQL is reported
 * before it takes a challenge; a new content vault is proven by the root; a
 * rotation's begin and commit and a content vault's creation record a
 * security event when they come without a proof, and none with one (log-only:
 * nothing refused while FortressAnchor::ENFORCE is false).
 *
 * Runs against a scratch store; the test database's own store is not touched.
 *
 * Run: php tests/run.php test-db --filter=fortress_proof
 *
 * @version 1.1 - records keep the answer's hash; proof_unread with no session; the store's proof
 *   table prunes and caps per credential; an unknown vault id (reviewer2 WP2)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
if (!class_exists('SQLite3')) {
	harness_skip('the sqlite3 extension is not loaded');
	harness_finish();
}
harness_test_mode();

$scratch = harness_scratch_dir('fortress_proof');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
if (FortressAnchor::key() === null) {
	FortressAnchor::useKeyForTest(random_bytes(32));
}
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
	FortressProof::useCredentialForTest(false);
});
FortressAnchor::markMigrated('vault');
$db = DbConnector::get_instance()->get_db_link();
vault_ensure_session();

/** A keypair as the browser holds it: the 32-byte seed and the standard-base64 public key. */
function fp_pair(): array {
	$seed = random_bytes(32);
	return array('seed' => $seed, 'public' => base64_encode((new XWing())->publicKey($seed)));
}

/** A sealed client-custody vault saved through the model. */
function fp_vault(int $user_id, string $scope, string $public): UserEncryptionVault {
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_scope', $scope);
	$vault->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$vault->set('uev_public_key', $public);
	$vault->set('uev_salt', base64_encode(random_bytes(16)));
	$vault->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($vault) {
		$vault->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);
	return $vault;
}

/** What the browser sends back for challenge $c, opened with $seed. */
function fp_answer(array $c, string $seed): array {
	$bytes = SealedBox::openV2(base64_decode($c['challenge']), $seed, FortressProof::SCOPE);
	return array('id' => $c['id'], 'mac' => base64_encode(FortressProof::answerFor($bytes, $c['change'])));
}

function fp_events(int $user_id, string $outcome): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_usr_user_id = ? AND evl_note LIKE ?");
	$q->execute(array($user_id, '%outcome=' . $outcome . '%'));
	return (int)$q->fetchColumn();
}

function fp_throws(callable $fn): ?Throwable {
	try { $fn(); } catch (Throwable $e) { return $e; }
	return null;
}

try {
	$user = make_user('FortressProof');
	$uid = (int)$user->key;
	$other = make_user('FortressProofOther');
	$root_pair = fp_pair();
	$mail_pair = fp_pair();
	$root = fp_vault($uid, VaultScopes::ROOT_SCOPE, $root_pair['public']);
	$mail = fp_vault($uid, 'mail', $mail_pair['public']);
	$new_key = fp_pair()['public'];
	$begin_rows = array(array('vault', (int)$mail->key));
	$begin_values = array('scope' => 'mail', 'public_key' => $new_key);

	section('The change');

	$change = FortressProof::change(7, 'vault.begin', array(array('vault', 9)), array('scope' => 'drive', 'public_key' => 'K'));
	check($change === '{"v":"joinery.vault-proof|v1","user":7,"action":"vault.begin","rows":[["vault",9]],"values":{"public_key":"K","scope":"drive"}}',
		'one encoding: values sorted by name, rows as given', $change);
	check(base64_encode(FortressProof::answerFor(str_repeat("\x01", 32), $change)) === '0hhQgL2r6LAl+Bc3nWmuQH/hmtQxJPKNvjuTfTbawqQ=',
		'the answer is HMAC-SHA256 keyed by the bytes (the vector the browser gate pins)');
	check(fp_throws(function () { FortressProof::change(7, 'vault.anything', array(), array()); }) instanceof FortressProofException,
		'an action no proof covers is refused');

	section('A browser session\'s challenge');

	FortressProof::useCredentialForTest(null);
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	check($c['public_key'] === $mail_pair['public'] && $c['scope'] === 'mail', 'sealed to the vault\'s own key');
	check(isset($_SESSION[FortressProof::SESSION_KEY][$c['id']]), 'the record is kept in the PHP session');
	$raw = base64_decode($c['challenge']);
	check(fp_throws(function () use ($raw, $mail_pair) { SealedBox::openV2($raw, $mail_pair['seed']); }) !== null,
		'it does not open as a key seal (scope dek): a share re-wrap cannot hand the bytes on (F6)');
	check(fp_throws(function () use ($raw, $root_pair) { SealedBox::openV2($raw, $root_pair['seed'], FortressProof::SCOPE); }) !== null,
		'another key\'s secret does not open it');
	$right = fp_answer($c, $mail_pair['seed']);
	$exact = FortressProof::change($uid, 'vault.begin', $begin_rows, $begin_values);
	$kept = $_SESSION[FortressProof::SESSION_KEY][$c['id']];
	check($kept['answer_h'] === hash('sha256', base64_decode($right['mac'])) && strpos(json_encode($kept), bin2hex(base64_decode($right['mac']))) === false,
		'the record keeps the answer\'s hash, never the answer: reading the session file gives no proof');
	check(FortressProof::spend($exact, $right) === FortressAnchor::OK, 'the right answer for the change asked is accepted');
	check(FortressProof::spend($exact, $right) === FortressAnchor::PROOF_FAILED, 'and only once');

	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	$elsewhere = FortressProof::change($uid, 'vault.begin', $begin_rows, array('scope' => 'mail', 'public_key' => fp_pair()['public']));
	check(FortressProof::spend($elsewhere, fp_answer($c, $mail_pair['seed'])) === FortressAnchor::PROOF_FAILED,
		'a proof for one change is refused for another (F7)');
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	check(FortressProof::spend($exact, array('id' => $c['id'], 'mac' => base64_encode(random_bytes(32)))) === FortressAnchor::PROOF_FAILED,
		'a wrong answer is refused');
	check(FortressProof::spend($exact, null) === FortressAnchor::PROOF_MISSING
		&& FortressProof::spend($exact, array('id' => 'x')) === FortressAnchor::PROOF_MISSING, 'no proof reads as missing');
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	$_SESSION[FortressProof::SESSION_KEY][$c['id']]['expires'] = time() - 1;
	check(FortressProof::spend($exact, fp_answer($c, $mail_pair['seed'])) === FortressAnchor::PROOF_FAILED, 'an expired challenge is refused');

	// A request whose session was let go cannot look a proof up: a site fault,
	// recorded as its own outcome, not as a failed (attacking) proof.
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	$answer = fp_answer($c, $mail_pair['seed']);
	session_write_close();
	check(FortressProof::spend($exact, $answer) === FortressAnchor::PROOF_UNREAD, 'with no session, a proof reads as proof_unread');
	check(fp_throws(function () use ($uid, $begin_rows, $begin_values) {
		FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	}) instanceof FortressProofException, 'and no challenge is made');
	@session_start();
	check(FortressProof::spend($exact, $answer) === FortressAnchor::OK, '(setup) the session back, the record was never touched');

	section('A client with no session (an API credential)');

	FortressProof::useCredentialForTest('apk:9001');
	$before = count($_SESSION[FortressProof::SESSION_KEY] ?? array());
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	check(count($_SESSION[FortressProof::SESSION_KEY] ?? array()) === $before, 'its record is not kept in a session');
	$answer = fp_answer($c, $mail_pair['seed']);
	FortressProof::useCredentialForTest('apk:9002');
	check(FortressProof::spend($exact, $answer) === FortressAnchor::PROOF_FAILED, 'another credential cannot spend it');
	FortressProof::useCredentialForTest('apk:9001');
	$c = FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	check(FortressProof::spend($exact, fp_answer($c, $mail_pair['seed'])) === FortressAnchor::OK,
		'its own credential spends it: a proof through an API credential goes through');
	$store = FortressAnchor::store();
	for ($i = 0; $i < FortressProof::MAX_OPEN + 4; $i++) {
		FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	}
	check($store->proofCount('apk:9001') === FortressProof::MAX_OPEN,
		'a credential keeps at most MAX_OPEN records; spent ones and its oldest go', (string)$store->proofCount('apk:9001'));
	$store->putProof(bin2hex(random_bytes(16)), 'apk:9003', 'x', 'y', time() + 400, FortressProof::MAX_OPEN, time() + 301);
	check($store->proofCount('apk:9001') === 0 && $store->proofCount('apk:9002') === 0 && $store->proofCount('apk:9003') === 1,
		'expired records go when the next is kept, whoever keeps it');
	FortressProof::useCredentialForTest(null);

	section('Whose key proves it');

	$other_mail = fp_vault((int)$other->key, 'mail', fp_pair()['public']);
	check(fp_throws(function () use ($uid, $other_mail) {
		FortressProof::challenge($uid, 'vault.begin', array(array('vault', (int)$other_mail->key)), array('scope' => 'mail', 'public_key' => 'K'));
	}) instanceof FortressProofException, 'another user\'s vault takes no challenge from this user');
	$unknown = fp_throws(function () use ($uid) {
		FortressProof::challenge($uid, 'vault.begin', array(array('vault', 2147483000)), array('scope' => 'mail', 'public_key' => 'K'));
	});
	check($unknown instanceof FortressProofException && $unknown->getMessage() === 'That is not your vault.',
		'a vault id that does not exist answers as someone else\'s does', $unknown ? get_class($unknown) . ': ' . $unknown->getMessage() : '');
	check(fp_throws(function () use ($uid, $mail) {
		FortressProof::challenge($uid, 'vault.begin', array(array('vault', (int)$mail->key), array('vault', (int)$mail->key)), array());
	}) instanceof FortressProofException, 'a key change names its vault alone');
	$c = FortressProof::challenge($uid, 'vault.create', array(), array('scope' => 'drive', 'public_key' => $new_key));
	check($c['public_key'] === $root_pair['public'], 'a new content vault is proven by the root');
	check(fp_throws(function () use ($uid) {
		FortressProof::challenge($uid, 'vault.create', array(), array('scope' => VaultScopes::ROOT_SCOPE, 'public_key' => 'K'));
	}) instanceof FortressProofException, 'the root proves only what opens through it, never a root');

	// A key planted by SQL is reported before it takes a challenge (G2).
	$planted = fp_pair();
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
		->execute(array($planted['public'], (int)$mail->key));
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	$before = fp_events($uid, FortressAnchor::MISMATCH);
	FortressProof::challenge($uid, 'vault.begin', $begin_rows, $begin_values);
	check(fp_events($uid, FortressAnchor::MISMATCH) === $before + 1, 'a planted vault key is reported when it is asked to prove');
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
		->execute(array($mail_pair['public'], (int)$mail->key));
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	check(FortressAnchorRows::verifyStored('vault', (int)$mail->key) === FortressAnchor::OK, '(setup) the honest key checks again');

	section('Where the proof is required');

	// A content vault made through the root, with and without the root's proof.
	$drive_pair = fp_pair();
	$input = array('public_key' => $drive_pair['public'], 'salt' => base64_encode(random_bytes(16)),
		'wrappings' => array(array('unlocker_type' => 'root', 'wrapped_secret_key' => base64_encode(random_bytes(80)))));
	$c = FortressProof::challenge($uid, 'vault.create', array(), array('scope' => 'drive', 'public_key' => $drive_pair['public']));
	FortressAnchor::newRequest();
	$before = fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED);
	$drive = SealedEgressGuard::isolate(function () use ($uid, $input, $c, $root_pair) {
		return VaultClientCustody::createVault($uid, 'drive', $input + array('proof' => fp_answer($c, $root_pair['seed'])));
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$drive->key);
	check((int)$drive->key > 0 && fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED) === $before,
		'a content vault with the root\'s proof is made, no event');
	$pw_pair = fp_pair();
	$before = fp_events($uid, FortressAnchor::PROOF_MISSING);
	FortressAnchor::newRequest();
	$pw = SealedEgressGuard::isolate(function () use ($uid, $input, $pw_pair) {
		return VaultClientCustody::createVault($uid, 'passwords', array('public_key' => $pw_pair['public']) + $input);
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$pw->key);
	check(fp_events($uid, FortressAnchor::PROOF_MISSING) === $before + 1,
		'one without it is recorded as a security event (and, log-only, still made)');

	// A rotation of the drive vault (it opens through the root).
	$next_pair = fp_pair();
	$root_wrapping = array(array('unlocker_type' => 'root', 'wrapped_secret_key' => base64_encode(random_bytes(80))));
	$rows = array(array('vault', (int)$drive->key));
	$c = FortressProof::challenge($uid, 'vault.begin', $rows, array('scope' => 'drive', 'public_key' => $next_pair['public']));
	FortressAnchor::newRequest();
	$before = fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED);
	$began = fp_throws(function () use ($uid, $next_pair, $root_wrapping, $c, $drive_pair) {
		VaultClientRotation::begin($uid, 'drive', $next_pair['public'], $root_wrapping, fp_answer($c, $drive_pair['seed']));
	});
	check($began === null, 'a rotation begins with the key in use\'s proof', $began ? $began->getMessage() : '');
	check(fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED) === $before, 'with no event');

	// The commit: a proof made for the begin is refused for it; the right one passes.
	$c = FortressProof::challenge($uid, 'vault.begin', $rows, array('scope' => 'drive', 'public_key' => $next_pair['public']));
	FortressAnchor::newRequest();
	$before = fp_events($uid, FortressAnchor::PROOF_FAILED);
	$committed = fp_throws(function () use ($uid, $c, $drive_pair) {
		VaultClientRotation::commit($uid, 'drive', fp_answer($c, $drive_pair['seed']));
	});
	check($committed === null && fp_events($uid, FortressAnchor::PROOF_FAILED) === $before + 1,
		'a commit carrying the begin\'s proof is recorded as a failed proof (log-only: it commits)',
		$committed ? $committed->getMessage() : '');

	// And a second rotation, begun and committed with no proof at all.
	$third_pair = fp_pair();
	FortressAnchor::newRequest();
	$before = fp_events($uid, FortressAnchor::PROOF_MISSING);
	VaultClientRotation::begin($uid, 'drive', $third_pair['public'], $root_wrapping);
	check(fp_events($uid, FortressAnchor::PROOF_MISSING) === $before + 1, 'a begin without a proof is a security event');
	$c = FortressProof::challenge($uid, 'vault.commit', $rows, array('scope' => 'drive', 'public_key' => $third_pair['public']));
	check($c['public_key'] === $next_pair['public'], 'the commit\'s challenge goes to the key in use, not the pending one');
	FortressAnchor::newRequest();
	$before = fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED);
	VaultClientRotation::commit($uid, 'drive', fp_answer($c, $next_pair['seed']));
	check(fp_events($uid, FortressAnchor::PROOF_MISSING) + fp_events($uid, FortressAnchor::PROOF_FAILED) === $before,
		'a commit with the key in use\'s proof passes with no event');
	check((string)VaultClientCustody::loadVault($uid, 'drive')->get('uev_public_key') === $third_pair['public'], '(setup) the rotation committed');
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
