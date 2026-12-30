<?php
/** @joinery-test
 * name: vault_floor_through_root
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/includes/VaultUnlock.php, public_html/includes/RecoveryReadiness.php, public_html/includes/PasskeyService.php, public_html/adm/logic/admin_user_logic.php]
 */
/**
 * A content vault (mail, Drive) that opens through the root holds one `root`
 * wrapping and no passkey or recovery code of its own. The unlocker floor
 * counts the root's unlockers for it: a passkey can be removed while the root
 * keeps another way in, and is refused when the root would not. A passkey that
 * opens nothing in any vault is never refused.
 *
 * Run: php tests/run.php test-db --filter=vault_floor_through_root
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../lib/vault_fixtures.php');

$suffix = 'fr' . substr(md5((string)microtime(true)), 0, 6);
$fx = vault_fixture_vault($suffix);
$user = $fx['user'];
$user_id = (int)$user->key;
$first = $fx['passkey'];
$account = $fx['vault'];
$root = UserEncryptionVault::loadForUser($user_id, VaultScopes::ROOT_SCOPE);

$content_id = vault_fixture_client_vault($user_id, base64_encode(random_bytes(1216)), 'drive');
$content = new UserEncryptionVault($content_id, TRUE);
VaultClientCustody::persistWrappings($user_id, $content, array(
	array('unlocker_type' => 'root', 'wrapped_secret_key' => 'ROOT_WRAPPED_' . bin2hex(random_bytes(16)))));

/** A second passkey that opens the account vault and the root, as an enrolment leaves it. */
$enroll = function (string $label) use ($user_id, $account, $root): Passkey {
	$passkey = vault_fixture_passkey($user_id, $label);
	foreach (array($account, $root) as $vault) {
		UserEncryptionWrapping::reserve((int)$vault->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$passkey->key, $label)
			->storeWrapped('STAND_IN_' . bin2hex(random_bytes(16)));
	}
	return $passkey;
};
/** Leave $n unused codes on the account vault and on the root. */
$leave_codes = function (int $n) use ($account, $root): void {
	foreach (array($account, $root) as $vault) {
		DbConnector::get_instance()->get_db_link()->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = (uew_code_index >= ?)
			WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL")
			->execute(array($n, (int)$vault->key));
	}
};
$refused = function (callable $do): bool {
	try { $do(); } catch (RuntimeException | PasskeyRevocationVetoException $e) { return true; }
	return false;
};
$listed = function () use ($user): array {
	$scopes = array();
	foreach (RecoveryReadiness::vaultAggregate(0, 5000) as $row) {
		if ($row['email'] === (string)$user->get('usr_email')) { $scopes[] = $row['scope']; }
	}
	sort($scopes);
	return $scopes;
};

section('The shape: three vaults, the content vault with no unlocker of its own');
$types = array_map(function ($w) { return $w->get('uew_unlocker_type'); }, vault_live_wrappings($content_id));
check($types === array('root'), 'the content vault holds one root wrapping and nothing else', implode(',', $types));
check($listed() === array(), 'a healthy account is not listed as at risk', implode(',', $listed()));
require_once(PathHelper::getIncludePath('adm/logic/admin_user_logic.php'));

section('Removing a passkey while the root keeps another way in');
$leave_codes(2);
$second = $enroll('Second key');
check(!$refused(function () use ($user_id, $first) { VaultUnlock::assertRevocationSafe($user_id, (int)$first->key); }),
	'another passkey opens the root: removing the first is allowed with 2 codes left');
$leave_codes(3);
$second_gone = $refused(function () use ($content_id, $first) { VaultUnlock::assertWrappingDeleteSafe($content_id, (int)$first->key); });
check(!$second_gone, 'the content vault passes the floor by the root\'s unlockers');

section('The real removal');
$leave_codes(2);
VaultUnlock::registerRevocationHooks();
$service = new PasskeyService();
check(!$refused(function () use ($service, $first, $user) { $service->revoke((int)$first->key, $user); }), 'revoke() goes through');
$left = (new MultiUserEncryptionWrapping(array('credential_id' => (int)$first->key)))->count_all();
check($left === 0, 'its wrappings went with it, on the account vault and the root', 'left=' . $left);

section('The last way into the root is still kept');
check($refused(function () use ($service, $second, $user) { $service->revoke((int)$second->key, $user); }),
	'the last passkey with 2 codes left is refused');
check($refused(function () use ($content_id, $second) { VaultUnlock::assertWrappingDeleteSafe($content_id, (int)$second->key); }),
	'and the content vault itself says so, through the root');
$leave_codes(3);
check(!$refused(function () use ($content_id, $second) { VaultUnlock::assertWrappingDeleteSafe($content_id, (int)$second->key); }),
	'3 unused codes on the root are enough for the content vault');

section('The root wrapping is the content vault\'s only way in');
$root_row = vault_live_wrappings($content_id)[0];
check($refused(function () use ($content_id, $root_row) { VaultUnlock::assertWrappingDeleteSafe($content_id, null, (int)$root_row->key); }),
	'removing it is refused');
$root_row->set('uew_key_generation', 7);
$root_row->save();
check($refused(function () use ($content_id) { VaultUnlock::assertWrappingDeleteSafe($content_id); }),
	'a root wrapping for a key not in use opens nothing, so it does not count');
check(in_array('drive', $listed(), true), 'and that content vault is listed as at risk');
$root_row->set('uew_key_generation', 1);
$root_row->save();

section('A passkey that opens nothing here can always go');
$leave_codes(0);
$signin_only = vault_fixture_passkey($user_id, 'Sign-in only');
check(!$refused(function () use ($service, $signin_only, $user) { $service->revoke((int)$signin_only->key, $user); }),
	'with no codes left, a passkey the vaults never knew is removed');
check($refused(function () use ($service, $second, $user) { $service->revoke((int)$second->key, $user); }),
	'the one that opens them is still refused');

section('A passkey of the content vault\'s own, over a root that is running out');
$own = vault_fixture_passkey($user_id, 'Opens only the drive');
$own_row = UserEncryptionWrapping::reserve($content_id, UserEncryptionWrapping::TYPE_PASSKEY, (int)$own->key, 'Opens only the drive');
$own_row->storeWrapped('STAND_IN_' . bin2hex(random_bytes(16)));
$root_key = null;
foreach (vault_live_wrappings((int)$root->key) as $w) {
	if ((int)$w->get('uew_pkc_passkey_credential_id') === (int)$second->key) { $root_key = $w; }
}
$root_key->soft_delete();
check($refused(function () use ($content_id, $own) { VaultUnlock::assertWrappingDeleteSafe($content_id, (int)$own->key); }),
	'refused: the root has no passkey and no codes, so this one may be the last way in');
$leave_codes(3);
check(!$refused(function () use ($content_id, $own) { VaultUnlock::assertWrappingDeleteSafe($content_id, (int)$own->key); }),
	'allowed once 3 codes open the root');
$own_row->soft_delete();
UserEncryptionWrapping::reserve((int)$root->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$second->key, 'Second key')
	->storeWrapped('STAND_IN_' . bin2hex(random_bytes(16)));

section('Which passkeys a reset of them all must leave');
$other = $enroll('Third key');
$leave_codes(2);
$keep = VaultUnlock::passkeysToKeep($user_id);
sort($keep);
$both = array((int)$second->key, (int)$other->key);
sort($both);
check($keep === $both, 'with 2 codes left, every one that opens the root or the account vault, and not the others', json_encode($keep));
$leave_codes(3);
check(VaultUnlock::passkeysToKeep($user_id) === array(), 'with 3, none');

section('Deactivating a passkey takes it off every vault it opens');
require_once(PathHelper::getIncludePath('logic/vault_passkey_deactivate_logic.php'));
harness_set_setting_mem('passkeys_enabled', '1');
if (vault_ensure_session()) {
	$session = SessionControl::get_instance();
	$session->store_session_variables($user);
	$session->stamp_second_factor();
	$r = vault_passkey_deactivate_logic(array('credential_id' => (int)$other->key));
	$left = (new MultiUserEncryptionWrapping(array('credential_id' => (int)$other->key)))->count_all();
	check(!empty($r->data['deactivated']) && $left === 0, 'the root too, or it would still open the end-to-end content',
		'left=' . $left . ' ' . json_encode(array($r->error, $r->data)));

	// A passkey added while the root was shut opens the account vault only.
	$half = vault_fixture_passkey($user_id, 'Account vault only');
	UserEncryptionWrapping::reserve((int)$account->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$half->key, 'Account vault only')
		->storeWrapped('STAND_IN_' . bin2hex(random_bytes(16)));
	$leave_codes(2);
	$r = vault_passkey_deactivate_logic(array('credential_id' => (int)$second->key));
	check(strpos((string)$r->error, 'Unlock your vault once with one of them') !== false,
		'the last one the root knows is refused, and the person is told what the other one lacks', (string)$r->error);
	(new MultiUserEncryptionWrapping(array('credential_id' => (int)$half->key)))->first()->soft_delete();
	$r = vault_passkey_deactivate_logic(array('credential_id' => (int)$second->key));
	check(strpos((string)$r->error, 'activate another passkey') !== false, 'with no other passkey at all, it says to activate one', (string)$r->error);

	// The same when only the root is short of codes: nobody is sent to a passkey they do not have.
	DbConnector::get_instance()->get_db_link()->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = (uew_code_index >= 5)
		WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL")
		->execute(array((int)$account->key));
	$why = (string)VaultUnlock::passkeyFloorRefusal($user_id, (int)$second->key, 'Revoking');
	check(strpos($why, 'activate another passkey') !== false && strpos($why, 'your other passkeys') === false,
		'and so it does when the account vault has codes enough and the root has not', $why);

	section('One passkey asked for the root alone');
	require_once(PathHelper::getIncludePath('logic/vault_client_prf_options_logic.php'));
	$asked = function (string $credential) use ($second): array {
		$r = vault_client_prf_options_logic(
			array('scope' => VaultScopes::ROOT_SCOPE) + ($credential === '' ? array() : array('credential' => $credential)));
		return array((string)$r->error, array_map(function ($c) { return $c['id']; }, $r->data['options']['allowCredentials'] ?? array()));
	};
	$half = vault_fixture_passkey($user_id, 'Not known to the root');
	$half_id = (string)$half->get('pkc_credential_id');
	list($error, $ids) = $asked('');
	check($error === '' && $ids === array((string)$second->get('pkc_credential_id')), 'unnamed, the root asks the passkeys it knows', $error . json_encode($ids));
	list($error, $ids) = $asked($half_id);
	check($error === '' && $ids === array($half_id), 'named, a passkey the root is about to learn is the only one asked', $error . json_encode($ids));
	$other = make_user('PrfOther' . $suffix);
	$theirs = vault_fixture_passkey((int)$other->key, 'Theirs');
	list($error, $ids) = $asked((string)$theirs->get('pkc_credential_id'));
	check($error === 'That passkey is not enrolled on your account.' && $ids === array(), "another account's passkey is refused", $error);
}

section('Who the at-risk list names');
$leave_codes(1);
check($listed() === array('root', 'user'), 'low codes name the account vault and the root, never the content vault', implode(',', $listed()));

section('The admin user page counts each code once');
$leave_codes(9);
$facts = admin_user_security_facts($user, SessionControl::get_instance());
check($facts['unused_recovery_codes'] === 9, '9 codes left read as 9, not once per vault', 'got ' . $facts['unused_recovery_codes']);

harness_finish();
?>
