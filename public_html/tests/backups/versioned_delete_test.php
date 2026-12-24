<?php
/** @joinery-test
 * name: versioned_delete
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 180
 */
/**
 * A delete is a delete on a versioned bucket (specs/storage_targets.md S28),
 * over the loopback S3 fixture keeping versions as every Backblaze bucket does:
 *
 *   - S3Signer::delete() removes every version of the key and its delete
 *     marker, so nothing it deletes stays hidden; a key with nothing is 404
 *   - the file store's delete goes through it, and its put leaves no older
 *     copy of the key it replaced
 *   - HiddenVersionSweep finishes what earlier deletes only hid, within a
 *     budget and daily per folder, removing exactly those keys and never a
 *     key whose newest entry is a live object
 *
 * Run: php tests/backups/versioned_delete_test.php
 *
 * @version 1.4 - a target deleted while its sweep runs
 * @version 1.3 - what a sweep could not do is still known to a run that does not repeat it
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - the file store's put, and its daily sweep, keep one copy of a key
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/s3_fixtures.php');

$fx = s3fx_start(array('FIXTURE_VERSIONED' => 1));
if ($fx === null) {
	harness_skip('versioned delete', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function () use ($fx) { s3fx_stop($fx); });
$creds = s3fx_creds($fx);
$put = function ($key, $bytes) use ($creds) {
	$f = tempnam(sys_get_temp_dir(), 'vdl');
	file_put_contents($f, $bytes);
	S3Signer::put_file($creds, 'vb', '/' . $key, $f);
	@unlink($f);
};

section('A delete removes every version, not just the current one');
$put('p/a.bin', 'aaaa');
$r = S3Signer::delete($creds, 'vb', '/p/a.bin');
check((int)$r['status'] === 204 && s3fx_object($fx, 'vb', '/p/a.bin') === null && s3fx_hidden($fx) === array(),
	'the object is gone and nothing is left hidden behind a marker', json_encode(s3fx_hidden($fx)));
check((int)S3Signer::delete($creds, 'vb', '/p/a.bin')['status'] === 404, 'a key with nothing left answers 404, which every caller reads as gone');
$put('p/ab.bin', 'keep');
$put('p/a', 'short');
S3Signer::delete($creds, 'vb', '/p/a');
check(s3fx_object($fx, 'vb', '/p/ab.bin') === 'keep', 'only the exact key goes, not another sharing its prefix');
s3fx_hide($fx, 'vb', 'p/old.bin');
check(s3fx_hidden($fx) === array('vb/p/old.bin'), 'a key an earlier delete only hid');
check((int)S3Signer::delete($creds, 'vb', '/p/old.bin')['status'] === 204 && s3fx_hidden($fx) === array(),
	'deleting it again removes its hidden bytes and its marker');

section('The file store deletes for good');
$driver = new CloudStorageS3Driver(array('access_key' => $creds['access_key'], 'secret_key' => $creds['secret_key'],
	'region' => $creds['region'], 'endpoint' => $creds['endpoint'], 'bucket' => 'vb'));
$put('files/photo.jpg', 'private bytes');
$driver->delete('files/photo.jpg');
check(s3fx_object($fx, 'vb', '/files/photo.jpg') === null && s3fx_hidden($fx) === array(), 'a member\'s deleted file is not kept as a hidden version');

section('A file put again keeps one copy');
$driver_put = function ($key, $bytes) use ($driver) {
	$f = tempnam(sys_get_temp_dir(), 'vdl');
	file_put_contents($f, $bytes);
	$driver->put($f, $key, 'image/jpeg');
	@unlink($f);
};
$put('files/variant_neighbour.jpg', 'n1');
$put('files/variant_neighbour.jpg', 'n2');
check(s3fx_previous($fx) === array('vb/files/variant_neighbour.jpg'), 'the fixture bucket keeps a copy a plain put replaced (the bug being guarded)');
$driver_put('files/variant.jpg', 'first crop');
$driver_put('files/variant.jpg', 'second crop');
$driver_put('files/variant.jpg', 'third crop');
check(s3fx_object($fx, 'vb', '/files/variant.jpg') === 'third crop', 'the newest copy is the one served');
check(s3fx_previous($fx) === array('vb/files/variant_neighbour.jpg'),
	'the file store\'s put leaves no older copy of its key, and touches no other key', json_encode(s3fx_previous($fx)));
$driver->delete('files/variant_neighbour.jpg');
$driver->delete('files/variant.jpg');
check(s3fx_previous($fx) === array() && s3fx_object($fx, 'vb', '/files/variant_neighbour.jpg') === null,
	'a delete removes a key\'s older copies too');

section('What earlier deletes only hid is swept, and nothing else');
$t = new BackupTarget(NULL);
$t->set('bkt_name', harness_fixture_name('versioned ' . bin2hex(random_bytes(3))));
$t->set('bkt_provider', 's3');
$t->set('bkt_bucket', 'vb');
$t->set('bkt_path_prefix', 'harness/vd');
$t->set('bkt_credentials', $creds);
$t->set('bkt_enabled', false);
$t->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
$t = new BackupTarget($t->key, TRUE);
$put('harness/vd/live.bin', 'live');
$put('harness/vd/gone1.bin', '123456');
$put('harness/vd/gone2.bin', '1234');
s3fx_hide($fx, 'vb', 'harness/vd/gone1.bin');
s3fx_hide($fx, 'vb', 'harness/vd/gone2.bin');
$put('outside/gone.bin', 'x');
s3fx_hide($fx, 'vb', 'outside/gone.bin');
$now = time();
$r = HiddenVersionSweep::run($t, 'harness/vd/', 0, $now);
check($r !== null && $r['keys'] === 0 && $r['left'] === 2 && count(s3fx_hidden($fx)) === 3,
	'a sweep whose budget is spent leaves its keys for the next call', json_encode($r));
$r = HiddenVersionSweep::run($t, 'harness/vd/', null, $now + 60);
check($r !== null && $r['keys'] === 2 && $r['versions'] === 4 && $r['bytes'] === 10 && $r['left'] === 0,
	'the next call takes them up: both hidden keys, every version and marker', json_encode($r));
check(s3fx_hidden($fx) === array('vb/outside/gone.bin') && s3fx_object($fx, 'vb', '/harness/vd/live.bin') === 'live',
	'the live object and anything outside the folder are untouched', json_encode(s3fx_hidden($fx)));
check(HiddenVersionSweep::run($t, 'harness/vd/', null, $now + 120) === null, 'a folder that finished clean is not swept again the same day');
check(HiddenVersionSweep::run($t, 'harness/vd/', null, $now + 86400 + 121) !== null, 'and is a day later');
$kept = $t->get('bkt_hidden_sweep');
$t->set('bkt_hidden_sweep', array('harness/vd/' => array('time' => $now + 86400, 'keys' => 0, 'left' => 0, 'refused' => 1, 'problem' => 'a.bin: HTTP 403')));
check(HiddenVersionSweep::run($t, 'harness/vd/', null, $now + 86400 + 60) === null && HiddenVersionSweep::last_problem($t, 'harness/vd/') === 'a.bin: HTTP 403'
	&& HiddenVersionSweep::last_problem($t, 'harness/other/') === '', 'what a sweep could not do is still known an hour later, when it is not repeated');
$t->set('bkt_hidden_sweep', $kept);
$state = (new BackupTarget($t->key, TRUE))->get('bkt_hidden_sweep');
$state = is_string($state) ? json_decode($state, true) : $state;
check(isset($state['harness/vd/']) && (int)$state['harness/vd/']['keys'] === 0, 'what each folder found is kept on the target row', json_encode($state));
$gone = new BackupTarget(NULL);
foreach (array('bkt_name' => harness_fixture_name('versioned gone ' . bin2hex(random_bytes(3))), 'bkt_provider' => 's3', 'bkt_bucket' => 'vb',
	'bkt_path_prefix' => 'harness/vd', 'bkt_credentials' => $creds, 'bkt_enabled' => false) as $k => $v) { $gone->set($k, $v); }
$gone->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $gone->key);
$gone = new BackupTarget($gone->key, TRUE);
(new BackupTarget($gone->key, TRUE))->permanent_delete();
$said = '';
try { $r = HiddenVersionSweep::run($gone, 'harness/vd/', null, $now + 86400 * 3); } catch (Throwable $e) { $said = $e->getMessage(); }
check($said === '' && $r !== null, 'a target deleted while its sweep runs ends the sweep quietly', $said);
check(strpos(HiddenVersionSweep::sentence(array('keys' => 2, 'versions' => 4, 'bytes' => 10, 'left' => 0, 'refused' => 0, 'problem' => ''), 'X'),
	'removed 2 deleted objects still held as hidden versions in X') === 0 && HiddenVersionSweep::sentence(null, 'X') === '',
	'a pass says what it removed, and nothing when it did nothing');

section('A file store folder also loses older copies an upload replaced');
$put('harness/vr/photo.jpg', 'crop one');
$put('harness/vr/photo.jpg', 'crop two');
$put('harness/vr/photo.jpg', 'crop three');
$put('harness/vr/once.jpg', 'only copy');
check(s3fx_previous($fx) === array('vb/harness/vr/photo.jpg', 'vb/harness/vr/photo.jpg'), 'two older copies of one file are kept by the bucket');
$r = HiddenVersionSweep::run($t, 'harness/vr/', null, $now);
check($r !== null && $r['replaced'] === 0 && count(s3fx_previous($fx)) === 2, 'a sweep not told the folder keeps one copy leaves older copies alone', json_encode($r));
$r = HiddenVersionSweep::run($t, 'harness/vr/', null, $now + 86400 + 300, true);
check($r !== null && $r['replaced'] === 1 && $r['versions'] === 2 && $r['bytes'] === 16 && $r['keys'] === 0,
	'told so, it removes both older copies of the one file', json_encode($r));
check(s3fx_previous($fx) === array() && s3fx_object($fx, 'vb', '/harness/vr/photo.jpg') === 'crop three'
	&& s3fx_object($fx, 'vb', '/harness/vr/once.jpg') === 'only copy', 'the newest copy of every file stays');
check(strpos(HiddenVersionSweep::sentence($r, 'X'), 'removed older copies of 1 file a later upload replaced in X (') === 0,
	'its line says what it removed', HiddenVersionSweep::sentence($r, 'X'));
$mk_target = function ($name, $purpose, $folder) use ($creds) {
	$x = new BackupTarget(NULL);
	$x->set('bkt_name', harness_fixture_name($name . ' ' . bin2hex(random_bytes(3))));
	$x->set('bkt_provider', 's3');
	$x->set('bkt_bucket', 'vb');
	$x->set('bkt_path_prefix', $folder);
	$x->set('bkt_purpose', $purpose);
	$x->set('bkt_credentials', $creds);
	$x->set('bkt_enabled', false);
	$x->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $x->key);
	return new BackupTarget($x->key, TRUE);
};
$blank_store = $mk_target('blank store', BackupTarget::PURPOSE_FILES, '');
list($folder, $sharer) = CloudStorageLifecycle::sweepFolder($blank_store, array());
check($folder === $blank_store->prefix() . '/' && $folder !== BackupTarget::DEFAULT_PREFIX . '/' && $sharer === null,
	'a file store with a blank folder sweeps its own folder, not the backups default', $folder);
$store = $mk_target('store', BackupTarget::PURPOSE_FILES, 'harness/vs');
$inside = $mk_target('backups inside', BackupTarget::PURPOSE_BACKUPS, 'harness/vs/backups');
$apart = $mk_target('backups apart', BackupTarget::PURPOSE_BACKUPS, 'harness/vsx');
list($folder, $sharer) = CloudStorageLifecycle::sweepFolder($store, array($apart));
check($folder === 'harness/vs/' && $sharer === null, 'a backup target in a neighbouring folder does not stop it');
list($folder, $sharer) = CloudStorageLifecycle::sweepFolder($store, array($apart, $inside));
check($sharer !== null && (int)$sharer->key === (int)$inside->key, 'a backup target inside the store\'s folder is named as sharing it');
$broken = $mk_target('broken backups inside', BackupTarget::PURPOSE_BACKUPS, 'harness/vs/old');
// A sealed value that no longer opens, as after a rotated key: a real seal with its last byte changed.
$enc = (new SecretBox())->encrypt('{}');
$enc = substr($enc, 0, -2) . (substr($enc, -2, 1) === 'A' ? 'B' : 'A') . substr($enc, -1);
DbConnector::get_instance()->get_db_link()->prepare('UPDATE bkt_backup_targets SET bkt_credentials = ?::jsonb WHERE bkt_backup_target_id = ?')
	->execute(array(json_encode(array('enc' => $enc)), (int)$broken->key));
$broken = new BackupTarget($broken->key, TRUE);
$opens = true;
try { $broken->get_credentials(); } catch (Throwable $e) { $opens = false; }
list($folder, $sharer) = CloudStorageLifecycle::sweepFolder($store, array($apart, $broken));
check(!$opens && $sharer !== null && (int)$sharer->key === (int)$broken->key,
	'a backup target inside the folder whose credentials do not open still counts as sharing it');
$lc = (string)file_get_contents(PathHelper::getIncludePath('includes/cloud_storage/CloudStorageLifecycle.php'));
check(strpos($lc, 'HiddenVersionSweep::run($store, $folder, 60, null, $sharer === null)') !== false
	&& strpos($lc, "'older copies were not removed from '") !== false,
	'the daily sweep removes older copies only when nothing shares the folder, and says so when something does');

harness_finish();
