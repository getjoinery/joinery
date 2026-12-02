<?php
/** @joinery-test
 * name: fortress_anchor_vault
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressAnchor.php, public_html/includes/FortressAnchorStore.php, public_html/includes/FortressAnchorRows.php, public_html/includes/SystemBase.php, public_html/data/user_encryption_vaults_class.php, public_html/includes/VaultClientCustody.php]
 */
/**
 * The Fortress anchor on vault rows, against the test database
 * (specs/fortress_new_material_anchors.md, WP2).
 *
 * Pins: a vault saved through the model carries a seal that checks; a key
 * planted by SQL fails the check and is recorded as a security event; an
 * honest save of that row reports the hand edit before it seals over it; a
 * rotation write retires the old seal once its transaction commits, so the old
 * row put back is refused; a re-seal that rolls back retires nothing; and with
 * a store that cannot be written, a vault still saves and still answers its
 * key (the log-only release never breaks a request).
 *
 * Runs against a scratch store; the test database's own store is not touched.
 *
 * Run: php tests/run.php test-db --filter=fortress_anchor_vault
 *
 * @version 1.3 - an override of save() still seals: the anchor lives in SystemBase (reviewer2 L13)
 * @version 1.2 - a savepoint rolled back under a committed transaction (reviewer2 M1)
 * @version 1.1 - reviewer2 M2, M4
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

$scratch = harness_scratch_dir('fortress_anchor_vault');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
if (FortressAnchor::key() === null) {
	FortressAnchor::useKeyForTest(random_bytes(32));
}
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
});
FortressAnchor::markMigrated('vault');
$db = DbConnector::get_instance()->get_db_link();

function fav_row(int $id): array {
	return FortressAnchorRows::row('vault', $id);
}

function fav_new_vault(int $user_id, string $scope): UserEncryptionVault {
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_scope', $scope);
	$vault->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$vault->set('uev_public_key', base64_encode(random_bytes(32)));
	$vault->set('uev_salt', base64_encode(random_bytes(16)));
	$vault->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($vault) {
		$vault->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);
	return $vault;
}

function fav_failures(int $user_id): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_usr_user_id = ?");
	$q->execute(array($user_id));
	return (int)$q->fetchColumn();
}

try {
	$user = make_user('AnchorVault');
	$uid = (int)$user->key;

	section('A model save seals the row');

	$vault = fav_new_vault($uid, 'drive');
	$row = fav_row((int)$vault->key);
	check((string)$row['uev_anchor_seal'] !== '' && (int)$row['uev_anchor_counter'] === 1,
		'a new vault row carries a seal, counter 1');
	check(FortressAnchorRows::verifyStored('vault', (int)$vault->key) === FortressAnchor::OK, 'and it checks');
	$loaded = new UserEncryptionVault((int)$vault->key, TRUE);
	check($loaded->sealingPublicKey() === (string)$vault->get('uev_public_key'), 'sealingPublicKey() answers the key');
	check(fav_failures($uid) === 0, 'no security event for an honest row');

	section('A key planted by SQL');

	$honest_key = (string)$vault->get('uev_public_key');
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
		->execute(array(base64_encode(random_bytes(32)), (int)$vault->key));
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	check(FortressAnchorRows::verifyStored('vault', (int)$vault->key) === FortressAnchor::MISMATCH,
		'the planted key fails the check');
	check(fav_failures($uid) === 1, 'and is recorded as a security event');
	FortressAnchorRows::verifyStored('vault', (int)$vault->key);
	check(fav_failures($uid) === 1, 'once per row per request, not on every check');
	// A save of another sealed row in the same request must not reset that (reviewer2 M4).
	$other = fav_new_vault($uid, 'mail');
	FortressAnchorRows::verifyStored('vault', (int)$vault->key);
	check(fav_failures($uid) === 1, 'a save of another row does not make the bad row report again');
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$other->key);

	// An honest save of the edited row: the hand edit is reported first.
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	$edited = new UserEncryptionVault((int)$vault->key, TRUE);
	$edited->set('uev_kdf_params', '{"t":1}');
	SealedEgressGuard::isolate(function () use ($edited) {
		$edited->save();
	});
	check(fav_failures($uid) === 2, 'an honest save of a hand-edited row reports the edit before it writes');
	// Log-only: the save goes on and re-seals (the refusing release trusts rows as they stand that day).
	check(FortressAnchorRows::verifyStored('vault', (int)$vault->key) === FortressAnchor::OK,
		'(log-only) the save then re-seals the row as it stands');
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
		->execute(array($honest_key, (int)$vault->key));
	FortressAnchorRows::reseal('vault', (int)$vault->key);
	FortressAnchorRows::afterCommit();

	section('A rotation write retires the old seal at its commit');

	$before = fav_row((int)$vault->key);
	FortressAnchorRows::write('vault', (int)$vault->key, function () use ($db, $vault) {
		$db->prepare('UPDATE uev_user_encryption_vaults SET uev_pending_public_key = ?, uev_pending_key_generation = 2
			WHERE uev_user_encryption_vault_id = ?')->execute(array(base64_encode(random_bytes(32)), (int)$vault->key));
	});
	check(FortressAnchor::store()->isRetired((string)$before['uev_anchor_seal']),
		'right after the commit, the old seal is retired');
	check(FortressAnchorRows::verifyStored('vault', (int)$vault->key) === FortressAnchor::OK, 'the new row checks');

	// The old row put back, seal, counter and all.
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_pending_public_key = NULL, uev_pending_key_generation = NULL,
		uev_anchor_seal = ?, uev_anchor_counter = ? WHERE uev_user_encryption_vault_id = ?')
		->execute(array($before['uev_anchor_seal'], $before['uev_anchor_counter'], (int)$vault->key));
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	check(FortressAnchorRows::verifyStored('vault', (int)$vault->key) === FortressAnchor::RETIRED,
		'the old row put back is refused as retired');

	section('What PostgreSQL cannot answer leaves the entry');

	check(FortressAnchor::xidStatus('999999999999999') === 'in progress',
		'a transaction id PostgreSQL refuses is "cannot tell", never "committed" (reviewer2 M2)');

	section('A re-seal that rolls back retires nothing');

	$v2 = fav_new_vault($uid, 'drive_two');
	$sealed = fav_row((int)$v2->key);
	$db->beginTransaction();
	FortressAnchorRows::reseal('vault', (int)$v2->key);
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	// A check inside the writer's own transaction sees the new seal: it must retire nothing.
	check(FortressAnchorRows::verifyStored('vault', (int)$v2->key) === FortressAnchor::OK,
		'inside the open transaction the new seal checks');
	check(!FortressAnchor::store()->isRetired((string)$sealed['uev_anchor_seal']),
		'and the old seal is not retired while the transaction is open');
	$db->rollBack();
	FortressAnchor::settleNow();
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	check(!FortressAnchor::store()->isRetired((string)$sealed['uev_anchor_seal'])
		&& FortressAnchorRows::verifyStored('vault', (int)$v2->key) === FortressAnchor::OK,
		'after the rollback the old seal is still good');

	section('A rollback to a savepoint drops its entries, though the outer transaction commits (M1)');

	$v4 = fav_new_vault($uid, 'sp_scope');
	$sealed4 = (string)fav_row((int)$v4->key)['uev_anchor_seal'];
	$db->beginTransaction();
	try {
		DbConnector::savepoint('anchor_test', function () use ($v4) {
			$v4->set('uev_kdf_params', '{"t":9}');
			SealedEgressGuard::isolate(function () use ($v4) {
				$v4->save();
			});
			throw new RuntimeException('take it back');
		});
	} catch (RuntimeException $e) {
		// expected: the savepoint took the save back
	}
	$db->commit();
	FortressAnchor::settleNow();
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	check((string)fav_row((int)$v4->key)['uev_anchor_seal'] === $sealed4, '(setup) the row is back on its old seal');
	check(!FortressAnchor::store()->isRetired($sealed4)
		&& FortressAnchorRows::verifyStored('vault', (int)$v4->key) === FortressAnchor::OK,
		'the old seal still checks after the outer commit');

	section('A model whose own save() overrides the base still seals (reviewer2 L13)');

	// The seal lives in SystemBase::save(), which every override ends in.
	$sub = new class(NULL) extends UserEncryptionVault {
		public $own_save_ran = false;
		function save($debug = false) {
			$this->own_save_ran = true;
			return parent::save($debug);
		}
	};
	$sub->set('uev_usr_user_id', $uid);
	$sub->set('uev_scope', 'override_scope');
	$sub->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$sub->set('uev_public_key', base64_encode(random_bytes(32)));
	$sub->set('uev_salt', base64_encode(random_bytes(16)));
	$sub->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($sub) {
		$sub->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$sub->key);
	check($sub->own_save_ran && (string)fav_row((int)$sub->key)['uev_anchor_seal'] !== ''
		&& FortressAnchorRows::verifyStored('vault', (int)$sub->key) === FortressAnchor::OK,
		'a save() override that calls parent::save() seals the row');
	$sub_seal = (string)fav_row((int)$sub->key)['uev_anchor_seal'];
	$sub->permanent_delete();
	FortressAnchor::settleNow();
	check(FortressAnchor::store()->isRetired($sub_seal), 'and its permanent delete retires the last seal');

	section('A store that cannot be written never breaks a request (log-only)');

	// A folder the store cannot be created in: every store call throws.
	$ro_dir = $scratch . '/readonly';
	mkdir($ro_dir);
	chmod($ro_dir, 0555);
	harness_defer(function () use ($ro_dir) {
		@chmod($ro_dir, 0755);
	});
	FortressAnchorStore::useForTest($ro_dir . '/sub/anchor.sqlite');
	$store_threw = false;
	try {
		FortressAnchor::store();
	} catch (\Throwable $e) {
		$store_threw = true;
	}
	check($store_threw, '(setup) the store cannot be opened');
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	$broken = null;
	try {
		$v3 = fav_new_vault($uid, 'root');
		$v3->set('uev_kdf_params', '{"t":2}');
		SealedEgressGuard::isolate(function () use ($v3) {
			$v3->save();
		});
		$loaded3 = new UserEncryptionVault((int)$v3->key, TRUE);
		$key3 = $loaded3->sealingPublicKey();
	} catch (\Throwable $e) {
		$broken = $e->getMessage();
	}
	check($broken === null, 'a vault saves twice and answers its key with an unwritable store', (string)$broken);
	FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
} catch (\Throwable $e) {
	check(false, 'suite ran', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
