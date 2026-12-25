<?php
/** @joinery-test
 * name: backup_objects
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The object store's rules, each pure and asserted directly
 * (specs/implemented/backup_offloaded_files.md):
 *
 *   - the PHP cipher and `openssl enc` open each other's output, at every
 *     awkward length, and a wrong key is refused
 *   - epoch decisions: none, kept, recovery rotated, site key cannot open
 *   - what is held under an epoch this machine's key does not open, and the
 *     order a run stores in when some of it is copied again
 *   - backup storage picture from a listing; the held set from an index
 *   - the index: every cloud blob, stored or not, ciphertext facts only
 *   - the exclude list names the original and every variant, in both
 *     placements, and nothing outside the project
 *   - the release rule across zero, one and two enabled profiles, and a
 *     profile with no held.json at all
 *   - the `objects` kind through BackupChain, BackupStaging and the verifier's
 *     disk arithmetic; the standalone index name beside its archive
 *
 * The run itself is backup_objects_run_test.php (db); the tick is
 * tests/cloud_storage/offload_release_test.php (db).
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupStaging.php'));
require_once(PathHelper::getIncludePath('includes/BackupNaming.php'));
require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));

// A directory of this run's own: two runs at once (another session's gate, a
// parallel batch) sharing one scratch directory deleted each other's key file
// mid-run.
$work = harness_scratch_dir('backup_objects') . '/run-' . getmypid();
@mkdir($work, 0700, true);
harness_defer(function () use ($work) { exec('rm -rf ' . escapeshellarg($work)); });

// ── Cipher ──────────────────────────────────────────────────────────────────
section('The PHP cipher and openssl enc open each other\'s output');

$key = base64_encode(random_bytes(32));
file_put_contents($work . '/key', $key);
@chmod($work . '/key', 0600);
$openssl_ok = (exec('command -v openssl') !== '');

foreach (array(0, 15, 16, 17, 4096, 1048576, 1048583) as $n) {
	$plain = $work . '/plain';
	file_put_contents($plain, $n ? random_bytes($n) : '');
	$enc = $work . '/obj.enc';
	$r = BackupObjects::encrypt_file($plain, $enc, $key);
	check(is_file($enc) && substr(file_get_contents($enc, false, null, 0, 8), 0, 8) === 'Salted__',
		$n . ' bytes: the object starts with the Salted__ header');
	check((int)$r['bytes'] === (int)filesize($enc) && $r['sha256'] === hash_file('sha256', $enc),
		$n . ' bytes: encrypt_file() reports the ciphertext\'s size and hash', $r['bytes'] . '/' . filesize($enc));
	$expected = 16 + (intdiv($n, 16) + 1) * 16;
	check((int)$r['bytes'] === $expected, $n . ' bytes: PKCS7 length is header + padded blocks', $r['bytes'] . ' vs ' . $expected);

	$back = $work . '/back';
	$m = BackupObjects::decrypt_file($enc, $back, $key);
	check($m === $n && md5_file($back) === md5_file($plain), $n . ' bytes: decrypt_file() gives the plaintext back');

	if ($openssl_ok) {
		$out = array(); $rc = 0;
		exec('openssl enc -d -aes-256-cbc -pbkdf2 -pass file:' . escapeshellarg($work . '/key')
			. ' -in ' . escapeshellarg($enc) . ' -out ' . escapeshellarg($work . '/ossl') . ' 2>&1', $out, $rc);
		check($rc === 0 && md5_file($work . '/ossl') === md5_file($plain),
			$n . ' bytes: `openssl enc -d -aes-256-cbc -pbkdf2` opens what PHP wrote', implode(' ', $out));

		$out = array(); $rc = 0;
		exec('openssl enc -aes-256-cbc -salt -pbkdf2 -pass file:' . escapeshellarg($work . '/key')
			. ' -in ' . escapeshellarg($plain) . ' -out ' . escapeshellarg($work . '/ossl.enc') . ' 2>&1', $out, $rc);
		$m2 = BackupObjects::decrypt_file($work . '/ossl.enc', $work . '/back2', $key);
		check($rc === 0 && $m2 === $n && md5_file($work . '/back2') === md5_file($plain),
			$n . ' bytes: PHP opens what `openssl enc` wrote');
	} else {
		harness_skip($n . ' bytes: openssl round trip', 'no openssl binary');
	}
}

// CBC has no integrity check: a wrong key fails the final block's padding
// about 255 times in 256, and on the rest decrypts to garbage with valid
// padding. So the property is not "always throws" — it is that a wrong key
// never hands back the plaintext, and a refusal leaves no file behind. The
// size and hash checks in the restore and the verifier catch the 1 in 256.
$threw = '';
try { BackupObjects::decrypt_file($work . '/obj.enc', $work . '/x', 'not-the-key'); }
catch (BackupObjectsException $e) { $threw = $e->getMessage(); }
check($threw !== '' ? !is_file($work . '/x') : md5_file($work . '/x') !== md5_file($work . '/plain'),
	'a wrong key never yields the plaintext, and a refusal leaves no output', $threw);

file_put_contents($work . '/trunc.enc', substr(file_get_contents($work . '/obj.enc'), 0, -5));
$threw = '';
try { BackupObjects::decrypt_file($work . '/trunc.enc', $work . '/x', $key); }
catch (BackupObjectsException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'truncated') !== false, 'a truncated object is named as such', $threw);

file_put_contents($work . '/nothdr.enc', random_bytes(64));
$threw = '';
try { BackupObjects::decrypt_file($work . '/nothdr.enc', $work . '/x', $key); }
catch (BackupObjectsException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'Salted__') !== false, 'a file without the header is not an object', $threw);

// ── Epochs ──────────────────────────────────────────────────────────────────
section('Epoch decisions');

check(preg_match('/^epoch-\d{8}_\d{6}$/', BackupObjects::epoch_id()) === 1, 'an epoch id is epoch-YYYYMMDD_HHMMSS', BackupObjects::epoch_id());
check(BackupObjects::epoch_id('2026-09-01 00:00:00') === 'epoch-20260901_000000', 'and reads the UTC time it was given');

$fpr_a = str_repeat('a', 64);
$fpr_b = str_repeat('b', 64);
$stored = array('id' => 'epoch-20260901_000000', 'envelope' => array(
	'recipients' => array(array('kind' => 'recovery', 'fingerprint' => $fpr_a), array('kind' => 'site', 'fingerprint' => 'x'))));

check(BackupObjects::epoch_decision(null, $fpr_a, false) === 'none', 'no epoch yet → none');
check(BackupObjects::epoch_decision(array('id' => 'e', 'envelope' => array()), $fpr_a, true) === 'none', 'a record without recipients is no epoch');
check(BackupObjects::epoch_decision($stored, $fpr_a, true) === '', 'same recovery key, site key opens → kept');
check(BackupObjects::epoch_decision($stored, $fpr_b, true) === 'recovery_rotated', 'a different recovery fingerprint → recovery_rotated');
check(BackupObjects::epoch_decision($stored, $fpr_a, false) === 'envelope_unopenable', 'the site key cannot open it → envelope_unopenable');
check(BackupObjects::epoch_decision($stored, '', false) === 'envelope_unopenable', 'with no current fingerprint the rotation test is skipped, not failed');

section('What is held under an epoch this machine\'s key does not open');

$held_mix = array(
	'a.jpg' => array('epoch' => 'epoch-20260901_000000', 'object_bytes' => 10, 'object_sha256' => 'aa'),
	'b.bin' => array('epoch' => 'epoch-20261223_000000', 'object_bytes' => 20, 'object_sha256' => 'bb'),
	'mailbox/7.eml' => array('epoch' => 'epoch-20260901_000000', 'object_bytes' => 30, 'object_sha256' => 'cc'),
);
check(array_keys(BackupObjects::held_under($held_mix, array('epoch-20260901_000000'))) === array('a.jpg', 'mailbox/7.eml'),
	'held_under() names the entries under those epochs, and no other');
check(BackupObjects::held_under($held_mix, array()) === array() && BackupObjects::held_under(array(), array('epoch-20260901_000000')) === array(),
	'no such epoch, or nothing held: none');
check(BackupObjects::held_under($held_mix, array('epoch-20260901_000000'))['a.jpg'] === $held_mix['a.jpg'], 'each as it was held');
check(BackupObjects::unopened_epochs(array()) === array(), 'no envelope read: no epoch is judged');
// An envelope this machine's key does not open is judged in backup_objects_run_test.php, which reads that key.
// The order a store step takes them in. Two have their original on disk, two do not.
$qdir = harness_scratch_dir('backup_objects') . '/queue-' . getmypid();
@mkdir($qdir, 0700, true);
harness_defer(function () use ($qdir) { exec('rm -rf ' . escapeshellarg($qdir)); });
file_put_contents($qdir . '/a.jpg', 'a');
file_put_contents($qdir . '/new-local.bin', 'n');
$q_objects = array(
	array('name' => 'a.jpg', 'original' => $qdir . '/a.jpg'),                 // held under the old epoch, bytes here
	array('name' => 'new-remote.bin', 'original' => $qdir . '/absent-1'),     // never stored, bytes in the file store
	array('name' => 'mailbox/7.eml', 'original' => ''),                       // held under the old epoch, bytes in the file store
	array('name' => 'new-local.bin', 'original' => $qdir . '/new-local.bin'), // never stored, bytes here
	array('name' => 'b.bin', 'original' => $qdir . '/absent-2'),              // held under an epoch that opens
);
$again = BackupObjects::held_under($held_mix, array('epoch-20260901_000000'));
$queue = BackupObjects::store_queue($q_objects, array_diff_key($held_mix, $again), array(), $again);
check(array_map(function ($i) { return $i[0]['name']; }, $queue) === array('new-local.bin', 'new-remote.bin', 'a.jpg', 'mailbox/7.eml'),
	'what backup storage has no copy of goes first, local then remote; the copies made again follow, local then remote',
	json_encode(array_map(function ($i) { return $i[0]['name']; }, $queue)));
check(array_map(function ($i) { return $i[1]; }, $queue) === array(true, false, true, false), 'each says whether its bytes are on disk');
check(array_map(function ($i) { return $i[0]['name']; }, BackupObjects::store_queue($q_objects, $held_mix)) === array('new-local.bin', 'new-remote.bin'),
	'with nothing to copy again, what is held is left out and local goes first');
check(array_map(function ($i) { return $i[0]['name']; }, BackupObjects::store_queue($q_objects, $held_mix, array('b.bin'))) === array('new-local.bin', 'new-remote.bin', 'b.bin'),
	'a held object named for replacement is taken with the rest');
check(BackupObjects::store_queue(array(), $held_mix) === array(), 'no objects: nothing to take');

// ── Shelf picture and held set ─────────────────────────────────────────────
section('Backup storage picture from a listing');

$prefix = 'joinery-backups/site-a/site/objects/';
$listing = array(
	array('key' => $prefix . 'epoch-20260901_000000/envelope.json', 'size' => 900, 'last_modified' => '2026-09-01T00:00:00.000Z'),
	array('key' => $prefix . 'epoch-20260901_000000/beach.jpg.enc', 'size' => 4194352, 'last_modified' => '2026-09-02T14:15:00.000Z'),
	array('key' => $prefix . 'epoch-20260915_000000/dune.png.enc', 'size' => 1200, 'last_modified' => '2026-09-16T00:00:00.000Z'),
	array('key' => $prefix . 'epoch-20260915_000000/envelope.json', 'size' => 900, 'last_modified' => ''),
	array('key' => $prefix . 'tmp/stray.enc', 'size' => 1, 'last_modified' => ''),
	array('key' => $prefix . 'epoch-20260915_000000/notes.txt', 'size' => 1, 'last_modified' => ''),
	array('key' => 'joinery-backups/site-a/site/chain-20260901_030000/files-0000.tar.gz.enc', 'size' => 5, 'last_modified' => ''),
);
$shelf = BackupObjects::parse_listing($listing, $prefix);
check(array_keys($shelf['objects']) === array('beach.jpg', 'dune.png'), 'objects are keyed by bare name', json_encode(array_keys($shelf['objects'])));
check($shelf['objects']['beach.jpg']['epoch'] === 'epoch-20260901_000000' && (int)$shelf['objects']['beach.jpg']['object_bytes'] === 4194352,
	'each carries its epoch and encrypted size');
check(array_keys($shelf['envelopes']) === array('epoch-20260901_000000', 'epoch-20260915_000000'), 'envelopes are listed by epoch');
// A name under two epochs: 'objects' keeps the later copy, 'at' keeps both.
$twice = BackupObjects::parse_listing(array_merge($listing, array(
	array('key' => $prefix . 'epoch-20260915_000000/beach.jpg.enc', 'size' => 4194400, 'last_modified' => ''),
)), $prefix);
check($twice['objects']['beach.jpg']['epoch'] === 'epoch-20260915_000000', 'a name stored under two epochs is listed once, at the later');
check(($twice['at']['epoch-20260901_000000/beach.jpg'] ?? null) === 4194352 && ($twice['at']['epoch-20260915_000000/beach.jpg'] ?? null) === 4194400
	&& count($twice['at']) === 3, 'and every copy is listed by epoch and name, with its size', json_encode($twice['at']));
check(!isset($shelf['objects']['stray']) && !isset($shelf['objects']['notes.txt']), 'anything not objects/{epoch}/{name}.enc is ignored');

// Offloaded mail is named in a namespace no stored file name can be in.
$listing[] = array('key' => $prefix . 'epoch-20260915_000000/mailbox/12.eml.enc', 'size' => 77, 'last_modified' => '');
$listing[] = array('key' => $prefix . 'epoch-20260915_000000/Mail Box/13.eml.enc', 'size' => 1, 'last_modified' => '');
$listing[] = array('key' => $prefix . 'epoch-20260915_000000/mailbox/deeper/14.eml.enc', 'size' => 1, 'last_modified' => '');
$shelf = BackupObjects::parse_listing($listing, $prefix);
check(isset($shelf['objects']['mailbox/12.eml']) && (int)$shelf['objects']['mailbox/12.eml']['object_bytes'] === 77,
	'a namespaced object reads back under its namespaced name', json_encode(array_keys($shelf['objects'])));
check(count($shelf['objects']) === 3, 'one namespace segment only, and a namespace is a plain lowercase word', json_encode(array_keys($shelf['objects'])));
check(BackupObjects::location_of('epoch-20260915_000000/mailbox/12.eml.enc') === array('epoch' => 'epoch-20260915_000000', 'envelope' => false, 'name' => 'mailbox/12.eml')
	&& BackupObjects::location_of('epoch-20260915_000000/envelope.json')['envelope'] === true
	&& BackupObjects::location_of('epoch-20260915_000000/.enc') === null,
	'location_of() is the one reading of the layout');
check(BackupObjects::object_relname('epoch-20260915_000000', 'mailbox/12.eml') === 'objects/epoch-20260915_000000/mailbox/12.eml.enc',
	'and a namespaced object is stored one folder down');
$fleet = FleetBackupRetention::object_store(array(array('key' => 'base/objects/epoch-20260915_000000/mailbox/12.eml.enc', 'size' => 77)), 'base');
check(isset($fleet['objects']['epoch-20260915_000000/mailbox/12.eml']), 'the management node\'s retention reads it the same way', json_encode(array_keys($fleet['objects'])));

$index = array('version' => 1, 'objects' => array(
	array('name' => 'beach.jpg', 'epoch' => 'epoch-20260901_000000', 'object_bytes' => 4194352, 'object_sha256' => str_repeat('1', 64), 'stored' => true),
	array('name' => 'waiting.jpg', 'epoch' => '', 'object_bytes' => 0, 'object_sha256' => '', 'stored' => false),
));
$held = BackupObjects::held_from_index($index);
check(array_keys($held) === array('beach.jpg'), 'held_from_index() keeps only what the index marks stored', json_encode(array_keys($held)));
check($held['beach.jpg']['object_sha256'] === str_repeat('1', 64), 'with its hash');
check(BackupObjects::held_from_index(null) === array(), 'no index means nothing held');

// ── Index ───────────────────────────────────────────────────────────────────
section('The index says what was live and what backup storage held');

$plan = array('profile' => 'site', 'output_dir' => $work . '/site');
$objects = array(
	array('id' => 1, 'name' => 'beach.jpg', 'original' => '/x/beach.jpg', 'paths' => array()),
	array('id' => 2, 'name' => 'new.jpg', 'original' => '/x/new.jpg', 'paths' => array()),
	array('id' => 3, 'name' => 'waiting.jpg', 'original' => '/x/waiting.jpg', 'paths' => array()),
);
$stored = array('new.jpg' => array('epoch' => 'epoch-20260915_000000', 'object_bytes' => 1200, 'object_sha256' => str_repeat('2', 64)));
$idx = BackupObjects::build_index($plan, 'chain-20260920_030000/3', $objects, $held, $stored);
check((int)$idx['version'] === 1 && $idx['profile'] === 'site' && $idx['run'] === 'chain-20260920_030000/3', 'version, profile and run label');
check(count($idx['objects']) === 3, 'every cloud blob has an entry, stored or not');
$by = array(); foreach ($idx['objects'] as $e) { $by[$e['name']] = $e; }
check($by['beach.jpg']['stored'] === true && $by['beach.jpg']['object_sha256'] === str_repeat('1', 64), 'a held object: stored, with the held hash');
check($by['new.jpg']['stored'] === true && $by['new.jpg']['epoch'] === 'epoch-20260915_000000', 'an object stored this run: stored, in this run\'s epoch');
check($by['waiting.jpg']['stored'] === false && $by['waiting.jpg']['epoch'] === '' && $by['waiting.jpg']['object_sha256'] === '', 'a waiting object: not stored, no epoch, no hash');
check($idx['epochs'] === array('epoch-20260901_000000', 'epoch-20260915_000000'), 'the epochs the entries name, sorted', json_encode($idx['epochs']));
$keys = array_keys($by['beach.jpg']);
sort($keys);
check($keys === array('epoch', 'name', 'object_bytes', 'object_sha256', 'stored'), 'an entry carries ciphertext facts only — no plaintext size, hash or MIME type', json_encode($keys));

@mkdir($work . '/site', 0700, true);
$art = BackupObjects::write_index($idx, $work . '/site/objects-0003.json.gz');
check($art['kind'] === 'objects' && $art['name'] === 'objects-0003.json.gz' && $art['bytes'] === filesize($work . '/site/objects-0003.json.gz')
	&& $art['sha256'] === hash_file('sha256', $work . '/site/objects-0003.json.gz'), 'write_index() describes the artifact for the manifest');
$read = BackupObjects::read_index_file($work . '/site/objects-0003.json.gz');
check($read['objects'] === $idx['objects'] && $read['epochs'] === $idx['epochs'], 'and read_index_file() reads it back');
file_put_contents($work . '/site/bad.json.gz', 'not gzip');
$threw = '';
try { BackupObjects::read_index_file($work . '/site/bad.json.gz'); } catch (BackupObjectsException $e) { $threw = $e->getMessage(); }
check($threw !== '', 'a file that is not a gzipped index is refused', $threw);
check(BackupObjects::index_entries($read) === BackupObjects::held_from_index($read), 'index_entries() is the held set of an index');

section('The index names the envelope today\'s keys open, for each epoch re-sealed');
// A re-seal goes up beside the epoch's envelope.json; readers follow the index,
// so a reader never fetches an envelope only the epoch's first keys open.
$fpr_plan = $plan + array('recovery_fpr' => str_repeat('ab', 32));
$cur = BackupObjects::resealed_envelope_name(str_repeat('ab', 32));
$names = BackupObjects::current_envelope_names($fpr_plan, array('epoch-20260915_000000'),
	array('epoch-20260901_000000' => array('envelope.json', $cur), 'epoch-20260801_000000' => array('envelope.json')));
check($names === array('epoch-20260901_000000' => $cur, 'epoch-20260915_000000' => $cur),
	're-sealed this run, or listed from a run before: both named; an epoch with only its own envelope is not', json_encode($names));
check(BackupObjects::current_envelope_names($plan, array('epoch-20260915_000000'), array()) === array(),
	'no recovery fingerprint: nothing named');
// A manager run lists nothing: the names are the ones its request linked.
$linked = BackupObjects::envelope_names_from_links(array(
	'epoch-20260901_000000' => 'https://shelf.invalid/p/site/manager/objects/epoch-20260901_000000/' . $cur . '?X-Amz-Signature=t',
	'epoch-20260801_000000' => 'https://shelf.invalid/p/site/manager/objects/epoch-20260801_000000/envelope.json?X-Amz-Signature=t',
	'epoch-20260701_000000' => 'https://shelf.invalid/p/site/manager/objects/epoch-20260701_000000/other.bin.enc?X-Amz-Signature=t',
));
check($linked === array('epoch-20260901_000000' => array($cur), 'epoch-20260801_000000' => array('envelope.json')),
	'envelope_names_from_links(): the file each link ends in, and only an envelope name', json_encode($linked));
check(BackupObjects::current_envelope_names($fpr_plan, array(), $linked) === array('epoch-20260901_000000' => $cur),
	'a manager run that re-sealed nothing still names the re-sealed envelope its request linked');
$idx_env = BackupObjects::build_index($plan, 'chain-20260920_030000/3', $objects, $held, $stored, $names);
check($idx_env['envelopes'] === array('epoch-20260901_000000' => $cur, 'epoch-20260915_000000' => $cur),
	'build_index() carries the names for the epochs its entries use', json_encode($idx_env['envelopes'] ?? null));
check(!isset($idx['envelopes']), 'an index with nothing re-sealed has no envelopes key');
check(BackupObjects::envelope_relname_in($idx_env, 'epoch-20260901_000000') === 'objects/epoch-20260901_000000/' . $cur,
	'a reader of a named epoch fetches the re-sealed envelope');
check(BackupObjects::envelope_relname_in($idx, 'epoch-20260901_000000') === 'objects/epoch-20260901_000000/envelope.json',
	'an epoch the index does not name: its own envelope.json');
check(BackupObjects::envelope_relname_in(array('envelopes' => array('e' => '../../etc/passwd')), 'e') === 'objects/e/envelope.json',
	'a name that is not an envelope file is not followed');

// ── Exclude list ────────────────────────────────────────────────────────────
section('The exclude list names original and every variant, in both placements');

$root = '/var/www/html/site';
$objs = array(array('id' => 1, 'name' => 'beach.jpg', 'original' => $root . '/static_files/uploads/beach.jpg', 'paths' => array(
	$root . '/static_files/uploads/beach.jpg',
	$root . '/static_files/uploads/thumb/beach.jpg',
	$root . '/static_files/uploads/medium/beach.jpg',
	$root . '/uploads/beach.jpg',
	$root . '/uploads/thumb/beach.jpg',
	$root . '/uploads/medium/beach.jpg',
	'/elsewhere/beach.jpg',
)));
$lines = BackupObjects::exclude_lines($objs, $root);
check($lines === array('static_files/uploads/beach.jpg', 'static_files/uploads/thumb/beach.jpg', 'static_files/uploads/medium/beach.jpg',
	'uploads/beach.jpg', 'uploads/thumb/beach.jpg', 'uploads/medium/beach.jpg'),
	'paths relative to the project, original and variants, fast and restricted; a path outside the project is left out', json_encode($lines));
check(BackupObjects::exclude_lines(array(), $root) === array(), 'no objects, no lines');
$ex = BackupObjects::write_exclude_file($plan, $objs, $root);
check($ex !== '' && is_file($ex) && file_get_contents($ex) === implode("\n", $lines) . "\n", 'write_exclude_file() writes one path per line');
@unlink($ex);
check(BackupObjects::write_exclude_file($plan, array(), $root) === '', 'and writes nothing when there is nothing to exclude');

// ── Release rule ────────────────────────────────────────────────────────────
section('Local bytes go only once every enabled backup storage holds the object');

$site_holds = array('beach.jpg' => array('epoch' => 'e', 'object_bytes' => 1, 'object_sha256' => 'x'));
$mgr_holds  = array('beach.jpg' => array('epoch' => 'e', 'object_bytes' => 1, 'object_sha256' => 'x'), 'other.jpg' => array());
check(BackupObjects::may_release(array(), array(), 'beach.jpg') === true, 'no profile enabled → release at offload, as today');
check(BackupObjects::may_release(array('site' => $site_holds), array('site'), 'beach.jpg') === true, 'site only, site holds it → release');
check(BackupObjects::may_release(array('site' => $site_holds), array('site'), 'new.jpg') === false, 'site only, site lacks it → hold');
check(BackupObjects::may_release(array('site' => $site_holds, 'manager' => $mgr_holds), array('site', 'manager'), 'beach.jpg') === true, 'both enabled, both hold → release');
check(BackupObjects::may_release(array('site' => $site_holds, 'manager' => array()), array('site', 'manager'), 'beach.jpg') === false, 'both enabled, manager lacks it → hold');
check(BackupObjects::may_release(array('site' => $site_holds, 'manager' => null), array('site', 'manager'), 'beach.jpg') === false, 'a profile with no held.json holds everything');
check(BackupObjects::may_release(array('manager' => $mgr_holds), array('manager'), 'other.jpg') === true, 'manager only, manager holds → release (the site profile\'s set is not consulted)');
check(BackupObjects::may_release(array(), array('manager'), 'beach.jpg') === false, 'an enabled profile missing from the sets holds');

// held.json round trip, and the tick's add under the run's lock
$p2 = array('profile' => 'manager', 'output_dir' => $work . '/manager');
check(BackupObjects::read_held($p2) === null, 'no held.json → null, not an empty set');
BackupObjects::write_held($p2, $site_holds);
check(BackupObjects::read_held($p2) === $site_holds, 'write_held()/read_held() round trip');
BackupObjects::held_add($p2, 'tick.jpg', array('epoch' => 'e2', 'bytes' => 77, 'sha256' => str_repeat('3', 64)));
$after = BackupObjects::read_held($p2);
check(isset($after['beach.jpg']) && $after['tick.jpg'] === array('epoch' => 'e2', 'object_bytes' => 77, 'object_sha256' => str_repeat('3', 64)),
	'held_add() adds one entry and keeps the rest', json_encode($after));
check(BackupObjects::held_path_for('manager', $work) === $work . '/manager/objects/held.json'
	&& BackupObjects::held_path_for('site', $work) === $work . '/objects/held.json', 'held_path_for() follows the profile\'s output directory');
$sets = BackupObjects::held_sets(array('site', 'manager'), $work);
check($sets['site'] === null && isset($sets['manager']['tick.jpg']), 'held_sets() reads each enabled profile\'s file, null where there is none');

// A run rewrites the file from its own picture of backup storage, but the tick
// keeps storing while the run is going: an entry the file gained since the
// run read it survives the rewrite; one the run saw and no longer holds goes.
$seen = array_keys($after);
BackupObjects::held_add($p2, 'during.jpg', array('epoch' => 'e2', 'bytes' => 5, 'sha256' => str_repeat('4', 64)));
BackupObjects::write_held($p2, array('kept.jpg' => $site_holds['beach.jpg']), $seen);
$rewritten = BackupObjects::read_held($p2);
check(array_keys($rewritten) === array('during.jpg', 'kept.jpg'),
	'write_held() keeps what the tick added since the run read the file and drops what the run saw and no longer holds', json_encode(array_keys($rewritten)));
BackupObjects::write_held($p2, $after, array_keys($rewritten));
check(BackupObjects::read_held($p2) === $after, 'and a rewrite that saw everything is exact');

// ── An object that changed ──────────────────────────────────────────────────
section('A held copy from before the object changed is not that object (B526)');

$held_at = array('epoch' => 'e', 'object_bytes' => BackupObjects::stored_bytes(500), 'object_sha256' => 'x', 'as_of' => '2026-12-01 10:00:00.5');
foreach (array('' => true, '2026-11-30 09:00:00' => true, '2026-12-01 10:00:00.5' => true, '2026-12-01 10:00:00' => true,
	'2026-12-01 10:00:00.51' => false, '2026-12-02 00:00:00' => false) as $since => $current) {
	check(BackupObjects::is_current($held_at, array('since' => (string)$since, 'size' => 500)) === $current,
		'held as of 10:00:00.5, ' . ($since === '' ? 'never changed' : 'last offloaded ' . $since) . ': ' . ($current ? 'current' : 'not'));
}
$held_before = array_diff_key($held_at, array('as_of' => 1));
check(BackupObjects::is_current($held_before, array('since' => '2026-12-02 00:00:00', 'size' => 500)), 'a record that names no time: current when the length is that of the object');
check(!BackupObjects::is_current($held_before, array('since' => '', 'size' => 480)), 'not when it is another');
check(BackupObjects::is_current($held_before, array('since' => '', 'size' => 0)) && BackupObjects::is_current($held_before, array()), 'and current when the length is not known');
foreach (array(0, 15, 16, 700) as $n) {
	file_put_contents($work . '/len', str_repeat('x', $n));
	$r = BackupObjects::encrypt_file($work . '/len', $work . '/len.enc', base64_encode(random_bytes(32)));
	check($r['bytes'] === BackupObjects::stored_bytes($n), $n . ' bytes are stored as ' . $r['bytes']);
}
check(BackupObjects::may_release(array('site' => array('beach.jpg' => $held_at)), array('site'), 'beach.jpg', array('since' => '2026-12-02 00:00:00')) === false,
	'held as it was: its local bytes stay');

$changed = array(array('name' => 'beach.jpg', 'id' => 1, 'since' => '2026-12-02 00:00:00'), array('name' => 'new.jpg', 'id' => 2, 'since' => ''));
$at = '2026-12-03 00:00:00';
$idx_at = BackupObjects::build_index($plan, 'chain-20260920_030000/4', $changed, array('beach.jpg' => $held_at),
	array('new.jpg' => $stored['new.jpg'] + array('as_of' => $at)), array(), $at);
$from = BackupObjects::held_from_index($idx_at);
check($idx_at['as_of'] === $at && $from['new.jpg']['as_of'] === $at && $from['beach.jpg']['as_of'] === $held_at['as_of'],
	'an index says when it was made, and beside a copy from before, when that was right', json_encode($from));
$idx_at = BackupObjects::build_index($plan, 'chain-20260920_030000/5', $changed, array('beach.jpg' => $held_before), array(), array(), $at);
check(!isset(BackupObjects::held_from_index($idx_at)['beach.jpg']['as_of']), 'one whose time nobody knows is not given the index\'s');

$p3 = array('profile' => 'manager', 'output_dir' => $work . '/manager3');
BackupObjects::held_add($p3, 'beach.jpg', array('epoch' => 'e2', 'bytes' => 7, 'sha256' => 'tick', 'as_of' => '2026-12-04 00:00:00'));
BackupObjects::write_held($p3, array('beach.jpg' => $held_at), array('beach.jpg'), $at);
check(BackupObjects::read_held($p3)['beach.jpg']['epoch'] === 'e2', 'write_held() leaves what the tick stored after the run began');
BackupObjects::write_held($p3, array('beach.jpg' => array('epoch' => 'e2', 'object_sha256' => 'run') + $held_at), array('beach.jpg'), $at);
check(BackupObjects::read_held($p3)['beach.jpg']['object_sha256'] === 'run', 'but not where the run wrote the same place');

// release_waiting over real files
@mkdir($work . '/tree/static_files/uploads/thumb', 0700, true);
file_put_contents($work . '/tree/static_files/uploads/tick.jpg', 'a');
file_put_contents($work . '/tree/static_files/uploads/thumb/tick.jpg', 'b');
file_put_contents($work . '/tree/static_files/uploads/wait.jpg', 'c');
$objs2 = array(
	array('id' => 1, 'name' => 'tick.jpg', 'original' => $work . '/tree/static_files/uploads/tick.jpg',
		'paths' => array($work . '/tree/static_files/uploads/tick.jpg', $work . '/tree/static_files/uploads/thumb/tick.jpg')),
	array('id' => 2, 'name' => 'wait.jpg', 'original' => $work . '/tree/static_files/uploads/wait.jpg',
		'paths' => array($work . '/tree/static_files/uploads/wait.jpg')),
	array('id' => 3, 'name' => 'gone.jpg', 'original' => $work . '/tree/static_files/uploads/gone.jpg',
		'paths' => array($work . '/tree/static_files/uploads/gone.jpg')),
);
BackupObjects::$test_hooks['enumerator'] = function () use ($objs2) { return $objs2; };
$released = BackupObjects::release_waiting($objs2, array('manager'), $work);
check($released === 1, 'release_waiting() releases the one blob the manager holds', (string)$released);
check(!is_file($work . '/tree/static_files/uploads/tick.jpg') && !is_file($work . '/tree/static_files/uploads/thumb/tick.jpg'), 'original and variant are both gone');
check(is_file($work . '/tree/static_files/uploads/wait.jpg'), 'the blob no backup storage holds keeps its bytes');
check(BackupObjects::release_waiting($objs2, array(), $work) === 1, 'with no profile enabled everything with bytes is released');
unset(BackupObjects::$test_hooks['enumerator']);

// ── The objects kind through the chain, staging and the verifier ────────────
section('The objects kind through chain, staging and verifier');

check(in_array('objects', BackupChain::KINDS, true), 'objects is a chain artifact kind');
check(BackupChain::artifact_name('objects', 3) === 'objects-0003.json.gz', 'the index is objects-0003.json.gz', BackupChain::artifact_name('objects', 3));
check(BackupChain::artifact_name('objects', 3, false) === 'objects-0003.json.gz', 'and is never .enc — it is plain, like the manifest');
check(BackupChain::artifact_name('files', 3) === 'files-0003.tar.gz.enc' && BackupChain::artifact_name('db', 3) === 'db-0003.sql.gz.enc', 'the other kinds are unchanged');

$m = BackupChain::start('chain-20260920_030000', 'site-a', array('version' => 1, 'recipients' => array()));
$m = BackupChain::add_run($m, 0, 0, array(
	'files'   => array('name' => 'files-0000.tar.gz.enc', 'bytes' => 10, 'sha256' => 'f'),
	'db'      => array('name' => 'db-0000.sql.gz.enc', 'bytes' => 5, 'sha256' => 'd'),
	'objects' => array('name' => 'objects-0000.json.gz', 'bytes' => 3, 'sha256' => 'o', 'path' => '/ignored'),
));
$rp = BackupChain::restore_plan($m, 0);
check($rp['objects'] === array('name' => 'objects-0000.json.gz', 'bytes' => 3, 'sha256' => 'o'), 'restore_plan() returns the run\'s index', json_encode($rp['objects']));
check(BackupStaging::wanted($rp) === array('files-0000.tar.gz.enc', 'db-0000.sql.gz.enc', 'objects-0000.json.gz'), 'BackupStaging::wanted() lists it after the dump', json_encode(BackupStaging::wanted($rp)));
$m2 = BackupChain::add_run($m, 1, 1, array('files' => array('name' => 'files-0001.tar.gz.enc', 'bytes' => 1, 'sha256' => 'g')));
$rp1 = BackupChain::restore_plan($m2, 1);
check($rp1['objects'] === null, 'a run without an index says so');
check(in_array('joinery-backups/site-a/site/chain-20260920_030000/objects-0000.json.gz', BackupChain::object_keys($m2, 'joinery-backups', 'site-a', 'site'), true),
	'object_keys() deletes the index with its chain');
check(BackupVerifier::disk_needed($m, 0, BackupVerifier::LEVEL_READ) === 18, 'disk_needed() counts the index with the set', (string)BackupVerifier::disk_needed($m, 0, BackupVerifier::LEVEL_READ));

section('A standalone index is named beside its archive');
check(BackupNaming::index_for_archive('site-20260920_031500.tar.gz.enc') === 'site-20260920_031500.objects.json.gz', 'index_for_archive() keeps the stamp and drops the archive suffix');
check(BackupNaming::index_for_archive('site-20260920_031500.tar.gz') === 'site-20260920_031500.objects.json.gz', 'plaintext archives too');
check(BackupNaming::is_index('site-20260920_031500.objects.json.gz') && !BackupNaming::is_index('site-20260920_031500.tar.gz.enc'), 'is_index() recognises it');
check(BackupNaming::archive_stem_for_index('site-20260920_031500.objects.json.gz') === 'site-20260920_031500', 'archive_stem_for_index() maps it back');
check(!BackupNaming::is_backup('site-20260920_031500.objects.json.gz') && BackupNaming::restore_type('site-20260920_031500.objects.json.gz') === '',
	'an index is not a backup artifact and gets no restore button');

section('The store budget is a constant on the runner');
check(BackupRunner::OBJECT_STORE_BUDGET_BYTES === 2147483648 && BackupRunner::OBJECT_STORE_BUDGET_SECONDS === 1200, '2 GB or 20 minutes');

exec('rm -rf ' . escapeshellarg($work . '/site') . ' ' . escapeshellarg($work . '/manager') . ' ' . escapeshellarg($work . '/tree'));
foreach (glob($work . '/*') ?: array() as $p) { if (is_file($p)) { @unlink($p); } }

harness_finish();
