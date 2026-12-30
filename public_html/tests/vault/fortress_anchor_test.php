<?php
/** @joinery-test
 * name: fortress_anchor
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/FortressAnchor.php, public_html/includes/FortressAnchorStore.php, public_html/includes/SecretBox.php]
 */
/**
 * The Fortress anchor's seal and store (specs/fortress_new_material_anchors.md, WP1).
 *
 * Pins: a seal checks; one changed field, a seal from another row, a missing
 * seal and a retired seal each fail; a row changed and changed back still
 * checks, and its first seal put back is refused; a replacement that rolled
 * back leaves the live seal good, one that committed retires the old seal; a
 * check during the writer's open transaction leaves the entry, and the old
 * seal is retired once the commit lands; an entry nobody settled is resolved
 * by the row after an hour; the key comes from the config file only, never
 * from a value the settings table supplies.
 *
 * Runs against a scratch store and a test key. The site's own store and key
 * are never touched.
 *
 * Run: php tests/run.php --filter=fortress_anchor
 *
 * @version 1.2 - a row not yet sealed is logged once a day per row
 * @version 1.1 - replacements resolve by transaction id (reviewer2 L1-L3), one store per database (L6)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (!class_exists('SQLite3')) {
	harness_skip('the sqlite3 extension is not loaded');
	harness_finish();
}

$scratch = harness_scratch_dir('fortress_anchor');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
FortressAnchor::useKeyForTest(random_bytes(32));
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
});

$store = FortressAnchor::store();

function fa_mailbox(array $over = array()): array {
	return array_merge(array(
		'domain' => 7, 'address' => 'admin', 'enabled' => true, 'deleted' => false,
		'level' => 'fortress', 'owner' => 42, 'owner_key' => hash('sha256', 'owner-key'),
		'delivery_mode' => 'store', 'destinations' => null,
	), $over);
}

function fa_check_seal(string $label, $fn): void {
	try {
		$fn();
		check(false, $label, 'no exception');
	} catch (InvalidArgumentException $e) {
		check(true, $label);
	}
}

section('A seal checks, and the encoding is strict');

FortressAnchor::markMigrated('mailbox');
FortressAnchor::markMigrated('folder');
$seal = FortressAnchor::seal('mailbox', 11, 1, fa_mailbox());
check(str_starts_with($seal, FortressAnchor::SEAL_PREFIX), 'a seal carries its version prefix', $seal);
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), $seal) === FortressAnchor::OK, 'a seal checks');

fa_check_seal('a fact missing a field is refused', function () {
	$f = fa_mailbox();
	unset($f['owner_key']);
	FortressAnchor::seal('mailbox', 11, 1, $f);
});
fa_check_seal('a fact with an extra field is refused', function () {
	FortressAnchor::seal('mailbox', 11, 1, fa_mailbox(array('catch_all_address' => 'x@y')));
});
fa_check_seal('an unsaved row (id 0) is refused', function () {
	FortressAnchor::seal('mailbox', 0, 1, fa_mailbox());
});
fa_check_seal('an unknown fact type is refused', function () {
	FortressAnchor::seal('mailboxes', 11, 1, fa_mailbox());
});

$fp = hash('sha256', 'k');
$readers_a = array(array(3, $fp), array(1, $fp), array(2, FortressAnchor::NO_VAULT_YET));
$readers_b = array(array(2, FortressAnchor::NO_VAULT_YET), array(1, $fp), array(3, $fp));
$folder = array('name' => 'Board', 'deleted' => false, 'level' => 'fortress', 'owner' => 1, 'owner_key' => $fp);
$fs = FortressAnchor::seal('folder', 5, 1, $folder + array('readers' => $readers_a));
check(FortressAnchor::check('folder', 5, 1, $folder + array('readers' => $readers_b), $fs) === FortressAnchor::OK,
	'the order a reader list was built in does not matter');
check(FortressAnchor::check('folder', 5, 1, $folder + array('readers' => array(array(1, $fp), array(3, $fp))), $fs) === FortressAnchor::MISMATCH,
	'a reader taken off the list fails');
check(FortressAnchor::check('folder', 5, 1, $folder + array('readers' => array_merge($readers_a, array(array(9, $fp)))), $fs) === FortressAnchor::MISMATCH,
	'a reader added to the list fails');
check(FortressAnchor::check('folder', 5, 1, $folder + array('readers' => array(array(3, hash('sha256', 'other')), array(1, $fp), array(2, FortressAnchor::NO_VAULT_YET))), $fs) === FortressAnchor::MISMATCH,
	'a reader whose key changed fails');

section('What fails');

check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('level' => 'standard')), $seal) === FortressAnchor::MISMATCH,
	'a lowered level fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('owner' => 43)), $seal) === FortressAnchor::MISMATCH,
	'a changed owner fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('owner_key' => hash('sha256', 'attacker'))), $seal) === FortressAnchor::MISMATCH,
	'a changed owner key fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('deleted' => true)), $seal) === FortressAnchor::MISMATCH,
	'a soft delete by hand fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('enabled' => false)), $seal) === FortressAnchor::MISMATCH,
	'a mailbox switched off by hand fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(array('delivery_mode' => 'forward', 'destinations' => 'x@evil.example')), $seal) === FortressAnchor::MISMATCH,
	'forwarding switched on by hand fails');
check(FortressAnchor::check('mailbox', 12, 1, fa_mailbox(), $seal) === FortressAnchor::MISMATCH,
	'a seal copied from another row fails');
check(FortressAnchor::check('mailbox', 11, 2, fa_mailbox(), $seal) === FortressAnchor::MISMATCH,
	'a seal under another counter fails');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), '') === FortressAnchor::MISSING,
	'a missing seal fails once the migration is done');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), null) === FortressAnchor::MISSING,
	'a null seal fails the same way');
$vault = array('user' => 42, 'scope' => 'mail', 'custody' => 'client', 'generation' => 1,
	'public_key' => 'pk', 'pending_generation' => null, 'pending_key' => null);
check(FortressAnchor::check('vault', 3, 1, $vault, '') === FortressAnchor::NOT_YET_SEALED,
	'before the migration finishes, an empty seal is "not yet sealed", not a failure');
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), 'fa1.' . str_repeat('A', 43)) === FortressAnchor::MISMATCH,
	'a made-up seal fails');

// A row not yet sealed is read on every request; its line is for the fleet
// read, which needs the row once a day, not once per request.
$log_file = $scratch . '/not_yet_sealed.log';
$prior_log = ini_set('error_log', $log_file);
foreach (array(1, 2, 3) as $ignored) {
	FortressAnchor::newRequest();
	FortressAnchor::failed('vault', 3, FortressAnchor::NOT_YET_SEALED);
}
FortressAnchor::newRequest();
FortressAnchor::failed('vault', 4, FortressAnchor::NOT_YET_SEALED);
ini_set('error_log', $prior_log === false ? '' : $prior_log);
$logged = (string)@file_get_contents($log_file);
check(substr_count($logged, 'not yet sealed: vault 3') === 1,
	'a row not yet sealed is logged once a day, not on every request', $logged);
check(substr_count($logged, 'not yet sealed: vault 4') === 1, 'another row still gets its own line');

$real_key = FortressAnchor::key();
FortressAnchor::useKeyForTest(random_bytes(32));
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), $seal) === FortressAnchor::MISMATCH,
	'a seal made under another key fails');
FortressAnchor::useKeyForTest(null);
check(FortressAnchor::check('mailbox', 11, 1, fa_mailbox(), $seal) === FortressAnchor::NO_KEY,
	'with no key, nothing checks');
$threw = false;
try {
	FortressAnchor::seal('mailbox', 11, 1, fa_mailbox());
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'with no key, nothing is sealed');
FortressAnchor::useKeyForTest($real_key);

// Transactions are named by id; the test answers txid_status() itself.
$xids = array();
FortressAnchor::useXidStatusForTest(function ($xid) use (&$xids) {
	return array_key_exists($xid, $xids) ? $xids[$xid] : 'in progress';
});
harness_defer(function () {
	FortressAnchor::useXidStatusForTest(null);
});
$next_xid = 1000;
/** One replacement in transaction $xid, then that transaction's fate. */
function fa_replace(FortressAnchorStore $store, string $old, string $new, int $row, string $xid): int {
	return $store->beginReplace('iea_inbound_email_aliases', $row, $old, $new, $xid);
}

section('Changed and changed back; a replaced seal put back');

// The row is written three times: owner 42, then 43, then 42 again, each committed.
list($c1, $s1) = FortressAnchor::next('mailbox', 20, 0, fa_mailbox());
list($c2, $s2) = FortressAnchor::next('mailbox', 20, $c1, fa_mailbox(array('owner' => 43)));
$e = fa_replace($store, $s1, $s2, 20, '1001'); $xids['1001'] = 'committed';
$store->resolveEntry($e, 'committed');
list($c3, $s3) = FortressAnchor::next('mailbox', 20, $c2, fa_mailbox());
$e = fa_replace($store, $s2, $s3, 20, '1002'); $xids['1002'] = 'committed';
$store->resolveEntry($e, 'committed');
FortressAnchor::forgetChecks();
check($s3 !== $s1, 'the same values under a later counter make a new seal');
check(FortressAnchor::check('mailbox', 20, $c3, fa_mailbox(), $s3) === FortressAnchor::OK,
	'a row changed and changed back still checks');
check(FortressAnchor::check('mailbox', 20, $c1, fa_mailbox(), $s1) === FortressAnchor::RETIRED,
	'its first seal, put back with its old counter, is refused as retired');
check(FortressAnchor::check('mailbox', 20, $c2, fa_mailbox(array('owner' => 43)), $s2) === FortressAnchor::RETIRED,
	'the middle seal put back is refused too');

section('Order against the database commit: decided by the transaction, never the row');

// A rollback.
list($r1c, $r1) = FortressAnchor::next('mailbox', 30, 0, fa_mailbox());
list($r2c, $r2) = FortressAnchor::next('mailbox', 30, $r1c, fa_mailbox(array('level' => 'standard')));
fa_replace($store, $r1, $r2, 30, '1010'); $xids['1010'] = 'aborted';
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 30, $r1c, fa_mailbox(), $r1) === FortressAnchor::OK,
	'a replacement that rolled back leaves the live seal good');
check($store->pendingCount() === 0, 'and its entry is dropped');

// A commit.
fa_replace($store, $r1, $r2, 30, '1011'); $xids['1011'] = 'committed';
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 30, $r2c, fa_mailbox(array('level' => 'standard')), $r2) === FortressAnchor::OK,
	'after the commit the new seal checks');
check($store->isRetired($r1) && $store->pendingCount() === 0, 'and the check retired the old seal');

// L1: a check inside the writer's own transaction, which holds the NEW seal.
list($t1c, $t1) = FortressAnchor::next('mailbox', 40, 0, fa_mailbox());
list($t2c, $t2) = FortressAnchor::next('mailbox', 40, $t1c, fa_mailbox(array('owner' => 9)));
fa_replace($store, $t1, $t2, 40, '1020');   // still in progress
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 40, $t2c, fa_mailbox(array('owner' => 9)), $t2) === FortressAnchor::OK,
	'inside the writer\'s transaction the new seal checks');
check(!$store->isRetired($t1) && $store->pendingCount() === 1,
	'and nothing is retired while that transaction is open (L1)');
// L2: another process checks a stale copy (the old seal) meanwhile.
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 40, $t1c, fa_mailbox(), $t1) === FortressAnchor::OK
	&& $store->pendingCount() === 1, 'a stale copy checked meanwhile retires nothing either (L2)');
// The writer rolls back: the old seal must stay good.
$xids['1020'] = 'aborted';
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 40, $t1c, fa_mailbox(), $t1) === FortressAnchor::OK
	&& !$store->isRetired($t1) && $store->pendingCount() === 0,
	'when that transaction rolls back, the old seal stays good');

// L3: a commit, then the old row put back before anyone settled.
list($p1c, $p1) = FortressAnchor::next('mailbox', 45, 0, fa_mailbox());
list($p2c, $p2) = FortressAnchor::next('mailbox', 45, $p1c, fa_mailbox(array('owner' => 8)));
fa_replace($store, $p1, $p2, 45, '1030'); $xids['1030'] = 'committed';
FortressAnchor::forgetChecks();
check(FortressAnchor::check('mailbox', 45, $p1c, fa_mailbox(), $p1) === FortressAnchor::RETIRED,
	'the old row put back after the commit is refused, whatever the row holds (L3)');

// The last seal of a deleted row.
list($d1c, $d1) = FortressAnchor::next('mailbox', 46, 0, fa_mailbox());
$e = $store->beginReplace('iea_inbound_email_aliases', 46, $d1, FortressAnchorStore::DELETED, '1040');
$xids['1040'] = 'committed';
check(FortressAnchor::sweepPending() >= 1 && $store->isRetired($d1), 'the sweep retires the last seal of a deleted row');

// A transaction too old to report counts as committed.
list($o1c, $o1) = FortressAnchor::next('mailbox', 50, 0, fa_mailbox());
$store->beginReplace('iea_inbound_email_aliases', 50, $o1, 'fa1.x', '1050');
$xids['1050'] = null;
FortressAnchor::sweepPending();
check($store->isRetired($o1), 'an entry whose transaction is too old to report retires the old seal');
$open_before = $store->pendingCount();
$store->beginReplace('iea_inbound_email_aliases', 51, $o1 . 'y', 'fa1.z', '1060');
FortressAnchor::sweepPending();
check($store->pendingCount() === $open_before + 1, 'the sweep leaves an entry whose transaction is still open');

fa_check_seal('a reader listed twice is refused', function () use ($folder, $fp) {
	FortressAnchor::seal('folder', 5, 1, $folder + array('readers' => array(array(1, $fp), array(1, $fp))));
});

section('One store per database');

check(FortressAnchorStore::pathFor('joinerytest') !== FortressAnchorStore::pathFor('joinerytest_test'),
	'the live and the test database have separate store files');
$threw = false;
try {
	FortressAnchorStore::pathFor('../x');
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'a database name cannot reach outside the store folder');
check(basename(FortressAnchorStore::pathFor('my-site')) === 'my-site.sqlite', 'a name with a hyphen has a store too');

section('Two processes that make a store at the same moment');

// This process has just made the file and is about to write in it as the other
// one opens it: the moment SQLite does not wait for by itself.
$new_store = $scratch . '/made_twice.sqlite';
$holder = new SQLite3($new_store);
$holder->exec('CREATE TABLE held (x INTEGER)');
$holder->exec('BEGIN IMMEDIATE');
$other = proc_open(array(PHP_BINARY, '-r', 'require $argv[1]; try { $s = new FortressAnchorStore($argv[2]); $s->addFile(5); echo $s->hasFile(5) ? "kept" : "lost"; } catch (Throwable $e) { echo $e->getMessage(); }',
	PathHelper::getIncludePath('includes/PathHelper.php'), $new_store), array(1 => array('pipe', 'w')), $pipes);
stream_set_blocking($pipes[1], false);
$early = '';
for ($i = 0; $i < 12; $i++) { usleep(50000); $early .= stream_get_contents($pipes[1]); }
$holder->exec('COMMIT');
$holder->close();
stream_set_blocking($pipes[1], true);
$said = $early . stream_get_contents($pipes[1]);
fclose($pipes[1]);
proc_close($other);
check($early === '' && $said === 'kept', 'the second waits for the first, and its write is kept', json_encode(array($early, $said)));

section('The two sets and the proof records');

$addr = FortressAnchor::addressHash('Admin@Home.Example');
check($addr === FortressAnchor::addressHash('admin@home.example '), 'an address is kept in one case and trimmed');
check(!str_contains($addr, 'admin'), 'the store never holds the address itself');
$store->addAddress($addr);
check($store->hasAddress($addr), 'a Fortress address goes on the set');
$store->addFile(991);
check($store->hasFile(991) && !$store->hasFile(992), 'a Fortress file id goes on the set');

$store->putProof('p1', 'apk17', hash('sha256', 'change'), hash('sha256', 'bytes'), time() + 300);
check($store->takeProof('p1', 'apk18') === null, 'a proof record is not given to another credential');
check(is_array($store->takeProof('p1', 'apk17')), 'a proof record is taken once by its credential');
check($store->takeProof('p1', 'apk17') === null, 'and never twice');
$store->putProof('p2', 'apk17', 'c', 'b', time() - 1);
check($store->takeProof('p2', 'apk17') === null, 'an expired proof record is refused');

section('The key comes from the config file only');

$globals = Globalvars::get_instance();
$ref = new ReflectionObject($globals);
$file_prop = $ref->getProperty('config_file_settings');
$merged_prop = $ref->getProperty('settings');
$saved_file = $file_prop->getValue($globals);
$saved_merged = $merged_prop->getValue($globals);
try {
	$file_now = $saved_file;
	$merged_now = $saved_merged;
	$file_key = (string)($saved_file['secret_box_key'] ?? '');

	if ($file_key !== '') {
		$expect = hash_hmac('sha256', FortressAnchor::KEY_PURPOSE, base64_decode($file_key, true), true);
		check(SecretBox::purposeKey(FortressAnchor::KEY_PURPOSE) === $expect,
			'the anchor key is HMAC-SHA256(secret_box_key, purpose) from the config file');
		check(SecretBox::purposeKey('another.purpose') !== $expect, 'another purpose gets another key');
	} else {
		harness_skip('this site\'s config file has no secret_box_key; the derivation check needs one');
	}

	// A planted value: the settings table supplies secret_box_key, the file has none.
	unset($file_now['secret_box_key']);
	$merged_now['secret_box_key'] = base64_encode(random_bytes(32));
	$file_prop->setValue($globals, $file_now);
	$merged_prop->setValue($globals, $merged_now);
	check((string)$globals->get_setting('secret_box_key', false, true) === $merged_now['secret_box_key'],
		'(setup) the planted value is what get_setting() answers');
	check(SecretBox::purposeKey(FortressAnchor::KEY_PURPOSE) === null,
		'the key is refused when only the settings table has it');
	FortressAnchor::forgetKey();
	check(FortressAnchor::key() === null, 'and the anchor then has no key');
} finally {
	$file_prop->setValue($globals, $saved_file);
	$merged_prop->setValue($globals, $saved_merged);
	FortressAnchor::useKeyForTest(random_bytes(32));
}

harness_finish();
