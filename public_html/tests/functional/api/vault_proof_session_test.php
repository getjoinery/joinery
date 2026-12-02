<?php
/** @joinery-test
 * name: vault_proof_session
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressProof.php, public_html/logic/vault_proof_challenge_logic.php, public_html/logic/vault_client_setup_logic.php, public_html/logic/vault_client_rotate_begin_logic.php, public_html/logic/vault_client_rotate_commit_logic.php, public_html/includes/ApiLogicEndpoint.php]
 */
/**
 * The vault proof through the real API, over a signed-in browser session
 * (FortressProof; specs/fortress_new_material_anchors.md § 2, WP2).
 *
 * The API lets a browser's PHP session go before an action runs unless the
 * action declares auth.session_write, and a browser's proof record lives in
 * that session. An in-process test has the session live throughout, so only
 * a request through /api/v1 shows the record is kept and found again:
 *
 *   - vault_proof_challenge answers a signed-in browser with a challenge
 *     sealed to the root vault's key (not "no session to keep it in");
 *   - vault_client_setup, a request later, spends that proof: the content
 *     vault is made and no proof_* security event is recorded;
 *   - the same proof sent again is recorded as proof_failed (spent once);
 *   - every action that makes or spends a proof declares session_write.
 *
 * Run: php tests/run.php db --filter=vault_proof_session
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);
require_once(__DIR__ . '/../../lib/vault_fixtures.php');

/** Proof security events recorded for $user_id. */
function vps_events(int $user_id): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT evl_note FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_usr_user_id = ? AND evl_note LIKE '%outcome=proof_%'");
	$q->execute(array($user_id));
	return $q->fetchAll(PDO::FETCH_COLUMN);
}

try {
	section('Every action that makes or spends a proof keeps its session');

	foreach (array('vault_proof_challenge', 'vault_client_setup', 'vault_client_rotate_begin', 'vault_client_rotate_commit') as $action) {
		require_once(PathHelper::getIncludePath('logic/' . $action . '_logic.php'));
		$d = call_user_func($action . '_logic_descriptor');
		check(!empty($d['auth']['session_write']), $action . ' declares auth.session_write');
	}

	section('A browser proves a new content vault through /api/v1');

	$suffix = 'vps' . strtolower(LibraryFunctions::random_string(6));
	$user = make_user($suffix);
	$uid = (int)$user->key;
	$root_seed = random_bytes(32);
	$root = new UserEncryptionVault(NULL);
	$root->set('uev_usr_user_id', $uid);
	$root->set('uev_scope', VaultScopes::ROOT_SCOPE);
	$root->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$root->set('uev_public_key', base64_encode((new XWing())->publicKey($root_seed)));
	$root->set('uev_salt', base64_encode(random_bytes(16)));
	$root->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($root) {
		$root->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$root->key);

	$jar = harness_jar_new('vproof');
	check(harness_web_login($jar, $user->get('usr_email'), 'TestPassword_' . $suffix) !== null, '(setup) the owner signs in');
	$csrf = harness_jar_csrf($jar);
	$post = function (string $action, array $body) use ($jar, $csrf) {
		return harness_request('POST', '/api/v1/action/' . $action, array(
			'jar' => $jar, 'headers' => array('X-Joinery-Csrf: ' . $csrf), 'body' => $body));
	};

	$drive_key = base64_encode((new XWing())->publicKey(random_bytes(32)));
	$r = $post('vault_proof_challenge', array('action' => 'vault.create', 'values' => array('scope' => 'drive', 'public_key' => $drive_key)));
	$c = $r['json']['data'] ?? null;
	check($r['status'] === 200 && is_array($c) && !empty($c['challenge']),
		'a signed-in browser gets a challenge', $r['status'] . ' ' . json_encode($r['json']['error'] ?? $r['json'] ?? null));
	check(is_array($c) && ($c['public_key'] ?? '') === (string)$root->get('uev_public_key'), 'sealed to the root vault\'s key');

	$proof = null;
	if (is_array($c) && !empty($c['challenge'])) {
		$bytes = SealedBox::openV2(base64_decode($c['challenge']), $root_seed, FortressProof::SCOPE);
		$proof = array('id' => $c['id'], 'mac' => base64_encode(FortressProof::answerFor($bytes, $c['change'])));
	}
	$setup = array('scope' => 'drive', 'acknowledged' => true, 'public_key' => $drive_key, 'salt' => base64_encode(random_bytes(16)),
		'wrappings' => array(array('unlocker_type' => 'root', 'wrapped_secret_key' => base64_encode(random_bytes(80)))),
		'proof' => $proof);
	$before = count(vps_events($uid));
	$r = $post('vault_client_setup', $setup);
	$drive_id = (int)($r['json']['data']['vault_id'] ?? 0);
	if ($drive_id) {
		harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', $drive_id);
	}
	check($r['status'] === 200 && $drive_id > 0, 'the content vault is made, a request later', $r['status'] . ' ' . json_encode($r['json']['error'] ?? null));
	$after = vps_events($uid);
	check(count($after) === $before, 'and no proof security event: the session kept the record and found it again', implode(' | ', $after));

	section('A proof is spent once');

	$pw_key = base64_encode((new XWing())->publicKey(random_bytes(32)));
	$before = count(vps_events($uid));
	$r = $post('vault_client_setup', array('scope' => 'passwords', 'public_key' => $pw_key) + $setup);
	$pw_id = (int)($r['json']['data']['vault_id'] ?? 0);
	if ($pw_id) {
		harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', $pw_id);
	}
	$events = vps_events($uid);
	check(count($events) === $before + 1 && strpos((string)end($events), 'outcome=proof_failed') !== false,
		'the same proof again is recorded as proof_failed (log-only: still made)', implode(' | ', $events));
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
