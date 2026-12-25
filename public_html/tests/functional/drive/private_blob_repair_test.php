<?php
/** @joinery-test
 * name: drive_private_blob_repair
 * tier: db
 * env: dev-only
 * needs: []
 */
// Migration 270: what the one-time repair does with each record a stopped
// level change can have left behind, on rows and bytes of its own.
require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('migrations/private_blob_records_after_a_stopped_change.php'));

$db = DbConnector::get_instance()->get_db_link();
$owner = make_user('b660repair', 0);
$make = function (string $name, string $bytes) use ($owner) {
	$f = File::createFromBytes($bytes, $name, 'text/plain', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	harness_register_model('File', (int)$f->key);
	return new File((int)$f->key, TRUE);
};
$record = function ($f) use ($db) {
	$q = $db->prepare('SELECT b.* FROM fbb_file_blobs b JOIN fil_files f ON f.fil_fbb_file_blob_id = b.fbb_file_blob_id
		WHERE f.fil_file_id = ?');
	$q->execute(array((int)$f->key));
	return $q->fetch(PDO::FETCH_ASSOC);
};
$fk = random_bytes(32);
$seal = function (string $bytes) use ($fk) {
	$a = tempnam(sys_get_temp_dir(), 'b660a');
	$b = tempnam(sys_get_temp_dir(), 'b660b');
	file_put_contents($a, $bytes);
	SealedFileContainer::sealStream($a, $b, $fk);
	$sealed = file_get_contents($b);
	unlink($a);
	unlink($b);
	return $sealed;
};
// Put a file into a state: its level and plaintext size, the bytes on disk,
// and what its blob records.
$state = function ($f, string $level, ?int $plain_size, string $on_disk, int $recorded, ?string $sha, int $refs = 1) use ($db) {
	file_put_contents($f->get_filesystem_path('original'), $on_disk);
	clearstatcache();
	$db->prepare('UPDATE fil_files SET fil_protection_level = ?, fil_plain_size_bytes = ? WHERE fil_file_id = ?')
		->execute(array($level, $plain_size, (int)$f->key));
	$db->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = ?, fbb_reference_count = ?
		WHERE fbb_file_blob_id = (SELECT fil_fbb_file_blob_id FROM fil_files WHERE fil_file_id = ?)')
		->execute(array($recorded, $sha, $refs, (int)$f->key));
};
$log = tempnam(sys_get_temp_dir(), 'b660log');
$before_log = ini_get('error_log');
ini_set('error_log', $log);
$run = function () {
	ob_start();
	$r = private_blob_records_after_a_stopped_change();
	return array($r, trim(ob_get_clean()));
};

$plain = str_repeat('what the member wrote. ', 200);
$cipher = $seal($plain);
$empty = $seal('');

$raise   = $make('raise.txt', $plain . 'a');
$lower   = $make('lower.txt', $plain . 'b');
$nothing = $make('empty.txt', $plain . 'c');
$trashed = $make('trashed.txt', $plain . 'd');
$good    = $make('good.txt', $plain . 'e');
$shared  = $make('shared.txt', $plain . 'g');
$other   = $make('other.txt', $plain . 'h');

$state($raise, 'private', strlen($plain), $cipher, strlen($plain), hash('sha256', $plain));
$state($lower, 'standard', null, $plain, strlen($cipher), hash('sha256', $cipher));
$state($nothing, 'private', 0, $empty, 0, hash('sha256', ''));
$state($trashed, 'private', strlen($plain), $cipher, strlen($plain), hash('sha256', $plain));
$db->prepare('UPDATE fil_files SET fil_delete_time = now() WHERE fil_file_id = ?')->execute(array((int)$trashed->key));
$state($good, 'private', strlen($plain), $cipher, strlen($cipher), hash('sha256', $cipher));
$state($shared, 'private', strlen($plain), $cipher, strlen($plain), hash('sha256', $plain), 2);
// A Standard record wrong for some other reason than a lower: not this repair's.
$state($other, 'standard', null, $plain, strlen($plain) + 7, hash('sha256', $plain));

try {
	section('a stopped raise');
	list($r, $said) = $run();
	check($r === true, 'it answers true, so it is recorded as done', $said);
	$rec = $record($raise);
	check((int)$rec['fbb_size_bytes'] === strlen($cipher) && (string)$rec['fbb_sha256'] === '',
		'a container recorded at its plaintext\'s length gets its own length and no hash');
	$rec = $record($nothing);
	check((int)$rec['fbb_size_bytes'] === strlen($empty) && (string)$rec['fbb_sha256'] === '',
		'so does one of an empty file', $rec['fbb_size_bytes'] . ' recorded, ' . strlen($empty) . ' stored');
	check((int)$record($trashed)['fbb_size_bytes'] === strlen($cipher), 'and one in the trash');
	$rec = $record($good);
	check((int)$rec['fbb_size_bytes'] === strlen($cipher) && (string)$rec['fbb_sha256'] === hash('sha256', $cipher),
		'a record that fits keeps its hash');

	section('a stopped lower');
	check(SealedFileContainer::cipherSizeFor(strlen($plain)) === strlen($cipher),
		'cipherSizeFor() gives the length such a record holds');
	$rec = $record($lower);
	check((int)$rec['fbb_size_bytes'] === strlen($plain) && (string)$rec['fbb_sha256'] === '',
		'plaintext under a Standard row recorded at its sealed length gets its own length and no hash',
		$rec['fbb_size_bytes'] . ' recorded, ' . strlen($plain) . ' stored');
	$rec = $record($other);
	check((int)$rec['fbb_size_bytes'] === strlen($plain) + 7 && (string)$rec['fbb_sha256'] !== '',
		'a Standard record wrong by another length is not taken for one');

	section('what it leaves');
	$rec = $record($shared);
	check((int)$rec['fbb_size_bytes'] === strlen($plain) && (string)$rec['fbb_sha256'] !== '',
		'a record two files share is left: set right, the other file would be served these bytes as its own');
	$logged = (string)file_get_contents($log);
	check(preg_match('/\b' . (int)$shared->key . '\b/', $logged) === 1, 'and its file is named in the log',
		$logged === '' ? 'nothing logged' : $logged);

	section('run again');
	$before = array_map($record, array($raise, $lower, $nothing, $trashed, $good, $other));
	$run();
	check(array_map($record, array($raise, $lower, $nothing, $trashed, $good, $other)) == $before, 'it changes nothing');
} finally {
	ini_set('error_log', $before_log);
	@unlink($log);
	$db->prepare('UPDATE fbb_file_blobs SET fbb_reference_count = 1 WHERE fbb_file_blob_id = ?')
		->execute(array((int)$record($shared)['fbb_file_blob_id']));
}
harness_finish();
