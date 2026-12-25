<?php
/** @joinery-test
 * name: drive_level_change_versions
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/DriveSealed.php, public_html/data/file_versions_class.php]
 */
/**
 * A Drive file's old versions across a level change (B671), and a restored
 * Private version's plaintext size (B672):
 *   - a raise seals every old version with the file, under its key, and a
 *     version restored after it opens as the file does;
 *   - a lower opens every old version with the file, and one restored after it
 *     is plaintext again;
 *   - a lower keeps the key while an old version does not open, and goes
 *     through once that version is deleted;
 *   - a version whose stored bytes are gone does not keep the file at its level;
 *   - old versions that change while a conversion reads them refuse it;
 *   - a conversion the disk has no room for is refused before it writes;
 *   - a Private version restored keeps its own plaintext size, so it opens.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
$has_session = vault_ensure_session();
harness_boot();
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
VaultUnlock::loadConsumerBootstraps();   // DriveSealed loads only through the loader
require_once(__DIR__ . '/../../lib/cloud_fixtures.php');

$db = DbConnector::get_instance()->get_db_link();
$made_files = array();
$made_folders = array();
harness_defer(function () use (&$made_files, &$made_folders) {
	$db = DbConnector::get_instance()->get_db_link();
	// Blobs left in the stand-in store come home first, so the clean-up reclaims them.
	$db->exec("UPDATE fbb_file_blobs SET fbb_storage_driver = 'local', fbb_bkt_backup_target_id = NULL, fbb_remote_key = NULL
		WHERE fbb_bkt_backup_target_id = 671671");
	foreach ($made_files as $fid) {
		if (!$db->query('SELECT 1 FROM fil_files WHERE fil_file_id = ' . (int)$fid)->fetchColumn()) continue;
		(new File((int)$fid, true))->permanent_delete();
	}
	foreach ($made_folders as $fol) {
		$f = new Folder((int)$fol, true);
		if ($f->key) { $f->permanent_delete(); }
	}
});

$owner = make_user('drvlcv_owner');
$uid = (int)$owner->key;
$kp = vault_fixture_server_vault($uid);
vault_fixture_open_window($uid, $kp['secret'], 'user', array('idle' => null, 'absolute' => null));
$scratch = harness_scratch_dir('lcv');
$opt = array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE);

function lcv_tmp($bytes) {
	global $scratch;
	$t = $scratch . '/' . bin2hex(random_bytes(6));
	file_put_contents($t, $bytes);
	return $t;
}
/** What a member reading the file gets: through the serve path's own read for a Private file. */
function lcv_opens($fid) {
	$f = new File((int)$fid, true);
	if (!$f->is_sealed()) {
		return (new FileBlob((int)$f->get('fil_fbb_file_blob_id'), true))->read_bytes();
	}
	try {
		$out = '';
		DriveSealed::openTo($f, function ($b) use (&$out) { $out .= $b; });
		return $out;
	} catch (Throwable $e) {
		return 'DOES NOT OPEN: ' . $e->getMessage();
	}
}
function lcv_level($fid) {
	return (string)DbConnector::get_instance()->get_db_link()
		->query('SELECT fil_protection_level FROM fil_files WHERE fil_file_id = ' . (int)$fid)->fetchColumn();
}
/** The file's old versions, oldest first. */
function lcv_versions($fid) {
	$out = array();
	foreach (new MultiFileVersion(array('file_id' => (int)$fid)) as $v) {
		$out[(int)$v->get('fvr_version_number')] = $v;
	}
	ksort($out);
	return array_values($out);
}
/** Are all the old versions' bytes containers (true), all plaintext (false), or mixed (null)? */
function lcv_versions_sealed($fid) {
	$seen = array();
	foreach (lcv_versions($fid) as $v) {
		$b = new FileBlob((int)$v->get('fvr_fbb_file_blob_id'), true);
		$seen[] = SealedFileContainer::looksSealed($b->filesystem_path('original'));
	}
	return count(array_unique($seen)) === 1 ? $seen[0] : null;
}
function lcv_counted_right($fid) {
	$db = DbConnector::get_instance()->get_db_link();
	$ids = array((int)(new File((int)$fid, true))->get('fil_fbb_file_blob_id'));
	foreach (lcv_versions($fid) as $v) { $ids[] = (int)$v->get('fvr_fbb_file_blob_id'); }
	foreach (array_unique($ids) as $id) {
		$count = (int)$db->query('SELECT fbb_reference_count FROM fbb_file_blobs WHERE fbb_file_blob_id = ' . $id)->fetchColumn();
		$held = (int)$db->query('SELECT (SELECT COUNT(*) FROM fil_files WHERE fil_fbb_file_blob_id = ' . $id . ')
			+ (SELECT COUNT(*) FROM fvr_file_versions WHERE fvr_fbb_file_blob_id = ' . $id . ')')->fetchColumn();
		if ($count !== $held) return false;
	}
	return true;
}
/** Are none of these blobs stored any more (their last reference went)? */
function lcv_gone(array $ids) {
	$in = implode(',', array_map('intval', $ids));
	return (int)DbConnector::get_instance()->get_db_link()->query('SELECT COUNT(*) FROM fbb_file_blobs WHERE fbb_file_blob_id IN (' . $in . ')')->fetchColumn() === 0;
}
function lcv_top_blob() {
	return (int)DbConnector::get_instance()->get_db_link()->query('SELECT COALESCE(MAX(fbb_file_blob_id), 0) FROM fbb_file_blobs')->fetchColumn();
}
/**
 * Blobs a conversion of any of $texts stored since $top and kept. Another
 * session's suite may convert files of its own at the same moment, so they are
 * told by what they hold: a raise's (raise_...) by the length of the container
 * of a text, a lower's (lower_...) by its hash.
 */
function lcv_kept_since($top, $tag, array $texts) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare('SELECT COUNT(*) FROM fbb_file_blobs WHERE fbb_file_blob_id > ? AND fbb_stored_name LIKE ? AND '
		. ($tag === 'raise' ? 'fbb_size_bytes = ?' : 'fbb_sha256 = ?'));
	$n = 0;
	foreach ($texts as $text) {
		$q->execute(array((int)$top, $tag . '\\_%', $tag === 'raise' ? SealedFileContainer::cipherSizeFor(strlen($text)) : hash('sha256', $text)));
		$n += (int)$q->fetchColumn();
	}
	return $n;
}
// Of a random length too, which tells one run's containers from another's (lcv_kept_since()).
$uniq = function ($label) { return $label . ' ' . bin2hex(random_bytes(8)) . str_repeat('.', random_int(0, 9999)); };
$plain = function ($text) use ($uid, $opt, &$made_files) {
	$f = File::createFromBytes($text, 'p' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', $uid, $opt);
	$made_files[] = $f->key;
	return new File((int)$f->key, true);
};
$sealed = function ($text) use ($uid, $opt, &$made_files) {
	$f = DriveSealed::createSealedFile(lcv_tmp($text), 'n' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', $uid, $opt);
	$made_files[] = $f->key;
	return new File((int)$f->key, true);
};
/** A new version, made as the upload paths make one for the file as it is now. */
function lcv_save($fid, $text, $uid) {
	$f = new File((int)$fid, true);
	if ($f->is_sealed()) {
		$out = lcv_tmp('');
		SealedFileContainer::sealStream(lcv_tmp($text), $out, DriveSealed::versionKeyFor($f));
		FileVersion::save_new_content($f, FileBlob::createFromPath($out, 'application/octet-stream', true), $uid,
			array('plain_size_bytes' => strlen($text)));
	} else {
		FileVersion::save_new_content($f, FileBlob::createFromPath(lcv_tmp($text), 'text/plain', true), $uid);
	}
}

// ---------------------------------------------------------------------------
section('A raise seals the old versions with the file (B671)');

$afolder = new Folder(NULL);
$afolder->set('fol_usr_user_id', $uid);
$afolder->set('fol_name', 'lcv_' . bin2hex(random_bytes(4)));
$afolder->set('fol_protection_level', ProtectionLevel::STANDARD);
$afolder->save();
$afolder->load();
$made_folders[] = (int)$afolder->key;
$a = $plain($a1 = $uniq('raise one'));
$a->set('fil_fol_folder_id', $afolder->key);
$a->save();
lcv_save($a->key, $a2 = $uniq('raise two, longer than the first'), $uid);
lcv_save($a->key, $a3 = $uniq('raise three'), $uid);
check(DriveSealed::transitionBacklog($afolder->key, ProtectionLevel::PRIVATE_)['bytes'] === strlen($a1) + strlen($a2) + strlen($a3),
	'the work a raise has left counts the old versions');
check(count(lcv_versions($a->key)) === 2 && lcv_versions_sealed($a->key) === false, 'construction: two plaintext old versions');
$plain_blobs = array_map(function ($v) { return (int)$v->get('fvr_fbb_file_blob_id'); }, lcv_versions($a->key));
DriveSealed::sealExistingFile(new File((int)$a->key, true));
check(lcv_level($a->key) === ProtectionLevel::PRIVATE_ && lcv_opens($a->key) === $a3, 'the file is Private and opens');
check(lcv_versions_sealed($a->key) === true, 'no old version is left in plaintext on disk');
$sizes = array_map(function ($v) { return $v->get('fvr_plain_size_bytes'); }, lcv_versions($a->key));
check($sizes === array(strlen($a1), strlen($a2)), 'each records its plaintext size', json_encode($sizes));
check(lcv_counted_right($a->key), 'every blob is counted right');
check(lcv_gone($plain_blobs), 'the plaintext the old versions were is no longer stored');
$oldest = lcv_versions($a->key)[0];
check(FileVersion::restore_version(new File((int)$a->key, true), $oldest, $uid) && lcv_opens($a->key) === $a1,
	'the oldest version restored opens as it was', substr(lcv_opens($a->key), 0, 60));

// ---------------------------------------------------------------------------
section('A lower opens the old versions with the file (B671)');

$s = $sealed($s1 = $uniq('lower one'));
lcv_save($s->key, $s2 = $uniq('lower two, longer than the first'), $uid);
lcv_save($s->key, $s3 = $uniq('lower three'), $uid);
check(count(lcv_versions($s->key)) === 2 && lcv_versions_sealed($s->key) === true, 'construction: two sealed old versions');
DriveSealed::unsealExistingFile(new File((int)$s->key, true));
check(lcv_level($s->key) === ProtectionLevel::STANDARD && lcv_opens($s->key) === $s3, 'the file is Standard and reads back');
check(lcv_versions_sealed($s->key) === false, 'no old version is left sealed under the key the lower dropped');
check(lcv_counted_right($s->key), 'every blob is counted right');
$oldest = lcv_versions($s->key)[0];
check(FileVersion::restore_version(new File((int)$s->key, true), $oldest, $uid) && lcv_opens($s->key) === $s1,
	'the oldest version restored reads as it was', substr(lcv_opens($s->key), 0, 60));

// ---------------------------------------------------------------------------
section('A Private version restored keeps its own plaintext size (B672)');

$r = $sealed($r1 = $uniq('short'));
lcv_save($r->key, $r2 = $uniq('a version a good deal longer than the one before it'), $uid);
$oldest = lcv_versions($r->key)[0];
check(FileVersion::restore_version(new File((int)$r->key, true), $oldest, $uid) && lcv_opens($r->key) === $r1,
	'a shorter version restored opens', substr(lcv_opens($r->key), 0, 80));
check((int)(new File((int)$r->key, true))->get('fil_plain_size_bytes') === strlen($r1), 'the row says its size');
$back = lcv_versions($r->key)[0];
check(FileVersion::restore_version(new File((int)$r->key, true), $back, $uid) && lcv_opens($r->key) === $r2,
	'and the content it replaced, restored again, opens too', substr(lcv_opens($r->key), 0, 80));
check((int)(new File((int)$r->key, true))->get('fil_plain_size_bytes') === strlen($r2), 'and the row says its size again');

// ---------------------------------------------------------------------------
section('A lower keeps the key while an old version does not open');

$k = $sealed($uniq('kept one'));
lcv_save($k->key, $k2 = $uniq('kept two'), $uid);
$bad = lcv_versions($k->key)[0];
(new FileBlob((int)$bad->get('fvr_fbb_file_blob_id'), true))
	->overwriteBytes(SealedFileContainer::sealBytes('sealed under a key this file never had', random_bytes(32)));
$top = lcv_top_blob();
$threw = null;
try { DriveSealed::unsealExistingFile(new File((int)$k->key, true)); } catch (Throwable $e) { $threw = $e; }
$kf = new File((int)$k->key, true);
check($threw instanceof DriveSealedException && stripos($threw->getMessage(), 'keeps its key') !== false,
	'the lower is refused, saying why', $threw ? $threw->getMessage() : 'it went through');
check($kf->is_sealed() && (string)$kf->get('fil_sealed_key') !== '' && lcv_opens($k->key) === $k2, 'the file is still Private, its key kept, and opens');
check(lcv_kept_since($top, 'lower', array($k2)) === 0, 'the bytes it opened are given back', lcv_kept_since($top, 'lower', array($k2)) . ' kept');
FileVersion::delete_versions($kf, (int)$bad->key);
DriveSealed::unsealExistingFile(new File((int)$k->key, true));
check(lcv_level($k->key) === ProtectionLevel::STANDARD && lcv_opens($k->key) === $k2, 'with that version deleted, the lower goes through');

// A container cut short by whole blocks still opens every block it has left:
// only the plaintext size the version recorded tells it from the file.
$big = $sealed(str_repeat('b', SealedFileContainer::CHUNK_BYTES + 1000));
lcv_save($big->key, $uniq('the head after a big version'), $uid);
$cut = lcv_versions($big->key)[0];
$cut_path = (new FileBlob((int)$cut->get('fvr_fbb_file_blob_id'), true))->filesystem_path('original');
$fh = fopen($cut_path, 'r+b');
ftruncate($fh, SealedFileContainer::cipherSizeFor(SealedFileContainer::CHUNK_BYTES));
fclose($fh);
clearstatcache(true, $cut_path);
$threw = null;
try { DriveSealed::unsealExistingFile(new File((int)$big->key, true)); } catch (Throwable $e) { $threw = $e; }
check($threw instanceof DriveSealedException && (new File((int)$big->key, true))->is_sealed(),
	'a lower is refused, key kept, where an old version is shorter than it was sealed at', $threw ? $threw->getMessage() : 'it went through');

// ---------------------------------------------------------------------------
section('A version whose stored bytes are gone does not keep the file at its level');

foreach (array('raise' => $plain, 'lower' => $sealed) as $way => $make) {
	$g = $make($uniq('its bytes went'));
	lcv_save($g->key, $g2 = $uniq('kept'), $uid);
	lcv_save($g->key, $g3 = $uniq('the head'), $uid);
	FileBlob::release((int)lcv_versions($g->key)[0]->get('fvr_fbb_file_blob_id'));
	$threw = null;
	try {
		$way === 'raise' ? DriveSealed::sealExistingFile(new File((int)$g->key, true)) : DriveSealed::unsealExistingFile(new File((int)$g->key, true));
	} catch (Throwable $e) { $threw = $e; }
	check($threw === null && lcv_level($g->key) === ($way === 'raise' ? ProtectionLevel::PRIVATE_ : ProtectionLevel::STANDARD) && lcv_opens($g->key) === $g3,
		'a ' . $way . ' goes through', $threw ? $threw->getMessage() : lcv_level($g->key));
	$kept = lcv_versions($g->key)[1];
	check(FileVersion::restore_version(new File((int)$g->key, true), $kept, $uid) && lcv_opens($g->key) === $g2,
		'and the version beside it was converted', substr(lcv_opens($g->key), 0, 60));
}

// ---------------------------------------------------------------------------
section('A conversion the disk has no room for is refused before it writes');

$n = $plain($n1 = $uniq('no room one'));
lcv_save($n->key, $n2 = $uniq('no room two'), $uid);
$need = strlen($n1) + strlen($n2);
$top = lcv_top_blob();
DiskSpace::readWith(function () use ($need) { return DiskSpace::DEFAULT_FLOOR_BYTES + $need - 1; });
harness_defer(function () { DiskSpace::readWith(null); });
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$n->key, true)); } catch (Throwable $e) { $threw = $e; }
check($threw instanceof DriveSealedException && strpos($threw->getMessage(), 'disk space') !== false && lcv_level($n->key) === ProtectionLevel::STANDARD
	&& lcv_opens($n->key) === $n2, 'one byte short: refused, saying why, the file as it was', $threw ? $threw->getMessage() : 'it went through');
check(lcv_kept_since($top, 'raise', array($n1, $n2)) === 0, 'and nothing was stored');
DiskSpace::readWith(function () use ($need) { return DiskSpace::DEFAULT_FLOOR_BYTES + $need; });
DriveSealed::sealExistingFile(new File((int)$n->key, true));
DiskSpace::readWith(null);
check(lcv_level($n->key) === ProtectionLevel::PRIVATE_ && lcv_versions_sealed($n->key) === true, 'with room for the file and its old version it goes through');

// ---------------------------------------------------------------------------
section('Old versions that change while a conversion reads them refuse it');

/** Stands in for the file store; runs $during once, the first time it is read from. */
class LcvStore extends InMemoryBlobDriver {
	public $during = null;
	public function get(string $remote_key, string $local_path): void {
		parent::get($remote_key, $local_path);
		if ($this->during !== null) {
			$fn = $this->during;
			$this->during = null;
			$fn();
		}
	}
}
$store = new LcvStore();
CloudStorageDriverFactory::$test_drivers[671671] = $store;
$c = $plain($c1 = $uniq('changing one'));
lcv_save($c->key, $c2 = $uniq('changing two'), $uid);
lcv_save($c->key, $c3 = $uniq('changing three'), $uid);
list($first, $second) = lcv_versions($c->key);
$fb = new FileBlob((int)$first->get('fvr_fbb_file_blob_id'), true);
$rkey = 'b671-site/' . $fb->get('fbb_stored_name');
$store->objects[$rkey] = (string)file_get_contents($fb->filesystem_path('original'));
$db->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_bkt_backup_target_id = 671671, fbb_remote_key = ? WHERE fbb_file_blob_id = ?")
	->execute(array($rkey, (int)$fb->key));
@unlink($fb->filesystem_path('original'));
$cf = new File((int)$c->key, true);
$store->during = function () use ($cf, $second) { FileVersion::delete_versions($cf, (int)$second->key); };
$top = lcv_top_blob();
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$c->key, true)); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && lcv_level($c->key) === ProtectionLevel::STANDARD && lcv_opens($c->key) === $c3,
	'a raise whose old versions were deleted from while it read them writes nothing');
check(lcv_kept_since($top, 'raise', array($c1, $c3)) === 0, 'and keeps none of the sealed bytes it made', lcv_kept_since($top, 'raise', array($c1, $c3)) . ' kept');
DriveSealed::sealExistingFile(new File((int)$c->key, true));
check(lcv_level($c->key) === ProtectionLevel::PRIVATE_ && count(lcv_versions($c->key)) === 1 && lcv_versions_sealed($c->key) === true,
	'the next raise seals the file and the version left');

// The same with a version the pass had already sealed: only the write itself,
// under the file's hold, can see that one go.
$d = $plain($d1 = $uniq('changing again one'));
lcv_save($d->key, $d2 = $uniq('changing again two'), $uid);
lcv_save($d->key, $d3 = $uniq('changing again three'), $uid);
list($first, $second) = lcv_versions($d->key);
$sb = new FileBlob((int)$second->get('fvr_fbb_file_blob_id'), true);
$rkey = 'b671-site/' . $sb->get('fbb_stored_name');
$store->objects[$rkey] = (string)file_get_contents($sb->filesystem_path('original'));
$db->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_bkt_backup_target_id = 671671, fbb_remote_key = ? WHERE fbb_file_blob_id = ?")
	->execute(array($rkey, (int)$sb->key));
@unlink($sb->filesystem_path('original'));
$df = new File((int)$d->key, true);
$store->during = function () use ($df, $first) { FileVersion::delete_versions($df, (int)$first->key); };
$top = lcv_top_blob();
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$d->key, true)); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && lcv_level($d->key) === ProtectionLevel::STANDARD && lcv_opens($d->key) === $d3
	&& count(lcv_versions($d->key)) === 1 && lcv_versions_sealed($d->key) === false,
	'a raise that sealed a version deleted before its write writes nothing');
check(lcv_kept_since($top, 'raise', array($d1, $d2, $d3)) === 0 && lcv_counted_right($d->key), 'and keeps none of the sealed bytes it made',
	lcv_kept_since($top, 'raise', array($d1, $d2, $d3)) . ' kept');

// A version deleted while its own bytes were on their way: they do not arrive.
$h = $plain($uniq('deleted under way one'));
lcv_save($h->key, $h2 = $uniq('deleted under way two'), $uid);
$own = lcv_versions($h->key)[0];
$hb = new FileBlob((int)$own->get('fvr_fbb_file_blob_id'), true);
$rkey = 'b671-site/' . $hb->get('fbb_stored_name');
$store->objects[$rkey] = (string)file_get_contents($hb->filesystem_path('original'));
$db->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_bkt_backup_target_id = 671671, fbb_remote_key = ? WHERE fbb_file_blob_id = ?")
	->execute(array($rkey, (int)$hb->key));
@unlink($hb->filesystem_path('original'));
$hf = new File((int)$h->key, true);
$store->during = function () use ($hf, $own) {
	FileVersion::delete_versions($hf, (int)$own->key);
	throw new RuntimeException('no such object');
};
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$h->key, true)); } catch (Throwable $x) { $threw = $x; }
check($threw instanceof FileHeadMovedException, 'a raise that could not read a version because it was deleted is no failure: the versions moved',
	$threw ? get_class($threw) . ' ' . $threw->getMessage() : 'it went through');

// And the head itself: another pass finished with the file first, and the bytes
// this one was reading went.
$m = $plain($mt = $uniq('two passes'));
$late = new File((int)$m->key, true);
DriveSealed::sealExistingFile(new File((int)$m->key, true));
$threw = null;
try { DriveSealed::sealExistingFile($late); } catch (Throwable $x) { $threw = $x; }
check($threw instanceof FileHeadMovedException && lcv_opens($m->key) === $mt, 'a raise that comes second to another is no failure either',
	$threw ? get_class($threw) . ' ' . $threw->getMessage() : 'it went through');

// And a save that lands while the versions are read: the head moved too.
$e = $plain($e1 = $uniq('saved during one'));
lcv_save($e->key, $e2 = $uniq('saved during two'), $uid);
lcv_save($e->key, $e3 = $uniq('saved during three'), $uid);
$ev = lcv_versions($e->key)[1];
$eb = new FileBlob((int)$ev->get('fvr_fbb_file_blob_id'), true);
$rkey = 'b671-site/' . $eb->get('fbb_stored_name');
$store->objects[$rkey] = (string)file_get_contents($eb->filesystem_path('original'));
$db->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_bkt_backup_target_id = 671671, fbb_remote_key = ? WHERE fbb_file_blob_id = ?")
	->execute(array($rkey, (int)$eb->key));
@unlink($eb->filesystem_path('original'));
$store->during = function () use ($e, $uid, &$e4) { lcv_save($e->key, $e4 = 'saved during four ' . bin2hex(random_bytes(8)), $uid); };
$top = lcv_top_blob();
$threw = null;
try { DriveSealed::sealExistingFile(new File((int)$e->key, true)); } catch (FileHeadMovedException $x) { $threw = $x; }
check($threw !== null && lcv_level($e->key) === ProtectionLevel::STANDARD && lcv_opens($e->key) === $e4 && count(lcv_versions($e->key)) === 3,
	'a raise during which a save landed writes nothing, and the save keeps its content');
check(lcv_kept_since($top, 'raise', array($e1, $e2, $e3)) === 0 && lcv_counted_right($e->key), 'and the raise keeps none of the sealed bytes it made',
	lcv_kept_since($top, 'raise', array($e1, $e2, $e3)) . ' kept');

harness_finish();
