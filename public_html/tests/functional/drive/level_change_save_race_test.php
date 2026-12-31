<?php
/** @joinery-test
 * name: drive_level_change_save_race
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/files_class.php, public_html/includes/DriveSealed.php, public_html/data/file_versions_class.php]
 */
/**
 * A level change and a save of the same file, landing in either order
 * (B668, B670):
 *   - a save made for a level or key the file no longer has is refused
 *     (level_changing), and the file keeps what the level change made of it,
 *     also when asking the caller's copy its level since gave it the new ones;
 *   - a level change whose head a save moved writes nothing over the save, in
 *     both directions, also where the old head was shared and on a resumed pass;
 *     the pass leaves that file to the next one, without the wait a failure takes;
 *   - a conversion that fails leaves the file whole, and nothing behind it;
 *   - a save that lands while a large file is converted does not wait for it;
 *   - a lower whose bytes match a plaintext twin shares that blob as it is.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
$has_session = vault_ensure_session();
harness_boot();
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
VaultUnlock::loadConsumerBootstraps();   // DriveSealed loads only through the loader

$db = DbConnector::get_instance()->get_db_link();
$made_files = array();
$made_folders = array();
harness_defer(function () use (&$made_files, &$made_folders) {
	$db = DbConnector::get_instance()->get_db_link();
	foreach ($made_files as $fid) {
		if (!$db->query('SELECT 1 FROM fil_files WHERE fil_file_id = ' . (int)$fid)->fetchColumn()) continue;
		(new File((int)$fid, true))->permanent_delete();
	}
	foreach (array_reverse($made_folders) as $fid) {
		$f = new Folder((int)$fid, true);
		if ($f->key) { $f->permanent_delete(); }
	}
});

$owner = make_user('drvlcr_owner');
$uid = (int)$owner->key;
$kp = vault_fixture_server_vault($uid);
vault_fixture_open_window($uid, $kp['secret'], 'user', array('idle' => null, 'absolute' => null));
$scratch = harness_scratch_dir('lcr');
$opt = array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE);

function lcr_tmp($bytes) {
	global $scratch;
	$t = $scratch . '/' . bin2hex(random_bytes(6));
	file_put_contents($t, $bytes);
	return $t;
}
/** What a reader gets from the file now, or why not. */
function lcr_opens($fid) {
	$f = new File((int)$fid, true);
	$bytes = (new FileBlob((int)$f->get('fil_fbb_file_blob_id'), true))->read_bytes();
	if (!$f->is_sealed()) {
		return $bytes;
	}
	try {
		$out = fopen('php://temp', 'w+b');
		SealedFileContainer::openStream(lcr_tmp($bytes), DriveSealed::fileKey($f), $out);
		rewind($out);
		return stream_get_contents($out);
	} catch (Throwable $e) {
		return 'DOES NOT OPEN: ' . $e->getMessage();
	}
}
function lcr_level($fid) {
	return (string)DbConnector::get_instance()->get_db_link()
		->query('SELECT fil_protection_level FROM fil_files WHERE fil_file_id = ' . (int)$fid)->fetchColumn();
}
/** A blob's reference count is what holds it: heads and version rows. */
function lcr_counted_right($blob_id) {
	$db = DbConnector::get_instance()->get_db_link();
	$count = $db->query('SELECT fbb_reference_count FROM fbb_file_blobs WHERE fbb_file_blob_id = ' . (int)$blob_id)->fetchColumn();
	$held = (int)$db->query('SELECT (SELECT COUNT(*) FROM fil_files WHERE fil_fbb_file_blob_id = ' . (int)$blob_id . ')
		+ (SELECT COUNT(*) FROM fvr_file_versions WHERE fvr_fbb_file_blob_id = ' . (int)$blob_id . ')')->fetchColumn();
	return $count !== false && (int)$count === $held && $held > 0;
}
/**
 * The row as stored now, or a loaded copy as it was read, for a failure to
 * say what each step left (card 439): level, a fingerprint of the key
 * wrapping (never the wrapping), and the head blob.
 */
function lcr_state($fid, ?File $as_read = null) {
	if ($as_read !== null) {
		$row = array('fil_protection_level' => $as_read->get('fil_protection_level'),
			'fil_sealed_key' => $as_read->get('fil_sealed_key'), 'fil_fbb_file_blob_id' => $as_read->get('fil_fbb_file_blob_id'));
	} else {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT fil_protection_level, fil_sealed_key, fil_fbb_file_blob_id FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$fid));
		$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	}
	$key = (string)($row['fil_sealed_key'] ?? '');
	return ($row['fil_protection_level'] ?? '?') . ' key ' . ($key === '' ? 'none' : substr(hash('sha256', $key), 0, 12))
		. ' head ' . (int)($row['fil_fbb_file_blob_id'] ?? 0);
}
$sealed = function ($text) use ($uid, $opt, &$made_files) {
	$f = DriveSealed::createSealedFile(lcr_tmp($text), 'n' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', $uid, $opt);
	$made_files[] = $f->key;
	return new File((int)$f->key, true);
};
$plain = function ($text) use ($uid, $opt, &$made_files) {
	$f = File::createFromBytes($text, 'p' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', $uid, $opt);
	$made_files[] = $f->key;
	return new File((int)$f->key, true);
};
/** The sealed branch of drive_upload_complete: sealed under the key read from the caller's copy. */
function lcr_sealed_blob($fk, $text) {
	$out = lcr_tmp('');
	SealedFileContainer::sealStream(lcr_tmp($text), $out, $fk);
	return FileBlob::createFromPath($out, 'application/octet-stream', true);
}
function lcr_plain_blob($text) {
	return FileBlob::createFromPath(lcr_tmp($text), 'text/plain', true);
}
/** Save as a caller does: a refusal gives the blob's reference back. Returns the refusal, or null. */
function lcr_save(File $copy, FileBlob $blob, $uid, array $guard = array()) {
	try {
		FileVersion::save_new_content($copy, $blob, $uid, $guard);
		return null;
	} catch (FileHeadMovedException $e) {
		FileBlob::release($blob->key);
		return $e;
	}
}
function lcr_gone($blob_id) {
	return !DbConnector::get_instance()->get_db_link()
		->query('SELECT 1 FROM fbb_file_blobs WHERE fbb_file_blob_id = ' . (int)$blob_id)->fetchColumn();
}
// Of a random length too, which tells one run's containers from another's (lcr_kept_since()).
$uniq = function ($label) { return $label . ' ' . bin2hex(random_bytes(8)) . str_repeat('.', random_int(0, 9999)); };
function lcr_top_blob() {
	return (int)DbConnector::get_instance()->get_db_link()->query('SELECT COALESCE(MAX(fbb_file_blob_id), 0) FROM fbb_file_blobs')->fetchColumn();
}
/**
 * Blobs a conversion of $text stored since $top and kept. Another session's
 * suite may convert files of its own at the same moment, so they are told by
 * what they hold: a raise's (raise_...) by the length of the container of
 * $text, a lower's (lower_...) by the hash of $text.
 */
function lcr_kept_since($top, $tag, $text) {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT COUNT(*) FROM fbb_file_blobs WHERE fbb_file_blob_id > ?'
		. " AND fbb_stored_name LIKE ? AND " . ($tag === 'raise' ? 'fbb_size_bytes = ?' : 'fbb_sha256 = ?'));
	$q->execute(array((int)$top, $tag . '\\_%', $tag === 'raise' ? SealedFileContainer::cipherSizeFor(strlen($text)) : hash('sha256', $text)));
	return (int)$q->fetchColumn();
}

// ---------------------------------------------------------------------------
section('A conversion that fails leaves the file whole, and nothing behind it');
// First, before anything sealed is opened: a process that has opened sealed
// content may not write the vault's key back (SealedEgressGuard).

$w = $plain($tw = $uniq('kept whole'));
$head = (int)$w->get('fil_fbb_file_blob_id');
$max_blob = lcr_top_blob();
$vault_key = $db->query('SELECT uev_public_key FROM uev_user_encryption_vaults WHERE uev_user_encryption_vault_id = ' . (int)$kp['id'])->fetchColumn();
$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
	->execute(array('not a key', (int)$kp['id']));
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$w->key, true)); } catch (Throwable $e) { $threw = $e; }
$db->prepare('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?')
	->execute(array($vault_key, (int)$kp['id']));
$now = new File((int)$w->key, true);
check($threw !== null && !($threw instanceof FileHeadMovedException), 'construction: the raise fails where it records the key',
	$threw ? get_class($threw) . ' ' . $threw->getMessage() : 'it did not fail');
check(lcr_level($w->key) === ProtectionLevel::STANDARD && (int)$now->get('fil_fbb_file_blob_id') === $head
	&& (string)$now->get('fil_sealed_key') === '' && lcr_opens($w->key) === $tw, 'the file is as it was');
$left = lcr_kept_since($max_blob, 'raise', $tw);
check($left === 0, 'the sealed bytes it made are not kept', $left . ' left');
$again = FileBlob::createFromPath(lcr_tmp($tw), 'text/plain', true);
check((int)$again->key === $head && $again->read_bytes() === $tw, 'the same plaintext uploaded again reads back as it is');
FileBlob::release($again->key);

$c = new File((int)$w->key, true);
$msg = '';
$db->beginTransaction();
try {
	$c->commit_head($head, FileBlob::createFromPath(lcr_tmp($uniq('made inside')), 'text/plain', true), array(), function () use ($db) {
		$db->exec('SELECT no_such_column FROM fil_files');
	});
} catch (Throwable $e) { $msg = $e->getMessage(); }
$db->rollBack();
FileBlob::flushDeferredReclaims();
check(strpos($msg, 'no_such_column') !== false, "a write that fails inside a caller's transaction says what failed", substr($msg, 0, 100));

// A row with no blob record: its bytes stand under its own name.
$n = $plain($tn = $uniq('no blob record'));
$own_blob = (int)$n->get('fil_fbb_file_blob_id');
$db->prepare('UPDATE fil_files SET fil_fbb_file_blob_id = NULL WHERE fil_file_id = ?')->execute(array((int)$n->key));
FileBlob::release($own_blob);
$n = new File((int)$n->key, true);
$own_path = $n->get_filesystem_path('original');
file_put_contents($own_path, $tn);
DriveSealed::sealExistingFile($n);
clearstatcache();
check(!is_file($own_path) && lcr_level($n->key) === ProtectionLevel::PRIVATE_,
	'a raise of a file with no blob record leaves no readable bytes behind');
if (is_file($own_path)) { @unlink($own_path); }
check(lcr_opens($n->key) === $tn, 'and the file opens', substr(lcr_opens($n->key), 0, 60));

// ---------------------------------------------------------------------------
section('A save never waits for a conversion, and wins over it, in two processes');

$big = $plain('x');
$slow = lcr_tmp('');
$fh = fopen($slow, 'wb');
$mb = random_bytes(1048576);
// Long enough to seal that a save lands well inside it: some 800 ms, for a save of 20.
for ($i = 0; $i < 64; $i++) { fwrite($fh, $mb); }
fclose($fh);
check(lcr_save(new File((int)$big->key, true), FileBlob::createFromPath($slow, 'application/octet-stream', true), $uid) === null,
	'construction: a file of 64 MB');
$child_src = $scratch . '/raise.php';
file_put_contents($child_src, "<?php\nrequire_once(" . var_export(PathHelper::getIncludePath('tests/lib/harness.php'), true) . ");\n"
	. "require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));\nVaultUnlock::loadConsumerBootstraps();\n"
	. "\$f = new File((int)\$argv[1], true);\n\$t = microtime(true);\nfwrite(STDOUT, \"START\\n\");\n"
	. "try { DriveSealed::sealExistingFile(\$f); \$r = 'sealed'; } catch (FileHeadMovedException \$e) { \$r = 'moved'; }\n"
	. "fwrite(STDOUT, \$r . ' ' . (microtime(true) - \$t) . \"\\n\");\n");
$child = proc_open(array(PHP_BINARY, $child_src, (string)(int)$big->key), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $cp);
while (($line = fgets($cp[1])) !== false && trim($line) !== 'START') { }
$small = $uniq('saved while it was being sealed');
$blob = lcr_plain_blob($small);
$t0 = microtime(true);
$refused = lcr_save(new File((int)$big->key, true), $blob, $uid);
$took = microtime(true) - $t0;
$answer = '';
while (($line = fgets($cp[1])) !== false) { if (preg_match('/^(sealed|moved) ([0-9.]+)/', $line, $m)) { $answer = $m[1]; $whole = (float)$m[2]; } }
fclose($cp[1]);
proc_close($child);
check($refused === null && $answer === 'moved', 'the save lands and the raise under way writes nothing', $answer);
check($answer !== '' && $took < $whole / 2, 'the save did not wait for it', sprintf('%.0f ms of %.0f', $took * 1000, ($whole ?? 0) * 1000));
check(lcr_opens($big->key) === $small && lcr_level($big->key) === ProtectionLevel::STANDARD, 'the file holds the save');

// ---------------------------------------------------------------------------
section('A save made for a level or key the file no longer has is refused (B670)');

$f = $sealed($t1 = $uniq('first text'));
$copy = new File((int)$f->key, true);
$fk = DriveSealed::versionKeyFor($copy);
DriveSealed::unsealExistingFile(new File((int)$f->key, true));
$blob = lcr_sealed_blob($fk, $uniq('sealed before the lower'));
$refused = lcr_save($copy, $blob, $uid, array('plain_size_bytes' => 30));
check($refused !== null && $refused->reason === 'level_changing',
	'a version sealed before a lower and stored after it is refused', $refused ? $refused->reason : 'it was stored');
check(lcr_opens($f->key) === $t1 && lcr_level($f->key) === ProtectionLevel::STANDARD,
	'the file keeps what the lower made of it', substr(lcr_opens($f->key), 0, 60));
$data = $refused ? $refused->refusal_data() : array();
check(($data['reason'] ?? '') === 'level_changing' && (int)($data['http_status'] ?? 0) === 409,
	'the refusal is answered 409, level_changing', json_encode($data));
check(lcr_gone($blob->key), 'the refused bytes are not kept');

$g = $plain($t2 = $uniq('plain one'));
$copy = new File((int)$g->key, true);
DriveSealed::sealExistingFile(new File((int)$g->key, true));
$refused = lcr_save($copy, lcr_plain_blob($uniq('plaintext stored after the raise')), $uid);
check($refused !== null && $refused->reason === 'level_changing',
	'a plaintext version made before a raise and stored after it is refused', $refused ? $refused->reason : 'it was stored');
check(lcr_opens($g->key) === $t2 && lcr_level($g->key) === ProtectionLevel::PRIVATE_,
	'the file keeps what the raise made of it', substr(lcr_opens($g->key), 0, 60));

$h = $sealed($t3 = $uniq('first text'));
$copy = new File((int)$h->key, true);
$fk = DriveSealed::versionKeyFor($copy);
DriveSealed::unsealExistingFile(new File((int)$h->key, true));
DriveSealed::sealExistingFile(new File((int)$h->key, true));
check(lcr_level($h->key) === $copy->protection_level(), 'construction: the level is as the save read it');
$refused = lcr_save($copy, lcr_sealed_blob($fk, $uniq('sealed under the old key')), $uid);
check($refused !== null && $refused->reason === 'level_changing',
	'the same level with another key is refused', $refused ? $refused->reason : 'it was stored');
check(lcr_opens($h->key) === $t3, 'the file still opens', substr(lcr_opens($h->key), 0, 60));

$now = new File((int)$h->key, true);
$t4 = $uniq('a save of the file as it is');
$refused = lcr_save($now, lcr_sealed_blob(DriveSealed::versionKeyFor($now), $t4), $uid, array('plain_size_bytes' => strlen($t4)));
check($refused === null && lcr_opens($h->key) === $t4, 'a save made for the file as it is goes through');
check((int)(new File((int)$h->key, true))->get('fil_plain_size_bytes') === strlen($t4), 'its plaintext size is written with it');

// A file once at Fortress stays on the anchor's file set for good, and asking a
// copy of such a file its level hands the copy the row as it is now when the
// copy no longer checks (FortressAnchorRows::verifyModel()). Bytes made from the
// copy before that are for the file as it was loaded (card 439). A store of
// this test's own, so the id it lists is nobody else's.
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
try {
	$k = $sealed($tk = $uniq('on the Fortress file set'));
	FortressAnchor::store()->addFile((int)$k->key);
	$copy = new File((int)$k->key, true);
	$fk = DriveSealed::versionKeyFor($copy);
	DriveSealed::unsealExistingFile(new File((int)$k->key, true));
	DriveSealed::sealExistingFile(new File((int)$k->key, true));
	$kb = lcr_sealed_blob($fk, $uniq('sealed under the old key, then the level asked'));
	$before = lcr_state($k->key, $copy);
	$copy->protection_level();
	check(lcr_state($k->key, $copy) === lcr_state($k->key) && $before !== lcr_state($k->key),
		'construction: asking the copy its level gives it the row as it is now', $before . ' -> ' . lcr_state($k->key, $copy));
	$refused = lcr_save($copy, $kb, $uid);
	check($refused !== null && $refused->reason === 'level_changing',
		'bytes made from the copy before that are refused all the same', $refused ? $refused->reason : 'it was stored');
	check(lcr_opens($k->key) === $tk, 'and the file still opens', substr(lcr_opens($k->key), 0, 60));
	$copy->load();
	$refused = lcr_save($copy, lcr_sealed_blob(DriveSealed::versionKeyFor($copy), $tk = $uniq('made again')), $uid, array('plain_size_bytes' => strlen($tk)));
	check($refused === null && lcr_opens($k->key) === $tk, 'made again from the copy loaded again, they are stored', $refused ? $refused->reason : '');

	// The other order: the bytes are made after the copy was handed the new
	// level, and the file then goes back to the one the copy was loaded with.
	DriveSealed::unsealExistingFile(new File((int)$k->key, true));
	$copy = new File((int)$k->key, true);
	DriveSealed::sealExistingFile(new File((int)$k->key, true));
	check($copy->get('fil_protection_level') === 'standard' && $copy->protection_level() === 'private',
		'construction: a copy loaded Standard is handed Private', lcr_state($k->key, $copy));
	$kb = lcr_sealed_blob(DriveSealed::versionKeyFor($copy), $uniq('sealed after the level was asked'));
	DriveSealed::unsealExistingFile(new File((int)$k->key, true));
	$refused = lcr_save($copy, $kb, $uid);
	check($refused !== null && $refused->reason === 'level_changing',
		'sealed bytes are refused by the file that is Standard again', $refused ? $refused->reason : 'it was stored');
	check(lcr_opens($k->key) === $tk, 'and it still opens', bin2hex(substr(lcr_opens($k->key), 0, 8)));

	// A copy out of a collection was never load()ed itself.
	DriveSealed::sealExistingFile(new File((int)$k->key, true));
	$copy = (new MultiFile(array('file_ids' => array((int)$k->key))))->first();
	$fk = DriveSealed::fileKey($copy);
	DriveSealed::unsealExistingFile(new File((int)$k->key, true));
	DriveSealed::sealExistingFile(new File((int)$k->key, true));
	$copy->protection_level();
	$refused = lcr_save($copy, lcr_sealed_blob($fk, $uniq('from a copy out of a collection')), $uid);
	check($refused !== null && $refused->reason === 'level_changing' && lcr_opens($k->key) === $tk,
		'a copy out of a collection is refused the same', $refused ? $refused->reason : 'it was stored');
} finally {
	FortressAnchorStore::useForTest(null);
}

$e1 = $plain($uniq('edited in the document editor'));
$copy = new File((int)$e1->key, true);
$head = (int)$copy->get('fil_fbb_file_blob_id');
DriveSealed::sealExistingFile(new File((int)$e1->key, true));
$rb = lcr_plain_blob($uniq('the editor saves plaintext'));
$threw = null;
try { FileVersion::replace_head_content($copy, $rb, $head); } catch (FileHeadMovedException $e) { $threw = $e; }
FileBlob::release($rb->key);
check($threw !== null && $threw->reason === 'level_changing', "the document editor's replace of a file made Private meanwhile is refused",
	$threw ? $threw->reason : 'it was stored');

// ---------------------------------------------------------------------------
section('A level change that meets a save writes nothing over it (B668)');

$a = $plain($ta = $uniq('the old content'));
$stale = new File((int)$a->key, true);
$tb = $uniq('the save that landed');
check(lcr_save(new File((int)$a->key, true), lcr_plain_blob($tb), $uid) === null, 'construction: a save lands after the raise read the file');
$threw = null;
$top = lcr_top_blob();
try { DriveSealed::sealExistingFile($stale); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null, 'the raise that read the file before the save writes nothing');
check(lcr_kept_since($top, 'raise', $ta) === 0, 'and the sealed bytes it made are given back', lcr_kept_since($top, 'raise', $ta) . ' kept');
check(lcr_opens($a->key) === $tb && lcr_level($a->key) === ProtectionLevel::STANDARD, 'the save keeps its content',
	substr(lcr_opens($a->key), 0, 60));
DriveSealed::sealExistingFile(new File((int)$a->key, true));
check(lcr_opens($a->key) === $tb && lcr_level($a->key) === ProtectionLevel::PRIVATE_, 'the next raise seals the save');

$twin_text = $uniq('shared by two files');
$b1 = $plain($twin_text);
$b2 = $plain($twin_text);
$shared = (int)$b1->get('fil_fbb_file_blob_id');
check($shared === (int)$b2->get('fil_fbb_file_blob_id'), 'construction: the two files share one blob');
$stale = new File((int)$b1->key, true);
$tc = $uniq('a save over shared bytes');
lcr_save(new File((int)$b1->key, true), lcr_plain_blob($tc), $uid);
$threw = null;
try { DriveSealed::sealExistingFile($stale); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && lcr_opens($b1->key) === $tc, 'a raise of a file whose shared head a save replaced writes nothing over the save',
	substr(lcr_opens($b1->key), 0, 60));
check(lcr_opens($b2->key) === $twin_text && lcr_counted_right($shared), 'the other file keeps the shared bytes, counted right');
DriveSealed::sealExistingFile(new File((int)$b1->key, true));
check(lcr_opens($b1->key) === $tc && lcr_opens($b2->key) === $twin_text && lcr_counted_right($shared),
	'the next raise seals the save and leaves the other file plaintext');

$s = $sealed($t_one = $uniq('sealed one'));
$stale = new File((int)$s->key, true);
$fresh = new File((int)$s->key, true);
$ts = $uniq('sealed two');
lcr_save($fresh, lcr_sealed_blob(DriveSealed::versionKeyFor($fresh), $ts), $uid);
$threw = null;
$top = lcr_top_blob();
try { DriveSealed::unsealExistingFile($stale); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && lcr_level($s->key) === ProtectionLevel::PRIVATE_ && lcr_opens($s->key) === $ts,
	'a lower that read the file before a save writes nothing, and the save still opens', substr(lcr_opens($s->key), 0, 60));
check(lcr_kept_since($top, 'lower', $t_one) === 0, 'and the opened bytes it made are given back', lcr_kept_since($top, 'lower', $t_one) . ' kept');

// A pass killed after it sealed the bytes in place and before the level: a
// Standard row over a container that carries its key wrapping.
$r = $plain($uniq('resumed'));
$rk = (new VaultCrypto())->newItemDek();
$rc = lcr_tmp('');
SealedFileContainer::sealStream(lcr_tmp('resumed bytes'), $rc, $rk);
(new FileBlob((int)$r->get('fil_fbb_file_blob_id'), true))->overwriteBytes(file_get_contents($rc));
File::recordSealedKey($r->key, new UserEncryptionVault((int)$kp['id'], true), $rk);
$stale = new File((int)$r->key, true);
$tr = $uniq('a save after the pass was killed');
lcr_save(new File((int)$r->key, true), lcr_plain_blob($tr), $uid);
$threw = null;
try { DriveSealed::sealExistingFile($stale); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && lcr_level($r->key) === ProtectionLevel::STANDARD && lcr_opens($r->key) === $tr,
	'a resumed raise whose head a save moved does not mark the save Private', lcr_level($r->key) . ' ' . substr(lcr_opens($r->key), 0, 40));

$folder = new Folder(NULL);
$folder->set('fol_usr_user_id', $uid);
$folder->set('fol_name', 'LCR_' . bin2hex(random_bytes(4)));
$folder->set('fol_protection_level', ProtectionLevel::PRIVATE_);
$folder->save(); $folder->load();
$made_folders[] = $folder->key;
$p = $plain($uniq('in a folder made Private'));
$p->set('fil_fol_folder_id', (int)$folder->key); $p->save();
$scope = new DriveFolderLevel($folder, $uid);
$scope->browserSealed((int)$p->key);   // the pass loads the file
$tp = $uniq('a save during the pass');
lcr_save(new File((int)$p->key, true), lcr_plain_blob($tp), $uid);
$moved = $scope->convertOne((int)$p->key);
$stamp = $db->query('SELECT fil_level_attempt_time FROM fil_files WHERE fil_file_id = ' . (int)$p->key)->fetchColumn();
check($moved === null && $stamp === null && lcr_level($p->key) === ProtectionLevel::STANDARD,
	'the pass leaves a file a save changed under it for the next pass, not stamped as failed', var_export($stamp, true));
$moved = (new DriveFolderLevel($folder, $uid))->convertOne((int)$p->key);
check($moved !== null && lcr_opens($p->key) === $tp && lcr_level($p->key) === ProtectionLevel::PRIVATE_,
	'the next pass seals the save');

// ---------------------------------------------------------------------------
section('A lower whose bytes match a plaintext twin shares that blob as it is');

$tt = $uniq('a twin');
$t = $plain($tt);
$twin_blob = (int)$t->get('fil_fbb_file_blob_id');
$mime = (string)(new FileBlob($twin_blob, true))->get('fbb_mime_type');
$sf = $sealed($tt);
$old_sealed = (int)$sf->get('fil_fbb_file_blob_id');
DriveSealed::unsealExistingFile(new File((int)$sf->key, true));
$after = new File((int)$sf->key, true);
check((int)$after->get('fil_fbb_file_blob_id') === $twin_blob && lcr_counted_right($twin_blob),
	'the lowered file shares the twin, counted right');
check(lcr_opens($sf->key) === $tt && lcr_opens($t->key) === $tt
	&& (string)(new FileBlob($twin_blob, true))->get('fbb_mime_type') === $mime, 'both open, and the twin keeps its type');
check(lcr_gone($old_sealed), 'the sealed blob is gone');

harness_finish();
