<?php
/** @joinery-test
 * name: offload_release
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 120
 */
/**
 * The offload tick, after the flip to cloud: store to the site's backup storage,
 * then release the local bytes only when every enabled backup profile holds
 * the object (specs/implemented/backup_offloaded_files.md § The offload tick).
 *
 * Driven one row at a time through CloudOffloadEngine::_sync_row() with the
 * real BlobStorageProfile, real blob rows (registered, removed), a mock file
 * bucket, and a local-provider fixture standing in for the site's backup
 * shelf:
 *
 *   - no profile enabled: released at offload, as it always was
 *   - site profile enabled: the object lands in the site's backup storage under the
 *     current epoch, held.json names it, the bytes go
 *   - manager profile enabled too and its held set lacks the object: the
 *     bytes stay; once its held set names it, the run's release lets them go
 *   - a failed tick store leaves the row cloud with its bytes and no
 *     ciphertext anywhere
 *   - the store step waits on the tick's row lock
 *   - a blob permanently deleted while waiting leaves no local file
 *
 * head() on the fixture driver is part of the file-store inventory and is
 * proven with it.
 *
 * Run: php tests/cloud_storage/offload_release_test.php
 *
 * @version 1.5 - changes made with an old picture of the row, and one lock for all of them
 * @version 1.4 - bytes written after the offload
 * @version 1.3 - a file that changed and was offloaded again
 * @version 1.2 - pushed to a file store (cloud_test_store), as the engine now takes one
 * @version 1.1 - one private store: the blobs are private, in the restricted directory
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/s3_fixtures.php');
require_once(__DIR__ . '/../lib/cloud_fixtures.php');

require_once(PathHelper::getIncludePath('includes/cloud_storage/CloudOffloadEngine.php'));
require_once(PathHelper::getIncludePath('includes/cloud_storage/BlobStorageProfile.php'));
require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));

$fx = s3fx_start();
if ($fx === null) {
	harness_skip('offload release', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function() use ($fx) { s3fx_stop($fx); });

$work = sys_get_temp_dir() . '/jy_offload_release_' . getmypid();
$out  = $work . '/backups';
@mkdir($out, 0700, true);
harness_defer(function() use ($work) { exec('chmod -R u+rwX ' . escapeshellarg($work) . ' 2>/dev/null; rm -rf ' . escapeshellarg($work)); });

$settings = Globalvars::get_instance();
$restricted_dir = rtrim((string)$settings->get_setting('upload_dir'), '/');
if (!is_dir($restricted_dir)) { @mkdir($restricted_dir, 0777, true); }
$temp_paths = array();
harness_defer(function () use (&$temp_paths) { foreach ($temp_paths as $p) { if (is_file($p)) { @unlink($p); } } });

$dblink = DbConnector::get_instance()->get_db_link();
$profile  = new BlobStorageProfile();
$sync_row = new ReflectionMethod('CloudOffloadEngine', '_sync_row');

/** A real private blob row with local bytes in the restricted directory. */
$make_blob = function ($tag, $bytes) use (&$temp_paths, $restricted_dir) {
	$name = 'jyor_' . getmypid() . '_' . $tag . '.bin';
	$b = new FileBlob(NULL);
	$b->set('fbb_stored_name', $name);
	$b->set('fbb_size_bytes', strlen($bytes));
	$b->set('fbb_mime_type', 'application/octet-stream');
	$b->set('fbb_is_private', true);
	$b->set('fbb_reference_count', 1);
	$b->set('fbb_storage_driver', 'local');
	$b->set('fbb_sync_failed_count', 0);
	$b->save();
	harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $b->key);
	$path = $restricted_dir . '/' . $name;
	file_put_contents($path, $bytes);
	$temp_paths[] = $path;
	return array($b, $path, $name);
};

// The file store, holding what is pushed to it.
$bucket = new InMemoryBlobDriver();
$store = cloud_test_store($bucket);
CloudStorageDriverFactory::$test_drivers[$store->target_id] = $bucket;
harness_defer(function () { CloudStorageDriverFactory::$test_drivers = array(); });

$slug = 'offload-release-' . getmypid();
$site_plan = function ($creds, $slug) use ($out) {
	$plan = BackupRunner::plan(array('profile' => 'manager', 'manager' => array(
		'bucket' => 'bkt', 'credentials' => $creds, 'slug' => $slug, 'type' => 'project', 'mode' => 'chain',
		'target_name' => 'local fixture')));
	// The site profile's shape: it builds in the base directory, lists its
	// shelf, and prunes it.
	$plan['profile']        = BackupProfile::SITE;
	$plan['base_dir']       = $out;
	$plan['output_dir']     = $out;
	$plan['objects']        = true;
	$plan['objects_source'] = 'listing';
	$plan['prunes_cloud']   = true;
	return $plan;
};
$plan = $site_plan(s3fx_creds($fx), $slug);
$base = 'joinery-backups/' . $slug . '/site/';
harness_defer(function () { BackupObjects::$test_hooks = array(); BackupProfile::$enabled_for_tests = null; });

$shelf_objects = function () use ($fx, $base) {
	$o = array();
	foreach (s3fx_keys($fx) as $k) {
		if (strpos($k, 'bkt/' . $base . 'objects/') === 0) { $o[] = substr($k, strlen('bkt/' . $base . 'objects/')); }
	}
	sort($o);
	return $o;
};

// ─────────────────────────────────────────────────────────────────────────────
section('No profile enabled: released at offload, as today');

BackupProfile::$enabled_for_tests = array();
BackupObjects::$test_hooks = array('site_plan' => $plan);
list($b0, $p0) = $make_blob('none', "bytes zero\n");
$driver = new RecordingMockDriver();
$r = $sync_row->invoke(null, $profile, (int)$b0->key, cloud_test_store($driver));
check($r === 'pushed', 'the row is pushed', (string)$r);
check((new FileBlob($b0->key, true))->get('fbb_storage_driver') === 'cloud', 'and flipped to cloud');
check(!is_file($p0), 'the local bytes are gone');
check($shelf_objects() === array(), 'nothing went to backup storage');
check(!is_file($out . '/objects/held.json'), 'and no held set was written');

// ─────────────────────────────────────────────────────────────────────────────
section('Site profile enabled: stored to the site\'s backup storage, then released');

BackupProfile::$enabled_for_tests = array(BackupProfile::SITE);
$bytes1 = random_bytes(5000);
list($b1, $p1, $n1) = $make_blob('site', $bytes1);
$driver = new RecordingMockDriver();
$r = $sync_row->invoke(null, $profile, (int)$b1->key, cloud_test_store($driver));
check($r === 'pushed', 'the row is pushed', (string)$r);
check((new FileBlob($b1->key, true))->get('fbb_storage_driver') === 'cloud', 'and flipped to cloud');
$objs = $shelf_objects();
$epoch = explode('/', $objs[0] ?? '/')[0];
check(count($objs) === 2 && preg_match('/^epoch-\d{8}_\d{6}$/', $epoch) === 1
	&& in_array($epoch . '/' . $n1 . '.enc', $objs, true) && in_array($epoch . '/envelope.json', $objs, true),
	'the object and the epoch envelope are on the site\'s backup storage', json_encode($objs));
$env = json_decode((string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/envelope.json'), true);
$epoch_key = BackupEnvelope::open_as_site($env);
file_put_contents($work . '/o.enc', s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/' . $n1 . '.enc'));
BackupObjects::decrypt_file($work . '/o.enc', $work . '/o.plain', $epoch_key);
check(file_get_contents($work . '/o.plain') === $bytes1, 'the object decrypts with the epoch key to the original');
$held = BackupObjects::read_held($plan);
check(is_array($held) && isset($held[$n1]) && $held[$n1]['epoch'] === $epoch
	&& $held[$n1]['object_sha256'] === hash_file('sha256', $work . '/o.enc'), 'held.json names it with epoch and hash', json_encode($held));
check(!is_file($p1), 'the local bytes are gone: the only enabled backup storage holds them');
check(!glob($out . '/objects/tmp/*'), 'no ciphertext is left in objects/tmp');
check(count($driver->ops('put')) === 1, 'the file-bucket push happened once, through its own driver');
check(json_decode(file_get_contents($out . '/objects/epoch.json'), true)['id'] === $epoch, 'epoch.json records the epoch the tick minted');

// A second row in the same epoch: no second envelope.
list($b1b, $p1b, $n1b) = $make_blob('site2', random_bytes(100));
$sync_row->invoke(null, $profile, (int)$b1b->key, cloud_test_store(new RecordingMockDriver()));
$objs = $shelf_objects();
check(count($objs) === 3 && in_array($epoch . '/' . $n1b . '.enc', $objs, true), 'a second object joins the same epoch', json_encode($objs));
check(!is_file($p1b), 'and is released');

// ─────────────────────────────────────────────────────────────────────────────
section('Manager profile enabled too: bytes wait until its held set names the object');

BackupProfile::$enabled_for_tests = array(BackupProfile::SITE, BackupProfile::MANAGER);
$bytes2 = random_bytes(700);
list($b2, $p2, $n2) = $make_blob('wait', $bytes2);
$r = $sync_row->invoke(null, $profile, (int)$b2->key, $store);
check($r === 'pushed', 'the row is pushed', (string)$r);
check((new FileBlob($b2->key, true))->get('fbb_storage_driver') === 'cloud', 'and flipped to cloud');
check(in_array($epoch . '/' . $n2 . '.enc', $shelf_objects(), true), 'the site\'s backup storage holds it');
check(is_file($p2) && file_get_contents($p2) === $bytes2, 'the local bytes STAY: the manager profile has no held set');
$held = BackupObjects::read_held($plan);
check(isset($held[$n2]), 'the site held set names it');

// The management node's run happens: its held set names the object.
$mgr_held = BackupObjects::held_path_for(BackupProfile::MANAGER, $out);
@mkdir(dirname($mgr_held), 02775, true);
file_put_contents($mgr_held, json_encode(array('version' => 1, 'objects' => array($n2 => array('epoch' => $epoch, 'object_bytes' => BackupObjects::stored_bytes(700), 'object_sha256' => 'x')))));
$obj = $profile->backupObject((int)$b2->key);
check($obj !== null && $obj['name'] === $n2 && $obj['original'] === $p2 && in_array($p2, $obj['paths'], true),
	'backupObject() describes the waiting row: name, live original, paths', json_encode($obj));
$released = BackupObjects::release_waiting(array($obj), BackupProfile::enabled(), $out);
check($released === 1 && !is_file($p2), 'once both held sets name it, the release lets the bytes go');

// A row whose manager held set lacks it stays through a release pass.
list($b3, $p3, $n3) = $make_blob('still', random_bytes(64));
$sync_row->invoke(null, $profile, (int)$b3->key, $store);
$released = BackupObjects::release_waiting(array($profile->backupObject((int)$b3->key)), BackupProfile::enabled(), $out);
check($released === 0 && is_file($p3), 'a row the manager set lacks keeps its bytes through a release pass');

// ─────────────────────────────────────────────────────────────────────────────
section('A file that came home, changed and went out again is stored again (B526)');

// What sealing and opening a file do: other bytes under the name it has.
$opens = function ($location) use ($fx, $base, $work) {
	list($in, ) = explode('/', $location);
	$key = BackupEnvelope::open_as_site(json_decode((string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $in . '/envelope.json'), true));
	file_put_contents($work . '/v.enc', (string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $location));
	BackupObjects::decrypt_file($work . '/v.enc', $work . '/v.plain', $key);
	return file_get_contents($work . '/v.plain');
};
$goes_home = function ($blob, $path, $bytes) use ($dblink) {
	$dblink->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'local', fbb_bkt_backup_target_id = NULL, fbb_remote_key = NULL WHERE fbb_file_blob_id = ?")->execute(array($blob->key));
	file_put_contents($path, $bytes);
	return new FileBlob($blob->key, true);
};
$goes_out = function ($blob) use ($sync_row, $profile, $store) {
	return $sync_row->invoke(null, $profile, (int)$blob->key, $store);
};
$manager_holds = function ($name, $length, $as_of) use ($mgr_held) {
	file_put_contents($mgr_held, json_encode(array('version' => 1, 'objects' => array($name => array('epoch' => 'epoch-20260101_000000',
		'object_bytes' => BackupObjects::stored_bytes($length), 'object_sha256' => 'x') + ($as_of ? array('as_of' => $as_of) : array())))));
};
BackupProfile::$enabled_for_tests = array(BackupProfile::SITE, BackupProfile::MANAGER);
$first = 'sealed ' . random_bytes(800);
list($b7, $p7, $n7) = $make_blob('changed', $first);
$goes_out($b7);
$manager_holds($n7, strlen($first), BackupObjects::as_of());
check(BackupObjects::release_waiting(array($profile->backupObject((int)$b7->key)), BackupProfile::enabled(), $out) === 1, 'both backups hold it as it is: its local bytes go (precondition)');
$held7 = BackupObjects::read_held($plan)[$n7];
$second = 'opened ' . random_bytes(700);
$goes_home($b7, $p7, $first)->overwriteBytes($second);
check($goes_out($b7) === 'pushed', 'changed, and offloaded again (precondition)');
$now7 = BackupObjects::read_held($plan)[$n7];
check($now7['epoch'] !== $held7['epoch'] && $opens($now7['epoch'] . '/' . $n7 . '.enc') === $second, 'the site\'s backup storage has it as it is now', json_encode(array($held7, $now7)));
check($opens($held7['epoch'] . '/' . $n7 . '.enc') === $first, 'and as it was, where the backups from before name it');
check(is_file($p7) && BackupObjects::release_waiting(array($profile->backupObject((int)$b7->key)), BackupProfile::enabled(), $out) === 0,
	'its local bytes stay: the manager holds the file from before');
$manager_holds($n7, strlen($second), BackupObjects::as_of());
check(BackupObjects::release_waiting(array($profile->backupObject((int)$b7->key)), BackupProfile::enabled(), $out) === 1 && !is_file($p7), 'and go once it holds this one');

BackupProfile::$enabled_for_tests = array(BackupProfile::SITE);
$third = 'sealed ' . random_bytes(700);
$goes_home($b7, $p7, $second)->overwriteBytes($third);
$goes_out($b7);
$last7 = BackupObjects::read_held($plan)[$n7];
check($last7['object_bytes'] === $now7['object_bytes'] && $opens($last7['epoch'] . '/' . $n7 . '.enc') === $third, 'changed to bytes of the same length: taken again too', json_encode($last7));
check(($last7['as_of'] ?? '') !== '' && BackupObjects::is_current($last7, $profile->backupObject((int)$b7->key)) && !BackupObjects::is_current($now7, $profile->backupObject((int)$b7->key)),
	'and the entry says as of when, which is all that tells the two apart (B583)', json_encode($last7));

// A file that still has the hash it was made with never changed.
list($b8, $p8, $n8) = $make_blob('unchanged', $first);
$b8->set('fbb_sha256', hash('sha256', $first));
$b8->save();
$goes_out($b8);
$held8 = BackupObjects::read_held($plan)[$n8];
$goes_home($b8, $p8, $first);
$goes_out($b8);
check(BackupObjects::read_held($plan)[$n8] === $held8 && !is_file($p8), 'one that came home and went out unchanged is not stored again');
@unlink($mgr_held);
$epoch = BackupObjects::read_epoch($plan)['id'];

// ─────────────────────────────────────────────────────────────────────────────
section('A release holds the row, and asks it again (B550, B565)');

BackupProfile::$enabled_for_tests = array(BackupProfile::SITE, BackupProfile::MANAGER);
$release = function (array $obj) use ($out) { return BackupObjects::release_waiting(array($obj), BackupProfile::enabled(), $out); };
$lock_of = function ($blob) { return '(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', ' . (int)$blob->key . ')'; };
list($b9, $p9, $n9) = $make_blob('rewritten', $first);
$goes_out($b9);
$manager_holds($n9, strlen($first), BackupObjects::as_of());
$listed = $profile->backupObject((int)$b9->key);
// What a pull-back and a rewrite do first: other bytes are there, the row says cloud still, and it is held.
$rival = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
$rival->query('SELECT pg_advisory_lock' . $lock_of($b9));
$changed = strrev($first);   // as long as the old ones: their length gives nothing away
file_put_contents($p9, $changed);
check($release($listed) === 0 && is_file($p9) && file_get_contents($p9) === $changed, 'every backup holds the file as it was offloaded, and somebody is changing it: the bytes stay');
$dblink->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'local' WHERE fbb_file_blob_id = ?")->execute(array($b9->key));
$rival->query('SELECT pg_advisory_unlock' . $lock_of($b9));
check($release($listed) === 0 && is_file($p9), 'its row says local by then, whatever the listing said: they stay');
$dblink->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud' WHERE fbb_file_blob_id = ?")->execute(array($b9->key));
file_put_contents($p9, $second);
check($release($listed) === 0 && is_file($p9), 'nor do they go where the file store holds something of another length');
file_put_contents($p9, $first);
$answering = CloudStorageDriverFactory::$test_drivers[$listed['target_id']];
CloudStorageDriverFactory::$test_drivers[$listed['target_id']] = new class extends InMemoryBlobDriver {
	public function head(string $remote_key): ?array { throw new RuntimeException('mock: down'); }
};
check($release($listed) === 0 && is_file($p9), 'nor while the file store cannot be asked');
CloudStorageDriverFactory::$test_drivers[$listed['target_id']] = $answering;
check($release($listed) === 1 && !is_file($p9), 'a copy of what the file store holds goes');
@unlink($mgr_held);

BackupProfile::$enabled_for_tests = array();
section('A change made with an old picture of the row (B565)');
list($b11) = $make_blob('worked-on', $first);
$others_may = function () use ($rival, $lock_of, $b11) {
	$got = (bool)$rival->query('SELECT pg_try_advisory_lock' . $lock_of($b11))->fetchColumn();
	if ($got) { $rival->query('SELECT pg_advisory_unlock' . $lock_of($b11)); }
	return $got;
};
check((new ReflectionMethod('FileBlob', 'held'))->invoke($b11, $others_may) === false && $others_may(), 'while a file\'s bytes are being changed nobody else has its row, and afterwards they may');
$same_length = strrev($first);
list($b10, $p10, $n10) = $make_blob('pushed', $first);
$loaded_before = new FileBlob($b10->key, true);
check($goes_out($b10) === 'pushed' && !is_file($p10), 'offloaded after it was loaded (precondition)');
check($loaded_before->overwriteBytes($same_length) === true, 'it is rewritten');
$now10 = new FileBlob($b10->key, true);
check($now10->get('fbb_storage_driver') === 'local' && $now10->read_bytes() === $same_length && !isset($bucket->objects[$n10]),
	'it came home first: the row names the new bytes, not the old ones in the file store', json_encode($now10->get('fbb_storage_driver')));

section('An upload shares the bytes it matched, and no others (B577)');
$its_own = 'shared ' . random_bytes(900);   // no other file here has these bytes
list($b11, $p11, $n11) = $make_blob('shared', $its_own);
$b11->set('fbb_sha256', hash('sha256', $its_own));
$b11->save();
$found = FileBlob::find_dedup(hash('sha256', $its_own), strlen($its_own), true);
check($found !== null && (int)$found->key === (int)$b11->key, 'the same bytes are found (precondition)');
check((new FileBlob($b11->key, true))->overwriteBytes($second) === true && FileBlob::retain($found->key, $found) === false, 'rewritten since: no reference is taken');
check(FileBlob::retain($b11->key, new FileBlob($b11->key, true)) === true, 'as it is, one is');
check((new FileBlob($b11->key, true))->overwriteBytes($first) === false && file_get_contents($p11) === $second, 'a blob two files share is not rewritten');
$two = new FileBlob($b11->key, true);
FileBlob::release($b11->key);
check($two->flipVisibility(false) === false && is_file($p11) && (new FileBlob($b11->key, true))->is_private_bool(), 'nor moved for a caller that counted other references');

section('A size cut from a picture that is not that one any more is not kept (B576)');
$as_it_was = new ReflectionMethod('FileBlob', 'held_as_it_was');
$placement = new ReflectionMethod('FileBlob', 'read_placement');
$cutter = new FileBlob($b11->key, true);
$was = $placement->invoke($cutter);
$kept = 0;
$keep = function () use (&$kept) { $kept++; };
check($as_it_was->invoke($cutter, $was, $keep) === true && $kept === 1, 'the picture is as it was: kept');
(new FileBlob($b11->key, true))->overwriteBytes($first);
check($as_it_was->invoke($cutter, $was, $keep) === false && $kept === 1, 'it was sealed meanwhile: not kept');

section('A rewrite never writes over the only copy (B538)');
$old = fopen($p10, 'rb');
check((new FileBlob($b10->key, true))->overwriteBytes($third) === true && file_get_contents($p10) === $third, 'the new bytes are in place');
check(stream_get_contents($old) === $same_length, 'and were not written over the old ones, which a stop would have cut off');
fclose($old);
check(!glob($p10 . '.*'), 'nothing is left beside it');
$old = fopen($p10, 'rb');
$new_file = $work . '/new.bin';
file_put_contents($new_file, $second);
check((new FileBlob($b10->key, true))->overwriteBytesFromPath($new_file) === true && file_get_contents($p10) === $second && !is_file($new_file), 'nor by a file moved into its place');
check(stream_get_contents($old) === $third, 'the old bytes were not written over');
fclose($old);

// ─────────────────────────────────────────────────────────────────────────────
section('A failed tick store leaves the bytes, the row cloud, and no ciphertext');

$fx_fail = s3fx_start(array('FIXTURE_FAIL_PUT' => 1));
if ($fx_fail === null) {
	harness_skip('failed tick store', 'no second fixture');
} else {
	harness_defer(function() use ($fx_fail) { s3fx_stop($fx_fail); });
	$fail_plan = $site_plan(s3fx_creds($fx_fail), $slug . '-fail');
	$fail_plan['base_dir'] = $fail_plan['output_dir'] = $work . '/failshelf';
	@mkdir($work . '/failshelf', 0700, true);
	BackupProfile::$enabled_for_tests = array(BackupProfile::SITE);
	BackupObjects::$test_hooks = array('site_plan' => $fail_plan);
	$bytes4 = random_bytes(300);
	list($b4, $p4, $n4) = $make_blob('fail', $bytes4);
	$r = $sync_row->invoke(null, $profile, (int)$b4->key, cloud_test_store(new RecordingMockDriver()));
	check($r === 'pushed', 'the offload itself succeeds', (string)$r);
	check((new FileBlob($b4->key, true))->get('fbb_storage_driver') === 'cloud', 'the row is cloud');
	check(is_file($p4) && file_get_contents($p4) === $bytes4, 'the local bytes stay');
	check(s3fx_keys($fx_fail) === array(), 'nothing landed in backup storage');
	check(!glob($work . '/failshelf/objects/tmp/*'), 'no ciphertext is left behind');
	check(!is_file($work . '/failshelf/objects/epoch.json'), 'no epoch is recorded for an envelope backup storage never took');
	check(!is_file($work . '/failshelf/objects/held.json'), 'and nothing is held');
	BackupObjects::$test_hooks = array('site_plan' => $plan);
}

// ─────────────────────────────────────────────────────────────────────────────
section('The store step waits on the tick\'s row lock');

BackupProfile::$enabled_for_tests = array(BackupProfile::SITE);
list($b5, $p5, $n5) = $make_blob('lock', random_bytes(64));
$other = new PDO('pgsql:host=localhost dbname=' . $settings->get_setting('dbname', true, true),
	(string)$settings->get_setting('dbusername', true, true),
	(string)$settings->get_setting('dbpassword', true, true));
$other->query('SELECT pg_advisory_lock(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', ' . (int)$b5->key . ')');
$dblink->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud' WHERE fbb_file_blob_id = ?")->execute(array($b5->key));
$obj5 = $profile->backupObject((int)$b5->key);
$r = BackupObjects::store_object($plan, BackupObjects::epoch($plan), $obj5, $p5);
check($r === null, 'store_object() steps back while another session holds the row (the tick pushing it)');
check(!in_array($epoch . '/' . $n5 . '.enc', $shelf_objects(), true), 'and uploads nothing');
$other->query('SELECT pg_advisory_unlock(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', ' . (int)$b5->key . ')');
$other = null;
$r = BackupObjects::store_object($plan, BackupObjects::epoch($plan), $obj5, $p5);
check(is_array($r) && in_array($epoch . '/' . $n5 . '.enc', $shelf_objects(), true), 'and stores once the lock is free');

// ─────────────────────────────────────────────────────────────────────────────
section('A blob permanently deleted while waiting leaves no local file');

// A cloud row with local bytes: refcount to zero → reclaim. Cloud offload is
// off on dev, so the bucket delete has no driver (logged as an orphan) and
// the local paths are what is left to remove.
list($b6, $p6, $n6) = $make_blob('reclaim', random_bytes(64));
$thumb_dir = $restricted_dir . '/avatar';
if (!is_dir($thumb_dir)) { @mkdir($thumb_dir, 0777, true); }
$dblink->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_mime_type = 'image/png' WHERE fbb_file_blob_id = ?")->execute(array($b6->key));
file_put_contents($thumb_dir . '/' . $n6, 'thumb');
$temp_paths[] = $thumb_dir . '/' . $n6;
FileBlob::release((int)$b6->key);
FileBlob::flushDeferredReclaims();
check(!(new FileBlob($b6->key, true))->key, 'the row is gone');
check(!is_file($p6), 'the waiting original is gone');
check(!is_file($thumb_dir . '/' . $n6), 'and its variant');

harness_finish();
