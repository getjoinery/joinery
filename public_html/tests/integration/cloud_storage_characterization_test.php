<?php
/** @joinery-test
 * name: cloud_storage_characterization
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Characterization test — cloud-offload per-row behavior (PIN)
 *
 * The regression net for the destructive step: the forward path deletes local
 * bytes after flipping a row to 'cloud', so a slip there loses real files
 * silently. It drives the engine's private _sync_row / _pull_row through a mock
 * driver via reflection, against a SINGLE real fbb_file_blobs fixture (never the
 * batch entry, which would touch other rows), using the real BlobStorageProfile
 * adapter — the offload descriptor lives on the blob, shared by every file
 * that references it. Only a private blob moves, so the fixtures are private
 * and live in the restricted directory; a public blob is never eligible.
 *
 * Run: php tests/integration/cloud_storage_characterization_test.php
 *
 * @version 3.3 - a file brought back replaces the one there whole
 * @version 3.2 - a push goes to a file store under its folder and the blob records the store and the key;
 *                a pull-back reads that key and forgets both (specs/storage_targets.md WP6)
 * @version 3.1 - a record with no bytes is parked with the reason; a failed push records why; health tells them apart
 * @version 3.0 - one private store: the fixtures are private blobs; a public blob is never eligible
 * @version 2.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(__DIR__ . '/../lib/cloud_fixtures.php'); // RecordingMockDriver, cloud_test_store


$settings  = Globalvars::get_instance();
$dblink    = DbConnector::get_instance()->get_db_link();
$upload_dir = $settings->get_setting('upload_dir');
$fast_dir   = dirname($upload_dir) . '/static_files/uploads';

$created_blob_ids = [];
$created_task_ids = [];
$temp_paths = [];

/** A real fbb_file_blobs fixture. Private + local by default. */
function make_blob_row(array $overrides = []) {
	global $created_blob_ids;
	$name = '_chartest_' . bin2hex(random_bytes(6)) . '.bin';
	$b = new FileBlob(NULL);
	$b->set('fbb_stored_name', $name);
	$b->set('fbb_size_bytes', 16);
	$b->set('fbb_mime_type', $overrides['fbb_mime_type'] ?? 'application/octet-stream');
	$b->set('fbb_is_private', $overrides['fbb_is_private'] ?? true);
	$b->set('fbb_reference_count', 1);
	$b->set('fbb_storage_driver', $overrides['fbb_storage_driver'] ?? 'local');
	$b->set('fbb_sync_failed_count', $overrides['fbb_sync_failed_count'] ?? 0);
	if (($overrides['fbb_storage_driver'] ?? 'local') === 'cloud') {
		$b->set('fbb_bkt_backup_target_id', 9001);
		$b->set('fbb_remote_key', 'chartest/' . $name);
	}
	$b->save();
	$created_blob_ids[] = $b->key;
	return $b;
}

// Reflection helpers to reach the engine's private per-row methods. Driving a
// single fixture id (not syncBatch) keeps the test from touching other rows.
$profile  = new BlobStorageProfile();
$sync_row = new ReflectionMethod('CloudOffloadEngine', '_sync_row');
$pull_row = new ReflectionMethod('CloudOffloadEngine', '_pull_row');

section('Cloud storage characterization (pins current behavior)');

try {
	// -------------------------------------------------------------------
	// 1. Forward happy path: push → flip to 'cloud' → local file deleted
	// -------------------------------------------------------------------
	$b = make_blob_row();
	$orig_path = $upload_dir . '/' . $b->get('fbb_stored_name'); // private → restricted dir
	if (!is_dir($upload_dir)) { mkdir($upload_dir, 0777, true); }
	file_put_contents($orig_path, "original-bytes\n");
	$temp_paths[] = $orig_path;

	$driver = new RecordingMockDriver();
	$res = $sync_row->invoke(null, $profile, (int)$b->key, cloud_test_store($driver, 9001, 'chartest'));
	$reloaded = new FileBlob($b->key, true);
	ok('forward: returns pushed', $res === 'pushed');
	ok('forward: pushed the original under the store\'s folder', count($driver->ops('put')) === 1 && $driver->calls[0]['key'] === 'chartest/' . $b->get('fbb_stored_name'));
	ok('forward: row flipped to cloud', $reloaded->get('fbb_storage_driver') === 'cloud');
	ok('forward: the blob records the store and the key', (int)$reloaded->get('fbb_bkt_backup_target_id') === 9001
		&& $reloaded->get('fbb_remote_key') === 'chartest/' . $b->get('fbb_stored_name') && $reloaded->remote_key_for('thumbnail') === 'chartest/thumbnail/' . $b->get('fbb_stored_name'));
	ok('forward: failed_count reset to 0', (int)$reloaded->get('fbb_sync_failed_count') === 0);
	ok('forward: local original deleted after flip', !file_exists($orig_path));

	// -------------------------------------------------------------------
	// 2. Missing-on-disk: parked at once with the reason, stays local
	// -------------------------------------------------------------------
	$b2 = make_blob_row();   // no file placed on disk
	$driver2 = new RecordingMockDriver();
	$res2 = $sync_row->invoke(null, $profile, (int)$b2->key, cloud_test_store($driver2));
	$reloaded2 = new FileBlob($b2->key, true);
	ok('missing: returns missing, not failed', $res2 === 'missing');
	ok('missing: nothing pushed', count($driver2->ops('put')) === 0);
	ok('missing: parked at the cap in one step', (int)$reloaded2->get('fbb_sync_failed_count') === CloudOffloadEngine::FAILED_COUNT_CAP);
	ok('missing: the reason is recorded', $reloaded2->get('fbb_sync_last_error') === CloudOffloadEngine::MISSING_BYTES);
	ok('missing: row stays local', $reloaded2->get('fbb_storage_driver') === 'local');

	// (The failure-count cap is covered end-to-end by cloud_offload_engine_test
	// through the engine's REAL eligibility query — a self-referential check that
	// re-ran the SQL inline here was removed: it re-asserted its own copy and
	// could not catch a regression in the actual query.)

	// -------------------------------------------------------------------
	// 2b. A public blob is never eligible: nothing is pushed, nothing recorded
	// -------------------------------------------------------------------
	$bp = make_blob_row(['fbb_is_private' => false]);
	$origp = $fast_dir . '/' . $bp->get('fbb_stored_name');
	if (!is_dir($fast_dir)) { mkdir($fast_dir, 0777, true); }
	file_put_contents($origp, "public-bytes\n");
	$temp_paths[] = $origp;
	$driverp = new RecordingMockDriver();
	$resp = $sync_row->invoke(null, $profile, (int)$bp->key, cloud_test_store($driverp));
	$reloadedp = new FileBlob($bp->key, true);
	ok('public blob: not eligible (isEligibleRow false)', $profile->isEligibleRow((int)$bp->key) === false);
	ok('public blob: returns skipped', $resp === 'skipped');
	ok('public blob: nothing pushed', count($driverp->ops('put')) === 0);
	ok('public blob: row stays local, no failure recorded', $reloadedp->get('fbb_storage_driver') === 'local' && (int)$reloadedp->get('fbb_sync_failed_count') === 0);
	ok('public blob: local bytes untouched', file_exists($origp));

	// -------------------------------------------------------------------
	// 3. Mid-flight ineligibility: push undone, row stays local
	// -------------------------------------------------------------------
	$b3 = make_blob_row();
	$orig3 = $upload_dir . '/' . $b3->get('fbb_stored_name');
	file_put_contents($orig3, "original-bytes-3\n");
	$temp_paths[] = $orig3;
	$driver3 = new RecordingMockDriver();
	$fid3 = (int)$b3->key;
	// During the push, flip the blob public so the post-push reload re-check
	// fails (isEligibleRow → false): a public blob never reaches the bucket.
	$driver3->on_put = function($key) use ($dblink, $fid3) {
		$u = $dblink->prepare("UPDATE fbb_file_blobs SET fbb_is_private = FALSE WHERE fbb_file_blob_id = ?");
		$u->execute([$fid3]);
	};
	$res3 = $sync_row->invoke(null, $profile, $fid3, cloud_test_store($driver3));
	$reloaded3 = new FileBlob($b3->key, true);
	ok('midflight: returns skipped', $res3 === 'skipped');
	ok('midflight: pushed keys were deleted (undo)', count($driver3->ops('delete')) === count($driver3->ops('put')) && count($driver3->ops('put')) > 0);
	ok('midflight: row stays local', $reloaded3->get('fbb_storage_driver') === 'local');
	ok('midflight: local original NOT deleted', file_exists($orig3));

	// -------------------------------------------------------------------
	// 4. Reverse pull-back: 'cloud' → 'local', inverse ordering (get before delete)
	// -------------------------------------------------------------------
	$b4 = make_blob_row(['fbb_storage_driver' => 'cloud']);
	$driver4 = new RecordingMockDriver();
	$local4 = $upload_dir . '/' . $b4->get('fbb_stored_name');
	$temp_paths[] = $local4;
	file_put_contents($local4, 'a local copy a backup waits for');
	$there4 = fopen($local4, 'rb');
	$res4 = $pull_row->invoke(null, $profile, (int)$b4->key, $driver4);
	$reloaded4 = new FileBlob($b4->key, true);
	ok('reverse: returns pulled', $res4 === 'pulled');
	ok('reverse: row flipped to local', $reloaded4->get('fbb_storage_driver') === 'local');
	ok('reverse: read from the key the row recorded', ($driver4->ops('get')[0]['key'] ?? '') === 'chartest/' . $b4->get('fbb_stored_name'));
	ok('reverse: the row forgets the store and the key', $reloaded4->get('fbb_bkt_backup_target_id') === null && $reloaded4->get('fbb_remote_key') === null);
	ok('reverse: bytes placed in the restricted dir', file_exists($local4));
	ok('reverse: the copy that was there is replaced whole, never written over', stream_get_contents($there4) === 'a local copy a backup waits for'
		&& file_get_contents($local4) !== 'a local copy a backup waits for' && !glob($local4 . '.*'));
	fclose($there4);
	$ops4 = array_map(fn($c) => $c['op'], $driver4->calls);
	$first_get = array_search('get', $ops4, true);
	$first_del = array_search('delete', $ops4, true);
	ok('reverse: pull (get) precedes bucket delete', $first_get !== false && $first_del !== false && $first_get < $first_del);

	// -------------------------------------------------------------------
	// 5. Admin task transitions: activate / deactivate (throwaway class,
	//    via the lifecycle helpers — no live task is touched)
	// -------------------------------------------------------------------
	$activate   = new ReflectionMethod('CloudStorageLifecycle', '_activate_task');
	$deactivate = new ReflectionMethod('CloudStorageLifecycle', '_deactivate_task');

	$probe_class = 'CharProbeTask_' . bin2hex(random_bytes(3));
	$activate->invoke(null, $probe_class);
	$m = new MultiScheduledTask(['task_class' => $probe_class, 'deleted' => false]);
	$m->load();
	$activated = null;
	foreach ($m as $t) { $activated = $t; $created_task_ids[] = $t->key; }
	ok('admin: activate creates an active task', $activated && (bool)$activated->get('sct_is_active') === true);
	ok('admin: activate sets every_run frequency', $activated && $activated->get('sct_frequency') === 'every_run');

	$deactivate->invoke(null, $probe_class);
	$m2 = new MultiScheduledTask(['task_class' => $probe_class, 'deleted' => false]);
	$m2->load();
	$deactivated = null;
	foreach ($m2 as $t) { $deactivated = $t; }
	ok('admin: deactivate clears is_active', $deactivated && (bool)$deactivated->get('sct_is_active') === false);

	// -------------------------------------------------------------------
	// A record with no bytes on this server is parked at once, not failed;
	// a push that fails records why; the page tells the two apart.
	// -------------------------------------------------------------------
	$bm = make_blob_row();   // no file is written for it
	$dm = new RecordingMockDriver();
	$rm = $sync_row->invoke(null, $profile, (int)$bm->key, cloud_test_store($dm));
	ok('missing bytes: the row answers missing, not failed', $rm === 'missing');
	ok('missing bytes: nothing was pushed', count($dm->ops('put')) === 0);
	$bm_row = $dblink->query("SELECT fbb_storage_driver, fbb_sync_failed_count, fbb_sync_last_error FROM fbb_file_blobs WHERE fbb_file_blob_id = " . (int)$bm->key)->fetch(PDO::FETCH_ASSOC);
	ok('missing bytes: the row stays local', $bm_row['fbb_storage_driver'] === 'local');
	ok('missing bytes: parked at the cap in one step', (int)$bm_row['fbb_sync_failed_count'] === CloudOffloadEngine::FAILED_COUNT_CAP);
	ok('missing bytes: the reason is recorded', $bm_row['fbb_sync_last_error'] === CloudOffloadEngine::MISSING_BYTES);
	$rm2 = $sync_row->invoke(null, $profile, (int)$bm->key, cloud_test_store($dm));
	ok('missing bytes: a second look is the same answer', $rm2 === 'missing');

	$bf = make_blob_row();
	$bf_path = $upload_dir . '/' . $bf->get('fbb_stored_name');
	file_put_contents($bf_path, "bytes-that-fail\n");
	$temp_paths[] = $bf_path;
	$df = new RecordingMockDriver();
	$df->fail_all = true;
	$rf = $sync_row->invoke(null, $profile, (int)$bf->key, cloud_test_store($df));
	ok('failed push: the row answers failed', $rf === 'failed');
	$bf_row = $dblink->query("SELECT fbb_sync_failed_count, fbb_sync_last_error FROM fbb_file_blobs WHERE fbb_file_blob_id = " . (int)$bf->key)->fetch(PDO::FETCH_ASSOC);
	ok('failed push: one failure counted', (int)$bf_row['fbb_sync_failed_count'] === 1);
	ok('failed push: the reason is recorded', strpos((string)$bf_row['fbb_sync_last_error'], 'push failed') === 0);

	require_once(PathHelper::getIncludePath('includes/cloud_storage/CloudStorageLifecycle.php'));
	$h = CloudStorageLifecycle::health($profile);
	$missing_ids = array_map(function ($r) { return (int)$r['fbb_file_blob_id']; }, $h['missing_rows']);
	$stuck_ids   = array_map(function ($r) { return (int)$r['fbb_file_blob_id']; }, $h['stuck_rows']);
	ok('health: the parked record is counted as missing', (int)$h['counts']['missing'] >= 1);
	ok('health: the parked record is listed as missing', in_array((int)$bm->key, $missing_ids, true));
	ok('health: the parked record is not a stuck file', !in_array((int)$bm->key, $stuck_ids, true));

} finally {
	// Teardown — remove every fixture this test created.
	foreach ($temp_paths as $p) { if (is_file($p)) @unlink($p); }
	foreach ($created_blob_ids as $id) {
		$d = $dblink->prepare("DELETE FROM fbb_file_blobs WHERE fbb_file_blob_id = ?");
		$d->execute([$id]);
	}
	foreach ($created_task_ids as $id) {
		$d = $dblink->prepare("DELETE FROM sct_scheduled_tasks WHERE sct_scheduled_task_id = ?");
		$d->execute([$id]);
	}
}

harness_finish();
