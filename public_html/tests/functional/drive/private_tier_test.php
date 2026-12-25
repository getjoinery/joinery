<?php
/** @joinery-test
 * name: drive_private_tier
 * tier: db
 * env: dev-only
 * needs: []
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../api/api_test_harness.php');
api_test_boot($argv);

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/folders_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
// DriveSealed is the drive_sealed consumer bootstrap — it loads only through the loader.
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
VaultUnlock::loadConsumerBootstraps();
require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
require_once(PathHelper::getIncludePath('includes/SealedFileContainer.php'));
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
require_once(__DIR__ . '/../../lib/vault_fixtures.php');

$dblink = DbConnector::get_instance()->get_db_link();

$made_files = array(); $made_folders = array();
harness_defer(function () use (&$made_files, &$made_folders) {
	$dblink = DbConnector::get_instance()->get_db_link();
	foreach ($made_files as $fid) { $f = new File((int)$fid, true); if ($f->key) { $f->permanent_delete(); } }
	foreach (array_reverse($made_folders) as $fid) {
		$dblink->prepare("DELETE FROM fol_folders WHERE fol_folder_id=?")->execute(array((int)$fid));
	}
});

$owner = make_user('drvpriv_owner');
$friend = make_user('drvpriv_friend');

/**
 * A SERVER-custody vault (scope 'user' — the one Private Drive files seal to)
 * with a keypair this test holds, so it can open a window and read back exactly
 * what the product would read.
 */
$kp = vault_fixture_server_vault((int)$owner->key);
$vault_id = $kp['id'];

$window_ok = vault_ensure_session();

/** Open the owner's window for the in-process reads. */
function drvpriv_unlock($owner_id, $secret) {
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	vault_fixture_open_window((int)$owner_id, $secret, 'user', array('idle' => null, 'absolute' => null));
}
function drvpriv_lock($owner_id) {
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	VaultUnlock::close((int)$owner_id, 'user');
}

$secret = $kp['secret']; // the b64url form a fixture wraps into a VaultKey

/** A Private folder owned by $owner. */
function drvpriv_folder($owner_id, $level, &$made_folders, $parent = null) {
	$f = new Folder(NULL);
	$f->set('fol_usr_user_id', $owner_id);
	$f->set('fol_name', 'P_' . bin2hex(random_bytes(4)));
	$f->set('fol_protection_level', $level);
	if ($parent) { $f->set('fol_parent_folder_id', $parent); }
	$f->save(); $f->load();
	$made_folders[] = $f->key;
	return $f;
}

// ---------------------------------------------------------------------------
section('the ladder');

check(ProtectionLevel::rank('standard') < ProtectionLevel::rank('private'), 'private outranks standard');
check(ProtectionLevel::rank('private') < ProtectionLevel::rank('fortress'), 'fortress outranks private');
check(ProtectionLevel::normalize('nonsense') === 'standard', 'an unrecognized level reads as standard');
check(ProtectionLevel::normalize(null) === 'standard', 'a null level reads as standard');
check(ProtectionLevel::isAtLeast('fortress', 'private'), 'fortress satisfies a private floor');
check(!ProtectionLevel::isAtLeast('standard', 'private'), 'standard does not satisfy a private floor');

// ---------------------------------------------------------------------------
section('sealing a file at rest');

$plain = str_repeat('The quick brown fox. ', 900); // ~19 KB, one chunk
$src = tempnam(sys_get_temp_dir(), 'drvpriv_');
file_put_contents($src, $plain);

$pfolder = drvpriv_folder($owner->key, ProtectionLevel::PRIVATE_, $made_folders);

// Sealing uses only the PUBLIC key — this runs with no window open at all.
drvpriv_lock($owner->key);
$file = DriveSealed::createSealedFile($src, 'notes.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $pfolder->key));
$made_files[] = $file->key;
@unlink($src);

check($file->key > 0, 'a file was created with the vault locked — sealing needs only the public key');
check($file->is_sealed(), 'the file records the private level');
check(!$file->is_encrypted(), 'a sealed file is NOT is_encrypted() — that word stays Fortress-only');
check($file->get('fil_type') === 'text/plain', 'the type was sniffed from the plaintext, not the container');
check((int)$file->get('fil_plain_size_bytes') === strlen($plain), 'the plaintext size is recorded on the row');
check((string)$file->get('fil_sealed_key') !== '', 'the row carries a wrapped key');
check((int)$file->get('fil_sealed_owner_user_id') === (int)$owner->key, 'the wrapping records whose vault it belongs to');
check((int)$file->get('fil_key_generation') === 1, 'the wrapping records the vault key generation');

$on_disk = $file->get_filesystem_path('original');
$stored = file_get_contents($on_disk);
check(strpos($stored, 'The quick brown fox') === false, 'the plaintext is NOT on disk');
check(SealedFileContainer::looksSealed($on_disk), 'the stored bytes are a sealed container');
check($file->size_bytes() > strlen($plain), 'the blob measures ciphertext (quota is charged on that)');
check($file->plain_size_bytes() === strlen($plain), 'the member is shown plaintext bytes');
check($file->is_image() === false, 'a sealed file is not a server-decodable image');

$export = DriveHelper::file_export($file, null, false, null, false);
check(($export['protection_level'] ?? '') === 'private', 'the export names the level');
check(($export['encrypted'] ?? true) === false, 'the export does not claim client custody');
check(($export['syncable'] ?? true) === false, 'a sealed file is excluded from sync');
check((int)($export['size'] ?? 0) === strlen($plain), 'the export shows the plaintext size');
check(($export['name'] ?? '') === 'notes.txt', 'the name stays plaintext (P1)');

// ---------------------------------------------------------------------------
section('reading it back');

if (!$window_ok) {
	harness_skip('in-window reads', 'no CLI session could be started for an unlock window');
} else {
	drvpriv_lock($owner->key);
	$threw = false;
	try { DriveSealed::fileKey($file); } catch (VaultLockedException $e) { $threw = true; }
	check($threw, 'reading the key with the vault locked raises VaultLockedException');

	drvpriv_unlock($owner->key, $secret);
	SealedEgressGuard::reset();
	check(!SealedEgressGuard::isHot(), 'the process starts cold');

	$got = '';
	DriveSealed::openTo($file, function ($b) use (&$got) { $got .= $b; });
	check($got === $plain, 'in-window read returns the exact plaintext');
	check(SealedEgressGuard::isHot(), 'opening a sealed file arms the hot-turn rule');

	// The serve path's decryptor, exercised the way serve_from_path drives it.
	$streamer = new DriveSealedStream($file);
	$streamer->prepare($on_disk);
	check($streamer->plainSize($on_disk) === strlen($plain), 'the decryptor reports the plaintext length');
	$span = '';
	$streamer->stream($on_disk, function ($b) use (&$span) { $span .= $b; }, 100, 250);
	check($span === substr($plain, 100, 250), 'the decryptor answers a byte range against PLAINTEXT offsets');

	// A range that crosses a chunk seam, on a file big enough to have one.
	$big_plain = random_bytes(SealedFileContainer::CHUNK_BYTES + 5000);
	$big_src = tempnam(sys_get_temp_dir(), 'drvpriv_big_');
	file_put_contents($big_src, $big_plain);
	$big = DriveSealed::createSealedFile($big_src, 'big.bin', 'application/octet-stream', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $pfolder->key));
	$made_files[] = $big->key;
	@unlink($big_src);

	$seam = '';
	$offset = SealedFileContainer::CHUNK_BYTES - 20;
	DriveSealed::openTo($big, function ($b) use (&$seam) { $seam .= $b; }, $offset, 60);
	check($seam === substr($big_plain, $offset, 60), 'a range across a chunk seam decrypts correctly');

	$tail = '';
	DriveSealed::openTo($big, function ($b) use (&$tail) { $tail .= $b; }, strlen($big_plain) - 100, 100);
	check($tail === substr($big_plain, -100), 'a range at the tail decrypts correctly');
	unset($big_plain);

	// Another user's window must not open this file.
	drvpriv_lock($owner->key);
	drvpriv_unlock($friend->key, $secret);
	$threw = false;
	try { DriveSealed::fileKey($file); } catch (VaultLockedException $e) { $threw = true; }
	check($threw, 'a different user\'s open window does not open the owner\'s file');
	drvpriv_lock($friend->key);
}

// ---------------------------------------------------------------------------
section('serving a sealed file while locked');

// The web process has no window of its own, so a signed URL must come back 423
// rather than ciphertext or a truncated body.
$signed = $file->mintSignedUrl('original', 300, 'long');
$url = (string)$signed;
if ($url === '') {
	harness_skip('signed-URL serve', 'no signed URL minted');
} else {
	$path = parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
	$res = api_request('GET', $path, array());
	check((int)$res['status'] === 423, 'a locked sealed file serves 423, not bytes (got ' . $res['status'] . ')');
	check(strpos((string)$res['body'], 'The quick brown fox') === false, 'no plaintext leaked in the 423 body');
}

// ---------------------------------------------------------------------------
section('raising and lowering');

$sfolder = drvpriv_folder($owner->key, ProtectionLevel::STANDARD, $made_folders);
$body = str_repeat('raise me please. ', 500);
$rfile = File::createFromBytes($body, 'raise.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$rfile->set('fil_fol_folder_id', $sfolder->key); $rfile->save(); $rfile->load();
$made_files[] = $rfile->key;
$blob_id_before = (int)$rfile->get('fil_fbb_file_blob_id');

check(!$rfile->is_sealed(), 'the file starts Standard');
$backlog = DriveSealed::transitionBacklog($sfolder->key, ProtectionLevel::PRIVATE_);
check($backlog['files'] === 1, 'the backlog counts the file that is not yet at the target level');

// Raising needs no window.
drvpriv_lock($owner->key);
$sealed_bytes = DriveSealed::sealExistingFile($rfile);
check($sealed_bytes === strlen($body), 'the raise reports the plaintext bytes it sealed');
$rfile = new File($rfile->key, true);
check($rfile->is_sealed(), 'the raised file is now Private');
check((int)$rfile->get('fil_plain_size_bytes') === strlen($body), 'the raise records the plaintext size');
check((string)$rfile->get('fil_sealed_key') !== '', 'the raise recorded a key wrapping');
$raised_disk = file_get_contents($rfile->get_filesystem_path('original'));
check(strpos($raised_disk, 'raise me please') === false, 'the plaintext is gone from disk after the raise');
check(SealedFileContainer::looksSealed($rfile->get_filesystem_path('original')), 'the raised bytes are a container');

check(DriveSealed::transitionBacklog($sfolder->key, ProtectionLevel::PRIVATE_)['files'] === 0,
	'the backlog is empty once the file is converted');
check(DriveSealed::sealExistingFile($rfile) === 0, 're-running the raise on a sealed file is a no-op (batches resume safely)');

if (!$window_ok) {
	harness_skip('lowering', 'no CLI session could be started for an unlock window');
} else {
	drvpriv_lock($owner->key);
	$threw = false;
	try { DriveSealed::unsealExistingFile($rfile); } catch (VaultLockedException $e) { $threw = true; }
	check($threw, 'lowering refuses without the owner\'s window — decrypting needs the secret');

	drvpriv_unlock($owner->key, $secret);
	$restored = DriveSealed::unsealExistingFile($rfile);
	check($restored === strlen($body), 'the lower reports the plaintext bytes it restored');
	$rfile = new File($rfile->key, true);
	check(!$rfile->is_sealed() && $rfile->protection_level() === 'standard', 'the lowered file is Standard again');
	check(file_get_contents($rfile->get_filesystem_path('original')) === $body, 'the original bytes came back exactly');
	check((string)$rfile->get('fil_sealed_key') === '', 'the wrapping is dropped with the seal');
	check((int)$rfile->get('fil_key_generation') === 0, 'the generation resets so the rotation sweep skips it');
	drvpriv_lock($owner->key);
}

// ---------------------------------------------------------------------------
section('a file whose bytes are only in the file store is raised and lowered');

// Once every backup holds an offloaded private file, its bytes leave this
// server and only the file store has them: on dev that is every private file.
// The double below stands in for the store the blob records. It can be told to
// answer its next read wrong with no error, as a store, or anything between,
// could.
require_once(__DIR__ . '/../../lib/cloud_fixtures.php');
class DrvprivStore extends InMemoryBlobDriver {
	/** @var string|null 'empty', 'half' or 'same' (as many other bytes): how the NEXT get() answers; then right again */
	public $wrong = null;
	public $gets = 0;
	public function get(string $remote_key, string $local_path): void {
		$this->gets++;
		$wrong = $this->wrong;
		$this->wrong = null;
		parent::get($remote_key, $local_path);
		if ($wrong === 'empty') { file_put_contents($local_path, ''); }
		if ($wrong === 'half') {
			$b = (string)file_get_contents($local_path);
			file_put_contents($local_path, substr($b, 0, intdiv(strlen($b), 2)));
		}
		if ($wrong === 'same') {
			file_put_contents($local_path, str_repeat('#', (int)filesize($local_path)));
		}
	}
}
$store = new DrvprivStore();
$store_target = 589589;

/** Offload $f's blob by hand: its bytes into the store, none left here. Returns the key. */
function drvpriv_offload(File $f, InMemoryBlobDriver $store, int $target) {
	$db = DbConnector::get_instance()->get_db_link();
	$blob = new FileBlob((int)$f->get('fil_fbb_file_blob_id'), true);
	$here = $blob->filesystem_path('original');
	$key = 'b589-site/' . $blob->get('fbb_stored_name');
	$store->objects[$key] = (string)file_get_contents($here);
	$db->prepare("UPDATE fbb_file_blobs SET fbb_storage_driver = 'cloud', fbb_bkt_backup_target_id = ?, fbb_remote_key = ?
		WHERE fbb_file_blob_id = ?")->execute(array($target, $key, (int)$blob->key));
	@unlink($here);
	return $key;
}

/** Put $f's blob back on this server by hand, so the cleanup can reclaim it. */
function drvpriv_bring_back(File $f) {
	DbConnector::get_instance()->get_db_link()->prepare(
		"UPDATE fbb_file_blobs SET fbb_storage_driver = 'local', fbb_bkt_backup_target_id = NULL, fbb_remote_key = NULL
		 WHERE fbb_file_blob_id = ? AND fbb_storage_driver = 'cloud'")->execute(array((int)$f->get('fil_fbb_file_blob_id')));
}

/** [what a step returned, ''] or [null, the class and words of what refused it]. */
function drvpriv_try(callable $step) {
	try {
		return array($step(), '');
	} catch (Throwable $e) {
		return array(null, get_class($e) . ': ' . $e->getMessage());
	}
}

/** Whether $err is the class's own refusal, as a caller (the batch, the move) expects it. */
function drvpriv_refused($err) {
	return strpos((string)$err, 'DriveSealedException: ') === 0;
}

/**
 * The copies fetched from the store that this process still holds, named. Read
 * from DriveSealed's own list rather than the temporary folder, which every
 * run on the box under this account shares.
 */
function drvpriv_tmp_left() {
	$held = new ReflectionProperty('DriveSealed', 'temp_copies');
	$left = array();
	foreach (array_keys((array)$held->getValue()) as $path) {
		$left[] = basename($path) . (is_file($path) ? '' : ' (listed, gone)');
	}
	return implode(' ', $left);
}

$cfolder = drvpriv_folder($owner->key, ProtectionLevel::STANDARD, $made_folders);
$cbody = str_repeat('only the store has me. ', 400);
$cfile = File::createFromBytes($cbody, 'offloaded.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$cfile->set('fil_fol_folder_id', $cfolder->key); $cfile->save(); $cfile->load();
$made_files[] = $cfile->key;
CloudStorageDriverFactory::$test_drivers[$store_target] = $store;
try {
	$ckey = drvpriv_offload($cfile, $store, $store_target);
	$cfile = new File($cfile->key, true);
	check(!is_file($cfile->get_filesystem_path('original')), 'the setup holds: no bytes on this server, only in the store');

	drvpriv_lock($owner->key);
	foreach (array('empty' => 'an empty file', 'half' => 'half the file', 'same' => 'as many other bytes') as $wrong => $what) {
		$store->wrong = $wrong;
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::sealExistingFile($cfile); });
		$cfile = new File($cfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a raise refuses a store that answers with ' . $what . ' and no error',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check(!$cfile->is_sealed(), 'after ' . $what . ' the file is still Standard');
		check(($store->objects[$ckey] ?? null) === $cbody, 'after ' . $what . ' the store still holds the whole file');
	}

	check(drvpriv_tmp_left() === '', 'a refused answer leaves nothing in the temporary folder',
		drvpriv_tmp_left());

	// A raise that fails after the fetch: the store holds a container no key on
	// the row opens (an interrupted raise that lost its key), which the raise
	// refuses to seal again. The fetched copy goes with the refusal.
	$kfile = File::createFromBytes('a container stands in for me. ', 'keyless.txt', 'text/plain', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$kfile->set('fil_fol_folder_id', $cfolder->key); $kfile->save(); $kfile->load();
	$made_files[] = $kfile->key;
	$kkey = drvpriv_offload($kfile, $store, $store_target);
	$store->objects[$kkey] = SealedFileContainer::sealBytes('sealed under a key nobody kept', random_bytes(32));
	$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = NULL WHERE fbb_file_blob_id = ?')
		->execute(array(strlen($store->objects[$kkey]), (int)$kfile->get('fil_fbb_file_blob_id')));
	$kfile = new File($kfile->key, true);
	list($ret, $err) = drvpriv_try(function () use ($kfile) { return DriveSealed::sealExistingFile($kfile); });
	check(drvpriv_refused($err) && strpos($err, 'no key wrapping') !== false,
		'a raise over a keyless container in the store refuses after fetching it', $err);
	check(drvpriv_tmp_left() === '', 'and the fetched copy goes with the refusal',
		drvpriv_tmp_left());
	drvpriv_bring_back($kfile);

	list($craised, $cerr) = drvpriv_try(function () use ($cfile) { return DriveSealed::sealExistingFile($cfile); });
	check($craised === strlen($cbody), 'a raise seals a file whose bytes are only in the store', $cerr);
	$cfile = new File($cfile->key, true);
	check($cfile->is_sealed(), 'the offloaded file is Private after the raise');
	$cpath = $cfile->get_filesystem_path('original');
	check(is_file($cpath) && SealedFileContainer::looksSealed($cpath), 'its bytes are a sealed container');
	$plain_left = array_filter($store->objects, function ($b) { return strpos($b, 'only the store has me') !== false; });
	check(count($plain_left) === 0, 'the store keeps no copy in the clear, under the old object or any other');

	if (!$window_ok) {
		harness_skip('lowering a file only the store holds', 'no CLI session could be started for an unlock window');
	} else {
		$ckey = drvpriv_offload($cfile, $store, $store_target);
		$cfile = new File($cfile->key, true);
		$sealed_in_store = $store->objects[$ckey];

		$gets = $store->gets;
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::unsealExistingFile($cfile); });
		check(strpos($err, 'VaultLockedException') === 0, 'a lower with the vault locked says so', $err);
		check($store->gets === $gets, 'and asks the store for nothing first');

		drvpriv_unlock($owner->key, $secret);
		$store->wrong = 'empty';
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::unsealExistingFile($cfile); });
		$cfile = new File($cfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a lower refuses a store that answers with an empty file and no error',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check($cfile->is_sealed() && (string)$cfile->get('fil_sealed_key') !== '', 'after it the file is still Private, its key kept');
		check(($store->objects[$ckey] ?? null) === $sealed_in_store, 'after it the store still holds the container');

		list($clowered, $cerr) = drvpriv_try(function () use ($cfile) { return DriveSealed::unsealExistingFile($cfile); });
		check($clowered === strlen($cbody), 'a lower opens a file whose bytes are only in the store', $cerr);
		$cfile = new File($cfile->key, true);
		check(!$cfile->is_sealed(), 'the offloaded file is Standard after the lower');
		check(file_get_contents($cfile->get_filesystem_path('original')) === $cbody, 'its original bytes came back exactly');
		drvpriv_lock($owner->key);

		// The lower made a new blob of the opened bytes, which records their hash.
		$cblob = new FileBlob((int)$cfile->get('fil_fbb_file_blob_id'), true);
		check((string)$cblob->get('fbb_sha256') === hash('sha256', $cbody), 'the lowered blob records the content hash of its bytes');

		// A blob rewritten in place (an attachment sealed, a conversion finished
		// in place) keeps no content hash, and for a raise of one only the
		// recorded size can tell a short answer from the file.
		DbConnector::get_instance()->get_db_link()->prepare('UPDATE fbb_file_blobs SET fbb_sha256 = NULL WHERE fbb_file_blob_id = ?')
			->execute(array((int)$cblob->key));
		$ckey = drvpriv_offload($cfile, $store, $store_target);
		$cfile = new File($cfile->key, true);
		$cblob = new FileBlob((int)$cfile->get('fil_fbb_file_blob_id'), true);
		check((string)$cblob->get('fbb_sha256') === '', 'the setup holds: the blob keeps no content hash');
		$store->wrong = 'half';
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::sealExistingFile($cfile); });
		$cfile = new File($cfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a raise of a file with no content hash refuses a store that answers with half of it',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check(!$cfile->is_sealed() && ($store->objects[$ckey] ?? null) === $cbody, 'after it the file is still Standard and whole in the store');

		// Nor a hash for as many other bytes: what the store says it holds is the
		// witness then (CloudOffloadEngine::fetch()).
		$store->wrong = 'same';
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::sealExistingFile($cfile); });
		$cfile = new File($cfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a raise of a file with no content hash refuses a store that answers with as many other bytes',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check(!$cfile->is_sealed() && ($store->objects[$ckey] ?? null) === $cbody, 'after it the file is still Standard and whole in the store');

		// Nor a hash for an object that is itself short, so every answer agrees
		// with it: the recorded size is the only witness then.
		$store->objects[$ckey] = substr($cbody, 0, -100);
		list($ret, $err) = drvpriv_try(function () use ($cfile) { return DriveSealed::sealExistingFile($cfile); });
		$cfile = new File($cfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a raise of a file with no content hash refuses a store object that is itself short',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check(!$cfile->is_sealed(), 'after it the file is still Standard');
		$store->objects[$ckey] = $cbody;
	}

	// The store's object itself wrong, so every answer agrees with it: the
	// blob's own record is the witness then.
	$wfile = File::createFromBytes(str_repeat('the record knows me. ', 300), 'recorded.txt', 'text/plain', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$wfile->set('fil_fol_folder_id', $cfolder->key); $wfile->save(); $wfile->load();
	$made_files[] = $wfile->key;
	$wkey = drvpriv_offload($wfile, $store, $store_target);
	$wbody = $store->objects[$wkey];
	foreach (array('short' => substr($wbody, 0, -100), 'other' => str_repeat('#', strlen($wbody))) as $how => $object) {
		$store->objects[$wkey] = $object;
		$wfile = new File($wfile->key, true);
		list($ret, $err) = drvpriv_try(function () use ($wfile) { return DriveSealed::sealExistingFile($wfile); });
		$wfile = new File($wfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a raise refuses a store object that is itself ' . ($how === 'short' ? 'short' : 'other bytes of the same length'),
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check(!$wfile->is_sealed(), 'after it the file is still Standard');
	}
	$store->objects[$wkey] = $wbody;
	drvpriv_bring_back($wfile);
	check(drvpriv_tmp_left() === '', 'the checked copies leave nothing in the temporary folder',
		drvpriv_tmp_left());
} finally {
	drvpriv_bring_back($cfile);
	CloudStorageDriverFactory::$test_drivers = array();
}

// ---------------------------------------------------------------------------
section('a lower refuses a container shorter than the row says it was sealed at');

// Every chunk of a container cut on a block boundary still authenticates, and
// its length claims a smaller, plausible plaintext. Past the lower the key is
// gone, so the row's sealed size is the only witness left (B593).
$tbody = str_repeat('0123456789abcdef', 327680); // 5 MiB: one full block and a short one
$tfile = File::createFromBytes($tbody, 'two_blocks.bin', 'application/octet-stream', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$tfile->set('fil_fol_folder_id', $cfolder->key); $tfile->save(); $tfile->load();
$made_files[] = $tfile->key;
CloudStorageDriverFactory::$test_drivers[$store_target] = $store;
try {
	drvpriv_lock($owner->key);
	DriveSealed::sealExistingFile($tfile);
	$tfile = new File($tfile->key, true);
	$tpath = $tfile->get_filesystem_path('original');
	$cut = substr((string)file_get_contents($tpath), 0,
		filesize($tpath) - (strlen($tbody) - SealedFileContainer::CHUNK_BYTES + SealedFileContainer::CHUNK_OVERHEAD));
	file_put_contents($tpath, $cut);
	clearstatcache(true, $tpath);
	check(SealedFileContainer::plainSize($tpath) === SealedFileContainer::CHUNK_BYTES,
		'the setup holds: the container is cut on a block boundary and claims one block');

	if (!$window_ok) {
		harness_skip('the lower of a cut container', 'no CLI session could be started for an unlock window');
	} else {
		drvpriv_unlock($owner->key, $secret);
		list($ret, $err) = drvpriv_try(function () use ($tfile) { return DriveSealed::unsealExistingFile($tfile); });
		$tfile = new File($tfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a lower refuses a container that lost its last block',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check($tfile->is_sealed() && (string)$tfile->get('fil_sealed_key') !== '', 'after it the file is still Private, its key kept');
		check(is_file($tpath) && filesize($tpath) === strlen($cut), 'and its bytes are as they were');

		// The same short container fetched from the store, where the blob agrees
		// with its length: reading it refuses, and the fetched copy goes.
		$tkey = drvpriv_offload($tfile, $store, $store_target);
		$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ? WHERE fbb_file_blob_id = ?')
			->execute(array(strlen($cut), (int)$tfile->get('fil_fbb_file_blob_id')));
		$tfile = new File($tfile->key, true);
		list($ret, $err) = drvpriv_try(function () use ($tfile) {
			return DriveSealed::openTo($tfile, function ($b) { });
		});
		check(drvpriv_refused($err), 'reading the short container from the store refuses too', $err);
		list($ret, $err) = drvpriv_try(function () use ($tfile) { return DriveSealed::unsealExistingFile($tfile); });
		$tfile = new File($tfile->key, true);
		check(drvpriv_refused($err) && $tfile->is_sealed(), 'lowering it from the store refuses after fetching it', $err);
		check(drvpriv_tmp_left() === '', 'and the fetched copy goes with the refusal',
			drvpriv_tmp_left());
		drvpriv_bring_back($tfile);
		file_put_contents($tpath, $cut);

		// Bytes that are not a container, and not the size sealed, are no
		// interrupted lower: the key stays.
		file_put_contents($tpath, '');
		clearstatcache(true, $tpath);
		list($ret, $err) = drvpriv_try(function () use ($tfile) { return DriveSealed::unsealExistingFile($tfile); });
		$tfile = new File($tfile->key, true);
		check($ret === null && drvpriv_refused($err), 'a lower refuses bytes that are not a container and not the size sealed',
			$err !== '' ? $err : 'returned ' . var_export($ret, true));
		check($tfile->is_sealed() && (string)$tfile->get('fil_sealed_key') !== '', 'after it the file is still Private, its key kept');
		drvpriv_lock($owner->key);
	}
	check(drvpriv_tmp_left() === '', 'no fetched copy is left in the temporary folder', drvpriv_tmp_left());
} finally {
	drvpriv_bring_back($tfile);
	CloudStorageDriverFactory::$test_drivers = array();
}

// ---------------------------------------------------------------------------
section('copy-on-write: a raise never rewrites bytes another file shares');

$shared_body = 'shared-' . bin2hex(random_bytes(16));
$twin_a = File::createFromBytes($shared_body, 'twin_a.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$twin_b = File::createFromBytes($shared_body, 'twin_b.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $twin_a->key; $made_files[] = $twin_b->key;

$blob_a = (int)$twin_a->get('fil_fbb_file_blob_id');
$blob_b = (int)$twin_b->get('fil_fbb_file_blob_id');
if ($blob_a !== $blob_b) {
	harness_skip('copy-on-write raise', 'identical bytes did not dedup onto one blob');
} else {
	$twin_a->set('fil_fol_folder_id', $pfolder->key); $twin_a->save();
	DriveSealed::sealExistingFile($twin_a);
	$twin_a = new File($twin_a->key, true);
	$twin_b = new File($twin_b->key, true);
	check((int)$twin_a->get('fil_fbb_file_blob_id') !== $blob_a, 'the sealed twin was split onto its own blob');
	check((int)$twin_b->get('fil_fbb_file_blob_id') === $blob_b, 'the untouched twin kept the shared blob');
	check($twin_b->read_bytes() === $shared_body, 'the untouched twin still reads its plaintext');
	check(!$twin_b->is_sealed(), 'the untouched twin is still Standard');
}

// ---------------------------------------------------------------------------
section('rotation re-wraps exactly the generation being drained');

require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
$callbacks = VaultUnlock::resealCallbacks();
check(count($callbacks) > 0, 'a reseal callback is registered (core consumer bootstrap loaded)');

$new_kp = (new SealedBox())->generateKeypair();
$before = (string)(new File($file->key, true))->get('fil_sealed_key');

// A file at a DIFFERENT generation must be left alone.
$dblink->prepare("UPDATE fil_files SET fil_key_generation = 7 WHERE fil_file_id = ?")->execute(array((int)$big->key ?? 0));
$other_before = (string)(new File((int)($big->key ?? 0), true))->get('fil_sealed_key');

foreach ($callbacks as $cb) {
	$cb((int)$owner->key, vault_fixture_key($secret), 1, $new_kp['public'], 2);
}

$after_row = new File($file->key, true);
check((string)$after_row->get('fil_sealed_key') !== $before, 'the wrapping was re-sealed');
check((int)$after_row->get('fil_key_generation') === 2, 'the generation moved to the new one');
check((string)(new File((int)($big->key ?? 0), true))->get('fil_sealed_key') === $other_before,
	'a file at another generation was left untouched');

// The re-wrapped key still opens the same bytes under the NEW secret.
if ($window_ok) {
	drvpriv_unlock($owner->key, $new_kp['secret']);
	$after_bytes = '';
	DriveSealed::openTo($after_row, function ($b) use (&$after_bytes) { $after_bytes .= $b; });
	check($after_bytes === $plain, 'the file opens under the rotated key — content was never re-encrypted');
	drvpriv_lock($owner->key);
}

// ---------------------------------------------------------------------------
section('what Private refuses');

$key = make_machine_key($owner->key, 'drvpriv-' . bin2hex(random_bytes(3)));
$H = key_headers($key['api_key']->get('apk_public_key'), $key['secret_key']);

// Put the owner on a tier that DOES grant share links, so the refusal below is
// the protection level talking and not the plan gate in front of it.
$grp_id = $dblink->query("SELECT sbt_grp_group_id FROM sbt_subscription_tiers
	WHERE (sbt_features->>'drive_share_links')::boolean = true AND sbt_delete_time IS NULL LIMIT 1")->fetchColumn();
if (!$grp_id) {
	harness_skip('public-link refusal', 'no tier grants drive_share_links');
} else {
	$ins2 = $dblink->prepare("INSERT INTO grm_group_members (grm_grp_group_id, grm_foreign_key_id) VALUES (?, ?) RETURNING grm_group_member_id");
	$ins2->execute(array((int)$grp_id, (int)$owner->key));
	harness_register_row('grm_group_members', 'grm_group_member_id', $ins2->fetchColumn());

	// Proof the gate in front is open: a Standard file in the same account CAN
	// be linked. Without this the refusal below proves nothing.
	$linkable = File::createFromBytes('linkable-' . bin2hex(random_bytes(6)), 'linkable.txt', 'text/plain', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$linkable->set('fil_fol_folder_id', $sfolder->key); $linkable->save();
	$made_files[] = $linkable->key;
	$ok_link = api_request('POST', '/api/v1/action/drive_link_create', $H, array(
		'entity_type' => 'file', 'entity_id' => (int)$linkable->key,
	));
	check(empty($ok_link['json']['error']), 'a Standard file can be linked (the plan gate is open)');

	$link = api_request('POST', '/api/v1/action/drive_link_create', $H, array(
		'entity_type' => 'file', 'entity_id' => (int)$file->key,
	));
	check(!empty($link['json']['error']), 'a public link on a Private file is refused');
	check(stripos((string)($link['json']['error'] ?? ''), 'private') !== false, 'the refusal names the level');
}

$linkf = api_request('POST', '/api/v1/action/drive_link_create', $H, array(
	'entity_type' => 'folder', 'entity_id' => (int)$pfolder->key,
));
check(!empty($linkf['json']['error']), 'a public link on a Private folder is refused');

$share = api_request('POST', '/api/v1/action/drive_share_sync', $H, array(
	'entity_type' => 'folder', 'entity_id' => (int)$pfolder->key,
	'grants' => array((string)$friend->key => 'viewer'),
));
check(!empty($share['json']['error']), 'sharing a Private folder with a member is refused (v1)');

$grants = (int)$dblink->query("SELECT COUNT(*) FROM fga_file_access_grants
	WHERE fga_entity_type='folder' AND fga_entity_id=" . (int)$pfolder->key)->fetchColumn();
check($grants === 0, 'the refused share created no grant');

// ---------------------------------------------------------------------------
section('a caller with no session is told, not handed dead links');

// An API key carries no session cookie, so it can never present the unlock
// window a sealed file's bytes need. Minting URLs for it would produce a listing
// where every Private thumbnail is broken and every download 423s.
// A sealed IMAGE, so the thumbnail assertion below is about a file that would
// otherwise carry a thumb_url — a broken tile is the most visible symptom of
// handing out links a sessionless caller cannot follow.
$tile_src = sys_get_temp_dir() . '/drvpriv_tile_' . bin2hex(random_bytes(4)) . '.png';
$tile_im = imagecreatetruecolor(64, 64);
imagefilledrectangle($tile_im, 0, 0, 63, 63, imagecolorallocate($tile_im, 200, 60, 40));
imagepng($tile_im, $tile_src);
$tile = DriveSealed::createSealedFile($tile_src, 'tile.png', 'image/png', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $pfolder->key));
$made_files[] = $tile->key;
@unlink($tile_src);

$listed = api_request('POST', '/api/v1/action/drive_list', $H, array('folder_id' => (int)$pfolder->key));
$rows = $listed['json']['data']['items'] ?? array();
$sealed_row = null;
foreach ($rows as $row) {
	if ((int)($row['id'] ?? 0) === (int)$file->key) { $sealed_row = $row; break; }
}
check($sealed_row !== null, 'the sealed file is listed for a key-authenticated caller');
if ($sealed_row !== null) {
	check(($sealed_row['requires_window'] ?? false) === true,
		'the export says the content needs an unlock window');
	check(($sealed_row['download_url'] ?? null) === null,
		'no download URL is minted for a caller that cannot carry a session');
	check(($sealed_row['name'] ?? '') === 'notes.txt' && (int)($sealed_row['size'] ?? 0) === strlen($plain),
		'the listing itself still works — names and sizes are plaintext at Private');
}

$tile_row = null;
foreach ($rows as $row) {
	if ((int)($row['id'] ?? 0) === (int)$tile->key) { $tile_row = $row; break; }
}
check($tile_row !== null && ($tile_row['is_image'] ?? false) === true,
	'the sealed image is listed as an image (its type is the real, sniffed one)');
if ($tile_row !== null) {
	check(!isset($tile_row['thumb_url']),
		'but no thumbnail URL is minted for it — a broken tile is worse than an honest one');
	check(($tile_row['requires_window'] ?? false) === true,
		'the client is told why instead');
}

// The same call still mints URLs for a Standard file: the omission is about the
// caller's ability to open sealed bytes, not a blanket rule.
$std_listed = api_request('POST', '/api/v1/action/drive_list', $H, array('folder_id' => (int)$sfolder->key));
$std_rows = $std_listed['json']['data']['items'] ?? array();
$std_has_url = false;
foreach ($std_rows as $row) {
	if (($row['protection_level'] ?? '') === 'standard' && !empty($row['download_url'])) { $std_has_url = true; break; }
}
check($std_has_url, 'a Standard file in the same listing still carries its download URL');

// ---------------------------------------------------------------------------
section('the folder lattice');

$nest = api_request('POST', '/api/v1/action/drive_folder_create', $H, array(
	'name' => 'Nest_' . bin2hex(random_bytes(3)), 'parent_id' => (int)$sfolder->key, 'protection_level' => 'private',
));
check(!empty($nest['json']['error']), 'a Private folder under a Standard parent is refused');

$inherit = api_request('POST', '/api/v1/action/drive_folder_create', $H, array(
	'name' => 'Inherit_' . bin2hex(random_bytes(3)), 'parent_id' => (int)$pfolder->key,
));
$inherit_id = (int)($inherit['json']['data']['folder']['id'] ?? 0);
if ($inherit_id) { $made_folders[] = $inherit_id; }
check($inherit_id > 0 && ($inherit['json']['data']['folder']['protection_level'] ?? '') === 'private',
	'a subfolder of a Private folder inherits the level');
check(($inherit['json']['data']['folder']['syncable'] ?? true) === false,
	'the folder export marks a Private tree as not synced');

$bogus = api_request('POST', '/api/v1/action/drive_folder_create', $H, array(
	'name' => 'Bogus_' . bin2hex(random_bytes(3)), 'protection_level' => 'bogus',
));
check(!empty($bogus['json']['error']), 'a level Drive does not offer is refused');

// ---------------------------------------------------------------------------
section('moves across the boundary');

$mv = api_request('POST', '/api/v1/action/drive_move', $H, array(
	'entity_type' => 'folder', 'entity_id' => (int)$pfolder->key, 'parent_id' => (int)$sfolder->key,
));
check(!empty($mv['json']['error']), 'a Private folder cannot move into a Standard one');
check(stripos((string)($mv['json']['error'] ?? ''), 'protection level') !== false,
	'the refusal points at the level change');

// ---------------------------------------------------------------------------
section('a refusal reads the folder\'s promise, not the file\'s bytes');

// A file that has not been converted yet, sitting in a folder that already
// promises Private — the state every level change passes through, for as long as
// the batches take. Its own column still says standard; the folder's does not.
$lagging = File::createFromBytes('lagging-' . bin2hex(random_bytes(6)), 'lagging.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$lagging->set('fil_fol_folder_id', $pfolder->key); $lagging->save(); $lagging->load();
$made_files[] = $lagging->key;

check(!$lagging->is_sealed(), 'the lagging file\'s own level is still Standard');
check(DriveHelper::effective_file_level($lagging) === ProtectionLevel::PRIVATE_,
	'its effective level is its folder\'s promise');

$lag_link = api_request('POST', '/api/v1/action/drive_link_create', $H, array(
	'entity_type' => 'file', 'entity_id' => (int)$lagging->key,
));
check(!empty($lag_link['json']['error']),
	'a public link on an unconverted file inside a Private folder is refused');

$lag_share = api_request('POST', '/api/v1/action/drive_share_sync', $H, array(
	'entity_type' => 'file', 'entity_id' => (int)$lagging->key,
	'grants' => array((string)$friend->key => 'viewer'),
));
check(!empty($lag_share['json']['error']), 'and so is a member grant on it');

// A move that would seal a file refuses while that file is still shared, rather
// than converting it and leaving a grantee holding permanent 423s.
$shared_std = File::createFromBytes('shared-move-' . bin2hex(random_bytes(6)), 'shared_move.txt', 'text/plain',
	(int)$owner->key, array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$shared_std->set('fil_fol_folder_id', $sfolder->key); $shared_std->save();
$made_files[] = $shared_std->key;
$gins = $dblink->prepare("INSERT INTO fga_file_access_grants
	(fga_entity_type, fga_entity_id, fga_usr_user_id, fga_role, fga_granted_by_user_id)
	VALUES ('file', ?, ?, 'viewer', ?) RETURNING fga_file_access_grant_id");
$gins->execute(array((int)$shared_std->key, (int)$friend->key, (int)$owner->key));
harness_register_row('fga_file_access_grants', 'fga_file_access_grant_id', $gins->fetchColumn());

$mv_shared = api_request('POST', '/api/v1/action/drive_move', $H, array(
	'entity_type' => 'file', 'entity_id' => (int)$shared_std->key, 'parent_id' => (int)$pfolder->key,
));
check(!empty($mv_shared['json']['error']), 'moving a shared file into a Private folder is refused');
check(stripos((string)($mv_shared['json']['error'] ?? ''), 'member') !== false,
	'the refusal names the access that is in the way');
$still = new File((int)$shared_std->key, true);
check((int)$still->get('fil_fol_folder_id') === (int)$sfolder->key && !$still->is_sealed(),
	'the refused move left the file where it was, unsealed');

// ---------------------------------------------------------------------------
section('an interrupted raise resumes instead of double-sealing');

// The crash this reproduces: a pass writes the wrapping, swaps the bytes, and is
// killed before it can flip the level. What is on disk is a container; what the
// row says is Standard.
$rr = File::createFromBytes(str_repeat('resume-me. ', 400), 'resume.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$rr->set('fil_fol_folder_id', $pfolder->key); $rr->save(); $rr->load();
$made_files[] = $rr->key;
$rr_plain = $rr->read_bytes();
DriveSealed::sealExistingFile($rr);
$rr = new File($rr->key, true);
$rr_cipher_size = filesize($rr->get_filesystem_path('original'));

$dblink->prepare("UPDATE fil_files SET fil_protection_level = 'standard', fil_plain_size_bytes = NULL
	WHERE fil_file_id = ?")->execute(array((int)$rr->key));
// A rewrite records the new length last, so a pass killed after the swap left
// the plaintext's length on the blob, and before 12-23 its hash as well.
$rr_blob = (int)$rr->get('fil_fbb_file_blob_id');
$blob_size = function () use ($dblink, $rr_blob) {
	$q = $dblink->prepare('SELECT fbb_size_bytes FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
	$q->execute(array($rr_blob));
	return (int)$q->fetchColumn();
};
$blob_sha = function () use ($dblink, $rr_blob) {
	$q = $dblink->prepare('SELECT fbb_sha256 FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
	$q->execute(array($rr_blob));
	return (string)$q->fetchColumn();
};
$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = ? WHERE fbb_file_blob_id = ?')
	->execute(array(strlen($rr_plain), hash('sha256', $rr_plain), $rr_blob));
$rr = new File($rr->key, true);
check(!$rr->is_sealed() && SealedFileContainer::looksSealed($rr->get_filesystem_path('original')),
	'the interrupted state is set up: a Standard row over sealed bytes');

$resumed = DriveSealed::sealExistingFile($rr);
$rr = new File($rr->key, true);
check($rr->is_sealed(), 'the resumed pass converges the row');
check($resumed === strlen($rr_plain) && (int)$rr->get('fil_plain_size_bytes') === strlen($rr_plain),
	'it recovers the plaintext size from the container, with no key needed');
check((int)filesize($rr->get_filesystem_path('original')) === (int)$rr_cipher_size,
	'the bytes were NOT sealed a second time');
check($blob_size() === (int)$rr_cipher_size && $blob_sha() === '',
	'and the blob records the length of the bytes it found and no old hash, so the file store copy is not refused later (B660)',
	$blob_size() . ' recorded, ' . $rr_cipher_size . ' stored, hash ' . ($blob_sha() === '' ? 'none' : 'kept'));
if ($window_ok) {
	drvpriv_unlock($owner->key, $kp['secret']);
	$rr_back = '';
	DriveSealed::openTo($rr, function ($b) use (&$rr_back) { $rr_back .= $b; });
	check($rr_back === $rr_plain, 'and the file still opens to its original plaintext');

	// The mirror: a lower killed after its plaintext went in, with the row still
	// Private and the blob still the container's length.
	file_put_contents($rr->get_filesystem_path('original'), $rr_plain);
	clearstatcache();
	$dblink->prepare('UPDATE fbb_file_blobs SET fbb_sha256 = ? WHERE fbb_file_blob_id = ?')
		->execute(array(str_repeat('ab', 32), $rr_blob));
	check($blob_size() === (int)$rr_cipher_size && $rr->is_sealed(), 'an interrupted lower is set up: a Private row over plaintext');
	$lowered = DriveSealed::unsealExistingFile($rr);
	$rr = new File($rr->key, true);
	check($lowered === strlen($rr_plain) && !$rr->is_sealed() && $rr->read_bytes() === $rr_plain,
		'the resumed lower converges the row');
	check($blob_size() === strlen($rr_plain) && $blob_sha() === '', 'and records the length of the plaintext it found and no old hash (B660)',
		$blob_size() . ' recorded, hash ' . ($blob_sha() === '' ? 'none' : 'kept'));
	drvpriv_lock($owner->key);
	// The orphan case below starts from sealed bytes again.
	DriveSealed::sealExistingFile($rr);
	$rr = new File($rr->key, true);
	$rr_cipher_size = filesize($rr->get_filesystem_path('original'));
}

// The unrecoverable shape: sealed bytes whose wrapping never landed. Sealing
// again would bury them under a second key, so it refuses and leaves them alone.
$dblink->prepare("UPDATE fil_files SET fil_protection_level = 'standard', fil_content_sealed = false,
	fil_sealed_key = NULL, fil_plain_size_bytes = NULL WHERE fil_file_id = ?")->execute(array((int)$rr->key));
$orphan = new File($rr->key, true);
$threw_orphan = false;
try { DriveSealed::sealExistingFile($orphan); } catch (DriveSealedException $e) { $threw_orphan = true; }
check($threw_orphan, 'a container with no wrapping is refused, not re-sealed');
check((int)filesize($orphan->get_filesystem_path('original')) === (int)$rr_cipher_size,
	'and its bytes are left exactly as they were');

// ---------------------------------------------------------------------------
section('a record a stopped change left behind is repaired (migration 270)');

// A raise stopped between its new bytes and their record, finished by a pass
// from before 12-23: the row is Private over a container, and the blob still
// records the plaintext's length and hash.
require_once(PathHelper::getIncludePath('migrations/private_blob_records_after_a_stopped_change.php'));
$lf = File::createFromBytes(str_repeat('left-behind. ', 300), 'left.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$lf->set('fil_fol_folder_id', $pfolder->key); $lf->save(); $lf->load();
$made_files[] = $lf->key;
$lf_plain = $lf->read_bytes();
DriveSealed::sealExistingFile($lf);
$lf = new File($lf->key, true);
$lf_blob = (int)$lf->get('fil_fbb_file_blob_id');
$lf_path = $lf->get_filesystem_path('original');
$lf_record = function () use ($dblink, $lf_blob) {
	$q = $dblink->prepare('SELECT fbb_size_bytes, fbb_sha256 FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
	$q->execute(array($lf_blob));
	return $q->fetch(PDO::FETCH_ASSOC);
};
$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = ? WHERE fbb_file_blob_id = ?')
	->execute(array(strlen($lf_plain), hash('sha256', $lf_plain), $lf_blob));
ob_start();
private_blob_records_after_a_stopped_change();
ob_end_clean();
$rec = $lf_record();
check((int)$rec['fbb_size_bytes'] === (int)filesize($lf_path) && (string)$rec['fbb_sha256'] === '',
	'a container recorded at its plaintext\'s length gets its own length and no hash',
	$rec['fbb_size_bytes'] . ' recorded, ' . filesize($lf_path) . ' stored');
ob_start();
private_blob_records_after_a_stopped_change();
ob_end_clean();
check($lf_record() == $rec, 'run again, it changes nothing');

// A lower stopped after its plaintext went in: the bytes are not a container,
// and the next pass's resume finishes it.
$lf_cipher = file_get_contents($lf_path);
file_put_contents($lf_path, $lf_plain);
clearstatcache(true, $lf_path);
$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = ? WHERE fbb_file_blob_id = ?')
	->execute(array(strlen($lf_plain), str_repeat('cd', 32), $lf_blob));
ob_start();
private_blob_records_after_a_stopped_change();
ob_end_clean();
$rec = $lf_record();
check((int)$rec['fbb_size_bytes'] === strlen($lf_plain) && (string)$rec['fbb_sha256'] === str_repeat('cd', 32),
	'plaintext under a Private row is left to the resume');
// Back to the container and its record, as a whole raise leaves them.
file_put_contents($lf_path, $lf_cipher);
$dblink->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = NULL WHERE fbb_file_blob_id = ?')
	->execute(array(strlen($lf_cipher), $lf_blob));

// ---------------------------------------------------------------------------
section('a truncated container is refused, not served short');

if (!$window_ok) {
	harness_skip('truncation', 'no CLI session could be started for an unlock window');
} else {
	$tr = File::createFromBytes(str_repeat('truncate-me. ', 600), 'truncate.txt', 'text/plain', (int)$owner->key,
		array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	$tr->set('fil_fol_folder_id', $pfolder->key); $tr->save(); $tr->load();
	$made_files[] = $tr->key;
	DriveSealed::sealExistingFile($tr);
	$tr = new File($tr->key, true);

	drvpriv_unlock($owner->key, $kp['secret']);
	$whole = '';
	DriveSealed::openTo($tr, function ($b) use (&$whole) { $whole .= $b; });
	check(strlen($whole) === (int)$tr->get('fil_plain_size_bytes'), 'the intact container opens in full');

	// Lop off the trailing block. Every chunk that survives still authenticates —
	// the AEAD binds position, not count — so only the row catches this.
	$tpath = $tr->get_filesystem_path('original');
	$header = SealedFileContainer::readHeader($tpath);
	$fh = fopen($tpath, 'r+b');
	ftruncate($fh, $header['header_len']);
	fclose($fh);

	$threw_trunc = false;
	try {
		DriveSealed::openTo($tr, function ($b) { });
	} catch (DriveSealedException $e) {
		$threw_trunc = true;
	}
	check($threw_trunc, 'a truncated container is refused rather than opened short');
	drvpriv_lock($owner->key);
}

// ---------------------------------------------------------------------------
section('an image survives the round trip through Private');

$img_path = sys_get_temp_dir() . '/drvpriv_' . bin2hex(random_bytes(4)) . '.png';
$im = imagecreatetruecolor(240, 160);
imagefilledrectangle($im, 0, 0, 239, 159, imagecolorallocate($im, 12, 130, 200));
imagepng($im, $img_path);

$ifile = File::createFromBytes(file_get_contents($img_path), 'holiday.png', 'image/png', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$ifile->set('fil_fol_folder_id', $sfolder->key); $ifile->save(); $ifile->load();
$made_files[] = $ifile->key;
@unlink($img_path);

$thumb_key = DriveHelper::thumb_size_key();
if ($thumb_key === null) {
	harness_skip('image round trip', 'no thumbnail size is configured');
} else {
	$ifile->resize('all');
	$ifile = new File($ifile->key, true);

	DriveSealed::sealExistingFile($ifile);
	$ifile = new File($ifile->key, true);
	$iblob = new FileBlob((int)$ifile->get('fil_fbb_file_blob_id'), true);
	check((string)$iblob->get('fbb_mime_type') === 'application/octet-stream',
		'a sealed blob reports what its bytes are, so no pipeline tries to decode them');
	check((string)$iblob->get('fbb_encrypted_variant_key') === (string)$thumb_key,
		'the sealed thumbnail is recorded in the encrypted variant slot');
	check(SealedFileContainer::looksSealed($ifile->get_filesystem_path($thumb_key)),
		'and the thumbnail slot holds a container');

	if (!$window_ok) {
		harness_skip('image lower', 'no CLI session could be started for an unlock window');
	} else {
		drvpriv_unlock($owner->key, $kp['secret']);
		DriveSealed::unsealExistingFile($ifile);
		drvpriv_lock($owner->key);

		$ifile = new File($ifile->key, true);
		$iblob = new FileBlob((int)$ifile->get('fil_fbb_file_blob_id'), true);
		check((string)$iblob->get('fbb_mime_type') === 'image/png',
			'the lowered blob has its real type back');
		check((string)$iblob->get('fbb_encrypted_variant_key') === '',
			'the encrypted variant slot is cleared');

		$tpath = $ifile->get_filesystem_path($thumb_key);
		check(!SealedFileContainer::looksSealed($tpath),
			'the thumbnail slot no longer holds a container — nothing serves ciphertext as an image');
		check(is_file($tpath) && @getimagesize($tpath) !== false,
			'the plaintext thumbnail was regenerated and decodes');
	}
}

harness_finish();
