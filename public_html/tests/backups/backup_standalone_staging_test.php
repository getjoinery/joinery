<?php
/** @joinery-test
 * name: backup_standalone_staging
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [includes/BackupStaging.php, includes/BackupVerifier.php, includes/BackupFetch.php, includes/BackupNaming.php, includes/BackupEnvelope.php, utils/verify_backup.php]
 */
/**
 * Bringing one standalone backup back to be verified (BackupVerifier::stage_standalone,
 * over BackupStaging), with stand-ins for backup storage and the upload ledger.
 *
 * The order is what a person's disk and time depend on: the key file, then the
 * offloaded-files index, then the disk, and only then the big archive. What may
 * be fetched is what this machine recorded uploading, by the archive's bare
 * name. And a file that is needed and missing stops the verify: a backup
 * verified without its index would let older ones go that can still bring the
 * offloaded files back.
 *
 * The upload ledger is a stand-in: the real one is the web user's record of
 * this machine's own backups, and a test must not write to it.
 *
 * Run: php tests/backups/backup_standalone_staging_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (!class_exists('BackupLedger', false)) {
	class BackupLedger {
		public static $entries = array();
		public static function untrusted($profile) { return ''; }
		public static function exists($profile) { return true; }
		public static function lookup($profile, $relname) { return self::$entries[$profile . ':' . $relname] ?? null; }
		public static function verify($profile, $relname, $path) {
			$ok = (self::lookup($profile, $relname)['sha256'] ?? '') === hash_file('sha256', $path);
			return array('ok' => $ok, 'reason' => $ok ? '' : 'the bytes offered as ' . $relname . ' are not bytes this machine uploaded');
		}
	}
}

// Each file asks for its includes by path, which would load the real ledger
// over the stand-in. Every class here resolves by name, so the source runs
// with those lines taken out.
foreach (array('BackupFetch', 'BackupObjects', 'BackupStaging', 'BackupVerifier') as $class) {
	$source = (string)file_get_contents(PathHelper::getIncludePath('includes/' . $class . '.php'));
	eval('?>' . preg_replace('#^require_once.*$#m', '', $source));
}

$tmp = harness_scratch_dir('backup_standalone_staging');

// ── A backup in storage ─────────────────────────────────────────────────────
// A whole site in one archive, its offloaded-files index, one offloaded file
// under one epoch, and the key files, sealed to this machine as a run does.
$archive = 'site-20260905_040000.tar.gz.enc';
$index_name = 'site-20260905_040000.objects.json.gz';
$epoch = 'epoch-20260901_000000';
$here = array(array('kind' => 'site', 'pub' => BackupEnvelope::site_public_key()));
$away = array(array('kind' => 'site', 'pub' => (new XWing())->publicKey(random_bytes(XWing::SEED_BYTES))));
$key = BackupEnvelope::mint_tagged($archive, $here)['data_key'];
$epoch_key = base64_encode(random_bytes(32));

$sh = function ($cmd) { exec('bash -c ' . escapeshellarg('set -eo pipefail; ' . $cmd) . ' 2>&1', $out, $rc); if ($rc !== 0) { throw new RuntimeException(implode("\n", $out)); } };
file_put_contents($tmp . '/key', $key);
$enc = 'openssl enc -aes-256-cbc -salt -pbkdf2 -pass file:' . escapeshellarg($tmp . '/key');
@mkdir($tmp . '/tree/site-20260905_040000/project_files', 0700, true);
file_put_contents($tmp . '/tree/site-20260905_040000/project_files/index.php', '<?php');
$sh('printf "%s\n" "-- PostgreSQL database dump" "-- PostgreSQL database dump complete" | gzip | ' . $enc . ' > ' . escapeshellarg($tmp . '/tree/site-20260905_040000/site.sql.gz.enc'));
$sh('tar -cz -C ' . escapeshellarg($tmp . '/tree') . ' site-20260905_040000 | ' . $enc . ' > ' . escapeshellarg($tmp . '/archive'));
file_put_contents($tmp . '/plain', 'an offloaded file');
BackupObjects::encrypt_file($tmp . '/plain', $tmp . '/object', $epoch_key);
$object = (string)file_get_contents($tmp . '/object');
$index = (string)gzencode((string)json_encode(array('version' => 1, 'objects' => array(array('name' => 'beach.jpg', 'epoch' => $epoch,
	'object_bytes' => strlen($object), 'object_sha256' => hash('sha256', $object), 'stored' => true)))));

$bytes = (string)file_get_contents($tmp . '/archive');
$record = function ($name, $body) { return array('name' => $name, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body)); };
$sealed = BackupEnvelope::with_archive_tag(BackupEnvelope::build($key, $archive, $here), $key, $record($archive, $bytes), $record($index_name, $index));
$stored = array(
	$archive                => $bytes,
	$archive . '.keys.json' => BackupEnvelope::encode($sealed),
	$index_name             => $index,
	'envelope.json'         => BackupEnvelope::encode(BackupEnvelope::build($epoch_key, $epoch, $here)),
	'beach.jpg.enc'         => $object,
);
$link = function ($name) { return 'https://storage.invalid/' . $name . '?X-Amz-Signature=test'; };
$links = array($archive => $link($archive), $archive . '.keys.json' => $link($archive . '.keys.json'), $index_name => $link($index_name));
$epochs = array($epoch => $link('envelope.json'));

$fetched = array();
$serve = function ($url, $sink, $max) use (&$stored, &$fetched) {
	$name = basename((string)parse_url($url, PHP_URL_PATH));
	$fetched[] = $name;
	if (!isset($stored[$name])) { return array('ok' => false, 'error' => 'HTTP 404 from storage'); }
	file_put_contents($sink, $stored[$name]);
	return array('ok' => true, 'error' => '');
};
BackupFetch::$attempt_hook = $serve;
harness_defer(function () { BackupFetch::$attempt_hook = null; BackupVerifier::$free_for_tests = null; });

/** What this machine recorded uploading: each file under the name a standalone run records it by. */
$record_all = function () use (&$stored, $archive, $index_name) {
	BackupLedger::$entries = array();
	foreach (array($archive, $archive . '.keys.json', $index_name) as $name) {
		if (isset($stored[$name])) {
			BackupLedger::$entries['manager:' . $name] = array('bytes' => strlen($stored[$name]), 'sha256' => hash('sha256', $stored[$name]));
		}
	}
};
$record_all();
$work = '';
/** Stage it into a fresh folder; what came back, or the refusal's words. */
$stage = function (array $links, $level = 2, ?array $envelopes = null, array $objects = array()) use ($tmp, $archive, $epochs, &$fetched, &$work) {
	$fetched = array();
	$work = $tmp . '/verify-' . bin2hex(random_bytes(4));
	BackupStaging::prepare_workspace($work);
	try {
		return BackupVerifier::stage_standalone('manager', $work, $archive, $level, $links, $envelopes ?? $epochs, $objects);
	} catch (BackupStagingException $e) {
		return array('refused' => $e->getMessage(), 'code' => $e->getCode());
	}
};

section('A standalone backup comes back: the small files first, the archive last');

$got = $stage($links + array('other.tar.gz.enc' => $link('other.tar.gz.enc')));
check($fetched === array($archive . '.keys.json', $index_name, $archive, 'envelope.json'),
	'key file, index, archive, then the envelopes the index names; a link to anything else is never followed', json_encode($fetched) . json_encode($got));
check(empty($got['refused']) && $got['skip'] === null && is_file($got['key_file']) && file_get_contents($got['key_file']) === $key && (fileperms($got['key_file']) & 0777) === 0600,
	'its key was recovered with this machine\'s own, for this account alone');
$r = BackupVerifier::read_standalone($work, $archive, $got['key_file'], $got['objects']);
check($r['result'] === 'pass' && $r['files'] === 1 && $r['artifacts'] === 2 && $r['bytes'] === strlen($bytes) + strlen($index)
	&& $r['objects'] === 1 && $r['object_bytes'] === strlen($object),
	'and it opens and reads: the archive, the index, and the offloaded file the index names', json_encode($r));
$got = $stage($links, 3, null, array('beach.jpg' => $link('beach.jpg.enc')));
check(end($fetched) === 'beach.jpg.enc' && is_file($got['objects']['objects']['beach.jpg'] ?? ''), 'a rehearsal brings the linked sample too', json_encode($fetched));

section('Only what this machine recorded uploading, under the archive\'s own name');

BackupLedger::$entries = array();
foreach ($stored as $name => $body) {
	BackupLedger::$entries['manager:chain-20260905_040000/' . $name] = array('bytes' => strlen($body), 'sha256' => hash('sha256', $body));
	BackupLedger::$entries['site:' . $name] = BackupLedger::$entries['manager:chain-20260905_040000/' . $name];
}
$got = $stage($links);
check(strpos($got['refused'] ?? '', 'no record of ever uploading it') !== false && $fetched === array(),
	'a chain\'s file of that name does not vouch for it, nor does the other profile\'s, and nothing is fetched', json_encode($got));
$record_all();
$good = $stored[$archive];
$stored[$archive] = $good . 'x';
$got = $stage($links);
check(strpos($got['refused'] ?? '', 'are not bytes this machine uploaded') !== false && !is_file($work . '/' . $archive),
	'other bytes under the archive\'s name are refused and not kept', json_encode($got));
$stored[$archive] = $good;

section('A file that is needed and missing stops the verify');

$got = $stage(array_diff_key($links, array($archive => 1)));
check(strpos($got['refused'] ?? '', 'gone: ' . $archive . ' is no longer in backup storage') === 0
	&& strpos($got['refused'], 'the backup ' . $archive . ' needs it') !== false && strpos($got['refused'], 'manifest') === false,
	'the archive, by name, with no word of a manifest', json_encode($got));
$got = $stage(array_diff_key($links, array($archive . '.keys.json' => 1)));
check(strpos($got['refused'] ?? '', 'gone: ' . $archive . '.keys.json') === 0 && $fetched === array(), 'its key file', json_encode($got));
$got = $stage(array_diff_key($links, array($index_name => 1)));
check(strpos($got['refused'] ?? '', 'gone: ' . $index_name) === 0 && $fetched === array($archive . '.keys.json'),
	'the index its key file names, before the archive is fetched', json_encode($got));
unset(BackupLedger::$entries['manager:' . $index_name]);
$got = $stage(array_diff_key($links, array($index_name => 1)));
check(strpos($got['refused'] ?? '', 'gone: ' . $index_name) === 0, 'also when only the key file knows of it', json_encode($got));
$record_all();
$with_index = $stored[$archive . '.keys.json'];
$stored[$archive . '.keys.json'] = BackupEnvelope::encode(BackupEnvelope::build($key, $archive, $here));   // as before tamper tags: names no index
$record_all();
$got = $stage(array_diff_key($links, array($index_name => 1)));
check(strpos($got['refused'] ?? '', 'gone: ' . $index_name) === 0, 'also when only this machine\'s upload ledger knows of it', json_encode($got));
$stored[$archive . '.keys.json'] = $with_index;
$record_all();
$got = $stage($links, 2, array());
check(strpos($got['refused'] ?? '', 'no download link was supplied for the envelope of ' . $epoch) === 0, 'the envelope of an epoch the index names', json_encode($got));

// The engine asks for it too, whoever put the files there.
$got = $stage($links);
unlink($work . '/' . $index_name);
$r = BackupVerifier::read_standalone($work, $archive, $got['key_file'], null);
check($r['result'] === 'fail' && strpos($r['reason'], 'gone: ' . $index_name) === 0, 'and the engine does not pass a backup whose index is not there', json_encode($r));
file_put_contents($work . '/' . $index_name, gzencode('{"version":1,"objects":[]}'));
$r = BackupVerifier::read_standalone($work, $archive, $got['key_file'], null);
check($r['result'] === 'fail' && strpos($r['reason'], 'is not the offloaded-files index its tamper tag names') !== false, 'nor one with another index in its place', json_encode($r));

section('A backup with no offloaded files has no index, and needs none');

$stored_all = $stored;
$stored = array($archive => $bytes, $archive . '.keys.json' => BackupEnvelope::encode(
	BackupEnvelope::with_archive_tag(BackupEnvelope::build($key, $archive, $here), $key, $record($archive, $bytes))));
$record_all();
$got = $stage(array_diff_key($links, array($index_name => 1)), 2, array());
check(array_key_exists('objects', $got) && $got['objects'] === null && $fetched === array($archive . '.keys.json', $archive), 'two files are fetched and no more', json_encode($fetched) . json_encode($got));
$r = BackupVerifier::read_standalone($work, $archive, $got['key_file'], $got['objects']);
check($r['result'] === 'pass' && $r['artifacts'] === 1 && $r['objects'] === 0, 'and it passes', json_encode($r));
$got = $stage(array_diff_key($links, array($index_name => 1)), 3, array(), array('beach.jpg' => $link('beach.jpg.enc')));
check(strpos($got['refused'] ?? '', 'carries no index of them') !== false && $got['code'] === BackupStagingException::MALFORMED && !in_array($archive, $fetched, true),
	'a request that links offloaded files for it is malformed', json_encode($got));
$stored = $stored_all;

section('A key that does not open here costs one small download');

$stored[$archive . '.keys.json'] = BackupEnvelope::encode(BackupEnvelope::with_archive_tag(BackupEnvelope::build($key, $archive, $away), $key, $record($archive, $bytes), $record($index_name, $index)));
$record_all();
$got = $stage($links);
check(strpos($got['refused'] ?? '', 'the key file of ' . $archive . ' did not open with this machine\'s own backup key') === 0
	&& $fetched === array($archive . '.keys.json') && !is_file($work . '/' . BackupStaging::KEY_NAME),
	'it says so, fetches nothing else and leaves no key', json_encode($got));
$stored = $stored_all;
$record_all();

section('Too little disk is known before the archive is fetched');

$free = 0;
BackupVerifier::$free_for_tests = function () use (&$free) { return $free; };
$sample = array('beach.jpg' => $link('beach.jpg.enc'));
$need = array(
	array('level 2', 2, array(), strlen($bytes) + strlen($index)),
	array('level 3, with the unpacked site and the sample', 3, $sample, strlen($bytes) * 3 + strlen($index) + strlen($object) * 2),
);
foreach ($need as list($what, $level, $objects, $needed)) {
	$free = $needed - 1;
	$got = $stage($links, $level, null, $objects);
	check(($got['skip']['result'] ?? '') === 'skipped' && $got['skip']['reason'] === 'disk' && $got['skip']['needs_bytes'] === $needed && $got['skip']['free_bytes'] === $needed - 1
		&& $got['skip']['run'] === $archive, $what . ': one byte short is a skip with both numbers', json_encode($got) . ' wanted ' . $needed);
	check($fetched === array($archive . '.keys.json', $index_name), '  and the archive was not fetched', json_encode($fetched));
	$free = $needed;
	$got = $stage($links, $level, null, $objects);
	check(array_key_exists('skip', $got) && $got['skip'] === null && in_array($archive, $fetched, true), '  with exactly enough it is', json_encode($got));
}

harness_finish();
