<?php
/** @joinery-test
 * name: drive_versions
 * tier: db
 * env: dev-only
 * needs: [site-data]
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
require_once(PathHelper::getIncludePath('data/file_versions_class.php'));
require_once(PathHelper::getIncludePath('data/drive_usage_class.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));

/** Ingest arbitrary bytes as a fresh private blob (refcount 1). */
function make_blob($bytes) {
	$tmp = tempnam(sys_get_temp_dir(), 'drvver_');
	file_put_contents($tmp, $bytes);
	return FileBlob::createFromPath($tmp, 'application/octet-stream', true);
}
function version_count($file_id) {
	$m = new MultiFileVersion(array('file_id' => $file_id));
	return $m->count_all();
}
function head_blob($file_id) {
	$f = new File((int)$file_id, true);
	return (int)$f->get('fil_fbb_file_blob_id');
}

/**
 * A blob's declared reference count next to the rows that actually reference it.
 *
 * The whole point of the count is to answer "may these bytes go?", and only two
 * kinds of row ever hold one: the head on fil_files, and a version row. So the
 * count is either exactly the number of those rows or it is wrong, and wrong in
 * either direction costs something real -- too high and the bytes are pinned for
 * good, still charged to the owner and reachable by nobody; too low and they are
 * deleted out from under a row that still points at them.
 */
function blob_ledger($blob_id) {
	$dblink = DbConnector::get_instance()->get_db_link();
	$q = $dblink->prepare(
		'SELECT b.fbb_reference_count,
		        (SELECT COUNT(*) FROM fil_files f WHERE f.fil_fbb_file_blob_id = b.fbb_file_blob_id)
		      + (SELECT COUNT(*) FROM fvr_file_versions v WHERE v.fvr_fbb_file_blob_id = b.fbb_file_blob_id)
		   FROM fbb_file_blobs b WHERE b.fbb_file_blob_id = ?');
	$q->execute(array((int)$blob_id));
	$r = $q->fetch(PDO::FETCH_NUM);
	return $r ? array('count' => (int)$r[0], 'referrers' => (int)$r[1]) : null;
}
function check_ledger($blob_id, $what) {
	$l = blob_ledger($blob_id);
	if ($l === null) { check(true, "$what: blob $blob_id is gone (nothing referenced it)"); return; }
	check($l['count'] === $l['referrers'],
		"$what: blob $blob_id counted " . $l['count'] . ', referenced by ' . $l['referrers']);
}

$made_files = array();
harness_defer(function () use (&$made_files) {
	foreach ($made_files as $fid) {
		$f = new File((int)$fid, true);
		if ($f->key) { $f->permanent_delete(); }
	}
});

// Enroll the user in a tier with a nonzero versioning depth.
$dblink = DbConnector::get_instance()->get_db_link();
$grp_id = $dblink->query("SELECT sbt_grp_group_id FROM sbt_subscription_tiers WHERE (sbt_features->>'drive_versioning_depth')::int > 0 AND sbt_delete_time IS NULL LIMIT 1")->fetchColumn();
if (!$grp_id) {
	// No deployment is obliged to ship a tier that keeps versions, and skipping
	// left this whole suite dark on any that does not -- including dev, where
	// the version code is actually edited. The suite provisions the condition it
	// needs instead, and takes it away again on the way out.
	section('Setup');
	$suffix = bin2hex(random_bytes(4));
	$gq = $dblink->prepare("INSERT INTO grp_groups (grp_name, grp_category) VALUES (?, ?) RETURNING grp_group_id");
	$gq->execute(array('drive-versions-test-' . $suffix, 'subscription'));
	$grp_id = (int)$gq->fetchColumn();
	harness_register_row('grp_groups', 'grp_group_id', $grp_id);

	$tq = $dblink->prepare(
		"INSERT INTO sbt_subscription_tiers
		   (sbt_grp_group_id, sbt_tier_level, sbt_name, sbt_display_name, sbt_features, sbt_is_active)
		 VALUES (?, ?, ?, ?, ?::jsonb, TRUE) RETURNING sbt_subscription_tier_id");
	$tq->execute(array($grp_id, 900, 'drive-versions-test-' . $suffix, 'Drive Versions Test',
		json_encode(array('drive_versioning_depth' => 3))));
	harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', (int)$tq->fetchColumn());
	check($grp_id > 0, 'provisioned a tier that keeps versions, since this deployment ships none');
}

$user = make_user('driveversions');
$ins = $dblink->prepare("INSERT INTO grm_group_members (grm_grp_group_id, grm_foreign_key_id) VALUES (?, ?) RETURNING grm_group_member_id");
$ins->execute(array((int)$grp_id, (int)$user->key));
harness_register_row('grm_group_members', 'grm_group_member_id', $ins->fetchColumn());

$depth = (int)SubscriptionTier::getUserFeature($user->key, 'drive_versioning_depth', 0);
check($depth > 0, 'test user has a versioning depth of ' . $depth);

$session = SessionControl::get_instance();
$session->set_api_user($user->key);
harness_defer(function () use ($session) { $session->clear_api_user(); });

// ---------------------------------------------------------------------------
section('version create + usage recompute');

$file = File::createFromBytes('v1-' . bin2hex(random_bytes(6)), 'doc.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $file->key;
$b1 = (int)$file->get('fil_fbb_file_blob_id');
DriveUsage::recompute($user->key);

$b2 = make_blob('v2-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content($file, $b2, $user->key);
DriveUsage::recompute($user->key);
check(head_blob($file->key) === (int)$b2->key, 'head is the new blob after save_new_content');
check(version_count($file->key) === 1, 'one version row exists (the old head)');

$b3 = make_blob('v3-' . bin2hex(random_bytes(30)));
FileVersion::save_new_content($file, $b3, $user->key);
DriveUsage::recompute($user->key);
check(head_blob($file->key) === (int)$b3->key, 'head advanced to v3');
check(version_count($file->key) === 2, 'two version rows exist');

// Usage equals the recomputed sum of head + version blob sizes.
$usage = DriveUsage::for_user($user->key);
$expected = (int)$dblink->query("SELECT COALESCE(SUM(b.fbb_size_bytes),0) FROM fil_files f JOIN fbb_file_blobs b ON b.fbb_file_blob_id=f.fil_fbb_file_blob_id WHERE f.fil_usr_user_id=" . (int)$user->key)->fetchColumn()
          + (int)$dblink->query("SELECT COALESCE(SUM(fvr_size_bytes),0) FROM fvr_file_versions WHERE fvr_usr_user_id=" . (int)$user->key)->fetchColumn();
check((int)$usage->get('dru_bytes_used') === $expected, 'usage = head + versions bytes (' . $expected . ')');

// ---------------------------------------------------------------------------
section('the listing says what each version holds');

// Without a content hash a client can list a file's history and still not know
// which entry holds the bytes it is looking for. The sync client's no-loss check
// asks exactly that question of every superseded version, so an export carrying
// only sizes and timestamps makes a whole class of data loss unfalsifiable.
require_once(PathHelper::getIncludePath('logic/drive_versions_logic.php'));
$listing = drive_versions_logic(array('file_id' => (int)$file->key));
$rows = $listing->data['versions'] ?? array();
check(count($rows) === 2, 'the listing returns both versions');

$listed_hashes = array();
foreach ($rows as $row) {
	check(array_key_exists('content_sha256', $row), 'version ' . $row['version_number'] . ' reports a content hash');
	$listed_hashes[] = $row['content_sha256'];
}
$actual_hashes = $dblink->query(
	"SELECT b.fbb_sha256 FROM fvr_file_versions v JOIN fbb_file_blobs b ON b.fbb_file_blob_id = v.fvr_fbb_file_blob_id
	  WHERE v.fvr_fil_file_id = " . (int)$file->key . " ORDER BY v.fvr_version_number DESC"
)->fetchAll(PDO::FETCH_COLUMN);
check($listed_hashes === $actual_hashes, 'the hashes are the ones the versions actually point at, newest first');
check(count(array_unique(array_filter($listed_hashes))) === 2, 'the two versions hold different content');

// ---------------------------------------------------------------------------
section('version restore');

// Restore the oldest version (blob b1). The current head (b3) demotes to a version.
$oldest = null;
$vs = new MultiFileVersion(array('file_id' => $file->key), array('fvr_version_number' => 'ASC'));
$vs->load();
foreach ($vs as $v) { if ((int)$v->get('fvr_fbb_file_blob_id') === $b1) { $oldest = $v; break; } }
check($oldest !== null, 'found the version holding the original blob');

FileVersion::restore_version($file, $oldest, $user->key);
DriveUsage::recompute($user->key);
check(head_blob($file->key) === $b1, 'restore promoted the original blob to head');
check(version_count($file->key) === 2, 'still two versions after restore (head demoted, restored consumed)');

// ---------------------------------------------------------------------------
section('prune to versioning depth');

// Push well past the retained depth; prune must cap the version count.
for ($i = 0; $i < $depth + 3; $i++) {
	$nb = make_blob('bump-' . $i . '-' . bin2hex(random_bytes(10)));
	FileVersion::save_new_content($file, $nb, $user->key);
}
DriveUsage::recompute($user->key);
check(version_count($file->key) === $depth, 'version count is capped at the depth (' . $depth . ')');

// The head + exactly $depth versions should be all that bills against usage.
$blob_refs = (int)$dblink->query("SELECT COUNT(*) FROM fvr_file_versions WHERE fvr_fil_file_id=" . (int)$file->key)->fetchColumn();
check($blob_refs === $depth, 'exactly ' . $depth . ' version rows remain');

// ---------------------------------------------------------------------------
section('a demotion reads the head it is demoting, not a caller stale copy');

// Two uploads finishing at once both used to read the head from whatever the
// CALLER had loaded, so both filed a version row against the SAME blob and the
// second silently overwrote the head the first had just installed -- leaving
// that content referenced by nothing. On the soak rig, which keeps versions,
// this left 1,432 files holding one blob in two version rows.
$race = File::createFromBytes('race-' . bin2hex(random_bytes(6)), 'race.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $race->key;
$race_head = (int)$race->get('fil_fbb_file_blob_id');

// The copy a slower writer is still holding while a faster one commits.
$stale = new File((int)$race->key, true);

$blob_x = make_blob('race-x-' . bin2hex(random_bytes(10)));
$blob_y = make_blob('race-y-' . bin2hex(random_bytes(10)));

FileVersion::save_new_content(new File((int)$race->key, true), $blob_x, $user->key);
check(head_blob($race->key) === (int)$blob_x->key, 'race: the first save installed X as the head');

FileVersion::save_new_content($stale, $blob_y, $user->key);
check(head_blob($race->key) === (int)$blob_y->key, 'race: the second save installed Y as the head');

$dupq = $dblink->prepare(
	"SELECT COUNT(*) FROM (
	    SELECT fvr_fbb_file_blob_id FROM fvr_file_versions
	     WHERE fvr_fil_file_id = ?
	     GROUP BY fvr_fbb_file_blob_id HAVING COUNT(*) > 1) d");
$dupq->execute(array((int)$race->key));
check((int)$dupq->fetchColumn() === 0, 'race: no blob was demoted twice');

$holdq = $dblink->prepare('SELECT COUNT(*) FROM fvr_file_versions WHERE fvr_fil_file_id = ? AND fvr_fbb_file_blob_id = ?');
$holdq->execute(array((int)$race->key, (int)$blob_x->key));
check((int)$holdq->fetchColumn() === 1, 'race: the head the second save overtook is held by a version row');

$holdq->execute(array((int)$race->key, $race_head));
check((int)$holdq->fetchColumn() === 1, 'race: and so is the head the first save overtook');

// ---------------------------------------------------------------------------
section('concurrent demotions of one file, for real');

// The section above reproduces the race single-threaded, which proves the head
// is read fresh but not that the row is actually held. This races real
// processes: N workers each ingest their own blob and demote the same file at
// the same instant. Without the hold they interleave between reading the head
// and repointing the file, and two of them demote the same blob while the head
// one of them installed is left referenced by nothing.
if (!function_exists('proc_open')) {
	harness_skip('proc_open disabled -- cannot spawn concurrent workers');
} else {
	$hot = File::createFromBytes('hot-' . bin2hex(random_bytes(6)), 'hot.txt', 'text/plain', $user->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$made_files[] = $hot->key;
	$first_head = (int)$hot->get('fil_fbb_file_blob_id');

	$worker_src = <<<'WORKER'
<?php
$root = '__ROOT__';
require_once($root . '/includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
require_once(PathHelper::getIncludePath('data/file_versions_class.php'));

$file_id = (int)($argv[1] ?? 0);
$user_id = (int)($argv[2] ?? 0);
$start   = (float)($argv[3] ?? 0);
$tag     = (string)($argv[4] ?? 'x');

// Ingested BEFORE the barrier so the race is over the demotion, not over
// hashing bytes. This is the blob an upload would arrive holding.
$tmp = tempnam(sys_get_temp_dir(), 'hotblob_');
file_put_contents($tmp, 'hot-' . $tag . '-' . str_repeat($tag, 64));
$blob = FileBlob::createFromPath($tmp, 'text/plain', true);

// Each worker holds its own copy of the file, read before the race -- exactly
// the stale copy a real request would be carrying.
$file = new File($file_id, TRUE);

while (microtime(true) < $start) { /* spin */ }

try {
	FileVersion::save_new_content($file, $blob, $user_id);
	fwrite(STDOUT, "RESULT:OK:" . (int)$blob->key . "
");
} catch (\Throwable $e) {
	fwrite(STDOUT, "RESULT:FAIL:" . (int)$blob->key . ":" . $e->getMessage() . "
");
}
WORKER;
	$worker_src = str_replace('__ROOT__', PathHelper::getRootDir(), $worker_src);
	$worker_path = harness_scratch_dir('drive_versions') . '/hot_blob_worker.php';
	file_put_contents($worker_path, $worker_src);
	@chmod($worker_path, 0666);

	$N = 6;
	$descriptors = array(1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$env = getenv();
	$env['PATH'] = getenv('PATH');
	$start_at = microtime(true) + 2.0;
	$procs = array(); $pipes = array(); $out = array();
	for ($i = 0; $i < $N; $i++) {
		$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker_path)
			. ' ' . (int)$hot->key . ' ' . (int)$user->key
			. ' ' . sprintf('%.6f', $start_at) . ' ' . chr(97 + $i);
		$procs[$i] = proc_open($cmd, $descriptors, $pipes[$i], null, $env);
	}
	$blob_ids = array(); $ok_blobs = array(); $failed = array();
	for ($i = 0; $i < $N; $i++) {
		if (!is_resource($procs[$i])) { continue; }
		$out[$i] = stream_get_contents($pipes[$i][1]);
		fclose($pipes[$i][1]); fclose($pipes[$i][2]);
		proc_close($procs[$i]);
		if (preg_match('/RESULT:(OK|FAIL):(\d+):?(.*)/', (string)$out[$i], $m)) {
			$blob_ids[] = (int)$m[2];
			if ($m[1] === 'OK') { $ok_blobs[] = (int)$m[2]; }
			else { $failed[] = substr(trim($m[3]), 0, 70); }
		}
	}
	check(count($blob_ids) === $N, "race: all $N workers reported (" . count($blob_ids) . ')');
	// A refused demotion is a legitimate outcome under contention -- the caller
	// retries. What must never happen is silent corruption of the bookkeeping.
	echo '  (workers: ' . count($ok_blobs) . ' saved, ' . count($failed) . ' refused'
		. (count($failed) ? ': ' . implode(' | ', array_unique($failed)) : '') . ")\n";

	// Whatever order they landed in, the bookkeeping must be consistent: no blob
	// demoted twice, and every blob that was ever the head is either the head now
	// or held by exactly one version row.
	$dq = $dblink->prepare(
		"SELECT COUNT(*) FROM (
		    SELECT fvr_fbb_file_blob_id FROM fvr_file_versions
		     WHERE fvr_fil_file_id = ?
		     GROUP BY fvr_fbb_file_blob_id HAVING COUNT(*) > 1) d");
	$dq->execute(array((int)$hot->key));
	check((int)$dq->fetchColumn() === 0, 'race: no blob was demoted twice under real contention');

	// Not 'every blob is still a version' -- prune legitimately deletes past the
	// retained depth, and a refused worker's blob is the CALLER's to release.
	// The invariant that holds regardless: none of these blobs may end up live
	// with nothing referencing it, which is the shape a lost demotion leaves.
	$stranded = array();
	foreach (array_merge(array($first_head), $blob_ids) as $bid) {
		$sq = $dblink->prepare(
			'SELECT COUNT(*) FROM fbb_file_blobs b
			  WHERE b.fbb_file_blob_id = ? AND b.fbb_reference_count > 0
			    AND NOT EXISTS (SELECT 1 FROM fil_files f WHERE f.fil_fbb_file_blob_id = b.fbb_file_blob_id)
			    AND NOT EXISTS (SELECT 1 FROM fvr_file_versions v WHERE v.fvr_fbb_file_blob_id = b.fbb_file_blob_id)');
		$sq->execute(array($bid));
		if ((int)$sq->fetchColumn() > 0) { $stranded[] = $bid; }
	}
	// A blob whose worker was REFUSED never reached save_new_content's bookkeeping,
	// so it is the caller's to release and not this invariant's business.
	$stranded = array_values(array_diff($stranded, array_diff($blob_ids, $ok_blobs)));
	check(count($stranded) === 0, 'race: no blob that was demoted is left referenced by nothing'
		. (count($stranded) ? ' (stranded: ' . implode(',', $stranded) . ')' : ''));
}

// ---------------------------------------------------------------------------
section('a blob is counted exactly once for every row that references it');

// Saving content the file ALREADY has is the case worth walking. Every ingest
// path dedups, so the "new" blob handed to save_new_content can be the very blob
// the file is already pointing at -- and then the two halves of its bookkeeping,
// "the version takes over the head's reference" and "the new head arrives with
// its own", are talking about one reference, not two.
$lfile = File::createFromBytes('same-' . bin2hex(random_bytes(6)), 'same.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $lfile->key;
$lb = (int)$lfile->get('fil_fbb_file_blob_id');
check_ledger($lb, 'a fresh file');

$same_bytes = 'identical-' . bin2hex(random_bytes(10));
$lfile2 = File::createFromBytes($same_bytes, 'twin.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $lfile2->key;
$shared = (int)$lfile2->get('fil_fbb_file_blob_id');
check_ledger($shared, 'a second file on its own blob');

// Now save those same bytes as a new version of the first file. Whether this
// dedups onto $shared or mints a fresh blob, the ledger has to add up.
$dup = make_blob($same_bytes);
FileVersion::save_new_content($lfile, $dup, $user->key);
check_ledger((int)$dup->key, 'after saving content another file already holds');
check_ledger($lb, 'the demoted head');

// And the sharpest one: save the file the very bytes it is already holding.
$echo_bytes = 'echo-' . bin2hex(random_bytes(10));
$efile = File::createFromBytes($echo_bytes, 'echo.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $efile->key;
$eb = (int)$efile->get('fil_fbb_file_blob_id');
$again = make_blob($echo_bytes);
FileVersion::save_new_content($efile, $again, $user->key);
check_ledger($eb, 'after saving a file the bytes it already had');
check_ledger((int)$again->key, 'and the blob that came back from the ingest');

// A restore puts a past version back at the head and consumes its row.
$rfile = File::createFromBytes('r1-' . bin2hex(random_bytes(6)), 'restore.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $rfile->key;
$rb1 = (int)$rfile->get('fil_fbb_file_blob_id');
$rb2 = make_blob('r2-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content($rfile, $rb2, $user->key);
$vm = new MultiFileVersion(array('file_id' => $rfile->key));
$oldest = null;
foreach ($vm as $v) { $oldest = $v; }
if ($oldest) {
	FileVersion::restore_version(new File((int)$rfile->key, true), $oldest, $user->key);
	check_ledger($rb1, 'after restoring an earlier version');
	check_ledger((int)$rb2->key, 'and the head it displaced');
} else {
	check(false, 'a version row to restore should exist');
}

// ---------------------------------------------------------------------------
section('a delete lets go of the head the file has, not the one it was loaded with');

// permanent_delete reads the head from whatever the caller loaded, and a file
// object can be minutes old by the time somebody deletes it. If a new version
// landed in between, that in-memory head is the blob a VERSION row now holds --
// so the delete releases a reference belonging to a row it is not deleting, and
// never releases the head it is. One blob goes down twice, the other never goes
// down at all: pinned bytes nobody can reach, and counted bytes something still
// points at.
//
// Written with a stale copy rather than real threads because staleness is the
// whole defect -- the race only decides how likely it is.
$sfile = File::createFromBytes('stale-' . bin2hex(random_bytes(6)), 'stale.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$sfile_id = (int)$sfile->key;
$old_head = (int)$sfile->get('fil_fbb_file_blob_id');

$stale_copy = new File($sfile_id, true);          // holds $old_head

$new_head = make_blob('newhead-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content(new File($sfile_id, true), $new_head, $user->key);
check(head_blob($sfile_id) === (int)$new_head->key, 'the head advanced while the copy was held');

$stale_copy->permanent_delete();

check_ledger($old_head, 'the blob the stale copy was pointing at');
check_ledger((int)$new_head->key, 'the blob that was actually the head');

// ---------------------------------------------------------------------------
section('a save through a copy loaded before a version keeps that version');

// A rename loads the file, checks the name, and saves it; an upload sets the
// new version's date on a copy it loaded a moment before. A version landing in
// between used to be undone by the save, which wrote every column back --
// the old head blob among them. The edit vanished, and its bytes kept a
// reference nothing held (B11). The head, and an encrypted file's metadata
// blob, move only where versions are written.
$kfile = File::createFromBytes('kept-' . bin2hex(random_bytes(6)), 'kept.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $kfile->key;
$kfile_id = (int)$kfile->key;
$k_old = (int)$kfile->get('fil_fbb_file_blob_id');

$renamer = new File($kfile_id, true);
$k_new = make_blob('kept-new-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content(new File($kfile_id, true), $k_new, $user->key);
$renamer->set('fil_title', 'kept-renamed.txt');
check(DriveHelper::save_file_unless_name_taken($renamer), 'the rename through the earlier copy saves');
check(head_blob($kfile_id) === (int)$k_new->key, 'and the version stays the head', head_blob($kfile_id) . ' vs ' . $k_new->key);
check((string)(new File($kfile_id, true))->get('fil_title') === 'kept-renamed.txt', 'with the new name');
check_ledger($k_old, 'the blob the version demoted');
check_ledger((int)$k_new->key, 'the blob the version installed');

$dater = new File($kfile_id, true);
$k_next = make_blob('kept-next-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content(new File($kfile_id, true), $k_next, $user->key);
$dater->set('fil_content_modified_time', gmdate('Y-m-d H:i:s'));
$dater->save();
check(head_blob($kfile_id) === (int)$k_next->key, 'a date set on an earlier copy keeps the later version too');
check_ledger((int)$k_new->key, 'the blob the later version demoted');
check_ledger((int)$k_next->key, 'the blob the later version installed');

// The copy holds the head as stored once it is saved, so what the save does
// with the bytes -- here, publishing them -- reaches the head and not the
// version the head replaced.
$publisher = new File($kfile_id, true);
$k_public = make_blob('kept-public-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content(new File($kfile_id, true), $k_public, $user->key);
$publisher->set('fil_private', false);
$publisher->save();
check((int)$publisher->get('fil_fbb_file_blob_id') === (int)$k_public->key, 'the saved copy holds the head as stored');
check(!(new FileBlob((int)$k_public->key, true))->is_private_bool(), 'the head is published');
check((new FileBlob((int)$k_next->key, true))->is_private_bool(), 'the version it replaced is not');
$publisher->set('fil_private', true);
$publisher->save();

// An encrypted file's name, size and date live in its metadata blob, which a
// version rewrites with the content.
$set_sealed = $dblink->prepare('UPDATE fil_files SET fil_encrypted_metadata = ? WHERE fil_file_id = ?');
$read_sealed = function () use ($dblink, $kfile_id) {
	$q = $dblink->prepare('SELECT fil_encrypted_metadata FROM fil_files WHERE fil_file_id = ?');
	$q->execute(array($kfile_id));
	return (string)$q->fetchColumn();
};
$set_sealed->execute(array('sealed-first', $kfile_id));
$mover = new File($kfile_id, true);
$late_renamer = new File($kfile_id, true);
$k_sealed = make_blob('kept-sealed-' . bin2hex(random_bytes(20)));
FileVersion::save_new_content(new File($kfile_id, true), $k_sealed, $user->key,
	array('base_metadata_sha256' => hash('sha256', 'sealed-first'), 'encrypted_metadata' => 'sealed-with-the-version'));
$mover->set('fil_content_modified_time', gmdate('Y-m-d H:i:s'));
$mover->save();
check($read_sealed() === 'sealed-with-the-version', "an earlier copy's save keeps the version's metadata blob", $read_sealed());
check(head_blob($kfile_id) === (int)$k_sealed->key, 'and its head');

// An encrypted rename sealed from the blob the version replaced is refused: it
// would put the name, size and date from before the version back.
$threw = null;
try {
	FileVersion::save_new_metadata($late_renamer, 'sealed-by-a-late-rename', hash('sha256', 'sealed-first'));
} catch (FileHeadMovedException $e) {
	$threw = $e;
}
check($threw !== null && $threw->reason === 'moved_since', 'a rename sealed before the version is refused moved_since');
check($read_sealed() === 'sealed-with-the-version', "and the version's blob survives");
FileVersion::save_new_metadata($renamer, 'sealed-by-a-rename', hash('sha256', 'sealed-with-the-version'));
check($read_sealed() === 'sealed-by-a-rename', 'one sealed from the blob as it stands is written, through any copy');
check(head_blob($kfile_id) === (int)$k_sealed->key, 'leaving the head where the version put it');

// ---------------------------------------------------------------------------
section('a metadata write inside a caller transaction leaves it to the caller');

// A caller that opened a transaction keeps it: the write neither commits the
// caller's other work nor ends the transaction on a refusal.
$dblink->beginTransaction();
$dblink->prepare('UPDATE fil_files SET fil_title = ? WHERE fil_file_id = ?')->execute(array('in-the-caller.txt', $kfile_id));
$threw = null;
try {
	FileVersion::save_new_metadata(new File($kfile_id, true), 'sealed-in-a-transaction', hash('sha256', 'sealed-first'));
} catch (FileHeadMovedException $e) {
	$threw = $e;
}
check($threw !== null && $threw->reason === 'moved_since', 'a stale base is refused inside the transaction too');
$still_open = $dblink->inTransaction();
check($still_open, 'and the caller transaction is still open after the refusal');
if ($still_open) {
	FileVersion::save_new_metadata(new File($kfile_id, true), 'sealed-in-a-transaction', hash('sha256', 'sealed-by-a-rename'));
	check($dblink->inTransaction(), 'a write that lands leaves it open as well');
	if ($dblink->inTransaction()) { $dblink->rollBack(); }
}
check($read_sealed() === 'sealed-by-a-rename', "the caller's rollback takes the write back with it", $read_sealed());
check((string)(new File($kfile_id, true))->get('fil_title') === 'kept-renamed.txt', "and the caller's own work");

// ---------------------------------------------------------------------------
section('a PHP error part way through a write leaves no transaction open');

// Each write opens its transaction and must close it on any failure, not only
// a thrown Exception: an Error left behind keeps the row held, and whatever
// the request writes next joins a transaction nothing will commit.
$end_dangling = function () use ($dblink) {
	$open = $dblink->inTransaction();
	if ($open) { $dblink->rollBack(); }
	return $open;
};
$no_setter = new stdClass();  // a copy that cannot be written to: set() is an Error
$no_setter->key = $kfile_id;

$k_err = make_blob('kept-error-' . bin2hex(random_bytes(20)));
$versions_before = version_count($kfile_id);
$threw = null;
try { FileVersion::save_new_content($no_setter, $k_err, $user->key); } catch (Throwable $e) { $threw = $e; }
check($threw instanceof Error, 'construction: the version write meets an Error', $threw ? get_class($threw) : 'nothing');
check(!$end_dangling(), 'a version write that meets an Error leaves no transaction open');
check(head_blob($kfile_id) === (int)$k_sealed->key && version_count($kfile_id) === $versions_before, 'and writes nothing');
FileBlob::release((int)$k_err->key);

$threw = null;
try { FileVersion::save_new_metadata(new File($kfile_id, true), new stdClass(), hash('sha256', 'stale')); } catch (Throwable $e) { $threw = $e; }
check($threw instanceof Error, 'construction: the metadata write meets an Error', $threw ? get_class($threw) : 'nothing');
check(!$end_dangling(), 'a metadata write that meets an Error leaves no transaction open');
check($read_sealed() === 'sealed-by-a-rename', 'and writes nothing');

$restorable = null;
foreach (new MultiFileVersion(array('file_id' => $kfile_id)) as $v) { $restorable = $v; break; }
check($restorable !== null, 'construction: the file has a version to restore');
$threw = null;
try { FileVersion::restore_version($no_setter, $restorable, $user->key); } catch (Throwable $e) { $threw = $e; }
check($threw instanceof Error, 'construction: the restore meets an Error', $threw ? get_class($threw) : 'nothing');
check(!$end_dangling(), 'a restore that meets an Error leaves no transaction open');
check(head_blob($kfile_id) === (int)$k_sealed->key && version_count($kfile_id) === $versions_before, 'and writes nothing');
$set_sealed->execute(array(null, $kfile_id));

// ---------------------------------------------------------------------------
section('how many versions a file keeps');

// The owner of a self-hosted site belongs to no tier. A depth that fell back
// to 0 for them threw away every version the moment it was made: a document
// edited all day showed an empty Version history. A tierless owner, and a tier
// that leaves a depth unset, keep the declared default; a file past the site's
// large-file size keeps the smaller large-file depth.
$declared = SubscriptionTier::getAllAvailableFeatures();
$def_depth = (int)$declared['drive_versioning_depth']['default'];
$def_large = (int)$declared['drive_large_file_versioning_depth']['default'];
$large_bytes = (int)Globalvars::get_instance()->get_setting('drive_large_file_bytes');
check($def_depth === 50 && $def_large === 5, 'declared defaults: 50 versions, 5 for a large file', $def_depth . ' / ' . $def_large);
check($large_bytes > 0, 'the site has a large-file size', (string)$large_bytes);

$tierless = make_user('drivetierless');
check(SubscriptionTier::GetUserTier($tierless->key) === null, 'construction: the member has no tier');
check(FileVersion::retained_depth($tierless->key, 1000) === 50, 'a tierless owner keeps 50 versions of a small file');
check(FileVersion::retained_depth($tierless->key, $large_bytes + 1) === 5, 'and 5 of a file past the large-file size');
check(FileVersion::retained_depth($tierless->key, $large_bytes) === 50, 'a file exactly at the size is not large');

$tier_depth = (int)SubscriptionTier::getUserFeature($user->key, 'drive_versioning_depth', 0);
check(FileVersion::retained_depth($user->key, 1000) === $tier_depth, 'a tier\'s own depth applies to a small file (' . $tier_depth . ')');
check(FileVersion::retained_depth($user->key, $large_bytes + 1) === min($tier_depth, $def_large),
	'a large file keeps the smaller of the tier\'s depth and the large-file depth');

// A member on a tier whose features never set a depth, and one on a tier that
// chose 0.
$tier_with = function ($features) use ($dblink) {
	$suffix = bin2hex(random_bytes(4));
	$gq = $dblink->prepare("INSERT INTO grp_groups (grp_name, grp_category) VALUES (?, 'subscription_tier') RETURNING grp_group_id");
	$gq->execute(array('drive-depth-test-' . $suffix));
	$gid = (int)$gq->fetchColumn();
	harness_register_row('grp_groups', 'grp_group_id', $gid);
	$tq = $dblink->prepare(
		"INSERT INTO sbt_subscription_tiers
		   (sbt_grp_group_id, sbt_tier_level, sbt_name, sbt_display_name, sbt_features, sbt_is_active)
		 VALUES (?, ?, ?, ?, ?::jsonb, TRUE) RETURNING sbt_subscription_tier_id");
	$tq->execute(array($gid, 901, 'drive-depth-test-' . $suffix, 'Drive Depth Test', json_encode((object)$features)));
	harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', (int)$tq->fetchColumn());
	$member = make_user('drivedepth' . $suffix);
	$mq = $dblink->prepare("INSERT INTO grm_group_members (grm_grp_group_id, grm_foreign_key_id) VALUES (?, ?) RETURNING grm_group_member_id");
	$mq->execute(array($gid, (int)$member->key));
	harness_register_row('grm_group_members', 'grm_group_member_id', $mq->fetchColumn());
	SubscriptionTier::clearUserCache((int)$member->key);
	return $member;
};
$unset_member = $tier_with(array('drive_storage_bytes' => 0));
check(SubscriptionTier::GetUserTier($unset_member->key) !== null, 'construction: the member is on a tier that sets no depth');
check(FileVersion::retained_depth($unset_member->key, 1000) === 50, 'a tier that sets no depth keeps 50 versions of a small file');
check(FileVersion::retained_depth($unset_member->key, $large_bytes + 1) === 5, 'and 5 of a large file');
$zero_member = $tier_with(array('drive_versioning_depth' => 0));
check(FileVersion::retained_depth($zero_member->key, 1000) === 0, 'a tier that chose 0 keeps no prior version');
check(FileVersion::retained_depth($zero_member->key, $large_bytes + 1) === 0, 'of a large file either');

$tfile = File::createFromBytes('t1-' . bin2hex(random_bytes(6)), 'doc.txt', 'text/plain', $tierless->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $tfile->key;
for ($i = 2; $i <= 5; $i++) {
	FileVersion::save_new_content($tfile, make_blob('t' . $i . '-' . bin2hex(random_bytes(10))), $tierless->key);
}
check(version_count($tfile->key) === 4, 'a tierless owner\'s four saves keep four versions', 'got ' . version_count($tfile->key));

$oldest = null;
foreach (new MultiFileVersion(array('file_id' => $tfile->key)) as $v) {
	if ($oldest === null || (int)$v->get('fvr_version_number') < (int)$oldest->get('fvr_version_number')) { $oldest = $v; }
}
FileVersion::restore_version(new File($tfile->key, true), $oldest, $tierless->key);
check(version_count($tfile->key) === 4, 'a restore drops none: the head it replaced takes the restored one\'s place', 'got ' . version_count($tfile->key));

// ---------------------------------------------------------------------------
section('a version\'s bytes are let go once, by the write that removes its row (B666)');

// The same bytes saved twice are one blob. A version's reference released by a
// write that did not remove its row is taken from another row, and once the
// count reaches nothing the bytes go while that row still points at them: the
// other file is lost. check_ledger() alone passes a blob that is gone, so each
// check also asks that the other file's bytes are still there.
$shared_version = function ($label, $owner) use (&$made_files) {
	$bytes = $label . '-' . bin2hex(random_bytes(12));
	$other = File::createFromBytes($bytes, $label . '-other.txt', 'text/plain', $owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$made_files[] = $other->key;
	$f = File::createFromBytes('first-' . bin2hex(random_bytes(12)), $label . '.txt', 'text/plain', $owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$made_files[] = $f->key;
	FileVersion::save_new_content($f, make_blob($bytes), $owner->key);
	FileVersion::save_new_content($f, make_blob('later-' . bin2hex(random_bytes(12))), $owner->key);
	$shared = head_blob($other->key);
	$held = null;
	foreach (new MultiFileVersion(array('file_id' => $f->key)) as $v) {
		if ((int)$v->get('fvr_fbb_file_blob_id') === $shared) { $held = $v; }
	}
	check($held !== null, "construction ($label): a version of one file holds the bytes another file has");
	return array($f, $other, $shared, $held);
};
$still_held = function ($blob_id, $other, $what) {
	$l = blob_ledger($blob_id);
	check($l !== null && head_blob($other->key) === (int)$blob_id && $l['count'] === $l['referrers'],
		"$what: the other file's bytes are kept and counted once for each row",
		$l === null ? 'the blob is gone' : 'counted ' . $l['count'] . ', referenced by ' . $l['referrers']);
};

list($sf, $sother, $sblob, $sversion) = $shared_version('stale-version', $user);
check(FileVersion::delete_versions($sf, (int)$sversion->key) === 1, 'construction: the version is deleted');
$threw = null;
try { $sversion->permanent_delete(); } catch (Throwable $e) { $threw = $e; }
check($threw === null, 'a copy of it loaded before is deleted without complaint', $threw ? $threw->getMessage() : '');
$still_held($sblob, $sother, 'a copy of a version loaded before its row went is deleted');

list($rf, $rother, $rblob, $rversion) = $shared_version('restore-gone', $user);
$rhead = head_blob($rf->key);
FileVersion::delete_versions($rf, (int)$rversion->key);
check(FileVersion::restore_version(new File((int)$rf->key, true), $rversion, $user->key) === false,
	'a restore of a version deleted since it was loaded is refused');
check(head_blob($rf->key) === $rhead, 'and the head stays as it was');
$still_held($rblob, $rother, 'a restore of a version that went');

// Prunes after saves at once, for real: each worker prunes the same file to a
// depth of 0 at the same instant. Unheld, every one of them read the same rows
// and released each blob once more.
if (!function_exists('proc_open')) {
	harness_skip('proc_open disabled -- cannot spawn concurrent workers');
} else {
	list($pf, $pother, $pblob, $pversion) = $shared_version('prune-race', $user);
	$prune_src = <<<'WORKER'
<?php
$root = '__ROOT__';
require_once($root . '/includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
require_once(PathHelper::getIncludePath('data/file_versions_class.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
$file_id = (int)($argv[1] ?? 0);
$owner_id = (int)($argv[2] ?? 0);
$start = (float)($argv[3] ?? 0);
$file = new File($file_id, TRUE);
while (microtime(true) < $start) { /* spin */ }
try {
	FileVersion::prune($file, $owner_id);
	fwrite(STDOUT, "RESULT:OK\n");
} catch (\Throwable $e) {
	fwrite(STDOUT, "RESULT:FAIL:" . $e->getMessage() . "\n");
}
WORKER;
	$prune_path = harness_scratch_dir('drive_versions') . '/prune_worker.php';
	file_put_contents($prune_path, str_replace('__ROOT__', PathHelper::getRootDir(), $prune_src));
	$start_at = microtime(true) + 1.5;
	$procs = array(); $pipes = array(); $results = array();
	for ($i = 0; $i < 6; $i++) {
		$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($prune_path) . ' ' . (int)$pf->key
			. ' ' . (int)$zero_member->key . ' ' . sprintf('%.6f', $start_at);
		$procs[$i] = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes[$i], null, getenv());
	}
	foreach ($procs as $i => $proc) {
		if (!is_resource($proc)) { continue; }
		$results[] = trim((string)stream_get_contents($pipes[$i][1]));
		fclose($pipes[$i][1]); fclose($pipes[$i][2]);
		proc_close($proc);
	}
	check(count(array_filter($results, function ($r) { return $r === 'RESULT:OK'; })) === 6,
		'six prunes of one file ran at once', implode(' | ', $results));
	check(version_count($pf->key) === 0, 'and left no version, at a depth of 0');
	$still_held($pblob, $pother, 'six prunes at once');
}

// ---------------------------------------------------------------------------
section('the owner deletes old versions for good');

require_once(PathHelper::getIncludePath('logic/drive_version_delete_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_versions_logic.php'));
$vowner = $tierless;   // keeps 50 versions, so every save below stays
list($vf, $vother, $vshared, $vshared_version) = $shared_version('delete-versions', $vowner);
FileVersion::save_new_content($vf, make_blob('newest-' . bin2hex(random_bytes(12))), $vowner->key);
$vhead = head_blob($vf->key);
$vcount = version_count($vf->key);
check($vcount === 3, 'construction: the file has three old versions', (string)$vcount);

$editor = make_user('driveversioneditor');
FileAccessGrant::sync_for_entity(DriveHelper::ENTITY_FILE, $vf->key, array((int)$editor->key => 'editor'), $vowner->key);
$session->set_api_user($editor->key);
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'all' => true));
check($r->error !== null && version_count($vf->key) === $vcount, 'an editor of the file deletes none', (string)$r->error);
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'version_id' => (int)$vshared_version->key));
check($r->error !== null && version_count($vf->key) === $vcount, 'not even one');
check(count(drive_versions_logic(array('file_id' => (int)$vf->key))->data['versions'] ?? array()) === $vcount, 'and still sees them all');

$session->set_api_user($vowner->key);
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key));
check($r->error !== null, 'the owner names one version or asks for all');
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'version_id' => (int)$vshared_version->key, 'all' => true));
check($r->error !== null && version_count($vf->key) === $vcount, 'not both');
$foreign = null;
foreach (new MultiFileVersion(array('file_id' => $tfile->key)) as $v) { $foreign = $v; break; }
check($foreign !== null, 'construction: another file has a version');
$foreign_count = version_count($tfile->key);
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'version_id' => (int)$foreign->key));
check($r->error !== null && version_count($tfile->key) === $foreign_count, 'a version of another file is not this file\'s to delete');

$usage_before = (int)DriveUsage::sum_for_user($vowner->key);
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'version_id' => (int)$vshared_version->key));
check($r->error === null && ($r->data['deleted'] ?? null) === 1, 'the owner deletes one version', (string)$r->error);
check(version_count($vf->key) === $vcount - 1 && head_blob($vf->key) === $vhead, 'it is gone and the current content is not touched');
$still_held($vshared, $vother, 'one version deleted');
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'version_id' => (int)$vshared_version->key));
check($r->error !== null, 'the same version a second time is not found');

$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'all' => true));
check($r->error === null && ($r->data['deleted'] ?? null) === $vcount - 1, 'the owner deletes all that are left', (string)$r->error);
check(version_count($vf->key) === 0 && head_blob($vf->key) === $vhead, 'none is left and the current content is not touched');
check_ledger($vhead, 'the current content');
check((int)DriveUsage::sum_for_user($vowner->key) < $usage_before, 'what the owner is charged comes down');
$r = drive_version_delete_logic(array('file_id' => (int)$vf->key, 'all' => true));
check($r->error === null && ($r->data['deleted'] ?? null) === 0, 'all of none is nothing to refuse');
$session->set_api_user($user->key);

// ---------------------------------------------------------------------------
section('a prune that cannot finish costs nobody anything');

// Runs one call in a process of its own; the answer is a line on its output.
$aside = function ($call) {
	static $n = 0;
	$src = "<?php\n\$root = " . var_export(PathHelper::getRootDir(), true) . ";\n" . <<<'WORKER'
require_once($root . '/includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_versions_class.php'));
$db = DbConnector::get_instance()->get_db_link();
try {
__CALL__
	fwrite(STDOUT, "RESULT:OK\n");
} catch (\Throwable $e) {
	fwrite(STDOUT, "RESULT:FAIL:" . $e->getMessage() . "\n");
}
WORKER;
	$path = harness_scratch_dir('drive_versions') . '/aside_' . (++$n) . '.php';
	file_put_contents($path, str_replace('__CALL__', $call, $src));
	$pipes = array();
	$proc = proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, getenv());
	return array($proc, $pipes);
};
$answer = function (array $run) {
	$out = trim((string)stream_get_contents($run[1][1]));
	foreach ($run[1] as $p) { if (is_resource($p)) { fclose($p); } }
	proc_close($run[0]);
	return $out;
};

if (!function_exists('proc_open')) {
	harness_skip('proc_open disabled -- cannot spawn concurrent workers');
} else {
	// Two files hold the same three blobs as versions, in opposite order. The one
	// in the middle is held here until both deletes wait for it or for each other.
	$abc = array();
	foreach (array('a', 'm', 'b') as $k) { $abc[$k] = $k . '-' . bin2hex(random_bytes(12)); }
	$opposed = array();
	foreach (array(array('a', 'm', 'b'), array('b', 'm', 'a')) as $i => $order) {
		$f = File::createFromBytes('opposed' . $i . '-' . bin2hex(random_bytes(12)), 'opposed' . $i . '.txt', 'text/plain', $tierless->key,
			array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
		$made_files[] = $f->key;
		foreach ($order as $k) { FileVersion::save_new_content($f, make_blob($abc[$k]), $tierless->key); }
		FileVersion::save_new_content($f, make_blob('head' . $i . '-' . bin2hex(random_bytes(12))), $tierless->key);
		$opposed[] = (int)$f->key;
	}
	$sha = $dblink->prepare('SELECT fbb_file_blob_id FROM fbb_file_blobs WHERE fbb_sha256 = ?');
	$sha->execute(array(hash('sha256', $abc['m'])));
	$middle = (int)$sha->fetchColumn();
	$dblink->beginTransaction();
	$dblink->query('SELECT 1 FROM fbb_file_blobs WHERE fbb_file_blob_id = ' . $middle . ' FOR UPDATE')->fetchAll();
	$runs = array();
	foreach ($opposed as $fid) {
		$runs[] = $aside("\tFileVersion::delete_versions(new File($fid, true));");
	}
	$waiting = 0;
	for ($t = 0; $t < 100 && $waiting < 2; $t++) {
		usleep(100000);
		// Read inside the transaction holding the blob, pg_stat_activity stays as
		// it was at the first read: a worker that connected later is never seen.
		$dblink->query('SELECT pg_stat_clear_snapshot()');
		$waiting = (int)$dblink->query("SELECT COUNT(DISTINCT pid) FROM pg_locks l JOIN pg_stat_activity a USING (pid)
			WHERE NOT l.granted AND a.datname = current_database() AND a.query LIKE 'UPDATE fbb_file_blobs%'")->fetchColumn();
	}
	check($waiting === 2, 'construction: both deletes wait for a blob', (string)$waiting);
	$dblink->commit();
	$got = array_map($answer, $runs);
	check($got === array('RESULT:OK', 'RESULT:OK'), 'two files whose versions share blobs in opposite order are cleared at once', implode(' | ', $got));

	// A save is in place once it is committed. A prune after it that fails is
	// not the save failing: the caller gives back the new head's reference on a
	// failure, and the content just saved would be deleted.
	require_once(PathHelper::getIncludePath('logic/drive_upload_init_logic.php'));
	require_once(PathHelper::getIncludePath('logic/drive_upload_complete_logic.php'));
	$pfile = File::createFromBytes('p0-' . bin2hex(random_bytes(12)), 'prune-fails.txt', 'text/plain', $user->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$made_files[] = $pfile->key;
	$first = head_blob($pfile->key);
	for ($i = 0; $i < $depth; $i++) {
		FileVersion::save_new_content($pfile, make_blob('p' . $i . '-' . bin2hex(random_bytes(12))), $user->key);
	}
	$holder = $aside("\t\$db->beginTransaction(); \$db->query('SELECT 1 FROM fbb_file_blobs WHERE fbb_file_blob_id = $first FOR UPDATE')->fetchAll();\n"
		. "\tfwrite(STDOUT, \"HELD\\n\"); fgets(STDIN); \$db->rollBack();");
	check(trim((string)fgets($holder[1][1])) === 'HELD', 'construction: the oldest version\'s blob is held elsewhere');
	$saved = 'saved-' . bin2hex(random_bytes(12));
	harness_set_setting_mem('drive_active', '1');
	$init = drive_upload_init_logic(array('file_id' => (int)$pfile->key, 'size_bytes' => strlen($saved)));
	check($init->error === null && !empty($init->data['upload_token']), 'construction: an upload of new content is open', (string)$init->error);
	$up = FileUpload::load_by_token($init->data['upload_token']);
	if (!is_dir(dirname($up->part_path()))) { @mkdir(dirname($up->part_path()), 0777, true); }
	file_put_contents($up->part_path(), $saved);
	$up->set('fup_received_bytes', strlen($saved));
	$up->save();
	$was = $dblink->query('SHOW lock_timeout')->fetchColumn();
	$dblink->exec("SET lock_timeout = '400ms'");
	$threw = null; $done = null;
	try { $done = drive_upload_complete_logic(array('upload_token' => $init->data['upload_token'])); } catch (Throwable $e) { $threw = $e; }
	$dblink->exec('SET lock_timeout = ' . $dblink->quote($was));
	fwrite($holder[1][0], "go\n");
	$answer($holder);
	check($threw === null && $done !== null && $done->error === null, 'the upload is answered as saved', $threw ? $threw->getMessage() : (string)($done->error ?? ''));
	$pnow = new File((int)$pfile->key, true);
	$l = blob_ledger(head_blob($pfile->key));
	check($l !== null && $l['count'] === $l['referrers'], 'and the file has its content', $l === null ? 'the head\'s blob is gone' : json_encode($l));
	check(version_count($pfile->key) === $depth + 1, 'the version past the depth is still there', (string)version_count($pfile->key));
	FileVersion::save_new_content(new File((int)$pfile->key, true), make_blob('after-' . bin2hex(random_bytes(12))), $user->key);
	check(version_count($pfile->key) === $depth, 'and the next save prunes it', (string)version_count($pfile->key));
}

// ---------------------------------------------------------------------------
section('a save into a file deleted for good since it was loaded is refused (B667)');

$gfile = File::createFromBytes('gone-' . bin2hex(random_bytes(6)), 'gone.txt', 'text/plain', $user->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$gfile_id = (int)$gfile->key;
$g_copy = new File($gfile_id, true);       // the upload's own check passed on this
(new File($gfile_id, true))->permanent_delete();
$g_blob = make_blob('into-the-gone-' . bin2hex(random_bytes(12)));
$threw = null;
try { FileVersion::save_new_content($g_copy, $g_blob, $user->key); } catch (FileHeadMovedException $e) { $threw = $e; }
check($threw !== null && $threw->reason === 'gone', 'the save is refused', $threw ? $threw->reason : 'it went through');
check((int)$dblink->query('SELECT COUNT(*) FROM fvr_file_versions WHERE fvr_fil_file_id = ' . $gfile_id)->fetchColumn() === 0,
	'and leaves no version row for a file that is not there');
$data = $threw ? $threw->refusal_data() : array();
check(($data['reason'] ?? null) === 'forbidden' && ($data['standing'] ?? null) === true,
	'answered as the upload answers a file it can no longer update', json_encode($data));
FileBlob::release($g_blob->key);
FileBlob::flushDeferredReclaims();
check(blob_ledger((int)$g_blob->key) === null, 'the caller gives the new bytes back, and nothing else holds them');

harness_finish();
