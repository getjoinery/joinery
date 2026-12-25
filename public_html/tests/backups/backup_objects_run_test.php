<?php
/** @joinery-test
 * name: backup_objects_run
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [includes/BackupRunner.php, includes/BackupBroker.php]
 * timeout: 300
 */
/**
 * A run that carries the site's offloaded files
 * (specs/implemented/backup_offloaded_files.md), against a local provider, a throwaway
 * tree and a throwaway database:
 *
 *   - the first run stores every cloud blob backup storage lacks — local originals
 *     and one fetched from the file store (catch-up) — under one epoch whose
 *     envelope the site key opens, writes the index as an artifact of the
 *     run (manifest, shelf, history), excludes every cloud blob's paths from
 *     the archive, records the held set, and releases the local bytes
 *   - a second run stores only what is new; a wiped held.json and a chain
 *     break re-store nothing (the listing and the newest index say what is
 *     held)
 *   - the store budget stops the step with at most one object's temporaries
 *   - a manager run reading an index by link, with no listing, stores only
 *     what the index lacks
 *   - a manager request without objects stores nothing and holds nothing
 *   - a database-only run carries no index
 *   - a standalone whole-site run carries an index named beside its archive
 *   - an object that changed since it was stored is stored again under another
 *     epoch, in both profiles, once; until then the index names the copy from
 *     before and the local bytes stay
 *   - site retention deletes an object only when no retained index names it
 *   - what is held under an epoch this machine's own key does not open is
 *     stored again under one it does; a file the site cannot read stays named
 *     where it is until a run can
 *   - never under the epoch whose envelope in backup storage does not open;
 *     another machine's later copy of a name takes nothing from this
 *     machine's own; a copy that cannot be made again does not fail the run
 *   - a run cut off before it wrote held.json is taken from its index: the
 *     next run stores nothing over what that index names
 *
 * Run: php tests/backups/backup_objects_run_test.php
 *
 * @version 1.6 - a machine whose own backup key was replaced stores its offloaded files again; never under the epoch that
 *                does not open; another machine's later copy; a copy that cannot be made again; a run cut off before
 *                it wrote held.json; the still-to-copy count
 * @version 1.5 - epochs started in one second, and by two processes at once; a file that comes home during a run
 * @version 1.4 - an object that changed
 * @version 1.3 - a foreign site key is an X-Wing key (post-quantum sealing WP1)
 * @version 1.2 - aged rows are marked as found surplus a day before, so a run's retention deletes on the window alone
 * @version 1.1 - one file store: an object's visibility reads private
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
// Runs in a row stamp chain ids and archive names a second apart without sleeping between them.
BackupChain::$unique_seconds_for_tests = true;
harness_defer(function () { BackupChain::$unique_seconds_for_tests = false; });
require_once(__DIR__ . '/../lib/s3_fixtures.php');
require_once(__DIR__ . '/../lib/cloud_fixtures.php');

require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));

$fx = s3fx_start();
if ($fx === null) {
	harness_skip('objects run', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function() use ($fx) { s3fx_stop($fx); });

// ── A throwaway site with an uploads tree, a tiny database, a scratch backup dir ──
$work = sys_get_temp_dir() . '/jy_objects_run_' . getmypid();
$tree = $work . '/site';
$up   = $tree . '/static_files/uploads';
$out  = $work . '/backups';
@mkdir($tree . '/public_html', 0755, true);
@mkdir($up . '/thumb', 0755, true);
@mkdir($tree . '/uploads', 0755, true);
@mkdir($out, 0700, true);
file_put_contents($tree . '/public_html/index.php', '<?php echo "hello";');
file_put_contents($tree . '/public_html/kept.txt', 'a plain file that stays in the archive');
// A tree that says it is a container, so backup_project.sh skips the vhost lookup.
@mkdir($tree . '/config', 0755, true);
file_put_contents($tree . '/config/Globalvars_site.php', "<?php\n\$this->settings['deployment_environment'] = 'docker';\n"
	. "\$this->settings['dbusername'] = " . var_export((string)Globalvars::get_instance()->get_setting('dbusername', true, true), true) . ";\n"
	. "\$this->settings['dbpassword'] = " . var_export((string)Globalvars::get_instance()->get_setting('dbpassword', true, true), true) . ";\n"
	. "\$this->settings['dbname'] = '" . 'jy_objects_' . getmypid() . "';\n");
harness_defer(function() use ($work) {
	exec('chmod -R u+rwX ' . escapeshellarg($work) . ' 2>/dev/null; rm -rf ' . escapeshellarg($work));
});

$dbname = 'jy_objects_' . getmypid();
$pdo = DbConnector::get_instance()->get_db_link();
$pdo->exec('CREATE DATABASE "' . $dbname . '" TEMPLATE template0');
harness_defer(function() use ($pdo, $dbname) { $pdo->exec('DROP DATABASE IF EXISTS "' . $dbname . '"'); });
$scratch = new PDO('pgsql:host=localhost dbname=' . $dbname, (string)Globalvars::get_instance()->get_setting('dbusername', true, true), (string)Globalvars::get_instance()->get_setting('dbpassword', true, true));
$scratch->exec('CREATE TABLE t (id int); INSERT INTO t VALUES (1)');
$scratch = null;
putenv('PGPASSWORD=' . (string)Globalvars::get_instance()->get_setting('dbpassword', true, true));
putenv('PGUSER=' . (string)Globalvars::get_instance()->get_setting('dbusername', true, true));

// The offloaded blobs, as the storage profiles would describe them. Ids are
// negative so the per-row advisory locks collide with no real blob's. The
// file store (the fake bucket offload pushed to) holds every blob's bytes,
// as it would; catch-up fetches from it when no local copy is left.
$blobs = array();
$store = new InMemoryBlobDriver();
$blob = function ($id, $name, $bytes = null, $variants = array('thumb')) use (&$blobs, $up, $tree, $store) {
	$paths = array($up . '/' . $name);
	foreach ($variants as $v) { $paths[] = $up . '/' . $v . '/' . $name; }
	$paths[] = $tree . '/uploads/' . $name;
	if ($bytes !== null) {
		file_put_contents($up . '/' . $name, $bytes);
		foreach ($variants as $v) { file_put_contents($up . '/' . $v . '/' . $name, 'variant of ' . $name); }
		$store->objects[$name] = $bytes;
	}
	$blobs[$name] = array('id' => $id, 'name' => $name, 'original' => $up . '/' . $name, 'paths' => $paths,
		'remote_key' => $name, 'content_type' => 'application/octet-stream', 'visibility' => 'private');
};
$a_bytes = random_bytes(70000);
$blob(-9001, 'a.jpg', $a_bytes);
$blob(-9002, 'b.bin', random_bytes(3000), array());
$blob(-9003, 'c.pdf', null, array());           // offloaded before the store existed: no local bytes
$store->objects['c.pdf'] = 'catch-up bytes of c ' . random_bytes(500);

BackupObjects::$test_hooks = array(
	'enumerator' => function () use (&$blobs) { return array_values($blobs); },
	'catchup'    => $store,
);
BackupProfile::$enabled_for_tests = array('manager');
harness_defer(function () { BackupObjects::$test_hooks = array(); BackupProfile::$enabled_for_tests = null; });

$slug = 'objects-run-' . getmypid();
$make_plan = function ($slug, array $over = array()) use ($fx, $out, $tree, $dbname) {
	$plan = BackupRunner::plan(array('profile' => 'manager', 'manager' => array(
		'bucket' => 'bkt', 'credentials' => s3fx_creds($fx), 'slug' => $slug,
		'type' => 'project', 'mode' => 'chain', 'delete_local_after_upload' => 0, 'keep_local_days' => 0,
		'target_name' => 'local fixture',
	)));
	$plan['base_dir']    = $out;
	$plan['output_dir']  = $out . '/manager';
	$plan['project']     = 'site';
	$plan['project_dir'] = $tree;
	$plan['database']    = $dbname;
	// A manager plan in backup storage this test can list: the site profile's way of
	// reading backup storage, and its own pruning, on the fixture.
	$plan['objects']        = true;
	$plan['objects_source'] = 'listing';
	$plan['prunes_cloud']   = true;
	$plan['keep_days']      = 365;
	return array_merge($plan, $over);
};
$plan = $make_plan($slug);
$base = 'joinery-backups/' . $slug . '/manager/';

$execute_chain = new ReflectionMethod('BackupRunner', 'execute_chain');
$execute_full = new ReflectionMethod('BackupRunner', 'execute_full');
$run = function (array $p, $full = false) use ($execute_chain, $execute_full) {
	$history = new BackupHistory(NULL);
	$history->set('bkh_type', $p['type']);
	$history->set('bkh_outcome', 'running');
	$history->set('bkh_slug', $p['slug']);
	$history->set('bkh_profile', $p['profile']);
	$history->set('bkh_recovery_fpr', $p['recovery_fpr']);
	$history->set('bkh_encrypted', true);
	$history->set('bkh_target_name', 'local fixture');
	$history->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $history->key);
	$error = null;
	try {
		$result = ($full ? $execute_full : $execute_chain)->invoke(null, $p, $history);
	} catch (\Throwable $e) {
		$result = null;
		$error = $e->getMessage();
	}
	return array($result, $error, $history);
};
$shelf_index = function ($key) use ($fx, $work) {
	$bytes = s3fx_object($fx, 'bkt', '/' . $key);
	if ($bytes === null) { return null; }
	file_put_contents($work . '/idx.json.gz', $bytes);
	return BackupObjects::read_index_file($work . '/idx.json.gz');
};
$object_keys = function ($prefix) use ($fx) {
	$out = array();
	foreach (s3fx_keys($fx) as $k) { if (strpos($k, $prefix) === 0) { $out[] = substr($k, strlen($prefix)); } }
	sort($out);
	return $out;
};
$list_archive = function ($bytes, $data_key) use ($work) {
	$enc = $work . '/dl.enc'; $keyf = $work . '/dl.key';
	file_put_contents($enc, $bytes);
	file_put_contents($keyf, $data_key);
	exec('( openssl enc -d -aes-256-cbc -pbkdf2 -pass fd:3 -in ' . escapeshellarg($enc) . ' 3< ' . escapeshellarg($keyf) . ' | tar -tz ) 2>&1', $lines, $rc);
	@unlink($enc); @unlink($keyf);
	return array($rc, $lines);
};
$chain_dir_of = function ($plan) {
	$dirs = glob($plan['output_dir'] . '/' . BackupChain::DIR_PREFIX . '*', GLOB_ONLYDIR) ?: array();
	usort($dirs, function ($a, $b) { return strcmp($b, $a); });
	return $dirs[0] ?? '';
};

// ─────────────────────────────────────────────────────────────────────────────
section('The first run stores every cloud blob backup storage lacks and indexes them');

list($result, $error, $history) = $run($plan);
check($error === null && ($result['status'] ?? '') === 'success', 'the run succeeds', (string)$error . ' ' . json_encode($result));
$chain_d = $chain_dir_of($plan);
$chain_id = basename($chain_d);
$manifest = BackupChain::read($chain_d . '/manifest.json');
$run0 = $manifest['runs'][0];

$objects_on_shelf = $object_keys('bkt/' . $base . 'objects/');
$epochs = array_values(array_unique(array_map(function ($k) { return explode('/', $k)[0]; }, $objects_on_shelf)));
check(count($epochs) === 1 && preg_match('/^epoch-\d{8}_\d{6}$/', $epochs[0]), 'everything went under one epoch', json_encode($epochs));
$epoch = $epochs[0] ?? '';
check($objects_on_shelf === array($epoch . '/a.jpg.enc', $epoch . '/b.bin.enc', $epoch . '/c.pdf.enc', $epoch . '/envelope.json'),
	'backup storage holds the three objects and the epoch envelope', json_encode($objects_on_shelf));

$epoch_file = json_decode(file_get_contents($plan['output_dir'] . '/objects/epoch.json'), true);
check(($epoch_file['id'] ?? '') === $epoch, 'epoch.json records the epoch', json_encode($epoch_file['id'] ?? null));
$env_shelf = json_decode((string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/envelope.json'), true);
check(is_array($env_shelf) && ($env_shelf['artifact'] ?? '') === $epoch && $env_shelf === $epoch_file['envelope'],
	'the envelope in backup storage is the epoch\'s, artifact = epoch id, and epoch.json holds a copy');
$epoch_key = BackupEnvelope::open_as_site($env_shelf);
$kinds = array_map(function ($r) { return $r['kind']; }, $env_shelf['recipients']);
check($kinds === array('recovery', 'site'), 'sealed to recovery and site, like a chain', json_encode($kinds));

$a_enc = s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc');
file_put_contents($work . '/a.enc', $a_enc);
BackupObjects::decrypt_file($work . '/a.enc', $work . '/a.plain', $epoch_key);
check(file_get_contents($work . '/a.plain') === $a_bytes, 'a stored object decrypts with the epoch key to the original');
$c_enc = s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/c.pdf.enc');
file_put_contents($work . '/c.enc', $c_enc);
BackupObjects::decrypt_file($work . '/c.enc', $work . '/c.plain', $epoch_key);
check(file_get_contents($work . '/c.plain') === $store->objects['c.pdf'], 'the catch-up object was fetched from the file store and stored');

$idx_art = $run0['artifacts']['objects'] ?? null;
check($idx_art !== null && $idx_art['name'] === 'objects-0000.json.gz', 'the manifest carries the objects index', json_encode($idx_art));
$idx_bytes = s3fx_object($fx, 'bkt', '/' . $base . $chain_id . '/objects-0000.json.gz');
check($idx_bytes !== null && strlen($idx_bytes) === (int)$idx_art['bytes'] && hash('sha256', $idx_bytes) === $idx_art['sha256'],
	'the index is in backup storage with the manifest\'s bytes and hash');
$index = $shelf_index($base . $chain_id . '/objects-0000.json.gz');
$by = array(); foreach ($index['objects'] as $e) { $by[$e['name']] = $e; }
check(count($by) === 3 && $by['a.jpg']['stored'] && $by['b.bin']['stored'] && $by['c.pdf']['stored'], 'the index marks all three stored');
check($by['a.jpg']['object_bytes'] === strlen($a_enc) && $by['a.jpg']['object_sha256'] === hash('sha256', $a_enc), 'with the encrypted size and hash');
check($index['epochs'] === array($epoch) && $index['run'] === $chain_id . '/0' && $index['profile'] === 'manager', 'epochs, run and profile');
$plan_r = BackupChain::restore_plan($manifest, 0);
check(($plan_r['objects']['name'] ?? '') === 'objects-0000.json.gz', 'restore_plan() returns it');

$hist_kinds = array_map(function ($a) { return $a['kind']; }, $history->artifacts());
check(in_array('objects', $hist_kinds, true), 'the history row records the index artifact', json_encode($hist_kinds));
$hist_obj = null; foreach ($history->artifacts() as $a) { if ($a['kind'] === 'objects') { $hist_obj = $a; } }
check(($hist_obj['key'] ?? '') === $base . $chain_id . '/objects-0000.json.gz', 'with its bucket key');
check(strpos((string)$history->get('bkh_message'), '3 of 3 offloaded files in backup storage, 3 copied this run') !== false,
	'the history message counts the objects', (string)$history->get('bkh_message'));
check(strpos((string)$result['message'], 'copied 3 offloaded files') !== false && strpos((string)$result['message'], 'released 2 local cop') !== false,
	'the task message says what was copied and released', $result['message']);

$chain_key = BackupEnvelope::open_as_site($manifest['envelope']);
$files0 = s3fx_object($fx, 'bkt', '/' . $base . $chain_id . '/data-0000.tar.gz.enc');
list($rc, $members) = $list_archive($files0, $chain_key);
list($crc, $code_members) = $list_archive(s3fx_object($fx, 'bkt', '/' . $base . $chain_id . '/code-0000.tar.gz.enc'), $chain_key);
check($rc === 0 && $crc === 0 && in_array('public_html/kept.txt', $code_members, true), 'the archives carry the plain tree', 'rc ' . $rc . '/' . $crc);
$leaked = array_values(array_filter($members, function ($m) { return strpos($m, 'uploads/') !== false && preg_match('#/(a\.jpg|b\.bin|c\.pdf)$#', $m); }));
check($leaked === array(), 'and none of the cloud blobs\' paths — original or variant', json_encode($leaked));
check(in_array('site/static_files/uploads/thumb/', $members, true) || in_array('site/static_files/uploads/', $members, true), 'the uploads directories themselves are archived');

$held = BackupObjects::read_held($plan);
check(is_array($held) && array_keys($held) === array('a.jpg', 'b.bin', 'c.pdf'), 'held.json names the three', json_encode(array_keys((array)$held)));
check($held['a.jpg']['object_sha256'] === hash('sha256', $a_enc) && $held['a.jpg']['epoch'] === $epoch, 'with hash and epoch');
check(!is_file($up . '/a.jpg') && !is_file($up . '/thumb/a.jpg') && !is_file($up . '/b.bin'), 'the local bytes were released: the only enabled profile holds them');
check(!glob($plan['output_dir'] . '/objects/tmp/*'), 'no temporary is left in objects/tmp');
check(!glob($plan['output_dir'] . '/objects/.exclude-*'), 'the exclude file was removed');
$st = stat($plan['output_dir'] . '/objects');
check(($st['mode'] & 02775) === 02775, 'the objects directory is 2775', decoct($st['mode'] & 07777));

// ─────────────────────────────────────────────────────────────────────────────
section('A second run stores only what is new');

$blob(-9004, 'd.jpg', random_bytes(2000));
$a_enc_before = $a_enc;
list($result, $error, $history2) = $run($plan);
check($error === null && ($result['status'] ?? '') === 'success', 'the second run succeeds', (string)$error);
$objects_on_shelf = $object_keys('bkt/' . $base . 'objects/');
check($objects_on_shelf === array($epoch . '/a.jpg.enc', $epoch . '/b.bin.enc', $epoch . '/c.pdf.enc', $epoch . '/d.jpg.enc', $epoch . '/envelope.json'),
	'd.jpg joined the same epoch', json_encode($objects_on_shelf));
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc') === $a_enc_before, 'a.jpg was not re-stored (its ciphertext is byte-identical)');
$index = $shelf_index($base . $chain_id . '/objects-0001.json.gz');
check(count($index['objects']) === 4, 'the second index names four');
check(strpos((string)$result['message'], 'copied 1 offloaded file ') !== false, 'the message says one copied', $result['message']);
check(!is_file($up . '/d.jpg'), 'd.jpg\'s local bytes were released');

// ─────────────────────────────────────────────────────────────────────────────
section('A wiped held.json and a chain break re-store nothing');

@unlink($plan['output_dir'] . '/objects/held.json');
list($result, $error) = $run($plan);
check($error === null, 'the run succeeds without held.json', (string)$error);
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc') === $a_enc_before, 'nothing re-stored: the listing and the newest index say what is held');
$held = BackupObjects::read_held($plan);
check(is_array($held) && count($held) === 4 && $held['a.jpg']['object_sha256'] === hash('sha256', $a_enc_before), 'held.json is rebuilt with the hashes the index recorded');
$index = $shelf_index($base . $chain_id . '/objects-0002.json.gz');
$by = array(); foreach ($index['objects'] as $e) { $by[$e['name']] = $e; }
check($by['a.jpg']['object_sha256'] === hash('sha256', $a_enc_before), 'the third index still carries a.jpg\'s hash');

@unlink($plan['output_dir'] . '/.' . $slug . '.data.snar');
list($result, $error) = $run($plan);
check($error === null && strpos((string)$result['message'], 'Full backup') === 0, 'a new chain starts after the snapshot is lost', (string)$error . ' ' . ($result['message'] ?? ''));
$chain2_d = $chain_dir_of($plan);
check($chain2_d !== $chain_d, 'in a new directory');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc') === $a_enc_before, 'the new chain re-copies nothing');
$index = $shelf_index($base . basename($chain2_d) . '/objects-0000.json.gz');
check(count($index['objects']) === 4 && $index['epochs'] === array($epoch), 'its index names the same four objects in the same epoch');

// ─────────────────────────────────────────────────────────────────────────────
section('The store budget stops the step, with at most one object\'s temporaries');

$blob(-9005, 'e1.bin', random_bytes(1500), array());
$blob(-9006, 'e2.bin', random_bytes(1500), array());
$blob(-9007, 'e3.bin', random_bytes(1500), array());
$epoch_fn = function () use ($plan) { return BackupObjects::epoch($plan); };
$held_now = BackupObjects::read_held($plan);
$r = BackupObjects::store_missing($plan, $epoch_fn, array_values($blobs), $held_now, 1, 600);
check(count($r['stored']) === 1 && $r['budget_hit'] === true, 'a one-byte budget stores one object and reports the budget', json_encode(array_keys($r['stored'])) . ' ' . json_encode($r['budget_hit']));
check(!glob($plan['output_dir'] . '/objects/tmp/*'), 'no temporary remains after the step');
$r2 = BackupObjects::store_missing($plan, $epoch_fn, array_values($blobs), $held_now, 1, 0);
check(count($r2['stored']) === 0 && $r2['budget_hit'] === true, 'a zero-second budget stores nothing', json_encode(array_keys($r2['stored'])));
$r3 = BackupObjects::store_missing($plan, $epoch_fn, array_values($blobs), $held_now + $r['stored'], 1 << 30, 600);
check(count($r3['stored']) === 2 && $r3['budget_hit'] === false, 'the next step takes the rest', json_encode(array_keys($r3['stored'])));
$r4 = BackupObjects::store_missing($plan, $epoch_fn, array_values($blobs), $held_now + $r['stored'] + $r3['stored'], 1 << 30, 600);
check($r4['attempted'] === 0, 'and nothing remains to store');
// Bring held.json up to date so the later runs see these as held.
BackupObjects::write_held($plan, $held_now + $r['stored'] + $r3['stored']);
foreach (array('e1.bin', 'e2.bin', 'e3.bin') as $n) { @unlink($up . '/' . $n); }

section('The run\'s store step waits on the tick\'s row lock');
$blob(-9008, 'locked.bin', random_bytes(100), array());
$other = new PDO('pgsql:host=localhost dbname=' . Globalvars::get_instance()->get_setting('dbname', true, true),
	(string)Globalvars::get_instance()->get_setting('dbusername', true, true),
	(string)Globalvars::get_instance()->get_setting('dbpassword', true, true));
$other->query('SELECT pg_advisory_lock(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', -9008)');
$r = BackupObjects::store_object($plan, BackupObjects::epoch($plan), $blobs['locked.bin'], $up . '/locked.bin');
check($r === null, 'store_object() returns null while another session holds the row lock');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/locked.bin.enc') === null, 'and nothing was uploaded');
$other->query('SELECT pg_advisory_unlock(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', -9008)');
$other = null;
$r = BackupObjects::store_object($plan, BackupObjects::epoch($plan), $blobs['locked.bin'], $up . '/locked.bin');
check(is_array($r) && $r['epoch'] === $epoch, 'once released, the store proceeds', json_encode($r));
BackupObjects::held_add($plan, 'locked.bin', $r);
@unlink($up . '/locked.bin');

// ─────────────────────────────────────────────────────────────────────────────
section('A manager run reading the index by link, with no listing, stores only what the index lacks');

// The newest index in backup storage names everything but a new blob; the link
// fetch is stubbed (the fixture speaks http; the real fetch insists on https).
// e1/e3 were stored outside any index: the manager profile has no listing to
// say so, and re-stores them from the file store (one run's worth). e2 is
// made unfetchable as well, so it can only be indexed as not stored.
$blob(-9009, 'f.jpg', random_bytes(1200));
unset($store->objects['e2.bin']);
$index_key = $base . basename($chain2_d) . '/objects-0000.json.gz';
$fetched = 0;
BackupObjects::$test_hooks['fetch'] = function ($url, $sink) use ($fx, $index_key, &$fetched) {
	$fetched++;
	if ($url !== 'https://shelf.invalid/' . $index_key . '?sig=test') { return false; }
	file_put_contents($sink, s3fx_object($fx, 'bkt', '/' . $index_key));
	return true;
};
$link_plan = $make_plan($slug, array('objects_source' => 'index', 'objects_index_url' => 'https://shelf.invalid/' . $index_key . '?sig=test'));
@unlink($link_plan['output_dir'] . '/objects/held.json');
$lists_before = s3fx_count($fx, 'list');
$puts_before = s3fx_count($fx, 'put');
list($result, $error) = $run($link_plan);
check($error === null, 'the run succeeds', (string)$error);
check($fetched === 1, 'the index link was fetched once');
check(s3fx_count($fx, 'list') === $lists_before, 'backup storage was never listed');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/f.jpg.enc') !== null, 'the blob the index lacked was stored');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc') === $a_enc_before, 'the ones it named were not');
$held = BackupObjects::read_held($link_plan);
check(isset($held['a.jpg']) && isset($held['f.jpg']) && isset($held['e1.bin']) && !isset($held['e2.bin']),
	'held.json = the index\'s stored set plus this run\'s store; e1.bin was re-stored from the file store, e2.bin could not be', json_encode(array_keys((array)$held)));
$idx = $shelf_index($base . basename($chain_dir_of($link_plan)) . '/' . BackupChain::artifact_name('objects', count(BackupChain::read($chain_dir_of($link_plan) . '/manifest.json')['runs']) - 1));
$by = array(); foreach ($idx['objects'] as $e) { $by[$e['name']] = $e; }
check(isset($by['e2.bin']) && $by['e2.bin']['stored'] === false, 'an object the index did not name and the run could not store is indexed as not stored');
check(isset($by['e1.bin']) && $by['e1.bin']['stored'] === true, 'one it could re-store is indexed as stored');
unset(BackupObjects::$test_hooks['fetch']);
$store->objects['e2.bin'] = 'e2 is back';

$nolink_plan = $make_plan($slug, array('objects_source' => 'index', 'objects_index_url' => ''));
@unlink($nolink_plan['output_dir'] . '/objects/held.json');
$blob(-9010, 'g.bin', random_bytes(64), array());
list($result, $error) = $run($nolink_plan);
check($error === null, 'a run with no index link succeeds', (string)$error);
$after = s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc');
check($after !== null && $after !== $a_enc_before, 'with no link and no held.json nothing is held, so backup storage\'s objects are stored again from the file store (bounded to one run\'s worth)');
$a_enc_before = $after;

// ─────────────────────────────────────────────────────────────────────────────
section('An object the file store no longer has does not fail the backup');

$blob(-9013, 'z.bin', null, array());            // cloud row, no local bytes, and not in the file store either
list($result, $error, $history_z) = $run($plan);
check($error === null && ($result['status'] ?? '') === 'success', 'the run succeeds', (string)$error);
check(strpos((string)$result['message'], '1 offloaded file could not be read from the file store') !== false, 'and says the file store could not supply it', $result['message']);
check(strpos((string)$history_z->get('bkh_message'), '1 not in the file store') !== false, 'the history row says so too', (string)$history_z->get('bkh_message'));
$idx = $shelf_index($base . basename($chain_dir_of($plan)) . '/' . BackupChain::artifact_name('objects', count(BackupChain::read($chain_dir_of($plan) . '/manifest.json')['runs']) - 1));
$by = array(); foreach ($idx['objects'] as $e) { $by[$e['name']] = $e; }
check(isset($by['z.bin']) && $by['z.bin']['stored'] === false, 'the index is honest about it');
check(!glob($plan['output_dir'] . '/objects/tmp/*'), 'and no temporary is left');
unset($blobs['z.bin']);

// ─────────────────────────────────────────────────────────────────────────────
section('A file that comes home while the run is going keeps its local bytes');

// Listed when the run starts, and its row says local by the time the run ends:
// the store's copy is gone by then, so the local one is the file.
$blob(-9030, 'home.bin', random_bytes(900), array());
$blob(-9031, 'still-away.bin', random_bytes(900), array());
$home_plan = $make_plan($slug . '-home', array('output_dir' => $out . '/home/manager', 'base_dir' => $out . '/home'));
$listed = 0;
$enumerator = BackupObjects::$test_hooks['enumerator'];
BackupObjects::$test_hooks['enumerator'] = function () use (&$blobs, &$listed) {
	return array_values($listed++ === 0 ? $blobs : array_diff_key($blobs, array('home.bin' => 1)));
};
list($result, $error) = $run($home_plan);
BackupObjects::$test_hooks['enumerator'] = $enumerator;
$held = BackupObjects::read_held($home_plan);
check($error === null && isset($held['home.bin']) && isset($held['still-away.bin']), 'the run stores both', (string)$error . ' ' . json_encode(array_keys((array)$held)));
check(is_file($up . '/home.bin'), 'the one that came home meanwhile is not released');
check(!is_file($up . '/still-away.bin'), 'the one still in the file store is');
@unlink($up . '/home.bin');
unset($blobs['home.bin'], $blobs['still-away.bin']);

// ─────────────────────────────────────────────────────────────────────────────
section('A manager request without objects stores nothing and holds nothing');

$slug_off = $slug . '-off';
$off_plan = $make_plan($slug_off, array('objects' => false, 'output_dir' => $out . '/off/manager', 'base_dir' => $out . '/off'));
@mkdir($out . '/off/manager', 0700, true);
$blob(-9011, 'h.bin', random_bytes(64), array());
list($result, $error, $history_off) = $run($off_plan);
check($error === null, 'the run succeeds', (string)$error);
check($object_keys('bkt/joinery-backups/' . $slug_off . '/manager/objects/') === array(), 'nothing under objects/ on that shelf');
check(!is_dir($out . '/off/manager/objects'), 'no objects directory, no held.json');
$m_off = BackupChain::read($chain_dir_of($off_plan) . '/manifest.json');
check(!isset($m_off['runs'][0]['artifacts']['objects']), 'no index artifact in the manifest');
check(is_file($up . '/h.bin'), 'h.bin\'s local bytes stay (this profile never held it)');
$files_off = s3fx_object($fx, 'bkt', '/joinery-backups/' . $slug_off . '/manager/' . basename($chain_dir_of($off_plan)) . '/data-0000.tar.gz.enc');
list($rc, $members) = $list_archive($files_off, BackupEnvelope::open_as_site($m_off['envelope']));
check(in_array('site/static_files/uploads/h.bin', $members, true), 'and its archive carries the waiting file, as it always did');
@unlink($up . '/h.bin');
unset($blobs['h.bin']);

// ─────────────────────────────────────────────────────────────────────────────
section('An object that changed since it was stored is stored again (B526)');

$all_blobs = $blobs;
$blobs = array();
$put_blob = function ($id, $name, $bytes, $since = null) use (&$blobs, $blob) {
	$blob($id, $name, $bytes, array());
	$blobs[$name] += array('since' => $since ?? BackupObjects::as_of(), 'size' => strlen($bytes));
};
$newest = function ($p) use ($chain_dir_of, $shelf_index) {
	$d = $chain_dir_of($p);
	$key = 'joinery-backups/' . $p['slug'] . '/manager/' . basename($d) . '/'
		. BackupChain::artifact_name('objects', count(BackupChain::read($d . '/manifest.json')['runs']) - 1);
	$index = $shelf_index($key);
	return array('key' => $key, 'index' => $index, 'by' => array_column($index['objects'], null, 'name'));
};
$stored_as = function ($p, $entry) use ($fx, $work) {
	$at = '/joinery-backups/' . $p['slug'] . '/manager/objects/' . $entry['epoch'] . '/';
	file_put_contents($work . '/v.enc', (string)s3fx_object($fx, 'bkt', $at . $entry['name'] . '.enc'));
	BackupObjects::decrypt_file($work . '/v.enc', $work . '/v.plain', BackupEnvelope::open_as_site(json_decode((string)s3fx_object($fx, 'bkt', $at . 'envelope.json'), true)));
	return file_get_contents($work . '/v.plain');
};
foreach (array('listing' => 'a run that lists backup storage', 'index' => 'a run that reads the index by link') as $source => $who) {
	$cp = $make_plan($slug . '-' . $source, array('objects_source' => $source, 'output_dir' => $out . '/' . $source . '/manager', 'base_dir' => $out . '/' . $source));
	@mkdir($cp['output_dir'], 0700, true);
	$link = function () use (&$cp, $newest) {
		if ($cp['objects_source'] === 'index') { $cp['objects_index_url'] = 'https://shelf.invalid/' . $newest($cp)['key']; }
	};
	BackupObjects::$test_hooks['fetch'] = function ($url, $sink) use ($fx) {
		return (bool)file_put_contents($sink, s3fx_object($fx, 'bkt', substr($url, strlen('https://shelf.invalid'))));
	};
	$blobs = array();
	$put_blob(-9101, 'm.bin', $sealed = 'sealed ' . random_bytes(900));
	$put_blob(-9102, 'same.bin', random_bytes(50));
	list(, $error) = $run($cp);
	$was = $newest($cp);
	check($error === null && $stored_as($cp, $was['by']['m.bin']) === $sealed && !is_file($up . '/m.bin'), $who . ': stored as it is (precondition)', (string)$error);

	// Changed, and the store cannot be read: the copy from before stays named.
	$put_blob(-9101, 'm.bin', $opened = 'opened ' . random_bytes(700));
	$away = array($store->objects['m.bin']);
	@unlink($up . '/m.bin');
	unset($store->objects['m.bin']);
	$link();
	list(, $error) = $run($cp);
	$now = $newest($cp);
	check($error === null && $now['by']['m.bin']['epoch'] === $was['by']['m.bin']['epoch'] && $stored_as($cp, $now['by']['m.bin']) === $sealed
		&& ($now['by']['m.bin']['as_of'] ?? '') === $was['index']['as_of'], 'changed, but not to be read: the index names the copy from before, as of then', (string)$error . json_encode($now['by']));

	// Again, with its bytes here.
	$store->objects['m.bin'] = $away[0];
	file_put_contents($up . '/m.bin', $opened);
	$link();
	list(, $error) = $run($cp);
	$now = $newest($cp);
	check($error === null && $now['by']['m.bin']['epoch'] !== $was['by']['m.bin']['epoch'] && $stored_as($cp, $now['by']['m.bin']) === $opened,
		'then stored as it is now, under another epoch', (string)$error . json_encode($now['by']));
	check($stored_as($cp, $was['by']['m.bin']) === $sealed, 'the copy the earlier backups name is as it was');
	check($now['by']['same.bin'] === $was['by']['same.bin'], 'one that did not change is left where it is');
	check(!is_file($up . '/m.bin') && ($e = BackupObjects::read_held($cp)['m.bin']) && $e['epoch'] === $now['by']['m.bin']['epoch'], 'held as it is now, and its local bytes released');
	$link();
	list(, $error) = $run($cp);
	check($error === null && $newest($cp)['by']['m.bin'] === $now['by']['m.bin'], 'and that once: the next run leaves it', (string)$error);

	// Records from before they named a time: the length tells.
	$put_blob(-9101, 'm.bin', $longer = 'sealed ' . random_bytes(1100));
	$idx_old = $newest($cp);
	$old = $idx_old['index'];
	unset($old['as_of']);
	file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $idx_old['key']), gzencode(json_encode($old)));
	$held_file = json_decode(file_get_contents($cp['output_dir'] . '/objects/held.json'), true);
	foreach ($held_file['objects'] as &$h) { unset($h['as_of']); }
	unset($h);
	file_put_contents($cp['output_dir'] . '/objects/held.json', json_encode($held_file));
	$link();
	list(, $error) = $run($cp);
	$last = $newest($cp);
	check($error === null && $stored_as($cp, $last['by']['m.bin']) === $longer && $last['by']['same.bin'] === $was['by']['same.bin'],
		'a wrong copy in records that name no time is found by its length, and only that one', (string)$error . json_encode($last['by']));
}
unset(BackupObjects::$test_hooks['fetch']);

// Links that write nothing twice, and a run that failed after storing the
// object as it was: neither index nor held.json knows of that copy.
$links = new class($fx) implements S3LinkSource {
	private $fx;
	public $written = array();
	public function __construct($fx) { $this->fx = $fx; }
	public function link(string $method, string $path, array $query, int $bytes) {
		if (isset($this->written[$path])) { throw new S3ObjectExistsException($path, $this->written[$path][0], $this->written[$path][1]); }
		return S3Signer::presign(s3fx_creds($this->fx), 'bkt', $path, $method);
	}
	public function completed(string $path, int $bytes, string $sha256): void { $this->written[$path] = array($bytes, $sha256); }
};
$lp = $make_plan($slug . '-links', array('output_dir' => $out . '/links/manager', 'base_dir' => $out . '/links'));
@mkdir($lp['output_dir'], 0700, true);
$lp['target'] = new class($links) {
	private $links;
	public function __construct($links) { $this->links = $links; }
	public function get_credentials() { return $this->links; }
	public function get($k) { return $k === 'bkt_bucket' ? 'bkt' : 'joinery-backups'; }
};
$store_now = function () use ($lp, &$blobs, $up) {
	return BackupObjects::store_object($lp, BackupObjects::epoch($lp), $blobs['n.bin'], $up . '/n.bin') + array('name' => 'n.bin');
};
$put_blob(-9103, 'n.bin', $sealed);
$e1 = $store_now();
$e1b = $store_now();
check($e1b === $e1 && $stored_as($lp, $e1) === $sealed, 'refused, and as long as the object is: what is there counts as stored');
$put_blob(-9103, 'n.bin', $opened);
$e2 = $store_now();
check($e2['epoch'] !== $e1['epoch'] && $stored_as($lp, $e2) === $opened && $stored_as($lp, $e1) === $sealed,
	'refused for a copy of another length: that is the object from before, and this one goes under another epoch', json_encode(array($e1, $e2)));
foreach (array('m.bin', 'same.bin', 'n.bin') as $n) { @unlink($up . '/' . $n); unset($store->objects[$n]); }
$blobs = $all_blobs;

// ─────────────────────────────────────────────────────────────────────────────
section('Epochs started together (B561)');

$ids = array(BackupObjects::epoch($lp)['id']);
for ($i = 0; $i < 3; $i++) { $ids[] = BackupObjects::epoch($lp, array(end($ids)))['id']; }
$sorted = $ids;
sort($sorted);
check(count(array_unique($ids)) === 4 && $sorted === $ids, 'one after the other in one second: no name is used twice, and each sorts after the one before', json_encode($ids));
$epoch_file = $lp['output_dir'] . '/objects/epoch.json';
$before = file_get_contents($epoch_file);
$theirs = BackupObjects::epoch($lp, array(end($ids)));
file_put_contents($work . '/theirs.json', file_get_contents($epoch_file));
file_put_contents($epoch_file, $before);
$child = proc_open(array(PHP_BINARY, '-r', '$l = fopen($argv[1] . ".lock", "c"); flock($l, LOCK_EX); echo "held\n"; usleep(700000); copy($argv[2], $argv[1]);',
	$epoch_file, $work . '/theirs.json'), array(1 => array('pipe', 'w')), $pipes);
$said = trim((string)fgets($pipes[1]));
$ours = BackupObjects::epoch($lp, array(end($ids)));
proc_close($child);
check($said === 'held' && $ours['data_key'] === $theirs['data_key'] && $ours['reason'] === '',
	'two processes at once: the second waits, and takes the epoch the first one started', json_encode(array($said, $ours['id'], $theirs['id'], $ours['reason'])));

// ─────────────────────────────────────────────────────────────────────────────
section('A database-only run carries no index');

$db_plan = $make_plan($slug . '-db', array('type' => 'database', 'mode' => 'full', 'objects' => false,
	'output_dir' => $out . '/dbonly/manager', 'base_dir' => $out . '/dbonly'));
@mkdir($out . '/dbonly/manager', 0700, true);
list($result, $error, $history_db) = $run($db_plan, true);
check($error === null && ($result['status'] ?? '') === 'success', 'the database-only run succeeds', (string)$error);
$kinds = array_map(function ($a) { return $a['kind']; }, $history_db->artifacts());
check(!in_array('objects', $kinds, true), 'no index among its artifacts', json_encode($kinds));
check(!is_dir($out . '/dbonly/manager/objects'), 'and no objects directory');

// ─────────────────────────────────────────────────────────────────────────────
section('A standalone whole-site run carries an index named beside its archive');

$full_plan = $make_plan($slug, array('mode' => 'full'));
$blob(-9012, 'i.bin', random_bytes(64), array());
list($result, $error, $history_full) = $run($full_plan, true);
check($error === null && ($result['status'] ?? '') === 'success', 'the standalone run succeeds', (string)$error . ' ' . json_encode($result));
$arts = $history_full->artifacts();
$archive = $arts[0]['name'] ?? '';
$idx_hist = null; foreach ($arts as $a) { if (($a['kind'] ?? '') === 'objects') { $idx_hist = $a; } }
check(preg_match('/^site-\d{8}_\d{6}\.tar\.gz\.enc$/', $archive) === 1 && $idx_hist !== null
	&& $idx_hist['name'] === BackupNaming::index_for_archive($archive), 'the index carries the archive\'s stamp', $archive . ' / ' . json_encode($idx_hist['name'] ?? null));
check(s3fx_object($fx, 'bkt', '/' . $base . $idx_hist['name']) !== null, 'and is in backup storage beside it');
$sidx = $shelf_index($base . $idx_hist['name']);
check($sidx['run'] === $archive, 'its run label is the archive name', $sidx['run']);
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/i.bin.enc') !== null, 'the standalone run stored the new blob');
$archive_bytes = s3fx_object($fx, 'bkt', '/' . $base . $archive);
$env = BackupEnvelope::read_sidecar($full_plan['output_dir'] . '/' . $archive . BackupEnvelope::SIDECAR_SUFFIX);
list($rc, $members) = $list_archive($archive_bytes, BackupEnvelope::open_as_site($env));
$leaked = array_values(array_filter($members, function ($m) { return preg_match('#uploads/(thumb/)?(a\.jpg|i\.bin|f\.jpg)$#', $m); }));
check($rc === 0 && $leaked === array() && in_array(substr($archive, 0, -11) . '/project_files/public_html/kept.txt', $members, true),
	'the standalone archive excludes the cloud blobs and carries the rest', json_encode($leaked) . ' ' . implode(' ', array_slice($members, 0, 5)));

// ─────────────────────────────────────────────────────────────────────────────
section('Site retention deletes an object only when no retained index names it');

// Retention keeps days: every point started inside the window, and the newest
// one started before it. Everything the runs above made is backdated past a
// one-day window, so what the next run keeps is decided by that rule alone.
// A run deletes only what an earlier pass, a day before, also found surplus
// (BackupSafety, F3); every row is marked as found so then, so the window rule
// alone decides here. A row the next pass keeps loses the mark.
$age_history = function () use ($slug) {
	DbConnector::get_instance()->get_db_link()
		->prepare("UPDATE bkh_backup_history SET bkh_start_time = bkh_start_time - interval '30 days',
			bkh_surplus_time = now() - interval '2 days' WHERE bkh_slug = ?")
		->execute(array($slug));
};

// Two chains exist under $plan (chain_d and chain2_d) plus the link-plan and
// no-link-plan runs, which extended chain 2. With both aged, chain 2 covers the
// window and chain 1 is pruned; its indexes name a, b, c, d — all named by
// chain 2's newest index, so nothing is deleted.
$keep1 = $make_plan($slug, array('keep_days' => 1));
$age_history();
list($result, $error) = $run($keep1);
check($error === null, 'a run with a one-day window succeeds', (string)$error);
check(strpos((string)$result['message'], 'pruned 1 old backup') !== false, 'chain 1 was pruned', $result['message']);
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/b.bin.enc') !== null, 'b.bin stays: the retained chain\'s index names it');
check(strpos((string)$result['message'], 'removed') === false, 'nothing removed', $result['message']);

// b.bin's blob is permanently deleted; the next index lacks it. The
// standalone full taken earlier still names it. Two more standalone fulls
// with the history aged between them: the newer covers the window and the
// first is retired — and chain 2's older indexes still name b.bin, so nothing
// goes yet. Then two new chains, aged between: the second prune finds chain 2
// surplus, b.bin named by its indexes and by no retained index, and deletes
// the object.
unset($blobs['b.bin']);
list($result, $error) = $run($keep1);
check($error === null, 'a run after b.bin\'s blob is gone succeeds', (string)$error);
$full1 = $make_plan($slug, array('mode' => 'full', 'keep_days' => 1));
list($result, $error) = $run($full1, true);
check($error === null && strpos((string)$result['message'], 'pruned') === false,
	'a standalone full beside an older one in the window\'s cover prunes nothing', (string)$error . ' ' . ($result['message'] ?? ''));
$age_history();
list($result, $error) = $run($full1, true);
check($error === null && strpos((string)$result['message'], 'pruned 1 old restore point') !== false,
	'the next standalone full retires the first, past the one covering the window', (string)$error . ' ' . ($result['message'] ?? ''));
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/b.bin.enc') !== null, 'b.bin stays: chain 2\'s older indexes still name it');
@unlink($keep1['output_dir'] . '/.' . $slug . '.data.snar');
list($result, $error) = $run($keep1);
check($error === null && strpos((string)$result['message'], 'Full backup') === 0, 'a fresh chain starts', (string)$error . ' ' . ($result['message'] ?? ''));
check(strpos((string)$result['message'], 'pruned') === false, 'chain 2 still covers the window', $result['message']);
$age_history();
@unlink($keep1['output_dir'] . '/.' . $slug . '.data.snar');
list($result, $error) = $run($keep1);
check($error === null && strpos((string)$result['message'], 'Full backup') === 0, 'another fresh chain starts', (string)$error . ' ' . ($result['message'] ?? ''));
// Chain 2, and the standalone full the newest standalone now covers for.
check(strpos((string)$result['message'], 'pruned 2 old backups') !== false, 'chain 2 was pruned', $result['message']);
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/b.bin.enc') === null, 'b.bin\'s object is gone from backup storage');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/a.jpg.enc') !== null, 'a.jpg\'s stays');
check(s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch . '/envelope.json') !== null, 'the epoch envelope stays while the epoch has objects');
check(strpos((string)$result['message'], 'removed 1 offloaded file no kept backup names') !== false, 'the message says so', $result['message']);

// ─────────────────────────────────────────────────────────────────────────────
section('A plan that does not prune the bucket removes the records only');

// The manager profile: the site decides how long, the management node deletes.
// Retention on this machine stops listing what falls outside the window and
// leaves every object where it is.
$live_chains = function () use ($slug) {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT bkh_chain_id FROM bkh_backup_history WHERE bkh_slug = ? AND bkh_chain_id <> ''"
		. " AND bkh_delete_time IS NULL AND bkh_outcome = 'success' GROUP BY bkh_chain_id ORDER BY MIN(bkh_start_time) DESC");
	$q->execute(array($slug));
	return $q->fetchAll(PDO::FETCH_COLUMN);
};
$age_history();
$before = $live_chains();
$doomed = $before[1] ?? '';
$doomed_keys = array();
foreach (new MultiBackupHistory(array('slug' => $slug, 'deleted' => false)) as $r) {
	if ((string)$r->get('bkh_chain_id') === $doomed) { $doomed_keys = array_merge($doomed_keys, $r->object_keys()); }
}
check($doomed !== '' && $doomed_keys, 'an older chain with objects is outside the window', json_encode($before));
@unlink($keep1['output_dir'] . '/.' . $slug . '.data.snar');
list($result, $error) = $run($make_plan($slug, array('keep_days' => 1, 'prunes_cloud' => false)));
check($error === null && strpos((string)$result['message'], 'pruned') === false,
	'the run succeeds and prunes nothing it could not delete', (string)$error . ' ' . ($result['message'] ?? ''));
check(!in_array($doomed, $live_chains(), true), 'the chain outside the window left the records', json_encode($live_chains()));
$still = 0;
foreach ($doomed_keys as $k) { if (s3fx_object($fx, 'bkt', '/' . ltrim($k, '/')) !== null) { $still++; } }
check($still === count($doomed_keys), 'and every one of its objects is still in backup storage', $still . ' of ' . count($doomed_keys));

// ─────────────────────────────────────────────────────────────────────────────
section('plan_manager() reads the three request fields');

$req = array('bucket' => 'bkt', 'credentials' => s3fx_creds($fx), 'slug' => $slug, 'type' => 'project', 'mode' => 'chain',
	'objects' => true, 'objects_index_url' => 'https://shelf.invalid/' . $base . 'x/objects-0001.json.gz?sig=1',
	'epoch_envelope_urls' => array(
		'epoch-20260901_000000' => 'https://shelf.invalid/' . $base . 'objects/epoch-20260901_000000/envelope.json?sig=2',
		'epoch-2026' => 'https://shelf.invalid/bad-key',
		'epoch-20260902_000000' => 'http://shelf.invalid/plain-link',
	));
$pm = BackupRunner::plan(array('profile' => 'manager', 'manager' => $req));
check($pm['objects'] === true && $pm['objects_source'] === 'index', 'a request carrying objects enables the store, read by index');
check($pm['objects_index_url'] === $req['objects_index_url'], 'the index link is kept');
check(array_keys($pm['epoch_envelope_urls']) === array('epoch-20260901_000000'), 'envelope links are kept only under an epoch id and only over https', json_encode($pm['epoch_envelope_urls']));
$pm = BackupRunner::plan(array('profile' => 'manager', 'manager' => array_merge($req, array('objects_index_url' => 'http://shelf.invalid/plain'))));
check($pm['objects_index_url'] === '', 'a plain-http index link is dropped: a signature is a bearer token');
$pm = BackupRunner::plan(array('profile' => 'manager', 'manager' => array_merge($req, array('type' => 'database'))));
check($pm['objects'] === false, 'a database-only request carries no object store');
$pm = BackupRunner::plan(array('profile' => 'manager', 'manager' => array_diff_key($req, array('objects' => 1))));
check($pm['objects'] === false && $pm['objects_index_url'] === '' && $pm['epoch_envelope_urls'] === array(), 'a request without objects: off, whatever else it carries');

section('The enabled marker: written by a manager run carrying objects, removed on disconnect');
check(is_file($plan['output_dir'] . '/objects/enabled'), 'the manager runs above wrote objects/enabled');
BackupObjects::clear_enabled($plan['base_dir']);
check(!is_file($plan['output_dir'] . '/objects/enabled'), 'clear_enabled() removes it');
check(!is_file($out . '/off/manager/objects/enabled'), 'a run without objects never writes it');

section('Epoch envelopes arriving by link are re-sealed after a rotation');
$env_key = $base . 'objects/' . $epoch . '/envelope.json';
$env_before = json_decode((string)s3fx_object($fx, 'bkt', '/' . $env_key), true);
$fetched_env = 0;
BackupObjects::$test_hooks['fetch'] = function ($url, $sink) use ($fx, $env_key, &$fetched_env) {
	if (strpos($url, 'envelope.json') !== false) { $fetched_env++; }
	$key = substr(parse_url($url, PHP_URL_PATH), 1);
	$bytes = s3fx_object($fx, 'bkt', '/' . $key);
	if ($bytes === null) { return false; }
	file_put_contents($sink, $bytes);
	return true;
};
$rot_plan = $make_plan($slug, array('objects_source' => 'index', 'objects_index_url' => 'https://shelf.invalid/' . $index_key . '?sig=test',
	'epoch_envelope_urls' => array($epoch => 'https://shelf.invalid/' . $env_key . '?sig=env'),
	'recovery_fpr' => str_repeat('f', 64)));   // "the recovery key changed": nothing in backup storage is sealed to this
list($result, $error) = $run($rot_plan);
check($error === null, 'the run succeeds', (string)$error);
check($fetched_env === 1, 'the envelope link was fetched once');
$env_after = json_decode((string)s3fx_object($fx, 'bkt', '/' . $env_key), true);
check(is_array($env_after) && $env_after['created'] === $env_before['created'], 'the epoch\'s envelope.json is not written over');
$resealed_key = $base . 'objects/' . $epoch . '/' . BackupObjects::resealed_envelope_name(str_repeat('f', 64));
$env_new = json_decode((string)s3fx_object($fx, 'bkt', '/' . $resealed_key), true);
check(is_array($env_new) && $env_new['artifact'] === $epoch && substr($resealed_key, -30) === 'envelope-ffffffffffffffff.json',
	'the re-sealed envelope went up beside it, named by the new recovery fingerprint', $resealed_key);
check(BackupEnvelope::open_as_site($env_new) === BackupEnvelope::open_as_site($env_before), 'with the same data key');
check(strpos((string)$result['message'], 're-sealed 1 epoch envelope') !== false, 'and the run says so', $result['message']);
$newest_index = function () use ($object_keys, $shelf_index, $base) {
	$keys = array_values(array_filter($object_keys('bkt/' . $base), function ($k) { return preg_match('#^chain-[0-9_]+/objects-\d{4}\.json\.gz$#', $k) === 1; }));
	return $keys ? $shelf_index($base . end($keys)) : null;
};
$idx_rot = $newest_index();
check(($idx_rot['envelopes'][$epoch] ?? '') === basename($resealed_key), 'the run that re-sealed names that envelope in its index',
	json_encode($idx_rot['envelopes'] ?? null));
// The next run is linked the re-sealed envelope and re-seals nothing. Its
// index is the one a verify reads, so it names the envelope too: without
// the name a reader fetches envelope.json, which only the old keys open.
// (The fixture plan's fingerprint above is made up; this one is the key the
// envelope is really sealed to, so the run finds the epoch current.)
$real_fpr = '';
foreach ($env_new['recipients'] as $rcp) { if ($rcp['kind'] === 'recovery') { $real_fpr = (string)$rcp['fingerprint']; } }
$current_key = $base . 'objects/' . $epoch . '/' . BackupObjects::resealed_envelope_name($real_fpr);
file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $current_key), json_encode($env_new));
$next_plan = $make_plan($slug, array('objects_source' => 'index', 'objects_index_url' => 'https://shelf.invalid/' . $index_key . '?sig=test',
	'epoch_envelope_urls' => array($epoch => 'https://shelf.invalid/' . $current_key . '?sig=env'),
	'recovery_fpr' => $real_fpr));
list($result, $error) = $run($next_plan);
check($error === null && strpos((string)$result['message'], 're-sealed') === false, 'the next run succeeds and re-seals nothing',
	(string)$error . ' ' . (string)($result['message'] ?? ''));
$idx_next = $newest_index();
check($idx_next !== null && $idx_next['run'] !== $idx_rot['run'] && ($idx_next['envelopes'][$epoch] ?? '') === basename($current_key),
	'and its index still names the re-sealed envelope, from the link it was sent', json_encode(array($idx_next['run'] ?? null, $idx_next['envelopes'] ?? null)));
unset(BackupObjects::$test_hooks['fetch']);

section('An epoch the site key cannot open is written down as retired, and the run says so');
// The envelope in backup storage is replaced by one sealed to the recovery key and
// a site key this machine does not hold: after another rotation the run can
// neither re-seal it nor open it, so it stays sealed to the retired key alone.
$foreign_pub = (new XWing())->publicKey(random_bytes(32));
$lost_env = BackupEnvelope::build(BackupEnvelope::open_as_site($env_after), $epoch, array(
	array('kind' => 'recovery', 'pub' => $rot_plan['recipients'][0]['pub']),
	array('kind' => 'site',     'pub' => $foreign_pub),
));
file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $env_key), json_encode($lost_env));
BackupObjects::$test_hooks['fetch'] = function ($url, $sink) use ($fx) {
	$bytes = s3fx_object($fx, 'bkt', '/' . substr(parse_url($url, PHP_URL_PATH), 1));
	if ($bytes === null) { return false; }
	file_put_contents($sink, $bytes);
	return true;
};
$lost_plan = $make_plan($slug, array('objects_source' => 'index', 'objects_index_url' => 'https://shelf.invalid/' . $index_key . '?sig=test',
	'epoch_envelope_urls' => array($epoch => 'https://shelf.invalid/' . $env_key . '?sig=env'),
	'recovery_fpr' => str_repeat('e', 64)));
list($result, $error) = $run($lost_plan);
check($error === null, 'the run succeeds: an epoch it cannot open is degraded, not fatal', (string)$error);
check(strpos((string)$result['message'], '1 epoch envelope (' . $epoch . ') opens only with a retired recovery key') !== false,
	'the run message names the epoch only a retired key opens', $result['message']);
$retired_file = $lost_plan['output_dir'] . '/objects/' . BackupObjects::RETIRED_FILE;
check(BackupObjects::read_retired_file($retired_file) === array($epoch), 'retired-epochs.json names it', @file_get_contents($retired_file));
// What it held is stored again, under an epoch this machine's key opens.
$idx_lost = $newest_index();
$under_lost = array();
foreach (($idx_lost['objects'] ?? array()) as $e) { if (!empty($e['stored']) && $e['epoch'] === $epoch) { $under_lost[] = $e['name']; } }
check($idx_lost !== null && !$under_lost, 'the files it held are stored again: the run\'s index names none of them under it', json_encode($under_lost));
check(strpos((string)$result['message'], 'copied again, because this machine\'s own backup key does not open the copy from before') !== false,
	'and the run says why it copied them', $result['message']);
$retired = BackupObjects::retired_summary(array(BackupProfile::MANAGER), $lost_plan['base_dir']);
check($retired['epochs'] === array($epoch) && $retired['count'] === 0 && $retired['bytes'] === 0,
	'so Recovery Readiness finds none left under it in held.json', json_encode($retired));
check(BackupReadinessItems::retiredEpochsWarning($lost_plan['base_dir']) === '', 'and has nothing to warn of');
check(json_decode((string)s3fx_object($fx, 'bkt', '/' . $env_key), true) === $lost_env, 'the envelope in backup storage is left as it was');
unset(BackupObjects::$test_hooks['fetch']);

section('A machine whose own backup key was replaced stores its offloaded files again');
// As after a lost key, or a restore onto another machine: the epoch the files
// are under is sealed to the recovery key in use and to a site key this
// machine does not hold, in backup storage and in the node's own record. Every
// copy under it opens with the recovery key alone, which this site never has.
$now = BackupObjects::read_epoch($plan);
$epoch2 = (string)$now['id'];
$env2_key = $base . 'objects/' . $epoch2 . '/envelope.json';
$replaced = BackupEnvelope::build(BackupEnvelope::open_as_site($now['envelope']), $epoch2, array(
	array('kind' => 'recovery', 'pub' => $plan['recipients'][0]['pub']),
	array('kind' => 'site',     'pub' => (new XWing())->publicKey(random_bytes(32))),
));
file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $env2_key), json_encode($replaced));
file_put_contents($plan['output_dir'] . '/objects/' . BackupObjects::EPOCH_FILE, json_encode(array('id' => $epoch2, 'envelope' => $replaced)));
check(BackupObjects::unopened_epochs(array($epoch2 => $replaced, $epoch => $env_new)) === array($epoch2),
	'unopened_epochs() names the epoch sealed to another machine\'s key, and not one this machine opens');
$under2 = array();
foreach (($idx_lost['objects'] ?? array()) as $e) { if (!empty($e['stored']) && $e['epoch'] === $epoch2) { $under2[] = $e['name']; } }
check(count($under2) >= 2, 'the files are under that epoch to begin with', json_encode($under2));
// One of them the site has no copy of left to read: it has to stay where it is.
$gone = '';
foreach ($under2 as $n) { if ($n !== 'c.pdf' && isset($store->objects[$n])) { $gone = $n; break; } }
$gone_bytes = $store->objects[$gone] ?? null;
unset($store->objects[$gone]);
@unlink($blobs[$gone]['original']);

list($result, $error, $history_k) = $run($plan);
check($error === null && ($result['status'] ?? '') === 'success', 'the run succeeds', (string)$error);
$idx_k = $newest_index();
$still = array();
foreach (($idx_k['objects'] ?? array()) as $e) { if (!empty($e['stored']) && $e['epoch'] === $epoch2) { $still[] = $e['name']; } }
check($gone !== '' && $still === array($gone), 'every file but the one the site cannot read is named under another epoch', json_encode($still));
$epoch3 = BackupObjects::read_epoch($plan);
$opens3 = true;
try { BackupEnvelope::open_as_site($epoch3['envelope']); } catch (Throwable $e) { $opens3 = false; }
check($epoch3['id'] !== $epoch2 && strcmp($epoch3['id'], $epoch2) > 0 && $opens3, 'a new epoch, later than that one, which this machine\'s key opens', $epoch3['id']);
check(strpos((string)$result['message'], (count($under2) - 1) . ' of them copied again, because this machine\'s own backup key does not open the copy from before') !== false,
	'the run says how many it copied again, and why', $result['message']);
check(strpos((string)$result['message'], '1 offloaded file still in backup storage only under a key this machine no longer holds') !== false,
	'and that one still waits', $result['message']);
check(strpos((string)$history_k->get('bkh_message'), '1 still under a key this machine no longer holds') !== false,
	'the history row says so too', (string)$history_k->get('bkh_message'));
$held_k = array_keys(BackupObjects::held_under((array)BackupObjects::read_held($plan), array($epoch2)));
check($held_k === array($gone), 'held.json names that one alone under the old epoch', json_encode($held_k));

// The file store has it again: the next run takes it, and the one after copies nothing.
$store->objects[$gone] = $gone_bytes;
list($result, $error) = $run($plan);
check($error === null && strpos((string)$result['message'], 'copied 1 offloaded file') !== false
	&& strpos((string)$result['message'], '1 of them copied again') !== false && strpos((string)$result['message'], 'no longer holds') === false,
	'the next run copies the one that waited', (string)$error . ' ' . (string)($result['message'] ?? ''));
$idx_k2 = $newest_index();
$unopened_named = array();
foreach (($idx_k2['epochs'] ?? array()) as $id) {
	$file = (string)($idx_k2['envelopes'][$id] ?? BackupObjects::ENVELOPE_NAME);
	$env = json_decode((string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $id . '/' . $file), true);
	if (!is_array($env) || BackupObjects::unopened_epochs(array($id => $env))) { $unopened_named[] = $id; }
}
check($idx_k2 !== null && !empty($idx_k2['epochs']) && !in_array($epoch2, $idx_k2['epochs'], true) && !$unopened_named,
	'this machine\'s own key opens every epoch the newest backup names', json_encode(array($idx_k2['epochs'] ?? null, $unopened_named)));
list($result, $error) = $run($plan);
check($error === null && strpos((string)$result['message'], 'copied') === false, 'and the run after it copies nothing', (string)$error . ' ' . (string)($result['message'] ?? ''));

// What the next three sections read and change.
$copied_of = function ($result) { return preg_match('/copied (\d+) offloaded/', (string)($result['message'] ?? ''), $m) ? (int)$m[1] : 0; };
$stored_under = function ($index, $id) {
	$out = array();
	foreach (($index['objects'] ?? array()) as $e) { if (!empty($e['stored']) && $e['epoch'] === $id) { $out[] = $e['name']; } }
	return $out;
};
$plant = function ($key, $bytes) use ($fx) {
	$f = s3fx_object_file($fx['dir'], 'bkt', '/' . $key);
	file_put_contents($f, $bytes);
	file_put_contents($f . '.key', 'bkt/' . $key);
};
$foreign_for = function (array $record) use ($plan) {
	return BackupEnvelope::build(BackupEnvelope::open_as_site($record['envelope']), (string)$record['id'], array(
		array('kind' => 'recovery', 'pub' => $plan['recipients'][0]['pub']),
		array('kind' => 'site',     'pub' => (new XWing())->publicKey(random_bytes(32))),
	));
};
$enc_count = function () use ($object_keys, $base) {
	return count(array_filter($object_keys('bkt/' . $base . 'objects/'), function ($k) { return substr($k, -4) === '.enc'; }));
};

section('Nothing is stored again under the epoch whose envelope in backup storage does not open');
// The node's own record of the epoch still opens; the envelope in backup
// storage does not. A copy made again under that same epoch would be the
// copy already there, and every run after would make it again.
$epoch3_id = (string)$epoch3['id'];
$names3 = $stored_under($idx_k2, $epoch3_id);
$env3_name = (string)($idx_k2['envelopes'][$epoch3_id] ?? BackupObjects::ENVELOPE_NAME);
file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $base . 'objects/' . $epoch3_id . '/' . $env3_name), json_encode($foreign_for($epoch3)));
list($result, $error) = $run($plan);
$idx_s = $newest_index();
$epoch4 = BackupObjects::read_epoch($plan);
check($error === null && count($names3) >= 2 && $copied_of($result) === count($names3), 'the run copies its files again', (string)$error . ' ' . (string)($result['message'] ?? ''));
check($epoch4['id'] !== $epoch3_id && $stored_under($idx_s, $epoch3_id) === array() && count($stored_under($idx_s, (string)$epoch4['id'])) === count($names3),
	'under a new epoch, not that one', json_encode(array($epoch3_id, $epoch4['id'], $stored_under($idx_s, $epoch3_id))));
list($result, $error) = $run($plan);
check($error === null && $copied_of($result) === 0, 'and the run after it copies nothing', (string)$error . ' ' . (string)($result['message'] ?? ''));

section('A later copy under another machine\'s key takes nothing from this machine\'s own');
// Two machines with keys of their own writing one place (the site restored
// elsewhere while this one still runs): the other's copies sit under a later
// epoch this machine cannot open. Its own are still where its record says.
$theirs = 'epoch-20990101_000000';
foreach ($names3 as $n) {
	$plant($base . 'objects/' . $theirs . '/' . $n . '.enc', (string)s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $epoch4['id'] . '/' . $n . '.enc'));
}
$plant($base . 'objects/' . $theirs . '/envelope.json', json_encode($foreign_for(array('id' => $theirs, 'envelope' => $epoch4['envelope']))));
$there_before = $enc_count();
$copied_two = array();
foreach (array(1, 2) as $i) {
	list($result, $error) = $run($plan);
	$copied_two[] = $error === null ? $copied_of($result) : (string)$error;
}
check($copied_two === array(0, 0), 'two runs copy nothing', json_encode($copied_two));
check($enc_count() === $there_before, 'and backup storage holds no more than it did', $enc_count() . ' / ' . $there_before);
$idx_t = $newest_index();
check($stored_under($idx_t, $theirs) === array() && count($stored_under($idx_t, (string)$epoch4['id'])) === count($names3),
	'the index goes on naming this machine\'s own copies', json_encode($stored_under($idx_t, $theirs)));

section('A copy that cannot be made again does not stop the backup');
// The key was replaced again, and none of the files can be read: one has a
// local original this account cannot open, the rest are gone from the file
// store. Backup storage holds every one of them, so the run goes on.
$now4 = BackupObjects::read_epoch($plan);
$sealed_away = $foreign_for($now4);
file_put_contents(s3fx_object_file($fx['dir'], 'bkt', '/' . $base . 'objects/' . $now4['id'] . '/envelope.json'), json_encode($sealed_away));
file_put_contents($plan['output_dir'] . '/objects/' . BackupObjects::EPOCH_FILE, json_encode(array('id' => $now4['id'], 'envelope' => $sealed_away)));
$file_store = $store->objects;
$store->objects = array();
$locked = $blobs[$gone]['original'];
file_put_contents($locked, (string)$gone_bytes);
chmod($locked, 0000);
$could_read = @file_get_contents($locked) !== false;
list($result, $error, $history_c) = $run($plan);
@chmod($locked, 0600);
@unlink($locked);
$store->objects = $file_store;
check($could_read === false, 'this account could not read the one with a local original (the test does not run as root)');
check($error === null && ($result['status'] ?? '') === 'success', 'the run succeeds', (string)$error);
check(strpos((string)($result['message'] ?? ''), count($names3) . ' offloaded files still in backup storage only under a key this machine no longer holds') !== false,
	'and says every one of them still waits', (string)($result['message'] ?? ''));
check(strpos((string)$history_c->get('bkh_message'), '1 failed') !== false, 'the history row counts the one that failed', (string)$history_c->get('bkh_message'));
$idx_c = $newest_index();
check(count($stored_under($idx_c, (string)$now4['id'])) === count($names3), 'the index goes on naming the copies from before', json_encode($stored_under($idx_c, (string)$now4['id'])));
// Readable again: the next run copies them, and the one after copies nothing.
$held_path = $plan['output_dir'] . '/objects/' . BackupObjects::HELD_FILE;
$held_before_copy = file_get_contents($held_path);
list($result, $error) = $run($plan);
$idx_copy = $newest_index();
$epoch5_id = (string)BackupObjects::read_epoch($plan)['id'];
check($error === null && $copied_of($result) === count($names3) && $stored_under($idx_copy, (string)$now4['id']) === array(),
	'once the files can be read, the next run copies them all again', (string)$error . ' ' . (string)($result['message'] ?? ''));
list($result, $error) = $run($plan);
check($error === null && $copied_of($result) === 0, 'and the run after it copies nothing', (string)$error . ' ' . (string)($result['message'] ?? ''));

section('A run cut off before it wrote held.json is taken from its index');
// The machine stopped after the copying run's index was in backup storage and
// before held.json was written: the file still names the copies under the
// epoch that does not open. Stored again from that, the files would land on
// the very places that run's index names, with other bytes.
$differs = function ($index, $id) use ($fx, $base) {
	$bad = array();
	foreach (($index['objects'] ?? array()) as $e) {
		if (empty($e['stored']) || $e['epoch'] !== $id) { continue; }
		$bytes = s3fx_object($fx, 'bkt', '/' . $base . 'objects/' . $e['epoch'] . '/' . $e['name'] . '.enc');
		if ($bytes === null || hash('sha256', $bytes) !== $e['object_sha256']) { $bad[] = $e['name']; }
	}
	return $bad;
};
check(count($stored_under($idx_copy, $epoch5_id)) === count($names3) && $differs($idx_copy, $epoch5_id) === array()
	&& array_keys(BackupObjects::held_under((array)json_decode($held_before_copy, true)['objects'], array((string)$now4['id']))) !== array(),
	'to begin with, the index names the copies as they are stored, and the file from before names the old ones');
file_put_contents($held_path, $held_before_copy);
list($result, $error) = $run($plan);
check($error === null && $copied_of($result) === 0, 'the next run copies nothing', (string)$error . ' ' . (string)($result['message'] ?? ''));
check($differs($idx_copy, $epoch5_id) === array(), 'what the run that was cut off recorded is still what is stored', json_encode($differs($idx_copy, $epoch5_id)));
check(BackupObjects::held_under((array)BackupObjects::read_held($plan), array((string)$now4['id'])) === array(),
	'and held.json names the copies that run made', json_encode(array_keys(BackupObjects::held_under((array)BackupObjects::read_held($plan), array((string)$now4['id'])))));

section('A run that stopped at its limit counts only the files with no copy at all as still to copy');
$objects_message = new ReflectionMethod('BackupRunner', 'objects_message');
$said_of = function (array $index_objects, $unopened_left) use ($objects_message) {
	return (string)$objects_message->invoke(null, array(
		'stored' => array(), 'store' => array('bytes' => 0, 'budget_hit' => true, 'fetch_failed' => 0),
		'copied_again' => 0, 'unopened_left' => $unopened_left, 'index' => array('objects' => $index_objects),
		'resealed' => array('resealed' => array(), 'unopenable' => array()),
	), 0);
};
$said = $said_of(array(array('name' => 'a.jpg', 'stored' => true), array('name' => 'b.bin', 'stored' => true)), 2);
check(strpos($said, '2 offloaded files still in backup storage only under a key this machine no longer holds') !== false
	&& strpos($said, 'still to copy') === false,
	'with only copies to make again waiting, it says so and counts no file as still to copy', $said);
$said = $said_of(array(array('name' => 'a.jpg', 'stored' => true), array('name' => 'b.bin', 'stored' => false)), 1);
check(strpos($said, '; 1 still to copy (budget reached)') !== false, 'a file with no copy at all is counted', $said);

section('What the file store answers is checked before it is kept (B595)');
$bring = new ReflectionMethod('BackupObjects', 'fetch_from_store');
$sink = $work . '/brought.plain';
foreach (array('an empty answer' => '', 'as many other bytes' => strrev($store->objects['c.pdf'])) as $what => $wrong) {
	$store->wrong = array('c.pdf' => $wrong);
	$said = null;
	try { $bring->invoke(null, $blobs['c.pdf'], $sink); } catch (Throwable $e) { $said = $e->getMessage(); }
	check($said !== null && !$store->wrong, $what . ' is refused, so the file stays to be copied', (string)$said);
}
$bring->invoke(null, $blobs['c.pdf'], $sink);
check(file_get_contents($sink) === $store->objects['c.pdf'] && (fileperms($sink) & 0777) === 0600, 'the right one is taken, readable by this account alone');
check(!is_file($sink . '.check'), 'and no second copy is left');

// Debris check on the machine.
check(!glob('/tmp/jy_backup_*'), 'no engine temp files');
putenv('PGPASSWORD');
putenv('PGUSER');

harness_finish();
