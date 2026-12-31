<?php
/** @joinery-test
 * name: vault_unfinished_rotation
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/VaultCeremonies.php, public_html/includes/VaultUnlock.php, public_html/data/user_encryption_wrappings_class.php, public_html/logic/vault_regenerate_codes_logic.php, public_html/logic/vault_passphrase_enroll_logic.php]
 */
/**
 * A vault key change and another change at the same moment, and what holds while
 * a key change is unfinished: a new way in is made for the key as it stands, the
 * two wait for each other, the last way into the new key stays, a code from
 * before the change is not used up as a confirmation, and a window on the
 * retired key ends with it.
 *
 * Run: php tests/run.php db --filter=vault_unfinished_rotation
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');

if (!extension_loaded('sodium')) {
	harness_skip('sodium extension unavailable');
	harness_finish();
}

vault_ensure_session();
$ceremonies = new VaultCeremonies();
$fx = vault_fixture_vault('Unfin', '', 5);
$user = $fx['user'];
$uid = (int)$user->key;
$vault_id = (int)$fx['vault']->key;
$first = $fx['passkey'];
$db = DbConnector::get_instance()->get_db_link();
$row = function () use ($vault_id): UserEncryptionVault { return new UserEncryptionVault($vault_id, TRUE); };

// The consumer whose re-seal can be made to fail, and which can look at the
// windows while it runs.
$fail = false;
$during = null;
VaultUnlock::onReseal(function (int $user_id, VaultKey $old_key) use (&$fail, &$during) {
	if ($during !== null) { $during($old_key); }
	if ($fail) { throw new RuntimeException('synthetic consumer failure'); }
});
$rotate = function () use ($ceremonies, $user, $row, $first, $fx): array {
	SealedEgressGuard::reset();
	$set = vault_fixture_code_set($fx['root_salt'], 10);
	$ceremonies->rotate($user, $row(), (int)$first->key, 'First', $fx['kek'], '', $set['set'],
		array('recovery' => vault_fixture_root_recovery($fx['root_salt'], $set, $fx['root_secret'])), false);
	return array_values($set['codes']);
};
$kek_of = function (string $code) use ($fx): string { return VaultUnlockerKdf::codeKekAccount($code, $fx['root_salt']); };
$unlocker = function (string $code) use ($fx): array { return array('code_kek' => vault_fixture_code_kek($code, $fx['root_salt'])); };

// ---------------------------------------------------------------------------
section('A new way in is made for the key as it stands');

$stale = $row();
$codes = $rotate();
check((int)$stale->get('uev_key_generation') === 1 && (int)$row()->get('uev_key_generation') === 2, 'the key changed after a page read the vault');
$second = vault_fixture_passkey($uid, 'Second');
$second_kek = random_bytes(32);
$added = $ceremonies->enrol($user, $unlocker($codes[0]), 'add it', function (UserEncryptionVault $vault) use ($ceremonies, $user, $second, $second_kek, $unlocker, $codes) {
	return $ceremonies->addPasskey($user, $vault, $second, $second_kek, $unlocker($codes[0]));
});
check((int)$added->get('uew_key_generation') === 2, 'the passkey is stored for the new key');
$key = VaultUnlock::openKey($uid, (new UserEncryptionWrapping((int)$added->key, TRUE))->unlocker($second_kek))['key'];
check($key->publicKey() === (string)$row()->get('uev_public_key'), 'and opens it');

$before = count(vault_live_wrappings($vault_id));
$threw = '';
try {
	$ceremonies->enrol($user, null, 'x', function (UserEncryptionVault $vault) {
		UserEncryptionWrapping::reserve((int)$vault->key, UserEncryptionWrapping::TYPE_PASSPHRASE);
		throw new VaultCeremonyException('refused');
	});
} catch (VaultCeremonyException $e) { $threw = $e->getMessage(); }
$left = (int)$db->query('SELECT count(*) FROM uew_user_encryption_wrappings WHERE uew_uev_user_encryption_vault_id = ' . $vault_id
	. " AND uew_wrapped_secret_key = '' AND uew_delete_time IS NULL")->fetchColumn();
check($threw === 'refused' && $left === 0 && count(vault_live_wrappings($vault_id)) === $before, 'a refusal leaves nothing behind');

// ---------------------------------------------------------------------------
section('A key change and an enrolment wait for each other');

$s = Globalvars::get_instance();
$beside = new PDO('pgsql:host=localhost port=5432 dbname=' . $db->query('SELECT current_database()')->fetchColumn(),
	$s->get_setting('dbusername'), $s->get_setting('dbpassword'), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$beside->beginTransaction();
$beside->prepare('SELECT pg_advisory_xact_lock(hashtext(?), ?)')->execute(array('account_unlockers', $uid));
$db->exec("SET lock_timeout = '300ms'");
$waited = '';
$ran = false;
try { $ceremonies->enrol($user, null, 'x', function () use (&$ran) { $ran = true; }); } catch (Throwable $e) { $waited = $e->getMessage(); }
check(strpos($waited, 'lock timeout') !== false && !$ran, 'an enrolment waits', $waited);
$refused = '';
try { $rotate(); } catch (VaultCeremonyException $e) { $refused = $e->getMessage(); }
check(strpos($refused, 'nothing was changed') !== false && (int)$row()->get('uev_key_generation') === 2, 'so does a key change', $refused);
$db->exec('SET lock_timeout = 0');
$beside->rollBack();
$beside = null;

$removed = vault_fixture_passkey($uid, 'Removed');
$own = $ceremonies->enrol($user, $unlocker($codes[1]), 'add it', function (UserEncryptionVault $vault) use ($ceremonies, $user, $removed, $unlocker, $codes) {
	return $ceremonies->addPasskey($user, $vault, $removed, str_repeat('k', 32), $unlocker($codes[1]));
});
check($own->key > 0, 'afterwards both go through');

// ---------------------------------------------------------------------------
section('While a key change is unfinished, the way into the new key stays');

$fail = true;
$new_codes = array();
$threw = '';
$set = vault_fixture_code_set($fx['root_salt'], 10);
SealedEgressGuard::reset();
try {
	$ceremonies->rotate($user, $row(), (int)$first->key, 'First', $fx['kek'], '', $set['set'],
		array('recovery' => vault_fixture_root_recovery($fx['root_salt'], $set, $fx['root_secret'])), false);
} catch (VaultCeremonyException $e) { $threw = $e->getMessage(); }
$new_codes = array_values($set['codes']);
$gens = UserEncryptionWrapping::liveGenerations($vault_id);
sort($gens);
check($gens === array(2, 3), 'the change stopped half way: two keys are live', $threw);

VaultUnlock::registerRevocationHooks();
$why = VaultUnlock::passkeyFloorRefusal($uid, (int)$first->key, 'Revoking');
check($why !== null && strpos($why, 'has not finished') !== false, 'the only passkey on the new key stays, though others open the old one', (string)$why);
check(in_array((int)$first->key, VaultUnlock::passkeysToKeep($uid), true), 'a reset of every passkey leaves it too');
check(VaultUnlock::passkeyFloorRefusal($uid, (int)$second->key, 'Revoking') === null, 'one that opens only the old key may go');

$codes_left = VaultCeremonies::codesLeft($user);
$threw = '';
try { $ceremonies->confirmWithRecoveryKek($user, $row(), $kek_of($codes[2])); } catch (VaultCeremonyException $e) { $threw = $e->getMessage(); }
$unused_old = count(array_filter(vault_live_wrappings($vault_id), function ($w) {
	return $w->get('uew_unlocker_type') === 'recovery' && (int)$w->get('uew_key_generation') === 2 && !$w->get('uew_is_used');
}));
check($threw === VaultCeremonies::OLDER_CODE_WORDS && $unused_old === 8, 'a code from before the change confirms nothing and is not used up', $threw . ' ' . $unused_old);
check($codes_left === 10 && $ceremonies->confirmWithRecoveryKek($user, $row(), $kek_of($new_codes[0])) === 9, 'a newer one confirms');
check(VaultUnlock::passkeyFloorRefusal($uid, (int)$first->key, 'Revoking') === null,
	'a new code that was used shows they were saved: a lost passkey can then be removed');

// ---------------------------------------------------------------------------
section('A window on the retired key ends when the change finishes');

$fail = false;
$old_window = 'vault:phone:' . $uid . ':user';
$new_window = 'vault:tablet:' . $uid . ':user';
$other = 'vault:phone:' . ($uid + 1) . ':user';
$current = (string)$row()->get('uev_public_key');
$during = function (VaultKey $old_key) use ($old_window, $new_window, $other, $fx, $vault_id, $uid, $first) {
	// Opened while the re-seal runs: one with something that opens only the old key.
	vault_store_put($old_window, $old_key->slotValue());
	vault_store_put($other, $old_key->slotValue());
	foreach (vault_live_wrappings($vault_id) as $w) {
		if ((int)$w->get('uew_pkc_passkey_credential_id') === (int)$first->key && (int)$w->get('uew_key_generation') === 3) {
			vault_store_put($new_window, VaultUnlock::openKey($uid, $w->unlocker($fx['kek']))['key']->slotValue());
		}
	}
};
$rotate();
$during = null;
check(UserEncryptionWrapping::liveGenerations($vault_id) === array(3) && (string)$row()->get('uev_public_key') === $current, 'the change is finished');
check(vault_store_get($old_window) === null, 'the window on the old key ended');
check(vault_store_get($new_window) !== null, 'one on the new key stays open');
check(vault_store_get($other) !== null, 'and nobody else\'s is touched');
vault_store_delete($new_window);
vault_store_delete($other);

harness_finish();
