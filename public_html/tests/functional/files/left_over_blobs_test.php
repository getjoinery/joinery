<?php
/** @joinery-test
 * name: left_over_blobs
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * What a stopped delete or write of a stored file left is finished by the daily
 * pass (FileBlob::purge_left_over(), B587 and B562), and what is still in use,
 * or may be, is not touched.
 *
 * On the test database and in a folder of its own: the pass takes every blob at
 * zero references, and here those are only this suite's.
 *
 * Run: php tests/functional/files/left_over_blobs_test.php
 *
 * @version 1.2 - part of a transaction taken back; a name used again; a transaction nobody finished (B599)
 * @version 1.1 - a transaction taken back (B588)
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();
harness_test_mode();

$dir = harness_owned_scratch_dir('left-over');
$uploads = $dir . '/uploads';
$served = $dir . '/static_files/uploads';
mkdir($uploads, 0777, true);
mkdir($served, 0777, true);
harness_set_setting_mem('upload_dir', $uploads);
$db = DbConnector::get_instance()->get_db_link();
$db->exec('DELETE FROM fbb_file_blobs WHERE fbb_reference_count = 0');

$sizes = array_keys(ImageSizeRegistry::get_sizes());
$size = $sizes[0];
/** A blob with $references, its bytes and one size on disk. Returns [id, path, path of the size]. */
$blob = function (string $tag, int $references, bool $private = true) use ($uploads, $served, $size): array {
	$name = 'jylo_' . getmypid() . '_' . $tag . '.png';
	$b = new FileBlob(NULL);
	foreach (array('fbb_stored_name' => $name, 'fbb_size_bytes' => 5, 'fbb_mime_type' => 'image/png', 'fbb_is_private' => $private,
		'fbb_reference_count' => $references, 'fbb_storage_driver' => 'local') as $k => $v) { $b->set($k, $v); }
	$b->save();
	harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $b->key);
	$root = $private ? $uploads : $served;
	if (!is_dir($root . '/' . $size)) { mkdir($root . '/' . $size); }
	file_put_contents($root . '/' . $name, 'bytes');
	file_put_contents($root . '/' . $size . '/' . $name, 'small');
	FileBlob::updateColumns((int)$b->key, array('fbb_reference_count' => $references));
	return array((int)$b->key, $root . '/' . $name, $root . '/' . $size . '/' . $name);
};
$is_there = function (array $b): bool { return (bool)(new FileBlob($b[0], TRUE))->key; };

section('A delete that was stopped before the bytes went');
$private = $blob('private', 0);
$public = $blob('public', 0, false);
$used = $blob('used', 1);
$done = FileBlob::purge_left_over();
check(!$is_there($private) && !is_file($private[1]) && !is_file($private[2]), 'is finished: the bytes, the sizes and the record are gone');
check(!$is_there($public) && !is_file($public[1]) && !is_file($public[2]), 'a file the web server hands out by itself too');
check($is_there($used) && is_file($used[1]) && is_file($used[2]), 'a file somebody has is left alone');
check($done['removed'] === 2 && strpos($done['message'], '2 deleted file(s) finished') === 0, 'the task says so', json_encode($done));
check(FileBlob::purge_left_over() === array('removed' => 0, 'message' => ''), 'and nothing when there is nothing');

section('Bytes that will not go');
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
	harness_skip('kept for the next day', 'root can delete anything');
} else {
	mkdir($uploads . '/closed');
	$stuck = $blob('stuck', 0);
	FileBlob::updateColumns($stuck[0], array('fbb_stored_name' => 'closed/stuck.png'));
	file_put_contents($uploads . '/closed/stuck.png', 'bytes');
	chmod($uploads . '/closed', 0555);
	harness_defer(function () use ($uploads) { @chmod($uploads . '/closed', 0777); });
	$done = FileBlob::purge_left_over();
	check($is_there($stuck) && is_file($uploads . '/closed/stuck.png') && $done['removed'] === 0 && strpos($done['message'], '1 deleted file(s) still here') !== false,
		'keep the record, so that they are not forgotten, and the task says so', json_encode($done));
	chmod($uploads . '/closed', 0777);
	$done = FileBlob::purge_left_over();
	check(!$is_there($stuck) && !is_file($uploads . '/closed/stuck.png') && $done['removed'] === 1, 'the next day they go', json_encode($done));

	$held = $blob('held', 1);
	FileBlob::updateColumns($held[0], array('fbb_stored_name' => 'closed/held.png'));
	file_put_contents($uploads . '/closed/held.png', 'bytes');
	chmod($uploads . '/closed', 0555);
	FileBlob::release($held[0]);
	check($is_there($held) && (int)(new FileBlob($held[0], TRUE))->get('fbb_reference_count') === 0, 'a file deleted now leaves its record the same way');
	chmod($uploads . '/closed', 0777);
	FileBlob::purge_left_over();
	check(!$is_there($held) && !is_file($uploads . '/closed/held.png'), 'and is finished the same way');
}

section('A new upload of the same bytes while they go');
$taken = $blob('taken', 0);
$reclaim = new ReflectionMethod('FileBlob', '_reclaim');
check(FileBlob::retain($taken[0]) === false, 'takes no reference to a file that is going');
FileBlob::updateColumns($taken[0], array('fbb_reference_count' => 1));
$reclaim->invoke(null, $taken[0]);
check($is_there($taken) && is_file($taken[1]), 'and one that has a reference again keeps its bytes');

section('A file made in a transaction that is taken back (B588)');
$on_disk = function () use ($uploads, $served): array {
	$names = array();
	foreach (array(dirname($uploads), $uploads, $served) as $dir) {
		foreach (glob($dir . '/{,*/}*', GLOB_BRACE) as $f) { if (is_file($f)) { $names[$f] = $f; } }
	}
	sort($names);
	return $names;
};
$make = function (string $bytes, bool $private = true) use ($uploads): FileBlob {
	$staged = dirname($uploads) . '/staged-' . md5($bytes) . '.bin';
	file_put_contents($staged, $bytes);
	return FileBlob::createFromPath($staged, 'application/octet-stream', $private);
};
$taken_back = function (callable $work) {
	try {
		DbConnector::transaction(function () use ($work) { $work(); throw new RuntimeException('taken back'); });
	} catch (RuntimeException $e) {
		check($e->getMessage() === 'taken back', 'the transaction was taken back (precondition)', $e->getMessage());
	}
};
$was = $on_disk();
$path = null;
$waits = null;
$taken_back(function () use ($make, &$path, &$waits) {
	$path = $make('taken back ' . getmypid())->filesystem_path('original');
	$waits = FileBlob::flushDeferredReclaims()['held'] === 1 && is_file($path);
});
check($waits, 'while the transaction is open its bytes stay, whoever asks');
FileBlob::flushDeferredReclaims();
check($on_disk() === $was, 'they go when it is taken back', json_encode(array_diff($on_disk(), $was)));
$source = $make('split ' . getmypid());
harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $source->key);
$was = $on_disk();
$taken_back(function () use ($source) { $source->splitCopy(true); });
FileBlob::flushDeferredReclaims();
check($on_disk() === $was, 'so do those of a copy made for one of two files, and the first keeps its own', json_encode(array_diff($on_disk(), $was)));
$taken_back(function () use ($make) { FileBlob::release((int)$make('made and let go ' . getmypid())->key); });
FileBlob::flushDeferredReclaims();
check($on_disk() === $was, 'and of one that was deleted again before that', json_encode(array_diff($on_disk(), $was)));
$kept = DbConnector::transaction(function () use ($make) { return $make('kept ' . getmypid()); });
harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $kept->key);
FileBlob::flushDeferredReclaims();
check($is_there(array((int)$kept->key)) && is_file($kept->filesystem_path('original')), 'one whose transaction committed keeps them');

section('A file made in part of a transaction that is taken back (B599)');
$was = $on_disk();
$inner = null;
DbConnector::transaction(function () use ($make, &$inner) {
	try {
		DbConnector::savepoint('jylo', function () use ($make, &$inner) {
			$inner = $make('inner ' . getmypid())->filesystem_path('original');
			throw new RuntimeException('the part is taken back');
		});
	} catch (RuntimeException $e) {
		check(is_file($inner), 'its bytes are there while the whole is open (precondition)', $e->getMessage());
	}
});
FileBlob::flushDeferredReclaims();
check(!is_file($inner) && $on_disk() === $was, 'they go, though the transaction around it was kept', json_encode(array_diff($on_disk(), $was)));
$inside = DbConnector::transaction(function () use ($make) {
	return DbConnector::savepoint('jylo', function () use ($make) { return $make('inner kept ' . getmypid()); });
});
harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $inside->key);
FileBlob::flushDeferredReclaims();
check($is_there(array((int)$inside->key)) && is_file($inside->filesystem_path('original')), 'one made in a part that was kept keeps them');

section('A name that is another file\'s by the time the queue is run (B599)');
/** A file staged as $name, so that its stored name is that one. */
$make_as = function (string $name, string $bytes) use ($uploads): FileBlob {
	file_put_contents(dirname($uploads) . '/' . $name, $bytes);
	return FileBlob::createFromPath(dirname($uploads) . '/' . $name, 'application/octet-stream', true);
};
$again = 'report-' . getmypid() . '.bin';
$first = DbConnector::transaction(function () use ($make_as, $again) { return $make_as($again, 'the first report ' . getmypid()); });
FileBlob::release((int)$first->key);
check(!is_file($first->filesystem_path('original')) && !$is_there(array((int)$first->key)), 'made, kept and deleted within one request (precondition)');
$second = $make_as($again, 'the second report ' . getmypid());
harness_register_row('fbb_file_blobs', 'fbb_file_blob_id', $second->key);
check($second->get('fbb_stored_name') === $first->get('fbb_stored_name'), 'the next file of that name is stored under the same one (precondition)');
FileBlob::flushDeferredReclaims();
check(@file_get_contents($second->filesystem_path('original')) === 'the second report ' . getmypid(), 'the second file keeps its bytes');
$first = DbConnector::transaction(function () use ($make_as) { return $make_as('open-' . getmypid() . '.bin', 'first ' . getmypid()); });
FileBlob::release((int)$first->key);
// Another request's transaction, still open, has written its bytes and no record anybody else can see.
file_put_contents($first->filesystem_path('original'), 'of a transaction still open');
FileBlob::flushDeferredReclaims();
$kept_open = @file_get_contents($first->filesystem_path('original')) === 'of a transaction still open';
@unlink($first->filesystem_path('original'));
check($kept_open, 'and so does one whose own transaction is still open, where no record says so yet');
foreach (array('in progress' => 'in progress', 'too old to say' => null) as $what => $status) {
	$first = DbConnector::transaction(function () use ($make_as, $what) { return $make_as('asked-' . getmypid() . '.bin', $what . getmypid()); });
	FileBlob::release((int)$first->key);
	file_put_contents($first->filesystem_path('original'), $what);
	FortressAnchor::useXidStatusForTest(function () use ($status) { return $status; });
	FileBlob::flushDeferredReclaims();
	FortressAnchor::useXidStatusForTest(null);
	$kept = @file_get_contents($first->filesystem_path('original')) === $what;
	@unlink($first->filesystem_path('original'));
	check($kept, 'nor does anything go when the database answers: ' . $what);
}

section('A transaction nobody finished, at the end of the request');
$was = $on_disk();
$db->beginTransaction();
$left = $make('nobody finished ' . getmypid())->filesystem_path('original');
check(is_file($left), 'the bytes of what it made are there while it is open (precondition)');
FileBlob::flushDeferredReclaimsAtShutdown();
$open = $db->inTransaction();
if ($open) { $db->rollBack(); }
check(!$open && $on_disk() === $was, 'it is ended, and they go', json_encode(array($open, array_diff($on_disk(), $was))));

section('A file whose record cannot be written');
$was = $on_disk();
$db->exec("CREATE FUNCTION pg_temp.jylo_refuse() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''no room''; END'");
$db->exec('CREATE TRIGGER jylo_refuse BEFORE INSERT ON fbb_file_blobs FOR EACH ROW EXECUTE FUNCTION pg_temp.jylo_refuse()');
harness_defer(function () use ($db) { $db->exec('DROP TRIGGER IF EXISTS jylo_refuse ON fbb_file_blobs'); });
$refused = null;
try { $make('refused ' . getmypid()); } catch (\Throwable $e) { $refused = $e->getMessage(); }
$db->exec('DROP TRIGGER jylo_refuse ON fbb_file_blobs');
check(strpos((string)$refused, 'no room') !== false && $on_disk() === $was, 'one whose record cannot be written leaves nothing', (string)$refused . json_encode(array_diff($on_disk(), $was)));

section('What a stopped write left (B562)');
mkdir($uploads . '/mail/2026/12', 0777, true);
$old = array($uploads . '/a.png.0a1b2c3d.part', $uploads . '/' . $size . '/a.png.2a1b2c3d.part', $served . '/a.png.4a1b2c3d.part', $uploads . '/mail/2026/12/7.eml.5a1b2c3d.part');
$new = $uploads . '/a.png.1a1b2c3d.part';
$other = $uploads . '/a.png.part';
foreach (array_merge($old, array($new, $other)) as $f) { file_put_contents($f, 'half'); if ($f !== $new) { touch($f, time() - 90000); } }
$named = $blob('named', 1);
FileBlob::updateColumns($named[0], array('fbb_stored_name' => 'called.3a1b2c3d.part'));
file_put_contents($uploads . '/called.3a1b2c3d.part', 'bytes');
touch($uploads . '/called.3a1b2c3d.part', time() - 90000);
$done = FileBlob::purge_left_over();
check($done['removed'] === 4 && !array_filter($old, 'is_file'), 'a day old: gone, however deep', json_encode($done));
check(is_file($new) && is_file($other) && is_file($used[1]), 'one somebody may still be writing stays, and so does everything else');
check(is_file($uploads . '/called.3a1b2c3d.part'), 'and a stored file that is called so');

harness_finish();
