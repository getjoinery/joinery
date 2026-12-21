<?php
/** @joinery-test
 * name: blob_layer
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * File blob layer functional test (specs/file_blob_layer.md).
 *
 * Exercises the refcounted fbb_file_blobs layer through the File model:
 *   - createFromUpload / createFromBytes mint a blob and link the file
 *   - dedup (same sha256 + size + is_private) retains the existing blob, writes
 *     no second physical file, and gives the secondary its own fil_name
 *   - dedup scoping: same bytes public vs private = two blobs
 *   - visibility flip at refcount 1 moves the blob's bytes between dirs
 *   - copy-on-write split at refcount > 1 gives the changed file its own blob
 *   - release at refcount 0 deletes the original + variants + the blob row;
 *     a still-referenced blob survives
 *   - resize decodes once for every size, turns an EXIF-rotated photo upright
 *     by pixels, leaves the original as uploaded, and records a refused decode
 *     so a thumbnail request does not try again
 *
 * Self-cleaning: every fixture File is permanently deleted in finally.
 *
 * @version 1.5.0 - a record whose bytes are gone: bytes_present(), icon thumbnail, blank avatar
 * @version 1.4.1 - a signal-killed decoder child records nothing
 * @version 1.4.0 - one decode, upright variants, untouched original, refusal record
 * @version 1.3.0
 */

if (php_sapi_name() !== 'cli') {
	echo "This test must be run from the command line.\n";
	exit(1);
}

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));

/** A GD-generated PNG big enough that resize() produces real variants. The
 *  seed pixel makes each call's bytes distinct so unrelated fixtures don't
 *  dedup onto each other. */
function make_png($seed = 0) {
	$im = imagecreatetruecolor(64, 48);
	imagefilledrectangle($im, 0, 0, 63, 47, imagecolorallocate($im, 30, 120, 200));
	imagefilledrectangle($im, 10, 10, 30, 30, imagecolorallocate($im, 240, 200, 40));
	imagesetpixel($im, 0, 0, imagecolorallocate($im, $seed % 256, ($seed * 7) % 256, ($seed * 13) % 256));
	ob_start();
	imagepng($im);
	$data = ob_get_clean();
	return $data;
}

$made = array(); // Files to tear down
$track = function ($f) use (&$made) { if ($f && $f->key) { $made[] = $f; } return $f; };

/** Physical path of a blob's original, checking both dirs. */
function blob_original_path(FileBlob $b) {
	$settings = Globalvars::get_instance();
	$restricted = $settings->get_setting('upload_dir');
	$fast = dirname($restricted) . '/static_files/uploads';
	$name = $b->get('fbb_stored_name');
	foreach (array($fast . '/' . $name, $restricted . '/' . $name) as $p) {
		if (is_file($p)) return $p;
	}
	return null;
}

try {
	// =============================================================
	section('createFromBytes → blob row + link');
	$bytes = 'blob-layer-' . bin2hex(random_bytes(8)); // unique non-image payload
	$f1 = $track(File::createFromBytes($bytes, 'doc_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	check($f1 && $f1->key, 'file created');
	$blob_id = $f1->get('fil_fbb_file_blob_id');
	check(!empty($blob_id), 'file links a blob (fil_fbb_file_blob_id set)');
	$b1 = new FileBlob((int)$blob_id, true);
	check($b1->key && (int)$b1->get('fbb_reference_count') === 1, 'blob refcount is 1');
	check($f1->get('fil_name') === $b1->get('fbb_stored_name'), 'fresh upload: fil_name == fbb_stored_name');
	check(is_file(blob_original_path($b1)), 'physical bytes on disk under stored name');
	check(hash('sha256', $bytes) === $b1->get('fbb_sha256'), 'blob sha256 matches content');
	check((int)$b1->get('fbb_size_bytes') === strlen($bytes), 'blob size matches content');
	check($f1->read_bytes('original') === $bytes, 'read_bytes returns the content through the blob');

	// =============================================================
	section('dedup hit retains, no second physical file');
	$before_count = (int)(new MultiFileBlob(array('sha256' => hash('sha256', $bytes))))->count();
	$f2 = $track(File::createFromBytes($bytes, 'dup_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	$b2 = $f2->_blob();
	check((int)$b2->key === (int)$b1->key, 'dedup: secondary references the same blob');
	$b1r = new FileBlob((int)$b1->key, true);
	check((int)$b1r->get('fbb_reference_count') === 2, 'dedup: refcount bumped to 2');
	$after_count = (int)(new MultiFileBlob(array('sha256' => hash('sha256', $bytes))))->count();
	check($after_count === $before_count, 'dedup: no new blob row created');
	check($f2->get('fil_name') !== $b2->get('fbb_stored_name'), 'secondary fil_name differs from shared stored_name');
	check($f2->read_bytes('original') === $bytes, 'secondary serves the shared bytes');

	// =============================================================
	section('dedup scoping: same bytes public vs private = two blobs');
	$fp = $track(File::createFromBytes($bytes, 'priv_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array('fil_private' => true)));
	$bp = $fp->_blob();
	check((int)$bp->key !== (int)$b1->key, 'private upload of same bytes gets its own blob');
	check($bp->is_private_bool() === true, 'private blob is_private = true');
	check($b1->is_private_bool() === false, 'public blob is_private = false');

	// =============================================================
	section('visibility flip at refcount 1 moves bytes');
	$img_bytes = make_png(101);
	$fi = $track(File::createFromBytes($img_bytes, 'flip_' . bin2hex(random_bytes(4)) . '.png', 'image/png', 1, array()));
	$fi->resize();
	$bi = $fi->_blob();
	check((int)$bi->get('fbb_reference_count') === 1, 'flip fixture: refcount 1');
	check(!$bi->is_private_bool(), 'flip fixture: starts public');
	$fast_dir = dirname(Globalvars::get_instance()->get_setting('upload_dir')) . '/static_files/uploads';
	$restricted_dir = Globalvars::get_instance()->get_setting('upload_dir');
	$stored = $bi->get('fbb_stored_name');
	check(is_file($fast_dir . '/' . $stored), 'flip fixture: bytes in fast dir while public');
	// Make it private → blob flips at refcount 1.
	$fi->set('fil_private', true);
	$fi->save();
	$bi_after = new FileBlob((int)$bi->key, true);
	check($bi_after->is_private_bool() === true, 'flip: blob is now private');
	check(is_file($restricted_dir . '/' . $stored), 'flip: bytes moved to restricted dir');
	check(!is_file($fast_dir . '/' . $stored), 'flip: bytes no longer in fast dir');
	check((int)$bi_after->key === (int)$bi->key, 'flip: same blob (no split at refcount 1)');

	// =============================================================
	section('copy-on-write split at refcount > 1');
	$cow_bytes = 'cow-' . bin2hex(random_bytes(8));
	$c1 = $track(File::createFromBytes($cow_bytes, 'cow_a_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	$c2 = $track(File::createFromBytes($cow_bytes, 'cow_b_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	$shared_blob_id = (int)$c1->get('fil_fbb_file_blob_id');
	check((int)$c2->get('fil_fbb_file_blob_id') === $shared_blob_id, 'cow: both files share one blob');
	check((int)(new FileBlob($shared_blob_id, true))->get('fbb_reference_count') === 2, 'cow: shared refcount 2');
	// Change restriction on c1 → COW split (not a flip of the shared blob).
	$c1->set('fil_private', true);
	$c1->save();
	$c1_blob = $c1->_blob();
	check((int)$c1_blob->key !== $shared_blob_id, 'cow: changed file got a NEW blob');
	check($c1_blob->is_private_bool() === true, 'cow: new blob is private');
	$shared_after = new FileBlob($shared_blob_id, true);
	check((int)$shared_after->get('fbb_reference_count') === 1, 'cow: old blob decremented to 1');
	check($shared_after->is_private_bool() === false, 'cow: old (shared) blob stays public');
	$c2_reload = new File((int)$c2->key, true);
	check((int)$c2_reload->get('fil_fbb_file_blob_id') === $shared_blob_id, 'cow: untouched sibling still points at old blob');
	check($c2_reload->read_bytes('original') === $cow_bytes, 'cow: sibling still serves its bytes');
	check($c1->read_bytes('original') === $cow_bytes, 'cow: split file serves identical bytes');

	// =============================================================
	section('release: refcount decrement, delete at zero');
	// A dedicated 2-reference blob; delete one → blob survives, other → reclaimed.
	$rel_bytes = make_png(202); // image so variants exist to reclaim
	$r1 = File::createFromBytes($rel_bytes, 'rel_a_' . bin2hex(random_bytes(4)) . '.png', 'image/png', 1, array());
	$r1->resize();
	$r2 = File::createFromBytes($rel_bytes, 'rel_b_' . bin2hex(random_bytes(4)) . '.png', 'image/png', 1, array());
	$rel_blob_id = (int)$r1->get('fil_fbb_file_blob_id');
	check((int)$r2->get('fil_fbb_file_blob_id') === $rel_blob_id, 'release: two files share the blob');
	$rel_blob = new FileBlob($rel_blob_id, true);
	$orig_path = blob_original_path($rel_blob);
	require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
	$variant_path = dirname($orig_path) . '/' . array_key_first(ImageSizeRegistry::get_sizes()) . '/' . $rel_blob->get('fbb_stored_name');
	check(is_file($orig_path), 'release: original bytes present before delete');

	// Delete the first reference → blob survives, bytes stay.
	$r1->permanent_delete();
	$after1 = new FileBlob($rel_blob_id, true);
	$still_there = false;
	$chk = DbConnector::get_instance()->get_db_link()->prepare('SELECT fbb_reference_count FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
	$chk->execute(array($rel_blob_id));
	$rc = $chk->fetchColumn();
	check($rc !== false && (int)$rc === 1, 'release: refcount drops to 1, blob survives');
	check(is_file($orig_path), 'release: bytes retained while a reference remains');

	// Delete the last reference → blob row + bytes gone.
	$r2->permanent_delete();
	$chk->execute(array($rel_blob_id));
	check($chk->fetchColumn() === false, 'release-at-zero: blob row deleted');
	check(!is_file($orig_path), 'release-at-zero: original bytes deleted');
	check(!is_file($variant_path), 'release-at-zero: image variant deleted');

	// =============================================================
	section('replace_bytes isolates a dedup-shared blob (seal-corruption guard)');
	// Two byte-identical private files dedup onto one blob. Rewriting one
	// (as sealing an attachment does) must NOT touch the sibling's bytes.
	$seal_bytes = 'seal-' . bin2hex(random_bytes(8));
	$s1 = $track(File::createFromBytes($seal_bytes, 's1_' . bin2hex(random_bytes(4)) . '.bin', 'application/octet-stream', 1, array('fil_private' => true)));
	$s2 = $track(File::createFromBytes($seal_bytes, 's2_' . bin2hex(random_bytes(4)) . '.bin', 'application/octet-stream', 1, array('fil_private' => true)));
	$seal_blob_id = (int)$s1->get('fil_fbb_file_blob_id');
	check((int)$s2->get('fil_fbb_file_blob_id') === $seal_blob_id, 'seal: two identical private files share one blob');
	check((int)(new FileBlob($seal_blob_id, true))->get('fbb_reference_count') === 2, 'seal: shared refcount 2');
	$cipher1 = 'CIPHERTEXT-ONE-' . bin2hex(random_bytes(12));
	check($s1->replace_bytes($cipher1) === true, 'seal: replace_bytes succeeds');
	$s1_blob = $s1->_blob();
	check((int)$s1_blob->key !== $seal_blob_id, 'seal: rewritten file split off its own blob');
	check($s1->read_bytes('original') === $cipher1, 'seal: rewritten file serves the new bytes');
	$s2_reload = new File((int)$s2->key, true);
	check((int)$s2_reload->get('fil_fbb_file_blob_id') === $seal_blob_id, 'seal: sibling still on the original blob');
	check($s2_reload->read_bytes('original') === $seal_bytes, 'seal: sibling bytes UNCHANGED (no cross-corruption)');
	check((int)(new FileBlob($seal_blob_id, true))->get('fbb_reference_count') === 1, 'seal: original blob decremented to 1');

	// A rewritten blob is no longer a dedup target (bytes no longer describe a
	// shareable original), so its hash is cleared and its size updated.
	$s1_blob_reload = new FileBlob((int)$s1_blob->key, true);
	check($s1_blob_reload->get('fbb_sha256') === null, 'seal: rewritten blob hash cleared');
	check((int)$s1_blob_reload->get('fbb_size_bytes') === strlen($cipher1), 'seal: rewritten blob size updated to ciphertext length');
	$s3 = $track(File::createFromBytes($seal_bytes, 's3_' . bin2hex(random_bytes(4)) . '.bin', 'application/octet-stream', 1, array('fil_private' => true)));
	check((int)$s3->get('fil_fbb_file_blob_id') === $seal_blob_id, 'seal: identical plaintext dedups onto the intact original, never the rewritten blob');

	// =============================================================
	section('soft-delete of the last public reference flips shared bytes private (exposure guard)');
	$pub_bytes = 'pub-' . bin2hex(random_bytes(8));
	$p1 = $track(File::createFromBytes($pub_bytes, 'p1_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	$p2 = $track(File::createFromBytes($pub_bytes, 'p2_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array()));
	$pub_blob_id = (int)$p1->get('fil_fbb_file_blob_id');
	check((int)$p2->get('fil_fbb_file_blob_id') === $pub_blob_id, 'pub-del: two public files share one blob');
	$pub_stored = (new FileBlob($pub_blob_id, true))->get('fbb_stored_name');
	check(is_file($fast_dir . '/' . $pub_stored), 'pub-del: shared bytes start in the fast-serve dir');
	// One reference soft-deleted, a live public sibling remains → bytes stay public.
	$p1->soft_delete();
	check(is_file($fast_dir . '/' . $pub_stored), 'pub-del: bytes stay public while a live public sibling remains');
	check(!(new FileBlob($pub_blob_id, true))->is_private_bool(), 'pub-del: blob still public with a live referrer');
	// Last public reference soft-deleted → bytes must leave the world-served dir.
	$p2->soft_delete();
	$pub_after = new FileBlob($pub_blob_id, true);
	check($pub_after->is_private_bool() === true, 'pub-del: blob flipped private once no public referrer remains');
	check(!is_file($fast_dir . '/' . $pub_stored), 'pub-del: bytes left the fast-serve dir');
	check(is_file($restricted_dir . '/' . $pub_stored), 'pub-del: bytes moved to the restricted dir');

	// =============================================================
	section('a refused insert leaves no blob nothing points at');
	// The fresh blob is inserted already counting the reference the file row is
	// about to hold. If that row is refused -- two uploads racing for one name,
	// where the partial unique index refuses the loser, which callers turn into
	// a polite 'name taken' -- the count has to come back down. A blob left at
	// refcount 1 with nothing referencing it is never reclaimed: the bytes sit
	// on disk forever, keep counting against the owner's quota, and cannot be
	// reached by anybody. Observed live: 46 such blobs, 22 MB, on the soak rig.
	$clash_owner = 1;
	$clash_title = 'clash_' . bin2hex(random_bytes(6)) . '.txt';
	// Everything below is judged against rows this section makes. A database
	// that already carries leaked blobs from before the fix is a fact about its
	// history, not a regression in this change, and asserting over the whole
	// table would make the test report that history forever.
	$blob_watermark = (int)DbConnector::get_instance()->get_db_link()
		->query('SELECT COALESCE(MAX(fbb_file_blob_id), 0) FROM fbb_file_blobs')->fetchColumn();
	$drive_restrictions = array('fil_source' => File::SOURCE_DRIVE, 'fil_private' => true);
	$first = $track(File::createFromBytes(
		'clash-a-' . bin2hex(random_bytes(8)), $clash_title, 'text/plain', $clash_owner, $drive_restrictions));
	check($first && $first->key, 'refused-insert: the first drive file of that name is created');

	$dblink = DbConnector::get_instance()->get_db_link();
	$max_blob_before = (int)$dblink->query('SELECT COALESCE(MAX(fbb_file_blob_id), 0) FROM fbb_file_blobs')->fetchColumn();
	$blobs_before = (int)$dblink->query('SELECT COUNT(*) FROM fbb_file_blobs')->fetchColumn();

	// Different bytes, so this mints a fresh blob rather than deduping onto the
	// first one -- the leak is about a blob with no other referrer to fall back on.
	$refused = false;
	try {
		File::createFromBytes(
			'clash-b-' . bin2hex(random_bytes(8)), $clash_title, 'text/plain', $clash_owner, $drive_restrictions);
	} catch (Exception $e) {
		$refused = (strpos($e->getMessage(), '23505') !== false);
	}
	check($refused, 'refused-insert: a second drive file of the same name is refused by the unique index');

	$q = $dblink->prepare('SELECT fbb_file_blob_id, fbb_reference_count, fbb_stored_name, fbb_is_private
	                         FROM fbb_file_blobs WHERE fbb_file_blob_id > ?');
	$q->execute(array($max_blob_before));
	$stranded = $q->fetchAll(PDO::FETCH_ASSOC);
	check(count($stranded) === 0,
		'refused-insert: no blob row survives the refused insert'
		. (count($stranded) ? ' (stranded: ' . json_encode($stranded) . ')' : ''));

	$blobs_after = (int)$dblink->query('SELECT COUNT(*) FROM fbb_file_blobs')->fetchColumn();
	check($blobs_after === $blobs_before, 'refused-insert: the blob count is unchanged');

	foreach ($stranded as $row) {
		$leaked = new FileBlob((int)$row['fbb_file_blob_id'], true);
		check(!$leaked->key || blob_original_path($leaked) === null,
			'refused-insert: no physical bytes left behind');
	}

	// The invariant the leak violates, stated directly: no live blob may exist
	// that nothing references. Scoped to this section's own rows.
	$oq = $dblink->prepare(
		'SELECT COUNT(*) FROM fbb_file_blobs b
		  WHERE fbb_reference_count > 0
		    AND fbb_file_blob_id > ?
		    AND NOT EXISTS (SELECT 1 FROM fil_files f WHERE f.fil_fbb_file_blob_id = b.fbb_file_blob_id)
		    AND NOT EXISTS (SELECT 1 FROM fvr_file_versions v WHERE v.fvr_fbb_file_blob_id = b.fbb_file_blob_id)');
	$oq->execute(array($blob_watermark));
	$orphans = (int)$oq->fetchColumn();
	check($orphans === 0, "refused-insert: no blob this section made is referenced by nothing (found $orphans)");

	// =============================================================
	section('a version save reads the head it is demoting, not a caller stale copy');
	// The demotion used to take the head from whatever the CALLER had loaded.
	// Two uploads finishing at once therefore both saw the same head, both filed
	// a version row against it, and both repointed the file -- so the content
	// that won the first race was left referenced by nothing: stored on disk,
	// still counted against the owner, reachable by nobody. That is the shape of
	// the loss seen on the soak rig (run 203, blob 30948).
	//
	// Reproduced without threads: hold a File object across another writer's
	// save, then hand that stale object to a save of its own.
	$stale_title = 'stale_' . bin2hex(random_bytes(6)) . '.txt';
	$drive_only = array('fil_source' => File::SOURCE_DRIVE, 'fil_private' => true);
	$sf = $track(File::createFromBytes('stale-h-' . bin2hex(random_bytes(8)), $stale_title, 'text/plain', 1, $drive_only));
	check($sf && $sf->key, 'stale-head: the contended file exists');

	$stale_watermark = (int)DbConnector::get_instance()->get_db_link()
		->query('SELECT COALESCE(MAX(fbb_file_blob_id), 0) FROM fbb_file_blobs')->fetchColumn();

	// The caller's copy, read now and used later -- the other writer moves the
	// head out from under it in between.
	$stale_copy = new File((int)$sf->key, true);

	// A blob straight from the ingest path: refcount 1, held by nobody -- exactly
	// what an upload has in hand when it calls save_new_content. Using a donor
	// FILE instead would leave a second referrer and hide the whole defect.
	$mint_blob = function ($tag) {
		$tmp = tempnam(sys_get_temp_dir(), 'blobconc_');
		file_put_contents($tmp, $tag . '-' . bin2hex(random_bytes(12)));
		return FileBlob::createFromPath($tmp, 'text/plain', true);
	};
	$blob_x = $mint_blob('stale-x');
	$blob_y = $mint_blob('stale-y');
	check((int)$blob_x->get('fbb_reference_count') === 1 && (int)$blob_y->get('fbb_reference_count') === 1,
		'stale-head: each incoming blob arrives counting one reference and held by nobody');

	// Writer one: a save through a freshly loaded object. The head becomes X.
	$fresh_copy = new File((int)$sf->key, true);
	FileVersion::save_new_content($fresh_copy, $blob_x, 1);
	$mid = new File((int)$sf->key, true);
	check((int)$mid->get('fil_fbb_file_blob_id') === (int)$blob_x->key, 'stale-head: the first save moved the head to X');

	// Writer two: the same save, driven from the copy loaded before writer one.
	FileVersion::save_new_content($stale_copy, $blob_y, 1);
	$after = new File((int)$sf->key, true);
	check((int)$after->get('fil_fbb_file_blob_id') === (int)$blob_y->key, 'stale-head: the second save moved the head to Y');

	// X must not have been stranded. Either a version row still holds it (when
	// versions are retained) or it was released and reclaimed (at depth 0) --
	// what must never happen is a live blob nothing points at.
	$sq = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT fbb_file_blob_id, fbb_reference_count FROM fbb_file_blobs b
		  WHERE fbb_reference_count > 0
		    AND fbb_file_blob_id > ?
		    AND NOT EXISTS (SELECT 1 FROM fil_files f WHERE f.fil_fbb_file_blob_id = b.fbb_file_blob_id)
		    AND NOT EXISTS (SELECT 1 FROM fvr_file_versions v WHERE v.fvr_fbb_file_blob_id = b.fbb_file_blob_id)');
	$sq->execute(array($stale_watermark));
	$stale_orphans = $sq->fetchAll(PDO::FETCH_ASSOC);
	check(count($stale_orphans) === 0,
		'stale-head: the overtaken content is not left referenced by nothing'
		. (count($stale_orphans) ? ' (stranded: ' . json_encode($stale_orphans) . ')' : ''));

	// =============================================================
	section('resize decodes once, upright, and keeps the original as uploaded (specs/image_decode_memory.md)');
	// A 3000x2000 JPEG whose EXIF says orientation 6 (phone portrait): red
	// mark top-left of the stored pixels, which upright is top-right.
	$oim = imagecreatetruecolor(3000, 2000);
	imagefill($oim, 0, 0, imagecolorallocate($oim, 255, 255, 255));
	imagefilledrectangle($oim, 0, 0, 599, 399, imagecolorallocate($oim, 255, 0, 0));
	imagesetpixel($oim, 2999, 1999, imagecolorallocate($oim, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
	ob_start(); imagejpeg($oim, null, 90); $ojpeg = ob_get_clean(); unset($oim);
	$tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', 6) . "\0\0" . pack('V', 0);
	$app1 = "Exif\0\0" . $tiff;
	$ojpeg = substr($ojpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($ojpeg, 2);
	$fo = $track(File::createFromBytes($ojpeg, 'orient_' . bin2hex(random_bytes(4)) . '.jpg', 'image/jpeg', 1, array()));
	$bo = $fo->_blob();
	ImageDecoder::$decode_count = 0;
	check($fo->resize() === true, 'orient: resize succeeds');
	check(ImageDecoder::$decode_count === 1, 'orient: ONE decode for every registered size', ImageDecoder::$decode_count . ' decodes');
	check(hash('sha256', (string)$fo->read_bytes('original')) === hash('sha256', $ojpeg), 'orient: the stored original is byte-for-byte the upload (EXIF kept, nothing re-saved)');
	// Upright the frame is 2000x3000 and the mark is its top-right 400x600.
	// Each variant is cut from that frame with resize()'s own geometry (a crop
	// takes the centred box of the target's aspect), so where the mark lands —
	// or that it is cut away, as a 16:9 hero band from the middle is — follows.
	$upright = 0; $sizes_seen = 0; $detail = array();
	foreach (ImageSizeRegistry::get_sizes() as $key => $cfg) {
		$vp = dirname(blob_original_path($bo)) . '/' . $key . '/' . $bo->get('fbb_stored_name');
		if (!is_file($vp)) continue;
		$sizes_seen++;
		$vi = imagecreatefromjpeg($vp);
		$w = imagesx($vi); $h = imagesy($vi);
		$FW = 2000; $FH = 3000; $sx = 0; $sy = 0; $sw = $FW; $sh = $FH;
		if ($cfg['crop'] && $cfg['width'] > 0 && $cfg['height'] > 0) {
			if (($FW / $cfg['width']) < ($FH / $cfg['height'])) { $sw = $FW; $sh = (int)floor($cfg['height'] * $FW / $cfg['width']); $sy = (int)(($FH - $sh) / 2); }
			else { $sw = (int)ceil($cfg['width'] * $FH / $cfg['height']); $sh = $FH; $sx = (int)(($FW - $sw) / 2); }
		}
		$mx0 = max(0.0, (1600 - $sx) / $sw); $mx1 = min(1.0, (2000 - $sx) / $sw);
		$my0 = max(0.0, (0 - $sy) / $sh);    $my1 = min(1.0, (600 - $sy) / $sh);
		$visible = ($mx1 - $mx0 > 0.02) && ($my1 - $my0 > 0.02);
		$px = $visible ? ($mx0 + $mx1) / 2 : 0.95;
		$py = $visible ? ($my0 + $my1) / 2 : 0.03;
		$c = imagecolorat($vi, (int)($w * $px), (int)($h * $py));
		$r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $bl = $c & 255;
		$is_red = ($r > 180 && $g < 90 && $bl < 90);
		$ok = $visible ? $is_red : !$is_red;
		if ($ok) $upright++;
		$detail[] = $key . ':' . $w . 'x' . $h . ($visible ? ' mark' : ' cut') . ($ok ? '' : ' WRONG');
		unset($vi);
	}
	check($sizes_seen > 0 && $upright === $sizes_seen, 'orient: every variant shows the mark where an upright frame puts it (turned by pixels, not by a tag)', implode(', ', $detail));

	// A decode the ceiling refuses: the original stays, the refusal is on the
	// blob, and a thumbnail request does not decode again.
	ImageDecoder::set_ceiling_for_tests(1);   // a 1600x1200 PNG is 7 MB of pixels
	$rim = imagecreatetruecolor(1600, 1200);
	imagesetpixel($rim, 0, 0, imagecolorallocate($rim, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
	ob_start(); imagepng($rim, null, 1); $rpng = ob_get_clean(); unset($rim);
	$fr = $track(File::createFromBytes($rpng, 'refuse_' . bin2hex(random_bytes(4)) . '.png', 'image/png', 1, array()));
	$br = $fr->_blob();
	ImageDecoder::$decode_count = 0;
	check($fr->resize() === false, 'refused: resize returns false');
	check(ImageDecoder::$decode_count === 0, 'refused: nothing was decoded');
	$rl = $br->last_resize_refusal();
	check(is_array($rl) && $rl['transient'] === false && strpos($rl['why'], 'saved as uploaded') !== false,
		'refused: the request that met it can read why, and that it will stand', json_encode($rl));
	check($fr->variant_refusal() !== null && strpos($fr->variant_refusal(), 'saved as uploaded') !== false, 'refused: the reason is on the file, in words', (string)$fr->variant_refusal());
	check((new FileBlob((int)$br->key, true))->is_variant_refused(), 'refused: and recorded on the blob row');
	check(is_file(blob_original_path($br)), 'refused: the original is kept');
	check($fr->ensure_variant(array_key_first(ImageSizeRegistry::get_sizes())) === false && ImageDecoder::$decode_count === 0,
		'refused: a thumbnail request neither decodes nor retries');
	ImageDecoder::set_ceiling_for_tests(null);
	check($fr->resize() === false, 'refused: a raised ceiling alone does not retry (the record holds)');
	check($fr->resize_for_upload() === $fr->variant_refusal(),
		'refused: an upload\'s warning is the recorded reason, whose words say the photo was kept', (string)$fr->resize_for_upload());
	$br->clear_variant_refusal();
	check($fr->resize() === true && !(new FileBlob((int)$br->key, true))->is_variant_refused(), 'refused: clearing the record (what regenerate does) retries and succeeds, clearing it');

	// A decode stopped for time is refused for a day: the machine may only
	// have been busy, and a retry on every view would hold a worker each time.
	$failure = new ReflectionMethod('ImageCutter', 'failure');
	$late = $failure->invoke(null, 'timed out', 1048576);
	check($late->retry_after === 86400 && !$late->transient, 'late: a decode stopped for time may be tried again in a day', $late->getMessage());
	$damaged = $failure->invoke(null, 'exit 1', 1048576);
	check($damaged->retry_after === 0 && !$damaged->transient, 'late: a damaged picture\'s refusal stands', $damaged->getMessage());
	(new ReflectionMethod('FileBlob', '_record_variant_refusal'))->invoke($br, $late->getMessage(), $late->retry_after);
	$bl = new FileBlob((int)$br->key, true);
	check($bl->variant_refusal() === $late->getMessage() && $bl->resize() === false, 'late: until then it is refused, with the reason');
	FileBlob::updateColumns((int)$br->key, array('fbb_variant_retry_time' => gmdate('Y-m-d H:i:s', time() - 5)));
	$bl = new FileBlob((int)$br->key, true);
	check(!$bl->is_variant_refused(), 'late: after it, it is not');
	$bl->delete_resized();
	$first = array_key_first(ImageSizeRegistry::get_sizes());
	$session_was = $_SESSION ?? array();
	$_SESSION['usr_user_id'] = null; $_SESSION['permission'] = 0; $_SESSION['loggedin'] = 0;
	check(is_string($bl->ensure_variant($first)), 'late: and a visitor\'s view makes the size');
	$_SESSION = $session_was;
	$bl = new FileBlob((int)$br->key, true);
	check((string)$bl->get('fbb_variant_refused') === '' && !$bl->get('fbb_variant_retry_time'), 'late: which clears the refusal and its time');

	// A decoder child killed by a signal (the kernel's OOM killer) is a
	// transient refusal: nothing is recorded, so the next attempt decodes.
	$scratch = harness_scratch_dir('blob_layer');
	$killer = $scratch . '/djpeg_killed.sh';
	file_put_contents($killer, "#!/bin/sh\nkill -9 \$\$\n");
	chmod($killer, 0755);
	ImageDecoder::set_djpeg_for_tests($killer);
	$kim = imagecreatetruecolor(3000, 2000);   // 3000 wide: shrunk to 6/8, so the child runs
	imagesetpixel($kim, 1, 1, imagecolorallocate($kim, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
	ob_start(); imagejpeg($kim, null, 80); $kjpeg = ob_get_clean(); unset($kim);
	$ft = $track(File::createFromBytes($kjpeg, 'killed_' . bin2hex(random_bytes(4)) . '.jpg', 'image/jpeg', 1, array()));
	$bt = $ft->_blob();
	check($ft->resize() === false, 'killed: resize returns false');
	check($ft->variant_refusal() === null && !(new FileBlob((int)$bt->key, true))->is_variant_refused(), 'killed: nothing is recorded on the blob');
	$tl = $bt->last_resize_refusal();
	check(is_array($tl) && $tl['transient'] === true, 'killed: the request that met it can still read why, marked transient', json_encode($tl));
	$tw = (string)$ft->resize_for_upload();
	check(strpos($tw, 'The photo was saved, but its sizes could not be made just now. ') === 0 && strpos($tw, 'tried again') !== false,
		'killed: an upload\'s warning says the photo was saved and is tried again, though nothing is recorded (docker-prod, 2026-12-02: the photo card said nothing)', $tw);
	ImageDecoder::set_djpeg_for_tests('');
	check($ft->resize_for_upload() === null && $bt->last_resize_refusal() === null, 'killed: the next attempt (here, without djpeg) succeeds, and its upload warns of nothing');
	check($ft->resize() === true, 'killed: the next attempt (here, without djpeg) succeeds');
	ImageDecoder::set_djpeg_for_tests(null);

	section('a type that could not be asked is asked again when the bytes next arrive');
	// The type is asked outside this process. When nobody answers, the blob is
	// kept as unknown bytes; the same bytes arriving later must not inherit
	// that for good (reviewer2 B9).
	$down = $scratch . '/file_down.sh';
	file_put_contents($down, "#!/bin/sh\nexit 3\n");
	chmod($down, 0755);
	$words = "notes that were stored while nobody could be asked\n" . bin2hex(random_bytes(12)) . "\n";
	MimeSniffer::$file_override = $down;
	$fu = $track(File::createFromBytes($words, 'unasked_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array('fil_private' => true)));
	MimeSniffer::$file_override = null;
	check($fu->get('fil_type') === 'application/octet-stream' && $fu->_blob()->get('fbb_mime_type') === 'application/octet-stream',
		'unasked: the file and its blob are kept as unknown bytes, not as what the browser claimed', (string)$fu->get('fil_type'));
	$fv = $track(File::createFromBytes($words, 'asked_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', 1, array('fil_private' => true)));
	check((int)$fv->_blob()->key === (int)$fu->_blob()->key, 'unasked: the same bytes reuse the blob');
	check($fv->get('fil_type') === 'text/plain' && (new FileBlob((int)$fu->_blob()->key, true))->get('fbb_mime_type') === 'text/plain',
		'unasked: and this time the type is asked, answered and kept', (string)$fv->get('fil_type'));
	check((new File((int)$fu->key, true))->get('fil_type') === 'text/plain', 'unasked: the earlier file is corrected too');

	section('a record whose bytes are gone says so');
	$fm = $track(File::createFromBytes(make_png(9101), 'gone_' . bin2hex(random_bytes(4)) . '.png', 'image/png', 1, array()));
	$owner = new User(NULL);
	$owner->set('usr_pic_picture_id', $fm->key);
	check($fm->bytes_present(), 'a stored file has its bytes');
	check(strpos($fm->thumbnail_html('avatar'), '/uploads/avatar/') !== false, 'and its thumbnail is the image');
	check($owner->get_picture_link() === $fm->get_url('avatar'), 'and a profile photo shows it');
	@unlink($fm->get_filesystem_path('original'));
	$fm = new File((int)$fm->key, true);
	check(!$fm->bytes_present(), 'with the original removed from disk, the file has no bytes');
	check(strpos($fm->thumbnail_html('avatar'), '/uploads/') === false && strpos($fm->thumbnail_html('avatar'), 'jy-thumb-icon') !== false,
		'its thumbnail is the type icon, not a link that 404s');
	check($owner->get_picture_link() === '/assets/images/blank-avatar.png', 'a profile photo without bytes is the blank avatar');
	check(LibraryFunctions::format_bytes(193) === '193 bytes' && LibraryFunctions::format_bytes(24576) === '24 KB'
		&& LibraryFunctions::format_bytes(2516582) === '2.4 MB', 'sizes read as people read them');

} finally {
	ImageDecoder::set_ceiling_for_tests(null);
	ImageDecoder::set_djpeg_for_tests(null);
	foreach ($made as $f) {
		if ($f && $f->key) {
			$reload = new File((int)$f->key, true);
			if ($reload->key) {
				$reload->permanent_delete();
			}
		}
	}
	echo "cleanup: fixtures removed\n";
}

harness_finish();
