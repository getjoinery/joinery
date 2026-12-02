<?php
/** @joinery-test
 * name: fortress_anchor_drive
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressAnchorRows.php, public_html/includes/SystemBase.php, public_html/data/user_encryption_vaults_class.php, public_html/data/folders_class.php, public_html/data/file_access_grants_class.php, public_html/includes/DriveHelper.php, public_html/includes/DriveFolderLevel.php, public_html/includes/FortressAnchor.php, public_html/includes/FortressAnchorStore.php]
 */
/**
 * The Fortress anchor on Drive folders, against the test database
 * (specs/fortress_new_material_anchors.md, WP3).
 *
 * Pins: every folder saved through the model is sealed, whatever its level;
 * a name, level or owner changed by SQL fails; a Fortress folder's reader
 * list is what the app's grants give it (log-only: an app write is an
 * approval), so a grant through the app, a grant on a folder above, and a
 * move under a shared folder all keep the list and the seal good, while a
 * grant or a parent pointer written by SQL gives a reader the list lacks,
 * which is reported; a reader's first Drive vault re-seals the folder; the
 * level flip's raw write re-seals every folder it changes, and the flipped
 * copy in memory still checks.
 *
 * Runs against a scratch store; the test database's own store is not touched.
 *
 * Run: php tests/run.php test-db --filter=fortress_anchor_drive
 *
 * @version 1.5 - fad_events() counts one outcome when asked: an unproven rename is its own event (FortressGate)
 * @version 1.4 - reviewer2 R1-R4, R7, R8
 * @version 1.3 - drain-owed marks (D3)
 * @version 1.2 - deletes that skip the models (D5)
 * @version 1.1 - Fortress files
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
if (!class_exists('SQLite3')) {
	harness_skip('the sqlite3 extension is not loaded');
	harness_finish();
}
harness_test_mode();

$scratch = harness_scratch_dir('fortress_anchor_drive');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
if (FortressAnchor::key() === null) {
	FortressAnchor::useKeyForTest(random_bytes(32));
}
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
});
FortressAnchor::markMigrated('folder');
FortressAnchor::markMigrated('file');
$made_files = array();
harness_defer(function () use (&$made_files) {
	foreach ($made_files as $fid) {
		$f = new File((int)$fid, true);
		if ($f->key) {
			$f->permanent_delete();
		}
	}
});
$db = DbConnector::get_instance()->get_db_link();

function fad_fresh(): void {
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
}

function fad_check(int $id): string {
	fad_fresh();
	return FortressAnchorRows::verifyStored('folder', $id);
}

function fad_sql(string $sql, array $args): void {
	DbConnector::get_instance()->get_db_link()->prepare($sql)->execute($args);
}

function fad_folder(int $owner, string $name, ?int $parent, string $level): Folder {
	$f = new Folder(NULL);
	$f->set('fol_usr_user_id', $owner);
	$f->set('fol_name', $name);
	$f->set('fol_parent_folder_id', $parent);
	$f->set('fol_protection_level', $level);
	$f->save();
	harness_register_row('fol_folders', 'fol_folder_id', (int)$f->key);
	return $f;
}

function fad_list(int $id): array {
	$ids = FortressAnchorRows::listedReaders(FortressAnchorRows::row('folder', $id)['fol_fortress_readers'] ?? null);
	sort($ids);
	return $ids;
}

/** Failed checks on a folder, optionally of one outcome only. */
function fad_events(int $folder_id, string $outcome = ''): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_note LIKE ?");
	$q->execute(array('fact=folder row=' . $folder_id . ' outcome=' . ($outcome === '' ? '' : $outcome . ' ') . '%'));
	return (int)$q->fetchColumn();
}

function fad_drive_vault(int $user_id): UserEncryptionVault {
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_scope', 'drive');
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

function fad_file(int $owner, int $folder_id, string $level): File {
	global $made_files;
	$f = File::createFromBytes('fad-' . bin2hex(random_bytes(8)), 'fad-' . bin2hex(random_bytes(3)),
		'application/octet-stream', $owner, array(
			'fil_private' => true,
			'fil_source' => File::SOURCE_DRIVE,
			'fil_protection_level' => $level,
		));
	$made_files[] = (int)$f->key;
	$f->set('fil_fol_folder_id', $folder_id);
	$f->save();
	return new File((int)$f->key, true);
}

function fad_fcheck(int $id): string {
	fad_fresh();
	return FortressAnchorRows::verifyStored('file', $id);
}

function fad_file_events(int $file_id): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_note LIKE ?");
	$q->execute(array('fact=file row=' . $file_id . ' %'));
	return (int)$q->fetchColumn();
}

function fad_grant(int $folder_id, int $user_id, int $by): void {
	FileAccessGrant::sync_for_entity('folder', $folder_id, array($user_id => 'viewer'), $by);
}

try {
	$owner = make_user('AnchorDriveOwner');
	$oid = (int)$owner->key;
	$reader = make_user('AnchorDriveReader');
	$rid = (int)$reader->key;
	$other = make_user('AnchorDriveOther');
	$xid = (int)$other->key;
	$tag = bin2hex(random_bytes(3));

	section('Every folder is sealed, whatever its level');

	$plain = fad_folder($oid, 'plain-' . $tag, null, 'standard');
	check(fad_check((int)$plain->key) === FortressAnchor::OK, 'a Standard folder checks');
	check(FortressAnchorRows::row('folder', (int)$plain->key)['fol_fortress_readers'] === null,
		'and carries no reader list');
	fad_sql('UPDATE fol_folders SET fol_name = ? WHERE fol_folder_id = ?', array('renamed-' . $tag, (int)$plain->key));
	check(fad_check((int)$plain->key) === FortressAnchor::MISMATCH, 'a name changed by SQL fails');
	fad_sql('UPDATE fol_folders SET fol_name = ? WHERE fol_folder_id = ?', array('plain-' . $tag, (int)$plain->key));

	$vault = fad_folder($oid, 'vault-' . $tag, null, 'fortress');
	$vid = (int)$vault->key;
	check(fad_check($vid) === FortressAnchor::OK && fad_list($vid) === array($oid),
		'a new Fortress folder checks, its list its owner alone');
	fad_sql('UPDATE fol_folders SET fol_protection_level = ? WHERE fol_folder_id = ?', array('standard', $vid));
	check(fad_check($vid) === FortressAnchor::MISMATCH, 'a Fortress folder lowered by SQL fails');
	fad_sql('UPDATE fol_folders SET fol_protection_level = ? WHERE fol_folder_id = ?', array('fortress', $vid));
	fad_sql('UPDATE fol_folders SET fol_usr_user_id = ? WHERE fol_folder_id = ?', array($xid, $vid));
	check(fad_check($vid) === FortressAnchor::MISMATCH, 'an owner changed by SQL fails');
	fad_sql('UPDATE fol_folders SET fol_usr_user_id = ? WHERE fol_folder_id = ?', array($oid, $vid));
	check(fad_check($vid) === FortressAnchor::OK, '(setup) put back, it checks');

	section('Readers the app gives are listed');

	fad_grant($vid, $rid, $oid);
	check(fad_list($vid) === array_values(array_filter(array($oid, $rid))) || fad_list($vid) === array(min($oid, $rid), max($oid, $rid)),
		'a grant through the app puts the reader on the list');
	check(fad_check($vid) === FortressAnchor::OK, 'and the folder checks');
	fad_fresh();
	$n = fad_events($vid);
	DriveHelper::reader_user_ids_for_folder(DriveHelper::load_folder($vid));
	check(fad_events($vid) === $n, 'the readers answer reports nothing');

	$top = fad_folder($oid, 'top-' . $tag, null, 'standard');
	$inner = fad_folder($oid, 'inner-' . $tag, (int)$top->key, 'fortress');
	fad_grant((int)$top->key, $xid, $oid);
	check(in_array($xid, fad_list((int)$inner->key), true) && fad_check((int)$inner->key) === FortressAnchor::OK,
		'a grant on a folder above reaches the Fortress folder below, listed and sealed');

	$shared = fad_folder($oid, 'shared-' . $tag, null, 'standard');
	fad_grant((int)$shared->key, $rid, $oid);
	$mover = fad_folder($oid, 'mover-' . $tag, null, 'standard');
	$deep = fad_folder($oid, 'deep-' . $tag, (int)$mover->key, 'fortress');
	check(!in_array($rid, fad_list((int)$deep->key), true), '(setup) before the move the reader is not listed');
	$mover = new Folder((int)$mover->key, TRUE);
	$mover->set('fol_parent_folder_id', (int)$shared->key);
	$mover->save();
	check(in_array($rid, fad_list((int)$deep->key), true) && fad_check((int)$deep->key) === FortressAnchor::OK,
		'a move under a shared folder re-lists and re-seals the Fortress folder below');

	section('Readers who arrive outside the app are reported');

	fad_sql('INSERT INTO fga_file_access_grants (fga_entity_type, fga_entity_id, fga_usr_user_id, fga_role, fga_granted_by_user_id)
		VALUES (?, ?, ?, ?, ?)', array('folder', $vid, $xid, 'viewer', $oid));
	fad_fresh();
	$n = fad_events($vid);
	DriveHelper::reader_user_ids_for_folder(DriveHelper::load_folder($vid));
	check(fad_events($vid) === $n + 1, 'a grant written by SQL gives a reader the list lacks, reported');
	check(fad_check($vid) === FortressAnchor::OK, '(the seal itself still checks: the list was not touched)');
	fad_sql('DELETE FROM fga_file_access_grants WHERE fga_entity_type = ? AND fga_entity_id = ? AND fga_usr_user_id = ?',
		array('folder', $vid, $xid));

	$loose = fad_folder($oid, 'loose-' . $tag, null, 'fortress');
	fad_sql('UPDATE fol_folders SET fol_parent_folder_id = ? WHERE fol_folder_id = ?', array((int)$shared->key, (int)$loose->key));
	fad_fresh();
	$n = fad_events((int)$loose->key);
	DriveHelper::reader_user_ids_for_folder(DriveHelper::load_folder((int)$loose->key));
	check(fad_events((int)$loose->key) === $n + 1, 'a parent pointer written by SQL into a shared folder is reported');
	fad_sql('UPDATE fol_folders SET fol_parent_folder_id = NULL WHERE fol_folder_id = ?', array((int)$loose->key));

	section('A reader\'s first Drive vault re-seals the folders that list them');

	fad_drive_vault($rid);
	check(fad_check($vid) === FortressAnchor::OK, 'the folder checks against the reader\'s new key');
	$drive_key = FortressAnchorRows::row('vault', (int)UserEncryptionVault::loadForUser($rid, 'drive')->key);
	fad_sql('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?',
		array(base64_encode(random_bytes(32)), (int)$drive_key['uev_user_encryption_vault_id']));
	check(fad_check($vid) === FortressAnchor::MISMATCH, 'a reader key planted by SQL fails the folder');
	fad_sql('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?',
		array($drive_key['uev_public_key'], (int)$drive_key['uev_user_encryption_vault_id']));

	section('The level flip re-seals what it writes');

	$tree = fad_folder($oid, 'tree-' . $tag, null, 'standard');
	$leaf = fad_folder($oid, 'leaf-' . $tag, (int)$tree->key, 'standard');
	$held = DriveHelper::load_folder((int)$tree->key);
	(new DriveFolderLevel($held, $oid))->flip('private');
	check(fad_check((int)$tree->key) === FortressAnchor::OK && fad_check((int)$leaf->key) === FortressAnchor::OK,
		'both folders of the flipped tree check');
	fad_fresh();
	$n = fad_events((int)$tree->key);
	check(DriveHelper::folder_level($held) === 'private' && fad_events((int)$tree->key) === $n,
		'the flipped copy in memory reads Private and reports nothing');

	section('A copy loaded before the app re-sealed its row is not a hand edit');

	$stale = DriveHelper::load_folder($vid);
	fad_grant($vid, $xid, $oid);
	fad_fresh();
	$n = fad_events($vid);
	DriveHelper::folder_level($stale);
	check(fad_events($vid) === $n, 'checking the stale copy reports nothing');

	section('Fortress files');

	$plainfile = fad_file($oid, (int)$plain->key, 'standard');
	check(FortressAnchorRows::row('file', (int)$plainfile->key)['fil_anchor_seal'] === null
		&& fad_fcheck((int)$plainfile->key) === FortressAnchor::OK, 'a plain file carries no seal and checks');

	$ffile = fad_file($oid, $vid, 'fortress');
	$ffid = (int)$ffile->key;
	$frow = FortressAnchorRows::row('file', $ffid);
	check((string)$frow['fil_anchor_seal'] !== '' && fad_fcheck($ffid) === FortressAnchor::OK,
		'a Fortress file is sealed and checks');
	check(FortressAnchor::store()->hasFile($ffid), 'and is on the Fortress file set');
	check(FortressAnchorRows::listedReaders($frow['fil_fortress_readers']) === array(),
		'its own list is empty: its folder\'s list covers its readers');

	FileAccessGrant::sync_for_entity('file', $ffid, array($rid => 'viewer'), $oid);
	fad_fresh();
	$n = fad_file_events($ffid);
	DriveHelper::reader_user_ids_for_file(new File($ffid, true));
	check(fad_fcheck($ffid) === FortressAnchor::OK && fad_file_events($ffid) === $n,
		'a grant on the file through the app keeps it checking and reports nothing');

	$stranger = make_user('AnchorDriveStranger');
	fad_sql('INSERT INTO fga_file_access_grants (fga_entity_type, fga_entity_id, fga_usr_user_id, fga_role, fga_granted_by_user_id)
		VALUES (?, ?, ?, ?, ?)', array('file', $ffid, (int)$stranger->key, 'viewer', $oid));
	fad_fresh();
	$n = fad_file_events($ffid);
	DriveHelper::reader_user_ids_for_file(new File($ffid, true));
	check(fad_file_events($ffid) === $n + 1, 'a grant on the file written by SQL is reported');
	fad_sql('DELETE FROM fga_file_access_grants WHERE fga_entity_type = ? AND fga_entity_id = ? AND fga_usr_user_id = ?',
		array('file', $ffid, (int)$stranger->key));

	$sealed = FortressAnchorRows::row('file', $ffid);
	fad_sql('UPDATE fil_files SET fil_protection_level = ? WHERE fil_file_id = ?', array('standard', $ffid));
	check(fad_fcheck($ffid) === FortressAnchor::MISMATCH, 'a Fortress file lowered by SQL fails');
	fad_sql('UPDATE fil_files SET fil_anchor_seal = NULL WHERE fil_file_id = ?', array($ffid));
	check(fad_fcheck($ffid) === FortressAnchor::MISSING, 'lowered with its seal cleared, the file set still has it checked: missing');
	fad_fresh();
	$n = fad_file_events($ffid);
	(new File($ffid, true))->is_encrypted();
	check(fad_file_events($ffid) === $n + 1, 'and is_encrypted() reports it');
	fad_sql('UPDATE fil_files SET fil_protection_level = ?, fil_anchor_seal = ? WHERE fil_file_id = ?',
		array('fortress', $sealed['fil_anchor_seal'], $ffid));
	check(fad_fcheck($ffid) === FortressAnchor::OK, '(setup) put back, it checks');

	$moving = new File($ffid, true);
	$moving->set('fil_fol_folder_id', (int)$shared->key);
	$moving->save();
	$own = FortressAnchorRows::listedReaders(FortressAnchorRows::row('file', $ffid)['fil_fortress_readers']);
	check(in_array($rid, $own, true) && fad_fcheck($ffid) === FortressAnchor::OK,
		'moved into a plain shared folder, its own list carries the readers beyond its owner, and it checks');

	section('A folder\'s delete re-seals the Fortress file it orphans (D5)');

	$box = fad_folder($oid, 'box-' . $tag, null, 'fortress');
	$boxed = fad_file($oid, (int)$box->key, 'fortress');
	$box_seal = (string)FortressAnchorRows::row('folder', (int)$box->key)['fol_anchor_seal'];
	(new Folder((int)$box->key, TRUE))->permanent_delete();
	FortressAnchor::settleNow();
	$orphan = FortressAnchorRows::row('file', (int)$boxed->key);
	check($orphan !== null && $orphan['fil_fol_folder_id'] === null, '(setup) the file is left at the drive root');
	check(fad_fcheck((int)$boxed->key) === FortressAnchor::OK, 'and its seal names its new place: it checks');
	check(FortressAnchor::store()->isRetired($box_seal), 'the folder\'s last seal is retired');

	section('A user\'s delete retires their vault\'s seal');

	$leaver = make_user('AnchorDriveLeaver');
	$leaver_vault = fad_drive_vault((int)$leaver->key);
	$leaver_seal = (string)FortressAnchorRows::row('vault', (int)$leaver_vault->key)['uev_anchor_seal'];
	(new User((int)$leaver->key, TRUE))->permanent_delete();
	FortressAnchor::settleNow();
	check(FortressAnchorRows::row('vault', (int)$leaver_vault->key) === null && FortressAnchor::store()->isRetired($leaver_seal),
		'the vault went with its user, its last seal retired');
	$raw_user = make_user('AnchorDriveRaw');
	fad_drive_vault((int)$raw_user->key);
	$refused = false;
	try {
		fad_sql('DELETE FROM usr_users WHERE usr_user_id = ?', array((int)$raw_user->key));
	} catch (\PDOException $e) {
		$refused = true;
	}
	check($refused, 'a raw user delete that would drop a vault unseen is refused by the database');

	section('An unseal pass acts only where the app lowered (D3)');

	FortressAnchor::markDrainsMigrated();
	// A folder the app lowered: Private, then Standard through the flip.
	$lowered = fad_folder($oid, 'lowered-' . $tag, null, 'standard');
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	$scope->flip('private');
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	$scope->flip('standard');
	check(FortressAnchor::store()->hasDrain('folder', (int)$lowered->key), 'the lowering marked the drain it owes');
	$owed = fad_file($oid, (int)$lowered->key, 'private');
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	fad_fresh();
	$n = fad_events((int)$lowered->key);
	check(in_array((int)$owed->key, $scope->pending(10), true) && fad_events((int)$lowered->key) === $n,
		'its Private file is unsealed, nothing reported');

	// A folder that was never lowered, with a Private file moved in by hand.
	$never = fad_folder($oid, 'never-' . $tag, null, 'standard');
	$moved = fad_file($oid, (int)$lowered->key, 'private');
	fad_sql('UPDATE fil_files SET fil_fol_folder_id = ? WHERE fil_file_id = ?', array((int)$never->key, (int)$moved->key));
	fad_fresh();
	$n = fad_events((int)$never->key);
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$never->key), $oid);
	$scope->pending(10);
	check(fad_events((int)$never->key) === $n + 1, 'a Private file moved by hand into a folder never lowered is reported');
	fad_sql('UPDATE fil_files SET fil_protection_level = ? WHERE fil_file_id IN (?, ?)', array('standard', (int)$moved->key, (int)$owed->key));

	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	check($scope->pending(10) === array() && !FortressAnchor::store()->hasDrain('folder', (int)$lowered->key),
		'a pass that finds nothing left ends the drain');
	$scope->flip('private');
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	$scope->flip('standard');
	$scope = new DriveFolderLevel(DriveHelper::load_folder((int)$lowered->key), $oid);
	$scope->flip('private');
	check(!FortressAnchor::store()->hasDrain('folder', (int)$lowered->key), 'a raise ends the drain');

	section('reviewer2 R1: a failing copy answers from the stored row that passed');

	$r1 = fad_folder($oid, 'r1-' . $tag, null, 'standard');
	(new DriveFolderLevel(DriveHelper::load_folder((int)$r1->key), $oid))->flip('private');
	$honest = FortressAnchorRows::row('folder', (int)$r1->key);
	fad_sql('UPDATE fol_folders SET fol_protection_level = ?, fol_anchor_counter = ? WHERE fol_folder_id = ?',
		array('standard', max(0, (int)$honest['fol_anchor_counter'] - 1), (int)$r1->key));
	$copy = new Folder((int)$r1->key, TRUE);
	fad_sql('UPDATE fol_folders SET fol_protection_level = ?, fol_anchor_counter = ? WHERE fol_folder_id = ?',
		array($honest['fol_protection_level'], $honest['fol_anchor_counter'], (int)$r1->key));
	fad_fresh();
	check($copy->protection_level() === 'private', 'a copy loaded while the row was lowered by SQL answers the honest level');
	fad_sql('UPDATE fol_folders SET fol_protection_level = ? WHERE fol_folder_id = ?', array('standard', (int)$r1->key));
	$unsaved2 = new Folder((int)$r1->key, TRUE);
	fad_sql('UPDATE fol_folders SET fol_protection_level = ? WHERE fol_folder_id = ?', array($honest['fol_protection_level'], (int)$r1->key));
	$unsaved2->set('fol_name', 'r1-renamed-' . $tag);
	fad_fresh();
	check($unsaved2->protection_level() === 'private', 'and so does one holding an unsaved value');

	section('reviewer2 R2: a planted reader is reported before an app write absorbs it');

	$r2 = fad_folder($oid, 'r2-' . $tag, null, 'fortress');
	fad_sql('INSERT INTO fga_file_access_grants (fga_entity_type, fga_entity_id, fga_usr_user_id, fga_role, fga_granted_by_user_id)
		VALUES (?, ?, ?, ?, ?)', array('folder', (int)$r2->key, $xid, 'viewer', $oid));
	fad_fresh();
	$n = fad_events((int)$r2->key, FortressAnchor::UNLISTED_READER);
	$rename = new Folder((int)$r2->key, TRUE);
	$rename->set('fol_name', 'r2-renamed-' . $tag);
	$rename->save();
	check(fad_events((int)$r2->key, FortressAnchor::UNLISTED_READER) === $n + 1, 'the owner\'s rename reports the planted reader before sealing it in');

	section('reviewer2 R3: a list that is not JSON cannot abort a vault save');

	$r3 = fad_folder($oid, 'r3-' . $tag, null, 'fortress');
	fad_sql('UPDATE fol_folders SET fol_fortress_readers = ? WHERE fol_folder_id = ?', array('not json', (int)$r3->key));
	$bystander = make_user('AnchorDriveBystander');
	$broke = null;
	try {
		fad_drive_vault((int)$bystander->key);
	} catch (\Throwable $e) {
		$broke = $e->getMessage();
	}
	check($broke === null, 'another user\'s Drive vault still saves', (string)$broke);

	section('reviewer2 R4: a sealed write refused inside a caller\'s transaction retires nothing');

	$r4 = fad_folder($oid, 'r4-' . $tag, null, 'standard');
	$r4_seal = (string)FortressAnchorRows::row('folder', (int)$r4->key)['fol_anchor_seal'];
	$db->beginTransaction();
	try {
		FortressAnchorRows::write('folder', (int)$r4->key, function () use ($db, $r4) {
			$db->prepare('UPDATE fol_folders SET fol_name = ? WHERE fol_folder_id = ?')->execute(array('r4-x', (int)$r4->key));
			throw new RuntimeException('refused');
		});
	} catch (RuntimeException $e) {
		// the caller catches the refusal and commits the rest
	}
	$db->commit();
	FortressAnchor::settleNow();
	check(!FortressAnchor::store()->isRetired($r4_seal) && fad_check((int)$r4->key) === FortressAnchor::OK,
		'the caller commits, and the row still checks on its old seal');

	section('reviewer2 R7: a move and a revoke keep the Fortress files below listed');

	$outer = fad_folder($oid, 'outer-' . $tag, null, 'standard');
	$plainsub = fad_folder($oid, 'plainsub-' . $tag, (int)$outer->key, 'standard');
	$loosefile = fad_file($oid, (int)$plainsub->key, 'fortress');
	$moving = new Folder((int)$outer->key, TRUE);
	$moving->set('fol_parent_folder_id', (int)$shared->key);
	$moving->save();
	check(in_array($rid, FortressAnchorRows::listedReaders(FortressAnchorRows::row('file', (int)$loosefile->key)['fil_fortress_readers']), true)
		&& fad_fcheck((int)$loosefile->key) === FortressAnchor::OK,
		'a Fortress file in a plain folder moved under a shared one is re-listed and checks');
	fad_fresh();
	$n = fad_file_events((int)$loosefile->key);
	DriveHelper::reader_user_ids_for_file(new File((int)$loosefile->key, true));
	check(fad_file_events((int)$loosefile->key) === $n, 'and its readers answer reports nothing');

	$tree2 = fad_folder($oid, 'tree2-' . $tag, null, 'standard');
	$treefile = fad_file($oid, (int)$tree2->key, 'fortress');
	fad_grant((int)$tree2->key, $rid, $oid);
	check(in_array($rid, FortressAnchorRows::listedReaders(FortressAnchorRows::row('file', (int)$treefile->key)['fil_fortress_readers']), true),
		'(setup) a grant on the plain folder lists its reader on the file');
	(new DriveFolderLevel(DriveHelper::load_folder((int)$tree2->key), $oid))->flip('private');
	check(!in_array($rid, FortressAnchorRows::listedReaders(FortressAnchorRows::row('file', (int)$treefile->key)['fil_fortress_readers']), true)
		&& fad_fcheck((int)$treefile->key) === FortressAnchor::OK,
		'making the folder Private revokes the grant and the file\'s list shrinks with it');

	section('reviewer2 R8 and the insert note');

	$r8 = fad_folder($oid, 'r8-' . $tag, null, 'standard');
	$before = (int)FortressAnchorRows::row('folder', (int)$r8->key)['fol_anchor_counter'];
	for ($i = 0; $i < 5; $i++) {
		(new Folder((int)$r8->key, TRUE))->save();
	}
	check((int)FortressAnchorRows::row('folder', (int)$r8->key)['fol_anchor_counter'] === $before,
		'saves that change nothing the fact covers keep the seal and counter');
	$forged = new Folder(NULL);
	$forged->set('fol_usr_user_id', $oid);
	$forged->set('fol_name', 'forged-' . $tag);
	$forged->set('fol_protection_level', 'fortress');
	$forged->set('fol_fortress_readers', json_encode(array($oid, $xid)));
	$forged->set('fol_anchor_counter', 99);
	$forged->save();
	harness_register_row('fol_folders', 'fol_folder_id', (int)$forged->key);
	$frow = FortressAnchorRows::row('folder', (int)$forged->key);
	check(FortressAnchorRows::listedReaders($frow['fol_fortress_readers']) === array($oid) && (int)$frow['fol_anchor_counter'] === 1,
		'a new row takes none of the anchor\'s columns from the copy');
} catch (\Throwable $e) {
	check(false, 'suite ran', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
