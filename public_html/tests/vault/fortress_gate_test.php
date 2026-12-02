<?php
/** @joinery-test
 * name: fortress_gate
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressGate.php, public_html/includes/FortressProof.php, public_html/includes/FortressAnchorRows.php, public_html/signals.json]
 */
/**
 * The proof table (FortressGate; specs/fortress_new_material_anchors.md § 2,
 * WP3 and D6): a change that makes a Fortress fact weaker needs the proof of
 * the owner the row's seal names.
 *
 * Pins, each through the app's own writes:
 *   - a folder: a reader added, an owner changed, a lowering each record a
 *     missing proof; with the owner's proof, none; a reader removed and a
 *     raise need none; a trash or rename without proof goes through, loudly,
 *     with a notice to the owner;
 *   - only the owner gets a challenge, and a folder whose seal fails gets none (G2);
 *   - a file: a move to a folder with the same readers needs no proof (H3), one
 *     with more does, and so does a lowering;
 *   - a mailbox: a rename needs the owner's proof, and a delete is loud (Q1);
 *   - a domain: a catch-all change needs the owner's proof.
 * Log-only: nothing is refused while FortressAnchor::ENFORCE is false.
 *
 * Runs against a scratch store; the test database's own store is not touched.
 *
 * Run: php tests/run.php test-db --filter=fortress_gate
 *
 * @version 1.1 - one proof per share change; nested writes, a store that cannot be read, a raise of a
 *   shared folder, relay sealing switched off (reviewer2 T1-T3, T8, T11)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
// A browser's proof record lives in the PHP session, and PHP starts one only
// before any output: started here, first.
if (session_status() !== PHP_SESSION_ACTIVE) {
	@session_start();
}
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
if (!class_exists('SQLite3')) {
	harness_skip('the sqlite3 extension is not loaded');
	harness_finish();
}
harness_test_mode();

$scratch = harness_scratch_dir('fortress_gate');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
if (FortressAnchor::key() === null) {
	FortressAnchor::useKeyForTest(random_bytes(32));
}
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
	FortressProof::forgetOffered();
});
foreach (array('vault', 'folder', 'file', 'mailbox', 'domain') as $fact) {
	FortressAnchor::markMigrated($fact);
}
$made_files = array();
harness_defer(function () use (&$made_files) {
	foreach ($made_files as $fid) {
		$f = new File((int)$fid, true);
		if ($f->key) {
			$f->permanent_delete();
		}
	}
});
FortressProof::useCredentialForTest(null);
$db = DbConnector::get_instance()->get_db_link();

function fg_fresh(): void {
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
	FortressGate::forget();
}

/** A client-custody vault with a real X-Wing key; returns its seed. */
function fg_vault(int $user_id, string $scope): string {
	$seed = random_bytes(32);
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_scope', $scope);
	$vault->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$vault->set('uev_public_key', base64_encode((new XWing())->publicKey($seed)));
	$vault->set('uev_salt', base64_encode(random_bytes(16)));
	$vault->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($vault) {
		$vault->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);
	return $seed;
}

function fg_folder(int $owner, string $name, string $level): Folder {
	$f = new Folder(NULL);
	$f->set('fol_usr_user_id', $owner);
	$f->set('fol_name', $name);
	$f->set('fol_parent_folder_id', null);
	$f->set('fol_protection_level', $level);
	$f->save();
	harness_register_row('fol_folders', 'fol_folder_id', (int)$f->key);
	return $f;
}

function fg_file(int $owner, int $folder_id): File {
	global $made_files;
	// Made in its folder, as an upload is: a file put into a shared folder
	// after it was made is a move, and needs the proof.
	$f = File::createFromBytes('fg-' . bin2hex(random_bytes(8)), 'fg-' . bin2hex(random_bytes(3)),
		'application/octet-stream', $owner, array(
			'fil_private' => true,
			'fil_source' => File::SOURCE_DRIVE,
			'fil_protection_level' => ProtectionLevel::FORTRESS,
			'fil_fol_folder_id' => $folder_id,
		));
	$made_files[] = (int)$f->key;
	return new File((int)$f->key, true);
}

function fg_grant(int $folder_id, array $user_ids, int $by): void {
	$roles = array();
	foreach ($user_ids as $u) {
		$roles[(int)$u] = 'viewer';
	}
	fg_fresh();
	FileAccessGrant::sync_for_entity('folder', $folder_id, $roles, $by);
}

/** Security events on a row, of one outcome. */
function fg_events(string $fact, int $row_id, string $outcome): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_note LIKE ?");
	$q->execute(array('fact=' . $fact . ' row=' . $row_id . ' outcome=' . $outcome . ' %'));
	return (int)$q->fetchColumn();
}

/** Every proof outcome recorded on a row. */
function fg_proof_events(string $fact, int $row_id): int {
	return fg_events($fact, $row_id, FortressAnchor::PROOF_MISSING) + fg_events($fact, $row_id, FortressAnchor::PROOF_FAILED);
}

function fg_notices(int $user_id): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT COUNT(*) FROM ntf_notifications WHERE ntf_usr_user_id = ? AND ntf_title LIKE 'A Fortress item changed%'");
	$q->execute(array($user_id));
	return (int)$q->fetchColumn();
}

/** The owner's proof for '<fact>.change' on one row, offered for the next write. */
function fg_offer(int $owner, string $fact, int $row_id, array $values, string $seed): void {
	$c = FortressProof::challenge($owner, $fact . '.change', array(array($fact, $row_id)), $values);
	$bytes = SealedBox::openV2(base64_decode($c['challenge']), $seed, FortressProof::SCOPE);
	FortressProof::offer(array(array('id' => $c['id'], 'mac' => base64_encode(FortressProof::answerFor($bytes, $c['change'])),
		'change' => $c['change'])));
}

function fg_throws(callable $fn): ?Throwable {
	try { $fn(); } catch (Throwable $e) { return $e; }
	return null;
}

try {
	$owner = make_user('FortressGateOwner');
	$oid = (int)$owner->key;
	$reader = make_user('FortressGateReader');
	$rid = (int)$reader->key;
	$second = make_user('FortressGateSecond');
	$sid = (int)$second->key;
	$staff = make_user('FortressGateStaff', 10);
	$drive_seed = fg_vault($oid, 'drive');
	fg_vault($rid, 'drive');
	fg_vault($sid, 'drive');
	$tag = bin2hex(random_bytes(3));

	section('A Fortress folder: readers');

	$f = fg_folder($oid, 'fg-a-' . $tag, ProtectionLevel::FORTRESS);
	$fid = (int)$f->key;
	$n = fg_events('folder', $fid, FortressAnchor::PROOF_MISSING);
	fg_grant($fid, array($rid), $oid);
	check(fg_events('folder', $fid, FortressAnchor::PROOF_MISSING) === $n + 1, 'a reader added without the owner\'s proof is a security event');

	$g = fg_folder($oid, 'fg-b-' . $tag, ProtectionLevel::FORTRESS);
	$gid = (int)$g->key;
	fg_fresh();
	fg_offer($oid, 'folder', $gid, array('readers' => (string)$rid), $drive_seed);
	fg_grant($gid, array($rid), $oid);
	check(fg_proof_events('folder', $gid) === 0, 'with the owner\'s proof, none');
	check(in_array($rid, FortressAnchorRows::listedReaders(FortressAnchorRows::row('folder', $gid)['fol_fortress_readers']), true),
		'(setup) and the reader is listed');

	$n = fg_proof_events('folder', $fid);
	fg_grant($fid, array(), $oid);
	check(fg_proof_events('folder', $fid) === $n, 'a reader taken off needs no proof');
	$plain = fg_folder($oid, 'fg-plain-' . $tag, ProtectionLevel::STANDARD);
	fg_fresh();
	$raise = new Folder((int)$plain->key, TRUE);
	$raise->set('fol_protection_level', ProtectionLevel::FORTRESS);
	$raise->save();
	check(fg_proof_events('folder', (int)$plain->key) === 0, 'a raise to Fortress needs no proof');

	section('A Fortress folder: owner and level');

	fg_fresh();
	$n = fg_events('folder', $fid, FortressAnchor::PROOF_MISSING);
	$move = new Folder($fid, TRUE);
	$move->set('fol_usr_user_id', $sid);
	$move->save();
	check(fg_events('folder', $fid, FortressAnchor::PROOF_MISSING) === $n + 1, 'an owner changed through the app without proof is a security event');
	fg_fresh();
	$back = new Folder($fid, TRUE);
	$back->set('fol_usr_user_id', $oid);
	$back->save();

	$h = fg_folder($oid, 'fg-c-' . $tag, ProtectionLevel::FORTRESS);
	fg_fresh();
	fg_offer($oid, 'folder', (int)$h->key, array('level' => ProtectionLevel::PRIVATE_), $drive_seed);
	$lower = new Folder((int)$h->key, TRUE);
	$lower->set('fol_protection_level', ProtectionLevel::PRIVATE_);
	$lower->save();
	check(fg_proof_events('folder', (int)$h->key) === 0, 'a lowering with the owner\'s proof records nothing');

	section('Trash and rename go through, loudly (G7)');

	$notices = fg_notices($oid);
	fg_fresh();
	$ren = new Folder($fid, TRUE);
	$ren->set('fol_name', 'fg-a-renamed-' . $tag);
	$ren->save();
	check(fg_events('folder', $fid, 'unproven_rename') === 1, 'a rename without proof is a security event');
	check((string)FortressAnchorRows::row('folder', $fid)['fol_name'] === 'fg-a-renamed-' . $tag, 'and still goes through');
	check(fg_notices($oid) === $notices + 1, 'and the owner is told');

	fg_fresh();
	fg_offer($oid, 'folder', $fid, array('name' => 'fg-a-again-' . $tag), $drive_seed);
	$ren = new Folder($fid, TRUE);
	$ren->set('fol_name', 'fg-a-again-' . $tag);
	$ren->save();
	check(fg_events('folder', $fid, 'unproven_rename') === 1 && fg_notices($oid) === $notices + 1,
		'a rename with the owner\'s proof is quiet');

	fg_fresh();
	$trash = new Folder($gid, TRUE);
	$trash->set('fol_delete_time', gmdate('Y-m-d H:i:s'));
	$trash->save();
	check(fg_events('folder', $gid, 'unproven_trash') === 1, 'a trash without proof is a security event');

	section('Who may prove a folder change');

	check(fg_throws(function () use ($staff, $fid) {
		FortressProof::challenge((int)$staff->key, 'folder.change', array(array('folder', $fid)), array('owner' => '1'));
	}) instanceof FortressProofException, 'staff get no challenge for the owner\'s folder (Q1)');
	check(fg_throws(function () use ($oid, $fid) {
		FortressProof::challenge($oid, 'folder.change', array(array('file', $fid)), array());
	}) instanceof FortressProofException, 'a folder change names its folder alone');
	$c = FortressProof::challenge($oid, 'folder.change', array(array('folder', $fid)), array('owner' => (string)$sid));
	check($c['scope'] === 'drive', 'the owner\'s challenge is sealed to their Drive key');
	$db->prepare('UPDATE fol_folders SET fol_name = ? WHERE fol_folder_id = ?')->execute(array('planted-' . $tag, $fid));
	fg_fresh();
	$refused = fg_throws(function () use ($oid, $fid) {
		FortressProof::challenge($oid, 'folder.change', array(array('folder', $fid)), array('owner' => '1'));
	});
	check($refused instanceof FortressProofException && strpos($refused->getMessage(), 'security check') !== false,
		'a folder whose seal fails takes no challenge (G2)', $refused ? $refused->getMessage() : '');
	$db->prepare('UPDATE fol_folders SET fol_name = ? WHERE fol_folder_id = ?')->execute(array('fg-a-again-' . $tag, $fid));
	fg_fresh();

	section('A Fortress file');

	$same_a = fg_folder($oid, 'fg-sa-' . $tag, ProtectionLevel::FORTRESS);
	$same_b = fg_folder($oid, 'fg-sb-' . $tag, ProtectionLevel::FORTRESS);
	$wider = fg_folder($oid, 'fg-w-' . $tag, ProtectionLevel::FORTRESS);
	fg_fresh();
	fg_offer($oid, 'folder', (int)$same_a->key, array('readers' => (string)$rid), $drive_seed);
	fg_grant((int)$same_a->key, array($rid), $oid);
	fg_offer($oid, 'folder', (int)$same_b->key, array('readers' => (string)$rid), $drive_seed);
	fg_grant((int)$same_b->key, array($rid), $oid);
	// One share change is judged once: one proof names everyone it adds,
	// whatever order the server writes the grants in (reviewer2 T8).
	$both = array($rid, $sid);
	sort($both);
	fg_offer($oid, 'folder', (int)$wider->key, array('readers' => implode(',', $both)), $drive_seed);
	fg_grant((int)$wider->key, array($rid, $sid), $oid);
	check(fg_proof_events('folder', (int)$same_a->key) + fg_proof_events('folder', (int)$same_b->key) + fg_proof_events('folder', (int)$wider->key) === 0,
		'(setup) three Fortress folders listed with their owner\'s proof');

	$file = fg_file($oid, (int)$same_a->key);
	$xid = (int)$file->key;
	check(fg_proof_events('file', $xid) === 0, 'a Fortress file made in a shared Fortress folder needs no proof');
	fg_fresh();
	$mv = new File($xid, TRUE);
	$mv->set('fil_fol_folder_id', (int)$same_b->key);
	$mv->save();
	check(fg_proof_events('file', $xid) === 0, 'a move to a folder with the same readers needs no proof (H3)');
	fg_fresh();
	$mv = new File($xid, TRUE);
	$mv->set('fil_fol_folder_id', (int)$wider->key);
	$mv->save();
	check(fg_events('file', $xid, FortressAnchor::PROOF_MISSING) === 1, 'a move to a folder with more readers needs it');
	fg_fresh();
	$lw = new File($xid, TRUE);
	$lw->set('fil_protection_level', ProtectionLevel::PRIVATE_);
	$lw->save();
	check(fg_events('file', $xid, FortressAnchor::PROOF_MISSING) === 2, 'and so does a lowering');

	section('Judged once per sealed unit, first state against last (reviewer2 T1, T2, T3)');

	$nest = fg_folder($oid, 'fg-n-' . $tag, ProtectionLevel::FORTRESS);
	fg_fresh();
	FortressAnchorRows::write('folder', (int)$nest->key, function () use ($db, $nest) {
		// A sealed write of the same row inside, as the level flip's sharing revoke does.
		FortressAnchorRows::feedWrite(array(array('folder', (int)$nest->key)), function () {});
		$db->prepare('UPDATE fol_folders SET fol_protection_level = ? WHERE fol_folder_id = ?')
			->execute(array(ProtectionLevel::PRIVATE_, (int)$nest->key));
	});
	check(fg_events('folder', (int)$nest->key, FortressAnchor::PROOF_MISSING) === 1,
		'a lowering after a nested sealed write of the same row is still judged');

	$loose = fg_folder($oid, 'fg-l-' . $tag, ProtectionLevel::STANDARD);
	$lf = fg_file($oid, (int)$loose->key);
	fg_fresh();
	FortressAnchorRows::write('file', (int)$lf->key, function () use ($db, $lf, $scratch) {
		$db->prepare('UPDATE fil_files SET fil_protection_level = ? WHERE fil_file_id = ?')
			->execute(array(ProtectionLevel::PRIVATE_, (int)$lf->key));
		FortressAnchorStore::useForTest('/proc/nonexistent-dir/anchor.sqlite');   // the store goes away
	});
	FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
	check(fg_events('file', (int)$lf->key, FortressAnchor::PROOF_MISSING) === 1,
		'a file lowered while the store cannot be read is still judged');

	$shared = fg_folder($oid, 'fg-r-' . $tag, ProtectionLevel::STANDARD);
	fg_grant((int)$shared->key, array($rid), $oid);
	fg_fresh();
	$up = new Folder((int)$shared->key, TRUE);
	$up->set('fol_protection_level', ProtectionLevel::FORTRESS);
	$up->save();
	check(fg_events('folder', (int)$shared->key, FortressAnchor::PROOF_MISSING) === 1,
		'a raise that lists anyone but the owner needs the owner\'s proof (it starts with the owner alone)');

	$outside = fg_throws(function () use ($fid) {
		FortressAnchorRows::verifyStored('folder', $fid, true);
	});
	check($outside instanceof LogicException, 'a check before a write made outside a sealed unit fails loudly (it would never be judged)');

	section('A Fortress mailbox and domain');

	if (!class_exists('InboundEmailAlias')) {
		harness_skip('the mailbox plugin is not active');
	} else {
		$mail_seed = fg_vault($oid, 'mail');
		$domain = new InboundEmailDomain(NULL);
		$domain->set('ied_domain', 'harnesstest-fg-' . $tag . '.example');
		$domain->set('ied_is_enabled', true);
		$domain->set('ied_owner_usr_user_id', $oid);
		$domain->set_security_level(InboundEmailDomain::LEVEL_FORTRESS);
		$domain->save();
		$did = (int)$domain->key;
		harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', $did);

		$alias = new InboundEmailAlias(NULL);
		$alias->set('iea_ied_inbound_email_domain_id', $did);
		$alias->set('iea_alias', 'fg');
		$alias->set('iea_delivery_mode', 'store');
		$alias->set('iea_is_enabled', true);
		$alias->prepare();
		$alias->save();
		$aid = (int)$alias->key;
		harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', $aid);
		InboundEmailMailboxGrant::sync_for_alias($aid, array($oid));

		fg_fresh();
		$ren = new InboundEmailAlias($aid, TRUE);
		$ren->set('iea_alias', 'fg-renamed');
		$ren->save();
		check(fg_events('mailbox', $aid, FortressAnchor::PROOF_MISSING) === 1, 'a Fortress mailbox renamed without proof is a security event');

		fg_fresh();
		fg_offer($oid, 'mailbox', $aid, array('domain' => (string)$did, 'address' => 'fg-again'), $mail_seed);
		$ren = new InboundEmailAlias($aid, TRUE);
		$ren->set('iea_alias', 'fg-again');
		$ren->save();
		check(fg_proof_events('mailbox', $aid) === 1, 'with the owner\'s mail key\'s proof, none');

		fg_fresh();
		$ca = new InboundEmailDomain($did, TRUE);
		$ca->set('ied_catch_all_address', 'elsewhere@example.com');
		$ca->save();
		check(fg_events('domain', $did, FortressAnchor::PROOF_MISSING) === 1, 'a Fortress domain\'s catch-all changed without proof is a security event');
		fg_fresh();
		fg_offer($oid, 'domain', $did, array('catch_all_address' => ''), $mail_seed);
		$ca = new InboundEmailDomain($did, TRUE);
		$ca->set('ied_catch_all_address', '');
		$ca->save();
		check(fg_events('domain', $did, FortressAnchor::PROOF_MISSING) === 1, '(setup) put back with the owner\'s proof');
		fg_fresh();
		$rs = new InboundEmailDomain($did, TRUE);
		$rs->set('ied_relay_seals_to_owner', true);
		$rs->save();
		check(fg_events('domain', $did, FortressAnchor::PROOF_MISSING) === 1, 'sealing at the relay switched on needs no proof');
		fg_fresh();
		$rs = new InboundEmailDomain($did, TRUE);
		$rs->set('ied_relay_seals_to_owner', false);
		$rs->save();
		check(fg_events('domain', $did, FortressAnchor::PROOF_MISSING) === 2,
			'switched off on a Fortress domain, it needs the owner\'s proof');

		$notices = fg_notices($oid);
		fg_fresh();
		$del = new InboundEmailAlias($aid, TRUE);
		$del->soft_delete();
		check(fg_events('mailbox', $aid, 'mailbox_deleted') === 1, 'a Fortress mailbox deleted is a security event (Q1)');
		check(fg_notices($oid) === $notices + 1, 'and its owner is told');
	}
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
