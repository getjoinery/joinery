<?php
/** @joinery-test
 * name: store_orphans
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 60
 */
/**
 * An object a file store would not delete is written down and asked for again
 * (CloudStorageOrphan, CloudOffloadEngine::dropObjects()), and never deleted
 * once a record names it again.
 *
 * The stores are in-memory doubles behind real target rows, the blobs real rows
 * (registered, removed). The notes go to a temporary table over the real one, so
 * a tick running beside this neither sees them nor asks a store for them.
 *
 * Run: php tests/cloud_storage/store_orphans_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/cloud_fixtures.php');

$db = DbConnector::get_instance()->get_db_link();
$columns = array();
foreach (CloudStorageOrphan::$field_specifications as $name => $spec) {
	$columns[] = $name . ' ' . (!empty($spec['serial']) ? 'bigserial PRIMARY KEY' : $spec['type'] . (isset($spec['default']) ? ' DEFAULT ' . $spec['default'] : ''));
}
// The suite's own table below has the key written by hand: the real one must have it too, or no note is ever kept.
$real_key = $db->query("SELECT string_agg(a.attname, ',' ORDER BY a.attname) FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
	WHERE i.indrelid = to_regclass('public.cso_cloud_storage_orphans') AND i.indisunique AND NOT i.indisprimary GROUP BY i.indexrelid")->fetchAll(PDO::FETCH_COLUMN);
$has_real = (bool)$db->query("SELECT to_regclass('public.cso_cloud_storage_orphans') IS NOT NULL")->fetchColumn();
$db->exec('CREATE TEMP TABLE cso_cloud_storage_orphans (' . implode(', ', $columns) . ', UNIQUE (cso_remote_key, cso_bkt_backup_target_id))');

$upload_dir = rtrim((string)Globalvars::get_instance()->get_setting('upload_dir'), '/');
$drivers = array();
harness_defer(function () { CloudStorageDriverFactory::$test_drivers = array(); });
$make_store = function ($tag, $bucket, $folder) use (&$drivers) {
	$t = new BackupTarget(NULL);
	$t->set('bkt_name', harness_fixture_name('Orphans ' . $tag . ' ' . getmypid()));
	$t->set('bkt_purpose', BackupTarget::PURPOSE_FILES);
	$t->set('bkt_provider', 'generic');
	$t->set('bkt_bucket', $bucket);
	$t->set('bkt_path_prefix', $folder);
	$t->set('bkt_credentials', array('access_key' => 'TESTKEY', 'secret_key' => 'TESTSECRET', 'region' => 'x', 'endpoint' => 'http://127.0.0.1:9'));
	$t->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
	$drivers[$tag] = CloudStorageDriverFactory::$test_drivers[(int)$t->key] = new class extends InMemoryBlobDriver {
		public $on_delete = null;
		public $asked = array();
		public function delete(string $remote_key): void {
			$this->asked[] = $remote_key;
			if ($this->on_delete) { ($this->on_delete)($remote_key); }
			parent::delete($remote_key);
		}
	};
	return (int)$t->key;
};
$bucket = 'jy-orphans-' . getmypid();
$store = $make_store('store', $bucket, 'files');
$d = $drivers['store'];

/** A private blob whose bytes are in a store. */
$offloaded = function ($tag, $target_id, $mime = 'application/octet-stream') use (&$drivers) {
	$name = 'jyso_' . getmypid() . '_' . $tag . ($mime === 'image/png' ? '.png' : '.bin');
	$b = new FileBlob(NULL);
	foreach (array('fbb_stored_name' => $name, 'fbb_size_bytes' => 6, 'fbb_mime_type' => $mime, 'fbb_is_private' => true, 'fbb_reference_count' => 1,
		'fbb_storage_driver' => 'cloud', 'fbb_bkt_backup_target_id' => $target_id, 'fbb_remote_key' => 'files/' . $name) as $k => $v) { $b->set($k, $v); }
	$b->save();
	harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $b->key);
	CloudStorageDriverFactory::$test_drivers[$target_id]->objects['files/' . $name] = 'secret';
	return array(new FileBlob($b->key, true), 'files/' . $name);
};
$notes = function () use ($db) {
	$out = array();
	foreach ($db->query('SELECT * FROM cso_cloud_storage_orphans ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[$r['cso_remote_key']] = $r; }
	return $out;
};
$an_hour_on = function () use ($db) { $db->exec("UPDATE cso_cloud_storage_orphans SET cso_last_try_time = cso_last_try_time - interval '61 minutes'"); };
$let_go = function ($blob) { FileBlob::release((int)$blob->key); FileBlob::flushDeferredReclaims(); };

section('The table itself');
if ($has_real) {
	check(in_array('cso_bkt_backup_target_id,cso_remote_key', $real_key, true), 'one note for each object of a store', json_encode($real_key));
} else {
	harness_skip('one note for each object of a store', 'update_database has not made the table yet');
}

section('A file deleted while its store refuses');
list($b1, $k1) = $offloaded('refused', $store);
$d->refuse_delete_keys = array($k1);
$let_go($b1);
$n = $notes();
check(!(new FileBlob($b1->key, true))->key, 'the file is deleted all the same');
check(isset($d->objects[$k1]) && count($n) === 1 && (int)($n[$k1]['cso_bkt_backup_target_id'] ?? 0) === $store && $n[$k1]['cso_table'] === 'fbb_file_blobs'
	&& (int)$n[$k1]['cso_row_id'] === (int)$b1->key && (int)$n[$k1]['cso_try_count'] === 1 && strpos((string)$n[$k1]['cso_last_error'], 'delete refused') !== false,
	'the object it left is written down, with what the store said', json_encode($n));
check($d->asked === array($k1, $k1), 'after a second try at once', json_encode($d->asked));
check(CloudStorageOrphan::left() == array('count' => 1, 'refused' => 1, 'error' => $n[$k1]['cso_last_error'] ?? ''), 'and counted for the page', json_encode(CloudStorageOrphan::left()));

$d->asked = array();
check(CloudStorageOrphan::retry_due() === array('deleted' => 0, 'refused' => 0) && $d->asked === array(), 'it is not asked for again before its hour is up');
$an_hour_on();
check(CloudStorageOrphan::retry_due() === array('deleted' => 0, 'refused' => 1) && (int)$notes()[$k1]['cso_try_count'] === 2, 'refused again: it waits another hour', json_encode($notes()));
check(CloudStorageOrphan::retry_due()['refused'] === 0, 'from this try on');
$d->refuse_delete_keys = array();
$an_hour_on();
check(CloudStorageOrphan::retry_due() === array('deleted' => 1, 'refused' => 0) && !isset($d->objects[$k1]) && $notes() === array(), 'once the store lets it go it is gone, and so is the note', json_encode($notes()));

section('A store that does as it is asked');
list($b2, $k2) = $offloaded('gone', $store);
$seen = null;
$d->on_delete = function ($key) use (&$seen, $notes, $b2) { $seen = array($notes(), (bool)(new FileBlob($b2->key, true))->key); };
$let_go($b2);
$d->on_delete = null;
check($seen !== null && array_keys($seen[0]) === array($k2) && (int)$seen[0][$k2]['cso_try_count'] === 0, 'the object is written down before the store is asked: a stop there leaves the note', json_encode($seen));
check($seen !== null && $seen[1] === false, 'and the record went first: nothing can take a reference to bytes that are going');
check(!isset($d->objects[$k2]) && $notes() === array(), 'afterwards neither is left', json_encode($notes()));

section('What goes with the record');
list($b2b, $k2b) = $offloaded('halfway', $store);
$name2b = (string)$b2b->get('fbb_stored_name');
$d->refuse_delete_keys = array($k2b);
$here2b = $upload_dir . '/' . $name2b;
file_put_contents($here2b, 'waits for a backup');
$let_go($b2b);
check(!(new FileBlob($b2b->key, true))->key && array_keys($notes()) === array($k2b) && !is_file($here2b), 'the record, the copy here and the note change together', json_encode($notes()));
check(FileBlob::stored_name_exists($name2b) && !FileBlob::stored_name_exists('x' . $name2b), 'the store still has the object, so no new file takes its name');
$d->refuse_delete_keys = array();
$an_hour_on();
CloudStorageOrphan::retry_due();
check(!FileBlob::stored_name_exists($name2b), 'once it is gone, one may');

list($b2c, $k2c) = $offloaded('unwritten', $store);
$db->exec("ALTER TABLE cso_cloud_storage_orphans ADD CONSTRAINT no_note CHECK (cso_remote_key <> '" . $k2c . "')");
$let_go($b2c);
$kept = new FileBlob($b2c->key, true);
check($kept->key && (int)$kept->get('fbb_reference_count') === 0 && isset($d->objects[$k2c]), 'an object that cannot be written down keeps its record, at zero');
$db->exec('ALTER TABLE cso_cloud_storage_orphans DROP CONSTRAINT no_note');
$let_go($b2c);
check(!(new FileBlob($b2c->key, true))->key && !isset($d->objects[$k2c]) && $notes() === array(), 'and both go the next time');

section('What a stop left');
$d->objects['files/stopped.bin'] = 'secret';
CloudStorageOrphan::note($store, array('files/stopped.bin'), 'fbb_file_blobs', 0);
$left = CloudStorageOrphan::left();
check($left['count'] === 1 && $left['refused'] === 0, 'keeps the task awake, and is not called refused', json_encode($left));
$an_hour_on();
check(CloudStorageOrphan::retry_due()['deleted'] === 1 && !isset($d->objects['files/stopped.bin']), 'is finished by the task');

section('An object a record names again');
list($b3, $k3) = $offloaded('again', $store);
CloudStorageOrphan::refused($store, $k3, 'fbb_file_blobs', (int)$b3->key, 'busy');   // from before it came home and went out again
$an_hour_on();
$d->asked = array();
CloudStorageOrphan::retry_due();
check(isset($d->objects[$k3]) && $d->asked === array() && $notes() === array(), 'stays: only the note goes', json_encode(array($d->asked, $notes())));

$added_again = $make_store('added again', $bucket, 'files');
$elsewhere = $make_store('elsewhere', $bucket . '-2', 'files');
$drivers['added again']->objects = &$d->objects;
list($b4, $k4) = $offloaded('same-place', $added_again);
CloudStorageOrphan::refused($store, $k4, 'fbb_file_blobs', (int)$b4->key, 'busy');
$an_hour_on();
CloudStorageOrphan::retry_due();
check(isset($d->objects[$k4]) && $d->asked === array() && $notes() === array(), 'so does one named through another store in the same bucket and folder', json_encode(array($d->asked, $notes())));

list($b5, $k5) = $offloaded('moved', $elsewhere);
$d->objects[$k5] = 'secret';
CloudStorageOrphan::refused($store, $k5, 'fbb_file_blobs', (int)$b5->key, 'busy');
$an_hour_on();
CloudStorageOrphan::retry_due();
check(!isset($d->objects[$k5]) && isset($drivers['elsewhere']->objects[$k5]), 'the old store\'s copy of a file that is in another bucket goes, the file\'s own does not');

section('A row somebody is working on');
$rival = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
$row_lock = '(' . CloudOffloadEngine::ADVISORY_LOCK_NAMESPACE . ', ' . (int)$b3->key . ')';
$rival->query('SELECT pg_advisory_lock' . $row_lock);
CloudStorageOrphan::refused($store, 'files/old-size.bin', 'fbb_file_blobs', (int)$b3->key, 'busy');
$an_hour_on();
$d->asked = array();
CloudStorageOrphan::retry_due();
check($d->asked === array() && count($notes()) === 1, 'is left for the next time');
$rival->query('SELECT pg_advisory_unlock' . $row_lock);
CloudStorageOrphan::retry_due();
check($d->asked === array('files/old-size.bin') && $notes() === array(), 'which comes');

section('A file brought home, a push undone and a move');
list($b6, $k6) = $offloaded('home', $store);
$d->refuse_delete_keys = array($k6);
$p6 = $upload_dir . '/' . $b6->get('fbb_stored_name');
file_put_contents($p6, 'waits for a backup');   // a copy a backup is reading
$reading = fopen($p6, 'rb');
CloudOffloadEngine::pullHome(new BlobStorageProfile(), (int)$b6->key, $d);
check(file_get_contents($p6) === 'secret' && stream_get_contents($reading) === 'waits for a backup', 'what comes home takes the place of a copy that is here, and is not written over it');
fclose($reading);
harness_defer(function () use ($p6) { @unlink($p6); });
check((new FileBlob($b6->key, true))->get('fbb_storage_driver') === 'local' && array_keys($notes()) === array($k6), 'brought home: the copy the store kept is written down', json_encode($notes()));
list($b7, $k7) = $offloaded('away', $store);
$d->refuse_delete_keys = array($k6, $k7);
(new ReflectionMethod('CloudOffloadEngine', '_move_row'))->invoke(null, new BlobStorageProfile(), (int)$b7->key, $store, $d, new CloudFileStore($elsewhere, 'files', $drivers['elsewhere']));
check((int)(new FileBlob($b7->key, true))->get('fbb_bkt_backup_target_id') === $elsewhere && isset($notes()[$k7]) && isset($d->objects[$k7]), 'moved: so is the one the old store kept', json_encode($notes()));
$db->exec('DELETE FROM cso_cloud_storage_orphans');
$d->refuse_delete_keys = array($k6);
$d->objects[$k6] = 'secret';
$ineligible = new class extends BlobStorageProfile {
	public $asked = 0;
	public function isEligibleRow(int $id): bool { return $this->asked++ === 0; }
};
$r = (new ReflectionMethod('CloudOffloadEngine', '_sync_row'))->invoke(null, $ineligible, (int)$b6->key, new CloudFileStore($store, 'files', $d));
check($r === 'skipped' && array_keys($notes()) === array($k6), 'a push undone, since the file may not go after all: so is what had gone', json_encode(array($r, $notes())));
$db->exec('DELETE FROM cso_cloud_storage_orphans');

section('A store that is down, or cannot be asked');
$keys = array('files/a', 'files/b', 'files/c');
$d->refuse_delete_keys = $keys;
$d->asked = array();
CloudOffloadEngine::dropObjects($d, $store, $keys, 'fbb_file_blobs', 0);
check($d->asked === array('files/a', 'files/a', 'files/b', 'files/c') && count($notes()) === 3, 'one try more, not one for each object', json_encode($d->asked));
$db->exec('DELETE FROM cso_cloud_storage_orphans');
CloudOffloadEngine::dropObjects(null, $store, array('files/a'), 'fbb_file_blobs', 0);
check(strpos((string)($notes()['files/a']['cso_last_error'] ?? ''), 'no driver') === 0, 'a store whose key cannot be read: written down', json_encode($notes()));
// The same when it is asked for again: the store is known here, so what it holds is not forgotten.
$built = new ReflectionProperty('CloudStorageDriverFactory', 'by_target');
$was_built = $built->getValue();
$built->setValue(null, array($store => null) + $was_built);
unset(CloudStorageDriverFactory::$test_drivers[$store]);
$an_hour_on();
check(CloudStorageOrphan::retry_due() === array('deleted' => 0, 'refused' => 1) && isset($notes()['files/a']), 'and asked for again later, for as long as it cannot', json_encode($notes()));
CloudStorageDriverFactory::$test_drivers[$store] = $d;
$built->setValue(null, $was_built);
$db->exec("UPDATE cso_cloud_storage_orphans SET cso_bkt_backup_target_id = 2000000001");
$an_hour_on();
$log = tempnam(sys_get_temp_dir(), 'jyso');
harness_defer(function () use ($log) { @unlink($log); });
$was_log = ini_set('error_log', $log);
CloudStorageOrphan::retry_due();
check($notes() === array() && strpos((string)file_get_contents($log), 'CLOUD_STORAGE_ORPHAN: target=2000000001 key=files/a') !== false, 'a store nobody knows here any more: into the log, and struck off');
// A store deleted for good takes its notes along, each through the model (the deletion rule).
CloudStorageOrphan::note($store, array('files/gone'), 'fbb_file_blobs', 0);
foreach (new MultiCloudStorageOrphan(array('cso_remote_key' => 'files/gone')) as $note) { $note->permanent_delete(); }
check($notes() === array() && strpos((string)file_get_contents($log), 'CLOUD_STORAGE_ORPHAN: target=' . $store . ' key=files/gone') !== false,
	'a note that goes with its store is in the log too', (string)file_get_contents($log));

section('Before the table is there');
file_put_contents($log, '');
// A temporary table is found on any search path, and the real one on the usual path.
$db->exec('ALTER TABLE cso_cloud_storage_orphans RENAME TO jy_orphans_away');
$db->exec("SET search_path TO pg_catalog");
$d->refuse_delete_keys = array('files/a');
CloudOffloadEngine::dropObjects($d, $store, array('files/a', 'files/z'), 'fbb_file_blobs', 0);
$left = CloudStorageOrphan::left();
$db->exec("RESET search_path");
ini_set('error_log', (string)$was_log);
check($left['count'] === 0 && strpos((string)file_get_contents($log), 'target=' . $store . ' key=files/a (mock: delete refused') !== false
	&& strpos((string)file_get_contents($log), 'files/z') === false, 'the one it would not delete is in the log', file_get_contents($log));

harness_finish();
